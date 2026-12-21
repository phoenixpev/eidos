<?php

declare(strict_types=1);

use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Schema\DatabaseSchemaDriver;
use Eidos\Forms\Drivers\Schema\SchemaManager;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\Config\McpConfig;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Controllers\McpController;
use Eidos\Forms\Http\Middleware\EnsureMcpEnabled;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Mcp\McpFormServer;
use Eidos\Forms\Mcp\McpSchemaInspector;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

final class McpBridgeOptionProvider implements OptionProviderContract
{
    public static ?OptionContext $lastContext = null;

    public static ?OptionQuery $lastQuery = null;

    public static bool $shouldThrow = false;

    public static int $callCount = 0;

    public function search(OptionQuery $query): OptionCollection
    {
        self::$callCount++;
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

final class McpBridgeDbForm extends AbstractForm
{
    public function id(): string
    {
        return 'mcp-bridge-db';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/api/mcp-bridge-db', 'POST')
            ->schemaDriver('database')
            ->exposeToMcp(true, 'DB-backed MCP form');
    }

    public function schema(): array
    {
        return [
            TextInput::make('php_only_field')->label('PHP Only'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class McpBridgeMatrixForm extends AbstractForm
{
    public function id(): string
    {
        return 'mcp-bridge-matrix';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/api/mcp-bridge-matrix', 'POST')
            ->drafts(enabled: true, driver: 'database')
            ->exposeToMcp(true, 'Matrix MCP form');
    }

    public function schema(): array
    {
        return [
            MatrixField::make('scores')
                ->label('Scores')
                ->columns([
                    ['key' => 'score', 'type' => 'number', 'required' => true],
                ])
                ->expandableDetailSchema([
                    TextInput::make('detail_note')->label('Detail Note')->required(),
                    Select::make('detail_account_id')
                        ->label('Detail Account')
                        ->remoteOptions(McpBridgeOptionProvider::class),
                    TextInput::make('hidden_detail')->label('Hidden Detail')->canSee(false),
                    TextInput::make('beta_detail')->label('Beta Detail')->whenFeature('mcp_beta'),
                    TextInput::make('secret_detail')->label('Secret Detail')->encrypted(),
                ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class McpBridgeDisabledMatrixForm extends AbstractForm
{
    public function id(): string
    {
        return 'mcp-bridge-disabled-matrix';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/api/mcp-bridge-disabled-matrix', 'POST')
            ->drafts(enabled: true, driver: 'database')
            ->exposeToMcp(true, 'Disabled matrix MCP form');
    }

    public function schema(): array
    {
        return [
            MatrixField::make('scores')
                ->label('Scores')
                ->disabled()
                ->columns([
                    ['key' => 'score', 'type' => 'number', 'required' => true],
                ])
                ->expandableDetailSchema([
                    TextInput::make('detail_note')->label('Detail Note'),
                    Select::make('detail_account_id')
                        ->label('Detail Account')
                        ->remoteOptions(McpBridgeOptionProvider::class),
                ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class McpBridgeGuardedForm extends AbstractForm
{
    public function id(): string
    {
        return 'mcp-bridge-guarded';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/api/mcp-bridge-guarded', 'POST')
            ->drafts(enabled: true, driver: 'database')
            ->exposeToMcp(true, 'Guarded MCP form');
    }

    public function middleware(): array
    {
        return ['mcp-bridge-guard'];
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->required(),
            Select::make('account_id')->remoteOptions(McpBridgeOptionProvider::class),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class McpBridgeGuardMiddleware
{
    public static bool $sawFormAttribute = false;

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $mode = $request->header('X-Mcp-Guard', 'deny');

        return match ($mode) {
            'allow' => (static function () use ($request, $next): Response {
                self::$sawFormAttribute = $request->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE) instanceof McpBridgeGuardedForm;

                return $next($request);
            })(),
            'redirect' => redirect('/login'),
            'auth_exc' => throw new AuthenticationException('Unauthenticated.'),
            'authz_exc' => throw new AuthorizationException('Forbidden.'),
            'boom' => throw new RuntimeException('INFRA_OUTAGE_SECRET'),
            default => response()->json(['error' => 'denied'], 403),
        };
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
    McpBridgeOptionProvider::$callCount = 0;
    McpBridgeExposedForm::$handleCalled = false;
    McpBridgeExposedForm::$submitCalled = false;
    McpBridgeGuardMiddleware::$sawFormAttribute = false;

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
        'server_version' => '0.3.0',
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
            ->assertJsonPath('result.protocolVersion', '2025-06-18')
            ->assertJsonPath('result.serverInfo.name', 'eidos-laravel-forms')
            ->assertJsonPath('result.serverInfo.version', '0.3.0')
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
        expect($manifest['protocolVersion'])->toBe('2025-06-18');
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
        expect($compactManifest['protocolVersion'])->toBe('2025-06-18');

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

it('exports effective DB-driver nodes and version ($id) in forms_describe', function (): void {
    $router = $this->app->make(Router::class);
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(McpBridgeDbForm::class);

    $driver = $this->app->make(SchemaManager::class)->driver('database');
    expect($driver)->toBeInstanceOf(DatabaseSchemaDriver::class);
    /** @var DatabaseSchemaDriver $driver */
    $driver->save(
        formKey: 'mcp-bridge-db',
        definition: [
            ['component' => 'text', 'name' => 'db_only_field', 'label' => 'DB Field', 'required' => true],
            ['component' => 'text', 'name' => 'db_secret', 'label' => 'DB Secret', 'sensitive' => true],
        ],
        version: 3,
        status: DatabaseSchemaDriver::STATUS_PUBLISHED,
    );

    config()->set('form-builder.mcp.enabled', true);
    $restore = reloadMcpRoutes($router);

    try {
        $user = createMcpTestUser('db-describe@test.local');

        $response = $this->actingAs($user)->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'forms_describe',
                'arguments' => ['formKey' => 'mcp-bridge-db'],
            ],
        ]);

        $response->assertOk()->assertJsonPath('result.isError', false);
        $described = $response->json('result.structuredContent');
        expect($described['version'])->toBe(3);
        expect($described['schema']['$id'])->toBe('urn:eidos:forms:mcp-bridge-db:v3');
        expect($described['schema']['properties'])
            ->toHaveKey('db_only_field')
            ->not->toHaveKey('php_only_field')
            ->not->toHaveKey('db_secret');

        $fieldsByPath = [];
        foreach ($described['fields'] as $field) {
            $fieldsByPath[$field['path']] = $field;
        }
        expect($fieldsByPath)->toHaveKey('db_only_field')
            ->not->toHaveKey('php_only_field')
            ->not->toHaveKey('db_secret');
        expect($fieldsByPath['db_only_field']['required'])->toBeTrue();
    } finally {
        $restore();
    }
});

it('supports MatrixField expandableDetailSchema for metadata, queryOptions, feature pruning, and row allowlisting', function (): void {
    $router = $this->app->make(Router::class);
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(McpBridgeMatrixForm::class);

    config()->set('form-builder.mcp.enabled', true);
    $restore = reloadMcpRoutes($router);

    try {
        $user = createMcpTestUser('matrix@test.local');

        $describeRes = $this->actingAs($user)->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'forms_describe',
                'arguments' => ['formKey' => 'mcp-bridge-matrix'],
            ],
        ]);

        $describeRes->assertOk()->assertJsonPath('result.isError', false);
        $described = $describeRes->json('result.structuredContent');
        $rowProps = $described['schema']['properties']['scores']['items']['properties'];
        expect($rowProps)->toHaveKeys(['score', 'detail_note', 'detail_account_id', 'key', '_rowKey', 'label']);
        expect($rowProps)->not->toHaveKeys(['hidden_detail', 'beta_detail', 'secret_detail']);

        $fieldsByPath = [];
        foreach ($described['fields'] as $field) {
            $fieldsByPath[$field['path']] = $field;
        }
        expect($fieldsByPath)->toHaveKeys(['scores', 'scores.*.detail_note', 'scores.*.detail_account_id']);
        expect($fieldsByPath)->not->toHaveKeys([
            'scores.*.hidden_detail',
            'scores.*.beta_detail',
            'scores.*.secret_detail',
        ]);
        expect($fieldsByPath['scores.*.detail_note']['required'])->toBeTrue();
        expect($fieldsByPath['scores.*.detail_account_id']['hasRemoteOptions'])->toBeTrue();

        // Remote option provider inside MatrixField expandableDetailSchema is queryable.
        $optRes = $this->actingAs($user)->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'forms_query_options',
                'arguments' => [
                    'formKey' => 'mcp-bridge-matrix',
                    'fieldPath' => 'scores.0.detail_account_id',
                    'search' => 'acme',
                ],
            ],
        ]);
        $optRes->assertOk()->assertJsonPath('result.isError', false);
        expect(McpBridgeOptionProvider::$lastContext?->fieldPath)->toBe('scores.*.detail_account_id');
        expect($optRes->json('result.structuredContent.data'))->toBe([
            ['value' => 'acme', 'label' => 'Acme Corp'],
        ]);

        foreach (['scores.0.hidden_detail', 'scores.0.beta_detail', 'scores.0.secret_detail'] as $blockedPath) {
            $this->actingAs($user)->postJson('/_form-builder/mcp', [
                'jsonrpc' => '2.0',
                'id' => $blockedPath,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'forms_query_options',
                    'arguments' => [
                        'formKey' => 'mcp-bridge-matrix',
                        'fieldPath' => $blockedPath,
                    ],
                ],
            ])->assertOk()->assertJsonPath('error.code', McpFormServer::ERROR_INVALID_PARAMS);
        }

        // createDraft allowlists declared columns + visible detail fields + row meta keys and encrypts detail secrets.
        $draftRes = $this->actingAs($user)->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => [
                'name' => 'forms_create_draft',
                'arguments' => [
                    'formKey' => 'mcp-bridge-matrix',
                    'values' => [
                        'scores' => [
                            [
                                'key' => 'row-1',
                                '_rowKey' => 'rk-1',
                                'label' => 'Row One',
                                'score' => 5,
                                'detail_note' => 'Verified',
                                'detail_account_id' => 'acme',
                                'secret_detail' => 'top-secret',
                                'hidden_detail' => 'drop-me',
                                'beta_detail' => 'drop-me',
                                'smuggled_col' => 'drop-me',
                            ],
                        ],
                    ],
                ],
            ],
        ]);
        $draftRes->assertOk()->assertJsonPath('result.structuredContent.valid', true);
        $draftId = $draftRes->json('result.structuredContent.draftId');
        $row = DB::table('form_drafts')->where('id', $draftId)->first();
        expect($row)->not->toBeNull();
        expect((string) $row->payload)->not->toContain('top-secret');

        $stored = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
        expect($stored['scores'][0])->toHaveKeys([
            'key',
            '_rowKey',
            'label',
            'score',
            'detail_note',
            'detail_account_id',
            'secret_detail',
        ]);
        expect($stored['scores'][0])->not->toHaveKeys(['hidden_detail', 'beta_detail', 'smuggled_col']);
        expect(FieldEncryption::isEncrypted($stored['scores'][0]['secret_detail']))->toBeTrue();
    } finally {
        $restore();
    }
});

it('propagates disabled MatrixField status as readOnly and non-queryable to expandable detail fields', function (): void {
    $router = $this->app->make(Router::class);
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(McpBridgeDisabledMatrixForm::class);

    config()->set('form-builder.mcp.enabled', true);
    $restore = reloadMcpRoutes($router);

    try {
        $user = createMcpTestUser('disabled-matrix@test.local');

        $describeRes = $this->actingAs($user)->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'forms_describe',
                'arguments' => ['formKey' => 'mcp-bridge-disabled-matrix'],
            ],
        ]);

        $describeRes->assertOk()->assertJsonPath('result.isError', false);

        $fieldsByPath = [];
        foreach ($describeRes->json('result.structuredContent.fields') as $field) {
            $fieldsByPath[$field['path']] = $field;
        }

        expect($fieldsByPath)->toHaveKeys(['scores', 'scores.*.detail_note', 'scores.*.detail_account_id']);
        expect($fieldsByPath['scores']['readOnly'])->toBeTrue();
        expect($fieldsByPath['scores.*.detail_note']['readOnly'])->toBeTrue();
        expect($fieldsByPath['scores.*.detail_account_id']['readOnly'])->toBeTrue();

        $optRes = $this->actingAs($user)->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'forms_query_options',
                'arguments' => [
                    'formKey' => 'mcp-bridge-disabled-matrix',
                    'fieldPath' => 'scores.0.detail_account_id',
                    'search' => 'acme',
                ],
            ],
        ]);

        $optRes->assertOk()->assertJsonPath('error.code', McpFormServer::ERROR_INVALID_PARAMS);
        expect(McpBridgeOptionProvider::$callCount)->toBe(0);
    } finally {
        $restore();
    }
});

