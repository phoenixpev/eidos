<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\BotDetection;

use ArrayObject;
use Eidos\Forms\BotDetection\BotClientDescriptor;
use Eidos\Forms\BotDetection\BotDetectionContext;
use Eidos\Forms\BotDetection\BotErrorKind;
use Eidos\Forms\BotDetection\BotVerdict;
use Eidos\Forms\BotDetection\BotVerificationRequest;
use Eidos\Forms\Contracts\ChallengeableBotDetectorContract;
use Eidos\Forms\Exceptions\BotDetectionMisconfiguredException;
use Eidos\Forms\Support\DevToolsGate;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Assert;
use Throwable;

final class FakeDetector implements ChallengeableBotDetectorContract
{
    /** @var ArrayObject<string, array{kind: string, score: float|null, reason: string|null, hard: bool}> */
    private readonly ArrayObject $expectations;

    /** @var ArrayObject<int, array{detector: string, action: string|null}> */
    private readonly ArrayObject $verifications;

    private readonly bool $honorClientTokens;

    /**
     * @param  array<string, mixed>  $config
     * @param  ArrayObject<string, array{kind: string, score: float|null, reason: string|null, hard: bool}>|null  $expectations
     * @param  ArrayObject<int, array{detector: string, action: string|null}>|null  $verifications
     */
    public function __construct(
        private readonly string $name = 'fake',
        private readonly array $config = [],
        private readonly bool $isProgrammaticFake = false,
        ?ArrayObject $expectations = null,
        ?ArrayObject $verifications = null,
    ) {
        $this->honorClientTokens = array_key_exists('honor_client_tokens', $config)
            ? (bool) $config['honor_client_tokens']
            : true;
        $this->expectations = $expectations ?? new ArrayObject;
        $this->verifications = $verifications ?? new ArrayObject;

        if (! $this->isProgrammaticFake) {
            $this->assertAllowedInEnvironment();
        }
    }

    public function forDetector(string $name): self
    {
        return new self(
            name: $name,
            config: $this->config,
            isProgrammaticFake: $this->isProgrammaticFake,
            expectations: $this->expectations,
            verifications: $this->verifications,
        );
    }

    public function name(): string
    {
        return $this->name;
    }

    public function driver(): string
    {
        return 'fake';
    }

    public function isLocal(): bool
    {
        return true;
    }

    public function clientDescriptor(BotDetectionContext $context): BotClientDescriptor
    {
        return new BotClientDescriptor($this->name, 'fake', [
            'token' => 'fake-pass',
        ]);
    }

    public function challengeDescriptor(BotDetectionContext $context): BotClientDescriptor
    {
        return new BotClientDescriptor($this->name, 'fake', [
            'token' => 'fake-pass',
            'autoResubmit' => true,
        ]);
    }

    public function verify(BotVerificationRequest $request, BotDetectionContext $context): BotVerdict
    {
        $this->verifications->append([
            'detector' => $this->name,
            'action' => $context->expectedAction,
        ]);

        if (isset($this->expectations[$this->name])) {
            return $this->resolveExpectation($this->expectations[$this->name], $context);
        }

        if (! $this->honorClientTokens) {
            return BotVerdict::pass($this->name, 'fake', score: 1.0, action: $context->expectedAction);
        }

        $token = $request->token();
        if ($token === null) {
            return BotVerdict::fail($this->name, 'fake', 'fake.token_invalid', hard: true, action: $context->expectedAction);
        }

        return $this->resolveClientToken($token, $context);
    }

    public function pass(string $detector, ?float $score = null): self
    {
        $this->expectations[$detector] = [
            'kind' => 'pass',
            'score' => $score ?? 1.0,
            'reason' => null,
            'hard' => false,
        ];

        return $this;
    }

    public function fail(string $detector, string $reason = 'fake.fail', bool $hard = true, ?float $score = null): self
    {
        $this->expectations[$detector] = [
            'kind' => 'fail',
            'score' => $score,
            'reason' => $reason,
            'hard' => $hard,
        ];

        return $this;
    }

