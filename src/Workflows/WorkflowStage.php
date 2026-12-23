<?php

declare(strict_types=1);

namespace Eidos\Forms\Workflows;

use Carbon\CarbonInterval;
use Closure;
use Eidos\Forms\Contracts\ApproverResolverContract;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Workflows\Resolvers\AbilityApproverResolver;
use Eidos\Forms\Workflows\Resolvers\AnyOfApproverResolver;
use Throwable;

final readonly class WorkflowStage
{
    public Quorum $quorum;

    /**
     * @param  (Closure(FormSubmission): bool)|null  $when
     *
     * @throws WorkflowConfigurationException
     */
    public function __construct(
        public string $name,
        public string $label,
        public ApproverResolverContract $approvers,
        ?Quorum $quorum = null,
        public string|CarbonInterval|null $sla = null,
        public ?Closure $when = null,
    ) {
        $resolvedQuorum = $quorum ?? Quorum::any();

        if ($resolvedQuorum->requiresEnumerable() && self::isCheckOnlyResolver($approvers)) {
            throw new WorkflowConfigurationException(
                "Workflow stage [{$name}] uses a quorum requiring enumerable approvers, which cannot be combined with a check-only resolver.",
            );
        }

        $this->quorum = $resolvedQuorum;
    }

    public static function isCheckOnlyResolver(ApproverResolverContract $resolver): bool
    {
        if ($resolver instanceof AbilityApproverResolver) {
            return true;
        }

        if ($resolver instanceof AnyOfApproverResolver) {
            return $resolver->isCheckOnly();
        }

        return false;
    }

    public function appliesTo(FormSubmission $submission): bool
    {
        if ($this->when === null) {
            return true;
        }

        try {
            return (bool) ($this->when)($submission);
        } catch (Throwable) {
            // Spec invariant: failing when() closures fail closed to true (never silently skip/auto-approve).
            return true;
        }
    }

    public function slaInterval(): ?CarbonInterval
    {
        if ($this->sla === null) {
            return null;
        }

        if ($this->sla instanceof CarbonInterval) {
            return $this->sla;
        }

        $trimmed = trim($this->sla);
        if ($trimmed === '') {
            return null;
        }

        $parsed = CarbonInterval::createFromDateString($trimmed);

        return $parsed instanceof CarbonInterval ? $parsed : null;
    }
}
