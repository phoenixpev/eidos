<?php

declare(strict_types=1);

namespace Eidos\Forms\Experiments;

use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Sticky anonymous experiment scope compatible with Laravel Pennant's `FeatureScopeable`
 * contract (`toFeatureIdentifier`) without introducing a hard compile-time dependency on Pennant.
 */
final readonly class GuestExperimentScope
{
    private const ID_PATTERN = '/\A[A-Za-z0-9\-_]{8,128}\z/';

    /**
     * @param  'guest'|'session'  $scopeType
     */
    public function __construct(
        public string $identifier,
        public string $scopeType = 'guest',
    ) {}

    public static function fromRequest(Request $request, ?string $cookieName = null, ?string $sessionFallbackId = null): self
    {
        $resolvedCookieName = $cookieName ?? self::configuredCookieName();

        $cookieValue = $request->cookie($resolvedCookieName);
        if (is_string($cookieValue) && preg_match(self::ID_PATTERN, $cookieValue) === 1) {
            return new self('fb_guest:'.$cookieValue, 'guest');
        }

        if ($sessionFallbackId !== null && preg_match(self::ID_PATTERN, $sessionFallbackId) === 1) {
            return new self('fb_session:'.$sessionFallbackId, 'session');
        }

        $headerSession = $request->header('X-Form-Embed-Session');
        if (is_string($headerSession) && preg_match(self::ID_PATTERN, trim($headerSession)) === 1) {
            return new self('fb_session:'.trim($headerSession), 'session');
        }

        if ($request->hasSession()) {
            $sessionId = $request->session()->getId();
            if ($sessionId !== '' && preg_match(self::ID_PATTERN, $sessionId) === 1) {
                return new self('fb_session:'.$sessionId, 'session');
            }
        }

        return new self('fb_guest:'.(string) Str::uuid(), 'guest');
    }

    public function toFeatureIdentifier(string $driver): string
    {
        return $this->identifier;
    }

    public function __toString(): string
    {
        return $this->identifier;
    }

    public static function configuredCookieName(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return 'fb_xid';
        }

        $config = $container->make('config');
        $raw = $config instanceof ConfigRepository
            ? $config->get('form-builder.experiments.guest_cookie', 'fb_xid')
            : 'fb_xid';

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : 'fb_xid';
    }
}
