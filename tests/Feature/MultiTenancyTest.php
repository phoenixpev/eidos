<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Contracts\TenantResolverContract;
use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosavePayload;
use Eidos\Forms\Drivers\Autosave\CacheAutosaveDriver;
use Eidos\Forms\Drivers\Autosave\DatabaseAutosaveDriver;
use Eidos\Forms\Drivers\Draft\CacheDraftDriver;
use Eidos\Forms\Drivers\Draft\DatabaseDraftDriver;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftPayload;
use Eidos\Forms\Drivers\Draft\SessionDraftDriver;
use Eidos\Forms\Events\AutosaveSaved;
use Eidos\Forms\Events\DraftDeleted;
use Eidos\Forms\Events\DraftRestored;
use Eidos\Forms\Events\DraftSaved;
use Eidos\Forms\Events\FormSubmitted;
use Eidos\Forms\Events\TempFileUploaded;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Exceptions\InvalidUploadTokenException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Persistence\FormTransactionManager;
use Eidos\Forms\Persistence\IdempotencyStore;
use Eidos\Forms\Persistence\TempUploadStore;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\NullTenantResolver;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Tests\Fixtures\Forms\EncryptedDraftForm;
use Eidos\Forms\Tests\Fixtures\Forms\UploadForm;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

final class MultiTenancyHeaderResolver implements TenantResolverContract
{
    public function resolve(?Request $request = null): int|string|null
    {
        if ($request === null) {
            return null;
        }

        $header = $request->header('X-Tenant-ID');

        return is_string($header) ? $header : null;
    }
}

final class MultiTenancyNullCustomResolver implements TenantResolverContract
{
    public function resolve(?Request $request = null): int|string|null
    {
        return null;
    }
}

final class MultiTenancyOptionProvider implements OptionProviderContract
{
    /** @var list<array{method: string, tenantId: int|string|null}> */
    public static array $calls = [];

    public function search(OptionQuery $query): OptionCollection
    {
        $tenant = $query->context?->tenantId;
        self::$calls[] = ['method' => 'search', 'tenantId' => $tenant];

        $items = match ($tenant) {
            'tenant-a' => [new OptionItem('a-1', 'Alpha Option')],
            'tenant-b' => [new OptionItem('b-1', 'Beta Option')],
            default => [new OptionItem('global-1', 'Global Option')],
        };

        return new OptionCollection(items: $items, currentPage: 1, perPage: 20, hasMore: false, total: count($items));
    }

    public function resolveSelected(array $values, OptionContext $context): array
    {
        self::$calls[] = ['method' => 'resolveSelected', 'tenantId' => $context->tenantId];

        return array_values(array_map(
            static fn (int|string $value): OptionItem => new OptionItem($value, "Label {$context->tenantId}:{$value}"),
            $values,
        ));
    }

    public function validateValues(array $values, OptionContext $context): bool
    {
        self::$calls[] = ['method' => 'validateValues', 'tenantId' => $context->tenantId];

        $allowed = match ($context->tenantId) {
            'tenant-a' => ['a-1'],
            'tenant-b' => ['b-1'],
            default => ['global-1'],
        };

        foreach ($values as $value) {
            if (! in_array((string) $value, $allowed, true)) {
                return false;
            }
        }

        return true;
    }
}

final class MultiTenancyOptionsForm extends AbstractForm
{
    public function id(): string
    {
        return 'mt-options';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/mt-options', 'POST');
    }

