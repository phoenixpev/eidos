<?php

declare(strict_types=1);

namespace Eidos\Forms\Facades;

use Closure;
use Eidos\Forms\BotDetection\BotCircuitBreaker;
use Eidos\Forms\BotDetection\BotDetectionContext;
use Eidos\Forms\BotDetection\BotDetectionResult;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\BotDetection\ResolvedBotStack;
use Eidos\Forms\Contracts\BotDetectorContract;
use Eidos\Forms\Drivers\BotDetection\BotDetectionManager;
use Eidos\Forms\Drivers\BotDetection\FakeDetector;
use Illuminate\Support\Facades\Facade;

/**
 * @method static BotDetectorContract detector(string $name)
 * @method static BotDetectorContract driver(string|null $driver = null)
 * @method static string getDefaultDriver()
 * @method static list<string> defaultDetectors()
 * @method static BotDetectionManager extend(string $driver, Closure $callback)
 * @method static ResolvedBotStack stack(BotDetectionStack $stack, string $endpoint)
 * @method static BotDetectionResult evaluate(ResolvedBotStack $stack, BotDetectionContext $context, mixed $botPayload)
 * @method static FakeDetector fake(FakeDetector|null $fake = null)
 * @method static bool isFaking()
 * @method static void clearFake()
 * @method static void assertVerified(string $detector, string|null $action = null)
 * @method static void assertNotVerified(string $detector)
 * @method static void assertVerifiedTimes(string $detector, int $times)
 * @method static BotCircuitBreaker circuitBreaker()
 *
 * @see BotDetectionManager
 */
final class BotDetection extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return BotDetectionManager::class;
    }
}
