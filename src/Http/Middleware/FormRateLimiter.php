<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class FormRateLimiter
{
    public function __construct(
        private readonly RateLimiter $limiter,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $bucket = 'options'): Response
    {
        $limiterName = "form-builder.{$bucket}";
        $callback = $this->limiter->limiter($limiterName);

        if ($callback === null) {
            return $next($request);
        }

        $result = $callback($request);
        $limits = is_array($result) ? $result : [$result];

        foreach ($limits as $limit) {
            if ($limit instanceof Unlimited || ! $limit instanceof Limit) {
                continue;
            }

            $keyPart = is_scalar($limit->key) ? (string) $limit->key : '';
            $key = hash('sha256', $limiterName.'|'.$keyPart);

            if ($this->limiter->tooManyAttempts($key, $limit->maxAttempts)) {
                $retryAfter = max(1, $this->limiter->availableIn($key));

                return new JsonResponse([
                    'error' => 'rate_limited',
                    'message' => $this->translatedMessage('form-builder::form-builder.errors.rate_limited', 'Too many requests. Please wait a moment and try again.'),
                ], 429, [
                    'Retry-After' => (string) $retryAfter,
                    'X-RateLimit-Limit' => (string) $limit->maxAttempts,
                    'X-RateLimit-Remaining' => '0',
                ]);
            }

            $this->limiter->hit($key, $limit->decaySeconds);
        }

        return $next($request);
    }

    private function translatedMessage(string $key, string $fallback): string
    {
        $translated = trans($key);

        return is_string($translated) ? $translated : $fallback;
    }
}
