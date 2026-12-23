<?php

declare(strict_types=1);

use Eidos\Forms\DevTools\Preview\PreviewRegistry;
use Eidos\Forms\Events\DevTools\FormPreviewedAsSubject;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Controllers\Dev\PreviewAsController;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

final class W4FPreviewForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-preview-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/w4f-preview-form', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('public_name')->label('Public name'),
            TextInput::make('admin_only')
                ->label('Admin only')
                ->canSee(static fn (array $context): bool => ($context['user']?->role ?? null) === 'admin'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function reloadW4FPreviewRoutes(): void
{
    $router = app(Router::class);
    $router->setRoutes(new RouteCollection);
    require __DIR__.'/../../../routes/form-builder.php';
    $router->getRoutes()->refreshNameLookups();
    $router->getRoutes()->refreshActionLookups();
}

function makeW4FPreviewContextToken(TestUser $viewer): string
{
    $now = now()->getTimestamp();

    return ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: W4FPreviewForm::class,
        formId: 'w4f-preview-form',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: null,
        ownerKey: 'user:'.$viewer->id,
        idempotencyKey: 'idem-w4f-preview',
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: $now,
        expiresAt: $now + 3600,
    ));
}

it('hard-404s PreviewAsController in production regardless of config flags', function (): void {
    config()->set('form-builder.dev.inspector_enabled', true);
    config()->set('form-builder.dev_tooling.preview_as.enabled', true);
    config()->set('form-builder.dev_tooling.preview_as.environments', ['local', 'testing', 'production']);

    $viewer = TestUser::query()->create(['name' => 'Admin', 'email' => 'prev-prod@test.local', 'role' => 'admin']);
    Gate::define('viewFormBuilderPreviewAs', static fn (): bool => true);
    app(FormBuilderRegistry::class)->register(W4FPreviewForm::class);

    $originalEnv = $this->app->environment();
    $this->app->detectEnvironment(static fn (): string => 'production');
    try {
        $req = Request::create('/_form-builder/w4f-preview-form/dev/preview-as', 'POST', ['persona' => 'guest']);
        $req->setUserResolver(static fn (): TestUser => $viewer);
        $now = now()->getTimestamp();
        $req->attributes->set(VerifyFormContextToken::CONTEXT_ATTRIBUTE, new ContextTokenPayload(
            v: 1,
            purpose: 'form',
            formClass: W4FPreviewForm::class,
            formId: 'w4f-preview-form',
            version: 1,
            subjectType: null,
            subjectId: null,
            tenantId: null,
            ownerKey: 'user:'.$viewer->id,
            idempotencyKey: 'idem-prod',
            optimisticLockHash: null,
            allowedProviders: [],
            allowedUploads: [],
            issuedAt: $now,
            expiresAt: $now + 600,
        ));

        $response = app(PreviewAsController::class)->preview($req, 'w4f-preview-form');
        expect($response->getStatusCode())->toBe(404);
    } finally {
        $this->app->detectEnvironment(static fn (): string => $originalEnv);
    }
});

it('issues a read-only purpose=preview token, computes field visibility diffs, and rejects unauthorized viewers', function (): void {
    config()->set('form-builder.dev.inspector_enabled', true);
    config()->set('form-builder.dev_tooling.preview_as.enabled', true);
    config()->set('form-builder.dev_tooling.preview_as.environments', ['testing']);
    reloadW4FPreviewRoutes();

    $registry = app(FormBuilderRegistry::class);
    $registry->register(W4FPreviewForm::class);

    $admin = TestUser::query()->create(['name' => 'Admin', 'email' => 'prev-admin@test.local', 'role' => 'admin']);
    $member = TestUser::query()->create(['name' => 'Member', 'email' => 'prev-member@test.local', 'role' => 'user']);
    Gate::define('viewFormBuilderPreviewAs', static fn (TestUser $u): bool => $u->role === 'admin');

    app(PreviewRegistry::class)->registerPersonas([
        'member' => static fn (): TestUser => $member,
    ]);

    $adminToken = makeW4FPreviewContextToken($admin);
    $memberToken = makeW4FPreviewContextToken($member);

    // Unauthorized viewer -> 403 preview_forbidden.
    $this->actingAs($member)
        ->withHeader('X-Form-Context-Token', $memberToken)
        ->postJson('/_form-builder/w4f-preview-form/dev/preview-as', ['persona' => 'guest'])
        ->assertStatus(403)
        ->assertJsonPath('code', 'preview_forbidden');

    // Authorized admin previewing as member receives purpose='preview' token and diff.
    Event::fake([FormPreviewedAsSubject::class]);
    $res = $this->actingAs($admin)
        ->withHeader('X-Form-Context-Token', $adminToken)
        ->postJson('/_form-builder/w4f-preview-form/dev/preview-as', ['persona' => 'member']);

    $res->assertOk()
        ->assertJsonPath('schema.readOnly', true)
        ->assertJsonPath('schema.mode', 'view')
        ->assertJsonPath('diff.hiddenForSubject', ['admin_only']);

    $previewToken = (string) $res->json('previewToken');
    $req = Request::create('/_form-builder/w4f-preview-form/schema', 'GET');
    $req->setUserResolver(static fn (): TestUser => $admin);
    $payload = ContextSigner::verify($previewToken, $req, 'w4f-preview-form', allowSchemaLoad: true, allowPreview: true);
    expect($payload->purpose)->toBe('preview');

    // Verify caller auth user was restored after in-memory swap.
    expect(auth()->id())->toBe($admin->id);
    Event::assertDispatched(FormPreviewedAsSubject::class);
});
