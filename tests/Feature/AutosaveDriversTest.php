<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Autosave\AutosavePayload;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Tests\Fixtures\Forms\EncryptedDraftForm;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;

function autosaveRequestFor(TestUser $user): Request
{
    $request = Request::create('/encrypted-draft', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_auto_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

it('performs atomic database upsert via scope_hash with null tenant_id and subject_id, excluding passwords and encrypting sensitive fields', function (): void {
    $user = TestUser::query()->create(['name' => 'Auto User', 'email' => 'auto@test.local']);
    $token = EncryptedDraftForm::make()->toInertiaProps(autosaveRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/encrypted-draft/autosave', [
            'lastActiveStep' => 'step-1',
            'clientTabId' => 'tab-a',
            'values' => [
                'full_name' => 'First Save',
                'tax_id' => 'TAX-FIRST',
                'password' => 'NeverSaved1!',
                'secret_pin' => '0000',
            ],
        ])
        ->assertOk()
        ->assertJsonPath('version', 2)
        ->assertJsonStructure(['savedAt', 'version']);

    // Second autosave with same null tenant_id & null subject_id must update in place, NOT insert duplicate.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/encrypted-draft/autosave', [
            'lastActiveStep' => 'step-2',
            'clientTabId' => 'tab-b',
            'values' => [
                'full_name' => 'Second Save',
                'tax_id' => 'TAX-SECOND',
                'password' => 'StillNeverSaved!',
            ],
        ])
        ->assertOk();

    $expectedHash = ScopeHash::make(null, 'encrypted-draft', 'user:'.$user->id, null);
    expect(DB::table('form_autosaves')->where('scope_hash', $expectedHash)->count())->toBe(1);

    $row = DB::table('form_autosaves')->where('scope_hash', $expectedHash)->first();
    expect($row->tenant_id)->toBeNull();
    expect($row->subject_id)->toBeNull();
    expect($row->last_active_step)->toBe('step-2');
    expect($row->client_tab_id)->toBe('tab-b');
    expect($row->payload)->not->toContain('TAX-SECOND');
    expect($row->payload)->not->toContain('StillNeverSaved!');
    $decoded = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
    expect(FieldEncryption::isEncrypted($decoded['tax_id']))->toBeTrue();
    expect($decoded)->not->toHaveKey('password');

    // DELETE removes autosave cleanly.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->deleteJson('/_form-builder/encrypted-draft/autosave')
        ->assertNoContent();

    expect(DB::table('form_autosaves')->where('scope_hash', $expectedHash)->count())->toBe(0);
});

it('exposes pendingRestore only when server autosave is newer than bound model updated_at', function (): void {
    $user = TestUser::query()->create(['name' => 'Restore User', 'email' => 'restore@test.local']);
    $project = Project::query()->create(['title' => 'Saved Title']);
    $baseTime = CarbonImmutable::parse('2026-12-20 12:00:00', 'UTC');

    DB::table('projects')->where('id', $project->id)->update(['updated_at' => $baseTime->toDateTimeString()]);
    $project->refresh();

    $driver = app(AutosaveManager::class)->driver('database');
    $key = new AutosaveKey(formKey: 'encrypted-draft', ownerKey: 'user:'.$user->id, subjectId: $project->id);
    $driver->save($key, new AutosavePayload(
        payload: [
            'full_name' => 'Restored Name',
            'tax_id' => FieldEncryption::encryptValue('TAX-RESTORE'),
        ],
        version: 2,
        lastActiveStep: 'step-2',
    ));

    // Case 1: Autosave timestamp older than model updated_at -> pendingRestore is null.
    DB::table('form_autosaves')->where('scope_hash', $key->scopeHash())->update([
        'updated_at' => $baseTime->subMinute()->toDateTimeString(),
    ]);

    $olderProps = EncryptedDraftForm::make()->forRecord($project)->toInertiaProps(autosaveRequestFor($user));
    expect($olderProps['autosave']['pendingRestore'])->toBeNull();

    // Case 2: Autosave timestamp newer than model updated_at -> pendingRestore populated & decrypted!
    DB::table('form_autosaves')->where('scope_hash', $key->scopeHash())->update([
        'updated_at' => $baseTime->addMinutes(5)->toDateTimeString(),
    ]);

    $newerProps = EncryptedDraftForm::make()->forRecord($project)->toInertiaProps(autosaveRequestFor($user));
    expect($newerProps['autosave']['pendingRestore'])->not->toBeNull();
    expect($newerProps['autosave']['pendingRestore']['lastActiveStep'])->toBe('step-2');
    expect($newerProps['autosave']['pendingRestore']['values'])->toBe([
        'full_name' => 'Restored Name',
        'tax_id' => 'TAX-RESTORE',
    ]);
});

it('supports cache, local_storage, session_storage, and null autosave drivers cleanly', function (): void {
    $manager = app(AutosaveManager::class);
    $key = new AutosaveKey(formKey: 'auto-drv', ownerKey: 'user:5', subjectId: null);

    // Cache driver roundtrip
    $cacheDriver = $manager->driver('cache');
    $cacheDriver->save($key, new AutosavePayload(payload: ['a' => 1], version: 1));
    expect($cacheDriver->find($key)?->payload)->toBe(['a' => 1]);
    $cacheDriver->delete($key);
    expect($cacheDriver->find($key))->toBeNull();

    // Passthrough client drivers and null driver return null / no-op on server and 204 over HTTP.
    foreach (['local_storage', 'session_storage', 'null'] as $clientDriverName) {
        $drv = $manager->driver($clientDriverName);
        expect($drv->save($key, new AutosavePayload(payload: ['x' => 1], version: 1)))->toBeNull();
        expect($drv->find($key))->toBeNull();
        expect($drv->pruneExpired())->toBe(0);

        config()->set('form-builder.autosave.driver', $clientDriverName);
        $user = TestUser::query()->create(['name' => $clientDriverName, 'email' => $clientDriverName.'@test.local']);

        $clientForm = new class extends AbstractForm
        {
            public function id(): string
            {
                return 'client-auto-form';
            }

            public function configure(FormConfig $config): void
            {
                $config->autosave(enabled: true);
            }

            public function schema(): array
            {
                return [TextInput::make('title')];
            }

            public function handle(mixed $data): mixed
            {
                return $data;
            }
        };

        $token = $clientForm->toInertiaProps(autosaveRequestFor($user))['contextToken'];

        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson('/_form-builder/client-auto-form/autosave', ['values' => ['title' => 'hi']])
            ->assertNoContent();
    }
});
