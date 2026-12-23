<?php

declare(strict_types=1);

namespace Eidos\Forms\Workflows;

use Carbon\CarbonInterval;
use Closure;
use Eidos\Forms\Contracts\ApproverResolverContract;
use Eidos\Forms\Models\FormSubmission;
use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;

final class SubmissionWorkflow
{
    /** @var array<string, WorkflowState> */
    private array $states = [];

    private string $initialState = 'submitted';

    /** @var array<string, WorkflowTransition> */
    private array $transitions = [];

    /** @var array<string, WorkflowStage> */
    private array $stages = [];

    private bool $autoStartReview = false;

    /** @var 'current'|'first' */
    private string $resumeAt = 'current';

    private bool $allowSelfApproval = false;

    private ?Closure $slaBreachCallback = null;

    private ?Closure $slaCalculator = null;

    private string|CarbonInterval $changesRequestedWindow = '7 days';

    private function __construct(
        private readonly string $name,
    ) {}

    public static function make(string $name): self
    {
        $trimmed = trim($name);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Workflow name must not be empty.');
        }

        return new self($trimmed);
    }

    public static function default(): self
    {
        $workflow = new self('default');

        $workflow->states(
            states: [
                'submitted' => 'Submitted',
                'in_review' => 'In review',
                'changes_requested' => 'Changes requested',
                'resubmitted' => 'Resubmitted',
                'approved' => 'Approved',
                'rejected' => 'Rejected',
                'withdrawn' => 'Withdrawn',
            ],
            initial: 'submitted',
            terminal: ['approved', 'rejected', 'withdrawn'],
        );

        $workflow->transition(
            name: 'start_review',
            label: 'Start review',
            from: ['submitted', 'resubmitted'],
            to: 'in_review',
            by: Actor::Reviewer,
            variant: 'primary',
        );

        $workflow->transition(
            name: 'approve',
            label: 'Approve',
            from: ['in_review'],
            to: 'approved',
            by: Actor::Approver,
            allowsFieldComments: true,
            variant: 'primary',
        );

        $workflow->transition(
            name: 'reject',
            label: 'Reject',
            from: ['in_review'],
            to: 'rejected',
            by: Actor::Approver,
            requiresComment: true,
            allowsFieldComments: true,
            variant: 'danger',
            confirm: [
                'title' => 'Reject submission',
                'description' => 'This will close the submission as rejected.',
                'confirmLabel' => 'Reject',
            ],
        );

        $workflow->transition(
            name: 'request_changes',
            label: 'Request changes',
            from: ['in_review'],
            to: 'changes_requested',
            by: Actor::Approver,
            requiresComment: true,
            allowsFieldComments: true,
            variant: 'secondary',
        );

        $workflow->transition(
            name: 'resubmit',
            label: 'Resubmit',
            from: ['changes_requested'],
            to: 'resubmitted',
            by: Actor::Submitter,
            variant: 'primary',
        );

        $workflow->transition(
            name: 'withdraw',
            label: 'Withdraw',
            from: ['submitted', 'in_review', 'changes_requested', 'resubmitted'],
            to: 'withdrawn',
            by: Actor::Submitter,
            variant: 'outline',
            confirm: [
                'title' => 'Withdraw submission',
                'description' => 'This action cannot be undone.',
                'confirmLabel' => 'Withdraw',
            ],
        );

        $workflow->transition(
            name: 'reopen',
            label: 'Reopen',
            from: ['approved', 'rejected'],
            to: 'in_review',
            by: Actor::Reviewer,
            requiresComment: true,
            variant: 'outline',
            forceOnly: true,
        );

        return $workflow;
    }

    /**
     * @param  array<string, string>  $states
     * @param  list<string>  $terminal
     */
    public function states(array $states, string $initial, array $terminal = []): self
    {
        if (! array_key_exists($initial, $states)) {
            throw new WorkflowConfigurationException("Initial workflow state [{$initial}] is not declared in states.");
        }

        $this->states = [];
        $this->initialState = $initial;

        foreach ($states as $stateName => $stateLabel) {
            $this->states[$stateName] = new WorkflowState(
                name: $stateName,
                label: $stateLabel,
                isTerminal: in_array($stateName, $terminal, true),
                isInitial: $stateName === $initial,
            );
        }

        return $this;
    }

    /**
     * Define a new transition or amend an existing transition's guard/event/options.
     *
     * @param  string|list<string>|null  $from
     * @param  'primary'|'secondary'|'danger'|'outline'|null  $variant
     * @param  array{title: string, description?: string, confirmLabel: string}|null  $confirm
     * @param  (Closure(FormSubmission, ?Authenticatable, TransitionContext): (bool|string))|null  $guard
     * @param  class-string|null  $event
     */
    public function transition(
        string $name,
        string|array|null $from = null,
        ?string $to = null,
        ?Actor $by = null,
        ?string $ability = null,
        ?bool $requiresComment = null,
        ?bool $allowsFieldComments = null,
        ?string $label = null,
        ?string $variant = null,
        ?array $confirm = null,
        ?Closure $guard = null,
        ?string $event = null,
        ?bool $forceOnly = null,
        ?bool $systemOnly = null,
    ): self {
        $existing = $this->transitions[$name] ?? null;

        $resolvedFrom = $from === null
            ? ($existing !== null ? $existing->from : [])
            : (is_string($from) ? [$from] : array_values($from));

        if ($resolvedFrom === []) {
            throw new WorkflowConfigurationException("Workflow transition [{$name}] must declare at least one source state.");
        }

        $this->transitions[$name] = new WorkflowTransition(
            name: $name,
            label: $label ?? ($existing !== null ? $existing->label : ucwords(str_replace('_', ' ', $name))),
            from: $resolvedFrom,
            to: $to ?? $existing?->to,
            by: $by ?? ($existing !== null ? $existing->by : Actor::Reviewer),
            ability: $ability ?? $existing?->ability,
            requiresComment: $requiresComment ?? ($existing !== null ? $existing->requiresComment : false),
            allowsFieldComments: $allowsFieldComments ?? ($existing !== null ? $existing->allowsFieldComments : false),
            variant: $variant ?? ($existing !== null ? $existing->variant : 'secondary'),
            confirm: $confirm ?? $existing?->confirm,
            guard: $guard ?? $existing?->guard,
            event: $event ?? $existing?->event,
            forceOnly: $forceOnly ?? ($existing !== null ? $existing->forceOnly : false),
            systemOnly: $systemOnly ?? ($existing !== null ? $existing->systemOnly : false),
        );

        return $this;
    }

    /**
     * @param  (Closure(FormSubmission): bool)|null  $when
     *
     * @throws WorkflowConfigurationException
     */
    public function stage(
        string $name,
        ApproverResolverContract $approvers,
        ?string $label = null,
        ?Quorum $quorum = null,
        string|CarbonInterval|null $sla = null,
        ?Closure $when = null,
    ): self {
        $trimmed = trim($name);
        if ($trimmed === '') {
            throw new WorkflowConfigurationException('Workflow stage name must not be empty.');
        }

        $this->stages[$trimmed] = new WorkflowStage(
            name: $trimmed,
            label: $label ?? ucwords(str_replace('_', ' ', $trimmed)),
            approvers: $approvers,
            quorum: $quorum,
            sla: $sla,
            when: $when,
        );

        return $this;
    }

    public function autoStartReview(bool $enabled = true): self
    {
        $this->autoStartReview = $enabled;

        return $this;
    }

    public function resumeAt(string $mode): self
    {
        $normalized = strtolower(trim($mode));
        if ($normalized !== 'current' && $normalized !== 'first') {
            throw new InvalidArgumentException("Invalid resumeAt mode [{$mode}]. Expected 'current' or 'first'.");
        }

        $this->resumeAt = $normalized;

        return $this;
    }

    public function allowSelfApproval(bool $allowed = true): self
    {
        $this->allowSelfApproval = $allowed;

        return $this;
    }

    /**
     * @param  Closure(FormSubmission, WorkflowStage): mixed  $callback
     */
    public function onSlaBreach(Closure $callback): self
    {
        $this->slaBreachCallback = $callback;

        return $this;
    }

    /**
     * @param  Closure(\Carbon\CarbonImmutable, WorkflowStage): \Carbon\CarbonImmutable  $calculator
     */
    public function slaUsing(Closure $calculator): self
    {
        $this->slaCalculator = $calculator;

        return $this;
    }

    public function changesRequestedWindow(string|CarbonInterval $window): self
    {
        $this->changesRequestedWindow = $window;

        return $this;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * @return array<string, WorkflowState>
     */
    public function statesMap(): array
    {
        return $this->states;
    }

    public function state(string $name): ?WorkflowState
    {
        return $this->states[$name] ?? null;
    }

    public function stateLabel(string $name): string
    {
        return $this->states[$name]->label ?? ucwords(str_replace('_', ' ', $name));
    }

    public function initialState(): string
    {
        return $this->initialState;
    }

    public function isTerminal(string $state): bool
    {
        return ($this->states[$state]->isTerminal ?? false) === true;
    }

    /**
     * @return array<string, WorkflowTransition>
     */
    public function transitions(): array
    {
        return $this->transitions;
    }

    public function findTransition(string $name): ?WorkflowTransition
    {
        return $this->transitions[$name] ?? null;
    }

    /**
     * @return list<WorkflowStage>
     */
    public function stages(): array
    {
        return array_values($this->stages);
    }

    public function findStage(string $name): ?WorkflowStage
    {
        return $this->stages[$name] ?? null;
    }

    public function isAutoStartReview(): bool
    {
        return $this->autoStartReview;
    }

    /**
     * @return 'current'|'first'
     */
    public function resumeAtMode(): string
    {
        return $this->resumeAt;
    }

    public function allowsSelfApproval(): bool
    {
        return $this->allowSelfApproval;
    }

    public function slaBreachCallback(): ?Closure
    {
        return $this->slaBreachCallback;
    }

    public function slaCalculator(): ?Closure
    {
        return $this->slaCalculator;
    }

    public function getChangesRequestedWindow(): string|CarbonInterval
    {
        return $this->changesRequestedWindow;
    }
}
