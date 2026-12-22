<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

use Closure;
use Eidos\Forms\Contracts\BotSkipRuleContract;
use Illuminate\Support\Facades\Gate;
use Stringable;
use Symfony\Component\HttpFoundation\IpUtils;

final class BotSkip
{
    public static function authenticated(): BotSkipRuleContract
    {
        return new class implements BotSkipRuleContract, Stringable
        {
            public function shouldSkip(BotDetectionContext $context): bool
            {
                return $context->user !== null;
            }

            public function __toString(): string
            {
                return 'authenticated';
            }
        };
    }

    public static function ability(string $ability): BotSkipRuleContract
    {
        $normalized = trim($ability);

        return new class($normalized) implements BotSkipRuleContract, Stringable
        {
            public function __construct(
                private readonly string $ability,
            ) {}

            public function shouldSkip(BotDetectionContext $context): bool
            {
                if ($this->ability === '' || $context->user === null) {
                    return false;
                }

                return Gate::forUser($context->user)->allows($this->ability, $context->formClass);
            }

            public function __toString(): string
            {
                return 'ability';
            }
        };
    }

    /**
     * @param  list<string>  $cidrs
     */
    public static function trustedIps(array $cidrs): BotSkipRuleContract
    {
        $normalized = array_values(array_filter(
            array_map(static fn (string $cidr): string => trim($cidr), $cidrs),
            static fn (string $cidr): bool => $cidr !== '',
        ));

        return new class($normalized) implements BotSkipRuleContract, Stringable
        {
            /**
             * @param  list<string>  $cidrs
             */
            public function __construct(
                private readonly array $cidrs,
            ) {}

            public function shouldSkip(BotDetectionContext $context): bool
            {
                if ($this->cidrs === []) {
                    return false;
                }

                $ip = $context->request->ip();
                if (! is_string($ip) || $ip === '') {
                    return false;
                }

                return IpUtils::checkIp($ip, $this->cidrs);
            }

            public function __toString(): string
            {
                return 'trusted_ip';
            }
        };
    }

    /**
     * @param  Closure(BotDetectionContext): bool  $callback
     */
    public static function closure(Closure $callback): BotSkipRuleContract
    {
        return new class($callback) implements BotSkipRuleContract, Stringable
        {
            /**
             * @param  Closure(BotDetectionContext): bool  $callback
             */
            public function __construct(
                private readonly Closure $callback,
            ) {}

            public function shouldSkip(BotDetectionContext $context): bool
            {
                return ($this->callback)($context);
            }

            public function __toString(): string
            {
                return 'closure';
            }
        };
    }

    public static function reasonFor(BotSkipRuleContract $rule): string
    {
        if ($rule instanceof Stringable) {
            $reason = trim((string) $rule);
            if ($reason !== '') {
                return $reason;
            }
        }

        return $rule::class;
    }

    public static function isClosureRule(BotSkipRuleContract $rule): bool
    {
        return $rule instanceof Stringable && (string) $rule === 'closure';
    }
}