    public function schema(): array
    {
        return [
            Select::make('item_id')
                ->remoteOptions(MultiTenancyOptionProvider::class)
                ->required(),
            TextInput::make('note')->label('Note'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function mtRequestFor(?TestUser $user, ?string $tenantId = null, string $sessionId = 'mt_sess_default', string $uri = '/encrypted-draft', string $method = 'GET', array $payload = []): Request
{
    $request = Request::create($uri, $method, $payload);
    $session = new Store('test', new ArraySessionHandler(120), $sessionId);
    $session->start();
    $request->setLaravelSession($session);

    if ($user !== null) {
        $request->setUserResolver(static fn (): TestUser => $user);
    }

    if ($tenantId !== null) {
        $request->headers->set('X-Tenant-ID', $tenantId);
    }

    return $request;
}

function mtUser(string $prefix = 'mt'): TestUser
{
    return TestUser::query()->create([
        'name' => 'Tenant User',
        'email' => uniqid($prefix, true).'@test.local',
    ]);
}

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    Cache::flush();
    MultiTenancyOptionProvider::$calls = [];
    UploadForm::$shouldThrowInHandle = false;
    UploadForm::$lastHandledData = null;

    config()->set('form-builder.tenancy.resolver', NullTenantResolver::class);
    config()->set('form-builder.tenancy.strict', false);
    config()->set('form-builder.tenancy.allow_stateless_signed_previews', false);
    FormBuilder::resolveTenantUsing(null);
});

afterEach(function (): void {
    FormBuilder::resolveTenantUsing(null);
    config()->set('form-builder.tenancy.resolver', NullTenantResolver::class);
    config()->set('form-builder.tenancy.strict', false);
    config()->set('form-builder.tenancy.allow_stateless_signed_previews', false);
});

it('keeps config/form-builder.php tenancy section config-cache-safe and single-tenant defaults backwards compatible', function (): void {
    $tenancyConfig = config('form-builder.tenancy');
    expect($tenancyConfig)->toBe([
        'resolver' => NullTenantResolver::class,
        'strict' => false,
        'allow_stateless_signed_previews' => false,
    ]);

    foreach ($tenancyConfig as $value) {
        expect($value)->not->toBeInstanceOf(Closure::class);
    }

    $user = mtUser('single');
    $request = mtRequestFor($user);

    expect(FormBuilder::resolveTenantId($request))->toBeNull();
    expect(TenantContext::pathSegment(null))->toBeNull();
    expect(TenantContext::browserStorageScope(null))->toBeNull();

    // Byte-for-byte Phase 1 ScopeHash compatibility.
    $expectedHash = hash('sha256', json_encode(['', 'encrypted-draft', "user:{$user->id}", ''], JSON_THROW_ON_ERROR));
    expect(ScopeHash::make(null, 'encrypted-draft', "user:{$user->id}", null))->toBe($expectedHash);

    $props = EncryptedDraftForm::make()->toInertiaProps($request);
    expect($props['autosave']['storageScope'])->toBeNull();

    $payload = ContextSigner::verify($props['contextToken'], $request, 'encrypted-draft', false, null);
    expect($payload->tenantId)->toBeNull();

    // Single-tenant temp upload path stays flat with no `ts` query parameter.
    $stored = app(TempUploadStore::class)->store(
        file: UploadedFile::fake()->createWithContent('flat.txt', 'hello flat'),
        ownerKey: "user:{$user->id}",
        formId: 'upload-form',
        fieldPath: 'document',
        acceptedTypes: ['text/plain'],
    );
    expect($stored['storedPath'])->toMatch('#^form-builder/tmp/[0-9a-f-]{36}\.txt$#');
    expect($stored['previewUrl'])->not->toBeNull();
    expect((string) $stored['previewUrl'])->not->toContain('ts=');
});

it('normalizes and validates tenant identifiers and enforces strict mode', function (): void {
    expect(TenantContext::normalize(null))->toBeNull();
    expect(TenantContext::normalize(''))->toBeNull();
    expect(TenantContext::normalize('   '))->toBeNull();
    expect(TenantContext::normalize(0))->toBe('0');
    expect(TenantContext::normalize(42))->toBe('42');
    expect(TenantContext::normalize('  org-1  '))->toBe('org-1');

    expect(TenantContext::pathSegment('org-1:sub'))
        ->toBe('t_'.substr(hash('sha256', 'org-1:sub'), 0, 24))
        ->toMatch('/^t_[0-9a-f]{24}$/');

    foreach (['org/1:sub', '../escape', '_reserved'] as $invalid) {
        expect(static fn () => TenantContext::normalize($invalid))
            ->toThrow(InvalidTenantContextException::class);
        expect(static fn () => TenantContext::pathSegment($invalid))
            ->toThrow(InvalidTenantContextException::class);
    }

    $scopeA = TenantContext::browserStorageScope('tenant-a');
    $scopeB = TenantContext::browserStorageScope('tenant-b');
    expect($scopeA)->toBeString()->toHaveLength(16)->not->toContain('tenant-a');
    expect($scopeB)->toBeString()->toHaveLength(16)->not->toBe($scopeA);
    expect($scopeA)->toBe(substr(hash_hmac('sha256', 'tenant-a', (string) config('app.key')), 0, 16));

    // > 64 chars rejected.
    expect(static fn () => TenantContext::normalize(str_repeat('x', 65)))
        ->toThrow(InvalidTenantContextException::class);

    // Control characters rejected (including before trim).
    foreach (["bad\n", "bad\r", "bad\0id", "bad\x1Fid", "bad\x7Fid"] as $bad) {
        expect(static fn () => TenantContext::normalize($bad))
            ->toThrow(InvalidTenantContextException::class);
    }

    // Strict mode throws 403 invalid_tenant_context when a resolver is configured and returns null / empty string.
    config()->set('form-builder.tenancy.strict', true);
    FormBuilder::resolveTenantUsing(static fn (?Request $request = null): ?string => '');

    expect(static fn () => app(TenantContext::class)->resolve(Request::create('/')))
        ->toThrow(InvalidTenantContextException::class);

    // Custom non-null class resolver returning null also triggers strict mode.
    FormBuilder::resolveTenantUsing(null);
    config()->set('form-builder.tenancy.resolver', MultiTenancyNullCustomResolver::class);

    expect(static fn () => app(TenantContext::class)->resolve(Request::create('/')))
        ->toThrow(InvalidTenantContextException::class);

    // NullTenantResolver default is NOT an active resolver.
    config()->set('form-builder.tenancy.resolver', NullTenantResolver::class);
    expect(app(TenantContext::class)->resolve(Request::create('/')))->toBeNull();
});

it('prioritizes resolveTenantUsing closure over container binding and config class-string resolver', function (): void {
    config()->set('form-builder.tenancy.resolver', MultiTenancyHeaderResolver::class);
    $request = mtRequestFor(mtUser('prio'), 'from-header');

    expect(FormBuilder::resolveTenantId($request))->toBe('from-header');

    $this->app->bind(TenantResolverContract::class, static fn (): TenantResolverContract => new class implements TenantResolverContract
    {
        public function resolve(?Request $request = null): int|string|null
        {
            return 'from-container';
        }
    });

    expect(FormBuilder::resolveTenantId($request))->toBe('from-container');

    FormBuilder::resolveTenantUsing(static fn (?Request $req = null): string => 'from-closure');
    expect(FormBuilder::resolveTenantId($request))->toBe('from-closure');

    // Clearing the closure falls back to container binding.
    FormBuilder::resolveTenantUsing(null);
    expect(FormBuilder::resolveTenantId($request))->toBe('from-container');
});

it('threads tenantId through schemaToken, SchemaSerializer, OptionContext, validateRequest, submit, and FormSubmitted', function (): void {
    Event::fake([FormSubmitted::class]);
    config()->set('form-builder.tenancy.resolver', MultiTenancyHeaderResolver::class);

    $user = mtUser('flow');
    $reqA = mtRequestFor($user, 'tenant-a', uri: '/mt-options', method: 'GET');
    $schemaToken = FormBuilder::schemaToken(MultiTenancyOptionsForm::class, null, $reqA);
    $schemaTokenPayload = ContextSigner::verify($schemaToken, $reqA, 'mt-options', true, 'tenant-a');
    expect($schemaTokenPayload->tenantId)->toBe('tenant-a');

    // Schema serialization resolves selected options under tenant-a.
    $form = MultiTenancyOptionsForm::make();
    $props = $form->toInertiaProps($reqA);
    expect($props['autosave']['storageScope'])->toBe(TenantContext::browserStorageScope('tenant-a'));
    $formToken = $props['contextToken'];

    // Draft hydration during serialize() calls OptionProvider::resolveSelected() with tenant-a.
    $draftReq = mtRequestFor($user, 'tenant-a', uri: '/mt-options', method: 'GET');
    MultiTenancyOptionProvider::$calls = [];
    app(SchemaSerializer::class)->serialize($form, $draftReq, null, ['item_id' => 'a-1']);
    expect(MultiTenancyOptionProvider::$calls)->toContain(['method' => 'resolveSelected', 'tenantId' => 'tenant-a']);

    // Options endpoint threads tenantId into OptionContext.
    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $formToken)
        ->postJson('/_form-builder/mt-options/fields/item_id/options', ['selected' => ['a-1']])
        ->assertOk()
        ->assertJsonPath('data.0.value', 'a-1')
        ->assertJsonPath('selected.0.label', 'Label tenant-a:a-1');

    expect(MultiTenancyOptionProvider::$calls)->not->toBeEmpty();
    expect(MultiTenancyOptionProvider::$calls[0]['tenantId'])->toBe('tenant-a');

    // validateRequest threads tenantId into OptionContext.
    $validReq = mtRequestFor($user, 'tenant-a', uri: '/mt-options', method: 'POST', payload: ['item_id' => 'a-1']);
    expect(MultiTenancyOptionsForm::make()->validateRequest($validReq)['valid'])->toBeTrue();

    $wrongOptionReq = mtRequestFor($user, 'tenant-a', uri: '/mt-options', method: 'POST', payload: ['item_id' => 'b-1']);
    expect(MultiTenancyOptionsForm::make()->validateRequest($wrongOptionReq)['valid'])->toBeFalse();

    // submit threads tenantId into OptionContext and FormSubmitted event.
    $submitReq = mtRequestFor($user, 'tenant-a', uri: '/mt-options', method: 'POST', payload: ['item_id' => 'a-1', 'note' => 'ok']);
    $submitReq->headers->set('X-Form-Context-Token', $formToken);
    $result = MultiTenancyOptionsForm::make()->submit($submitReq);
    expect($result['item_id'])->toBe('a-1');

    Event::assertDispatched(FormSubmitted::class, static fn (FormSubmitted $e): bool => $e->formId === 'mt-options' && $e->tenantId === 'tenant-a');
});

it('rejects cross-tenant context token replay across all HTTP endpoints and AbstractForm::submit()', function (): void {
    config()->set('form-builder.tenancy.resolver', MultiTenancyHeaderResolver::class);

    $user = mtUser('replay');
    $reqA = mtRequestFor($user, 'tenant-a');
    $tokenA = EncryptedDraftForm::make()->toInertiaProps($reqA)['contextToken'];
    $schemaTokenA = FormBuilder::schemaToken(EncryptedDraftForm::class, null, $reqA);
    $optionsTokenA = MultiTenancyOptionsForm::make()->toInertiaProps(mtRequestFor($user, 'tenant-a', uri: '/mt-options'))['contextToken'];
    $uploadTokenA = UploadForm::make()->toInertiaProps(mtRequestFor($user, 'tenant-a', uri: '/upload-form'))['contextToken'];

    // Tenant A token presented under Tenant B -> 403 invalid_context_token.
    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $schemaTokenA)
        ->getJson('/_form-builder/encrypted-draft/schema')
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->postJson('/_form-builder/encrypted-draft/validate', ['full_name' => 'Test'])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $optionsTokenA)
        ->postJson('/_form-builder/mt-options/fields/item_id/options', [])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->getJson('/_form-builder/encrypted-draft/drafts')
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->postJson('/_form-builder/encrypted-draft/autosave', ['values' => ['full_name' => 'x']])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $uploadTokenA)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent('x.txt', 'x'),
        ])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    // Tenant A token presented with null tenant -> 403 invalid_context_token.
    $this->actingAs($user)
        ->withoutHeader('X-Tenant-ID')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->getJson('/_form-builder/encrypted-draft/drafts')
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    // Single-tenant null token presented under Tenant A -> 403 invalid_context_token.
    $nullToken = EncryptedDraftForm::make()->toInertiaProps(mtRequestFor($user, null))['contextToken'];
    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $nullToken)
        ->getJson('/_form-builder/encrypted-draft/drafts')
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    // Direct AbstractForm::submit() also rejects cross-tenant replay.
    $submitReqB = mtRequestFor($user, 'tenant-b', method: 'POST', payload: ['full_name' => 'Bob']);
    $submitReqB->headers->set('X-Form-Context-Token', $tokenA);
    expect(static fn () => EncryptedDraftForm::make()->submit($submitReqB))
        ->toThrow(InvalidContextTokenException::class);

    // Strict mode returns 403 invalid_tenant_context JSON in VerifyFormContextToken.
    config()->set('form-builder.tenancy.strict', true);
    $this->actingAs($user)
        ->withoutHeader('X-Tenant-ID')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->getJson('/_form-builder/encrypted-draft/drafts')
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_tenant_context');
});

