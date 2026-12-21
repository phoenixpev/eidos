<?php

declare(strict_types=1);

use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\Config\McpConfig;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Controllers\McpController;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Mcp\McpFormServer;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

final class McpBridgeOptionProvider implements OptionProviderContract
{
    public static ?OptionContext $lastContext = null;

    public static ?OptionQuery $lastQuery = null;

    public static bool $shouldThrow = false;

    public function search(OptionQuery $query): OptionCollection
    {
        self::$lastQuery = $query;
        self::$lastContext = $query->context;

        if (self::$shouldThrow) {
            throw new RuntimeException('SENSITIVE_DB_CREDENTIAL_LEAK');
        }

        $items = [
            OptionItem::make('acme', 'Acme Corp'),
            OptionItem::make('globex', 'Globex Industries'),
        ];

        $needle = strtolower(trim($query->search));
        if ($needle !== '') {
            $items = array_values(array_filter(
                $items,
                static fn (OptionItem $item): bool => str_contains(strtolower($item->label), $needle),
            ));
        }

        return OptionCollection::make($items, currentPage: $query->page, perPage: $query->perPage, hasMore: false, total: count($items));
    }

    /**
     * @param  array<int, int|string>  $values
     * @return list<OptionItem>
     */
    public function resolveSelected(array $values, OptionContext $context): array
    {
        $map = [
            'acme' => 'Acme Corp',
            'globex' => 'Globex Industries',
        ];

        $items = [];
        foreach ($values as $value) {
            $key = (string) $value;
            if (array_key_exists($key, $map)) {
                $items[] = OptionItem::make($key, $map[$key]);
            }
        }

        return $items;
    }

    /**
     * @param  array<int, int|string>  $values
     */
    public function validateValues(array $values, OptionContext $context): bool
    {
        foreach ($values as $value) {
            if (! in_array((string) $value, ['acme', 'globex'], true)) {
                return false;
            }
        }

        return true;
    }
}

final class McpBridgeExposedForm extends AbstractForm
{
    public static bool $handleCalled = false;

    public static bool $submitCalled = false;

    public function id(): string
    {
        return 'mcp-bridge-exposed';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/api/mcp-bridge-exposed', 'POST')
            ->drafts(enabled: true, driver: 'database')
            ->exposeToMcp(true, 'Submit support intake drafts');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')
                ->label('Ticket Title')
                ->hint('Short summary of the issue')
                ->required(),
            Select::make('account_id')
                ->label('Account')
                ->hint('Search tenant accounts')
                ->remoteOptions(McpBridgeOptionProvider::class)
                ->dependsOn(['title']),
            Select::make('hidden_account_id')
                ->label('Hidden Account')
                ->canSee(false)
                ->remoteOptions(McpBridgeOptionProvider::class),
            Select::make('readonly_account_id')
                ->label('Readonly Account')
                ->readonly()
                ->remoteOptions(McpBridgeOptionProvider::class),
            Select::make('locked_account_id')
                ->label('Locked Account')
                ->canEdit(false)
                ->remoteOptions(McpBridgeOptionProvider::class),
            Select::make('beta_account_id')
                ->label('Beta Account')
                ->whenFeature('mcp_beta')
                ->remoteOptions(McpBridgeOptionProvider::class),
            TextInput::make('admin_secret')
                ->label('Admin Secret')
                ->canSee(false),
            TextInput::make('beta_field')
                ->label('Beta Field')
                ->whenFeature('mcp_beta'),
            TextInput::make('api_key')
                ->label('API Key')
                ->sensitive(),
            TextInput::make('pin_code')
                ->label('PIN Code')
                ->redacted(),
            TextInput::make('ssn')
                ->label('SSN')
                ->encrypted(),
            PasswordInput::make('password')
                ->label('Password'),
            TextInput::make('transient_code')
                ->label('Transient Code')
                ->excludeFromDrafts(),
            Group::make()
                ->prefix('billing')
                ->schema([
                    TextInput::make('city')->label('Billing City'),
                    TextInput::make('beta_vat')->label('Beta VAT')->whenFeature('mcp_beta'),
                ]),
            Repeater::make('items')
                ->schema([
                    TextInput::make('sku')->label('SKU'),
                    TextInput::make('beta_note')->label('Beta Note')->whenFeature('mcp_beta'),
                ]),
            BlockBuilder::make('sections')
                ->blocks([
                    Block::make('hero', 'Hero')
                        ->schema([
                            TextInput::make('heading')->label('Heading'),
                            TextInput::make('beta_cta')->label('Beta CTA')->whenFeature('mcp_beta'),
                        ]),
                    Block::make('beta_block', 'Beta Block')
                        ->whenFeature('mcp_beta')
                        ->schema([
                            TextInput::make('secret_block_field')->label('Secret Block Field'),
                        ]),
                ]),
        ];
    }

    public function submit(Request $request): mixed
    {
        self::$submitCalled = true;

        return parent::submit($request);
    }

    public function handle(mixed $data): mixed
    {
        self::$handleCalled = true;

        return $data;
    }
}

