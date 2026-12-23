<?php

declare(strict_types=1);

use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Controllers\PlaygroundController;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\DevToolsGate;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class PgGateCustomField extends TextInput
{
    public function getComponent(): string
    {
        return 'pg-custom-rating';
    }
}

final class PgGateSampleForm extends AbstractForm
{
    public function id(): string
    {
        return 'pg-gate-sample';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/api/pg-gate-sample', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('email')->email()->required(),
            PasswordInput::make('password')->required(),
            TextInput::make('api_secret')->redacted()->required(),
            TextInput::make('recovery_note')->encrypted(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class PgGateRecordScopedForm extends AbstractForm
{
    public function id(): string
    {
        return 'pg-gate-record-scoped';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/api/pg-gate-record-scoped', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->required(),
            TextInput::make('vip_note')
                ->canSee(static function (array $context): bool {
                    $record = $context['record'] ?? null;

                    return $record instanceof TestUser && $record->name === 'VIP Record';
                })
                ->canEdit(static function (array $context): bool {
                    $record = $context['record'] ?? null;

                    return $record instanceof TestUser && $record->name === 'VIP Record';
                }),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

it('unconditionally blocks production and prod environments and requires strict boolean flags in DevToolsGate', function (): void {
    config()->set('form-builder.dev.inspector_enabled', false);
    config()->set('form-builder.dev.playground_enabled', false);
    config()->set('form-builder.dev.environments', ['local', 'testing']);

    expect(DevToolsGate::isInspectorEnabled($this->app))->toBeFalse();
    expect(DevToolsGate::isPlaygroundEnabled($this->app))->toBeFalse();

    // Non-boolean truthy values must fail closed.
    config()->set('form-builder.dev.inspector_enabled', 1);
    config()->set('form-builder.dev.playground_enabled', 'true');
    expect(DevToolsGate::isInspectorEnabled($this->app))->toBeFalse();
    expect(DevToolsGate::isPlaygroundEnabled($this->app))->toBeFalse();

    // Enabled strictly in testing.
    config()->set('form-builder.dev.inspector_enabled', true);
    config()->set('form-builder.dev.playground_enabled', true);
    expect(DevToolsGate::isInspectorEnabled($this->app))->toBeTrue();
    expect(DevToolsGate::isPlaygroundEnabled($this->app))->toBeTrue();

    // Hard ban on 'production' and 'prod' even when misconfigured into environments allowlist.
    config()->set('form-builder.dev.environments', ['local', 'testing', 'production', 'prod']);
    $originalEnv = $this->app->environment();

    $this->app->detectEnvironment(static fn (): string => 'production');
    expect(DevToolsGate::isEnvironmentAllowed($this->app))->toBeFalse();
    expect(DevToolsGate::isInspectorEnabled($this->app))->toBeFalse();
    expect(DevToolsGate::isPlaygroundEnabled($this->app))->toBeFalse();

    $this->app->detectEnvironment(static fn (): string => 'prod');
    expect(DevToolsGate::isEnvironmentAllowed($this->app))->toBeFalse();

    // Environment outside allowlist is also blocked.
    $this->app->detectEnvironment(static fn (): string => 'staging');
    expect(DevToolsGate::isEnvironmentAllowed($this->app))->toBeFalse();

    $this->app->detectEnvironment(static fn (): string => $originalEnv);
});

it('does not register dev routes by default and returns 404', function (): void {
    expect(config('form-builder.dev'))->toBe([
        'inspector_enabled' => false,
        'playground_enabled' => false,
        'environments' => ['local', 'testing'],
        'playground_inertia_component' => null,
        'inspector_show_pii' => false,
    ]);

    expect(Route::has('form-builder.playground'))->toBeFalse();
    expect(Route::has('form-builder.dev.fake-data'))->toBeFalse();

    $this->getJson('/_form-builder/playground')->assertNotFound();
    $this->postJson('/_form-builder/pg-gate-sample/dev/fake-data')->assertNotFound();
});

it('does not register dev routes in production, prod, or staging even when flags are enabled', function (string $env, array $allowedEnvironments): void {
    $router = $this->app->make(Router::class);
    $originalRoutes = $router->getRoutes();
    $originalEnv = $this->app->environment();

    try {
        config()->set('form-builder.dev.inspector_enabled', true);
        config()->set('form-builder.dev.playground_enabled', true);
        config()->set('form-builder.dev.environments', $allowedEnvironments);
        $this->app->detectEnvironment(static fn (): string => $env);

        $router->setRoutes(new RouteCollection);
        require __DIR__.'/../../routes/form-builder.php';
        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();

        expect(Route::has('form-builder.playground'))->toBeFalse();
        expect(Route::has('form-builder.dev.fake-data'))->toBeFalse();

        $this->getJson('/_form-builder/playground')->assertNotFound();
        $this->postJson('/_form-builder/pg-gate-sample/dev/fake-data')->assertNotFound();
    } finally {
        $this->app->detectEnvironment(static fn (): string => $originalEnv);
        $router->setRoutes($originalRoutes);
        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();
    }
})->with([
    'production with production allowlisted' => ['production', ['local', 'testing', 'production']],
    'prod with prod allowlisted' => ['prod', ['local', 'testing', 'prod']],
    'staging outside default allowlist' => ['staging', ['local', 'testing']],
]);

it('registers dev routes when enabled in testing and enforces VerifyFormContextToken including cross-tenant isolation', function (): void {
    $router = $this->app->make(Router::class);
    $originalRoutes = $router->getRoutes();
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(PgGateSampleForm::class);

    try {
        config()->set('form-builder.dev.inspector_enabled', true);
        config()->set('form-builder.dev.playground_enabled', true);
        config()->set('form-builder.dev.environments', ['local', 'testing']);
        config()->set('form-builder.dev.playground_inertia_component', null);

        $router->setRoutes(new RouteCollection);
        require __DIR__.'/../../routes/form-builder.php';
        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();

        expect(Route::has('form-builder.playground'))->toBeTrue();
        expect(Route::has('form-builder.dev.fake-data'))->toBeTrue();

        $playgroundResponse = $this->getJson('/_form-builder/playground?format=json');
        $playgroundResponse->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        expect((string) $playgroundResponse->headers->get('Cache-Control'))
            ->toContain('no-store')
            ->toContain('private');

        FormBuilder::resolveTenantUsing(
            static fn (?Request $request): ?string => $request?->header('X-Tenant-ID'),
        );

        $user = TestUser::query()->create([
            'name' => 'Dev Gate User',
            'email' => 'dev-gate@test.local',
        ]);

        // Missing context token must fail with 403.
        $this->actingAs($user)
            ->withHeader('X-Tenant-ID', 'tenant-a')
            ->postJson('/_form-builder/pg-gate-sample/dev/fake-data', ['seed' => 42])
            ->assertForbidden()
            ->assertJsonPath('error', InvalidContextTokenException::ERROR_CODE);

        // Issue a valid token bound to tenant-a.
        $tenantARequest = Request::create('/demo', 'GET');
        $tenantARequest->headers->set('X-Tenant-ID', 'tenant-a');
        $tenantARequest->setUserResolver(static fn () => $user);
        $tenantAToken = PgGateSampleForm::make()->toInertiaProps($tenantARequest)['contextToken'];

        // Cross-tenant token reuse must fail with 403.
        $this->actingAs($user)
            ->withHeader('X-Tenant-ID', 'tenant-b')
            ->postJson('/_form-builder/pg-gate-sample/dev/fake-data', [
                'contextToken' => $tenantAToken,
                'seed' => 42,
            ])
            ->assertForbidden()
            ->assertJsonPath('error', InvalidContextTokenException::ERROR_CODE);

        // Valid same-tenant token succeeds with deterministic fake data.
        $okResponse = $this->actingAs($user)
            ->withHeader('X-Tenant-ID', 'tenant-a')
            ->postJson('/_form-builder/pg-gate-sample/dev/fake-data', [
                'contextToken' => $tenantAToken,
                'seed' => 42,
            ]);
        $okResponse->assertOk()
            ->assertJsonPath('seed', 42)
            ->assertJsonStructure(['seed', 'values' => ['email', 'password', 'api_secret', 'recovery_note'], 'redactedPaths']);
    } finally {
        FormBuilder::resolveTenantUsing(null);
        $router->setRoutes($originalRoutes);
        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();
    }
});

it('omits dev metadata from SchemaSerializer when disabled or in production, and emits it when enabled in testing', function (): void {
    $serializer = $this->app->make(SchemaSerializer::class);
    $form = PgGateSampleForm::make();
    $request = Request::create('/demo', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_pg_gate_dev');
    $session->start();
    $request->setLaravelSession($session);

    config()->set('form-builder.dev.inspector_enabled', false);
    $disabledSchema = $serializer->serialize($form, $request);
    expect($disabledSchema)->not->toHaveKey('dev');

    config()->set('form-builder.dev.inspector_enabled', true);
    config()->set('form-builder.dev.environments', ['local', 'testing', 'production']);
    $originalEnv = $this->app->environment();
    $this->app->detectEnvironment(static fn (): string => 'production');
    $prodSchema = $serializer->serialize($form, $request);
    expect($prodSchema)->not->toHaveKey('dev');

    $this->app->detectEnvironment(static fn (): string => $originalEnv);
    $enabledSchema = $serializer->serialize($form, $request);
    expect($enabledSchema)->toHaveKey('dev');
    expect($enabledSchema['dev']['inspectorEnabled'])->toBeTrue();
    expect($enabledSchema['dev']['redactedPaths'])->toContain('password', 'api_secret', 'recovery_note');
    expect($enabledSchema['dev']['fakeDataEndpoint'])->toBe('/_form-builder/pg-gate-sample/dev/fake-data');
});

it('serves content-negotiated JSON and escaped HTML with security headers and redaction from PlaygroundController', function (): void {
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(PgGateSampleForm::class);
    $registry->registerField('pg-custom-rating', PgGateCustomField::class);

    config()->set('form-builder.dev.playground_enabled', true);
    config()->set('form-builder.dev.inspector_enabled', true);
    config()->set('form-builder.dev.playground_inertia_component', null);

    $controller = $this->app->make(PlaygroundController::class);

    $jsonResponse = $controller->__invoke(Request::create('/_form-builder/playground?format=json', 'GET'));
    expect($jsonResponse->getStatusCode())->toBe(200);
    expect($jsonResponse->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    expect($jsonResponse->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');

    $payload = json_decode((string) $jsonResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
    expect($payload['themes'])->toBe(['default', 'minimal', 'bordered']);
    expect($payload['densities'])->toBe(['compact', 'comfortable', 'spacious']);
    expect($payload['states'])->toBe(['default', 'filled', 'disabled', 'readonly', 'loading', 'warning', 'error']);

    $builtIn = array_values(array_filter($payload['fields'], static fn (array $entry): bool => $entry['category'] === 'built_in'));
    $custom = array_values(array_filter($payload['fields'], static fn (array $entry): bool => $entry['category'] === 'custom'));
    expect($builtIn)->toHaveCount(21);
    expect($custom)->toHaveCount(1);
    expect($custom[0]['key'])->toBe('pg-custom-rating');

    $passwordEntry = null;
    foreach ($builtIn as $entry) {
        if ($entry['key'] === 'password') {
            $passwordEntry = $entry;
        }
    }
    expect($passwordEntry)->not->toBeNull();
    expect($passwordEntry['isSensitive'])->toBeTrue();
    expect($passwordEntry['sampleValue'])->toBe(Redactor::MASK);

    $htmlResponse = $controller->__invoke(Request::create('/_form-builder/playground', 'GET'));
    expect($htmlResponse->getStatusCode())->toBe(200);
    expect($htmlResponse->headers->get('Content-Type'))->toContain('text/html');
    expect($htmlResponse->headers->get('Cache-Control'))->toContain('no-store');
    expect((string) $htmlResponse->getContent())->toContain('?format=json')->toContain('[REDACTED]');

    // Controller defense-in-depth re-check when config flips false mid-request.
    config()->set('form-builder.dev.playground_enabled', false);
    expect(fn () => $controller->__invoke(Request::create('/_form-builder/playground', 'GET')))
        ->toThrow(NotFoundHttpException::class);
});

it('validates seed, enforces defense-in-depth 404, and returns deterministic fakeData from PlaygroundController', function (): void {
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(PgGateSampleForm::class);

    config()->set('form-builder.dev.inspector_enabled', false);
    $controller = $this->app->make(PlaygroundController::class);

    expect(fn () => $controller->fakeData(Request::create('/_form-builder/pg-gate-sample/dev/fake-data', 'POST'), 'pg-gate-sample'))
        ->toThrow(NotFoundHttpException::class);

    config()->set('form-builder.dev.inspector_enabled', true);

    $invalid = $controller->fakeData(
        Request::create('/_form-builder/pg-gate-sample/dev/fake-data', 'POST', ['seed' => 0]),
        'pg-gate-sample',
    );
    expect($invalid->getStatusCode())->toBe(422);

    $first = $controller->fakeData(
        Request::create('/_form-builder/pg-gate-sample/dev/fake-data', 'POST', ['seed' => 42]),
        'pg-gate-sample',
    );
    $second = $controller->fakeData(
        Request::create('/_form-builder/pg-gate-sample/dev/fake-data', 'POST', ['seed' => 42]),
        'pg-gate-sample',
    );

    expect($first->getStatusCode())->toBe(200);
    expect($first->getContent())->toBe($second->getContent());

    $decoded = json_decode((string) $first->getContent(), true, 512, JSON_THROW_ON_ERROR);
    expect($decoded['seed'])->toBe(42);
    expect($decoded['values'])->toHaveKeys(['email', 'password', 'api_secret', 'recovery_note']);
    expect($decoded['redactedPaths'])->toContain('password', 'api_secret', 'recovery_note');
});

it('prefers the RunFormMiddleware form instance in PlaygroundController::fakeData so record-dependent rules apply', function (): void {
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(PgGateRecordScopedForm::class);

    config()->set('form-builder.dev.inspector_enabled', true);

    $controller = $this->app->make(PlaygroundController::class);
    $vipRecord = new TestUser(['name' => 'VIP Record', 'email' => 'vip@test.local']);
    $standardRecord = new TestUser(['name' => 'Standard Record', 'email' => 'std@test.local']);

    // Without FORM_ATTRIBUTE, fallback resolution has no record so vip_note is omitted.
    $fallbackResponse = $controller->fakeData(
        Request::create('/_form-builder/pg-gate-record-scoped/dev/fake-data', 'POST', ['seed' => 42]),
        'pg-gate-record-scoped',
    );
    expect($fallbackResponse->getStatusCode())->toBe(200);
    $fallbackPayload = json_decode((string) $fallbackResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
    expect($fallbackPayload['values'])->toHaveKey('title')->not->toHaveKey('vip_note');

    // With FORM_ATTRIBUTE bound to a VIP record, vip_note is generated.
    $vipRequest = Request::create('/_form-builder/pg-gate-record-scoped/dev/fake-data', 'POST', ['seed' => 42]);
    $vipRequest->attributes->set(RunFormMiddleware::FORM_ATTRIBUTE, PgGateRecordScopedForm::make()->forRecord($vipRecord));
    $vipResponse = $controller->fakeData($vipRequest, 'pg-gate-record-scoped');
    expect($vipResponse->getStatusCode())->toBe(200);
    $vipPayload = json_decode((string) $vipResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
    expect($vipPayload['values'])->toHaveKeys(['title', 'vip_note']);

    // With FORM_ATTRIBUTE bound to a non-VIP record, vip_note is omitted.
    $stdRequest = Request::create('/_form-builder/pg-gate-record-scoped/dev/fake-data', 'POST', ['seed' => 42]);
    $stdRequest->attributes->set(RunFormMiddleware::FORM_ATTRIBUTE, PgGateRecordScopedForm::make()->forRecord($standardRecord));
    $stdResponse = $controller->fakeData($stdRequest, 'pg-gate-record-scoped');
    expect($stdResponse->getStatusCode())->toBe(200);
    $stdPayload = json_decode((string) $stdResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
    expect($stdPayload['values'])->toHaveKey('title')->not->toHaveKey('vip_note');
});
