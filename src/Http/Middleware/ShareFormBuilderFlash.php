<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class ShareFormBuilderFlash
{
    public const FLASH_KEY = 'form-builder.submission';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (class_exists(Inertia::class) && $request->hasSession()) {
            Inertia::share('formSubmission', static fn (): mixed => $request->session()->get(self::FLASH_KEY));
        }

        return $next($request);
    }
}