it('isolates database drafts, UUID collisions, field encryption ciphertexts, and DraftRestored events across tenants', function (): void {
    Event::fake([DraftSaved::class, DraftRestored::class, DraftDeleted::class]);
    config()->set('form-builder.tenancy.resolver', MultiTenancyHeaderResolver::class);

    $user = mtUser('draft-iso');
    $tokenA = EncryptedDraftForm::make()->toInertiaProps(mtRequestFor($user, 'tenant-a'))['contextToken'];
    $tokenB = EncryptedDraftForm::make()->toInertiaProps(mtRequestFor($user, 'tenant-b'))['contextToken'];

    // Tenant A saves encrypted draft.
    $createdA = $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->postJson('/_form-builder/encrypted-draft/drafts', [
            'label' => 'Tenant A Draft',
            'values' => [
                'full_name' => 'Alice A',
                'tax_id' => 'TAX-TENANT-A',
            ],
        ])
        ->assertCreated();
    $draftIdA = (string) $createdA->json('draft.id');

    Event::assertDispatched(DraftSaved::class, static fn (DraftSaved $e): bool => $e->draftId === $draftIdA && $e->tenantId === 'tenant-a');

    // Tenant B cannot list, show, or delete Tenant A's draft (404).
    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenB)
        ->getJson('/_form-builder/encrypted-draft/drafts')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenB)
        ->getJson("/_form-builder/encrypted-draft/drafts/{$draftIdA}")
        ->assertNotFound();

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenB)
        ->deleteJson("/_form-builder/encrypted-draft/drafts/{$draftIdA}")
        ->assertNotFound();

    // Tenant B saving with Tenant A's draftId MUST allocate a new UUID without overwriting Tenant A.
    $createdB = $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenB)
        ->postJson('/_form-builder/encrypted-draft/drafts', [
            'draftId' => $draftIdA,
            'label' => 'Tenant B Attempt',
            'values' => [
                'full_name' => 'Bob B',
                'tax_id' => 'TAX-TENANT-B',
            ],
        ])
        ->assertCreated();
    $draftIdB = (string) $createdB->json('draft.id');
    expect($draftIdB)->not->toBe($draftIdA);

    // Tenant A's row remains untouched and restores with DraftRestored::$tenantId === 'tenant-a'.
    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->getJson("/_form-builder/encrypted-draft/drafts/{$draftIdA}")
        ->assertOk()
        ->assertJsonPath('draft.values.full_name', 'Alice A')
        ->assertJsonPath('draft.values.tax_id', 'TAX-TENANT-A');

    Event::assertDispatched(DraftRestored::class, static fn (DraftRestored $e): bool => $e->draftId === $draftIdA && $e->tenantId === 'tenant-a');

    // Copying Tenant A's ciphertext envelope into Tenant B's draft row MUST decrypt to null.
    $rawPayloadA = json_decode((string) DB::table('form_drafts')->where('id', $draftIdA)->value('payload'), true);
    $rawPayloadB = json_decode((string) DB::table('form_drafts')->where('id', $draftIdB)->value('payload'), true);
    $rawPayloadB['tax_id'] = $rawPayloadA['tax_id'];
    DB::table('form_drafts')->where('id', $draftIdB)->update(['payload' => json_encode($rawPayloadB, JSON_THROW_ON_ERROR)]);

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenB)
        ->getJson("/_form-builder/encrypted-draft/drafts/{$draftIdB}")
        ->assertOk()
        ->assertJsonPath('draft.values.tax_id', null);

    // Deleting Tenant A's draft emits DraftDeleted::$tenantId === 'tenant-a'.
    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->deleteJson("/_form-builder/encrypted-draft/drafts/{$draftIdA}")
        ->assertNoContent();

    Event::assertDispatched(DraftDeleted::class, static fn (DraftDeleted $e): bool => $e->draftId === $draftIdA && $e->tenantId === 'tenant-a');
});

