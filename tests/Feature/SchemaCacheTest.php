<?php

declare(strict_types=1);

use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\CustomAction;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Caching\CompiledSchemaBlueprint;
use Eidos\Forms\Caching\SchemaCache;
use Eidos\Forms\Contracts\FeatureFlagResolverContract;
use Eidos\Forms\Drivers\Schema\PhpSchemaDriver;
use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;

final class SchemaCacheUserFlagResolver implements FeatureFlagResolverContract
{
    public function active(string $feature, mixed $scope = null): bool
    {
        if ($feature !== 'beta_billing') {
            return false;
        }

        return $scope instanceof TestUser && $scope->isAdmin();
    }
}

final class SchemaCacheValidFormulaForm extends AbstractForm
{
    public function id(): string
    {
        return 'schema-cache-valid';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/schema-cache-valid', 'POST')
            ->computedVariable('tax_rate', '0.1 + 0.05');
    }

    public function schema(): array
    {
        return [
            NumberInput::make('qty')->label('Qty')->default(2),
            NumberInput::make('price')->label('Price')->default(50),
            NumberInput::make('total')->label('Total')->formula('qty * price'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class SchemaCacheInvalidFormulaForm extends AbstractForm
{
    public function id(): string
    {
        return 'schema-cache-invalid-formula';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/schema-cache-invalid-formula', 'POST')
            ->computedVariable('bad_var', '1 +');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->default('Demo'),
            NumberInput::make('total')->label('Total')->formula('invalid +'),
            NumberInput::make('suggested')->label('Suggested')->defaultFromFormula('2 *'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class SchemaCacheScopedIsolationForm extends AbstractForm
{
    public function id(): string
    {
        return 'schema-cache-isolation';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/schema-cache-isolation', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title'),
            TextInput::make('admin_secret')
                ->label('Admin Secret')
                ->canSee(static fn (array $ctx): bool => ($ctx['user'] ?? null) instanceof TestUser && $ctx['user']->isAdmin()),
            Section::make('Beta Billing', 'beta_panel')
                ->whenFeature('beta_billing')
                ->schema([
                    TextInput::make('beta_code')->label('Beta Code'),
                ]),
        ];
    }

    public function beforeFill(array $data): array
    {
        return [
            ...$data,
            'title' => 'Public Title',
            'admin_secret' => 'TOP-SECRET-ADMIN',
            'beta_code' => 'BETA-ONLY-CODE',
        ];
    }

    public function actions(): ActionArea
    {
        return ActionArea::make()->actions([
            SubmitAction::make(),
            CustomAction::make('admin_action', 'Admin Action')
                ->canSee(static fn (array $ctx): bool => ($ctx['user'] ?? null) instanceof TestUser && $ctx['user']->isAdmin())
                ->whenFeature('beta_billing'),
        ]);
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class SchemaCacheOptInForm extends AbstractForm
{
    public function id(): string
    {
        return 'schema-cache-opt-in';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/schema-cache-opt-in', 'POST')
            ->cacheable(true)
            ->computedVariable('opt_in_var', '1 +');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->default('Opt In'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class SchemaCacheOptOutForm extends AbstractForm
{
    public function id(): string
    {
        return 'schema-cache-opt-out';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/schema-cache-opt-out', 'POST')
            ->cacheable(false)
            ->computedVariable('opt_out_var', '1 +');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->default('Opt Out'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function schemaCacheRequest(TestUser $user): Request
{
    $request = Request::create('/schema-cache', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_cache_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

/**
 * @param  list<array<string, mixed>>  $nodes
 * @return array<string, array<string, mixed>>
 */
function schemaCacheIndexNodesByName(array $nodes): array
{
    $indexed = [];
    foreach ($nodes as $node) {
        $name = $node['name'] ?? null;
        if (is_string($name) && $name !== '') {
            $indexed[$name] = $node;
        }
        $children = $node['children'] ?? null;
        if (is_array($children)) {
            /** @var list<array<string, mixed>> $children */
            $indexed = [...$indexed, ...schemaCacheIndexNodesByName($children)];
        }
    }

    return $indexed;
}

/**
 * @param  list<array{
 *     name: string,
 *     expression: string,
 *     ast: array<string, mixed>,
 *     dependencies: array{fields: list<string>, variables: list<string>},
 * }>  $computedVariables
 * @param  array<string, array{
 *     expression: string,
 *     ast: array<string, mixed>,
 *     dependencies: array{fields: list<string>, variables: list<string>},
 * }>  $formulaAsts
 */
function schemaCacheSeedBlueprint(SchemaCache $cache, AbstractForm $form, array $computedVariables = [], array $formulaAsts = []): CompiledSchemaBlueprint
{
    $fingerprint = (new PhpSchemaDriver)->fingerprint($form, null);
    $locale = app()->getLocale();
    $nodes = [['nodeType' => 'field', 'component' => 'text', 'name' => 'title', 'path' => 'title']];

    $blueprint = new CompiledSchemaBlueprint(
        nodes: $nodes,
        computedVariables: $computedVariables,
        formulaAsts: $formulaAsts,
        conditionAsts: [],
        driverFingerprint: $fingerprint,
        formClass: $form::class,
        formKey: $form->id(),
        version: $form->version(),
        locale: $locale,
        schemaHash: CompiledSchemaBlueprint::computeSchemaHash($nodes, $computedVariables, $formulaAsts),
    );

    $cache->put($blueprint);

    return $blueprint;
}

it('compiles and stores static CompiledSchemaBlueprint in the cache and skips FormulaParser::parse() on cache hit', function (): void {
    config()->set('form-builder.cache.enabled', true);
    $cache = app(SchemaCache::class);
    $serializer = app(SchemaSerializer::class);
    $user = TestUser::query()->create(['name' => 'Cache User', 'email' => 'cache1@test.local']);

    // Valid form compiles and persists a runtime-data-free blueprint.
    $validForm = new SchemaCacheValidFormulaForm;
    $first = $serializer->serialize($validForm, schemaCacheRequest($user));
    $fingerprint = (new PhpSchemaDriver)->fingerprint($validForm, null);
    $stored = $cache->get($validForm::class, $validForm->version(), app()->getLocale(), $fingerprint);

    expect($stored)->toBeInstanceOf(CompiledSchemaBlueprint::class);
    expect($stored->formulaAsts)->toHaveKey('total');
    expect($stored->computedVariables)->toHaveCount(1);
    expect(CompiledSchemaBlueprint::hasForbiddenRuntimeData($stored->toArray()))->toBeFalse();
    expect($first['computedVariables'][0]['name'])->toBe('tax_rate');

    // Cold miss on syntactically invalid formula invokes FormulaParser::parse() and throws.
    $invalidForm = new SchemaCacheInvalidFormulaForm;
    expect(static fn () => $serializer->serialize($invalidForm, schemaCacheRequest($user)))
        ->toThrow(FormulaException::class);

    // Pre-seeded blueprint causes cache hit that bypasses FormulaParser::parse() completely.
    schemaCacheSeedBlueprint(
        cache: $cache,
        form: $invalidForm,
        computedVariables: [[
            'name' => 'bad_var',
            'expression' => '1 +',
            'ast' => ['type' => 'literal', 'value' => 99],
            'dependencies' => ['fields' => [], 'variables' => []],
        ]],
        formulaAsts: [
            'total' => [
                'expression' => 'invalid +',
                'ast' => ['type' => 'literal', 'value' => 42],
                'dependencies' => ['fields' => [], 'variables' => []],
            ],
            'suggested.__defaultFrom' => [
                'expression' => '2 *',
                'ast' => ['type' => 'literal', 'value' => 7],
                'dependencies' => ['fields' => [], 'variables' => []],
            ],
        ],
    );

    $cachedProps = $serializer->serialize($invalidForm, schemaCacheRequest($user));
    $nodesByName = schemaCacheIndexNodesByName($cachedProps['schema']);

    expect($cachedProps['computedVariables'][0]['ast'])->toBe(['type' => 'literal', 'value' => 99]);
    expect($nodesByName['total']['formula']['ast'])->toBe(['type' => 'literal', 'value' => 42]);
    expect($nodesByName['suggested']['defaultFrom']['ast'])->toBe(['type' => 'literal', 'value' => 7]);
});

it('isolates canSee(false) and whenFeature(false) per user even when sharing the exact same cached blueprint', function (): void {
    config()->set('form-builder.cache.enabled', true);
    config()->set('form-builder.features.resolver', SchemaCacheUserFlagResolver::class);
    $this->app->forgetScopedInstances();

    $admin = TestUser::query()->create(['name' => 'Admin', 'email' => 'cache-admin@test.local', 'role' => 'admin']);
    $viewer = TestUser::query()->create(['name' => 'Viewer', 'email' => 'cache-viewer@test.local', 'role' => 'user']);
    $cache = app(SchemaCache::class);
    $serializer = app(SchemaSerializer::class);
    $form = new SchemaCacheScopedIsolationForm;

    $fingerprint = (new PhpSchemaDriver)->fingerprint($form, null);
    $sharedKey = $cache->key($form::class, $form->version(), app()->getLocale(), $fingerprint);

    // Admin warms the cache first.
    $adminProps = $serializer->serialize($form, schemaCacheRequest($admin));
    $adminNodes = schemaCacheIndexNodesByName($adminProps['schema']);
    expect($adminNodes)->toHaveKeys(['title', 'admin_secret', 'beta_panel', 'beta_code']);
    expect($adminProps['initialValues']['admin_secret'])->toBe('TOP-SECRET-ADMIN');
    expect($adminProps['initialValues']['beta_code'])->toBe('BETA-ONLY-CODE');
    expect(array_column($adminProps['actions']['items'], 'name'))->toContain('admin_action');
    expect(Cache::store('array')->has($sharedKey))->toBeTrue();

    // Viewer hits the exact same cache key, yet restricted fields/values/actions are stripped.
    $viewerProps = $serializer->serialize($form, schemaCacheRequest($viewer));
    $viewerNodes = schemaCacheIndexNodesByName($viewerProps['schema']);
    $viewerJson = json_encode($viewerProps, JSON_THROW_ON_ERROR);

    expect($viewerNodes)->toHaveKey('title');
    expect($viewerNodes)->not->toHaveKey('admin_secret');
    expect($viewerNodes)->not->toHaveKey('beta_panel');
    expect($viewerNodes)->not->toHaveKey('beta_code');
    expect($viewerProps['initialValues'])->toHaveKey('title', 'Public Title');
    expect($viewerProps['initialValues'])->not->toHaveKey('admin_secret');
    expect($viewerProps['initialValues'])->not->toHaveKey('beta_code');
    expect(array_column($viewerProps['actions']['items'], 'name'))->not->toContain('admin_action');
    expect($viewerJson)->not->toContain('TOP-SECRET-ADMIN');
    expect($viewerJson)->not->toContain('BETA-ONLY-CODE');

    // Reverse warming order (viewer warms fresh generation, admin reads next).
    $cache->invalidateForm($form::class);
    $viewerWarm = $serializer->serialize($form, schemaCacheRequest($viewer));
    expect(schemaCacheIndexNodesByName($viewerWarm['schema']))->not->toHaveKey('admin_secret');

    $adminAfterViewer = $serializer->serialize($form, schemaCacheRequest($admin));
    expect(schemaCacheIndexNodesByName($adminAfterViewer['schema']))->toHaveKeys(['admin_secret', 'beta_panel', 'beta_code']);
    expect(array_column($adminAfterViewer['actions']['items'], 'name'))->toContain('admin_action');
});

it('rotates generation key in invalidateForm() to force recompile on tagless array store', function (): void {
    config()->set('form-builder.cache.enabled', true);
    $cache = app(SchemaCache::class);
    $serializer = app(SchemaSerializer::class);
    $user = TestUser::query()->create(['name' => 'Inv User', 'email' => 'cache-inv@test.local']);

    $invalidForm = new SchemaCacheInvalidFormulaForm;
    $otherForm = new SchemaCacheValidFormulaForm;
    $invalidFp = (new PhpSchemaDriver)->fingerprint($invalidForm, null);
    $otherFp = (new PhpSchemaDriver)->fingerprint($otherForm, null);

    schemaCacheSeedBlueprint(
        cache: $cache,
        form: $invalidForm,
        computedVariables: [[
            'name' => 'bad_var',
            'expression' => '1 +',
            'ast' => ['type' => 'literal', 'value' => 1],
            'dependencies' => ['fields' => [], 'variables' => []],
        ]],
        formulaAsts: [
            'total' => [
                'expression' => 'invalid +',
                'ast' => ['type' => 'literal', 'value' => 42],
                'dependencies' => ['fields' => [], 'variables' => []],
            ],
            'suggested.__defaultFrom' => [
                'expression' => '2 *',
                'ast' => ['type' => 'literal', 'value' => 7],
                'dependencies' => ['fields' => [], 'variables' => []],
            ],
        ],
    );
    schemaCacheSeedBlueprint($cache, $otherForm);

    $oldInvalidKey = $cache->key($invalidForm::class, $invalidForm->version(), app()->getLocale(), $invalidFp);
    $oldOtherKey = $cache->key($otherForm::class, $otherForm->version(), app()->getLocale(), $otherFp);
    $oldFrenchKey = $cache->key($invalidForm::class, $invalidForm->version(), 'fr', $invalidFp);

    // Works on cache hit before invalidation.
    expect($serializer->serialize($invalidForm, schemaCacheRequest($user))['computedVariables'][0]['ast'])
        ->toBe(['type' => 'literal', 'value' => 1]);

    $cache->invalidateForm($invalidForm::class);

    $newInvalidKey = $cache->key($invalidForm::class, $invalidForm->version(), app()->getLocale(), $invalidFp);
    $newFrenchKey = $cache->key($invalidForm::class, $invalidForm->version(), 'fr', $invalidFp);
    $newOtherKey = $cache->key($otherForm::class, $otherForm->version(), app()->getLocale(), $otherFp);

    // Generation rotation orphans old keys across locales without affecting other forms.
    expect($newInvalidKey)->not->toBe($oldInvalidKey);
    expect($newFrenchKey)->not->toBe($oldFrenchKey);
    expect(Cache::store('array')->has($oldInvalidKey))->toBeTrue();
    expect($cache->get($invalidForm::class, $invalidForm->version(), app()->getLocale(), $invalidFp))->toBeNull();
    expect($newOtherKey)->toBe($oldOtherKey);
    expect($cache->get($otherForm::class, $otherForm->version(), app()->getLocale(), $otherFp))->not->toBeNull();

    // Next serialize recompiles and invokes FormulaParser::parse(), which throws.
    expect(static fn () => $serializer->serialize($invalidForm, schemaCacheRequest($user)))
        ->toThrow(FormulaException::class);
});

it('rejects corrupted payloads, version mismatches, and forbidden runtime keys in CompiledSchemaBlueprint::fromArray()', function (array $payload): void {
    expect(CompiledSchemaBlueprint::fromArray($payload))->toBeNull();
})->with(static function (): array {
    $valid = [
        'blueprintVersion' => CompiledSchemaBlueprint::BLUEPRINT_VERSION,
        'nodes' => [['nodeType' => 'field', 'component' => 'text', 'name' => 'title', 'path' => 'title']],
        'computedVariables' => [],
        'formulaAsts' => [],
        'conditionAsts' => [],
        'driverFingerprint' => 'fp-1',
        'formClass' => SchemaCacheValidFormulaForm::class,
        'formKey' => 'schema-cache-valid',
        'version' => 1,
        'locale' => 'en',
        'schemaHash' => 'hash-1',
    ];

    $cases = [
        'empty array' => [[]],
        'missing nodes' => [array_diff_key($valid, ['nodes' => true])],
        'blueprint version mismatch' => [[...$valid, 'blueprintVersion' => 999]],
        'blueprint version wrong type' => [[...$valid, 'blueprintVersion' => '1']],
        'invalid form version zero' => [[...$valid, 'version' => 0]],
        'non-list nodes' => [[...$valid, 'nodes' => ['title' => ['name' => 'title']]]],
        'malformed formulaAsts' => [[...$valid, 'formulaAsts' => ['total' => ['expression' => '1']]]],
        'malformed computedVariables' => [[...$valid, 'computedVariables' => [['name' => 'x']]]],
        'nested hydratedSelected in remote' => [[...$valid, 'nodes' => [['name' => 'sel', 'remote' => ['hydratedSelected' => [['value' => 1, 'label' => 'Secret']]]]]]],
        'nested forbidden key in block schema' => [[...$valid, 'nodes' => [['name' => 'b', 'blocks' => [['schema' => [['name' => 'x', 'canSee' => true]]]]]]]],
    ];

    foreach (['contextToken', 'initialValues', 'readOnlyValues', 'availableDrafts', 'pendingRestore', 'hydratedSelected', 'canSee', 'canEdit', 'whenFeature', 'unlessFeature', 'user', 'auth'] as $forbiddenKey) {
        $cases["top-level forbidden {$forbiddenKey}"] = [[...$valid, $forbiddenKey => 'leaked']];
    }

    return $cases;
});

it('rejects tainted blueprints in SchemaCache::put() and evicts corrupted entries on get()', function (): void {
    config()->set('form-builder.cache.enabled', true);
    $cache = app(SchemaCache::class);

    $tainted = new CompiledSchemaBlueprint(
        nodes: [['nodeType' => 'field', 'name' => 'secret', 'canSee' => false]],
        computedVariables: [],
        formulaAsts: [],
        conditionAsts: [],
        driverFingerprint: 'fp-tainted',
        formClass: SchemaCacheValidFormulaForm::class,
        formKey: 'schema-cache-valid',
        version: 1,
        locale: 'en',
        schemaHash: 'hash-tainted',
    );

    expect(static fn () => $cache->put($tainted))->toThrow(InvalidArgumentException::class);

    $key = $cache->key(SchemaCacheValidFormulaForm::class, 1, 'en', 'fp-corrupt');
    Cache::store('array')->put($key, ['corrupt' => true], 3600);

    expect($cache->get(SchemaCacheValidFormulaForm::class, 1, 'en', 'fp-corrupt'))->toBeNull();
    expect(Cache::store('array')->has($key))->toBeFalse();
});

it('honors per-form cacheable(true) when global cache is disabled and cacheable(false) when global cache is enabled', function (): void {
    $serializer = app(SchemaSerializer::class);
    $user = TestUser::query()->create(['name' => 'Override User', 'email' => 'cache-override@test.local']);
    $enabledCache = new SchemaCache(app('cache'), config(), enabled: true);

    // Global cache disabled + per-form cacheable(true) => caches and hits blueprint.
    config()->set('form-builder.cache.enabled', false);
    $optInForm = new SchemaCacheOptInForm;
    schemaCacheSeedBlueprint($enabledCache, $optInForm, [[
        'name' => 'opt_in_var',
        'expression' => '1 +',
        'ast' => ['type' => 'literal', 'value' => 55],
        'dependencies' => ['fields' => [], 'variables' => []],
    ]]);

    $optInProps = $serializer->serialize($optInForm, schemaCacheRequest($user));
    expect($optInProps['computedVariables'][0]['ast'])->toBe(['type' => 'literal', 'value' => 55]);

    // Global cache enabled + per-form cacheable(false) => bypasses cache and runs FormulaParser::parse().
    config()->set('form-builder.cache.enabled', true);
    $optOutForm = new SchemaCacheOptOutForm;
    schemaCacheSeedBlueprint($enabledCache, $optOutForm, [[
        'name' => 'opt_out_var',
        'expression' => '1 +',
        'ast' => ['type' => 'literal', 'value' => 88],
        'dependencies' => ['fields' => [], 'variables' => []],
    ]]);

    expect(static fn () => $serializer->serialize($optOutForm, schemaCacheRequest($user)))
        ->toThrow(FormulaException::class);
});

it('prevents stale blueprint writes when invalidateForm() rotates generation during remember() compilation', function (): void {
    config()->set('form-builder.cache.enabled', true);
    $cache = app(SchemaCache::class);
    $form = new SchemaCacheValidFormulaForm;
    $fp = (new PhpSchemaDriver)->fingerprint($form, null);
    $locale = app()->getLocale();
    $oldKey = $cache->key($form::class, 1, $locale, $fp);

    $staleBlueprint = new CompiledSchemaBlueprint(
        nodes: [['nodeType' => 'field', 'component' => 'text', 'name' => 'stale', 'path' => 'stale']],
        computedVariables: [],
        formulaAsts: [],
        conditionAsts: [],
        driverFingerprint: $fp,
        formClass: $form::class,
        formKey: $form->id(),
        version: 1,
        locale: $locale,
        schemaHash: CompiledSchemaBlueprint::computeSchemaHash([['nodeType' => 'field', 'component' => 'text', 'name' => 'stale', 'path' => 'stale']]),
    );

    $result = $cache->remember(
        formClass: $form::class,
        version: 1,
        locale: $locale,
        driverFingerprint: $fp,
        compiler: static function () use ($cache, $form, $staleBlueprint): CompiledSchemaBlueprint {
            // Simulate concurrent invalidation while compilation is in flight.
            $cache->invalidateForm($form::class);

            return $staleBlueprint;
        },
    );

    expect($result)->toBe($staleBlueprint);
    $newKey = $cache->key($form::class, 1, $locale, $fp);
    expect($newKey)->not->toBe($oldKey);
    // Stale entry was written only under the orphaned generation, never the new generation.
    expect($cache->get($form::class, 1, $locale, $fp))->toBeNull();
    expect(Cache::store('array')->has($oldKey))->toBeTrue();
    expect(Cache::store('array')->has($newKey))->toBeFalse();
});

it('reuses container-bound SchemaCache with forceEnabled when cacheable(true) overrides disabled global cache', function (): void {
    config()->set('form-builder.cache.enabled', false);
    $this->app->forgetScopedInstances();

    $spyCache = new SchemaCache(app('cache'), config());
    $this->app->instance(SchemaCache::class, $spyCache);

    $optInForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'schema-cache-reuse-opt-in';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/schema-cache-reuse-opt-in', 'POST')
                ->cacheable(true);
        }

        public function schema(): array
        {
            return [TextInput::make('title')->label('Title')->default('Reused')];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $user = TestUser::query()->create(['name' => 'Reuse User', 'email' => 'cache-reuse@test.local']);
    $fp = (new PhpSchemaDriver)->fingerprint($optInForm, null);
    $serializer = app(SchemaSerializer::class);
    $serializer->serialize($optInForm, schemaCacheRequest($user));

    $key = $spyCache->key($optInForm::class, 1, app()->getLocale(), $fp);
    expect(Cache::store('array')->has($key))->toBeTrue();
    expect($spyCache->isEnabled())->toBeFalse();
});
