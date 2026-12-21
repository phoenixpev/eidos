<?php

declare(strict_types=1);

use Eidos\Forms\Contracts\LookupProviderContract;
use Eidos\Forms\DataProviders\LookupContext;
use Eidos\Forms\DataProviders\LookupResult;
use Eidos\Forms\Enums\LookupTrigger;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

final class FakeAddressLookupProvider implements LookupProviderContract
{
    public static ?LookupContext $lastContext = null;

    public static mixed $lastValue = null;

    public function lookup(mixed $value, LookupContext $context): LookupResult
    {
        self::$lastValue = $value;
        self::$lastContext = $context;

        if ($value === 'MISSING') {
            return LookupResult::notFound();
        }

        if ($value === 'MISSING_CUSTOM') {
            return LookupResult::notFound('No postcode match found.');
        }

        return LookupResult::found(
            values: [
                'street' => '10 Downing Street',
                'city' => 'London',
                'county' => 'Greater London',
                'secret_field' => 'SHOULD_BE_STRIPPED',
                'readonly_auth_field' => 'SHOULD_BE_PRUNED',
                'is_admin' => true,
            ],
            meta: [
                'source' => 'fake',
                'country' => $context->dependency('country'),
                'tenant' => $context->tenantId,
            ],
        );
    }
}

final class FakeSkuLookupProvider implements LookupProviderContract
{
    public static ?LookupContext $lastContext = null;

    public static mixed $lastValue = null;

    public function lookup(mixed $value, LookupContext $context): LookupResult
    {
        self::$lastValue = $value;
        self::$lastContext = $context;

        return LookupResult::found(
            values: [
                '$.unit_price' => 42.5,
                '$.secret_margin' => 0.99,
                '../city' => 'Manchester',
                'extra_unauthorized' => 'blocked',
            ],
            meta: ['tenant' => $context->tenantId],
        );
    }
}

