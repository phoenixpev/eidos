<?php

declare(strict_types=1);

use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Headless\HeadlessErrorResponse;
use Eidos\Forms\Headless\HeadlessSchemaFormat;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;

final class W4FHeadlessAuthForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-headless-auth';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4f-headless-auth', 'POST')
            ->headless(enabled: true, guard: 'web', abilities: [], guest: false);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return ['saved' => $data['title'] ?? null];
    }
}

final class W4FHeadlessGuestForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-headless-guest';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4f-headless-guest', 'POST')
            ->headless(enabled: true, guest: true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('email')->label('Email')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4FHeadlessOptOutForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-headless-optout';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/w4f-headless-optout', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('note')->label('Note'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function reloadW4FHeadlessRoutes(): void
{
    $router = app(Router::class);
    $router->setRoutes(new RouteCollection);
    require __DIR__.'/../../../routes/form-builder.php';
    $router->getRoutes()->refreshNameLookups();
    $router->getRoutes()->refreshActionLookups();
}

it('builds the canonical headless { error: { code, message } } envelope with schema format header', function (): void {
    $response = HeadlessErrorResponse::make('custom_code', 'Something failed.', 422, ['field' => 'email']);
    expect($response->getStatusCode())->toBe(422);
    expect($response->headers->get(HeadlessSchemaFormat::HEADER))->toBe('1');
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    expect($response->getData(true))->toBe([
        'error' => [
            'code' => 'custom_code',
            'message' => 'Something failed.',
            'details' => ['field' => 'email'],
        ],
    ]);
});

it('enforces schema format negotiation, 404 form_not_found, 401 unauthenticated, and 413 payload cap', function (): void {
    config()->set('form-builder.headless.enabled', true);
    config()->set('form-builder.headless.max_payload_kb', 1);
    config()->set('form-builder.headless.supported_schema_formats', [1]);
    reloadW4FHeadlessRoutes();

    $registry = app(FormBuilderRegistry::class);
    $registry->register(W4FHeadlessAuthForm::class);
    $registry->register(W4FHeadlessOptOutForm::class);

    // Unsupported schema format -> 406 unsupported_schema_format.
    $this->withHeader(HeadlessSchemaFormat::HEADER, '99')
        ->getJson('/api/_form-builder/v1/w4f-headless-auth/schema')
        ->assertStatus(406)
        ->assertJsonPath('error.code', 'unsupported_schema_format')
        ->assertJsonPath('error.details.supported', [1]);

    // Clear default header so subsequent requests negotiate normally.
    $this->flushHeaders();

    // Unknown or non-headless form -> 404 form_not_found.
    $this->getJson('/api/_form-builder/v1/does-not-exist/schema')
        ->assertStatus(404)
        ->assertJsonPath('error.code', 'form_not_found');
    $this->getJson('/api/_form-builder/v1/w4f-headless-optout/schema')
        ->assertStatus(404)
        ->assertJsonPath('error.code', 'form_not_found');

    // Auth-required form without user -> 401 unauthenticated.
    $this->getJson('/api/_form-builder/v1/w4f-headless-auth/schema')
        ->assertStatus(401)
        ->assertJsonPath('error.code', 'unauthenticated');

    // Authenticated schema load succeeds and returns contextToken + links.
    $user = TestUser::query()->create(['name' => 'API User', 'email' => 'headless@test.local']);
    $schemaRes = $this->actingAs($user)
        ->getJson('/api/_form-builder/v1/w4f-headless-auth/schema')
        ->assertOk()
        ->assertHeader(HeadlessSchemaFormat::HEADER, '1')
        ->assertJsonPath('schemaFormat', 1)
        ->assertJsonStructure(['schemaFormat', 'form' => ['contextToken', 'endpoint'], 'links' => ['submit', 'validate']]);

    $contextToken = (string) $schemaRes->json('form.contextToken');

    // Oversized payload > 1KB -> 413 payload_too_large.
    $this->actingAs($user)
        ->withHeader('X-Form-Context', $contextToken)
        ->postJson('/api/_form-builder/v1/w4f-headless-auth/submit', [
            'values' => ['title' => str_repeat('A', 2048)],
        ])
        ->assertStatus(413)
        ->assertJsonPath('error.code', 'payload_too_large');

    // Valid submit succeeds with 201 completed.
    $this->actingAs($user)
        ->withHeader('X-Form-Context', $contextToken)
        ->postJson('/api/_form-builder/v1/w4f-headless-auth/submit', [
            'values' => ['title' => 'Hello Headless'],
        ])
        ->assertStatus(201)
        ->assertJsonPath('status', 'completed');
});

it('fails closed on guest headless submissions lacking bot detection', function (): void {
    config()->set('form-builder.headless.enabled', true);
    config()->set('form-builder.bot_detection.apply_by_default', false);
    reloadW4FHeadlessRoutes();

    app(FormBuilderRegistry::class)->register(W4FHeadlessGuestForm::class);

    $schemaRes = $this->getJson('/api/_form-builder/v1/w4f-headless-guest/schema')->assertOk();
    $contextToken = (string) $schemaRes->json('form.contextToken');

    $this->withHeader('X-Form-Context', $contextToken)
        ->postJson('/api/_form-builder/v1/w4f-headless-guest/submit', [
            'values' => ['email' => 'guest@test.local'],
        ])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'bot_check_failed');
});
