<?php

declare(strict_types=1);

namespace Eidos\Forms\Rector;

use InvalidArgumentException;

final class UpgradeManifest
{
    /**
     * Load the structured upgrade manifest for a target major version (e.g. '2.0', '3.0').
     *
     * @return array{
     *     renamed_classes: array<string, string>,
     *     renamed_methods: list<array{0: string, 1: string, 2: string}>,
     *     config_keys: array<string, string>,
     *     manual: list<array{change: string, reason: string}>,
     * }
     */
    public static function load(string $major): array
    {
        if (preg_match('/^\d+\.\d+\z/', $major) !== 1) {
            throw new InvalidArgumentException("Invalid upgrade manifest version [{$major}].");
        }

        $path = dirname(__DIR__, 2)."/rector/upgrade/{$major}.php";
        if (! is_file($path)) {
            throw new InvalidArgumentException("Upgrade manifest [{$major}] does not exist.");
        }

        /** @var mixed $raw */
        $raw = require $path;
        if (! is_array($raw)) {
            throw new InvalidArgumentException("Upgrade manifest [{$major}] must return an array.");
        }

        /** @var array<string, string> $renamedClasses */
        $renamedClasses = [];
        if (is_array($raw['renamed_classes'] ?? null)) {
            foreach ($raw['renamed_classes'] as $old => $new) {
                if (is_string($old) && is_string($new)) {
                    $renamedClasses[$old] = $new;
                }
            }
        }

        /** @var list<array{0: string, 1: string, 2: string}> $renamedMethods */
        $renamedMethods = [];
        if (is_array($raw['renamed_methods'] ?? null)) {
            foreach ($raw['renamed_methods'] as $entry) {
                if (
                    is_array($entry)
                    && isset($entry[0], $entry[1], $entry[2])
                    && is_string($entry[0])
                    && is_string($entry[1])
                    && is_string($entry[2])
                ) {
                    $renamedMethods[] = [$entry[0], $entry[1], $entry[2]];
                }
            }
        }

        /** @var array<string, string> $configKeys */
        $configKeys = [];
        if (is_array($raw['config_keys'] ?? null)) {
            foreach ($raw['config_keys'] as $old => $new) {
                if (is_string($old) && is_string($new)) {
                    $configKeys[$old] = $new;
                }
            }
        }

        /** @var list<array{change: string, reason: string}> $manual */
        $manual = [];
        if (is_array($raw['manual'] ?? null)) {
            foreach ($raw['manual'] as $entry) {
                if (
                    is_array($entry)
                    && is_string($entry['change'] ?? null)
                    && is_string($entry['reason'] ?? null)
                ) {
                    $manual[] = [
                        'change' => $entry['change'],
                        'reason' => $entry['reason'],
                    ];
                }
            }
        }

        return [
            'renamed_classes' => $renamedClasses,
            'renamed_methods' => $renamedMethods,
            'config_keys' => $configKeys,
            'manual' => $manual,
        ];
    }
}
