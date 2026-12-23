<?php

declare(strict_types=1);

namespace Eidos\Forms\Facades;

use Closure;
use Eidos\Forms\Analytics\AnalyticsAggregator;
use Eidos\Forms\Analytics\AnalyticsManager;
use Eidos\Forms\Analytics\AnalyticsQueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;

/**
 * @method static AnalyticsQueryBuilder for(string $formClassOrKey)
 * @method static AnalyticsAggregator aggregator()
 * @method static AnalyticsManager consentUsing(Closure|null $callback)
 * @method static bool hasConsent(Request $request)
 * @method static bool isEnabled()
 *
 * @see AnalyticsManager
 */
final class FormAnalytics extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return AnalyticsManager::class;
    }
}
