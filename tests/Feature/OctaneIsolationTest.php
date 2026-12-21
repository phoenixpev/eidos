<?php

declare(strict_types=1);

use Eidos\Forms\Caching\SchemaCache;
use Eidos\Forms\Contracts\FormPluginContract;
use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Autosave\AutosavePayload;
use Eidos\Forms\Drivers\Autosave\DatabaseAutosaveDriver;
use Eidos\Forms\Drivers\Draft\DatabaseDraftDriver;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Drivers\Draft\DraftPayload;
use Eidos\Forms\Drivers\Schema\DatabaseSchemaDriver;
use Eidos\Forms\Drivers\Schema\SchemaDefinitionHydrator;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\FormBuilderServiceProvider;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Plugins\PluginRegistry;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\RoutingServiceProvider;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Translation\TranslationServiceProvider;

final class OctaneIsoPlugin implements FormPluginContract
{
    public function id(): string
    {
        return 'octane-iso-plugin';
    }

    public function register(FormBuilderRegistry $registry): void {}

    public function boot(FormBuilderRegistry $registry): void {}
}

final class OctaneIsoForm extends AbstractForm
{
    public function id(): string
    {
        return 'octane-iso-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/octane-iso-form', 'POST')
            ->schemaDriver('database')
            ->cacheable(true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('fallback_field')->label('Fallback'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function octaneIsoRequest(TestUser $user, ?string $tenantId): Request
{
    $request = Request::create('/octane-iso-form', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_octane_'.$user->id.'_'.($tenantId ?? 'global'));
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    if ($tenantId !== null) {
        $request->headers->set('X-Tenant-Id', $tenantId);
    }

    return $request;
}

/**
 * @param  list<array<string, mixed>>  $nodes
 * @return list<string>
 */
function octaneIsoFieldNames(array $nodes): array
{
    $names = [];
    foreach ($nodes as $node) {
        if (isset($node['name']) && is_string($node['name'])) {
            $names[] = $node['name'];
        }
    }

    return $names;
}

it('freezes PluginRegistry after boot and rejects post-boot register() with LogicException', function (): void {
    $bootedRegistry = app(PluginRegistry::class);
    expect($bootedRegistry->isFrozen())->toBeTrue();
    expect(static fn () => $bootedRegistry->register(new OctaneIsoPlugin))
        ->toThrow(LogicException::class);
    expect(static fn () => FormBuilder::plugin(new OctaneIsoPlugin))
        ->toThrow(LogicException::class);

    // Verify full lifecycle on a fresh unbooted container.
    $freshApp = new Application(dirname(__DIR__, 2));
    $freshApp->instance('env', 'testing');
    $freshApp->instance('config', new Repository([
        'cache' => [
            'default' => 'array',
            'stores' => [
                'array' => ['driver' => 'array'],
            ],
        ],
    ]));
    $freshApp->register(EventServiceProvider::class);
    $freshApp->register(FilesystemServiceProvider::class);
    $freshApp->register(RoutingServiceProvider::class);
    $freshApp->register(TranslationServiceProvider::class);
    $freshApp->register(CacheServiceProvider::class);
    $freshApp->register(FormBuilderServiceProvider::class);

    $freshPluginRegistry = $freshApp->make(PluginRegistry::class);
    expect($freshPluginRegistry->isFrozen())->toBeFalse();
    $freshPluginRegistry->register(new OctaneIsoPlugin);

    $freshApp->boot();

    expect($freshPluginRegistry->isFrozen())->toBeTrue();
    expect($freshPluginRegistry->has('octane-iso-plugin'))->toBeTrue();
    expect(static fn () => $freshPluginRegistry->register(new OctaneIsoPlugin))
        ->toThrow(LogicException::class);
});

it('isolates FormBuilderRegistry, SchemaCache, PluginRegistry, and database draft/autosave drivers across Tenant A -> Tenant B -> null tenant on a single worker', function (): void {
    config()->set('form-builder.cache.enabled', true);
    config()->set('form-builder.tenancy.strict', false);
    config()->set('form-builder.drafts.driver', 'database');
    config()->set('form-builder.autosave.driver', 'database');
    Cache::store('array')->flush();

    $registry = app(FormBuilderRegistry::class);
    $registry->register(OctaneIsoForm::class);
    $registry->resolveTenantUsing(static fn (?Request $request): ?string => $request?->header('X-Tenant-Id'));

    $pluginRegistry = app(PluginRegistry::class);
    expect($pluginRegistry->isFrozen())->toBeTrue();

    // Seed distinct published schemas per tenant scope (A, B, and null/global).
    $schemaDriver = new DatabaseSchemaDriver(
        connection: DB::connection(),
        hydrator: app(SchemaDefinitionHydrator::class),
    );
    $schemaDriver->save(
        formKey: 'octane-iso-form',
        definition: [['component' => 'text', 'name' => 'tenant_a_field', 'label' => 'Tenant A Only']],
        version: 1,
        tenantId: 'tenant-a',
        status: DatabaseSchemaDriver::STATUS_PUBLISHED,
    );
    $schemaDriver->save(
        formKey: 'octane-iso-form',
        definition: [['component' => 'text', 'name' => 'tenant_b_field', 'label' => 'Tenant B Only']],
        version: 1,
        tenantId: 'tenant-b',
        status: DatabaseSchemaDriver::STATUS_PUBLISHED,
    );
    $schemaDriver->save(
        formKey: 'octane-iso-form',
        definition: [['component' => 'text', 'name' => 'global_field', 'label' => 'Global Only']],
        version: 1,
        tenantId: null,
        status: DatabaseSchemaDriver::STATUS_PUBLISHED,
    );

    $user = TestUser::query()->create(['name' => 'Worker User', 'email' => 'octane-worker@test.local']);
    $ownerKey = 'user:'.$user->id;
    $sequence = [
        ['tenant' => 'tenant-a', 'field' => 'tenant_a_field', 'draftVal' => 'draft-a', 'autosaveVal' => 'auto-a'],
        ['tenant' => 'tenant-b', 'field' => 'tenant_b_field', 'draftVal' => 'draft-b', 'autosaveVal' => 'auto-b'],
        ['tenant' => null, 'field' => 'global_field', 'draftVal' => 'draft-null', 'autosaveVal' => 'auto-null'],
    ];

    $seenCacheKeys = [];
    $seenFingerprints = [];
    $seenTokens = [];
    $draftIds = [];

    foreach ($sequence as $step) {
        $tenantId = $step['tenant'];

        // Simulate Octane worker request boundary: flush scoped instances and bind new request.
        $this->app->forgetScopedInstances();
        $request = octaneIsoRequest($user, $tenantId);
        $this->app->instance('request', $request);

        // 1. PluginRegistry stays the exact same frozen singleton across requests.
        $activePluginRegistry = app(PluginRegistry::class);
        expect($activePluginRegistry)->toBe($pluginRegistry);
        expect($activePluginRegistry->isFrozen())->toBeTrue();
        expect(static fn () => $activePluginRegistry->register(new OctaneIsoPlugin))
            ->toThrow(LogicException::class);

        // 2. FormBuilderRegistry resolves tenant strictly from the active request with no prior leak.
        expect($registry->resolveTenantId($request))->toBe($tenantId);
        expect($registry->hasForm('octane-iso-form'))->toBeTrue();

        $schemaToken = $registry->schemaToken(OctaneIsoForm::class, null, $request);
        $tokenPayload = ContextSigner::verify(
            token: $schemaToken,
            request: $request,
            expectedFormKey: 'octane-iso-form',
            allowSchemaLoad: true,
            expectedTenantId: $tenantId,
        );
        expect($tokenPayload->tenantId)->toBe($tenantId);
        $seenTokens[$tenantId ?? 'null'] = $schemaToken;

        // 3. SchemaCache + SchemaSerializer serve only the active tenant's blueprint.
        $form = $registry->resolve('octane-iso-form');
        $serializer = app(SchemaSerializer::class);
        $props = $serializer->serialize($form, $request);
        $fieldNames = octaneIsoFieldNames($props['schema']);
        expect($fieldNames)->toBe([$step['field']]);

        $fingerprint = $schemaDriver->fingerprint($form, $tenantId);
        $schemaCache = app(SchemaCache::class);
        $cacheKey = $schemaCache->key(OctaneIsoForm::class, 1, app()->getLocale(), $fingerprint);
        expect($schemaCache->get(OctaneIsoForm::class, 1, app()->getLocale(), $fingerprint))->not->toBeNull();
        expect($seenCacheKeys)->not->toContain($cacheKey);
        expect($seenFingerprints)->not->toContain($fingerprint);
        $seenCacheKeys[] = $cacheKey;
        $seenFingerprints[] = $fingerprint;

        // 4. DatabaseDraftDriver & DatabaseAutosaveDriver isolate state per tenant on the same worker.
        $draftDriver = app(DraftManager::class)->driver('database');
        $autosaveDriver = app(AutosaveManager::class)->driver('database');
        expect($draftDriver)->toBeInstanceOf(DatabaseDraftDriver::class);
        expect($autosaveDriver)->toBeInstanceOf(DatabaseAutosaveDriver::class);

        $draftKey = new DraftKey('octane-iso-form', $ownerKey, null, $tenantId);
        $autosaveKey = new AutosaveKey('octane-iso-form', $ownerKey, null, $tenantId);

        // Before saving current tenant's records, prior tenants' records must NOT be visible.
        expect($draftDriver->list($draftKey))->toHaveCount(0);
        expect($autosaveDriver->find($autosaveKey))->toBeNull();

        $savedDraft = $draftDriver->save($draftKey, new DraftPayload(['marker' => $step['draftVal']]));
        $autosaveDriver->save($autosaveKey, new AutosavePayload(['marker' => $step['autosaveVal']]));
        $draftIds[$tenantId ?? 'null'] = $savedDraft->id;

        expect($draftDriver->find($draftKey, $savedDraft->id)?->payload)->toBe(['marker' => $step['draftVal']]);
        expect($autosaveDriver->find($autosaveKey)?->payload)->toBe(['marker' => $step['autosaveVal']]);
    }

    // Cross-verify after all 3 requests that every tenant kept only its own records and cached blueprint.
    $this->app->forgetScopedInstances();
    $draftDriver = app(DraftManager::class)->driver('database');
    $autosaveDriver = app(AutosaveManager::class)->driver('database');

    expect($draftDriver->find(new DraftKey('octane-iso-form', $ownerKey, null, 'tenant-a'), $draftIds['tenant-b']))->toBeNull();
    expect($draftDriver->find(new DraftKey('octane-iso-form', $ownerKey, null, 'tenant-b'), $draftIds['tenant-a']))->toBeNull();
    expect($draftDriver->find(new DraftKey('octane-iso-form', $ownerKey, null, null), $draftIds['tenant-a']))->toBeNull();

    expect($draftDriver->deleteForOwner($ownerKey, 'tenant-a'))->toBe(1);
    expect($autosaveDriver->deleteForOwner($ownerKey, 'tenant-a'))->toBe(1);

    expect($draftDriver->find(new DraftKey('octane-iso-form', $ownerKey, null, 'tenant-b'))?->payload)->toBe(['marker' => 'draft-b']);
    expect($draftDriver->find(new DraftKey('octane-iso-form', $ownerKey, null, null))?->payload)->toBe(['marker' => 'draft-null']);
    expect($autosaveDriver->find(new AutosaveKey('octane-iso-form', $ownerKey, null, 'tenant-b'))?->payload)->toBe(['marker' => 'auto-b']);
    expect($autosaveDriver->find(new AutosaveKey('octane-iso-form', $ownerKey, null, null))?->payload)->toBe(['marker' => 'auto-null']);

    // Ensure tokens issued for tenant-a cannot verify under tenant-b or null tenant.
    expect($seenTokens['tenant-a'])->not->toBe($seenTokens['tenant-b']);
    expect($seenTokens['tenant-a'])->not->toBe($seenTokens['null']);
    expect($seenTokens['tenant-b'])->not->toBe($seenTokens['null']);
});
