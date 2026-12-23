<?php

declare(strict_types=1);

use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Headless\HeadlessErrorResponse;
use Eidos\Forms\Headless\HeadlessRequestGuard;
use Eidos\Forms\Headless\HeadlessSchemaFormat;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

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
            ->availableLocales(['en', 'fr'])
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

final class W4FHeadlessBadGuardForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-headless-bad-guard';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4f-headless-bad-guard', 'POST')
            ->headless(enabled: true, guard: 'nonexistent_guard', abilities: [], guest: false);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4FHeadlessGuestQueuedForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-headless-guest-queued';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4f-headless-guest-queued', 'POST')
            ->headless(enabled: true, guest: true)
            ->withoutBotDetection()
            ->queued(true);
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

it('fails closed with 401 when configured headless guard is undefined instead of falling back to web user (SEC-003)', function (): void {
    config()->set('form-builder.headless.enabled', true);
    reloadW4FHeadlessRoutes();

    app(FormBuilderRegistry::class)->register(W4FHeadlessBadGuardForm::class);
    $webUser = TestUser::query()->create(['name' => 'Web User', 'email' => 'web-fallback@test.local']);

    $this->actingAs($webUser, 'web')
        ->getJson('/api/_form-builder/v1/w4f-headless-bad-guard/schema')
        ->assertStatus(401)
        ->assertJsonPath('error.code', 'unauthenticated');
});

it('normalizes stateless guest session ID to 40 chars on submit and maps guest_headless: to guest:<hmac> on status poll (BE-4)', function (): void {
    Queue::fake();
    config()->set('form-builder.headless.enabled', true);
    reloadW4FHeadlessRoutes();

    app(FormBuilderRegistry::class)->register(W4FHeadlessGuestQueuedForm::class);

    $schemaRes = $this->getJson('/api/_form-builder/v1/w4f-headless-guest-queued/schema')
        ->assertOk();
    $contextToken = (string) $schemaRes->json('form.contextToken');

    $inspectRequest = Request::create('/');
    $inspectRequest->attributes->set(HeadlessRequestGuard::VERIFIED_REQUEST_ATTRIBUTE, true);
    $verified = ContextSigner::verify($contextToken, $inspectRequest, 'w4f-headless-guest-queued', true);
    expect($verified->ownerKey)->toStartWith('guest_headless:')
        ->and($verified->tokenId)->toBeString()->not->toBe('');

    $expectedSessionId = substr(hash('sha256', (string) $verified->tokenId), 0, 40);
    $expectedOwnerKey = 'guest:'.hash_hmac('sha256', $expectedSessionId, (string) config('app.key'));

    $submitRes = $this->withHeader('X-Form-Context', $contextToken)
        ->postJson('/api/_form-builder/v1/w4f-headless-guest-queued/submit', [
            'values' => ['email' => 'queued-guest@test.local'],
        ])
        ->assertStatus(202)
        ->assertJsonPath('status', 'queued');

    $statusUrl = (string) $submitRes->json('statusUrl');
    expect($statusUrl)->not->toBe('');

    $deferredRow = DB::table('form_deferred_submissions')
        ->where('form_key', 'w4f-headless-guest-queued')
        ->first();
    expect($deferredRow)->not->toBeNull()
        ->and($deferredRow?->owner_key)->toBe($expectedOwnerKey);

    $this->withHeader('X-Form-Context', $contextToken)
        ->getJson($statusUrl)
        ->assertOk()
        ->assertJsonPath('id', $deferredRow->id)
        ->assertJsonPath('status', 'queued');

    // A different stateless guest context token cannot read the first guest's status.
    $otherSchemaRes = $this->getJson('/api/_form-builder/v1/w4f-headless-guest-queued/schema')->assertOk();
    $otherToken = (string) $otherSchemaRes->json('form.contextToken');
    $this->withHeader('X-Form-Context', $otherToken)
        ->getJson($statusUrl)
        ->assertStatus(404)
        ->assertJsonPath('error.code', 'record_not_found');
});

it('enforces HeadlessRequestGuard and accepts X-Form-Context on headless sub-routes (SEC-004/CTR-1)', function (): void {
    config()->set('form-builder.headless.enabled', true);
    reloadW4FHeadlessRoutes();

    $registry = app(FormBuilderRegistry::class);
    $registry->register(W4FHeadlessAuthForm::class);
    $registry->register(W4FHeadlessOptOutForm::class);

    // Unauthenticated call to sub-route fails closed 401.
    $this->getJson('/api/_form-builder/v1/w4f-headless-auth/i18n/fr')
        ->assertStatus(401)
        ->assertJsonPath('error.code', 'unauthenticated');

    $user = TestUser::query()->create(['name' => 'Subroute User', 'email' => 'subroute@test.local']);

    // Opt-out form is rejected 404 even when authenticated.
    $this->actingAs($user)
        ->getJson('/api/_form-builder/v1/w4f-headless-optout/i18n/fr')
        ->assertStatus(404)
        ->assertJsonPath('error.code', 'form_not_found');

    // Missing X-Form-Context token is rejected 403 invalid_context_token.
    $this->actingAs($user)
        ->getJson('/api/_form-builder/v1/w4f-headless-auth/i18n/fr')
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'invalid_context_token');

    $schemaRes = $this->actingAs($user)
        ->getJson('/api/_form-builder/v1/w4f-headless-auth/schema')
        ->assertOk();
    $contextToken = (string) $schemaRes->json('form.contextToken');

    // Canonical X-Form-Context header is accepted on headless sub-route.
    $this->actingAs($user)
        ->withHeader('X-Form-Context', $contextToken)
        ->getJson('/api/_form-builder/v1/w4f-headless-auth/i18n/fr')
        ->assertOk()
        ->assertJsonPath('locale', 'fr')
        ->assertJsonPath('dir', 'ltr');
});

it('rejects guest_headless context tokens replayed on web context refresh and drafts endpoints with 403 (SEC-015)', function (): void {
    config()->set('form-builder.headless.enabled', true);
    reloadW4FHeadlessRoutes();

    app(FormBuilderRegistry::class)->register(W4FHeadlessGuestForm::class);

    $schemaRes = $this->getJson('/api/_form-builder/v1/w4f-headless-guest/schema')->assertOk();
    $contextToken = (string) $schemaRes->json('form.contextToken');

    /** @var array<string, mixed> $decoded */
    $decoded = json_decode(Crypt::decryptString($contextToken), true, 16, JSON_THROW_ON_ERROR);
    expect($decoded['ownerKey'] ?? null)->toBeString()->toStartWith('guest_headless:');

    $this->withHeader('X-Form-Context-Token', $contextToken)
        ->postJson('/_form-builder/w4f-headless-guest/context/refresh')
        ->assertStatus(403)
        ->assertJsonPath('code', FormErrorCode::InvalidContextToken->value);

    $this->withHeader('X-Form-Context', $contextToken)
        ->postJson('/_form-builder/w4f-headless-guest/context/refresh')
        ->assertStatus(403)
        ->assertJsonPath('code', FormErrorCode::InvalidContextToken->value);

    $this->withHeader('X-Form-Context-Token', $contextToken)
        ->getJson('/_form-builder/w4f-headless-guest/drafts')
        ->assertStatus(403)
        ->assertJsonPath('code', FormErrorCode::InvalidContextToken->value);
});
