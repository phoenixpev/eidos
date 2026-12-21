<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Broadcasting\PresenceChannelAuthorizer;
use Eidos\Forms\Collaboration\DraftHandoffStore;
use Eidos\Forms\Contracts\TenantResolverContract;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\Config\PartialCaptureConfig;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Persistence\PartialSubmissionStore;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\NullTenantResolver;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class PresencePartialHeaderTenantResolver implements TenantResolverContract
{
    public function resolve(?Request $request = null): int|string|null
    {
        if ($request === null || ! $request->headers->has('X-Tenant-ID')) {
            return null;
        }

        $header = $request->header('X-Tenant-ID');

        return is_string($header) ? $header : null;
    }
}

final class PresenceHiddenAttributeUser extends Model
{
    protected $guarded = [];

    protected $hidden = ['password', 'secret_token'];

    public function getAuthIdentifier(): int
    {
        return (int) $this->getAttribute('id');
    }
}

final class PresenceEnabledTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'presence-enabled-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/presence-enabled-test', 'POST')
            ->presence(enabled: true, softLock: true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class PresenceNoSoftLockTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'presence-no-soft-lock-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/presence-no-soft-lock-test', 'POST')
            ->presence(enabled: true, softLock: false);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class PresenceDisabledTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'presence-disabled-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/presence-disabled-test', 'POST')
            ->presence(enabled: false);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class PartialCaptureUnconfiguredTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'partial-unconfigured-test';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/partial-unconfigured-test', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full Name'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class PartialCaptureDisabledTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'partial-disabled-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/partial-disabled-test', 'POST')
            ->partialCapture(enabled: false, fields: ['full_name']);
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full Name'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class PartialCaptureEmptyAllowlistTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'partial-empty-allowlist-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/partial-empty-allowlist-test', 'POST')
            ->partialCapture(enabled: true, ttlDays: 14, fields: []);
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full Name'),
            TextInput::make('email')->label('Email'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class PartialCaptureAllowlistTestForm extends AbstractForm
{
    protected int $version = 3;

    public function id(): string
    {
        return 'partial-allowlist-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/partial-allowlist-test', 'POST')
            ->partialCapture(
                enabled: true,
                ttlDays: 7,
                fields: [
                    'full_name',
                    'email',
                    'ssn',
                    'secret.code',
                    'credentials.*.label',
                    'credentials.*.api_key',
                    'credentials.*.row_password',
                    'nested',
                    // Deliberately allowlist sensitive/internal/prototype keys to verify forced stripping.
                    'password',
                    'pin',
                    '_token',
                    '_method',
                    '_action',
                    '_fb_hp_website',
                    '_fb_hp_token',
                    '_spam_token',
                    'cf-turnstile-response',
                    'h-captcha-response',
                    'g-recaptcha-response',
                    'contextToken',
                    '_contextToken',
                    'acknowledged_warnings',
                    '__proto__',
                    'constructor',
                    'prototype',
                ],
                onStepChange: true,
                onBlur: true,
            );
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full Name')->required(),
            TextInput::make('email')->label('Email'),
            TextInput::make('not_allowlisted')->label('Not Allowlisted'),
            TextInput::make('ssn')->label('SSN')->encrypted(),
            Group::make('secret_group')->prefix('secret')->schema([
                TextInput::make('code')->label('Secret Code')->encrypted(),
            ]),
            Repeater::make('credentials')->schema([
                TextInput::make('label')->label('Label'),
                TextInput::make('api_key')->label('API Key')->encrypted(),
                PasswordInput::make('row_password')->label('Row Password'),
            ]),
            PasswordInput::make('password')->label('Password'),
            TextInput::make('pin')->label('PIN')->excludeFromAutosave(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

/**
 * @param  array<string, mixed>  $data
 */
function ppRequestFor(?TestUser $user, ?string $tenantId = null, string $uri = '/partial-test', string $method = 'GET', array $data = []): Request
{
    $request = Request::create($uri, $method, $data);
    $suffix = $user !== null ? (string) $user->id : 'guest';
    $session = new Store('test', new ArraySessionHandler(120), 'sess_pp_'.$suffix);
    $session->start();
    $request->setLaravelSession($session);

    if ($tenantId !== null) {
        $request->headers->set('X-Tenant-ID', $tenantId);
    }

    if ($user !== null) {
        $request->setUserResolver(static fn (): TestUser => $user);
    }

    return $request;
}

beforeEach(function (): void {
    FormBuilder::register(PresenceEnabledTestForm::class);
    FormBuilder::register(PresenceNoSoftLockTestForm::class);
    FormBuilder::register(PresenceDisabledTestForm::class);
    FormBuilder::register(PartialCaptureUnconfiguredTestForm::class);
    FormBuilder::register(PartialCaptureDisabledTestForm::class);
    FormBuilder::register(PartialCaptureEmptyAllowlistTestForm::class);
    FormBuilder::register(PartialCaptureAllowlistTestForm::class);
});

afterEach(function (): void {
    FormBuilder::resolveTenantUsing(null);
    config()->set('form-builder.presence.enabled', false);
    config()->set('form-builder.presence.channel_prefix', 'form-builder.presence');
    config()->set('form-builder.tenancy.resolver', NullTenantResolver::class);
    config()->set('form-builder.tenancy.strict', false);
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

it('builds collision-resistant tenant-scoped presence channel names', function (): void {
    $authorizer = app(PresenceChannelAuthorizer::class);

    $singleTenant = $authorizer->channelName('form-builder.presence', 'invoice-form');
    $withSubject = $authorizer->channelName('form-builder.presence', 'invoice-form', subjectId: 42);
    expect($singleTenant)->toBe('form-builder.presence.f.invoice-form');
    expect($withSubject)->toBe('form-builder.presence.f.invoice-form.s.42');

    $channelA = $authorizer->channelName('form-builder.presence', 'invoice-form', 'tenant-a', 42);
    $channelB = $authorizer->channelName('form-builder.presence', 'invoice-form', 'tenant-b', 42);
    $channelUnderscore = $authorizer->channelName('form-builder.presence', 'invoice-form', 'tenant_a', 42);

    expect($channelA)->not->toBe($channelB);
    expect($channelA)->not->toBe($channelUnderscore);
    expect($channelA)->not->toBe($withSubject);
    expect($channelA)->not->toContain('tenant-a');
    expect($channelA)->toBe('form-builder.presence.t.'.substr(hash('sha256', 'tenant-a'), 0, 24).'.f.invoice-form.s.42');

    // Sanitized special characters remain collision-resistant via hash suffix.
    $slashForm = $authorizer->channelName('form-builder.presence', 'org/form');
    $colonForm = $authorizer->channelName('form-builder.presence', 'org:form');
    expect($slashForm)->not->toBe($colonForm);

    expect(static fn () => $authorizer->channelName('form-builder.presence', '   '))
        ->toThrow(InvalidArgumentException::class);
});

it('authorizes presence channels with strict tenant matching, safe member payloads, and custom callbacks', function (): void {
    $authorizer = app(PresenceChannelAuthorizer::class);
    $user = new PresenceHiddenAttributeUser([
        'id' => 77,
        'name' => 'Elena Vance',
        'email' => 'elena@secret.local',
        'password' => 'hashed-secret-password',
        'secret_token' => 'must-never-leak',
    ]);

    // Unauthenticated or empty form key -> false.
    expect($authorizer->authorize(null, 'invoice-form', 'tenant-a', 'tenant-a'))->toBeFalse();
    expect($authorizer->authorize(false, 'invoice-form', 'tenant-a', 'tenant-a'))->toBeFalse();
    expect($authorizer->authorize($user, '  ', 'tenant-a', 'tenant-a'))->toBeFalse();

    // Cross-tenant mismatches and invalid tenant identifiers -> false.
    expect($authorizer->authorize($user, 'invoice-form', 'tenant-a', 'tenant-b'))->toBeFalse();
    expect($authorizer->authorize($user, 'invoice-form', 'tenant-a', null))->toBeFalse();
    expect($authorizer->authorize($user, 'invoice-form', null, 'tenant-b'))->toBeFalse();
    expect($authorizer->authorize($user, 'invoice-form', "bad\ntenant", "bad\ntenant"))->toBeFalse();

    // Same-tenant authenticated user -> strictly { id, name } with no leaked attributes.
    $member = $authorizer->authorize($user, 'invoice-form', 'tenant-a', 'tenant-a');
    expect($member)->toBe([
        'id' => 77,
        'name' => 'Elena Vance',
    ]);
    expect($member)->not->toHaveKeys(['email', 'password', 'secret_token']);

    // Single-tenant match works identically.
    expect($authorizer->authorize($user, 'invoice-form', null, null))->toBe([
        'id' => 77,
        'name' => 'Elena Vance',
    ]);

    // Custom callback returning false rejects.
    expect($authorizer->authorize(
        $user,
        'invoice-form',
        'tenant-a',
        'tenant-a',
        static fn (): bool => false,
    ))->toBeFalse();

    // Custom callback returning empty array rejects.
    expect($authorizer->authorize(
        $user,
        'invoice-form',
        'tenant-a',
        'tenant-a',
        static fn (): array => [],
    ))->toBeFalse();

    // Custom callback returning custom payload array is respected.
    expect($authorizer->authorize(
        $user,
        'invoice-form',
        'tenant-a',
        'tenant-a',
        static fn (object $u, string $formKey, ?string $tenantId): array => [
            'id' => $u->getAuthIdentifier(),
            'name' => 'Reviewer Alias',
            'scope' => "{$tenantId}:{$formKey}",
        ],
    ))->toBe([
        'id' => 77,
        'name' => 'Reviewer Alias',
        'scope' => 'tenant-a:invoice-form',
    ]);

    // Custom callback returning true falls back to safe { id, name }.
    expect($authorizer->authorize(
        $user,
        'invoice-form',
        'tenant-a',
        'tenant-a',
        static fn (): bool => true,
    ))->toBe([
        'id' => 77,
        'name' => 'Elena Vance',
    ]);
});

it('emits presence schema config only when both form-level presence(true) and global config are enabled', function (): void {
    config()->set('form-builder.tenancy.resolver', PresencePartialHeaderTenantResolver::class);
    $user = TestUser::query()->create(['name' => 'Presence User', 'email' => 'pres@test.local']);
    $project = Project::query()->create(['title' => 'Live Doc']);

    // (form: false, config: false) -> absent
    config()->set('form-builder.presence.enabled', false);
    expect(PresenceDisabledTestForm::make()->toInertiaProps(ppRequestFor($user, 'tenant-a')))
        ->not->toHaveKey('presence');

    // (form: true, config: false) -> absent
    expect(PresenceEnabledTestForm::make()->toInertiaProps(ppRequestFor($user, 'tenant-a')))
        ->not->toHaveKey('presence');

    // (form: false, config: true) -> absent
    config()->set('form-builder.presence.enabled', true);
    expect(PresenceDisabledTestForm::make()->toInertiaProps(ppRequestFor($user, 'tenant-a')))
        ->not->toHaveKey('presence');

    // (form: true, config: true) -> emitted with tenant-scoped channel and softLock
    $props = PresenceEnabledTestForm::make()
        ->forRecord($project)
        ->toInertiaProps(ppRequestFor($user, 'tenant-a'));
    expect($props['presence'])->toBe([
        'enabled' => true,
        'channel' => app(PresenceChannelAuthorizer::class)->channelName('form-builder.presence', 'presence-enabled-test', 'tenant-a', $project->id),
        'softLock' => true,
        'currentUserId' => $user->id,
    ]);

    $noSoftLockProps = PresenceNoSoftLockTestForm::make()
        ->toInertiaProps(ppRequestFor($user, 'tenant-a'));
    expect($noSoftLockProps['presence']['softLock'])->toBeFalse();
});

it('returns 403 partial_capture_disabled when partialCapture is unconfigured or disabled', function (): void {
    $user = TestUser::query()->create(['name' => 'Partial Off', 'email' => 'poff@test.local']);

    $unconfiguredProps = PartialCaptureUnconfiguredTestForm::make()->toInertiaProps(ppRequestFor($user));
    expect($unconfiguredProps)->not->toHaveKey('partialCapture');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $unconfiguredProps['contextToken'])
        ->postJson('/_form-builder/partial-unconfigured-test/partial', [
            'values' => ['full_name' => 'Blocked'],
        ])
        ->assertForbidden()
        ->assertJsonPath('error', 'partial_capture_disabled');

    $disabledProps = PartialCaptureDisabledTestForm::make()->toInertiaProps(ppRequestFor($user));
    expect($disabledProps)->not->toHaveKey('partialCapture');

    $this->withoutHeader('X-Form-Context-Token')
        ->actingAs($user)
        ->withHeader('X-Form-Context-Token', $disabledProps['contextToken'])
        ->postJson('/_form-builder/partial-disabled-test/partial', [
            'values' => ['full_name' => 'Also Blocked'],
        ])
        ->assertForbidden()
        ->assertJsonPath('error', 'partial_capture_disabled');
});

it('captures only allowlisted fields, stores {} for empty allowlist, strips sensitive/internal/prototype keys, and encrypts encrypted() fields', function (): void {
    config()->set('form-builder.tenancy.resolver', PresencePartialHeaderTenantResolver::class);
    $alice = TestUser::query()->create(['name' => 'Alice', 'email' => 'alice-pc@test.local']);

    // PartialCaptureConfig validates ttlDays bounds.
    expect(static fn () => new PartialCaptureConfig(enabled: true, ttlDays: 0))
        ->toThrow(InvalidArgumentException::class);
    expect(static fn () => new PartialCaptureConfig(enabled: true, ttlDays: 366))
        ->toThrow(InvalidArgumentException::class);

    // 1. Empty allowlist returns 204 and stores `{}`.
    $emptyProps = PartialCaptureEmptyAllowlistTestForm::make()->toInertiaProps(ppRequestFor($alice, 'tenant-a'));
    $this->actingAs($alice)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $emptyProps['contextToken'])
        ->postJson('/_form-builder/partial-empty-allowlist-test/partial', [
            'values' => [
                'full_name' => 'Should Not Be Captured',
                'email' => 'ignored@test.local',
            ],
            'lastStep' => 'contact',
        ])
        ->assertNoContent();

    $emptyScope = ScopeHash::make('tenant-a', 'partial-empty-allowlist-test', 'user:'.$alice->id, null);
    $emptyRow = DB::table('form_partial_submissions')->where('scope_hash', $emptyScope)->first();
    expect($emptyRow)->not->toBeNull();
    expect((string) $emptyRow->payload)->toBe('{}');
    expect((string) $emptyRow->last_step)->toBe('contact');

    // 2. Explicit allowlist: validates SchemaSerializer metadata, filters, strips forced keys, strips forged __fb_enc, and encrypts.
    $allowlistProps = PartialCaptureAllowlistTestForm::make()->toInertiaProps(ppRequestFor($alice, 'tenant-a'));
    expect($allowlistProps['partialCapture']['enabled'])->toBeTrue();
    expect($allowlistProps['partialCapture']['endpoint'])->toBe('/_form-builder/partial-allowlist-test/partial');
    expect($allowlistProps['partialCapture']['onStepChange'])->toBeTrue();
    expect($allowlistProps['partialCapture']['onBlur'])->toBeTrue();

    // Missing `values` is rejected with 422.
    $this->withoutHeader('X-Form-Context-Token')
        ->actingAs($alice)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $allowlistProps['contextToken'])
        ->postJson('/_form-builder/partial-allowlist-test/partial', [
            'lastStep' => 'step-1',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['values']);

    $this->postJson('/_form-builder/partial-allowlist-test/partial', [
        'lastStep' => 'verification',
        'values' => [
            'full_name' => 'Alice Mercer',
            'email' => ['__fb_enc' => 'forged-marker-must-strip'],
            'not_allowlisted' => 'DROP-ME',
            'ssn' => '123-45-6789',
            'secret' => ['code' => 'TOP-SECRET-CODE'],
            'credentials' => [
                [
                    'label' => 'aws-prod',
                    'api_key' => 'AKIA-SECRET-KEY',
                    'row_password' => 'RowPassword99!',
                ],
            ],
            'nested' => [
                'keep' => 'safe-value',
                '__proto__' => ['polluted' => true],
                'constructor' => 'bad',
                'prototype' => 'bad',
                '_token' => 'nested-csrf',
            ],
            'password' => 'SuperPassword123!',
            'pin' => '4321',
            '_token' => 'csrf-token',
            '_method' => 'PUT',
            '_action' => 'delete',
            '_fb_hp_website' => 'https://spam.example',
            '_fb_hp_token' => 'hp-token',
            '_spam_token' => 'spam-token',
            'cf-turnstile-response' => 'turnstile-tok',
            'h-captcha-response' => 'hcaptcha-tok',
            'g-recaptcha-response' => 'recaptcha-tok',
            'contextToken' => 'leak-ctx',
            '_contextToken' => 'leak-ctx-2',
            'acknowledged_warnings' => ['warn-1'],
            '__proto__' => ['polluted' => true],
            'constructor' => 'polluted-ctor',
            'prototype' => 'polluted-proto',
        ],
    ])->assertNoContent();

    $scopeHash = ScopeHash::make('tenant-a', 'partial-allowlist-test', 'user:'.$alice->id, null);
    $row = DB::table('form_partial_submissions')->where('scope_hash', $scopeHash)->first();
    expect($row)->not->toBeNull();
    expect((int) $row->form_version)->toBe(3);
    expect((string) $row->last_step)->toBe('verification');
    expect($row->completed_at)->toBeNull();
    expect((string) $row->session_hash)->toMatch('/^[0-9a-f]{64}$/');

    $rawJson = (string) $row->payload;
    foreach ([
        'DROP-ME',
        '123-45-6789',
        'TOP-SECRET-CODE',
        'AKIA-SECRET-KEY',
        'RowPassword99!',
        'SuperPassword123!',
        '4321',
        'csrf-token',
        'hp-token',
        'turnstile-tok',
        'hcaptcha-tok',
        'recaptcha-tok',
        'forged-marker-must-strip',
        'polluted-ctor',
        'polluted-proto',
        '__proto__',
        'nested-csrf',
    ] as $forbidden) {
        expect($rawJson)->not->toContain($forbidden);
    }

    $decoded = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
    expect($decoded['full_name'])->toBe('Alice Mercer');
    expect($decoded['nested'])->toBe(['keep' => 'safe-value']);
    expect($decoded)->not->toHaveKeys([
        'email',
        'not_allowlisted',
        'password',
        'pin',
        '_token',
        '_method',
        '_action',
        '_fb_hp_website',
        '_fb_hp_token',
        '_spam_token',
        'cf-turnstile-response',
        'h-captcha-response',
        'g-recaptcha-response',
        'contextToken',
        '_contextToken',
        'acknowledged_warnings',
        '__proto__',
        'constructor',
        'prototype',
    ]);
    expect($decoded['credentials'][0])->not->toHaveKey('row_password');
    expect($decoded['credentials'][0]['label'])->toBe('aws-prod');

    // Verify scope-bound encryption markers decrypt ONLY with matching scopeHash context.
    $validContext = FieldEncryption::scopeContext($scopeHash);
    $wrongContext = FieldEncryption::scopeContext(str_repeat('0', 64));

    expect(FieldEncryption::isEncrypted($decoded['ssn']))->toBeTrue();
    expect(FieldEncryption::isEncrypted($decoded['secret']['code']))->toBeTrue();
    expect(FieldEncryption::isEncrypted($decoded['credentials'][0]['api_key']))->toBeTrue();

    expect(FieldEncryption::decryptValue($decoded['ssn'], $validContext))->toBe('123-45-6789');
    expect(FieldEncryption::decryptValue($decoded['secret']['code'], $validContext))->toBe('TOP-SECRET-CODE');
    expect(FieldEncryption::decryptValue($decoded['credentials'][0]['api_key'], $validContext))->toBe('AKIA-SECRET-KEY');

    expect(FieldEncryption::decryptValue($decoded['ssn'], $wrongContext))->toBeNull();
    expect(FieldEncryption::decryptValue($decoded['ssn'], null))->toBeNull();
});

it('marks partial submission completed_at on successful form submit scoped to owner and tenant', function (): void {
    config()->set('form-builder.tenancy.resolver', PresencePartialHeaderTenantResolver::class);
    $alice = TestUser::query()->create(['name' => 'Alice', 'email' => 'alice-done@test.local']);
    $bob = TestUser::query()->create(['name' => 'Bob', 'email' => 'bob-done@test.local']);

    $aliceTokenA = PartialCaptureAllowlistTestForm::make()->toInertiaProps(ppRequestFor($alice, 'tenant-a'))['contextToken'];
    $aliceTokenB = PartialCaptureAllowlistTestForm::make()->toInertiaProps(ppRequestFor($alice, 'tenant-b'))['contextToken'];
    $bobTokenA = PartialCaptureAllowlistTestForm::make()->toInertiaProps(ppRequestFor($bob, 'tenant-a'))['contextToken'];

    $this->actingAs($alice)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $aliceTokenA)
        ->postJson('/_form-builder/partial-allowlist-test/partial', ['values' => ['full_name' => 'Alice A']])
        ->assertNoContent();

    $this->withoutHeader('X-Form-Context-Token')
        ->withoutHeader('X-Tenant-ID')
        ->actingAs($alice)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $aliceTokenB)
        ->postJson('/_form-builder/partial-allowlist-test/partial', ['values' => ['full_name' => 'Alice B']])
        ->assertNoContent();

    $this->withoutHeader('X-Form-Context-Token')
        ->withoutHeader('X-Tenant-ID')
        ->actingAs($bob)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $bobTokenA)
        ->postJson('/_form-builder/partial-allowlist-test/partial', ['values' => ['full_name' => 'Bob A']])
        ->assertNoContent();

    // Alice submits in tenant-a -> marks only Alice+tenant-a row completed_at.
    $submitReq = Request::create('/partial-allowlist-test', 'POST', [
        'full_name' => 'Alice Final',
    ]);
    $submitReq->headers->set('X-Tenant-ID', 'tenant-a');
    $submitReq->headers->set('X-Form-Context-Token', $aliceTokenA);
    $submitReq->headers->set('Accept', 'application/json');
    $submitReq->setUserResolver(static fn (): TestUser => $alice);

    PartialCaptureAllowlistTestForm::make()->submit($submitReq);

    $aliceScopeA = ScopeHash::make('tenant-a', 'partial-allowlist-test', 'user:'.$alice->id, null);
    $aliceScopeB = ScopeHash::make('tenant-b', 'partial-allowlist-test', 'user:'.$alice->id, null);
    $bobScopeA = ScopeHash::make('tenant-a', 'partial-allowlist-test', 'user:'.$bob->id, null);

    expect(DB::table('form_partial_submissions')->where('scope_hash', $aliceScopeA)->value('completed_at'))->not->toBeNull();
    expect(DB::table('form_partial_submissions')->where('scope_hash', $aliceScopeB)->value('completed_at'))->toBeNull();
    expect(DB::table('form_partial_submissions')->where('scope_hash', $bobScopeA)->value('completed_at'))->toBeNull();
});