final class McpBridgeUnexposedForm extends AbstractForm
{
    public function id(): string
    {
        return 'mcp-bridge-unexposed';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/api/mcp-bridge-unexposed', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

/**
 * Reload package routes for the active config inside a test and return a cleanup closure.
 *
 * @return Closure(): void
 */
function reloadMcpRoutes(Router $router): Closure
{
    $originalRoutes = $router->getRoutes();
    $router->setRoutes(new RouteCollection);
    require __DIR__.'/../../routes/form-builder.php';
    $router->getRoutes()->refreshNameLookups();
    $router->getRoutes()->refreshActionLookups();

    return static function () use ($router, $originalRoutes): void {
        $router->setRoutes($originalRoutes);
        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();
    };
}

function createMcpTestUser(string $email = 'mcp-user@test.local'): TestUser
{
    return TestUser::query()->create([
        'name' => 'MCP Test User',
        'email' => $email,
    ]);
}

beforeEach(function (): void {
    McpBridgeOptionProvider::$lastContext = null;
    McpBridgeOptionProvider::$lastQuery = null;
    McpBridgeOptionProvider::$shouldThrow = false;
    McpBridgeExposedForm::$handleCalled = false;
    McpBridgeExposedForm::$submitCalled = false;

    config()->set('form-builder.features.flags', ['mcp_beta' => false]);
});

afterEach(function (): void {
    FormBuilder::resolveTenantUsing(null);
});

it('defaults MCP config to disabled with zero closures and exposes HasEnterpriseConfig MCP helpers', function (): void {
    expect(config('form-builder.mcp'))->toBe([
        'enabled' => false,
        'middleware' => ['auth'],
        'max_body_bytes' => 262_144,
        'server_name' => 'eidos-laravel-forms',
        'server_version' => '3.0.0',
    ]);
    expect(config('form-builder.security.rate_limits.mcp'))->toBe('60,1');

    $defaultConfig = FormConfig::fromDefaults('mcp-helper-default');
    expect($defaultConfig->isExposedToMcp())->toBeFalse();
    expect($defaultConfig->getMcpDescription())->toBeNull();
    expect($defaultConfig->getMcpConfig())->toBeInstanceOf(McpConfig::class);
    expect($defaultConfig->getMcpConfig()->enabled)->toBeFalse();

    $defaultConfig->exposeToMcp(true, '  Draft intake tickets  ');
    expect($defaultConfig->isExposedToMcp())->toBeTrue();
    expect($defaultConfig->getMcpDescription())->toBe('Draft intake tickets');
    expect($defaultConfig->getMcpConfig()->enabled)->toBeTrue();
    expect($defaultConfig->getMcpConfig()->description)->toBe('Draft intake tickets');

    $defaultConfig->exposeToMcp(false, '   ');
    expect($defaultConfig->isExposedToMcp())->toBeFalse();
    expect($defaultConfig->getMcpDescription())->toBeNull();
});

it('does not register POST /mcp when disabled or configured with non-boolean truthy values and enforces controller 404 guard', function (mixed $enabledValue): void {
    $router = $this->app->make(Router::class);
    config()->set('form-builder.mcp.enabled', $enabledValue);
    $restore = reloadMcpRoutes($router);

    try {
        expect(Route::has('form-builder.mcp'))->toBeFalse();
        $this->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
        ])->assertNotFound();

        $controller = $this->app->make(McpController::class);
        $request = Request::create('/_form-builder/mcp', 'POST', [], [], [], [], '{}');
        $response = $controller->__invoke($request);

        expect($response->getStatusCode())->toBe(404);
        expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
        expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    } finally {
        $restore();
    }
})->with([
    'false' => [false],
    'string true' => ['true'],
    'integer 1' => [1],
]);

