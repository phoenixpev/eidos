<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;

final class DevToolsGate
{
    /** @var list<string> */
    public const FORBIDDEN_ENVIRONMENTS = ['production', 'prod'];

    /** @var list<string> */
    public const DEFAULT_ENVIRONMENTS = ['local', 'testing'];

    public static function currentEnvironment(Container $app): string
    {
        if ($app instanceof Application) {
            $env = $app->environment();

            return is_string($env) ? trim($env) : '';
        }

        if ($app->bound('config')) {
            $config = $app->make('config');
            if ($config instanceof ConfigRepository) {
                $env = $config->get('app.env', '');

                return is_string($env) ? trim($env) : '';
            }
        }

        return '';
    }

    /**
     * @return list<string>
     */
    public static function allowedEnvironments(Container $app): array
    {
        if (! $app->bound('config')) {
            return self::DEFAULT_ENVIRONMENTS;
        }

        $config = $app->make('config');
        if (! $config instanceof ConfigRepository) {
            return self::DEFAULT_ENVIRONMENTS;
        }

        $raw = $config->get('form-builder.dev.environments', self::DEFAULT_ENVIRONMENTS);
        if (! is_array($raw)) {
            return [];
        }

        $allowed = [];
        $seen = [];

        foreach ($raw as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $trimmed = trim($entry);
            if ($trimmed === '' || in_array(strtolower($trimmed), self::FORBIDDEN_ENVIRONMENTS, true)) {
                continue;
            }

            if (isset($seen[$trimmed])) {
                continue;
            }

            $seen[$trimmed] = true;
            $allowed[] = $trimmed;
        }

        return $allowed;
    }

    public static function isEnvironmentAllowed(Container $app): bool
    {
        $env = self::currentEnvironment($app);
        if ($env === '' || in_array(strtolower($env), self::FORBIDDEN_ENVIRONMENTS, true)) {
            return false;
        }

        return in_array($env, self::allowedEnvironments($app), true);
    }

    public static function isInspectorEnabled(Container $app): bool
    {
        return self::isEnvironmentAllowed($app)
            && self::readConfigFlag($app, 'form-builder.dev.inspector_enabled');
    }

    public static function isPlaygroundEnabled(Container $app): bool
    {
        return self::isEnvironmentAllowed($app)
            && self::readConfigFlag($app, 'form-builder.dev.playground_enabled');
    }

    private static function readConfigFlag(Container $app, string $key): bool
    {
        if (! $app->bound('config')) {
            return false;
        }

        $config = $app->make('config');
        if (! $config instanceof ConfigRepository) {
            return false;
        }

        return $config->get($key, false) === true;
    }
}
