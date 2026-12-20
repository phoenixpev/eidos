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
            'tax_id' => FieldEncryption::encryptValue('TAX-RESTORE', FieldEncryption::scopeContext($key->scopeHash())),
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

it('defeats bottom-up __fb_enc smuggling payloads on POST /autosave and never leaks plaintext in loadPendingAutosave()', function (): void {
    $user = TestUser::query()->create(['name' => 'Smuggle Auto', 'email' => 'smuggle-auto@test.local']);
    $token = EncryptedDraftForm::make()->toInertiaProps(autosaveRequestFor($user))['contextToken'];
    $key = new AutosaveKey(formKey: 'encrypted-draft', ownerKey: 'user:'.$user->id);
    $validCipher = FieldEncryption::encryptValue('SMUGGLED-AUTO-SECRET', FieldEncryption::scopeContext($key->scopeHash()));

    $decoySmuggle = [
        FieldEncryption::MARKER_KEY => $validCipher[FieldEncryption::MARKER_KEY],
        'decoy' => [FieldEncryption::MARKER_KEY => 'x'],
    ];
    $extraKeySmuggle = [
        FieldEncryption::MARKER_KEY => $validCipher[FieldEncryption::MARKER_KEY],
        'extra' => 'y',
    ];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/encrypted-draft/autosave', [
            'values' => [
                'full_name' => 'Smuggle Auto',
                'tax_id' => $decoySmuggle,
                'smuggle_extra' => $extraKeySmuggle,
                'secret' => ['ssn' => $extraKeySmuggle],
                'credentials' => [
                    ['service' => 'aws', 'api_key' => $decoySmuggle],
                ],
            ],
        ])
        ->assertOk();

    $row = DB::table('form_autosaves')->where('scope_hash', $key->scopeHash())->first();
    expect($row)->not->toBeNull();
    expect((string) $row->payload)->not->toContain('SMUGGLED-AUTO-SECRET');
    expect((string) $row->payload)->not->toContain($validCipher[FieldEncryption::MARKER_KEY]);

    $props = EncryptedDraftForm::make()->toInertiaProps(autosaveRequestFor($user));
    $pending = $props['autosave']['pendingRestore'];
    expect($pending)->not->toBeNull();
    expect($pending['values']['full_name'])->toBe('Smuggle Auto');
    expect($pending['values'])->not->toHaveKeys(['tax_id', 'smuggle_extra']);
    expect($pending['values']['secret']['ssn'])->toBe(['extra' => 'y']);
    expect($pending['values']['credentials'][0])->not->toHaveKey('api_key');
    expect(json_encode($pending['values'], JSON_THROW_ON_ERROR))->not->toContain('SMUGGLED-AUTO-SECRET');
    expect(json_encode($pending['values'], JSON_THROW_ON_ERROR))->not->toContain(FieldEncryption::MARKER_KEY);
});

it('fails closed to null for cross-owner, cross-form, cross-subject, legacy 1-arg, and raw ContextSigner ciphertexts in loadPendingAutosave()', function (string $case): void {
    $alice = TestUser::query()->create(['name' => 'Alice Auto', 'email' => "alice-auto-{$case}@test.local"]);
    $bob = TestUser::query()->create(['name' => 'Bob Auto', 'email' => "bob-auto-{$case}@test.local"]);
    $aliceToken = EncryptedDraftForm::make()->toInertiaProps(autosaveRequestFor($alice))['contextToken'];

    $driver = app(AutosaveManager::class)->driver('database');
    $aliceKey = new AutosaveKey(formKey: 'encrypted-draft', ownerKey: 'user:'.$alice->id);
    $bobKey = new AutosaveKey(formKey: 'encrypted-draft', ownerKey: 'user:'.$bob->id);
    $otherFormKey = new AutosaveKey(formKey: 'other-form', ownerKey: 'user:'.$alice->id);
    $otherSubjectKey = new AutosaveKey(formKey: 'encrypted-draft', ownerKey: 'user:'.$alice->id, subjectId: 'subject-999');

    $ciphertext = match ($case) {
        'cross_owner' => FieldEncryption::encryptValue('SECRET-AUTO', FieldEncryption::scopeContext($bobKey->scopeHash())),
        'cross_form' => FieldEncryption::encryptValue('SECRET-AUTO', FieldEncryption::scopeContext($otherFormKey->scopeHash())),
        'cross_subject' => FieldEncryption::encryptValue('SECRET-AUTO', FieldEncryption::scopeContext($otherSubjectKey->scopeHash())),
        'un_enveloped_legacy' => FieldEncryption::encryptValue('SECRET-AUTO'),
        'raw_context_token' => [FieldEncryption::MARKER_KEY => $aliceToken],
    };

    $driver->save($aliceKey, new AutosavePayload(
        payload: [
            'full_name' => 'Safe Auto Name',
            'tax_id' => $ciphertext,
        ],
        version: 2,
    ));

    $props = EncryptedDraftForm::make()->toInertiaProps(autosaveRequestFor($alice));
    $pending = $props['autosave']['pendingRestore'];
    expect($pending)->not->toBeNull();
    expect($pending['values']['full_name'])->toBe('Safe Auto Name');
    expect($pending['values']['tax_id'])->toBeNull();
    expect(json_encode($pending['values'], JSON_THROW_ON_ERROR))->not->toContain('SECRET-AUTO');
    expect(json_encode($pending['values'], JSON_THROW_ON_ERROR))->not->toContain(FieldEncryption::MARKER_KEY);
    expect(json_encode($pending['values'], JSON_THROW_ON_ERROR))->not->toContain($aliceToken);
})->with([
    'cross_owner',
    'cross_form',
    'cross_subject',
    'un_enveloped_legacy',
    'raw_context_token',
]);
