<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Routing\UrlGenerator;
use Symfony\Component\HttpFoundation\Response;

final class SessionRecoveryController
{
    public function __construct(
        private readonly Container $container,
    ) {}

    public function csrf(Request $request, string $formKey): JsonResponse
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload || ! hash_equals($context->formId, $formKey)) {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'code' => InvalidContextTokenException::ERROR_CODE,
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.errors.invalid_context_token',
                    'The form context token is invalid or has expired.',
                ),
            ], InvalidContextTokenException::STATUS_CODE, $this->securityHeaders($request));
        }

        $csrfToken = $this->resolveCsrfToken($request);
        $expiresAt = $this->sessionExpiresAtIso($request);

        return new JsonResponse([
            'csrfToken' => $csrfToken,
            'expiresAt' => $expiresAt,
            'authHash' => ContextSigner::computeAuthHash($request),
        ], Response::HTTP_OK, $this->securityHeaders($request, $expiresAt));
    }

    public function keepalive(Request $request, string $formKey): JsonResponse
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload || ! hash_equals($context->formId, $formKey)) {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'code' => InvalidContextTokenException::ERROR_CODE,
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.errors.invalid_context_token',
                    'The form context token is invalid or has expired.',
                ),
            ], InvalidContextTokenException::STATUS_CODE, $this->securityHeaders($request));
        }

        if ($request->hasSession()) {
            $request->session()->put('_fb_keepalive_at', CarbonImmutable::now('UTC')->getTimestamp());
        }

        $csrfToken = $this->resolveCsrfToken($request);
        $expiresAt = $this->sessionExpiresAtIso($request);

        return new JsonResponse([
            'ok' => true,
            'csrfToken' => $csrfToken,
            'expiresAt' => $expiresAt,
            'authHash' => ContextSigner::computeAuthHash($request),
        ], Response::HTTP_OK, $this->securityHeaders($request, $expiresAt));
    }

    public function reauthStart(Request $request): Response
    {
        $completeUrl = $this->resolveCompleteUrl();

        if ($request->user() instanceof Authenticatable) {
            if ($request->expectsJson()) {
                $expiresAt = $this->sessionExpiresAtIso($request);

                return new JsonResponse([
                    'authenticated' => true,
                    'completeUrl' => $completeUrl,
                ], Response::HTTP_OK, $this->securityHeaders($request, $expiresAt));
            }

            return new RedirectResponse(
                $completeUrl,
                Response::HTTP_FOUND,
                $this->securityHeaders($request),
            );
        }

        // Only ever store the fixed internal reauth completion route — never accept client-supplied redirect URLs.
        if ($request->hasSession()) {
            $request->session()->put('url.intended', $completeUrl);
        }

        $loginUrl = $this->resolveLoginUrl();

        if ($request->expectsJson()) {
            return new JsonResponse([
                'authenticated' => false,
                'loginUrl' => $loginUrl,
                'completeUrl' => $completeUrl,
            ], Response::HTTP_OK, $this->securityHeaders($request));
        }

        return new RedirectResponse(
            $loginUrl,
            Response::HTTP_FOUND,
            $this->securityHeaders($request),
        );
    }

    public function reauthComplete(Request $request): Response
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            $message = $this->translatedMessage(
                'form-builder::form-builder.errors.unauthenticated',
                'Authentication is required.',
            );

            if ($request->expectsJson()) {
                return new JsonResponse([
                    'error' => FormErrorCode::Unauthenticated->value,
                    'code' => FormErrorCode::Unauthenticated->value,
                    'message' => $message,
                ], Response::HTTP_UNAUTHORIZED, $this->securityHeaders($request));
            }

            return new HttpResponse(
                '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Sign-in required</title></head><body><p>'.htmlspecialchars($message, ENT_QUOTES, 'UTF-8').'</p></body></html>',
                Response::HTTP_UNAUTHORIZED,
                [
                    ...$this->securityHeaders($request),
                    'Content-Type' => 'text/html; charset=UTF-8',
                ],
            );
        }

        $csrfToken = $this->resolveCsrfToken($request);
        $expiresAt = $this->sessionExpiresAtIso($request);

        $payload = [
            'ok' => true,
            'type' => 'form-builder:reauth-complete',
            'csrfToken' => $csrfToken,
            'expiresAt' => $expiresAt,
            'authHash' => ContextSigner::computeAuthHash($request),
        ];

        $headers = $this->securityHeaders($request, $expiresAt, [
            'Referrer-Policy' => 'no-referrer',
            'Cross-Origin-Opener-Policy' => 'same-origin-allow-popups',
        ]);

        if ($request->expectsJson()) {
            return new JsonResponse($payload, Response::HTTP_OK, $headers);
        }

        $encodedPayload = json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
        );

        // Strictly target window.location.origin (never wildcard '*').
        $html = <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Signed in</title>
