<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

final class AutoAuthenticateDemoUser
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('up')) {
            return $next($request);
        }

        if (! Auth::check() && Schema::hasTable('users')) {
            $demoUser = User::query()->where('email', 'alex@eidos.dev')->first();
            if ($demoUser !== null) {
                Auth::login($demoUser);
            }
        }

        return $next($request);
    }
}