    public function challenge(string $detector, float $score = 0.4, string $reason = 'fake.challenge'): self
    {
        $this->expectations[$detector] = [
            'kind' => 'challenge',
            'score' => $score,
            'reason' => $reason,
            'hard' => false,
        ];

        return $this;
    }

    public function score(string $detector, float $score): self
    {
        $this->expectations[$detector] = [
            'kind' => 'score',
            'score' => max(0.0, min(1.0, $score)),
            'reason' => null,
            'hard' => false,
        ];

        return $this;
    }

    public function unavailable(string $detector, string $reason = 'fake.unavailable'): self
    {
        $this->expectations[$detector] = [
            'kind' => 'unavailable',
            'score' => null,
            'reason' => $reason,
            'hard' => false,
        ];

        return $this;
    }

    public function misconfigured(string $detector, string $reason = 'fake.misconfigured'): self
    {
        $this->expectations[$detector] = [
            'kind' => 'misconfigured',
            'score' => null,
            'reason' => $reason,
            'hard' => false,
        ];

        return $this;
    }

    public function reset(): self
    {
        $this->expectations->exchangeArray([]);
        $this->verifications->exchangeArray([]);

        return $this;
    }

    /**
     * @return list<array{detector: string, action: string|null}>
     */
    public function verifications(): array
    {
        return array_values($this->verifications->getArrayCopy());
    }

    public function assertVerified(string $detector, ?string $action = null): void
    {
        $matched = false;
        foreach ($this->verifications as $entry) {
            if ($entry['detector'] !== $detector) {
                continue;
            }

            if ($action === null || $entry['action'] === $action) {
                $matched = true;
                break;
            }
        }

        $message = $action !== null
            ? "Expected bot detector [{$detector}] to be verified with action [{$action}]."
            : "Expected bot detector [{$detector}] to be verified.";

        Assert::assertTrue($matched, $message);
    }

    public function assertNotVerified(string $detector): void
    {
        $this->assertVerifiedTimes($detector, 0);
    }

    public function assertVerifiedTimes(string $detector, int $times): void
    {
        $count = 0;
        foreach ($this->verifications as $entry) {
            if ($entry['detector'] === $detector) {
                $count++;
            }
        }

        Assert::assertSame(
            $times,
            $count,
            "Expected bot detector [{$detector}] to be verified {$times} time(s), got {$count}.",
        );
    }

    /**
     * @param  array{kind: string, score: float|null, reason: string|null, hard: bool}  $expectation
     */
    private function resolveExpectation(array $expectation, BotDetectionContext $context): BotVerdict
    {
        return match ($expectation['kind']) {
            'pass' => BotVerdict::pass(
                $this->name,
                'fake',
                score: $expectation['score'],
                action: $context->expectedAction,
            ),
            'fail' => BotVerdict::fail(
                $this->name,
                'fake',
                reason: $expectation['reason'] ?? 'fake.fail',
                hard: $expectation['hard'],
                score: $expectation['score'],
                action: $context->expectedAction,
            ),
            'challenge' => BotVerdict::challenge(
                $this->name,
                'fake',
                score: $expectation['score'] ?? 0.4,
                reason: $expectation['reason'] ?? 'fake.challenge',
                action: $context->expectedAction,
            ),
            'score' => $this->evaluateScore($expectation['score'] ?? 1.0, $context),
            'unavailable' => BotVerdict::error(
                $this->name,
                'fake',
                BotErrorKind::Unavailable,
                $expectation['reason'] ?? 'fake.unavailable',
            ),
            'misconfigured' => BotVerdict::error(
                $this->name,
                'fake',
                BotErrorKind::Misconfigured,
                $expectation['reason'] ?? 'fake.misconfigured',
            ),
            default => BotVerdict::pass($this->name, 'fake', score: 1.0, action: $context->expectedAction),
        };
    }