it('isolates draft and autosave drivers (DB, cache, session) and emits tenantId on all driver events', function (): void {
    Event::fake([DraftSaved::class, DraftDeleted::class, AutosaveSaved::class]);

    $keyA = new DraftKey(formKey: 'f1', ownerKey: 'user:1', tenantId: 'tenant-a');
    $keyB = new DraftKey(formKey: 'f1', ownerKey: 'user:1', tenantId: 'tenant-b');
    $payload = new DraftPayload(payload: ['x' => 1], version: 1);

    // DatabaseDraftDriver
    $dbDraft = new DatabaseDraftDriver(DB::connection(), 'form_drafts', 30);
    $recDbA = $dbDraft->save($keyA, $payload);
    expect($dbDraft->find($keyB, $recDbA->id))->toBeNull();
    $dbDraft->delete($keyA, $recDbA->id);

    // CacheDraftDriver
    /** @var CacheRepository $cacheRepo */
    $cacheRepo = Cache::store();
    $cacheDraft = new CacheDraftDriver($cacheRepo, 30);
    $recCacheA = $cacheDraft->save($keyA, $payload);
    expect($cacheDraft->find($keyB, $recCacheA->id))->toBeNull();
    $cacheDraft->delete($keyA, $recCacheA->id);

    // SessionDraftDriver
    $session = new Store('mt', new ArraySessionHandler(120), 'sess_mt_drivers');
    $session->start();
    $sessionDraft = new SessionDraftDriver($session, 30);
    $recSessA = $sessionDraft->save($keyA, $payload);
    expect($sessionDraft->find($keyB, $recSessA->id))->toBeNull();
    $sessionDraft->delete($keyA, $recSessA->id);

    // DatabaseAutosaveDriver & CacheAutosaveDriver
    $autoA = new AutosaveKey(formKey: 'f1', ownerKey: 'user:1', tenantId: 'tenant-a');
    $autoB = new AutosaveKey(formKey: 'f1', ownerKey: 'user:1', tenantId: 'tenant-b');
    $autoPayload = new AutosavePayload(payload: ['x' => 2], version: 1);

    $dbAuto = new DatabaseAutosaveDriver(DB::connection(), 'form_autosaves', 72);
    $dbAuto->save($autoA, $autoPayload);
    expect($dbAuto->find($autoB))->toBeNull();

    $cacheAuto = new CacheAutosaveDriver($cacheRepo, 72);
    $cacheAuto->save($autoA, $autoPayload);
    expect($cacheAuto->find($autoB))->toBeNull();

    Event::assertDispatchedTimes(DraftSaved::class, 3);
    Event::assertDispatchedTimes(DraftDeleted::class, 3);
    Event::assertDispatchedTimes(AutosaveSaved::class, 2);
    Event::assertDispatched(DraftSaved::class, static fn (DraftSaved $e): bool => $e->tenantId === 'tenant-a');
    Event::assertDispatched(DraftDeleted::class, static fn (DraftDeleted $e): bool => $e->tenantId === 'tenant-a');
    Event::assertDispatched(AutosaveSaved::class, static fn (AutosaveSaved $e): bool => $e->tenantId === 'tenant-a');
});

