<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

final class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'flash' => [
                'formBuilder' => static fn (): mixed => $request->session()->get('formBuilder'),
            ],
            'demoUser' => $user !== null ? [
                'id' => $user->getAuthIdentifier(),
                'name' => (string) $user->getAttribute('name'),
                'email' => (string) $user->getAttribute('email'),
            ] : null,
        ];
    }
}