it('enforces authentication (401), max body size (413), JSON-RPC errors (-32700, -32600, -32601, -32602, -32603), and security headers', function (): void {
    $router = $this->app->make(Router::class);
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(McpBridgeExposedForm::class);
    $registry->register(McpBridgeUnexposedForm::class);

    config()->set('form-builder.mcp.enabled', true);
    config()->set('form-builder.mcp.max_body_bytes', 262_144);
    $restore = reloadMcpRoutes($router);

    try {
        expect(Route::has('form-builder.mcp'))->toBeTrue();

        // Unauthenticated via route auth middleware -> 401.
        $this->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
        ])->assertUnauthorized();

        // Unauthenticated defense-in-depth guard inside McpController -> 401.
        $controller = $this->app->make(McpController::class);
        $guardResponse = $controller->__invoke(Request::create('/_form-builder/mcp', 'POST', [], [], [], [], '{}'));
        expect($guardResponse->getStatusCode())->toBe(401);
        expect((string) $guardResponse->headers->get('Cache-Control'))->toContain('no-store');
        expect($guardResponse->headers->get('X-Content-Type-Options'))->toBe('nosniff');

        $user = createMcpTestUser();

        // Oversized body (> 262_144 bytes) -> 413.
        $oversized = str_repeat('x', 262_145);
        $tooLarge = $this->actingAs($user)->call(
            'POST',
            '/_form-builder/mcp',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            $oversized,
        );
        $tooLarge->assertStatus(413)
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        expect((string) $tooLarge->headers->get('Cache-Control'))->toContain('no-store');

        // Invalid JSON -> -32700 (HTTP 400).
        $parseErr = $this->actingAs($user)->call(
            'POST',
            '/_form-builder/mcp',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            '{invalid-json',
        );
        $parseErr->assertStatus(400)
            ->assertJsonPath('jsonrpc', '2.0')
            ->assertJsonPath('error.code', McpFormServer::ERROR_PARSE)
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        expect((string) $parseErr->headers->get('Cache-Control'))->toContain('no-store');

        // Non-object JSON / invalid JSON-RPC request -> -32600 (HTTP 400).
        $this->actingAs($user)->call(
            'POST',
            '/_form-builder/mcp',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            '[]',
        )->assertStatus(400)->assertJsonPath('error.code', McpFormServer::ERROR_INVALID_REQUEST);

        $this->actingAs($user)->postJson('/_form-builder/mcp', [
            'jsonrpc' => '1.0',
            'id' => 2,
            'method' => 'tools/list',
        ])->assertStatus(400)->assertJsonPath('error.code', McpFormServer::ERROR_INVALID_REQUEST);

        // Unknown method -> -32601.
        $this->actingAs($user)->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'resources/list',
        ])->assertOk()->assertJsonPath('error.code', McpFormServer::ERROR_METHOD_NOT_FOUND);

        // Unexposed form -> -32602.
        $this->actingAs($user)->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/call',
            'params' => [
                'name' => 'forms_describe',
                'arguments' => ['formKey' => 'mcp-bridge-unexposed'],
            ],
        ])->assertOk()->assertJsonPath('error.code', McpFormServer::ERROR_INVALID_PARAMS);

        // Unknown tool -> -32602.
        $this->actingAs($user)->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 5,
            'method' => 'tools/call',
            'params' => [
                'name' => 'forms_submit',
                'arguments' => ['formKey' => 'mcp-bridge-exposed'],
            ],
        ])->assertOk()->assertJsonPath('error.code', McpFormServer::ERROR_INVALID_PARAMS);

        // Unexpected extra argument / non-object values -> -32602.
        $this->actingAs($user)->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 6,
            'method' => 'tools/call',
            'params' => [
                'name' => 'forms_create_draft',
                'arguments' => ['formKey' => 'mcp-bridge-exposed', 'values' => []],
            ],
        ])->assertOk()->assertJsonPath('error.code', McpFormServer::ERROR_INVALID_PARAMS);

        // Internal provider exception -> -32603 with zero raw message leaked.
        McpBridgeOptionProvider::$shouldThrow = true;
        $internalErr = $this->actingAs($user)->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 7,
            'method' => 'tools/call',
            'params' => [
                'name' => 'forms_query_options',
                'arguments' => [
                    'formKey' => 'mcp-bridge-exposed',
                    'fieldPath' => 'account_id',
                    'search' => 'ac',
                ],
            ],
        ]);
        $internalErr->assertOk()
            ->assertJsonPath('error.code', McpFormServer::ERROR_INTERNAL);
        expect((string) $internalErr->getContent())->not->toContain('SENSITIVE_DB_CREDENTIAL_LEAK');
    } finally {
        $restore();
    }
});