it('isolates guest sessions across tenants', function (): void {
    config()->set('form-builder.tenancy.resolver', MultiTenancyHeaderResolver::class);

    $reqA = mtRequestFor(null, 'tenant-a', sessionId: 'shared_guest_session');
    $reqB = mtRequestFor(null, 'tenant-b', sessionId: 'shared_guest_session');

    $tokenA = EncryptedDraftForm::make()->toInertiaProps($reqA)['contextToken'];
    $tokenB = EncryptedDraftForm::make()->toInertiaProps($reqB)['contextToken'];

    $driver = new DatabaseDraftDriver(DB::connection(), 'form_drafts', 30);
    $ownerKey = ContextSigner::resolveOwnerKey($reqA);
    $driver->save(new DraftKey('encrypted-draft', $ownerKey, null, 'tenant-a'), new DraftPayload(['full_name' => 'Guest A'], 2));

    $propsA = EncryptedDraftForm::make()->toInertiaProps($reqA);
    $propsB = EncryptedDraftForm::make()->toInertiaProps($reqB);

    expect($propsA['drafts']['availableDrafts'])->toHaveCount(1);
    expect($propsB['drafts']['availableDrafts'])->toHaveCount(0);
    expect($tokenA)->not->toBe($tokenB);
});

it('isolates temp uploads in hashed directories and enforces strict vs stateless signed preview rules (OQ #2)', function (): void {
    Event::fake([TempFileUploaded::class]);
    config()->set('form-builder.tenancy.resolver', MultiTenancyHeaderResolver::class);

    $user = mtUser('upload-mt');
    $tokenA = UploadForm::make()->toInertiaProps(mtRequestFor($user, 'tenant-a', uri: '/upload-form'))['contextToken'];
    $tokenB = UploadForm::make()->toInertiaProps(mtRequestFor($user, 'tenant-b', uri: '/upload-form'))['contextToken'];

    $resp = $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent('secret-a.txt', 'tenant a body'),
        ])
        ->assertCreated();

    $uploadToken = (string) $resp->json('token');
    $previewUrl = (string) $resp->json('previewUrl');
    $segmentA = TenantContext::pathSegment('tenant-a');
    expect($previewUrl)->toContain("ts={$segmentA}");

    $files = Storage::disk('local')->allFiles("form-builder/tmp/{$segmentA}");
    expect($files)->toHaveCount(2);

    Event::assertDispatched(TempFileUploaded::class, static fn (TempFileUploaded $e): bool => $e->token === $uploadToken && $e->tenantId === 'tenant-a');

    // Cross-tenant find/promote/delete rejected.
    $store = app(TempUploadStore::class);
    $ownerKey = "user:{$user->id}";
    expect(static fn () => $store->find($uploadToken, $ownerKey, 'upload-form', 'tenant-b'))
        ->toThrow(InvalidUploadTokenException::class);
    expect(static fn () => $store->promote($uploadToken, $ownerKey, 'upload-form', 'document', 'public', 'permanent/docs', app(FormTransactionManager::class), 'tenant-b'))
        ->toThrow(InvalidUploadTokenException::class);
    expect($store->delete($uploadToken, $ownerKey, 'upload-form', 'tenant-b'))->toBeFalse();

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenB)
        ->deleteJson("/_form-builder/upload-form/uploads/temp/{$uploadToken}")
        ->assertNotFound();

    // Default strict preview mode (allow_stateless_signed_previews = false):
    $this->withHeader('X-Tenant-ID', 'tenant-a')->get($previewUrl)->assertOk();
    $this->withHeader('X-Tenant-ID', 'tenant-b')->get($previewUrl)->assertNotFound();
    $this->withoutHeader('X-Tenant-ID')->get($previewUrl)->assertNotFound();

    config()->set('form-builder.tenancy.strict', true);
    $this->withoutHeader('X-Tenant-ID')->get($previewUrl)->assertForbidden()->assertJsonPath('error', 'invalid_tenant_context');

    // Opt-in stateless signed preview mode (allow_stateless_signed_previews = true):
    config()->set('form-builder.tenancy.allow_stateless_signed_previews', true);
    $this->withoutHeader('X-Tenant-ID')->get($previewUrl)->assertOk();
    $this->withHeader('X-Tenant-ID', 'tenant-b')->get($previewUrl)->assertNotFound();
    $this->withHeader('X-Tenant-ID', str_repeat('z', 65))->get($previewUrl)
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_tenant_context');

    // Traversal segment rejected directly.
    expect(static fn () => $store->findForPreview($uploadToken, 'upload-form', null, '../other', true))
        ->toThrow(InvalidUploadTokenException::class);

    // Expired files in tenant subdirectories are pruned recursively.
    $this->travelTo(CarbonImmutable::now('UTC')->addHours(48));
    expect($store->pruneExpired(24))->toBeGreaterThanOrEqual(1);
    expect(Storage::disk('local')->allFiles("form-builder/tmp/{$segmentA}"))->toBe([]);
});

