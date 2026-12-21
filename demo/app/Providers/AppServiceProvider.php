<?php

declare(strict_types=1);

namespace App\Providers;

use Eidos\Forms\Contracts\FeatureFlagResolverContract;
use Eidos\Forms\Support\PennantFeatureFlagResolver;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        $this->app->bind(FeatureFlagResolverContract::class, static function (Application $app): FeatureFlagResolverContract {
            $fallback = new PennantFeatureFlagResolver($app);

            return new class($app, $fallback) implements FeatureFlagResolverContract
            {
                public function __construct(
                    private readonly Application $app,
                    private readonly FeatureFlagResolverContract $fallback,
                ) {}

                public function active(string $feature, mixed $scope = null): bool
                {
                    if ($feature === 'beta_notes' && $this->app->bound('request')) {
                        $request = $this->app->make('request');
                        if ($request instanceof Request && $request->is('demo/extensibility') && $request->query->has('beta_notes')) {
                            return $request->boolean('beta_notes');
                        }
                    }

                    return $this->fallback->active($feature, $scope);
                }
            };
        });
    }
}