final class LookupTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'lookup-test-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/_test-lookup/submit', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('country')->label('Country'),
            TextInput::make('postcode')
                ->label('Postcode for {{ country | fallback:"unknown" }}')
                ->hint('Enter postcode for {{ city }}')
                ->lookup(
                    provider: FakeAddressLookupProvider::class,
                    trigger: LookupTrigger::ActionButton,
                    buttonLabel: 'Find Address',
                    mapsTo: ['street', 'city', 'secret_field', 'readonly_auth_field'],
                    overwriteDirty: false,
                    debounceMs: 300,
                    dependsOn: ['country'],
                    minChars: 2,
                ),
            TextInput::make('street')->label('Street'),
            TextInput::make('city')->label('City'),
            TextInput::make('secret_field')
                ->label('Secret')
                ->canSee(static fn (array $ctx): bool => false),
            TextInput::make('readonly_auth_field')
                ->label('Locked')
                ->canEdit(static fn (array $ctx): bool => false),
            TextInput::make('all_pruned_lookup')
                ->label('All Pruned')
                ->lookup(
                    provider: FakeAddressLookupProvider::class,
                    mapsTo: ['secret_field', 'readonly_auth_field'],
                ),
            TextInput::make('non_editable_lookup')
                ->label('Non Editable')
                ->canEdit(static fn (array $ctx): bool => false)
                ->lookup(
                    provider: FakeAddressLookupProvider::class,
                    mapsTo: ['street'],
                ),
            TextInput::make('hidden_lookup')
                ->label('Hidden Lookup')
                ->canSee(static fn (array $ctx): bool => false)
                ->lookup(
                    provider: FakeAddressLookupProvider::class,
                    mapsTo: ['street'],
                ),
            TextInput::make('plain_field')->label('Plain Field'),
            Group::make('billing')
                ->prefix('billing')
                ->canEdit(static fn (array $ctx): bool => false)
                ->schema([
                    TextInput::make('group_locked_target')->label('Group Locked'),
                ]),
            Repeater::make('items')->schema([
                TextInput::make('sku')
                    ->label('SKU')
                    ->lookup(
                        provider: FakeSkuLookupProvider::class,
                        trigger: LookupTrigger::DebouncedChange,
                        mapsTo: ['$.unit_price', '$.secret_margin', '../city'],
                    ),
                TextInput::make('unit_price')->label('Unit Price'),
                TextInput::make('secret_margin')
                    ->label('Margin')
                    ->canSee(static fn (array $ctx): bool => false),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class FailClosedLookupTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'fail-closed-lookup-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/_test-lookup-fc/submit', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('city')->label('City'),
            TextInput::make('lookup_mixed')
                ->label('Mixed')
                ->lookup(
                    provider: FakeAddressLookupProvider::class,
                    mapsTo: ['city', 'unknown_target', 'items', 'billing'],
                ),
            TextInput::make('lookup_all_invalid')
                ->label('All Invalid')
                ->lookup(
                    provider: FakeAddressLookupProvider::class,
                    mapsTo: ['unknown_target', 'items', 'billing'],
                ),
            Group::make('billing')
                ->prefix('billing')
                ->schema([
                    TextInput::make('zip')->label('ZIP'),
                ]),
            Repeater::make('items')->schema([
                TextInput::make('sku')->label('SKU'),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function lookupRequestFor(TestUser $user, ?string $tenantId = null): Request
{
    $request = Request::create('/lookup-test', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_lookup_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    if ($tenantId !== null) {
        $request->headers->set('X-Tenant-ID', $tenantId);
    }

    return $request;
}

/**
 * @param  list<array<string, mixed>>  $nodes
 * @return array<string, array<string, mixed>>
 */
function indexLookupNodesByName(array $nodes): array
{
    $indexed = [];
    foreach ($nodes as $node) {
        if (isset($node['name']) && is_string($node['name']) && $node['name'] !== '') {
            $indexed[$node['name']] = $node;
        }
        if (isset($node['children']) && is_array($node['children'])) {
            $indexed = [...$indexed, ...indexLookupNodesByName($node['children'])];
        }
    }

    return $indexed;
}

beforeEach(function (): void {
    FakeAddressLookupProvider::$lastContext = null;
    FakeAddressLookupProvider::$lastValue = null;
    FakeSkuLookupProvider::$lastContext = null;
    FakeSkuLookupProvider::$lastValue = null;
    FormBuilder::resolveTenantUsing(null);
});

afterEach(function (): void {
    FormBuilder::resolveTenantUsing(null);
});

it('returns 200 found:true filtered strictly to authorized mapsTo and threads LookupContext', function (): void {
    FormBuilder::resolveTenantUsing(static fn (?Request $request): ?string => $request?->header('X-Tenant-ID'));

    $user = TestUser::query()->create(['name' => 'Lookup User', 'email' => 'lookup-found@test.local']);
    $token = LookupTestForm::make()->toInertiaProps(lookupRequestFor($user, 'tenant-acme'))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->withHeader('X-Tenant-ID', 'tenant-acme')
        ->postJson('/_form-builder/lookup-test-form/fields/postcode/lookup', [
            'value' => 'SW1A 1AA',
            'dependencies' => ['country' => 'GB'],
        ])
        ->assertOk()
        ->assertExactJson([
            'found' => true,
            'values' => [
                'street' => '10 Downing Street',
                'city' => 'London',
            ],
            'message' => null,
            'meta' => [
                'source' => 'fake',
                'country' => 'GB',
                'tenant' => 'tenant-acme',
            ],
        ]);

    expect(FakeAddressLookupProvider::$lastValue)->toBe('SW1A 1AA');
    expect(FakeAddressLookupProvider::$lastContext)->not->toBeNull();
    expect(FakeAddressLookupProvider::$lastContext?->tenantId)->toBe('tenant-acme');
    expect(FakeAddressLookupProvider::$lastContext?->formId)->toBe('lookup-test-form');
    expect(FakeAddressLookupProvider::$lastContext?->fieldPath)->toBe('postcode');
    expect(FakeAddressLookupProvider::$lastContext?->ownerKey)->toBe("user:{$user->id}");
    expect(FakeAddressLookupProvider::$lastContext?->dependencies)->toBe(['country' => 'GB']);
    expect(FakeAddressLookupProvider::$lastContext?->mapsTo)->toBe(['street', 'city']);
    expect(FakeAddressLookupProvider::$lastContext?->user?->getAuthIdentifier())->toBe($user->id);
});

it('returns 200 found:false with default localized message or provider message', function (): void {
    $user = TestUser::query()->create(['name' => 'NotFound User', 'email' => 'lookup-miss@test.local']);
    $token = LookupTestForm::make()->toInertiaProps(lookupRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/lookup-test-form/fields/postcode/lookup', [
            'value' => 'MISSING',
        ])
        ->assertOk()
        ->assertExactJson([
            'found' => false,
            'values' => [],
            'message' => 'No matching record found.',
            'meta' => [],
        ]);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/lookup-test-form/fields/postcode/lookup', [
            'value' => 'MISSING_CUSTOM',
        ])
        ->assertOk()
        ->assertExactJson([
            'found' => false,
            'values' => [],
            'message' => 'No postcode match found.',
            'meta' => [],
        ]);
});

it('prunes unauthorized mapsTo targets in SchemaSerializer and omits uneditable or empty-mapsTo lookups', function (): void {
    $user = TestUser::query()->create(['name' => 'Prune User', 'email' => 'lookup-prune@test.local']);
    $schema = LookupTestForm::make()->toInertiaProps(lookupRequestFor($user));
    $byName = indexLookupNodesByName($schema['schema']);

    // Single-pass Answer Piping invariant: raw templates must NOT be pre-interpolated.
    expect($byName['postcode']['label'])->toBe('Postcode for {{ country | fallback:"unknown" }}');
    expect($byName['postcode']['hint'])->toBe('Enter postcode for {{ city }}');

    // Authorized mapsTo targets retained; canSee(false) and canEdit(false) pruned.
    expect($byName['postcode']['lookup'])->toBe([
        'endpoint' => '/_form-builder/lookup-test-form/fields/postcode/lookup',
        'trigger' => 'action_button',
        'buttonLabel' => 'Find Address',
        'mapsTo' => ['street', 'city'],
        'dependsOn' => ['country'],
        'overwriteDirty' => false,
        'debounceMs' => 300,
        'minChars' => 2,
    ]);

    // When all mapsTo targets fail auth, lookup is null and omitted from token.
    expect($byName['all_pruned_lookup']['lookup'])->toBeNull();

    // Non-editable field omits lookup entirely.
    expect($byName['non_editable_lookup']['lookup'])->toBeNull();

    // Repeater lookup prunes unauthorized relative target $.secret_margin.
    expect($byName['sku']['lookup']['mapsTo'])->toBe(['$.unit_price', '../city']);
    expect($byName['sku']['lookup']['endpoint'])->toBe('/_form-builder/lookup-test-form/fields/items.sku/lookup');

    $payload = ContextTokenPayload::fromArray(json_decode(Crypt::decryptString($schema['contextToken']), true, 512, JSON_THROW_ON_ERROR));
    expect(array_keys($payload->allowedLookups))->toBe(['postcode', 'items.sku']);
    expect($payload->allowedLookups['postcode']['mapsTo'])->toBe(['street', 'city']);
    expect($payload->allowedLookups['items.sku']['mapsTo'])->toBe(['$.unit_price', '../city']);
});

it('rejects missing, expired, cross-tenant, and cross-owner context tokens with 403 invalid_context_token', function (): void {
    FormBuilder::resolveTenantUsing(static fn (?Request $request): ?string => $request?->header('X-Tenant-ID'));

    $owner = TestUser::query()->create(['name' => 'Owner', 'email' => 'lookup-owner@test.local']);
    $other = TestUser::query()->create(['name' => 'Other', 'email' => 'lookup-other@test.local']);
    $token = LookupTestForm::make()->toInertiaProps(lookupRequestFor($owner, 'tenant-a'))['contextToken'];

    // Missing token.
    $this->actingAs($owner)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->postJson('/_form-builder/lookup-test-form/fields/postcode/lookup', ['value' => 'SW1A'])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    // Cross-tenant token.
    $this->actingAs($owner)
        ->withHeader('X-Form-Context-Token', $token)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->postJson('/_form-builder/lookup-test-form/fields/postcode/lookup', ['value' => 'SW1A'])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    // Cross-owner token.
    $this->actingAs($other)
        ->withHeader('X-Form-Context-Token', $token)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->postJson('/_form-builder/lookup-test-form/fields/postcode/lookup', ['value' => 'SW1A'])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    // Expired token.
    $now = Carbon::now()->getTimestamp();
    $expiredToken = ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: LookupTestForm::class,
        formId: 'lookup-test-form',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: 'tenant-a',
        ownerKey: "user:{$owner->id}",
        idempotencyKey: (string) Str::uuid(),
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: $now - 600,
        expiresAt: $now - 60,
        meta: [],
        allowedLookups: [
            'postcode' => [
                'provider' => FakeAddressLookupProvider::class,
                'mapsTo' => ['street'],
            ],
        ],
    ));

    $this->actingAs($owner)
        ->withHeader('X-Form-Context-Token', $expiredToken)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->postJson('/_form-builder/lookup-test-form/fields/postcode/lookup', ['value' => 'SW1A'])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');
});

