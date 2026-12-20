<?php

declare(strict_types=1);

use App\Http\Middleware\AutoAuthenticateDemoUser;
use App\Http\Middleware\HandleInertiaRequests;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        health: '/up',
    )
    ->withMiddleware(static function (Middleware $middleware): void {
        $middleware->web(append: [
            AutoAuthenticateDemoUser::class,
            HandleInertiaRequests::class,
        ]);
    })
    ->withExceptions(static function (Exceptions $exceptions): void {
        $exceptions->render(static function (InvalidContextTokenException $e, Request $request): JsonResponse {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'message' => $e->getMessage(),
            ], InvalidContextTokenException::STATUS_CODE);
        });
    })
    ->create();