it('enforces per-form getEffectiveMiddleware() across all 4 MCP operations and bubbles infra errors', function (): void {
    $router = $this->app->make(Router::class);
    $router->aliasMiddleware('mcp-bridge-guard', McpBridgeGuardMiddleware::class);

    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(McpBridgeExposedForm::class);
    $registry->register(McpBridgeGuardedForm::class);

    config()->set('form-builder.mcp.enabled', true);
    $restore = reloadMcpRoutes($router);

    try {
        $user = createMcpTestUser('guarded@test.local');

        // Denied modes (403, 302 redirect, AuthenticationException, AuthorizationException) fail closed.
        foreach (['deny', 'redirect', 'auth_exc', 'authz_exc'] as $mode) {
            $list = $this->actingAs($user)
                ->withHeader('X-Mcp-Guard', $mode)
                ->postJson('/_form-builder/mcp', [
                    'jsonrpc' => '2.0',
                    'id' => 1,
                    'method' => 'tools/call',
                    'params' => ['name' => 'forms_list', 'arguments' => new stdClass],
                ]);
            $list->assertOk();
            expect(array_column($list->json('result.structuredContent.forms'), 'formKey'))
                ->toBe(['mcp-bridge-exposed']);

            foreach ([
                ['name' => 'forms_describe', 'arguments' => ['formKey' => 'mcp-bridge-guarded']],
                ['name' => 'forms_query_options', 'arguments' => ['formKey' => 'mcp-bridge-guarded', 'fieldPath' => 'account_id']],
                ['name' => 'forms_create_draft', 'arguments' => ['formKey' => 'mcp-bridge-guarded', 'values' => ['title' => 'Blocked']]],
            ] as $params) {
                $this->actingAs($user)
                    ->withHeader('X-Mcp-Guard', $mode)
                    ->postJson('/_form-builder/mcp', [
                        'jsonrpc' => '2.0',
                        'id' => $mode,
                        'method' => 'tools/call',
                        'params' => $params,
                    ])->assertOk()->assertJsonPath('error.code', McpFormServer::ERROR_INVALID_PARAMS);
            }
        }

        expect(McpBridgeOptionProvider::$callCount)->toBe(0);
        expect(DB::table('form_drafts')->count())->toBe(0);

        // Infrastructure exception: bubbles as -32603 on single form, warns & skips on forms_list.
        Log::spy();
        $boomRes = $this->actingAs($user)
            ->withHeader('X-Mcp-Guard', 'boom')
            ->postJson('/_form-builder/mcp', [
                'jsonrpc' => '2.0',
                'id' => 'boom-1',
                'method' => 'tools/call',
                'params' => ['name' => 'forms_describe', 'arguments' => ['formKey' => 'mcp-bridge-guarded']],
            ]);
        $boomRes->assertOk()->assertJsonPath('error.code', McpFormServer::ERROR_INTERNAL);
        expect((string) $boomRes->getContent())->not->toContain('INFRA_OUTAGE_SECRET');

        $listBoom = $this->actingAs($user)
            ->withHeader('X-Mcp-Guard', 'boom')
            ->postJson('/_form-builder/mcp', [
                'jsonrpc' => '2.0',
                'id' => 'boom-2',
                'method' => 'tools/call',
                'params' => ['name' => 'forms_list', 'arguments' => new stdClass],
            ]);
        $listBoom->assertOk();
        expect(array_column($listBoom->json('result.structuredContent.forms'), 'formKey'))
            ->toBe(['mcp-bridge-exposed']);
        Log::shouldHaveReceived('warning')->with(
            'Skipped MCP-exposed form due to inspection error.',
            ['form_key' => 'mcp-bridge-guarded', 'exception' => RuntimeException::class],
        )->once();

        // Allowed mode: sets RunFormMiddleware::FORM_ATTRIBUTE and succeeds on all 4 operations.
        $allowedList = $this->actingAs($user)
            ->withHeader('X-Mcp-Guard', 'allow')
            ->postJson('/_form-builder/mcp', [
                'jsonrpc' => '2.0',
                'id' => 'allow-list',
                'method' => 'tools/call',
                'params' => ['name' => 'forms_list', 'arguments' => new stdClass],
            ]);
        expect(array_column($allowedList->json('result.structuredContent.forms'), 'formKey'))
            ->toBe(['mcp-bridge-exposed', 'mcp-bridge-guarded']);
        expect(McpBridgeGuardMiddleware::$sawFormAttribute)->toBeTrue();

        $this->actingAs($user)
            ->withHeader('X-Mcp-Guard', 'allow')
            ->postJson('/_form-builder/mcp', [
                'jsonrpc' => '2.0',
                'id' => 'allow-describe',
                'method' => 'tools/call',
                'params' => ['name' => 'forms_describe', 'arguments' => ['formKey' => 'mcp-bridge-guarded']],
            ])->assertOk()->assertJsonPath('result.isError', false);

        $this->actingAs($user)
            ->withHeader('X-Mcp-Guard', 'allow')
            ->postJson('/_form-builder/mcp', [
                'jsonrpc' => '2.0',
                'id' => 'allow-options',
                'method' => 'tools/call',
                'params' => ['name' => 'forms_query_options', 'arguments' => ['formKey' => 'mcp-bridge-guarded', 'fieldPath' => 'account_id']],
            ])->assertOk()->assertJsonPath('result.isError', false);
        expect(McpBridgeOptionProvider::$callCount)->toBe(1);

        $this->actingAs($user)
            ->withHeader('X-Mcp-Guard', 'allow')
            ->postJson('/_form-builder/mcp', [
                'jsonrpc' => '2.0',
                'id' => 'allow-draft',
                'method' => 'tools/call',
                'params' => ['name' => 'forms_create_draft', 'arguments' => ['formKey' => 'mcp-bridge-guarded', 'values' => ['title' => 'Allowed']]],
            ])->assertOk()->assertJsonPath('result.structuredContent.valid', true);
        expect(DB::table('form_drafts')->count())->toBe(1);
    } finally {
        $restore();
    }
});