it('handles initialize, notifications/initialized, tools/list, forms_list, and forms_describe with strict pruning', function (): void {
    $router = $this->app->make(Router::class);
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(McpBridgeExposedForm::class);
    $registry->register(McpBridgeUnexposedForm::class);

    config()->set('form-builder.mcp.enabled', true);
    $restore = reloadMcpRoutes($router);

    try {
        $user = createMcpTestUser('describe@test.local');

        // initialize.
        $init = $this->actingAs($user)->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 'init-1',
            'method' => 'initialize',
        ]);
        $init->assertOk()
            ->assertJsonPath('result.protocolVersion', '2024-11-05')
            ->assertJsonPath('result.serverInfo.name', 'eidos-laravel-forms')
            ->assertJsonPath('result.serverInfo.version', '3.0.0')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        expect((string) $init->headers->get('Cache-Control'))->toContain('no-store');
        expect((string) $init->getContent())->toContain('"capabilities":{"tools":{}}');

        // notifications/initialized -> 204 empty response.
        $notif = $this->actingAs($user)->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'method' => 'notifications/initialized',
        ]);
        $notif->assertNoContent();

        // tools/list -> exact 4 tool names.
        $toolsList = $this->actingAs($user)->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/list',
        ]);
        $toolsList->assertOk();
        $toolNames = array_map(
            static fn (array $tool): string => (string) $tool['name'],
            $toolsList->json('result.tools'),
        );
        expect($toolNames)->toBe([
            'forms_list',
            'forms_describe',
            'forms_query_options',
            'forms_create_draft',
        ]);
        foreach ($toolsList->json('result.tools') as $tool) {
            expect($tool['inputSchema']['type'])->toBe('object');
        }

        // forms_list -> only exposed forms.
        $listRes = $this->actingAs($user)->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => [
                'name' => 'forms_list',
                'arguments' => new stdClass,
            ],
        ]);
        $listRes->assertOk()->assertJsonPath('result.isError', false);
        $formsPayload = $listRes->json('result.structuredContent.forms');
        expect($formsPayload)->toHaveCount(1);
        expect($formsPayload[0]['formKey'])->toBe('mcp-bridge-exposed');
        expect($formsPayload[0]['description'])->toBe('Submit support intake drafts');
        expect($formsPayload[0]['version'])->toBe(1);

        // forms_describe -> canSee(false), whenFeature(false), and sensitive/redacted/encrypted/password pruned.
        $describeRes = $this->actingAs($user)->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/call',
            'params' => [
                'name' => 'forms_describe',
                'arguments' => ['formKey' => 'mcp-bridge-exposed'],
            ],
        ]);
        $describeRes->assertOk()->assertJsonPath('result.isError', false);
        $described = $describeRes->json('result.structuredContent');
        expect($described['humanReviewRequired'])->toBeTrue();

        $properties = $described['schema']['properties'];
        expect($properties)->toHaveKeys(['title', 'account_id', 'billing', 'items', 'sections']);
        expect($properties)->not->toHaveKeys([
            'hidden_account_id',
            'beta_account_id',
            'admin_secret',
            'beta_field',
            'api_key',
            'pin_code',
            'ssn',
            'password',
        ]);
        expect($properties['billing']['properties'])->toHaveKey('city')->not->toHaveKey('beta_vat');
        expect($properties['items']['items']['properties'])->toHaveKey('sku')->not->toHaveKey('beta_note');

        $blockBranches = $properties['sections']['items']['oneOf'];
        expect($blockBranches)->toHaveCount(1);
        expect($blockBranches[0]['properties']['type']['const'])->toBe('hero');
        expect($blockBranches[0]['properties']['data']['properties'])->toHaveKey('heading')->not->toHaveKey('beta_cta');

        /** @var array<string, array<string, mixed>> $fieldsByPath */
        $fieldsByPath = [];
        foreach ($described['fields'] as $field) {
            $fieldsByPath[$field['path']] = $field;
        }
        expect($fieldsByPath['title']['label'])->toBe('Ticket Title');
        expect($fieldsByPath['title']['hint'])->toBe('Short summary of the issue');
        expect($fieldsByPath['title']['hasRemoteOptions'])->toBeFalse();
        expect($fieldsByPath['account_id']['hasRemoteOptions'])->toBeTrue();
        expect($fieldsByPath)->not->toHaveKeys([
            'admin_secret',
            'hidden_account_id',
            'beta_account_id',
            'beta_field',
            'api_key',
            'pin_code',
            'ssn',
            'password',
            'billing.beta_vat',
            'items.*.beta_note',
            'sections.*.data.beta_cta',
            'sections.*.data.secret_block_field',
        ]);
    } finally {
        $restore();
    }
});

