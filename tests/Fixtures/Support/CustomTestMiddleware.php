<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Support;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CustomTestMiddleware
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->header('X-Block-Form') === 'true') {
            return new JsonResponse([
                'error' => 'blocked_by_form_middleware',
                'message' => 'Blocked by custom form middleware.',
            ], 403);
        }

        $response = $next($request);
        $response->headers->set('X-Form-Middleware-Ran', '1');

        return $response;
    }
}