it('rejects unregistered, canEdit(false), canSee(false), and fully-pruned lookups with 403 forbidden_lookup', function (): void {
    $user = TestUser::query()->create(['name' => 'Forbidden User', 'email' => 'lookup-forb@test.local']);
    $token = LookupTestForm::make()->toInertiaProps(lookupRequestFor($user))['contextToken'];

    foreach (['plain_field', 'non_editable_lookup', 'hidden_lookup', 'all_pruned_lookup'] as $field) {
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson("/_form-builder/lookup-test-form/fields/{$field}/lookup", ['value' => 'SW1A'])
            ->assertForbidden()
            ->assertJsonPath('error', 'forbidden_lookup');
    }
});

it('validates lookup value and dependencies payload bounds with 422', function (): void {
    $user = TestUser::query()->create(['name' => 'Validation User', 'email' => 'lookup-422@test.local']);
    $token = LookupTestForm::make()->toInertiaProps(lookupRequestFor($user))['contextToken'];

    // Non-scalar value and non-array dependencies.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/lookup-test-form/fields/postcode/lookup', [
            'value' => ['nested' => 'bad'],
            'dependencies' => 'not-an-array',
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['value', 'dependencies']]);

    // Over-length value (> 1024 UTF-8 chars).
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/lookup-test-form/fields/postcode/lookup', [
            'value' => str_repeat('a', 1025),
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['value']]);

    // Too many dependencies (> 50).
    $tooMany = [];
    for ($i = 0; $i < 51; $i++) {
        $tooMany["k{$i}"] = $i;
    }

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/lookup-test-form/fields/postcode/lookup', [
            'value' => 'SW1A',
            'dependencies' => $tooMany,
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['dependencies']]);

    // Numeric dependency key.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/lookup-test-form/fields/postcode/lookup', [
            'value' => 'SW1A',
            'dependencies' => ['bad-numeric-key'],
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['dependencies']]);
});