it('prunes expired draft handoffs and partial submissions via form-builder:prune-drafts while keeping active rows', function (): void {
    $handoffs = app(DraftHandoffStore::class);
    $partials = app(PartialSubmissionStore::class);
    $config = new PartialCaptureConfig(enabled: true, ttlDays: 7, fields: ['full_name']);

    $expiredHandoff = $handoffs->create(
        draftId: '00000000-0000-4000-8000-000000000010',
        formKey: 'prune-collab',
        fromOwnerKey: 'user:1',
        expiresAt: CarbonImmutable::now('UTC')->subHour(),
    )['record'];
    $activeHandoff = $handoffs->create(
        draftId: '00000000-0000-4000-8000-000000000011',
        formKey: 'prune-collab',
        fromOwnerKey: 'user:1',
        expiresAt: CarbonImmutable::now('UTC')->addHours(2),
    )['record'];

    $expiredPartialScope = $partials->upsert(
        formKey: 'prune-collab',
        ownerKey: 'user:expired',
        values: ['full_name' => 'Expired'],
        config: $config,
        nodes: [],
    );
    DB::table('form_partial_submissions')
        ->where('scope_hash', $expiredPartialScope)
        ->update(['expires_at' => CarbonImmutable::now('UTC')->subMinute()->toDateTimeString()]);

    $activePartialScope = $partials->upsert(
        formKey: 'prune-collab',
        ownerKey: 'user:active',
        values: ['full_name' => 'Active'],
        config: $config,
        nodes: [],
    );

    $this->artisan('form-builder:prune-drafts')
        ->assertSuccessful()
        ->expectsOutputToContain('Pruned 1 expired draft handoff(s) and 1 expired partial submission(s).');

    expect(DB::table('form_draft_handoffs')->where('id', $expiredHandoff->id)->exists())->toBeFalse();
    expect(DB::table('form_draft_handoffs')->where('id', $activeHandoff->id)->exists())->toBeTrue();
    expect(DB::table('form_partial_submissions')->where('scope_hash', $expiredPartialScope)->exists())->toBeFalse();
    expect(DB::table('form_partial_submissions')->where('scope_hash', $activePartialScope)->exists())->toBeTrue();

    // Also verify --driver=database prunes both collaboration tables.
    $expiredHandoff2 = $handoffs->create(
        draftId: '00000000-0000-4000-8000-000000000012',
        formKey: 'prune-collab',
        fromOwnerKey: 'user:2',
        expiresAt: CarbonImmutable::now('UTC')->subMinutes(5),
    )['record'];
    $expiredPartialScope2 = $partials->upsert(
        formKey: 'prune-collab',
        ownerKey: 'user:expired-2',
        values: ['full_name' => 'Expired 2'],
        config: $config,
        nodes: [],
    );
    DB::table('form_partial_submissions')
        ->where('scope_hash', $expiredPartialScope2)
        ->update(['expires_at' => CarbonImmutable::now('UTC')->subMinutes(5)->toDateTimeString()]);

    $this->artisan('form-builder:prune-drafts', ['--driver' => 'database'])
        ->assertSuccessful()
        ->expectsOutputToContain('Pruned 1 expired draft handoff(s) and 1 expired partial submission(s).');

    expect(DB::table('form_draft_handoffs')->where('id', $expiredHandoff2->id)->exists())->toBeFalse();
    expect(DB::table('form_draft_handoffs')->where('id', $activeHandoff->id)->exists())->toBeTrue();
    expect(DB::table('form_partial_submissions')->where('scope_hash', $expiredPartialScope2)->exists())->toBeFalse();
    expect(DB::table('form_partial_submissions')->where('scope_hash', $activePartialScope)->exists())->toBeTrue();
});

