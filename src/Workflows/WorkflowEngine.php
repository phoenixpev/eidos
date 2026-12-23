<?php

declare(strict_types=1);

namespace Eidos\Forms\Workflows;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Eidos\Forms\Events\Submissions\SubmissionApprovalRecorded;
use Eidos\Forms\Events\Submissions\SubmissionApproved;
use Eidos\Forms\Events\Submissions\SubmissionChangesRequested;
use Eidos\Forms\Events\Submissions\SubmissionRejected;
use Eidos\Forms\Events\Submissions\SubmissionReopened;
use Eidos\Forms\Events\Submissions\SubmissionResubmitted;
use Eidos\Forms\Events\Submissions\SubmissionReviewStarted;
use Eidos\Forms\Events\Submissions\SubmissionStageCompleted;
use Eidos\Forms\Events\Submissions\SubmissionStageEntered;
use Eidos\Forms\Events\Submissions\SubmissionTransitioned;
use Eidos\Forms\Events\Submissions\SubmissionWithdrawn;
use Eidos\Forms\Exceptions\OptimisticLockException;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Models\FormSubmissionApproval;
use Eidos\Forms\Models\FormSubmissionTransition;
use Eidos\Forms\Submissions\EditGrant;
use Eidos\Forms\Workflows\Resolvers\AbilityApproverResolver;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class WorkflowEngine
{
    /** @var list<string> */
    private const FORBIDDEN_PATH_SEGMENTS = ['__proto__', 'constructor', 'prototype'];

    private const MAX_FIELD_PATH_LENGTH = 180;

    public function __construct(
        private readonly ?Container $container = null,
        private readonly ?Dispatcher $events = null,
        private readonly ?GateContract $gate = null,
    ) {}

    /**
     * Return workflow transitions currently available for `$actor` against `$submission`.
     *
     * @return Collection<int, WorkflowTransition>
     */
    public function available(
        FormSubmission $submission,
        ?Authenticatable $actor,
        SubmissionWorkflow $workflow,
        ?EditGrant $editGrant = null,
        bool $canForce = false,
    ): Collection {
        if ($submission->processing_status !== 'completed') {
            /** @var Collection<int, WorkflowTransition> $empty */
            $empty = new Collection;

            return $empty;
        }

        $result = [];
        $stage = $submission->workflow_stage !== null ? $workflow->findStage($submission->workflow_stage) : null;

        foreach ($workflow->transitions() as $transition) {
            if ($transition->systemOnly) {
                continue;
            }

            if (! in_array($submission->status, $transition->from, true)) {
                continue;
            }

            if ($transition->forceOnly && ! $canForce) {
                continue;
            }

            if (! $this->actorSatisfiesTransition($submission, $actor, $workflow, $stage, $transition, $editGrant, asSystem: false)) {
                continue;
            }

            $result[] = $transition;
        }

        /** @var Collection<int, WorkflowTransition> $collection */
        $collection = new Collection($result);

        return $collection;
    }

    /**
     * Atomically apply a workflow transition using row locking and optimistic `lock_version` CAS.
     *
     * @param  list<array{path: string, body: string, flag: 'comment'|'changes_requested'}>  $fieldComments
     * @param  array<string, mixed>  $meta
     *
     * @throws OptimisticLockException
     * @throws WorkflowException
     */
    public function apply(
        FormSubmission $submission,
        string $transitionName,
        SubmissionWorkflow $workflow,
        ?Authenticatable $actor = null,
        ?string $comment = null,
        ?int $expectedLockVersion = null,
        array $fieldComments = [],
        array $meta = [],
        bool $force = false,
        bool $asSystem = false,
        ?EditGrant $editGrant = null,
        ?string $targetStage = null,
        ?string $targetStatus = null,
        ?string $skipApproverType = null,
        ?string $skipApproverId = null,
    ): FormSubmission {
        $maxCommentLength = $this->readMaxCommentLength();
        $normalizedComment = $comment !== null ? trim($comment) : null;
        if ($normalizedComment === '') {
            $normalizedComment = null;
        }

        if ($normalizedComment !== null && mb_strlen($normalizedComment, 'UTF-8') > $maxCommentLength) {
            throw WorkflowException::guardDenied("Comments must not exceed {$maxCommentLength} characters.");
        }

        $validatedComments = $this->validateFieldComments($fieldComments, $maxCommentLength);
        $context = new TransitionContext(
            comment: $normalizedComment,
            fieldComments: $validatedComments,
            meta: $meta,
            force: $force,
            targetStage: $targetStage,
            targetStatus: $targetStatus,
            skipApproverType: $skipApproverType,
            skipApproverId: $skipApproverId,
        );

        /** @var list<object> $pendingEvents */
        $pendingEvents = [];

        $connection = $submission->getConnection();
        $submissionId = $submission->id;
        $expectedTenantId = $submission->tenant_id;

        /** @var FormSubmission $updated */
        $updated = $connection->transaction(function () use (
            $submissionId,
            $expectedTenantId,
            $transitionName,
            $workflow,
            $actor,
            $normalizedComment,
            $expectedLockVersion,
            $validatedComments,
            $meta,
            $force,
            $asSystem,
            $editGrant,
            $context,
            &$pendingEvents,
        ): FormSubmission {
            $lockedQuery = FormSubmission::query()
                ->withoutGlobalScope('tenant')
                ->whereKey($submissionId)
                ->lockForUpdate();

            if ($expectedTenantId === null) {
                $lockedQuery->whereNull('tenant_id');
            } else {
                $lockedQuery->where('tenant_id', $expectedTenantId);
            }

            $locked = $lockedQuery->first();
            if (! $locked instanceof FormSubmission) {
                throw WorkflowException::transitionNotAllowed($transitionName);
            }

            if ($locked->processing_status !== 'completed') {
                throw WorkflowException::submissionNotProcessed($locked->processing_status);
            }

            if ($expectedLockVersion !== null && $locked->lock_version !== $expectedLockVersion) {
                throw new OptimisticLockException(
                    currentUpdatedAt: $locked->updated_at?->utc()->toIso8601String(),
                    context: ['submission_id' => $locked->id, 'current_lock_version' => $locked->lock_version],
                );
            }

            $now = CarbonImmutable::now('UTC');
            $fromStatus = $locked->status;

            if ($force && in_array($transitionName, ['skip_approver', 'skip_stage', 'move_to'], true)) {
                return $this->applyForceAction(
                    locked: $locked,
                    transitionName: $transitionName,
                    workflow: $workflow,
                    actor: $actor,
                    comment: $normalizedComment,
                    context: $context,
                    now: $now,
                    pendingEvents: $pendingEvents,
                );
            }

            $transition = $workflow->findTransition($transitionName);
            if ($transition === null || ! in_array($fromStatus, $transition->from, true)) {
                throw WorkflowException::transitionNotAllowed($transitionName, $fromStatus);
            }

            if ($transition->forceOnly && ! $force) {
                throw WorkflowException::forbidden('This transition requires elevated forceTransition permission.');
            }

            if ($transition->systemOnly && ! $asSystem) {
                throw WorkflowException::forbidden('This transition can only be executed by the system.');
            }

            $currentStage = $locked->workflow_stage !== null ? $workflow->findStage($locked->workflow_stage) : null;
            $this->assertActorAllowed($locked, $actor, $workflow, $currentStage, $transition, $editGrant, $asSystem);

            $requiresComment = $transition->requiresComment;
            if ($requiresComment && $normalizedComment === null) {
                $allowsFlagsOnly = $transitionName === 'request_changes' && $validatedComments !== [];
                if (! $allowsFlagsOnly) {
                    throw WorkflowException::commentRequired($transitionName);
                }
            }

            if ($transition->guard !== null) {
                $guardResult = ($transition->guard)($locked, $actor, $context);
                if ($guardResult === false) {
                    throw WorkflowException::guardDenied('This transition is denied by workflow rules.', ['transition' => $transitionName]);
                }
                if (is_string($guardResult) && trim($guardResult) !== '') {
                    throw WorkflowException::guardDenied(trim($guardResult), ['transition' => $transitionName]);
                }
            }

            $toStatus = $transition->to ?? $fromStatus;
            $recordedStage = $locked->workflow_stage;
            $recordedRound = $locked->workflow_round;
            $editableUntil = null;

            if ($transitionName === 'start_review') {
                $locked->workflow = $workflow->name();
                $locked->status = 'in_review';
                $toStatus = 'in_review';

                $startStage = $this->resolveStartStage($locked, $workflow, $fromStatus);
                if ($startStage !== null) {
                    $entered = $this->enterStage($locked, $workflow, $startStage, $now);
                    $recordedStage = $startStage->name;
                    $pendingEvents[] = $entered;
                } else {
                    $locked->workflow_stage = null;
                    $locked->workflow_state = null;
                    $locked->stage_entered_at = null;
                    $locked->stage_due_at = null;
                    $locked->sla_breached_at = null;
                }
            } elseif ($transitionName === 'approve') {
                if ($currentStage !== null) {
                    $approval = $this->recordApproval(
                        locked: $locked,
                        stage: $currentStage,
                        actor: $actor,
                        decision: 'approve',
                        comment: $normalizedComment,
                        now: $now,
                    );
                    $pendingEvents[] = new SubmissionApprovalRecorded(
                        submission: $locked,
                        approvalId: $approval->id,
                        stage: $currentStage->name,
                        round: $locked->workflow_round,
                        decision: 'approve',
                        approverType: $approval->approver_type,
                        approverId: $approval->approver_id,
                    );

                    $state = $this->appendStateApproval($locked, $approval);
                    $required = isset($state['required']) && is_int($state['required']) ? $state['required'] : 1;
                    $approvalsCount = isset($state['approvals']) && is_array($state['approvals']) ? count($state['approvals']) : 1;
                    $locked->workflow_state = $state;

                    if ($approvalsCount >= $required) {
                        $pendingEvents[] = new SubmissionStageCompleted($locked, $currentStage->name, $locked->workflow_round);
                        $nextStage = $this->findNextEligibleStage($locked, $workflow, $currentStage->name);
                        if ($nextStage !== null) {
                            $toStatus = 'in_review';
                            $locked->status = 'in_review';
                            $pendingEvents[] = $this->enterStage($locked, $workflow, $nextStage, $now);
                        } else {
                            $toStatus = 'approved';
                            $locked->status = 'approved';
                            $locked->workflow_stage = null;
                            $locked->stage_due_at = null;
                            $locked->sla_breached_at = null;
                            $locked->closed_at = $now;
                        }
                    } else {
                        $toStatus = 'in_review';
                        $locked->status = 'in_review';
                    }
                } else {
                    $locked->status = $toStatus;
                    $locked->workflow_stage = null;
                    $locked->stage_due_at = null;
                    $locked->sla_breached_at = null;
                    if ($workflow->isTerminal($toStatus)) {
                        $locked->closed_at = $now;
                    }
                }
            } elseif ($transitionName === 'reject') {
                if ($currentStage !== null && $actor !== null) {
                    $approval = $this->recordApproval(
                        locked: $locked,
                        stage: $currentStage,
                        actor: $actor,
                        decision: 'reject',
                        comment: $normalizedComment,
                        now: $now,
                    );
                    $pendingEvents[] = new SubmissionApprovalRecorded(
                        submission: $locked,
                        approvalId: $approval->id,
                        stage: $currentStage->name,
                        round: $locked->workflow_round,
                        decision: 'reject',
                        approverType: $approval->approver_type,
                        approverId: $approval->approver_id,
                    );
                    $locked->workflow_state = $this->appendStateRejection($locked, $approval, 'reject');
                }

                $locked->status = $toStatus;
                $locked->workflow_stage = null;
                $locked->stage_due_at = null;
                $locked->sla_breached_at = null;
                $locked->closed_at = $now;
            } elseif ($transitionName === 'request_changes') {
                if ($currentStage !== null && $actor !== null) {
                    $approval = $this->recordApproval(
                        locked: $locked,
                        stage: $currentStage,
                        actor: $actor,
                        decision: 'request_changes',
                        comment: $normalizedComment,
                        now: $now,
                    );
                    $pendingEvents[] = new SubmissionApprovalRecorded(
                        submission: $locked,
                        approvalId: $approval->id,
                        stage: $currentStage->name,
                        round: $locked->workflow_round,
                        decision: 'request_changes',
                        approverType: $approval->approver_type,
                        approverId: $approval->approver_id,
                    );
                    $locked->workflow_state = $this->appendStateRejection($locked, $approval, 'request_changes');
                }

                $interval = self::parseInterval($workflow->getChangesRequestedWindow()) ?? CarbonInterval::days(7);
                $editableUntil = $now->add($interval);

                $locked->status = $toStatus;
                $locked->editable_until = $editableUntil;
                $locked->edit_token_version = $locked->edit_token_version + 1;
                $locked->sla_breached_at = null;
            } elseif ($transitionName === 'resubmit') {
                $locked->status = $toStatus;
                $locked->workflow_round = $locked->workflow_round + 1;
                $locked->closed_at = null;
                $recordedRound = $locked->workflow_round;
            } elseif ($transitionName === 'reopen') {
                $locked->status = $toStatus;
                $locked->closed_at = null;
                $startStage = $this->findFirstEligibleStage($locked, $workflow);
                if ($startStage !== null) {
                    $entered = $this->enterStage($locked, $workflow, $startStage, $now);
                    $recordedStage = $startStage->name;
                    $pendingEvents[] = $entered;
                }
            } else {
                $locked->status = $toStatus;
                if ($workflow->isTerminal($toStatus)) {
                    $locked->workflow_stage = null;
                    $locked->stage_due_at = null;
                    $locked->sla_breached_at = null;
                    $locked->closed_at = $now;
                }
            }

            if ($validatedComments !== []) {
                $this->insertFieldComments($locked, $actor, $validatedComments, $now);
            }

            $locked->lock_version = $locked->lock_version + 1;
            $locked->save();

            $transitionMeta = [
                ...$meta,
                'field_flags' => count($validatedComments),
                'lock_version' => $locked->lock_version,
            ];
            if ($locked->stage_due_at !== null) {
                $transitionMeta['sla_due_at'] = $locked->stage_due_at->toIso8601String();
            }

            $this->writeTransitionRow(
                submission: $locked,
                workflowName: $workflow->name(),
                transition: $transitionName,
                fromStatus: $fromStatus,
                toStatus: $toStatus,
                stage: $recordedStage,
                round: $recordedRound,
                actor: $actor,
                comment: $normalizedComment,
                meta: $transitionMeta,
            );

            $pendingEvents[] = new SubmissionTransitioned(
                submission: $locked,
                transition: $transitionName,
                fromStatus: $fromStatus,
                toStatus: $toStatus,
                actor: $actor,
                comment: $normalizedComment,
            );

            $specificEvent = $this->buildSpecificEvent(
                transitionName: $transitionName,
                submission: $locked,
                fromStatus: $fromStatus,
                toStatus: $toStatus,
                actor: $actor,
                comment: $normalizedComment,
                fieldFlagCount: count($validatedComments),
                editableUntil: $editableUntil,
            );
            if ($specificEvent !== null) {
                $pendingEvents[] = $specificEvent;
            }

            if ($transition->event !== null && class_exists($transition->event)) {
                $eventClass = $transition->event;
                $pendingEvents[] = new $eventClass(
                    $locked,
                    $transitionName,
                    $fromStatus,
                    $toStatus,
                    $actor,
                    $normalizedComment,
                );
            }

            return $locked;
        });

        $this->dispatchAfterCommit($connection, $pendingEvents);

        return $updated;
    }

    /**
     * Write an append-only system transition entry (`received`, `edited`, `cancelled`, `sla_breached`).
     *
     * @param  array<string, mixed>  $meta
     */
    public function recordSystemTransition(
        FormSubmission $submission,
        string $transition,
        ?string $fromStatus = null,
        ?string $toStatus = null,
        array $meta = [],
        ?string $comment = null,
    ): FormSubmissionTransition {
        return $this->writeTransitionRow(
            submission: $submission,
            workflowName: $submission->workflow,
            transition: $transition,
            fromStatus: $fromStatus ?? $submission->status,
            toStatus: $toStatus ?? $submission->status,
            stage: $submission->workflow_stage,
            round: $submission->workflow_round,
            actor: null,
            comment: $comment,
            meta: $meta,
        );
    }

    public static function parseInterval(string|CarbonInterval|null $duration): ?CarbonInterval
    {
        if ($duration === null) {
            return null;
        }

        if ($duration instanceof CarbonInterval) {
            return $duration;
        }

        $trimmed = trim($duration);
        if ($trimmed === '') {
            return null;
        }

        $interval = CarbonInterval::createFromDateString($trimmed);

        return $interval instanceof CarbonInterval ? $interval : null;
    }

    /**
     * @param  list<object>  $pendingEvents
     */
    private function applyForceAction(
        FormSubmission $locked,
        string $transitionName,
        SubmissionWorkflow $workflow,
        ?Authenticatable $actor,
        ?string $comment,
        TransitionContext $context,
        CarbonImmutable $now,
        array &$pendingEvents,
    ): FormSubmission {
        if ($comment === null) {
            throw WorkflowException::commentRequired($transitionName);
        }

        $fromStatus = $locked->status;
        $toStatus = $fromStatus;
        $recordedStage = $locked->workflow_stage;

        if ($transitionName === 'move_to') {
            $targetStatus = $context->targetStatus;
            if ($targetStatus === null || $workflow->state($targetStatus) === null) {
                throw WorkflowException::transitionNotAllowed($transitionName, $fromStatus);
            }

            $locked->status = $targetStatus;
            $toStatus = $targetStatus;
            if ($workflow->isTerminal($targetStatus)) {
                $locked->workflow_stage = null;
                $locked->stage_due_at = null;
                $locked->sla_breached_at = null;
                $locked->closed_at = $now;
            } else {
                $locked->closed_at = null;
            }
        } elseif ($transitionName === 'skip_stage') {
            $currentStage = $locked->workflow_stage;
            $nextStage = $currentStage !== null
                ? $this->findNextEligibleStage($locked, $workflow, $currentStage)
                : $this->findFirstEligibleStage($locked, $workflow);

            if ($nextStage !== null) {
                $pendingEvents[] = $this->enterStage($locked, $workflow, $nextStage, $now);
                $recordedStage = $nextStage->name;
                $toStatus = 'in_review';
                $locked->status = 'in_review';
            } else {
                $toStatus = 'approved';
                $locked->status = 'approved';
                $locked->workflow_stage = null;
                $locked->stage_due_at = null;
                $locked->sla_breached_at = null;
                $locked->closed_at = $now;
            }
        } elseif ($transitionName === 'skip_approver') {
            $skipId = $context->skipApproverId;
            $skipType = $context->skipApproverType;
            if ($skipId === null || $skipId === '') {
                throw WorkflowException::guardDenied('A target approver ID is required to skip an approver.');
            }

            $state = is_array($locked->workflow_state) ? $locked->workflow_state : [];
            $candidates = isset($state['candidates']) && is_array($state['candidates']) ? $state['candidates'] : [];
            $remaining = [];
            foreach ($candidates as $candidate) {
                if (! is_array($candidate)) {
                    continue;
                }
                $cId = isset($candidate['id']) && is_string($candidate['id']) ? $candidate['id'] : '';
                $cType = isset($candidate['type']) && is_string($candidate['type']) ? $candidate['type'] : '';
                if ($cId === $skipId && ($skipType === null || $skipType === '' || $cType === $skipType)) {
                    continue;
                }
                $remaining[] = $candidate;
            }

            $state['candidates'] = $remaining;
            $stageDef = $locked->workflow_stage !== null ? $workflow->findStage($locked->workflow_stage) : null;
            $state['required'] = $stageDef !== null
                ? $stageDef->quorum->requiredFor(count($remaining))
                : max(1, count($remaining));
            $locked->workflow_state = $state;

            $approvalsCount = isset($state['approvals']) && is_array($state['approvals']) ? count($state['approvals']) : 0;
            if ($stageDef !== null && $remaining !== [] && $approvalsCount >= $state['required']) {
                $pendingEvents[] = new SubmissionStageCompleted($locked, $stageDef->name, $locked->workflow_round);
                $nextStage = $this->findNextEligibleStage($locked, $workflow, $stageDef->name);
                if ($nextStage !== null) {
                    $pendingEvents[] = $this->enterStage($locked, $workflow, $nextStage, $now);
                    $recordedStage = $nextStage->name;
                } else {
                    $toStatus = 'approved';
                    $locked->status = 'approved';
                    $locked->workflow_stage = null;
                    $locked->stage_due_at = null;
                    $locked->sla_breached_at = null;
                    $locked->closed_at = $now;
                }
            }
        }

        $locked->lock_version = $locked->lock_version + 1;
        $locked->save();

        $this->writeTransitionRow(
            submission: $locked,
            workflowName: $workflow->name(),
            transition: $transitionName,
            fromStatus: $fromStatus,
            toStatus: $toStatus,
            stage: $recordedStage,
            round: $locked->workflow_round,
            actor: $actor,
            comment: $comment,
            meta: [
                'force' => true,
                'lock_version' => $locked->lock_version,
            ],
        );

        $pendingEvents[] = new SubmissionTransitioned(
            submission: $locked,
            transition: $transitionName,
            fromStatus: $fromStatus,
            toStatus: $toStatus,
            actor: $actor,
            comment: $comment,
        );

        return $locked;
    }

    private function assertActorAllowed(
        FormSubmission $locked,
        ?Authenticatable $actor,
        SubmissionWorkflow $workflow,
        ?WorkflowStage $stage,
        WorkflowTransition $transition,
        ?EditGrant $editGrant,
        bool $asSystem,
    ): void {
        if ($transition->by === Actor::System) {
            if (! $asSystem) {
                throw WorkflowException::forbidden('Only the system may execute this transition.');
            }

            return;
        }

        if ($transition->by === Actor::Submitter) {
            if ($asSystem) {
                return;
            }

            $isOwner = EditGrant::isAuthenticatedOwner($locked, $actor);
            $hasValidGrant = $editGrant !== null && $editGrant->isValidFor($locked);
            if (! $isOwner && ! $hasValidGrant) {
                throw WorkflowException::forbidden('Only the submitter may execute this transition.');
            }

            return;
        }

        if ($actor === null) {
            throw WorkflowException::forbidden('Authentication is required for this transition.');
        }

        if ($transition->ability !== null && $transition->ability !== '') {
            $gate = $this->resolveGate();
            if ($gate !== null && ! $gate->forUser($actor)->allows($transition->ability, $locked) && ! $gate->forUser($actor)->allows($transition->ability)) {
                throw WorkflowException::forbidden('You lack the required ability for this transition.');
            }
        }

        if ($transition->by === Actor::Approver) {
            if (! $workflow->allowsSelfApproval() && EditGrant::isAuthenticatedOwner($locked, $actor)) {
                throw WorkflowException::selfApprovalForbidden();
            }

            if ($stage !== null && ! $this->actorIsStageApprover($actor, $locked, $stage)) {
                throw WorkflowException::forbidden('You are not an eligible approver for the current stage.');
            }
        }
    }

    private function actorSatisfiesTransition(
        FormSubmission $submission,
        ?Authenticatable $actor,
        SubmissionWorkflow $workflow,
        ?WorkflowStage $stage,
        WorkflowTransition $transition,
        ?EditGrant $editGrant,
        bool $asSystem,
    ): bool {
        try {
            $this->assertActorAllowed($submission, $actor, $workflow, $stage, $transition, $editGrant, $asSystem);

            return true;
        } catch (WorkflowException) {
            return false;
        }
    }

    private function actorIsStageApprover(Authenticatable $actor, FormSubmission $submission, WorkflowStage $stage): bool
    {
        if (WorkflowStage::isCheckOnlyResolver($stage->approvers)) {
            return $stage->approvers->canApprove($actor, $submission);
        }

        $state = is_array($submission->workflow_state) ? $submission->workflow_state : [];
        $candidates = $state['candidates'] ?? null;

        if (is_array($candidates) && ($state['stage'] ?? null) === $stage->name) {
            $actorIdentity = AbilityApproverResolver::actorIdentity($actor);
            if ($actorIdentity['id'] === '') {
                return false;
            }

            foreach ($candidates as $candidate) {
                if (! is_array($candidate)) {
                    continue;
                }
                $cType = isset($candidate['type']) && is_string($candidate['type']) ? $candidate['type'] : '';
                $cId = isset($candidate['id']) && is_string($candidate['id']) ? $candidate['id'] : '';
                if ($cType === $actorIdentity['type'] && $cId !== '' && hash_equals($cId, $actorIdentity['id'])) {
                    return true;
                }
            }

            return false;
        }

        return $stage->approvers->canApprove($actor, $submission);
    }

    private function enterStage(
        FormSubmission $locked,
        SubmissionWorkflow $workflow,
        WorkflowStage $stage,
        CarbonImmutable $now,
    ): SubmissionStageEntered {
        $rawCandidates = $stage->approvers->candidates($locked);
        /** @var list<array{type: string, id: string, label: string}> $candidateSnapshot */
        $candidateSnapshot = [];

        if ($rawCandidates !== null) {
            $seen = [];
            foreach ($rawCandidates as $candidate) {
                if (! $candidate instanceof Authenticatable) {
                    continue;
                }
                $identity = AbilityApproverResolver::actorIdentity($candidate);
                if ($identity['id'] === '') {
                    continue;
                }
                $key = $identity['type'].'|'.$identity['id'];
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $candidateSnapshot[] = [
                    'type' => $identity['type'],
                    'id' => $identity['id'],
                    'label' => self::extractActorLabel($candidate) ?? 'Approver',
                ];
            }
        }

        $required = $stage->quorum->requiredFor(count($candidateSnapshot));

        $dueAt = null;
        $slaInterval = $stage->slaInterval();
        $slaCalculator = $workflow->slaCalculator();
        if ($slaCalculator !== null) {
            $calculated = $slaCalculator($now, $stage);
            $dueAt = $calculated instanceof CarbonImmutable ? $calculated : null;
        } elseif ($slaInterval !== null) {
            $dueAt = $now->add($slaInterval);
        }

        $locked->workflow_stage = $stage->name;
        $locked->stage_entered_at = $now;
        $locked->stage_due_at = $dueAt;
        $locked->sla_breached_at = null;
        $locked->workflow_state = [
            'stage' => $stage->name,
            'round' => $locked->workflow_round,
            'candidates' => $candidateSnapshot,
            'required' => $required,
            'approvals' => [],
            'rejections' => [],
        ];

        return new SubmissionStageEntered(
            submission: $locked,
            stage: $stage->name,
            round: $locked->workflow_round,
            candidates: $candidateSnapshot,
            required: $required,
            dueAt: $dueAt,
        );
    }

    private function resolveStartStage(FormSubmission $locked, SubmissionWorkflow $workflow, string $fromStatus): ?WorkflowStage
    {
        if (
            $fromStatus === 'resubmitted'
            && $workflow->resumeAtMode() === 'current'
            && $locked->workflow_stage !== null
        ) {
            $current = $workflow->findStage($locked->workflow_stage);
            if ($current !== null && $current->appliesTo($locked)) {
                return $current;
            }
        }

        return $this->findFirstEligibleStage($locked, $workflow);
    }

    private function findFirstEligibleStage(FormSubmission $locked, SubmissionWorkflow $workflow): ?WorkflowStage
    {
        foreach ($workflow->stages() as $stage) {
            if ($stage->appliesTo($locked)) {
                return $stage;
            }
        }

        return null;
    }

    private function findNextEligibleStage(FormSubmission $locked, SubmissionWorkflow $workflow, string $afterStage): ?WorkflowStage
    {
        $passed = false;

        foreach ($workflow->stages() as $stage) {
            if (! $passed) {
                if ($stage->name === $afterStage) {
                    $passed = true;
                }

                continue;
            }

            if ($stage->appliesTo($locked)) {
                return $stage;
            }
        }

        return null;
    }

    private function recordApproval(
        FormSubmission $locked,
        WorkflowStage $stage,
        ?Authenticatable $actor,
        string $decision,
        ?string $comment,
        CarbonImmutable $now,
    ): FormSubmissionApproval {
        if ($actor === null) {
            throw WorkflowException::forbidden('An authenticated approver is required for stage decisions.');
        }

        $identity = AbilityApproverResolver::actorIdentity($actor);

        $exists = FormSubmissionApproval::query()
            ->withoutGlobalScope('tenant')
            ->where('submission_id', $locked->id)
            ->where('stage', $stage->name)
            ->where('round', $locked->workflow_round)
            ->where('approver_type', $identity['type'])
            ->where('approver_id', $identity['id'])
            ->exists();

        if ($exists) {
            throw WorkflowException::alreadyDecided($stage->name, $locked->workflow_round);
        }

        $approval = new FormSubmissionApproval;
        $approval->fill([
            'tenant_id' => $locked->tenant_id,
            'submission_id' => $locked->id,
            'stage' => $stage->name,
            'round' => $locked->workflow_round,
            'approver_type' => $identity['type'],
            'approver_id' => $identity['id'],
            'decision' => $decision,
            'comment' => $comment,
            'decided_at' => $now,
        ]);

        try {
            // Savepoint protects PostgreSQL outer transaction from SQLSTATE 25P02 on concurrent duplicate approval.
            $locked->getConnection()->transaction(static function () use ($approval): void {
                $approval->save();
            });
        } catch (QueryException $exception) {
            if (self::isUniqueViolation($exception)) {
                throw WorkflowException::alreadyDecided($stage->name, $locked->workflow_round);
            }

            throw $exception;
        }

        return $approval;
    }

    /**
     * @return array<string, mixed>
     */
    private function appendStateApproval(FormSubmission $locked, FormSubmissionApproval $approval): array
    {
        $state = is_array($locked->workflow_state) ? $locked->workflow_state : [];
        $approvals = isset($state['approvals']) && is_array($state['approvals']) ? $state['approvals'] : [];
        $approvals[] = [
            'id' => $approval->id,
            'type' => $approval->approver_type,
            'id_ref' => $approval->approver_id,
            'decided_at' => $approval->decided_at->toIso8601String(),
        ];
        $state['approvals'] = $approvals;

        return $state;
    }

    /**
     * @return array<string, mixed>
     */
    private function appendStateRejection(FormSubmission $locked, FormSubmissionApproval $approval, string $decision): array
    {
        $state = is_array($locked->workflow_state) ? $locked->workflow_state : [];
        $rejections = isset($state['rejections']) && is_array($state['rejections']) ? $state['rejections'] : [];
        $rejections[] = [
            'id' => $approval->id,
            'decision' => $decision,
            'type' => $approval->approver_type,
            'id_ref' => $approval->approver_id,
            'decided_at' => $approval->decided_at->toIso8601String(),
        ];
        $state['rejections'] = $rejections;

        return $state;
    }

    /**
     * @param  list<array{path: string, body: string, flag: 'comment'|'changes_requested'}>  $fieldComments
     * @return list<array{path: string, body: string, flag: 'comment'|'changes_requested'}>
     */
    private function validateFieldComments(array $fieldComments, int $maxLength): array
    {
        $validated = [];

        foreach ($fieldComments as $entry) {
            $path = trim($entry['path']);
            $body = trim($entry['body']);
            $flag = $entry['flag'] === 'changes_requested' ? 'changes_requested' : 'comment';

            if ($path === '' || preg_match('/[\x00-\x1F\x7F]/', $path) === 1 || mb_strlen($path, 'UTF-8') > self::MAX_FIELD_PATH_LENGTH) {
                throw WorkflowException::guardDenied('Invalid field comment path.');
            }

            foreach (explode('.', $path) as $segment) {
                if (in_array($segment, self::FORBIDDEN_PATH_SEGMENTS, true)) {
                    throw WorkflowException::guardDenied('Invalid field comment path.');
                }
            }

            if ($flag === 'comment' && $body === '') {
                throw WorkflowException::guardDenied('Field comment body must not be empty.');
            }

            if (mb_strlen($body, 'UTF-8') > $maxLength) {
                throw WorkflowException::guardDenied("Field comments must not exceed {$maxLength} characters.");
            }

            $validated[] = [
                'path' => $path,
                'body' => $body,
                'flag' => $flag,
            ];
        }

        return $validated;
    }

    /**
     * Reuse `form_review_comments` via `target_type = 'submission'` + `target_id = $submission->id`.
     *
     * @param  list<array{path: string, body: string, flag: 'comment'|'changes_requested'}>  $fieldComments
     */
    private function insertFieldComments(
        FormSubmission $submission,
        ?Authenticatable $actor,
        array $fieldComments,
        CarbonImmutable $now,
    ): void {
        $reviewsTable = $this->readReviewsTable();
        $connection = $submission->getConnection();
        if (! $connection->getSchemaBuilder()->hasTable($reviewsTable)) {
            return;
        }

        $actorIdentity = $actor !== null ? AbilityApproverResolver::actorIdentity($actor) : ['type' => 'system', 'id' => 'system'];
        $authorKey = $actor !== null ? 'user:'.$actorIdentity['id'] : 'system';
        $authorName = $actor !== null ? (self::extractActorLabel($actor) ?? 'Reviewer') : 'System';
        $timestamp = $now->toDateTimeString();

        $rows = [];
        foreach ($fieldComments as $entry) {
            $rows[] = [
                'id' => Str::orderedUuid()->toString(),
                'tenant_id' => $submission->tenant_id,
                'form_key' => $submission->form_key,
                'target_type' => 'submission',
                'target_id' => $submission->id,
                'field_path' => $entry['path'],
                'author_key' => $authorKey,
                'author_name' => mb_substr($authorName, 0, 120, 'UTF-8'),
                'status' => $entry['flag'],
                'body' => $entry['body'],
                'resolved_by' => null,
                'resolved_at' => null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
        }

        $connection->table($reviewsTable)->insert($rows);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function writeTransitionRow(
        FormSubmission $submission,
        ?string $workflowName,
        string $transition,
        ?string $fromStatus,
        ?string $toStatus,
        ?string $stage,
        int $round,
        ?Authenticatable $actor,
        ?string $comment,
        array $meta,
    ): FormSubmissionTransition {
        $actorType = null;
        $actorId = null;
        $actorLabel = null;

        if ($actor !== null) {
            $identity = AbilityApproverResolver::actorIdentity($actor);
            $actorType = $identity['type'];
            $actorId = $identity['id'] !== '' ? $identity['id'] : null;
            $actorLabel = self::extractActorLabel($actor);
        }

        $record = new FormSubmissionTransition;
        $record->fill([
            'tenant_id' => $submission->tenant_id,
            'submission_id' => $submission->id,
            'workflow' => $workflowName,
            'transition' => $transition,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'stage' => $stage,
            'round' => $round,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'actor_label' => $actorLabel,
            'comment' => $comment,
            'meta' => $meta === [] ? null : $meta,
        ]);
        $record->save();

        return $record;
    }

    private function buildSpecificEvent(
        string $transitionName,
        FormSubmission $submission,
        ?string $fromStatus,
        ?string $toStatus,
        ?Authenticatable $actor,
        ?string $comment,
        int $fieldFlagCount,
        ?CarbonImmutable $editableUntil,
    ): ?object {
        return match ($transitionName) {
            'start_review' => new SubmissionReviewStarted($submission, $transitionName, $fromStatus, $toStatus, $actor, $comment),
            'approve' => $toStatus === 'approved'
                ? new SubmissionApproved($submission, $transitionName, $fromStatus, $toStatus, $actor, $comment)
                : null,
            'reject' => new SubmissionRejected($submission, $transitionName, $fromStatus, $toStatus, $actor, $comment),
            'request_changes' => new SubmissionChangesRequested($submission, $transitionName, $fromStatus, $toStatus, $actor, $comment, $fieldFlagCount, $editableUntil),
            'resubmit' => new SubmissionResubmitted($submission, $transitionName, $fromStatus, $toStatus, $actor, $comment),
            'withdraw' => new SubmissionWithdrawn($submission, $transitionName, $fromStatus, $toStatus, $actor, $comment),
            'reopen' => new SubmissionReopened($submission, $transitionName, $fromStatus, $toStatus, $actor, $comment),
            default => null,
        };
    }

    /**
     * @param  list<object>  $events
     */
    private function dispatchAfterCommit(object $connection, array $events): void
    {
        if ($events === []) {
            return;
        }

        $dispatcher = $this->resolveDispatcher();
        if ($dispatcher === null) {
            return;
        }

        $dispatch = static function () use ($dispatcher, $events): void {
            foreach ($events as $event) {
                $dispatcher->dispatch($event);
            }
        };

        if ($connection instanceof Connection && $connection->transactionLevel() > 0) {
            $connection->afterCommit($dispatch);

            return;
        }

        $dispatch();
    }

    private static function extractActorLabel(Authenticatable $actor): ?string
    {
        $rawName = null;
        if ($actor instanceof Model) {
            $rawName = $actor->getAttribute('name');
        } else {
            $vars = get_object_vars($actor);
            $rawName = $vars['name'] ?? null;
        }

        if (is_string($rawName) && trim($rawName) !== '') {
            return mb_substr(trim($rawName), 0, 255, 'UTF-8');
        }

        return null;
    }

    private static function isUniqueViolation(QueryException $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }

        $errorInfo = is_array($exception->errorInfo) ? $exception->errorInfo : null;
        $sqlState = is_string($errorInfo[0] ?? null) ? $errorInfo[0] : (string) $exception->getCode();

        return in_array($sqlState, ['23000', '23505'], true);
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? IlluminateContainer::getInstance();
    }

    private function resolveDispatcher(): ?Dispatcher
    {
        if ($this->events !== null) {
            return $this->events;
        }

        $container = $this->resolveContainer();

        return $container->bound(Dispatcher::class) ? $container->make(Dispatcher::class) : null;
    }

    private function resolveGate(): ?GateContract
    {
        if ($this->gate !== null) {
            return $this->gate;
        }

        $container = $this->resolveContainer();

        return $container->bound(GateContract::class) ? $container->make(GateContract::class) : null;
    }

    private function readMaxCommentLength(): int
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return 5000;
        }

        $raw = $container->make('config')->get('form-builder.workflows.comments.max_length', 5000);

        return is_int($raw) && $raw >= 1 ? $raw : (is_numeric($raw) && (int) $raw >= 1 ? (int) $raw : 5000);
    }

    private function readReviewsTable(): string
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return 'form_review_comments';
        }

        $raw = $container->make('config')->get('form-builder.reviews.table', 'form_review_comments');

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : 'form_review_comments';
    }
}