    private function resolveClientToken(string $token, BotDetectionContext $context): BotVerdict
    {
        if ($token === 'fake-pass') {
            return BotVerdict::pass($this->name, 'fake', score: 1.0, action: $context->expectedAction);
        }

        if ($token === 'fake-fail') {
            return BotVerdict::fail($this->name, 'fake', 'fake.fail', hard: true, score: 0.0, action: $context->expectedAction);
        }

        if ($token === 'fake-challenge') {
            return BotVerdict::challenge($this->name, 'fake', 0.4, 'fake.challenge', action: $context->expectedAction);
        }

        if ($token === 'fake-unavailable') {
            return BotVerdict::error($this->name, 'fake', BotErrorKind::Unavailable, 'fake.unavailable');
        }

        if ($token === 'fake-misconfigured') {
            return BotVerdict::error($this->name, 'fake', BotErrorKind::Misconfigured, 'fake.misconfigured');
        }

        if (preg_match('/^fake-score:([0-9]+(?:\.[0-9]+)?)\z/', $token, $matches) === 1) {
            $parsed = (float) $matches[1];
            if (is_finite($parsed) && $parsed >= 0.0 && $parsed <= 1.0) {
                return $this->evaluateScore($parsed, $context);
            }
        }

        return BotVerdict::fail($this->name, 'fake', 'fake.token_invalid', hard: true, action: $context->expectedAction);
    }

    private function evaluateScore(float $score, BotDetectionContext $context): BotVerdict
    {
        $config = $context->detectorConfig !== [] ? $context->detectorConfig : $this->config;
        $threshold = $this->resolveThreshold($config, $context->expectedAction);
        $challengeThreshold = $this->resolveOptionalFloat($config['challenge_threshold'] ?? null);

        if ($score < $threshold) {
            return BotVerdict::fail(
                $this->name,
                'fake',
                'fake.low_score',
                hard: false,
                score: $score,
                action: $context->expectedAction,
            );
        }

        if ($challengeThreshold !== null && $challengeThreshold > $threshold && $score < $challengeThreshold) {
            return BotVerdict::challenge(
                $this->name,
                'fake',
                score: $score,
                reason: 'fake.low_score',
                action: $context->expectedAction,
            );
        }

        return BotVerdict::pass($this->name, 'fake', score: $score, action: $context->expectedAction);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function resolveThreshold(array $config, ?string $action): float
    {
        $thresholds = $config['thresholds'] ?? null;
        if ($action !== null && is_array($thresholds) && array_key_exists($action, $thresholds)) {
            $actionThreshold = $this->resolveOptionalFloat($thresholds[$action]);
            if ($actionThreshold !== null) {
                return max(0.0, min(1.0, $actionThreshold));
            }
        }

        $defaultThreshold = $this->resolveOptionalFloat($config['threshold'] ?? null);

        return $defaultThreshold !== null ? max(0.0, min(1.0, $defaultThreshold)) : 0.5;
    }

    private function resolveOptionalFloat(mixed $value): ?float
    {
        if (is_numeric($value)) {
            $float = (float) $value;

            return is_finite($float) ? $float : null;
        }

        return null;
    }

    private function assertAllowedInEnvironment(): void
    {
        $container = IlluminateContainer::getInstance();
        $env = strtolower(DevToolsGate::currentEnvironment($container));

        if ($this->honorClientTokens && in_array($env, DevToolsGate::FORBIDDEN_ENVIRONMENTS, true)) {
            throw BotDetectionMisconfiguredException::forDetector(
                $this->name,
                'fake driver with honor_client_tokens=true cannot be used in production',
            );
        }

        if ($env !== '' && ! in_array($env, DevToolsGate::DEFAULT_ENVIRONMENTS, true)) {
            try {
                if ($container->bound('log')) {
                    Log::warning('Fake bot detector resolved outside local/testing environment.', [
                        'detector' => $this->name,
                        'environment' => $env,
                    ]);
                }
            } catch (Throwable) {
                // Logging failure must never mask detector resolution.
            }
        }
    }
}
