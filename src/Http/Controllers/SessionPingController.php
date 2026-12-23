<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

final class SessionPingController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly Container $container,
    ) {}

    public function __invoke(Request $request): Response
    {
        $requireAuth = $this->readBoolConfig('form-builder.integrations.offline.require_auth', true);
        if ($requireAuth && ! ($request->user() instanceof Authenticatable)) {
            return new JsonResponse([
                'error' => FormErrorCode::Unauthenticated->value,
                'code' => FormErrorCode::Unauthenticated->value,
                'message' => 'Authentication is required.',
            ], Response::HTTP_UNAUTHORIZED, self::SECURITY_HEADERS);
        }

        $headers = [
            ...self::SECURITY_HEADERS,
            'X-Form-Server-Time' => CarbonImmutable::now('UTC')->toIso8601ZuluString(),
        ];

        $response = new Response('', Response::HTTP_NO_CONTENT, $headers);

        if ($request->hasSession()) {
            $session = $request->session();
            if ($session->token() === '') {
                $session->regenerateToken();
            }

            $response->headers->setCookie($this->buildXsrfCookie($session->token()));
        }

        return $response;
    }

    private function buildXsrfCookie(string $token): Cookie
    {
        $lifetime = $this->readIntConfig('session.lifetime', 120);
        $expiresAt = CarbonImmutable::now('UTC')->addMinutes(max(1, $lifetime))->getTimestamp();

        $path = $this->readStringConfig('session.path', '/');
        $domain = $this->readNullableStringConfig('session.domain');
        $secure = $this->readBoolConfig('session.secure', false);
        $rawSameSite = $this->readNullableStringConfig('session.same_site');
        $sameSite = in_array($rawSameSite, [Cookie::SAMESITE_LAX, Cookie::SAMESITE_STRICT, Cookie::SAMESITE_NONE], true)
            ? $rawSameSite
            : Cookie::SAMESITE_LAX;
        $partitioned = $this->readBoolConfig('session.partitioned', false);

        return new Cookie(
            name: 'XSRF-TOKEN',
            value: $token,
            expire: $expiresAt,
            path: $path,
            domain: $domain,
            secure: $secure,
            // XSRF-TOKEN must be readable by same-origin JavaScript for double-submit X-XSRF-TOKEN headers.
            httpOnly: false,
            raw: false,
            sameSite: $sameSite,
            partitioned: $partitioned,
        );
    }

    private function readBoolConfig(string $key, bool $default): bool
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_bool($value) ? $value : $default;
    }

    private function readIntConfig(string $key, int $default): int
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }

    private function readStringConfig(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    private function readNullableStringConfig(string $key): ?string
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        $value = $this->container->make('config')->get($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