it('queries remote options for visible editable providers and rejects hidden, readonly, locked, feature-gated, and non-provider fields', function (): void {
    $router = $this->app->make(Router::class);
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(McpBridgeExposedForm::class);

    FormBuilder::resolveTenantUsing(
        static fn (?Request $request): ?string => $request?->header('X-Tenant-ID'),
    );

    config()->set('form-builder.mcp.enabled', true);
    $restore = reloadMcpRoutes($router);

    try {
        $user = createMcpTestUser('options@test.local');

        $okRes = $this->actingAs($user)
            ->withHeader('X-Tenant-ID', 'tenant-42')
            ->postJson('/_form-builder/mcp', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'forms_query_options',
                    'arguments' => [
                        'formKey' => 'mcp-bridge-exposed',
                        'fieldPath' => 'account_id',
                        'search' => 'acme',
                        'dependencies' => [
                            'title' => 'Billing outage',
                            'admin_secret' => 'should-be-stripped',
                        ],
                    ],
                ],
            ]);

        $okRes->assertOk()->assertJsonPath('result.isError', false);
        $optionsPayload = $okRes->json('result.structuredContent');
        expect($optionsPayload['data'])->toBe([
            ['value' => 'acme', 'label' => 'Acme Corp'],
        ]);
        expect(McpBridgeOptionProvider::$lastContext)->not->toBeNull();
        expect(McpBridgeOptionProvider::$lastContext?->user?->getAuthIdentifier())->toBe($user->id);
        expect(McpBridgeOptionProvider::$lastContext?->tenantId)->toBe('tenant-42');
        expect(McpBridgeOptionProvider::$lastContext?->dependencies)->toBe(['title' => 'Billing outage']);

        foreach ([
            'hidden_account_id',
            'readonly_account_id',
            'locked_account_id',
            'beta_account_id',
            'title',
            'does_not_exist',
        ] as $blockedField) {
            $rejected = $this->actingAs($user)->postJson('/_form-builder/mcp', [
                'jsonrpc' => '2.0',
                'id' => $blockedField,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'forms_query_options',
                    'arguments' => [
                        'formKey' => 'mcp-bridge-exposed',
                        'fieldPath' => $blockedField,
                        'search' => '',
                    ],
                ],
            ]);

            $rejected->assertOk()->assertJsonPath('error.code', McpFormServer::ERROR_INVALID_PARAMS);
        }
    } finally {
        $restore();
    }
});

