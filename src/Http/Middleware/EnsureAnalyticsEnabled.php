<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Middleware;

use Closure;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureAnalyticsEnabled
{
    public function __construct(
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->config->get('form-builder.analytics.enabled', false) !== true) {
            return new JsonResponse([
                'error' => FormErrorCode::FormNotFound->value,
                'code' => FormErrorCode::FormNotFound->value,
                'message' => 'Analytics endpoints are disabled.',
            ], Response::HTTP_NOT_FOUND, [
                'Cache-Control' => 'no-store',
                'Pragma' => 'no-cache',
                'Referrer-Policy' => 'no-referrer',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return $next($request);
    }
}