it('sanitizes queryOptions dependencies and rejects control characters in search while preserving createDraft block validation errors', function (): void {
    $router = $this->app->make(Router::class);
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(McpBridgeExposedForm::class);

    config()->set('form-builder.mcp.enabled', true);
    $restore = reloadMcpRoutes($router);

    try {
        $user = createMcpTestUser('deps@test.local');

        $rawDependencies = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'forms_query_options',
                'arguments' => [
                    'formKey' => 'mcp-bridge-exposed',
                    'fieldPath' => 'account_id',
                    'search' => 'ac',
                    'dependencies' => [
                        'title' => 'Outage',
                        '_token' => 'csrf',
                        '_fb_hp_website' => 'bot',
                        '__proto__' => ['polluted' => true],
                        'constructor' => ['bad' => true],
                        'forged_top' => ['__fb_enc' => 'cipher'],
                        'items' => [
                            ['sku' => 'SKU-1', '__proto__' => ['x' => 1], 'forged' => ['__fb_enc' => 'cipher']],
                        ],
                        'sections' => [
                            [
                                'type' => 'hero',
                                'data' => [
                                    'heading' => 'Welcome',
                                    'beta_cta' => 'Hidden',
                                    'extra' => 'bad',
                                    '__proto__' => ['p' => 1],
                                ],
                            ],
                            ['type' => 'beta_block', 'data' => ['secret_block_field' => 'nope']],
                            ['type' => 'unknown_block', 'data' => ['x' => 1]],
                            'not-an-array',
                        ],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $res = $this->actingAs($user)->call(
            'POST',
            '/_form-builder/mcp',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            $rawDependencies,
        );
        $res->assertOk()->assertJsonPath('result.isError', false);
        expect(McpBridgeOptionProvider::$lastContext?->dependencies)->toBe([
            'title' => 'Outage',
            'items' => [['sku' => 'SKU-1']],
            'sections' => [
                ['type' => 'hero', 'data' => ['heading' => 'Welcome']],
            ],
        ]);

        // Control chars in search are rejected before reaching the provider.
        McpBridgeOptionProvider::$callCount = 0;
        foreach (["acme\n", "acme\x00"] as $badSearch) {
            $this->actingAs($user)->postJson('/_form-builder/mcp', [
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'forms_query_options',
                    'arguments' => [
                        'formKey' => 'mcp-bridge-exposed',
                        'fieldPath' => 'account_id',
                        'search' => $badSearch,
                    ],
                ],
            ])->assertOk()->assertJsonPath('error.code', McpFormServer::ERROR_INVALID_PARAMS);
        }
        expect(McpBridgeOptionProvider::$callCount)->toBe(0);

        // createDraft preserves invalid-type BlockBuilder validation errors (e.g. non-array payload).
        $badBlockRes = $this->actingAs($user)->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => [
                'name' => 'forms_create_draft',
                'arguments' => [
                    'formKey' => 'mcp-bridge-exposed',
                    'values' => [
                        'title' => 'Valid title',
                        'sections' => 'not-an-array',
                    ],
                ],
            ],
        ]);
        $badBlockRes->assertOk()->assertJsonPath('result.structuredContent.valid', false);
        expect($badBlockRes->json('result.structuredContent.errors'))->toHaveKey('sections');

        // Verify McpSchemaInspector preserves unknown/malformed BlockBuilder rows when dropInvalidBlockRows is false.
        $inspector = new McpSchemaInspector;
        $allowedTree = [
            'sections' => [
                'kind' => 'block_builder',
                'typeKey' => 'type',
                'dataKey' => 'data',
                'blocks' => [
                    'hero' => ['heading' => ['kind' => 'field']],
                ],
            ],
        ];
        $mixedBlocks = [
            'sections' => [
                ['type' => 'hero', 'data' => ['heading' => 'Hi', 'extra' => 'drop']],
                ['type' => 'unknown_block', 'data' => ['x' => 1]],
                'not-an-array',
            ],
        ];
        expect($inspector->filterDataByAllowedTree($mixedBlocks, $allowedTree, dropInvalidBlockRows: true))->toBe([
            'sections' => [
                ['type' => 'hero', 'data' => ['heading' => 'Hi']],
            ],
        ]);
        expect($inspector->filterDataByAllowedTree($mixedBlocks, $allowedTree, dropInvalidBlockRows: false))->toBe([
            'sections' => [
                ['type' => 'hero', 'data' => ['heading' => 'Hi']],
                ['type' => 'unknown_block', 'data' => ['x' => 1]],
                'not-an-array',
            ],
        ]);
    } finally {
        $restore();
    }
});