</head>
<body>
<p>Sign-in complete. You may close this window.</p>
<script>
(function () {
    var payload = {$encodedPayload};
    if (window.opener && !window.opener.closed) {
        try {
            window.opener.postMessage(payload, window.location.origin);
        } catch (e) {}
    }
    try {
        window.close();
    } catch (e) {}
})();
</script>
</body>
</html>
HTML;

        return new HttpResponse(
            $html,
            Response::HTTP_OK,
            [
                ...$headers,
                'Content-Type' => 'text/html; charset=UTF-8',
            ],
        );
    }

    private function resolveCsrfToken(Request $request): string
    {
        if (! $request->hasSession()) {
            return '';
        }

        $session = $request->session();
        if ($session->token() === '') {
            $session->regenerateToken();
        }

        return $session->token();
    }

    private function sessionExpiresAtIso(Request $request): ?string
    {
        if (! $request->hasSession()) {
            return null;
        }

        $rawLifetime = $this->container->bound('config')
            ? $this->container->make('config')->get('session.lifetime', 120)
            : 120;
        $minutes = is_int($rawLifetime) && $rawLifetime > 0
            ? $rawLifetime
            : (is_numeric($rawLifetime) && (int) $rawLifetime > 0 ? (int) $rawLifetime : 120);

        return CarbonImmutable::now('UTC')
            ->addMinutes($minutes)
            ->toIso8601ZuluString();
    }

    private function resolveCompleteUrl(): string
    {
        if ($this->container->bound('router') && $this->container->bound('url')) {
            $router = $this->container->make('router');
            if ($router->has('form-builder.reauth.complete')) {
                /** @var UrlGenerator $url */
                $url = $this->container->make('url');

                return $url->route('form-builder.reauth.complete');
            }
        }

        $prefix = $this->container->bound('config')
            ? $this->container->make('config')->get('form-builder.route_prefix', '_form-builder')
            : '_form-builder';
        $normalizedPrefix = is_string($prefix) ? trim($prefix, '/') : '_form-builder';

        return '/'.$normalizedPrefix.'/reauth/complete';
    }

    private function resolveLoginUrl(): string
    {
        $configured = $this->container->bound('config')
            ? $this->container->make('config')->get('form-builder.session_recovery.login_url')
            : null;

        if (is_string($configured)) {
            $trimmed = trim($configured);
            if ($trimmed !== '' && str_starts_with($trimmed, '/') && ! str_starts_with($trimmed, '//')) {
                return $trimmed;
            }
        }

        if ($this->container->bound('router') && $this->container->bound('url')) {
            $router = $this->container->make('router');
            if ($router->has('login')) {
                /** @var UrlGenerator $url */
                $url = $this->container->make('url');

                return $url->route('login');
            }
        }

        return '/login';
    }

    /**
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    private function securityHeaders(Request $request, ?string $expiresAt = null, array $extra = []): array
    {
        $headers = [
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'X-Form-Server-Time' => CarbonImmutable::now('UTC')->toIso8601ZuluString(),
            ...$extra,
        ];

        $resolvedExpiry = $expiresAt ?? $this->sessionExpiresAtIso($request);
        if ($resolvedExpiry !== null) {
            $headers['X-Form-Session-Expires'] = $resolvedExpiry;
        }

        return $headers;
    }

    private function translatedMessage(string $key, string $fallback): string
    {
        $translated = trans($key);

        return is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : $fallback;
    }
}