it('isolates idempotency keys and rate limiter buckets per tenant', function (): void {
    $store = app(IdempotencyStore::class);

    // Single-tenant null keeps Phase 1 cache key format.
    expect($store->remember('idem-null', static fn (): string => 'global-value'))->toBe('global-value');
    expect(Cache::has('fb:idem:idem-null:result'))->toBeTrue();

    // Multi-tenant keys are isolated even with identical idempotency key string.
    $resA = $store->remember('shared-key', static fn (): string => 'value-a', 60, 'tenant-a');
    $resB = $store->remember('shared-key', static fn (): string => 'value-b', 60, 'tenant-b');
    expect($resA)->toBe('value-a');
    expect($resB)->toBe('value-b');

    // Rate limiter buckets include tenantId when resolved.
    config()->set('form-builder.tenancy.resolver', MultiTenancyHeaderResolver::class);
    $callback = app(RateLimiter::class)->limiter('form-builder.options');
    expect($callback)->not->toBeNull();

    $user = mtUser('rl');
    $reqA = mtRequestFor($user, 'tenant-a', uri: '/_form-builder/mt-options/fields/item_id/options');
    $reqB = mtRequestFor($user, 'tenant-b', uri: '/_form-builder/mt-options/fields/item_id/options');
    $reqNull = mtRequestFor($user, null, uri: '/_form-builder/mt-options/fields/item_id/options');

    $limitA = $callback($reqA);
    $limitB = $callback($reqB);
    $limitNull = $callback($reqNull);

    expect($limitA->key)->toBe("tenant-a|{$user->id}|global");
    expect($limitB->key)->toBe("tenant-b|{$user->id}|global");
    expect($limitNull->key)->toBe("{$user->id}|global");
});