it('enforces strict JSON-RPC 2.0 notification and request id validation without side effects', function (): void {
    $router = $this->app->make(Router::class);
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(McpBridgeExposedForm::class);

    config()->set('form-builder.mcp.enabled', true);
    $restore = reloadMcpRoutes($router);

    try {
        $user = createMcpTestUser('jsonrpc-id@test.local');

        // Notifications / methods without `id` return 204 without side effects or -32601.
        foreach ([
            '{"jsonrpc":"2.0","method":"notifications/unknown"}',
            '{"jsonrpc":"2.0","method":"unknown/event"}',
            '{"jsonrpc":"2.0","method":"initialize"}',
            '{"jsonrpc":"2.0","method":"tools/list"}',
            '{"jsonrpc":"2.0","method":"tools/call","params":{"name":"forms_create_draft","arguments":{"formKey":"mcp-bridge-exposed","values":{"title":"Must not persist"}}}}',
        ] as $rawNotification) {
            $this->actingAs($user)->call(
                'POST',
                '/_form-builder/mcp',
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
                $rawNotification,
            )->assertNoContent();
        }
        expect(DB::table('form_drafts')->count())->toBe(0);

        // Invalid `id` types and notifications with `id` return -32600 (HTTP 400).
        foreach ([
            '{"jsonrpc":"2.0","id":null,"method":"tools/list"}',
            '{"jsonrpc":"2.0","id":1.5,"method":"tools/list"}',
            '{"jsonrpc":"2.0","id":true,"method":"tools/list"}',
            '{"jsonrpc":"2.0","id":[],"method":"tools/list"}',
            '{"jsonrpc":"2.0","id":{},"method":"tools/list"}',
            '{"jsonrpc":"2.0","id":9,"method":"notifications/initialized"}',
        ] as $rawInvalid) {
            $this->actingAs($user)->call(
                'POST',
                '/_form-builder/mcp',
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
                $rawInvalid,
            )->assertStatus(400)->assertJsonPath('error.code', McpFormServer::ERROR_INVALID_REQUEST);
        }
    } finally {
        $restore();
    }
});