it('enforces 429 rate limiting on the lookup endpoint', function (): void {
    $user = TestUser::query()->create(['name' => 'Rate User', 'email' => 'lookup-429@test.local']);
    $token = LookupTestForm::make()->toInertiaProps(lookupRequestFor($user))['contextToken'];

    $bucketKey = 'lookup-429-'.$user->id.'|lookup-test-form';
    $originalLimiter = RateLimiter::limiter('form-builder.options');
    RateLimiter::for('form-builder.options', static fn (): Limit => Limit::perMinute(2)->by($bucketKey));

    try {
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson('/_form-builder/lookup-test-form/fields/postcode/lookup', ['value' => 'SW1A'])
            ->assertOk();

        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson('/_form-builder/lookup-test-form/fields/postcode/lookup', ['value' => 'SW1A'])
            ->assertOk();

        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson('/_form-builder/lookup-test-form/fields/postcode/lookup', ['value' => 'SW1A'])
            ->assertStatus(429)
            ->assertJsonPath('error', 'rate_limited');
    } finally {
        if ($originalLimiter !== null) {
            RateLimiter::for('form-builder.options', $originalLimiter);
        }
        RateLimiter::clear(md5('form-builder.options'.$bucketKey));
    }
});

it('normalizes repeater field paths like items.0.sku to items.sku and strips unauthorized targets', function (): void {
    FormBuilder::resolveTenantUsing(static fn (?Request $request): ?string => $request?->header('X-Tenant-ID'));

    $user = TestUser::query()->create(['name' => 'Repeater User', 'email' => 'lookup-rep@test.local']);
    $token = LookupTestForm::make()->toInertiaProps(lookupRequestFor($user, 'tenant-rep'))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->withHeader('X-Tenant-ID', 'tenant-rep')
        ->postJson('/_form-builder/lookup-test-form/fields/items.0.sku/lookup', [
            'value' => 'WIDGET-01',
        ])
        ->assertOk()
        ->assertExactJson([
            'found' => true,
            'values' => [
                '$.unit_price' => 42.5,
                '../city' => 'Manchester',
            ],
            'message' => null,
            'meta' => [
                'tenant' => 'tenant-rep',
            ],
        ]);

    expect(FakeSkuLookupProvider::$lastValue)->toBe('WIDGET-01');
    expect(FakeSkuLookupProvider::$lastContext?->fieldPath)->toBe('items.sku');
    expect(FakeSkuLookupProvider::$lastContext?->tenantId)->toBe('tenant-rep');
    expect(FakeSkuLookupProvider::$lastContext?->mapsTo)->toBe(['$.unit_price', '../city']);
});