it('strips unauthorized and sensitive/redacted fields in partial capture, enforces 256KB cap, sanitizes presence prefixes, and handles non-DB prune safely', function (): void {
    Log::spy();
    $user = TestUser::query()->create(['name' => 'Cap User', 'email' => 'cap-pc@test.local']);

    $partialAuthForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'partial-auth-cap-test';
        }

        public function configure(FormConfig $config): void
        {
            $config
                ->endpoint('/partial-auth-cap-test', 'POST')
                ->partialCapture(
                    enabled: true,
                    fields: ['full_name', 'secret_note', 'redacted_note', 'admin_only', 'ssn'],
                );
        }

        public function schema(): array
        {
            return [
                TextInput::make('full_name'),
                TextInput::make('secret_note')->sensitive(),
                TextInput::make('redacted_note')->redacted(),
                TextInput::make('ssn')->encrypted(),
                TextInput::make('admin_only')->canSee(static fn (): bool => false),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };
    FormBuilder::register($partialAuthForm::class);
    $token = $partialAuthForm->toInertiaProps(ppRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/partial-auth-cap-test/partial', [
            'values' => [
                'full_name' => 'Safe Name',
                'secret_note' => 'SENSITIVE-DROP',
                'redacted_note' => 'REDACTED-DROP',
                'admin_only' => 'ADMIN-DROP',
                'ssn' => '999-00-1111',
            ],
        ])
        ->assertNoContent();

    $scope = ScopeHash::make(null, 'partial-auth-cap-test', 'user:'.$user->id, null);
    $rawPayload = (string) DB::table('form_partial_submissions')->where('scope_hash', $scope)->value('payload');
    expect($rawPayload)->toContain('Safe Name');
    expect($rawPayload)->not->toContain('SENSITIVE-DROP');
    expect($rawPayload)->not->toContain('REDACTED-DROP');
    expect($rawPayload)->not->toContain('ADMIN-DROP');
    expect($rawPayload)->not->toContain('999-00-1111');
    $decoded = json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR);
    expect(FieldEncryption::isEncrypted($decoded['ssn']))->toBeTrue();

    // >256KB payload rejected with 413 payload_too_large.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/partial-auth-cap-test/partial', [
            'values' => ['full_name' => str_repeat('a', PartialSubmissionStore::MAX_PAYLOAD_BYTES + 100)],
        ])
        ->assertStatus(413)
        ->assertJsonPath('error', 'payload_too_large');

    // Post-encryption >256KB payload (passes raw size check, exceeds MAX_PAYLOAD_BYTES after encrypting ssn) returns 413.
    $nearCapPlaintext = str_repeat('x', 200_000);
    expect(strlen(json_encode(['values' => ['ssn' => $nearCapPlaintext]], JSON_THROW_ON_ERROR)))
        ->toBeLessThan(PartialSubmissionStore::MAX_PAYLOAD_BYTES);
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/partial-auth-cap-test/partial', [
            'values' => ['ssn' => $nearCapPlaintext],
        ])
        ->assertStatus(413)
        ->assertJsonPath('error', 'payload_too_large');

    // PresenceChannelAuthorizer::sanitizePrefix() is public static and cleans invalid chars.
    expect(PresenceChannelAuthorizer::sanitizePrefix('bad prefix///name!!'))->toBe('bad-prefix-name');
    expect(PresenceChannelAuthorizer::sanitizePrefix('...bad..prefix...'))->toBe('bad.prefix');

    // PresenceChannelAuthorizer::authorize() passes optional 4th subjectId argument and logs zero-PII warnings on denial.
    $seenSubject = null;
    $authorizer = app(PresenceChannelAuthorizer::class);
    $result = $authorizer->authorize(
        $user,
        'presence-enabled-test',
        'tenant-a',
        'tenant-a',
        static function (object $u, string $fk, ?string $tid, int|string|null $sid) use (&$seenSubject): bool {
            $seenSubject = $sid;

            return true;
        },
        subjectId: 42,
    );
    expect($result)->toBe(['id' => $user->id, 'name' => 'Cap User']);
    expect($seenSubject)->toBe(42);

    expect($authorizer->authorize($user, 'presence-enabled-test', 'tenant-a', 'tenant-b', subjectId: 42))->toBeFalse();
    Log::shouldHaveReceived('warning')->withArgs(static function (string $message, array $ctx): bool {
        return $message === 'Presence channel authorization denied.'
            && $ctx['reason_code'] === 'tenant_mismatch'
            && $ctx['has_subject'] === true
            && ! str_contains(json_encode($ctx, JSON_THROW_ON_ERROR), 'tenant-a');
    });

    // HasEnterpriseConfig uses config defaults when optional args are omitted.
    config()->set('form-builder.reviews.lock_approved_on_changes_requested', false);
    config()->set('form-builder.partial_capture.ttl_days', 21);
    $cfg = FormConfig::fromDefaults('cfg-defaults-3c')->reviews(enabled: true)->partialCapture(enabled: true);
    expect($cfg->locksApprovedOnChangesRequested())->toBeFalse();
    expect($cfg->getPartialCaptureConfig()?->ttlDays)->toBe(21);
    config()->set('form-builder.reviews.lock_approved_on_changes_requested', true);
    config()->set('form-builder.partial_capture.ttl_days', 14);

    // PruneDraftsCommand warns on indexed_db and exits 0 with warning when handoff/partial tables are unavailable.
    config()->set('form-builder.autosave.driver', 'indexed_db');
    config()->set('form-builder.drafts.handoff_table', 'nonexistent_handoff_tbl');
    $this->app->forgetInstance(DraftHandoffStore::class);
    $this->artisan('form-builder:prune-drafts', ['--max-batches' => 5])
        ->assertSuccessful()
        ->expectsOutputToContain('indexed_db');
    config()->set('form-builder.autosave.driver', 'local_storage');
    config()->set('form-builder.drafts.handoff_table', 'form_draft_handoffs');
    $this->app->forgetInstance(DraftHandoffStore::class);
});