it('enforces strict draft-only semantics in forms_create_draft with validation, stripping, encryption, and zero submit/handle calls', function (): void {
    $router = $this->app->make(Router::class);
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(McpBridgeExposedForm::class);

    FormBuilder::resolveTenantUsing(
        static fn (?Request $request): ?string => $request?->header('X-Tenant-ID'),
    );

    config()->set('form-builder.mcp.enabled', true);
    $restore = reloadMcpRoutes($router);

    try {
        $user = createMcpTestUser('draft@test.local');

        // Invalid payload -> { valid: false, errors } and 0 drafts saved.
        $invalidRes = $this->actingAs($user)
            ->withHeader('X-Tenant-ID', 'tenant-99')
            ->postJson('/_form-builder/mcp', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'forms_create_draft',
                    'arguments' => [
                        'formKey' => 'mcp-bridge-exposed',
                        'values' => [
                            'account_id' => 'acme',
                        ],
                    ],
                ],
            ]);

        $invalidRes->assertOk()->assertJsonPath('result.isError', false);
        $invalidPayload = $invalidRes->json('result.structuredContent');
        expect($invalidPayload['valid'])->toBeFalse();
        expect($invalidPayload['humanReviewRequired'])->toBeTrue();
        expect($invalidPayload['errors'])->toHaveKey('title');
        expect(DB::table('form_drafts')->count())->toBe(0);
        expect(McpBridgeExposedForm::$handleCalled)->toBeFalse();
        expect(McpBridgeExposedForm::$submitCalled)->toBeFalse();

        // Valid payload -> strips hidden/feature/unknown/password/excluded/internal/spam, encrypts ssn, creates draft.
        $validRes = $this->actingAs($user)
            ->withHeader('X-Tenant-ID', 'tenant-99')
            ->postJson('/_form-builder/mcp', [
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'forms_create_draft',
                    'arguments' => [
                        'formKey' => 'mcp-bridge-exposed',
                        'label' => 'AI Draft #1',
                        'values' => [
                            'title' => 'SSO login broken',
                            'account_id' => 'acme',
                            'ssn' => '123-45-6789',
                            'password' => 'super-secret-pass',
                            'transient_code' => 'drop-me',
                            'admin_secret' => 'cannot-set',
                            'beta_field' => 'feature-disabled',
                            'unknown_smuggled' => 'evil',
                            '_token' => 'fake-csrf',
                            '_fb_hp_website' => 'bot.example',
                        ],
                    ],
                ],
            ]);

        $validRes->assertOk()->assertJsonPath('result.isError', false);
        $created = $validRes->json('result.structuredContent');
        expect($created['valid'])->toBeTrue();
        expect($created['formKey'])->toBe('mcp-bridge-exposed');
        expect($created['humanReviewRequired'])->toBeTrue();
        expect($created['draftId'])->toBeString()->not->toBe('');
        expect($created['expiresAt'])->toBeString()->not->toBe('');
        expect(McpBridgeExposedForm::$handleCalled)->toBeFalse();
        expect(McpBridgeExposedForm::$submitCalled)->toBeFalse();

        $row = DB::table('form_drafts')->where('id', $created['draftId'])->first();
        expect($row)->not->toBeNull();
        expect($row->form_key)->toBe('mcp-bridge-exposed');
        expect($row->owner_key)->toBe('user:'.$user->id);
        expect($row->tenant_id)->toBe('tenant-99');
        expect($row->label)->toBe('AI Draft #1');

        $stored = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
        expect($stored)->toHaveKeys(['title', 'account_id', 'ssn']);
        expect($stored)->not->toHaveKeys([
            'password',
            'transient_code',
            'admin_secret',
            'beta_field',
            'unknown_smuggled',
            '_token',
            '_fb_hp_website',
        ]);
        expect($stored['title'])->toBe('SSO login broken');
        expect($stored['account_id'])->toBe('acme');
        expect(FieldEncryption::isEncrypted($stored['ssn']))->toBeTrue();
        expect((string) $row->payload)->not->toContain('123-45-6789');

        $draftKey = new DraftKey(
            formKey: 'mcp-bridge-exposed',
            ownerKey: 'user:'.$user->id,
            subjectId: null,
            tenantId: 'tenant-99',
        );
        $decrypted = FieldEncryption::decryptPayload(
            $stored,
            ['ssn'],
            FieldEncryption::scopeContext($draftKey->scopeHash()),
        );
        expect($decrypted['ssn'])->toBe('123-45-6789');
    } finally {
        $restore();
    }
});

