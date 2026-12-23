<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Retention;

use Carbon\CarbonImmutable;
use Illuminate\Support\Traits\Macroable;
use InvalidArgumentException;

final class RetentionPolicy
{
    use Macroable;

    public const ACTION_DELETE = 'delete';

    public const ACTION_ANONYMISE = 'anonymise';

    private bool $forever;

    private ?int $days;

    private ?int $months;

    private ?int $years;

    private ?RetentionAnchor $anchor = null;

    /** @var 'delete'|'anonymise' */
    private string $action = self::ACTION_DELETE;

    private ?AnonymisationPlan $anonymisationPlan = null;

    /** @var list<string> */
    private array $statuses = [];

    private function __construct(
        bool $forever = false,
        ?int $days = null,
        ?int $months = null,
        ?int $years = null,
    ) {
        $this->forever = $forever;
        $this->days = $days;
        $this->months = $months;
        $this->years = $years;
    }

    public static function days(int $days): self
    {
        if ($days < 0) {
            throw new InvalidArgumentException('Retention period in days must be non-negative.');
        }

        return new self(days: $days);
    }

    public static function months(int $months): self
    {
        if ($months < 0) {
            throw new InvalidArgumentException('Retention period in months must be non-negative.');
        }

        return new self(months: $months);
    }

    public static function years(int $years): self
    {
        if ($years < 0) {
            throw new InvalidArgumentException('Retention period in years must be non-negative.');
        }

        return new self(years: $years);
    }

    public static function hours(int $hours): self
    {
        if ($hours < 0) {
            throw new InvalidArgumentException('Retention period in hours must be non-negative.');
        }

        return new self(days: max(0, (int) ceil($hours / 24)));
    }

    public static function forever(): self
    {
        return new self(forever: true);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfigArray(array $config): ?self
    {
        if ($config === []) {
            return null;
        }

        if (($config['forever'] ?? false) === true) {
            return self::forever();
        }

        $policy = null;
        if (isset($config['years']) && is_int($config['years'])) {
            $policy = self::years($config['years']);
        } elseif (isset($config['months']) && is_int($config['months'])) {
            $policy = self::months($config['months']);
        } elseif (isset($config['days']) && is_int($config['days'])) {
            $policy = self::days($config['days']);
        } elseif (isset($config['hours']) && is_int($config['hours'])) {
            $policy = self::hours($config['hours']);
        }

        if ($policy === null) {
            return null;
        }

        if (isset($config['from']) && is_string($config['from']) && trim($config['from']) !== '') {
            $policy = $policy->from(RetentionAnchor::fromString($config['from']));
        }

        if (isset($config['action']) && is_string($config['action'])) {
            $policy = strtolower($config['action']) === self::ACTION_ANONYMISE
                ? $policy->anonymise()
                : $policy->delete();
        }

        if (isset($config['statuses']) && is_array($config['statuses'])) {
            $statuses = [];
            foreach ($config['statuses'] as $status) {
                if (is_string($status) && trim($status) !== '') {
                    $statuses[] = trim($status);
                }
            }
            if ($statuses !== []) {
                $policy = $policy->whenStatus($statuses);
            }
        }

        return $policy;
    }

    public function from(RetentionAnchor|string $anchor): self
    {
        $clone = clone $this;
        $clone->anchor = $anchor instanceof RetentionAnchor
            ? $anchor
            : RetentionAnchor::fromString($anchor);

        return $clone;
    }

    public function delete(): self
    {
        $clone = clone $this;
        $clone->action = self::ACTION_DELETE;
        $clone->anonymisationPlan = null;

        return $clone;
    }

    public function anonymise(?AnonymisationPlan $plan = null): self
    {
        $clone = clone $this;
        $clone->action = self::ACTION_ANONYMISE;
        $clone->anonymisationPlan = $plan;

        return $clone;
    }

    /**
     * @param  list<string>  $statuses
     */
    public function whenStatus(array $statuses): self
    {
        $normalized = [];
        foreach ($statuses as $status) {
            $trimmed = trim($status);
            if ($trimmed !== '' && ! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        sort($normalized);

        $clone = clone $this;
        $clone->statuses = $normalized;

        return $clone;
    }

    public function isForever(): bool
    {
        return $this->forever;
    }

    public function getDays(): ?int
    {
        return $this->days;
    }

    public function getMonths(): ?int
    {
        return $this->months;
    }

    public function getYears(): ?int
    {
        return $this->years;
    }

    public function getAnchor(?RetentionAnchor $default = null): RetentionAnchor
    {
        return $this->anchor ?? $default ?? RetentionAnchor::createdAt();
    }

    public function hasExplicitAnchor(): bool
    {
        return $this->anchor !== null;
    }

    /**
     * @return 'delete'|'anonymise'
     */
    public function getAction(): string
    {
        return $this->action;
    }

    public function getAnonymisationPlan(): ?AnonymisationPlan
    {
        return $this->anonymisationPlan;
    }

    /**
     * @return list<string>
     */
    public function getStatuses(): array
    {
        return $this->statuses;
    }

    public function cutoff(?CarbonImmutable $now = null): ?CarbonImmutable
    {
        if ($this->forever) {
            return null;
        }

        $base = $now ?? CarbonImmutable::now();

        if ($this->years !== null) {
            return $base->subYears($this->years);
        }

        if ($this->months !== null) {
            return $base->subMonths($this->months);
        }

        return $base->subDays($this->days ?? 0);
    }

    public function key(): string
    {
        return hash('sha256', json_encode([
            'forever' => $this->forever,
            'days' => $this->days,
            'months' => $this->months,
            'years' => $this->years,
            'anchor' => $this->anchor?->value(),
            'action' => $this->action,
            'statuses' => $this->statuses,
        ], JSON_THROW_ON_ERROR));
    }

    public function describe(): string
    {
        if ($this->forever) {
            return 'forever';
        }

        $duration = match (true) {
            $this->years !== null => "{$this->years}y",
            $this->months !== null => "{$this->months}mo",
            default => ($this->days ?? 0).'d',
        };

        $parts = ["{$this->action}:{$duration}"];
        if ($this->anchor !== null) {
            $parts[] = "from={$this->anchor->value()}";
        }
        if ($this->statuses !== []) {
            $parts[] = 'status='.implode(',', $this->statuses);
        }

        return implode(' ', $parts);
    }

    /**
     * Compare two policies to pick the winner: earliest due cutoff wins; on ties `delete` beats `anonymise`.
     *
     * Returns negative if `$a` takes precedence over `$b`, positive if `$b` wins.
     */
    public static function comparePrecedence(self $a, self $b, ?CarbonImmutable $now = null): int
    {
        $cutoffA = $a->cutoff($now);
        $cutoffB = $b->cutoff($now);

        if ($cutoffA === null && $cutoffB === null) {
            return 0;
        }
        if ($cutoffA === null) {
            return 1;
        }
        if ($cutoffB === null) {
            return -1;
        }

        // Larger cutoff timestamp means shorter duration (due earlier).
        $comparison = $cutoffB->getTimestamp() <=> $cutoffA->getTimestamp();
        if ($comparison !== 0) {
            return $comparison;
        }

        if ($a->action === $b->action) {
            return 0;
        }

        return $a->action === self::ACTION_DELETE ? -1 : 1;
    }
}
