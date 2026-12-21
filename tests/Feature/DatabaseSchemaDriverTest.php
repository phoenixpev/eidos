<?php

declare(strict_types=1);

use Eidos\Forms\Drivers\Schema\DatabaseSchemaDriver;
use Eidos\Forms\Drivers\Schema\SchemaDefinitionHydrator;
use Eidos\Forms\Drivers\Schema\SchemaManager;
use Eidos\Forms\Exceptions\InvalidSchemaDefinitionException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DbSchemaFallbackForm extends AbstractForm
{
    public function id(): string
    {
        return 'db-schema-fallback';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/db-schema-fallback', 'POST')
            ->schemaDriver('database');
    }

    public function schema(): array
    {
        return [
            TextInput::make('php_field')->label('From PHP')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function dbSchemaDriver(bool $allowGlobalFallback = true): DatabaseSchemaDriver
{
    return new DatabaseSchemaDriver(
        connection: DB::connection(),
        hydrator: app(SchemaDefinitionHydrator::class),
        table: 'form_schema_definitions',
        allowGlobalFallback: $allowGlobalFallback,
    );
}

/**
 * @return list<array<string, mixed>>
 */
function dbSchemaNestedSections(int $totalLevels): array
{
    $node = ['component' => 'text', 'name' => 'leaf', 'label' => 'Leaf'];

    for ($level = $totalLevels - 1; $level >= 1; $level--) {
        $node = [
            'component' => 'section',
            'name' => "section_{$level}",
            'label' => "Section {$level}",
            'children' => [$node],
        ];
    }

    return [$node];
}

function dbSchemaRequest(?TestUser $user = null, ?string $tenantId = null): Request
{
    $request = Request::create('/db-schema-fallback', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_db_schema_'.($user?->id ?? 'guest'));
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

it('supports the save, find, publish, archive, and listVersions CRUD lifecycle with versioning', function (): void {
    $driver = dbSchemaDriver();

    $v1Draft = $driver->save(
        formKey: 'intake',
        definition: [
            ['component' => 'text', 'name' => 'full_name', 'label' => 'Full Name', 'required' => true],
        ],
        version: 1,
        configOverrides: ['columns' => 2],
        status: DatabaseSchemaDriver::STATUS_DRAFT,
        createdBy: 'editor-1',
    );

    expect($v1Draft['form_key'])->toBe('intake');
    expect($v1Draft['version'])->toBe(1);
    expect($v1Draft['status'])->toBe(DatabaseSchemaDriver::STATUS_DRAFT);
    expect($v1Draft['published_at'])->toBeNull();
    expect($v1Draft['created_by'])->toBe('editor-1');
    expect($v1Draft['config_overrides'])->toBe(['columns' => 2]);

    // Default find() returns published versions only.
    expect($driver->find('intake'))->toBeNull();
    expect($driver->find('intake', version: 1, status: null)['id'] ?? null)->toBe($v1Draft['id']);

    $v1Published = $driver->publish('intake', 1);
    expect($v1Published)->not->toBeNull();
    expect($v1Published['status'])->toBe(DatabaseSchemaDriver::STATUS_PUBLISHED);
    expect($v1Published['published_at'])->not->toBeNull();
    $originalPublishedAt = $v1Published['published_at'];

    expect($driver->find('intake')['version'] ?? null)->toBe(1);

    // Updating a published version preserves original published_at and rotates schema_hash.
    $v1Updated = $driver->save(
        formKey: 'intake',
        definition: [
            ['component' => 'text', 'name' => 'full_name', 'label' => 'Applicant Name', 'required' => true],
        ],
        version: 1,
        status: DatabaseSchemaDriver::STATUS_PUBLISHED,
        createdBy: 'editor-2',
    );

    expect($v1Updated['id'])->toBe($v1Draft['id']);
    expect($v1Updated['schema_hash'])->not->toBe($v1Draft['schema_hash']);
    expect($v1Updated['published_at'])->toBe($originalPublishedAt);

    // Draft v2 does not supersede published v1 until published.
    $driver->save(
        formKey: 'intake',
        definition: [
            ['component' => 'text', 'name' => 'company', 'label' => 'Company'],
        ],
        version: 2,
        status: DatabaseSchemaDriver::STATUS_DRAFT,
    );

    expect($driver->find('intake')['version'] ?? null)->toBe(1);
    expect($driver->publish('intake', 2)['status'] ?? null)->toBe(DatabaseSchemaDriver::STATUS_PUBLISHED);
    expect($driver->find('intake')['version'] ?? null)->toBe(2);

    // Archiving v2 falls back to latest remaining published version (v1) while preserving published_at.
    $v2Archived = $driver->archive('intake', 2);
    expect($v2Archived)->not->toBeNull();
    expect($v2Archived['status'])->toBe(DatabaseSchemaDriver::STATUS_ARCHIVED);
    expect($v2Archived['published_at'])->not->toBeNull();
    expect($driver->find('intake')['version'] ?? null)->toBe(1);

    // Missing versions return null.
    expect($driver->publish('intake', 99))->toBeNull();
    expect($driver->archive('intake', 99))->toBeNull();

    $allVersions = $driver->listVersions('intake');
    expect(array_column($allVersions, 'version'))->toBe([2, 1]);
    expect(array_column($driver->listVersions('intake', status: DatabaseSchemaDriver::STATUS_PUBLISHED), 'version'))->toBe([1]);
    expect(array_column($driver->listVersions('intake', status: DatabaseSchemaDriver::STATUS_ARCHIVED), 'version'))->toBe([2]);
});

it('isolates tenant overrides, respects allow_global_fallback, and prevents cross-tenant mutations', function (): void {
    $fallbackDriver = dbSchemaDriver(allowGlobalFallback: true);
    $strictDriver = dbSchemaDriver(allowGlobalFallback: false);

    $global = $fallbackDriver->save(
        formKey: 'onboarding',
        definition: [['component' => 'text', 'name' => 'global_field', 'label' => 'Global']],
        version: 1,
        tenantId: null,
        status: DatabaseSchemaDriver::STATUS_PUBLISHED,
    );

    // Tenant A falls back to global when fallback is enabled, and gets null when disabled.
    expect($fallbackDriver->find('onboarding', tenantId: 'tenant-a')['id'] ?? null)->toBe($global['id']);
    expect($strictDriver->find('onboarding', tenantId: 'tenant-a'))->toBeNull();

    // Config-level allow_global_fallback=false propagates through SchemaManager.
    config()->set('form-builder.schema.allow_global_fallback', false);
    $this->app->forgetScopedInstances();
    $configuredDriver = app(SchemaManager::class)->driver('database');
    expect($configuredDriver)->toBeInstanceOf(DatabaseSchemaDriver::class);
    expect($configuredDriver->find('onboarding', tenantId: 'tenant-a'))->toBeNull();

    // Tenant mutations targeting a version that only exists globally return null and leave global untouched.
    expect($fallbackDriver->archive('onboarding', 1, tenantId: 'tenant-a'))->toBeNull();
    expect($fallbackDriver->publish('onboarding', 1, tenantId: 'tenant-a'))->toBeNull();
    expect($fallbackDriver->find('onboarding', version: 1, tenantId: null)['status'] ?? null)
        ->toBe(DatabaseSchemaDriver::STATUS_PUBLISHED);

    // Tenant A creates its own override without affecting global or Tenant B.
    $tenantA = $fallbackDriver->save(
        formKey: 'onboarding',
        definition: [['component' => 'text', 'name' => 'tenant_a_field', 'label' => 'Tenant A']],
        version: 1,
        tenantId: 'tenant-a',
        status: DatabaseSchemaDriver::STATUS_PUBLISHED,
    );

    $tenantB = $fallbackDriver->save(
        formKey: 'onboarding',
        definition: [['component' => 'text', 'name' => 'tenant_b_field', 'label' => 'Tenant B']],
        version: 1,
        tenantId: 'tenant-b',
        status: DatabaseSchemaDriver::STATUS_PUBLISHED,
    );

    expect($fallbackDriver->find('onboarding', tenantId: 'tenant-a')['id'] ?? null)->toBe($tenantA['id']);
    expect($fallbackDriver->find('onboarding', tenantId: 'tenant-b')['id'] ?? null)->toBe($tenantB['id']);
    expect($fallbackDriver->find('onboarding', tenantId: 'tenant-c')['id'] ?? null)->toBe($global['id']);

    // Archiving Tenant A's override does not modify global or Tenant B rows.
    $fallbackDriver->archive('onboarding', 1, tenantId: 'tenant-a');

    expect($fallbackDriver->find('onboarding', version: 1, tenantId: 'tenant-a', status: null, allowGlobalFallback: false)['status'] ?? null)
        ->toBe(DatabaseSchemaDriver::STATUS_ARCHIVED);
    expect($fallbackDriver->find('onboarding', version: 1, tenantId: 'tenant-b', status: null, allowGlobalFallback: false)['schema_hash'] ?? null)
        ->toBe($tenantB['schema_hash']);
    expect($fallbackDriver->find('onboarding', version: 1, tenantId: null, status: null)['status'] ?? null)
        ->toBe(DatabaseSchemaDriver::STATUS_PUBLISHED);

    // listVersions isolates tenant rows unless includeGlobal is explicitly true (tenant ordered before global).
    $onlyTenantB = $fallbackDriver->listVersions('onboarding', tenantId: 'tenant-b', includeGlobal: false);
    expect($onlyTenantB)->toHaveCount(1);
    expect($onlyTenantB[0]['id'])->toBe($tenantB['id']);

    $withGlobal = $fallbackDriver->listVersions('onboarding', tenantId: 'tenant-b', includeGlobal: true);
    expect(array_column($withGlobal, 'id'))->toBe([$tenantB['id'], $global['id']]);
});

it('enforces single-tenant scope_hash uniqueness with no duplicate NULL tenant rows', function (): void {
    $driver = dbSchemaDriver();
    $expectedHash = ScopeHash::make(null, 'single-tenant-form', 'v1', null);

    $first = $driver->save(
        formKey: 'single-tenant-form',
        definition: [['component' => 'text', 'name' => 'first', 'label' => 'First']],
        version: 1,
        tenantId: null,
    );

    $second = $driver->save(
        formKey: 'single-tenant-form',
        definition: [['component' => 'text', 'name' => 'second', 'label' => 'Second']],
        version: 1,
        tenantId: null,
    );

    expect($second['id'])->toBe($first['id']);
    expect($second['scope_hash'])->toBe($expectedHash);

    $count = DB::table('form_schema_definitions')
        ->where('form_key', 'single-tenant-form')
        ->whereNull('tenant_id')
        ->count();
    expect($count)->toBe(1);

    // Database-level unique constraint rejects duplicate NULL-tenant insert with same scope_hash.
    expect(static function () use ($expectedHash): void {
        DB::table('form_schema_definitions')->insert([
            'id' => Str::uuid()->toString(),
            'scope_hash' => $expectedHash,
            'tenant_id' => null,
            'form_key' => 'single-tenant-form',
            'version' => 1,
            'status' => DatabaseSchemaDriver::STATUS_DRAFT,
            'schema_hash' => hash('sha256', 'dup'),
            'definition' => json_encode([['component' => 'text', 'name' => 'dup']], JSON_THROW_ON_ERROR),
            'created_at' => now('UTC')->toDateTimeString(),
            'updated_at' => now('UTC')->toDateTimeString(),
        ]);
    })->toThrow(QueryException::class);
});

it('rejects unknown components and non-NodeContract class strings in SchemaDefinitionHydrator', function (): void {
    $registry = new FormBuilderRegistry($this->app);
    $registry->registerField('evil_model', stdClass::class);
    $hydrator = new SchemaDefinitionHydrator($registry);

    expect(static fn () => $hydrator->hydrate([
        ['component' => 'nonexistent_widget', 'name' => 'x'],
    ]))->toThrow(InvalidSchemaDefinitionException::class);

    expect(static fn () => $hydrator->hydrate([
        ['component' => stdClass::class, 'name' => 'x'],
    ]))->toThrow(InvalidSchemaDefinitionException::class);

    expect(static fn () => $hydrator->hydrate([
        ['component' => TestUser::class, 'name' => 'x'],
    ]))->toThrow(InvalidSchemaDefinitionException::class);

    expect(static fn () => $hydrator->hydrate([
        ['component' => 'evil_model', 'name' => 'x'],
    ]))->toThrow(InvalidSchemaDefinitionException::class, 'NodeContract');
});

it('rejects unsafe magic and prototype-pollution keys across nodes, props, and config_overrides', function (string $unsafeKey): void {
    $hydrator = app(SchemaDefinitionHydrator::class);

    expect(static fn () => $hydrator->hydrate([
        ['component' => 'text', 'name' => 'safe_name', $unsafeKey => 'boom'],
    ]))->toThrow(InvalidSchemaDefinitionException::class);

    expect(static fn () => $hydrator->hydrate([
        ['component' => 'text', 'name' => 'safe_name', 'props' => [$unsafeKey => 'boom']],
    ]))->toThrow(InvalidSchemaDefinitionException::class);

    expect(static fn () => dbSchemaDriver()->save(
        formKey: 'unsafe-overrides',
        definition: [['component' => 'text', 'name' => 'safe_name']],
        configOverrides: ['nested' => [$unsafeKey => 'boom']],
    ))->toThrow(InvalidSchemaDefinitionException::class);

    expect(DB::table('form_schema_definitions')->where('form_key', 'unsafe-overrides')->count())->toBe(0);
})->with(['__construct', '__proto__', '__proto', 'constructor', 'prototype']);

it('allows nesting depth 12 and rejects nesting depth greater than 12', function (): void {
    $hydrator = app(SchemaDefinitionHydrator::class);

    $allowed = $hydrator->hydrate(dbSchemaNestedSections(SchemaDefinitionHydrator::MAX_DEPTH));
    expect($allowed)->toHaveCount(1);

    expect(static fn () => $hydrator->hydrate(dbSchemaNestedSections(SchemaDefinitionHydrator::MAX_DEPTH + 1)))
        ->toThrow(InvalidSchemaDefinitionException::class, 'maximum nesting depth');
});

it('rejects mismatched children, blocks, and pivotSchema definitions', function (array $definition): void {
    $hydrator = app(SchemaDefinitionHydrator::class);

    expect(static fn () => $hydrator->hydrate($definition))
        ->toThrow(InvalidSchemaDefinitionException::class);
})->with([
    'non-list root' => [[
        'component' => 'text',
        'name' => 'title',
    ]],
    'field with children' => [[
        ['component' => 'text', 'name' => 'title', 'children' => []],
    ]],
    'section with blocks' => [[
        ['component' => 'section', 'name' => 'sec', 'blocks' => []],
    ]],
    'section with pivotSchema' => [[
        ['component' => 'section', 'name' => 'sec', 'pivotSchema' => []],
    ]],
    'section with associative children' => [[
        ['component' => 'section', 'name' => 'sec', 'children' => ['a' => ['component' => 'text', 'name' => 'a']]],
    ]],
    'block_builder with non-list blocks' => [[
        ['component' => 'block_builder', 'name' => 'content', 'blocks' => ['hero' => ['type' => 'hero', 'schema' => []]]],
    ]],
    'block_builder with invalid block schema' => [[
        ['component' => 'block_builder', 'name' => 'content', 'blocks' => [['type' => 'hero', 'schema' => 'invalid']]],
    ]],
]);

it('resolves published database schema end-to-end in SchemaSerializer and falls back to PHP schema when unpublished', function (): void {
    $user = TestUser::query()->create(['name' => 'Schema User', 'email' => 'schema@test.local']);
    $serializer = app(SchemaSerializer::class);
    $driver = dbSchemaDriver();

    // No rows exist yet -> falls back cleanly to PHP schema().
    $fallbackProps = $serializer->serialize(new DbSchemaFallbackForm, dbSchemaRequest($user));
    expect(array_column($fallbackProps['schema'], 'name'))->toBe(['php_field']);

    // Draft-only row -> still falls back to PHP schema().
    $driver->save(
        formKey: 'db-schema-fallback',
        definition: [['component' => 'text', 'name' => 'draft_only_field', 'label' => 'Draft']],
        version: 1,
        status: DatabaseSchemaDriver::STATUS_DRAFT,
    );
    $draftOnlyProps = $serializer->serialize(new DbSchemaFallbackForm, dbSchemaRequest($user));
    expect(array_column($draftOnlyProps['schema'], 'name'))->toBe(['php_field']);

    // Published global row -> SchemaSerializer renders DB schema nodes.
    $driver->publish('db-schema-fallback', 1);
    $globalDbProps = $serializer->serialize(new DbSchemaFallbackForm, dbSchemaRequest($user));
    expect(array_column($globalDbProps['schema'], 'name'))->toBe(['draft_only_field']);

    // Tenant-specific published override resolves per tenant while another tenant falls back to global.
    FormBuilder::resolveTenantUsing(static function (?Request $request): ?string {
        $header = $request?->header('X-Tenant-ID');

        return is_string($header) ? $header : null;
    });
    $driver->save(
        formKey: 'db-schema-fallback',
        definition: [['component' => 'text', 'name' => 'tenant_alpha_field', 'label' => 'Alpha']],
        version: 1,
        tenantId: 'tenant-alpha',
        status: DatabaseSchemaDriver::STATUS_PUBLISHED,
    );

    $alphaProps = $serializer->serialize(new DbSchemaFallbackForm, dbSchemaRequest($user, 'tenant-alpha'));
    $betaProps = $serializer->serialize(new DbSchemaFallbackForm, dbSchemaRequest($user, 'tenant-beta'));

    expect(array_column($alphaProps['schema'], 'name'))->toBe(['tenant_alpha_field']);
    expect(array_column($betaProps['schema'], 'name'))->toBe(['draft_only_field']);
});

it('emits driver version > 1, applies allowlisted config_overrides without mutating base form config, and stores SQL published_at format', function (): void {
    $driver = dbSchemaDriver();
    $user = TestUser::query()->create(['name' => 'DB Ver User', 'email' => 'db-ver@test.local']);

    $driver->save(
        formKey: 'db-schema-fallback',
        definition: [
            ['component' => 'text', 'name' => 'title', 'label' => 'DB Title', 'required' => true],
        ],
        version: 4,
        configOverrides: [
            'columns' => 2,
            'gap' => 6,
            'density' => 'compact',
            'showProgress' => false,
            'dirtyGuard' => false,
            'evilOverride' => 'ignored',
        ],
        status: DatabaseSchemaDriver::STATUS_PUBLISHED,
    );

    $rawPublishedAt = (string) DB::table('form_schema_definitions')
        ->where('form_key', 'db-schema-fallback')
        ->where('version', 4)
        ->value('published_at');
    expect($rawPublishedAt)->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/');

    $form = new DbSchemaFallbackForm;
    $originalColumns = $form->getConfig()->getColumns();
    $request = dbSchemaRequest($user);
    $props = app(SchemaSerializer::class)->serialize($form, $request);

    expect($props['version'])->toBe(4);
    expect($props['ui']['columns'])->toBe(2);
    expect($props['ui']['gap'])->toBe(6);
    expect($props['ui']['density'])->toBe('compact');
    expect($props['ui']['showProgress'])->toBeFalse();
    expect($props['ui']['dirtyGuard'])->toBeFalse();
    // Base FormConfig instance on the form was NOT mutated.
    expect($form->getConfig()->getColumns())->toBe($originalColumns);

    $verified = ContextSigner::verify($props['contextToken'], $request, 'db-schema-fallback');
    expect($verified->version)->toBe(4);
});

it('hydrates bound model and validates/persists through published DB schema on submit()', function (): void {
    $driver = dbSchemaDriver();
    $driver->save(
        formKey: 'db-schema-fallback',
        definition: [
            ['component' => 'text', 'name' => 'title', 'label' => 'Project Title', 'required' => true],
        ],
        version: 2,
        status: DatabaseSchemaDriver::STATUS_PUBLISHED,
    );

    $user = TestUser::query()->create(['name' => 'DB Submit User', 'email' => 'db-submit@test.local']);
    $project = Project::query()->create(['title' => 'Initial DB Title', 'status' => 'draft', 'version' => 1]);

    $form = DbSchemaFallbackForm::make()->forRecord($project);
    $props = $form->toInertiaProps(dbSchemaRequest($user));

    expect($props['version'])->toBe(2);
    expect($props['initialValues']['title'])->toBe('Initial DB Title');

    $submitReq = Request::create('/db-schema-fallback', 'POST', ['title' => 'Updated Via DB Schema']);
    $submitReq->headers->set('X-Form-Context-Token', $props['contextToken']);
    $submitReq->setUserResolver(static fn (): TestUser => $user);

    $handled = $form->submit($submitReq);
    expect($handled)->toBe(['title' => 'Updated Via DB Schema']);
    expect($project->fresh()?->title)->toBe('Updated Via DB Schema');
});

it('rejects non-allowlisted relationships/disks, blocked validation rules, and empty-block MAX_NODES overflow', function (): void {
    $hydrator = app(SchemaDefinitionHydrator::class);

    // Default empty allowlists reject any relationship or disk.
    expect(static fn () => $hydrator->hydrate([
        ['component' => 'group', 'name' => 'g', 'relationship' => 'secretRelation'],
    ]))->toThrow(InvalidSchemaDefinitionException::class, 'allowlisted');

    expect(static fn () => $hydrator->hydrate([
        ['component' => 'file', 'name' => 'attachment', 'disk' => 's3_private'],
    ]))->toThrow(InvalidSchemaDefinitionException::class, 'allowlisted');

    // Blocked validation rules.
    foreach (['exists:users,email', 'unique:users,email', 'active_url'] as $blockedRule) {
        expect(static fn () => $hydrator->hydrate([
            ['component' => 'text', 'name' => 'email', 'rules' => [$blockedRule]],
        ]))->toThrow(InvalidSchemaDefinitionException::class, 'blocked');
    }

    // Empty-block MAX_NODES cap prevents unbounded empty blocks.
    $tooManyEmptyBlocks = array_fill(0, SchemaDefinitionHydrator::MAX_NODES, [
        'type' => 'empty_block',
        'schema' => [],
    ]);
    expect(static fn () => $hydrator->hydrate([
        [
            'component' => 'block_builder',
            'name' => 'blocks',
            'blocks' => $tooManyEmptyBlocks,
        ],
    ]))->toThrow(InvalidSchemaDefinitionException::class, 'maximum node count');
});
