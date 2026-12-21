<?php

declare(strict_types=1);

namespace Eidos\Forms\Validation;

use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Stringable;

final class ActionableError implements Stringable
{
    public const MAX_URL_LENGTH = 2048;

    public const MAX_LABEL_LENGTH = 120;

    private const ALLOWED_METHODS = ['get', 'post'];

    private const EVENT_NAME_PATTERN = '/^[a-zA-Z0-9][a-zA-Z0-9._:-]{0,63}$/';

    private ?string $actionLabel = null;

    private ?string $actionUrl = null;

    /** @var 'get'|'post' */
    private string $actionMethod = 'get';

    private ?string $actionEvent = null;

    private bool $actionExternal = false;

    public function __construct(
        private readonly string $message,
    ) {
        if (trim($message) === '') {
            throw new InvalidArgumentException('ActionableError message must not be empty.');
        }
    }

    public static function make(string $message): self
    {
        return new self($message);
    }

    /**
     * Attach a safe navigation link or client-side event action.
     *
     * @param  'get'|'post'  $method
     */
    public function action(
        string $label,
        ?string $url = null,
        string $method = 'get',
        ?string $event = null,
        bool $external = false,
    ): self {
        $trimmedLabel = trim($label);
        if ($trimmedLabel === '' || mb_strlen($trimmedLabel, 'UTF-8') > self::MAX_LABEL_LENGTH) {
            throw new InvalidArgumentException(
                sprintf('ActionableError action label must be between 1 and %d characters.', self::MAX_LABEL_LENGTH),
            );
        }

        $normalizedUrl = $url !== null && $url !== '' ? $url : null;
        $normalizedEvent = $event !== null && $event !== '' ? $event : null;

        if ($normalizedUrl === null && $normalizedEvent === null) {
            throw new InvalidArgumentException('ActionableError action must specify a url or an event.');
        }

        $normalizedMethod = strtolower(trim($method));
        if (! in_array($normalizedMethod, self::ALLOWED_METHODS, true)) {
            throw new InvalidArgumentException('ActionableError action method must be "get" or "post".');
        }

        if ($external && $normalizedMethod !== 'get') {
            throw new InvalidArgumentException('External ActionableError actions must use the "get" method.');
        }

        if ($normalizedEvent !== null && preg_match(self::EVENT_NAME_PATTERN, $normalizedEvent) !== 1) {
            throw new InvalidArgumentException('ActionableError event name contains invalid characters or exceeds 64 characters.');
        }

        if ($normalizedUrl !== null) {
            self::assertSafeUrl($normalizedUrl);

            if ($normalizedMethod === 'post') {
                self::assertSameOriginPostUrl($normalizedUrl);
            }
        }

        $clone = clone $this;
        $clone->actionLabel = $trimmedLabel;
        $clone->actionUrl = $normalizedUrl;
        $clone->actionMethod = $normalizedMethod;
        $clone->actionEvent = $normalizedEvent;
        $clone->actionExternal = $external;

        return $clone;
    }

    public function eventAction(string $label, string $event): self
    {
        return $this->action(label: $label, event: $event);
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function hasAction(): bool
    {
        return $this->actionLabel !== null;
    }

    /**
     * @return array{label: string, url: string|null, method: 'get'|'post', event: string|null, external: bool}|null
     */
    public function getAction(): ?array
    {
        if ($this->actionLabel === null) {
            return null;
        }

        return [
            'label' => $this->actionLabel,
            'url' => $this->actionUrl,
            'method' => $this->actionMethod,
            'event' => $this->actionEvent,
            'external' => $this->actionExternal,
        ];
    }

    /**
     * @return array{
     *     message: string,
     *     action: array{label: string, url: string|null, method: 'get'|'post', event: string|null, external: bool}|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'message' => $this->message,
            'action' => $this->getAction(),
        ];
    }

    public function __toString(): string
    {
        return $this->message;
    }

    /**
     * Validate URL against strict scheme allowlist; returns validated URL or throws InvalidArgumentException.
     */
    public static function assertSafeUrl(string $url): string
    {
        if (! self::isSafeUrl($url)) {
            throw new InvalidArgumentException(
                'ActionableError URL must be a single-slash relative path or an http(s) URL without credentials or control characters.',
            );
        }

        return $url;
    }

    public static function isSafeUrl(string $url): bool
    {
        if ($url === '' || strlen($url) > self::MAX_URL_LENGTH) {
            return false;
        }

        if (trim($url) !== $url) {
            return false;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return false;
        }

        if (str_starts_with($url, '/')) {
            if (str_starts_with($url, '//') || str_starts_with($url, '/\\')) {
                return false;
            }

            $pathEnd = strcspn($url, '?#');
            $pathPart = substr($url, 0, $pathEnd);

            return ! str_contains($pathPart, '\\');
        }

        if (preg_match('/^https?:\/\//i', $url) !== 1) {
            return false;
        }

        $schemeEnd = strpos($url, '://');
        if ($schemeEnd === false) {
            return false;
        }

        $withoutScheme = substr($url, $schemeEnd + 3);
        $authorityEnd = strcspn($withoutScheme, '/?#');
        $authority = substr($withoutScheme, 0, $authorityEnd);

        if (
            $authority === ''
            || str_contains($authority, '\\')
            || str_contains($authority, '@')
            || preg_match('/\s/', $authority) === 1
        ) {
            return false;
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }

        $host = $parts['host'] ?? '';
        if ($host === '') {
            return false;
        }

        if (array_key_exists('user', $parts) || array_key_exists('pass', $parts)) {
            return false;
        }

        return true;
    }

    private static function assertSameOriginPostUrl(string $url): void
    {
        if (preg_match('/^https?:\/\//i', $url) !== 1) {
            return;
        }

        $targetOrigin = self::normalizeOrigin($url);
        if ($targetOrigin === null) {
            throw new InvalidArgumentException('Cross-origin ActionableError actions cannot use the "post" method.');
        }

        $allowedOrigins = self::resolveAllowedOrigins();
        if ($allowedOrigins !== [] && ! in_array($targetOrigin, $allowedOrigins, true)) {
            throw new InvalidArgumentException('Cross-origin ActionableError actions cannot use the "post" method.');
        }
    }

    /**
     * @return list<string>
     */
    private static function resolveAllowedOrigins(): array
    {
        $container = IlluminateContainer::getInstance();
        $origins = [];

        if ($container->bound('request')) {
            $request = $container->make('request');
            if ($request instanceof Request && $request->getHost() !== '') {
                $requestOrigin = self::normalizeOrigin($request->getSchemeAndHttpHost());
                if ($requestOrigin !== null) {
                    $origins[] = $requestOrigin;
                }
            }
        }

        if ($container->bound('config')) {
            $config = $container->make('config');
            if ($config instanceof ConfigRepository) {
                $appUrl = $config->get('app.url');
                if (is_string($appUrl) && $appUrl !== '') {
                    $appOrigin = self::normalizeOrigin($appUrl);
                    if ($appOrigin !== null && ! in_array($appOrigin, $origins, true)) {
                        $origins[] = $appOrigin;
                    }
                }
            }
        }

        return $origins;
    }

    private static function normalizeOrigin(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
        $host = isset($parts['host']) ? strtolower($parts['host']) : '';
        if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            return null;
        }

        $port = $parts['port'] ?? null;
        $isDefaultPort = $port === null
            || ($scheme === 'http' && $port === 80)
            || ($scheme === 'https' && $port === 443);

        return $isDefaultPort
            ? "{$scheme}://{$host}"
            : "{$scheme}://{$host}:{$port}";
    }
}