it('supports TestableForm::forTenant() isolation and restores prior global resolver', function (): void {
    FormBuilder::resolveTenantUsing(static fn (?Request $req = null): string => 'outer-tenant');

    $user = mtUser('testable');

    $testA = FormBuilder::test(MultiTenancyOptionsForm::class)
        ->actingAs($user)
        ->forTenant('tenant-a')
        ->fill(['item_id' => 'a-1']);
    $testA->assertFieldOptionsAvailable('item_id', ['a-1']);
    $testA->submit()->assertSuccessful();

    $testB = FormBuilder::test(MultiTenancyOptionsForm::class)
        ->actingAs($user)
        ->forTenant('tenant-b')
        ->fill(['item_id' => 'a-1']);
    $testB->submit()->assertHasErrors(['item_id']);

    // Outer global resolver is restored intact.
    expect(FormBuilder::resolveTenantId(Request::create('/')))->toBe('outer-tenant');

    // Draft & autosave purge assertions respect tenant scoping.
    $draftDriver = new DatabaseDraftDriver(DB::connection(), 'form_drafts', 30);
    $autosaveDriver = new DatabaseAutosaveDriver(DB::connection(), 'form_autosaves', 72);
    $ownerKey = "user:{$user->id}";

    $draftDriver->save(new DraftKey('encrypted-draft', $ownerKey, null, 'tenant-b'), new DraftPayload(['full_name' => 'Keep B'], 2));
    $autosaveDriver->save(new AutosaveKey('encrypted-draft', $ownerKey, null, 'tenant-b'), new AutosavePayload(['full_name' => 'Keep Auto B'], 2));

    $draftFormA = FormBuilder::test(EncryptedDraftForm::class)
        ->actingAs($user)
        ->forTenant('tenant-a');
    $draftDriver->save(new DraftKey('encrypted-draft', $ownerKey, null, 'tenant-a'), new DraftPayload(['full_name' => 'Clear A'], 2));
    $autosaveDriver->save(new AutosaveKey('encrypted-draft', $ownerKey, null, 'tenant-a'), new AutosavePayload(['full_name' => 'Clear Auto A'], 2));

    $draftFormA->fill(['full_name' => 'Submitted A'])->submit()->assertSuccessful()->assertDraftCleared()->assertAutosaveCleared();

    // Tenant B's draft & autosave remain untouched.
    expect($draftDriver->list(new DraftKey('encrypted-draft', $ownerKey, null, 'tenant-b')))->toHaveCount(1);
    expect($autosaveDriver->find(new AutosaveKey('encrypted-draft', $ownerKey, null, 'tenant-b')))->not->toBeNull();

    // Invalid tenant ID rejected immediately.
    expect(static fn () => FormBuilder::test(MultiTenancyOptionsForm::class)->forTenant(str_repeat('x', 65)))
        ->toThrow(InvalidTenantContextException::class);
});
