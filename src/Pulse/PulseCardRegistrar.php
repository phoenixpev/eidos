<?php

declare(strict_types=1);

namespace Eidos\Forms\Pulse;

use Eidos\Forms\Pulse\Cards\BotVerdicts;
use Eidos\Forms\Pulse\Cards\SlowOptionProviders;
use Eidos\Forms\Pulse\Cards\SubmissionThroughput;
use Eidos\Forms\Pulse\Cards\ValidationFailures;

/**
 * Registers package Pulse Livewire cards only when both laravel/pulse and livewire/livewire are installed.
 * Avoids any compile-time or PHPStan dependency on optional packages.
 */
final class PulseCardRegistrar
{
    private const PULSE_CARD_CLASS = 'Laravel\\Pulse\\Livewire\\Card';

    private const LIVEWIRE_FACADE_CLASS = 'Livewire\\Livewire';

    /** @var array<string, array{class: string, stub: string}> */
    private const CARDS = [
        SlowOptionProviders::COMPONENT => [
            'class' => 'Eidos\\Forms\\Pulse\\Livewire\\SlowOptionProviders',
            'stub' => __DIR__.'/Cards/stubs/SlowOptionProvidersCard.php.stub',
        ],
        ValidationFailures::COMPONENT => [
            'class' => 'Eidos\\Forms\\Pulse\\Livewire\\ValidationFailures',
            'stub' => __DIR__.'/Cards/stubs/ValidationFailuresCard.php.stub',
        ],
        SubmissionThroughput::COMPONENT => [
            'class' => 'Eidos\\Forms\\Pulse\\Livewire\\SubmissionThroughput',
            'stub' => __DIR__.'/Cards/stubs/SubmissionThroughputCard.php.stub',
        ],
        BotVerdicts::COMPONENT => [
            'class' => 'Eidos\\Forms\\Pulse\\Livewire\\BotVerdicts',
            'stub' => __DIR__.'/Cards/stubs/BotVerdictsCard.php.stub',
        ],
    ];

    public static function isAvailable(): bool
    {
        $cardClass = self::PULSE_CARD_CLASS;
        $livewireClass = self::LIVEWIRE_FACADE_CLASS;

        return class_exists($cardClass) && class_exists($livewireClass);
    }

    public static function register(): bool
    {
        if (! self::isAvailable()) {
            return false;
        }

        $livewireClass = self::LIVEWIRE_FACADE_CLASS;
        $componentCallable = [$livewireClass, 'component'];
        if (! is_callable($componentCallable)) {
            return false;
        }

        foreach (self::CARDS as $alias => $definition) {
            if (! self::isLoadedClass($definition['class']) && is_file($definition['stub'])) {
                require_once $definition['stub'];
            }

            if (self::isLoadedClass($definition['class'])) {
                $componentCallable($alias, $definition['class']);
            }
        }

        return true;
    }

    private static function isLoadedClass(string $class): bool
    {
        return class_exists($class, autoload: false);
    }

    /**
     * @return array<string, string>
     */
    public static function componentAliases(): array
    {
        $aliases = [];
        foreach (self::CARDS as $alias => $definition) {
            $aliases[$alias] = $definition['class'];
        }

        return $aliases;
    }
}
