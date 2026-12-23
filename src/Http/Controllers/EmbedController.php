<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Embed\EmbedAuth;
use Eidos\Forms\Embed\EmbedMode;
use Eidos\Forms\Embed\EmbedPolicy;
use Eidos\Forms\Embed\EmbedTokenService;
use Eidos\Forms\Embed\OriginValidator;
use Eidos\Forms\Events\Ux\EmbedOriginRejected;
use Eidos\Forms\Events\Ux\EmbedSessionStarted;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\I18n\LangFilesTranslationStore;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Cookieless iframe document, session mint/refresh, and CORS preflight controller.
 *
 * Security invariants:
 * - Fails closed when `form-builder.embed.enabled` is false or form is not embeddable.
 * - Emits exact validated origin in `frame-ancestors` and `Access-Control-Allow-Origin` (never `*`, never raw wildcards).
 * - Never emits `Access-Control-Allow-Credentials`.
 */
final class EmbedController
{
    public const string EMBED_OWNER_KEY_ATTRIBUTE = 'form_builder_embed_owner_key';

    public function __construct(
        private readonly Container $container,
        private readonly EmbedPolicy $policy,
        private readonly EmbedTokenService $tokens,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function document(Request $request, string $formKey): Response
    {
        $form = $this->resolveEmbeddableForm($formKey);
        if (! $form instanceof AbstractForm || ! $this->policy->allowsMode($form, EmbedMode::Iframe)) {
            return $this->embedError(FormErrorCode::FormNotFound, 'Embed is not available for this form.', Response::HTTP_NOT_FOUND);
        }

        $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolve($request, enforceStrict: false);
        $allowHttp = $this->policy->allowsHttpOrigins();
        $rawOrigin = $request->query('origin');
        $exactOrigin = is_string($rawOrigin) ? OriginValidator::normalizeExactOrigin($rawOrigin, $allowHttp) : null;

        if ($exactOrigin === null || ! $this->policy->allows($form, $exactOrigin, $tenantId)) {
            $this->dispatchRejected($formKey, is_string($rawOrigin) ? $rawOrigin : '', $tenantId);

            return $this->embedError(FormErrorCode::OriginNotAllowed, 'This origin is not permitted to embed the form.', Response::HTTP_FORBIDDEN);
        }

        $embedConfig = $this->policy->readFormEmbedConfig($form->getConfig());
        $auth = $this->resolveEmbedAuth($embedConfig);
        $userType = null;
        $userId = null;

        if ($auth === EmbedAuth::Token) {
            $rawToken = $request->query('token');
            $claims = is_string($rawToken)
                ? $this->tokens->verifyEmbedToken($rawToken, $formKey, $exactOrigin, $tenantId, $allowHttp)
                : null;

            if ($claims === null) {
                return $this->embedError(FormErrorCode::EmbedTokenInvalid, 'The embed authorization token is invalid or expired.', Response::HTTP_UNAUTHORIZED);
            }

            $userType = $claims->userType;
            $userId = $claims->userId;
        }

        $rawInstance = $request->query('instance');
        $instance = is_string($rawInstance) && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $rawInstance) === 1
            ? $rawInstance
            : (string) Str::ulid();

        $locale = $this->sanitizeLocale($request->query('locale'));
        $prefill = $this->filterPrefill($request->query('prefill'), $embedConfig);

        $session = $this->tokens->mintSession(
            formKey: $formKey,
            origin: $exactOrigin,
            tenantId: $tenantId,
            userType: $userType,
            userId: $userId,
            ttlMinutes: $this->sessionTtlMinutes(),
            allowHttp: $allowHttp,
        );

        // GET embed render is strictly read-only (no draft creation, telemetry, or idempotency reservation).
        $schema = $this->serializeSchemaForEmbed($form, $request, $session['sid']);
        $title = $this->resolveTitle($form, $schema);
        $dir = $this->isRtlLocale($locale) ? 'rtl' : 'ltr';
        $bundleUrl = $this->resolveBundleUrl();

        $bootstrap = [
            'schema' => $schema,
            'embedSession' => $session['token'],
            'expiresAt' => $session['expiresAt'],
            'parentOrigin' => $exactOrigin,
            'instance' => $instance,
            'formKey' => $formKey,
            'locale' => $locale,
            'prefill' => $prefill,
        ];

        $bootstrapJson = json_encode(
            $bootstrap,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR,
        );

        /** @var Factory $viewFactory */
        $viewFactory = $this->container->make('view');
        $viewData = [
            'locale' => $locale,
            'dir' => $dir,
            'title' => $title,
            'instance' => $instance,
            'formKey' => $formKey,
            'bootstrapJson' => $bootstrapJson,
            'bundleUrl' => $bundleUrl,
        ];
        $html = $this->renderPackageView(
            $viewFactory,
            'form-builder::embed.frame',
            dirname(__DIR__, 3).'/resources/views/embed/frame.blade.php',
            $viewData,
        );

        $this->dispatchStarted($formKey, $exactOrigin, $tenantId, EmbedMode::Iframe->value);

        $response = new Response($html, Response::HTTP_OK, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => "frame-ancestors {$exactOrigin}",
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->headers->remove('X-Frame-Options');

        return $response;
    }

    public function session(Request $request, string $formKey): JsonResponse
    {
        $form = $this->resolveEmbeddableForm($formKey);
        if (! $form instanceof AbstractForm || ! $this->policy->allowsMode($form, EmbedMode::CustomElement)) {
            return $this->embedError(FormErrorCode::FormNotFound, 'Embed is not available for this form.', Response::HTTP_NOT_FOUND);
        }

        $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolve($request, enforceStrict: false);
        $allowHttp = $this->policy->allowsHttpOrigins();

        $rawHeaderOrigin = $request->header('Origin');
        $rawBodyOrigin = $request->input('origin');

        $headerOrigin = is_string($rawHeaderOrigin) ? OriginValidator::normalizeExactOrigin($rawHeaderOrigin, $allowHttp) : null;
        $bodyOrigin = is_string($rawBodyOrigin) ? OriginValidator::normalizeExactOrigin($rawBodyOrigin, $allowHttp) : null;

        if (
            $headerOrigin === null
            || $bodyOrigin === null
            || ! hash_equals($headerOrigin, $bodyOrigin)
            || ! $this->policy->allows($form, $headerOrigin, $tenantId)
        ) {
            $this->dispatchRejected($formKey, is_string($rawBodyOrigin) ? $rawBodyOrigin : '', $tenantId);

            return $this->embedError(FormErrorCode::OriginNotAllowed, 'This origin is not permitted to mint an embed session.', Response::HTTP_FORBIDDEN);
        }

        $embedConfig = $this->policy->readFormEmbedConfig($form->getConfig());
        $auth = $this->resolveEmbedAuth($embedConfig);
        $userType = null;
        $userId = null;

        if ($auth === EmbedAuth::Token) {
            $rawToken = $request->input('token');
            $claims = is_string($rawToken)
                ? $this->tokens->verifyEmbedToken($rawToken, $formKey, $headerOrigin, $tenantId, $allowHttp)
                : null;

            if ($claims === null) {
                return $this->embedError(FormErrorCode::EmbedTokenInvalid, 'The embed authorization token is invalid or expired.', Response::HTTP_UNAUTHORIZED);
            }

            $userType = $claims->userType;
            $userId = $claims->userId;
        }

        $session = $this->tokens->mintSession(
            formKey: $formKey,
            origin: $headerOrigin,
            tenantId: $tenantId,
            userType: $userType,
            userId: $userId,
            ttlMinutes: $this->sessionTtlMinutes(),
            allowHttp: $allowHttp,
        );

        $schema = $this->serializeSchemaForEmbed($form, $request, $session['sid']);
        $this->dispatchStarted($formKey, $headerOrigin, $tenantId, EmbedMode::CustomElement->value);

        // Explicitly omit Access-Control-Allow-Credentials.
        return new JsonResponse([
            'schema' => $schema,
            'embedSession' => $session['token'],
            'expiresAt' => $session['expiresAt'],
        ], Response::HTTP_OK, [
            'Access-Control-Allow-Origin' => $headerOrigin,
            'Vary' => 'Origin',
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function preflight(Request $request, string $formKey): Response
    {
        $form = $this->resolveEmbeddableForm($formKey);
        if (! $form instanceof AbstractForm || ! $this->policy->allowsMode($form, EmbedMode::CustomElement)) {
            return new Response('', Response::HTTP_FORBIDDEN, ['Cache-Control' => 'no-store']);
        }

        $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolve($request, enforceStrict: false);
        $allowHttp = $this->policy->allowsHttpOrigins();
        $rawOrigin = $request->header('Origin');
        $exactOrigin = is_string($rawOrigin) ? OriginValidator::normalizeExactOrigin($rawOrigin, $allowHttp) : null;

        if ($exactOrigin === null || ! $this->policy->allows($form, $exactOrigin, $tenantId)) {
            $this->dispatchRejected($formKey, is_string($rawOrigin) ? $rawOrigin : '', $tenantId);

            return new Response('', Response::HTTP_FORBIDDEN, ['Cache-Control' => 'no-store']);
        }

        $exposeHeaders = $this->resolveExposeHeaders();
        $maxAge = $this->readPositiveIntConfig('form-builder.embed.cors.max_age', 600);

        $headers = [
            'Access-Control-Allow-Origin' => $exactOrigin,
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, X-Form-Context, X-Form-Context-Token, X-Form-Embed-Session, X-Form-Locale, Idempotency-Key',
            'Access-Control-Max-Age' => (string) $maxAge,
            'Vary' => 'Origin',
            'Cache-Control' => 'no-store',
        ];

        if ($exposeHeaders !== []) {
            $headers['Access-Control-Expose-Headers'] = implode(', ', $exposeHeaders);
        }

        // Explicitly omit Access-Control-Allow-Credentials.
        return new Response('', Response::HTTP_NO_CONTENT, $headers);
    }

    private function resolveEmbeddableForm(string $formKey): ?AbstractForm
    {
        if (! $this->policy->isGloballyEnabled()) {
            return null;
        }

        if (! $this->container->bound(FormBuilderRegistry::class)) {
            return null;
        }

        $registry = $this->container->make(FormBuilderRegistry::class);
        if (! $registry->hasForm($formKey)) {
            return null;
        }

        try {
            $form = $registry->resolve($formKey);
        } catch (Throwable) {
            return null;
        }

        return $this->policy->isFormEmbeddable($form) ? $form : null;
    }

    /**
     * Serialize an embeddable form schema without requiring a Laravel session on cookieless embed routes.
     *
     * @return array<string, mixed>
     */
    private function serializeSchemaForEmbed(AbstractForm $form, Request $request, string $sessionId): array
    {
        $serializer = $this->container->make(SchemaSerializer::class);

        return $serializer->serialize(
            form: $form,
            request: $request,
            activeDraftId: $form->getDraftId(),
            ownerKeyOverride: ContextSigner::EMBED_OWNER_PREFIX.$sessionId,
        );
    }

    /**
     * @param  array<string, mixed>  $embedConfig
     */
    private function resolveEmbedAuth(array $embedConfig): EmbedAuth
    {
        $raw = $embedConfig['auth'] ?? EmbedAuth::Guest;
        if ($raw instanceof EmbedAuth) {
            return $raw;
        }

        if (is_string($raw)) {
            return EmbedAuth::tryFrom(strtolower(trim($raw))) ?? EmbedAuth::Guest;
        }

        return EmbedAuth::Guest;
    }

    /**
     * @param  array<string, mixed>  $embedConfig
     * @return array<string, mixed>
     */
    private function filterPrefill(mixed $rawPrefill, array $embedConfig): array
    {
        if (! is_array($rawPrefill)) {
            return [];
        }

        $allowPrefill = $embedConfig['allowPrefill'] ?? [];
        if (! is_array($allowPrefill) || $allowPrefill === []) {
            return [];
        }

        $allowedLookup = [];
        foreach ($allowPrefill as $field) {
            if (is_string($field) && $field !== '') {
                $allowedLookup[$field] = true;
            }
        }

        $filtered = [];
        foreach ($rawPrefill as $key => $value) {
            if (is_string($key) && isset($allowedLookup[$key])) {
                $filtered[$key] = $value;
            }
        }

        return $filtered;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function renderPackageView(Factory $views, string $viewName, string $fallbackPath, array $data): string
    {
        return $views->exists($viewName)
            ? $views->make($viewName, $data)->render()
            : $views->file($fallbackPath, $data)->render();
    }

    private function sanitizeLocale(mixed $raw): string
    {
        if (is_string($raw) && trim($raw) !== '') {
            try {
                return LangFilesTranslationStore::assertValidLocale($raw);
            } catch (InvalidArgumentException) {
                // Fall back to default app locale below.
            }
        }

        if ($this->container->bound('translator')) {
            $locale = $this->container->make('translator')->getLocale();
            if ($locale !== '') {
                return $locale;
            }
        }

        return 'en';
    }

    private function isRtlLocale(string $locale): bool
    {
        $base = strtolower(explode('-', $locale)[0]);
        $rtl = ['ar', 'he', 'fa', 'ur'];
        if ($this->container->bound('config')) {
            $configured = $this->container->make('config')->get('form-builder.i18n.rtl_locales', $rtl);
            if (is_array($configured)) {
                $rtl = array_values(array_filter(array_map(
                    static fn (mixed $v): string => is_string($v) ? strtolower(trim($v)) : '',
                    $configured,
                )));
            }
        }

        return in_array($base, $rtl, true) || in_array(strtolower($locale), $rtl, true);
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function resolveTitle(AbstractForm $form, array $schema): string
    {
        if (isset($schema['title']) && is_string($schema['title']) && trim($schema['title']) !== '') {
            return trim($schema['title']);
        }

        return ucwords(str_replace(['-', '_'], ' ', $form->id()));
    }

    private function resolveBundleUrl(): ?string
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        $raw = $this->container->make('config')->get('form-builder.embed.bundle_url');

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
    }

    /**
     * @return list<string>
     */
    private function resolveExposeHeaders(): array
    {
        $defaults = ['Retry-After', 'Idempotency-Replayed'];
        if (! $this->container->bound('config')) {
            return $defaults;
        }

        $raw = $this->container->make('config')->get('form-builder.embed.cors.expose_headers', $defaults);
        if (! is_array($raw)) {
            return $defaults;
        }

        $safe = [];
        foreach ($raw as $header) {
            if (is_string($header) && preg_match('/\A[A-Za-z0-9-]+\z/', trim($header)) === 1) {
                $safe[] = trim($header);
            }
        }

        return array_values(array_unique($safe));
    }

    private function sessionTtlMinutes(): int
    {
        return $this->readPositiveIntConfig('form-builder.embed.session_ttl_minutes', 120);
    }

    private function readPositiveIntConfig(string $key, int $default): int
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_int($value) && $value > 0
            ? $value
            : (is_numeric($value) && (int) $value > 0 ? (int) $value : $default);
    }

    private function dispatchStarted(string $formKey, string $origin, int|string|null $tenantId, string $mode): void
    {
        if ($this->container->bound('events')) {
            Event::dispatch(new EmbedSessionStarted($formKey, $origin, $tenantId, $mode));
        }
    }

    private function dispatchRejected(string $formKey, string $origin, int|string|null $tenantId): void
    {
        if ($this->container->bound('events')) {
            $safeOrigin = substr(preg_replace('/[\x00-\x1F\x7F]+/', '', $origin) ?? '', 0, 256);
            Event::dispatch(new EmbedOriginRejected($formKey, $safeOrigin, $tenantId));
        }
    }

    private function embedError(FormErrorCode $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'error' => [
                'code' => $code->value,
                'message' => $message,
            ],
        ], $status, [
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
