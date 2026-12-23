<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Eidos\Forms\Engine\PortableRegex;
use Eidos\Forms\Fields\FieldPreset;
use Eidos\Forms\Formulas\FormulaEvaluator;
use Eidos\Forms\Http\Middleware\EnforceFormTimers;
use Eidos\Forms\Logic\FunctionRegistry;
use Eidos\Forms\Privacy\Masking\MaskStrategy;
use Eidos\Forms\Privacy\PrivacyMaintenance;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Units\UnitRegistry;

final class OctaneSafety
{
    /**
     * Explicit allowlist of static properties permitted across long-lived workers
     * (boot-time registries, WeakMap caches, pure compilation caches, and finally-cleared gates).
     *
     * @var array<class-string, list<string>>
     */
    public const ALLOWED_STATICS = [
        FieldPreset::class => ['presets'],
        FormulaEvaluator::class => ['namespaces'],
        FunctionRegistry::class => ['globalCustom'],
        MaskStrategy::class => ['customStrategies'],
        UnitRegistry::class => ['customUnits', 'defaultInstance'],
        PortableRegex::class => ['compiledCache'],
        EnumOptionResolver::class => ['cache'],
        SchemaSerializer::class => ['implicitOtherNodes'],
        EnforceFormTimers::class => ['knownTables'],
        PrivacyMaintenance::class => ['depth'],
    ];

    public static function isAllowed(string $class, string $property): bool
    {
        return isset(self::ALLOWED_STATICS[$class]) && in_array($property, self::ALLOWED_STATICS[$class], true);
    }
}
