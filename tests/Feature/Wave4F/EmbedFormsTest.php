<?php

declare(strict_types=1);

use Eidos\Forms\Embed\EmbedAuth;
use Eidos\Forms\Embed\EmbedMode;
use Eidos\Forms\Embed\EmbedPolicy;
use Eidos\Forms\Embed\EmbedTokenService;
use Eidos\Forms\Embed\OriginValidator;
use Eidos\Forms\Events\Ux\EmbedOriginRejected;
use Eidos\Forms\Events\Ux\EmbedSessionStarted;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;

final class W4FEmbedGuestForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-embed-guest';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4f-embed-guest', 'POST')
            ->embeddable(true, [
                'modes' => [EmbedMode::Iframe, EmbedMode::CustomElement],
                'auth' => EmbedAuth::Guest,
                'allowedOrigins' => ['https://portal.partner.test', 'https://*.sub.partner.test'],
                'allowPrefill' => ['ref'],
            ]);
    }

    public function schema(): array
    {
        return [
            TextInput::make('ref')->label('Reference'),
            TextInput::make('internal')->label('Internal'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4FEmbedTokenForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-embed-token';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4f-embed-token', 'POST')
            ->embeddable(true, [
                'modes' => [EmbedMode::Iframe, EmbedMode::CustomElement],
                'auth' => EmbedAuth::Token,
                'allowedOrigins' => ['https://secure.partner.test'],
            ]);
    }

    public function schema(): array
    {
        return [
            TextInput::make('message')->label('Message'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function reloadW4FEmbedRoutes(): void
{
    $router = app(Router::class);
    $router->setRoutes(new RouteCollection);
    require __DIR__.'/../../../routes/form-builder.php';
    $router->getRoutes()->refreshNameLookups();
    $router->getRoutes()->refreshActionLookups();
}

it('validates exact origins and single-label wildcards while rejecting wildcard, CRLF, semicolon, userinfo, and paths', function (): void {
    expect(OriginValidator::normalizeExactOrigin('https://PORTAL.Example.COM:443'))->toBe('https://portal.example.com');
    expect(OriginValidator::normalizeExactOrigin('https://portal.example.com:8443'))->toBe('https://portal.example.com:8443');
    expect(OriginValidator::normalizeExactOrigin('http://localhost:3000', allowHttp: false))->toBeNull();
    expect(OriginValidator::normalizeExactOrigin('http://localhost:3000', allowHttp: true))->toBe('http://localhost:3000');

    foreach ([
        '*',
        'https://*',
        'https://*.example.com',
        "https://evil.test\r\nX-Injected: 1",
        "https://evil.test\n",
        'https://evil.test;https://good.test',
        'https://user:pass@evil.test',
        'https://evil.test/path',
        'https://evil.test?q=1',
        'https://evil.test#frag',
    ] as $badOrigin) {
        expect(OriginValidator::normalizeExactOrigin($badOrigin, allowHttp: true))->toBeNull();
    }

    expect(OriginValidator::normalizePattern('*'))->toBeNull();
    expect(OriginValidator::normalizePattern('https://*'))->toBeNull();
    expect(OriginValidator::normalizePattern('https://*.*.example.com'))->toBeNull();
    expect(OriginValidator::normalizePattern("https://*.example.com\r\n"))->toBeNull();
    expect(OriginValidator::normalizePattern('https://*.example.com;'))->toBeNull();

    // Single-label wildcard semantics.
    $patterns = ['https://*.partner.test'];
    expect(OriginValidator::isAllowed('https://app.partner.test', $patterns))->toBeTrue();
    expect(OriginValidator::isAllowed('https://a.b.partner.test', $patterns))->toBeFalse();
    expect(OriginValidator::isAllowed('https://partner.test', $patterns))->toBeFalse();
    expect(OriginValidator::isAllowed('https://app.partner.test:8443', $patterns))->toBeFalse();

    // Redirect URL safety.
    expect(OriginValidator::isSafeRedirectUrl('https://portal.test/thanks', 'https://portal.test'))->toBeTrue();
    expect(OriginValidator::isSafeRedirectUrl('javascript:alert(1)', 'https://portal.test'))->toBeFalse();
    expect(OriginValidator::isSafeRedirectUrl('https://evil.test/phish', 'https://portal.test'))->toBeFalse();
});

it('serves exact frame-ancestors CSP, omits Access-Control-Allow-Credentials, and filters prefill on embed document/session/preflight', function (): void {
    config()->set('form-builder.embed.enabled', true);
    config()->set('form-builder.embed.allowed_origins', []);
    reloadW4FEmbedRoutes();

    $registry = app(FormBuilderRegistry::class);
    $registry->register(W4FEmbedGuestForm::class);
    $registry->register(W4FEmbedTokenForm::class);

    Event::fake([EmbedSessionStarted::class, EmbedOriginRejected::class]);

    // Exact origin allowed; wildcard pattern resolves to the exact validated origin.
    $doc = $this->get('/_form-builder/w4f-embed-guest/embed?origin=https://app.sub.partner.test&prefill[ref]=OK&prefill[internal]=SECRET');
    $doc->assertOk();
    $doc->assertHeader('Content-Security-Policy', 'frame-ancestors https://app.sub.partner.test');
    $doc->assertHeader('Referrer-Policy', 'no-referrer');
    $doc->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($doc->headers->has('X-Frame-Options'))->toBeFalse();
    expect($doc->headers->has('Access-Control-Allow-Credentials'))->toBeFalse();
    $matches = [];
    expect(preg_match('/data-fb-bootstrap="([^"]+)"/', (string) $doc->getContent(), $matches))->toBe(1);
    $bootstrap = json_decode(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true, 512, JSON_THROW_ON_ERROR);
    expect($bootstrap['prefill']['ref'])->toBe('OK');
    expect(array_key_exists('internal', $bootstrap['prefill']))->toBeFalse();
    expect($doc->getContent())->not->toContain('SECRET');

    Event::assertDispatched(EmbedSessionStarted::class);

    // Multi-label subdomain and CRLF/wildcard origins rejected with 403.
    $this->get('/_form-builder/w4f-embed-guest/embed?origin=https://a.b.sub.partner.test')
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'origin_not_allowed');
    $this->get('/_form-builder/w4f-embed-guest/embed?origin='.urlencode('https://*.sub.partner.test'))
        ->assertStatus(403);
    $this->get('/_form-builder/w4f-embed-guest/embed?origin='.urlencode('https://portal.partner.test;'))
        ->assertStatus(403);

    Event::assertDispatched(EmbedOriginRejected::class);

    // Session endpoint requires Origin header == body origin and never emits Allow-Credentials.
    $this->withHeader('Origin', 'https://portal.partner.test')
        ->postJson('/_form-builder/w4f-embed-guest/embed/session', ['origin' => 'https://app.sub.partner.test'])
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'origin_not_allowed');

    $sessionRes = $this->withHeader('Origin', 'https://portal.partner.test')
        ->postJson('/_form-builder/w4f-embed-guest/embed/session', ['origin' => 'https://portal.partner.test']);
    $sessionRes->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', 'https://portal.partner.test')
        ->assertHeader('Vary', 'Origin')
        ->assertJsonStructure(['schema', 'embedSession', 'expiresAt']);
    expect($sessionRes->headers->has('Access-Control-Allow-Credentials'))->toBeFalse();

    // Preflight omits Allow-Credentials and returns exact origin.
    $preflight = $this->withHeader('Origin', 'https://portal.partner.test')
        ->options('/_form-builder/w4f-embed-guest/embed/session');
    $preflight->assertNoContent();
    $preflight->assertHeader('Access-Control-Allow-Origin', 'https://portal.partner.test');
    expect($preflight->headers->has('Access-Control-Allow-Credentials'))->toBeFalse();
});

it('enforces purpose separation between embed_token and embed_session and validates token-auth embeds', function (): void {
    config()->set('form-builder.embed.enabled', true);
    reloadW4FEmbedRoutes();

    $registry = app(FormBuilderRegistry::class);
    $registry->register(W4FEmbedTokenForm::class);

    $user = TestUser::query()->create(['name' => 'Embed User', 'email' => 'embed@test.local']);
    $tokens = app(EmbedTokenService::class);

    $embedToken = $tokens->mintEmbedToken('w4f-embed-token', 'https://secure.partner.test', $user, 'tenant-1');
    $session = $tokens->mintSession('w4f-embed-token', 'https://secure.partner.test', 'tenant-1', $user->getMorphClass(), (string) $user->id);

    // Tokens are never interchangeable across purposes or origins or tenants.
    expect($tokens->verifySession($embedToken, 'w4f-embed-token', 'https://secure.partner.test', 'tenant-1'))->toBeNull();
    expect($tokens->verifyEmbedToken($session['token'], 'w4f-embed-token', 'https://secure.partner.test', 'tenant-1'))->toBeNull();
    expect($tokens->verifyEmbedToken($embedToken, 'w4f-embed-token', 'https://other.partner.test', 'tenant-1'))->toBeNull();
    expect($tokens->verifyEmbedToken($embedToken, 'w4f-embed-token', 'https://secure.partner.test', 'tenant-2'))->toBeNull();

    // Missing or invalid token returns 401.
    $this->get('/_form-builder/w4f-embed-token/embed?origin=https://secure.partner.test')
        ->assertStatus(401)
        ->assertJsonPath('error.code', 'embed_token_invalid');

    // Valid token renders document.
    $this->get('/_form-builder/w4f-embed-token/embed?origin=https://secure.partner.test&token='.urlencode($embedToken))
        ->assertStatus(401); // Tenant mismatch: request has null tenant while token binds tenant-1.

    $nullTenantToken = $tokens->mintEmbedToken('w4f-embed-token', 'https://secure.partner.test', $user, null);
    $this->get('/_form-builder/w4f-embed-token/embed?origin=https://secure.partner.test&token='.urlencode($nullTenantToken))
        ->assertOk()
        ->assertHeader('Content-Security-Policy', 'frame-ancestors https://secure.partner.test');

    // Global kill switch fails closed.
    config()->set('form-builder.embed.enabled', false);
    expect(app(EmbedPolicy::class)->allows(new W4FEmbedTokenForm, 'https://secure.partner.test', null))->toBeFalse();
});

final class W4FEmbedRevocableForm extends AbstractForm
{
    public static bool $embedEnabled = true;

    /** @var list<string> */
    public static array $allowedOrigins = ['https://revocable.partner.test'];

    public function id(): string
    {
        return 'w4f-embed-revocable';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4f-embed-revocable', 'POST')
            ->embeddable(self::$embedEnabled, [
                'modes' => [EmbedMode::Iframe, EmbedMode::CustomElement],
                'auth' => EmbedAuth::Guest,
                'allowedOrigins' => self::$allowedOrigins,
            ]);
    }

    public function schema(): array
    {
        return [
            TextInput::make('message')->label('Message'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

it('rejects an in-flight embed_session token after revoking its origin or disabling embed on the form (SEC-018)', function (): void {
    config()->set('form-builder.embed.enabled', true);
    config()->set('form-builder.embed.allowed_origins', []);
    reloadW4FEmbedRoutes();

    W4FEmbedRevocableForm::$embedEnabled = true;
    W4FEmbedRevocableForm::$allowedOrigins = ['https://revocable.partner.test'];

    try {
        app(FormBuilderRegistry::class)->register(W4FEmbedRevocableForm::class);

        $sessionRes = $this->withHeader('Origin', 'https://revocable.partner.test')
            ->postJson('/_form-builder/w4f-embed-revocable/embed/session', [
                'origin' => 'https://revocable.partner.test',
            ])
            ->assertOk();

        $embedSession = (string) $sessionRes->json('embedSession');
        $contextToken = (string) $sessionRes->json('schema.contextToken');
        expect($embedSession)->not->toBe('')
            ->and($contextToken)->not->toBe('');

        // In-flight session works while origin is allowlisted and embed is enabled.
        $this->withHeaders([
            'X-Form-Context-Token' => $contextToken,
            ContextSigner::EMBED_SESSION_HEADER => $embedSession,
        ])
            ->postJson('/_form-builder/w4f-embed-revocable/validate', [
                'message' => 'valid-before-revoke',
            ])
            ->assertNoContent();

        // Revoking the origin invalidates the in-flight embed_session immediately.
        W4FEmbedRevocableForm::$allowedOrigins = ['https://other.partner.test'];
        $this->withHeaders([
            'X-Form-Context-Token' => $contextToken,
            ContextSigner::EMBED_SESSION_HEADER => $embedSession,
        ])
            ->postJson('/_form-builder/w4f-embed-revocable/validate', [
                'message' => 'after-origin-revoke',
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', FormErrorCode::InvalidContextToken->value);

        // Restoring the origin and disabling embed on the form also invalidates the in-flight embed_session.
        W4FEmbedRevocableForm::$allowedOrigins = ['https://revocable.partner.test'];
        W4FEmbedRevocableForm::$embedEnabled = false;
        $this->withHeaders([
            'X-Form-Context-Token' => $contextToken,
            ContextSigner::EMBED_SESSION_HEADER => $embedSession,
        ])
            ->postJson('/_form-builder/w4f-embed-revocable/validate', [
                'message' => 'after-embed-disabled',
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', FormErrorCode::InvalidContextToken->value);
    } finally {
        W4FEmbedRevocableForm::$embedEnabled = true;
        W4FEmbedRevocableForm::$allowedOrigins = ['https://revocable.partner.test'];
    }
});