it('exports the static MCP manifest via form-builder:mcp-manifest with --compact and --output', function (): void {
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(McpBridgeExposedForm::class);
    $registry->register(McpBridgeUnexposedForm::class);

    $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'eidos-mcp-manifest-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($tempDir);

    try {
        $exitCode = Artisan::call('form-builder:mcp-manifest');
        $prettyOutput = trim(Artisan::output());
        expect($exitCode)->toBe(0);
        expect($prettyOutput)->toContain("\n    ");
        $manifest = json_decode($prettyOutput, true, 512, JSON_THROW_ON_ERROR);
        expect($manifest['protocolVersion'])->toBe('2024-11-05');
        expect($manifest['serverInfo']['name'])->toBe('eidos-laravel-forms');
        expect(array_column($manifest['tools'], 'name'))->toBe([
            'forms_list',
            'forms_describe',
            'forms_query_options',
            'forms_create_draft',
        ]);
        expect(array_column($manifest['forms'], 'formKey'))->toBe(['mcp-bridge-exposed']);

        $exitCode = Artisan::call('form-builder:mcp-manifest', ['--compact' => true]);
        $compactOutput = trim(Artisan::output());
        expect($exitCode)->toBe(0);
        expect($compactOutput)->not->toContain("\n");
        $compactManifest = json_decode($compactOutput, true, 512, JSON_THROW_ON_ERROR);
        expect($compactManifest['protocolVersion'])->toBe('2024-11-05');

        $outputFile = $tempDir.DIRECTORY_SEPARATOR.'manifest.json';
        $this->artisan('form-builder:mcp-manifest', [
            '--output' => $outputFile,
            '--compact' => true,
        ])->assertExitCode(0);
        $fileContent = trim(File::get($outputFile));
        expect($fileContent)->not->toContain("\n");
        $fileManifest = json_decode($fileContent, true, 512, JSON_THROW_ON_ERROR);
        expect(array_column($fileManifest['tools'], 'name'))->toBe([
            'forms_list',
            'forms_describe',
            'forms_query_options',
            'forms_create_draft',
        ]);
    } finally {
        File::deleteDirectory($tempDir);
    }
});
