<?php

declare(strict_types=1);

namespace Eidos\Forms\Facades;

use Closure;
use Eidos\Forms\Experiments\ExperimentDefinition;
use Eidos\Forms\Experiments\ExperimentReportBuilder;
use Eidos\Forms\Experiments\ExperimentsManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;

/**
 * @method static ExperimentReportBuilder report(string $experimentKey)
 * @method static ExperimentsManager experimentScopeUsing(Closure|null $callback)
 * @method static mixed resolveScope(Request $request)
 * @method static ExperimentsManager registerDefinition(string $formKey, ExperimentDefinition $definition)
 * @method static array<string, ExperimentDefinition> definitionsFor(string $formKey)
 *
 * @see ExperimentsManager
 */
final class FormExperiments extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return ExperimentsManager::class;
    }
}