it('decouples /mcp from web middleware and returns 404 before auth via EnsureMcpEnabled when disabled at runtime', function (): void {
    $router = $this->app->make(Router::class);
    config()->set('form-builder.mcp.enabled', true);
    $restore = reloadMcpRoutes($router);

    try {
        $route = Route::getRoutes()->getByName('form-builder.mcp');
        expect($route)->not->toBeNull();
        $middleware = $route->gatherMiddleware();
        expect($middleware[0])->toBe(EnsureMcpEnabled::class);
        expect($middleware)->not->toContain('web');
        foreach ($middleware as $entry) {
            if (is_string($entry)) {
                expect($entry)->not->toContain('VerifyCsrfToken');
            }
        }

        // Toggle disabled at runtime without reloading routes (simulates route:cache).
        config()->set('form-builder.mcp.enabled', false);
        $response = $this->postJson('/_form-builder/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
        ]);
        $response->assertNotFound()
            ->assertJsonPath('error', 'mcp_disabled')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    } finally {
        $restore();
    }
});

it('rejects symlink target files and symlinked parent directories in form-builder:mcp-manifest', function (): void {
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(McpBridgeExposedForm::class);

    $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'eidos-mcp-symlink-'.bin2hex(random_bytes(6));
    $targetDir = $tempDir.DIRECTORY_SEPARATOR.'target';
    $targetFile = $targetDir.DIRECTORY_SEPARATOR.'existing.json';
    $fileLink = $tempDir.DIRECTORY_SEPARATOR.'manifest-link.json';
    $dirLink = $tempDir.DIRECTORY_SEPARATOR.'dir-link';

    File::ensureDirectoryExists($targetDir);
    File::put($targetFile, 'KEEP');

    try {
        if (! @symlink($targetFile, $fileLink)) {
            $this->markTestSkipped('Symlink creation requires elevated privileges on this platform.');
        }

        $this->artisan('form-builder:mcp-manifest', [
            '--output' => $fileLink,
        ])->assertExitCode(1);
        expect(File::get($targetFile))->toBe('KEEP');

        if (@symlink($targetDir, $dirLink)) {
            $nestedOutput = $dirLink.DIRECTORY_SEPARATOR.'nested'.DIRECTORY_SEPARATOR.'manifest.json';
            $this->artisan('form-builder:mcp-manifest', [
                '--output' => $nestedOutput,
            ])->assertExitCode(1);
            expect(File::exists($targetDir.DIRECTORY_SEPARATOR.'nested'))->toBeFalse();
        }
    } finally {
        foreach ([$fileLink, $dirLink] as $link) {
            if (is_link($link)) {
                if (! @unlink($link)) {
                    @rmdir($link);
                }
            }
        }
        File::deleteDirectory($tempDir);
    }
});
