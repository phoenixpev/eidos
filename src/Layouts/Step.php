<?php

declare(strict_types=1);

namespace Eidos\Forms\Layouts;

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Timers\StepTimerConfig;
use Eidos\Forms\Timers\TimerExpiry;
use InvalidArgumentException;

final class Step extends AbstractContainer
{
    protected bool $skippable = false;

    protected bool $optional = false;

    /** @var array<string, int>|null */
    protected ?array $columns = null;

    protected int $gap = 4;

    protected ?StepTimerConfig $timeLimit = null;

    /**
     * @var list<array{
     *     type: 'jump',
     *     target: string,
     *     when: Condition,
     * }|array{
     *     type: 'end_early',
     *     outcome: string|null,
     *     message: string|null,
     *     submitAction: string|null,
     *     when: Condition,
     * }>
     */
    protected array $jumpRules = [];

    private function __construct(string $name, ?string $label = null)
    {
        $this->name = $name;
        $this->label = $label;
    }

    public static function make(string $name, ?string $label = null): self
    {
        return new self($name, $label);
    }

    public function getComponent(): string
    {
        return 'step';
    }

    public function skippable(bool $skippable = true): static
    {
        $this->skippable = $skippable;

        return $this;
    }

    public function optional(bool $optional = true): static
    {
        $this->optional = $optional;

        return $this;
    }

    public function isSkippable(): bool
    {
        return $this->skippable;
    }

    public function isOptional(): bool
    {
        return $this->optional;
    }

    /**
     * Add an ordered conditional logic jump evaluated when advancing from this step.
     * First matching rule wins.
     *
     * @param  Condition|array<string, mixed>  $when
     */
    public function jumpToStep(string $targetStep, Condition|array $when): static
    {
        $normalizedTarget = trim($targetStep);
        if ($normalizedTarget === '') {
            throw new InvalidArgumentException("Step [{$this->name}] jump target must be a non-empty step name.");
        }

        if ($normalizedTarget === $this->name) {
            throw new InvalidArgumentException("Step [{$this->name}] cannot jump to itself.");
        }

        $this->jumpRules[] = [
            'type' => 'jump',
            'target' => $normalizedTarget,
            'when' => is_array($when) ? Condition::fromArray($when) : $when,
        ];

        return $this;
    }

    /**
     * Add an ordered conditional early-termination rule evaluated when advancing from this step.
     * First matching rule wins.
     *
     * @param  Condition|array<string, mixed>  $when
     */
    public function endFormEarly(
        Condition|array $when,
        ?string $outcome = null,
        ?string $message = null,
        ?string $submitAction = null,
    ): static {
        $this->jumpRules[] = [
            'type' => 'end_early',
            'outcome' => ($outcome !== null && trim($outcome) !== '') ? trim($outcome) : null,
            'message' => ($message !== null && trim($message) !== '') ? $message : null,
            'submitAction' => ($submitAction !== null && trim($submitAction) !== '') ? trim($submitAction) : null,
            'when' => is_array($when) ? Condition::fromArray($when) : $when,
        ];

        return $this;
    }

    /**
     * @return list<array{
     *     type: 'jump',
     *     target: string,
     *     when: Condition,
     * }|array{
     *     type: 'end_early',
     *     outcome: string|null,
     *     message: string|null,
     *     submitAction: string|null,
     *     when: Condition,
     * }>
     */
    public function getJumpRules(): array
    {
        return $this->jumpRules;
    }

    /**
     * @param  int|array<string, int>|null  $columns
     */
    public function columns(int|array|null $columns): static
    {
        $this->columns = $this->normalizeResponsiveValue($columns, allowFull: false);

        return $this;
    }

    public function gap(int $gap): static
    {
        $this->gap = $gap;

        return $this;
    }

    /**
     * @param  list<int>  $warnAt
     */
    public function timeLimit(
        int $minutes,
        TimerExpiry $onExpire = TimerExpiry::LockAndAdvance,
        array $warnAt = [60],
        ?int $grace = null,
    ): static {
        $this->timeLimit = new StepTimerConfig(
            minutes: $minutes,
            onExpire: $onExpire,
            warnAt: $warnAt,
            grace: $grace,
        );

        return $this;
    }

    public function getTimeLimit(): ?StepTimerConfig
    {
        return $this->timeLimit;
    }

    /**
     * @return array<string, mixed>
     */
    protected function containerProps(): array
    {
        $props = [
            'skippable' => $this->skippable,
            'optional' => $this->optional,
            'columns' => $this->columns,
            'gap' => $this->gap,
            'jumpRules' => $this->serializeJumpRules(),
        ];

        if ($this->timeLimit !== null) {
            $props['timeLimit'] = [
                'minutes' => $this->timeLimit->minutes,
                'durationSeconds' => $this->timeLimit->durationSeconds,
                'onExpire' => $this->timeLimit->onExpire->value,
                'warnAt' => $this->timeLimit->warnAt,
                'grace' => $this->timeLimit->grace,
            ];
        }

        return $props;
    }

    /**
     * @return list<array{
     *     type: 'jump',
     *     target: string,
     *     when: array<string, mixed>,
     * }|array{
     *     type: 'end_early',
     *     outcome: string|null,
     *     message: string|null,
     *     submitAction: string|null,
     *     when: array<string, mixed>,
     * }>
     */
    private function serializeJumpRules(): array
    {
        $serialized = [];

        foreach ($this->jumpRules as $rule) {
            if ($rule['type'] === 'jump') {
                $serialized[] = [
                    'type' => 'jump',
                    'target' => $rule['target'],
                    'when' => $rule['when']->toArray(),
                ];

                continue;
            }

            $serialized[] = [
                'type' => 'end_early',
                'outcome' => $rule['outcome'],
                'message' => $rule['message'],
                'submitAction' => $rule['submitAction'],
                'when' => $rule['when']->toArray(),
            ];
        }

        return $serialized;
    }
}