it('prunes unknown and container mapsTo targets fail-closed in SchemaSerializer', function (): void {
    $user = TestUser::query()->create(['name' => 'FailClosed User', 'email' => 'lookup-fc@test.local']);
    $schema = FailClosedLookupTestForm::make()->toInertiaProps(lookupRequestFor($user));
    $byName = indexLookupNodesByName($schema['schema']);

    expect($byName['lookup_mixed']['lookup']['mapsTo'])->toBe(['city']);
    expect($byName['lookup_all_invalid']['lookup'])->toBeNull();

    $payload = ContextTokenPayload::fromArray(json_decode(Crypt::decryptString($schema['contextToken']), true, 512, JSON_THROW_ON_ERROR));
    expect(array_keys($payload->allowedLookups))->toBe(['lookup_mixed']);
    expect($payload->allowedLookups['lookup_mixed']['mapsTo'])->toBe(['city']);
});

it('normalizes consecutive numeric segments like items.0.1.sku to items.sku in LookupController', function (): void {
    $user = TestUser::query()->create(['name' => 'Nested Rep User', 'email' => 'lookup-nested-rep@test.local']);
    $token = LookupTestForm::make()->toInertiaProps(lookupRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/lookup-test-form/fields/items.0.1.sku/lookup', [
            'value' => 'NESTED-01',
        ])
        ->assertOk()
        ->assertJsonPath('found', true)
        ->assertJsonPath('values', [
            '$.unit_price' => 42.5,
            '../city' => 'Manchester',
        ]);

    expect(FakeSkuLookupProvider::$lastContext?->fieldPath)->toBe('items.sku');
});
