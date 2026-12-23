<?php

declare(strict_types=1);

namespace Eidos\Forms\Timers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Events\TimedStepCommitted;
use Eidos\Forms\Events\TimerExpired;
use Eidos\Forms\Events\TimerExtended;
use Eidos\Forms\Events\TimerPaused;
use Eidos\Forms\Events\TimerResumed;
use Eidos\Forms\Events\TimerStarted;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Timers\Models\FormTimedSession;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class TimerService
{
    public function __construct(
        private readonly ConfigRepository $config,
    ) {}

    public static function sessionRefFromOwnerKey(string $ownerKey): string
    {
        return hash('sha256', $ownerKey);
    }

    public function start(
        string $formKey,
        int $formVersion,
        string $sessionRef,
        string $runKey,
        string $scope,
        int $durationSeconds,
        TimerConfig|StepTimerConfig $timerConfig,
        float $multiplier = 1.0,
        ?float $adjustMultiplier = null,
        ?string $tenantId = null,
        ?string $quizAttemptId = null,
        ?CarbonImmutable $availableUntil = null,
        ?CarbonImmutable $parentDeadlineAt = null,
        ?TimerConfig $parentConfig = null,
    ): FormTimedSession {
        $now = CarbonImmutable::now('UTC');

        if ($availableUntil !== null && $now->greaterThanOrEqualTo($availableUntil)) {
            throw new FormBuilderException(
                message: 'The form availability window has closed.',
                errorCode: FormErrorCode::AlreadyExpired->value,
                statusCode: 409,
            );
        }

        $scopeHash = FormTimedSession::makeScopeHash($tenantId, $formKey, $sessionRef, $runKey, $scope);
        $existing = FormTimedSession::query()->where('scope_hash', $scopeHash)->first();

        if ($existing !== null) {
            if ($existing->status === TimerStatus::Expired->value) {
                throw new FormBuilderException(
                    message: 'This timer has already expired.',
                    errorCode: FormErrorCode::AlreadyExpired->value,
                    statusCode: 409,
                );
            }

            if ($existing->status !== TimerStatus::Pending->value) {
                return $existing;
            }
        }

        $effectiveMultiplier = max(1.0, $multiplier);
        if ($adjustMultiplier !== null) {
            $adjustable = $timerConfig->adjustable ?? $parentConfig?->adjustable;
            if ($adjustable !== null) {
                if ($adjustMultiplier < 1.0 || $adjustMultiplier > $adjustable->maxMultiplier) {
                    throw new FormBuilderException(
                        message: 'Requested timer multiplier exceeds the allowed maximum.',
                        errorCode: FormErrorCode::ValidationFailed->value,
                        statusCode: 422,
                    );
                }
                $effectiveMultiplier = max($effectiveMultiplier, $adjustMultiplier);
            } else {
                throw new FormBuilderException(
                    message: 'This timer does not allow multiplier adjustments.',
                    errorCode: FormErrorCode::ValidationFailed->value,
                    statusCode: 422,
                );
            }
        }

        $totalSeconds = (int) ceil($durationSeconds * $effectiveMultiplier);
        $deadline = $now->addSeconds($totalSeconds);
        if ($availableUntil !== null && $deadline->greaterThan($availableUntil)) {
            $deadline = $availableUntil;
        }
        if ($parentDeadlineAt !== null && $deadline->greaterThan($parentDeadlineAt)) {
            $deadline = $parentDeadlineAt;
        }

        if ($existing !== null) {
            $updated = FormTimedSession::query()
                ->whereKey($existing->id)
                ->where('status', TimerStatus::Pending->value)
                ->update([
                    'duration_seconds' => $durationSeconds,
                    'multiplier' => $effectiveMultiplier,
                    'status' => TimerStatus::Running->value,
                    'started_at' => $now->toDateTimeString(),
                    'deadline_at' => $deadline->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]);

            $session = FormTimedSession::query()->whereKey($existing->id)->first() ?? $existing;
            if ($updated !== 1) {
                if ($session->status === TimerStatus::Expired->value) {
                    throw new FormBuilderException(
                        message: 'This timer has already expired.',
                        errorCode: FormErrorCode::AlreadyExpired->value,
                        statusCode: 409,
                    );
                }

                return $session;
            }
        } else {
            try {
                $session = FormTimedSession::query()->create([
                    'scope_hash' => $scopeHash,
                    'tenant_id' => $tenantId,
                    'form_key' => $formKey,
                    'form_version' => $formVersion,
                    'session_ref' => $sessionRef,
                    'run_key' => $runKey,
                    'scope' => $scope,
                    'quiz_attempt_id' => $quizAttemptId,
                    'duration_seconds' => $durationSeconds,
                    'multiplier' => $effectiveMultiplier,
                    'status' => TimerStatus::Running->value,
                    'started_at' => $now,
                    'deadline_at' => $deadline,
                    'paused_seconds' => 0,
                    'pause_count' => 0,
                    'extensions_used' => 0,
                ]);
            } catch (QueryException $exception) {
                if ($this->isUniqueConstraintViolation($exception)) {
                    $raced = FormTimedSession::query()->where('scope_hash', $scopeHash)->first();
                    if ($raced !== null) {
                        if ($raced->status === TimerStatus::Expired->value) {
                            throw new FormBuilderException(
                                message: 'This timer has already expired.',
                                errorCode: FormErrorCode::AlreadyExpired->value,
                                statusCode: 409,
                                previous: $exception,
                            );
                        }

                        return $raced;
                    }
                }

                throw $exception;
            }
        }

        $this->dispatchEvent(new TimerStarted(
            timerId: $session->id,
            formKey: $formKey,
            scope: $scope,
            durationSeconds: $durationSeconds,
            multiplier: $effectiveMultiplier,
            deadlineAt: $deadline->toIso8601String(),
            tenantId: $tenantId,
        ));

        return $session;
    }

    public function pause(FormTimedSession $session, TimerConfig $timerConfig): FormTimedSession
    {
        $now = CarbonImmutable::now('UTC');

        /** @var array{session: FormTimedSession, expired: bool, didExpire: bool} $outcome */
        $outcome = DB::transaction(function () use ($session, $timerConfig, $now): array {
            $locked = FormTimedSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null || $locked->status !== TimerStatus::Running->value) {
                throw new FormBuilderException(
                    message: 'Timer is not currently running.',
                    errorCode: FormErrorCode::NotRunning->value,
                    statusCode: 409,
                );
            }

            if ($locked->deadline_at !== null && $now->greaterThanOrEqualTo($locked->deadline_at)) {
                if ($now->greaterThan($locked->deadline_at->addSeconds($timerConfig->graceSeconds()))) {
                    $didExpire = $this->markExpired($locked, $now, dispatchEvent: false);

                    return ['session' => $locked, 'expired' => true, 'didExpire' => $didExpire];
                }

                throw new FormBuilderException(
                    message: 'Timer deadline has already passed and cannot be paused.',
                    errorCode: FormErrorCode::TimerExpired->value,
                    statusCode: 409,
                );
            }

            if (! $timerConfig->pausable->enabled || $locked->pause_count >= $timerConfig->pausable->maxPauses) {
                throw new FormBuilderException(
                    message: 'Timer pause limit reached.',
                    errorCode: FormErrorCode::PauseLimit->value,
                    statusCode: 409,
                );
            }

            if ($locked->paused_seconds >= $timerConfig->pausable->maxTotalSeconds) {
                throw new FormBuilderException(
                    message: 'Timer pause budget is exhausted.',
                    errorCode: FormErrorCode::PauseBudgetExhausted->value,
                    statusCode: 409,
                );
            }

            $locked->status = TimerStatus::Paused->value;
            $locked->paused_at = $now;
            $locked->pause_count += 1;
            $locked->save();

            return ['session' => $locked, 'expired' => false, 'didExpire' => false];
        });

        $updated = $outcome['session'];
        if ($outcome['expired']) {
            if ($outcome['didExpire']) {
                $this->dispatchEvent(new TimerExpired(
                    timerId: $updated->id,
                    formKey: $updated->form_key,
                    scope: $updated->scope,
                    expiredAt: $now->toIso8601String(),
                    tenantId: $updated->tenant_id,
                ));
            }

            throw new FormBuilderException(
                message: 'Timer has already expired.',
                errorCode: FormErrorCode::TimerExpired->value,
                statusCode: 409,
            );
        }

        $this->dispatchEvent(new TimerPaused(
            timerId: $updated->id,
            formKey: $updated->form_key,
            scope: $updated->scope,
            pauseCount: $updated->pause_count,
            tenantId: $updated->tenant_id,
        ));

        return $updated;
    }

    public function resume(
        FormTimedSession $session,
        TimerConfig $timerConfig,
        ?CarbonImmutable $availableUntil = null,
    ): FormTimedSession {
        $now = CarbonImmutable::now('UTC');

        /** @var array{session: FormTimedSession, budgetExhausted: bool} $outcome */
        $outcome = DB::transaction(function () use ($session, $timerConfig, $availableUntil, $now): array {
            $locked = FormTimedSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null || $locked->status !== TimerStatus::Paused->value || $locked->paused_at === null) {
                throw new FormBuilderException(
                    message: 'Timer is not currently paused.',
                    errorCode: FormErrorCode::NotPaused->value,
                    statusCode: 409,
                );
            }

            $remainingBudget = max(0, $timerConfig->pausable->maxTotalSeconds - $locked->paused_seconds);
            if ($remainingBudget === 0) {
                $locked->status = TimerStatus::Running->value;
                $locked->paused_at = null;
                $locked->save();

                return ['session' => $locked, 'budgetExhausted' => true];
            }

            $elapsed = max(0, (int) $locked->paused_at->diffInSeconds($now));
            $appliedPause = min($elapsed, $remainingBudget);

            $locked->paused_seconds += $appliedPause;
            if ($locked->deadline_at !== null) {
                $newDeadline = $locked->deadline_at->addSeconds($appliedPause);
                if ($availableUntil !== null && $newDeadline->greaterThan($availableUntil)) {
                    $newDeadline = $availableUntil;
                }
                $locked->deadline_at = $newDeadline;
            }
            $locked->paused_at = null;
            $locked->status = TimerStatus::Running->value;
            $locked->save();

            return ['session' => $locked, 'budgetExhausted' => false];
        });

        if ($outcome['budgetExhausted']) {
            throw new FormBuilderException(
                message: 'Timer pause budget is exhausted.',
                errorCode: FormErrorCode::PauseBudgetExhausted->value,
                statusCode: 409,
            );
        }

        $updated = $outcome['session'];
        $this->dispatchEvent(new TimerResumed(
            timerId: $updated->id,
            formKey: $updated->form_key,
            scope: $updated->scope,
            pausedSeconds: $updated->paused_seconds,
            deadlineAt: $updated->deadline_at?->toIso8601String(),
            tenantId: $updated->tenant_id,
        ));

        return $updated;
    }

    public function extend(
        FormTimedSession $session,
        TimerConfig|StepTimerConfig $timerConfig,
        ?CarbonImmutable $availableUntil = null,
        ?TimerConfig $parentConfig = null,
    ): FormTimedSession {
        $now = CarbonImmutable::now('UTC');
        $effectiveExtendable = $timerConfig instanceof StepTimerConfig
            ? ($timerConfig->extendable ?? $parentConfig?->extendable)
            : $timerConfig->extendable;
        $graceSeconds = $timerConfig instanceof TimerConfig
            ? $timerConfig->graceSeconds()
            : max(0, $timerConfig->grace ?? ($parentConfig !== null ? $parentConfig->graceSeconds() : $this->defaultGraceSeconds()));

        /** @var array{session: FormTimedSession, expired: bool, didExpire: bool, addedSeconds: int, deadlineAt: string} $outcome */
        $outcome = DB::transaction(function () use ($session, $timerConfig, $effectiveExtendable, $graceSeconds, $availableUntil, $parentConfig, $now): array {
            $locked = FormTimedSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null || $locked->status === TimerStatus::Expired->value || $locked->status === TimerStatus::Submitted->value) {
                throw new FormBuilderException(
                    message: 'Timer has already expired.',
                    errorCode: FormErrorCode::TimerExpired->value,
                    statusCode: 409,
                );
            }

            if ($locked->status === TimerStatus::Committed->value) {
                throw new FormBuilderException(
                    message: 'Timer is no longer active.',
                    errorCode: FormErrorCode::NotRunning->value,
                    statusCode: 409,
                );
            }

            if ($locked->deadline_at !== null && $now->greaterThan($locked->deadline_at->addSeconds($graceSeconds))) {
                $didExpire = $this->markExpired($locked, $now, dispatchEvent: false);

                return [
                    'session' => $locked,
                    'expired' => true,
                    'didExpire' => $didExpire,
                    'addedSeconds' => 0,
                    'deadlineAt' => '',
                ];
            }

            if ($effectiveExtendable === null || $locked->extensions_used >= $effectiveExtendable->times) {
                throw new FormBuilderException(
                    message: 'No timer extensions remaining.',
                    errorCode: FormErrorCode::ExtensionsExhausted->value,
                    statusCode: 409,
                );
            }

            $addedSeconds = $effectiveExtendable->seconds;
            $newDeadline = ($locked->deadline_at ?? $now)->addSeconds($addedSeconds);
            if ($availableUntil !== null && $newDeadline->greaterThan($availableUntil)) {
                $newDeadline = $availableUntil;
            }

            if ($timerConfig instanceof StepTimerConfig && $locked->scope !== 'form') {
                $parentScopeHash = FormTimedSession::makeScopeHash(
                    $locked->tenant_id,
                    $locked->form_key,
                    $locked->session_ref,
                    $locked->run_key,
                    'form',
                );
                $parentSession = FormTimedSession::query()
                    ->where('scope_hash', $parentScopeHash)
                    ->first();
                if ($parentSession !== null) {
                    if (
                        $parentSession->status === TimerStatus::Submitted->value
                        || (
                            $parentSession->status === TimerStatus::Expired->value
                            && $parentConfig?->onExpire !== TimerExpiry::WarnOnly
                        )
                    ) {
                        throw new FormBuilderException(
                            message: 'Parent form timer is no longer active.',
                            errorCode: FormErrorCode::TimerExpired->value,
                            statusCode: 409,
                        );
                    }

                    if ($parentSession->deadline_at !== null && $newDeadline->greaterThan($parentSession->deadline_at)) {
                        $newDeadline = $parentSession->deadline_at;
                    }
                }
            }

            $locked->extensions_used += 1;
            $locked->deadline_at = $newDeadline;
            $locked->save();

            return [
                'session' => $locked,
                'expired' => false,
                'didExpire' => false,
                'addedSeconds' => $addedSeconds,
                'deadlineAt' => $newDeadline->toIso8601String(),
            ];
        });

        $updated = $outcome['session'];
        if ($outcome['expired']) {
            if ($outcome['didExpire']) {
                $this->dispatchEvent(new TimerExpired(
                    timerId: $updated->id,
                    formKey: $updated->form_key,
                    scope: $updated->scope,
                    expiredAt: $now->toIso8601String(),
                    tenantId: $updated->tenant_id,
                ));
            }

            throw new FormBuilderException(
                message: 'Timer has already expired.',
                errorCode: FormErrorCode::TimerExpired->value,
                statusCode: 409,
            );
        }

        $this->dispatchEvent(new TimerExtended(
            timerId: $updated->id,
            formKey: $updated->form_key,
            scope: $updated->scope,
            extensionsUsed: $updated->extensions_used,
            addedSeconds: $outcome['addedSeconds'],
            deadlineAt: $outcome['deadlineAt'],
            tenantId: $updated->tenant_id,
        ));

        return $updated;
    }

    /**
     * Commit a timed step's values (encrypted JSON at rest). Rejects keys outside the step.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $allowedStepFields
     */
    public function commitStep(
        FormTimedSession $session,
        array $values,
        array $allowedStepFields,
        StepTimerConfig $stepConfig,
        ?TimerConfig $parentConfig = null,
    ): FormTimedSession {
        $now = CarbonImmutable::now('UTC');
        $grace = max(0, $stepConfig->grace ?? ($parentConfig !== null ? $parentConfig->graceSeconds() : $this->defaultGraceSeconds()));
        $allowedMap = array_fill_keys($allowedStepFields, true);

        /** @var array{session: FormTimedSession, expired: bool, didExpire: bool, notRunning: bool} $outcome */
        $outcome = DB::transaction(function () use ($session, $values, $allowedMap, $grace, $now): array {
            $locked = FormTimedSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null || $locked->status === TimerStatus::Expired->value) {
                return ['session' => $locked ?? $session, 'expired' => true, 'didExpire' => false, 'notRunning' => false];
            }

            if ($locked->status !== TimerStatus::Running->value) {
                return ['session' => $locked, 'expired' => false, 'didExpire' => false, 'notRunning' => true];
            }

            if ($locked->deadline_at !== null && $now->greaterThan($locked->deadline_at->addSeconds($grace))) {
                $didExpire = $this->markExpired($locked, $now, dispatchEvent: false);

                return ['session' => $locked, 'expired' => true, 'didExpire' => $didExpire, 'notRunning' => false];
            }

            foreach (array_keys($values) as $key) {
                if (! isset($allowedMap[$key])) {
                    throw new FormBuilderException(
                        message: "Field [{$key}] does not belong to timed step [{$locked->scope}].",
                        errorCode: FormErrorCode::ValidationFailed->value,
                        statusCode: 422,
                    );
                }
            }

            $locked->committed_values = $values;
            $locked->status = TimerStatus::Committed->value;
            $locked->save();

            return ['session' => $locked, 'expired' => false, 'didExpire' => false, 'notRunning' => false];
        });

        $updated = $outcome['session'];
        if ($outcome['expired']) {
            if ($outcome['didExpire']) {
                $this->dispatchEvent(new TimerExpired(
                    timerId: $updated->id,
                    formKey: $updated->form_key,
                    scope: $updated->scope,
                    expiredAt: $now->toIso8601String(),
                    tenantId: $updated->tenant_id,
                ));
            }

            throw new FormBuilderException(
                message: 'Step timer has already expired.',
                errorCode: FormErrorCode::TimerExpired->value,
                statusCode: 409,
            );
        }

        if ($outcome['notRunning']) {
            throw new FormBuilderException(
                message: 'Step timer is not currently running.',
                errorCode: FormErrorCode::NotRunning->value,
                statusCode: 409,
            );
        }

        $this->dispatchEvent(new TimedStepCommitted(
            timerId: $updated->id,
            formKey: $updated->form_key,
            scope: $updated->scope,
            committedPaths: array_keys($values),
            tenantId: $updated->tenant_id,
        ));

        return $updated;
    }

    /**
     * Evaluate submission timing (normal submit, early-protected auto-submit, lock submit window).
     *
     * @return array{mode: 'normal'|'auto_submit'|'late_autosave', expired: bool}
     *
     * @throws FormBuilderException
     */
    public function assertSubmitAllowed(
        FormTimedSession $session,
        TimerConfig $timerConfig,
        ?string $autoSubmitTimerId = null,
        bool $hasEligibleAutosave = false,
        ?CarbonImmutable $now = null,
    ): array {
        $clock = ($now ?? CarbonImmutable::now('UTC'))->utc();
        if ($session->deadline_at === null) {
            return ['mode' => 'normal', 'expired' => false];
        }

        $deadline = $session->deadline_at->utc();
        $grace = $timerConfig->graceSeconds();
        $deadlineWithGrace = $deadline->addSeconds($grace);

        if ($autoSubmitTimerId !== null && $autoSubmitTimerId !== '') {
            if (! hash_equals($session->id, $autoSubmitTimerId)) {
                throw new FormBuilderException(
                    message: 'Auto-submit timer identifier does not match active timer.',
                    errorCode: FormErrorCode::ValidationFailed->value,
                    statusCode: 422,
                );
            }

            $earlyTolerance = $this->earlyToleranceSeconds();
            if ($clock->lessThan($deadline->subSeconds($earlyTolerance))) {
                throw new FormBuilderException(
                    message: 'Auto-submit cannot be triggered before the timer expires.',
                    errorCode: FormErrorCode::ValidationFailed->value,
                    statusCode: 422,
                );
            }

            if ($clock->greaterThan($deadlineWithGrace)) {
                if ($this->finalizeFromAutosaveEnabled() && $hasEligibleAutosave) {
                    return ['mode' => 'late_autosave', 'expired' => true];
                }

                $this->markExpired($session, $clock);

                throw new FormBuilderException(
                    message: 'The timer expired before your submission arrived.',
                    errorCode: FormErrorCode::TimerExpired->value,
                    statusCode: 409,
                );
            }

            return ['mode' => 'auto_submit', 'expired' => true];
        }

        if ($clock->lessThanOrEqualTo($deadlineWithGrace)) {
            return ['mode' => 'normal', 'expired' => false];
        }

        if ($timerConfig->onExpire === TimerExpiry::Lock) {
            $lockWindow = $timerConfig->lockSubmitWindowSeconds ?? $this->lockSubmitWindowSeconds();
            if ($clock->lessThanOrEqualTo($deadline->addSeconds(max(0, $lockWindow)))) {
                return ['mode' => 'auto_submit', 'expired' => true];
            }
        }

        if ($timerConfig->onExpire === TimerExpiry::WarnOnly) {
            return ['mode' => 'normal', 'expired' => true];
        }

        if ($this->finalizeFromAutosaveEnabled() && $hasEligibleAutosave) {
            return ['mode' => 'late_autosave', 'expired' => true];
        }

        $this->markExpired($session, $clock);

        throw new FormBuilderException(
            message: 'The timer has expired.',
            errorCode: FormErrorCode::TimerExpired->value,
            statusCode: 409,
        );
    }

    /**
     * Override submitted values for locked steps with committed_values (or autosave snapshot / null).
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $stepFields
     * @param  array<string, mixed>|null  $autosaveSnapshot
     * @return array<string, mixed>
     */
    public function applyLockedStepValues(
        FormTimedSession $session,
        array $values,
        array $stepFields,
        ?array $autosaveSnapshot = null,
    ): array {
        $committed = $session->committed_values;

        foreach ($stepFields as $field) {
            if (is_array($committed) && PathResolver::exists($committed, $field)) {
                PathResolver::set($values, $field, PathResolver::get($committed, $field));
            } elseif (is_array($autosaveSnapshot) && PathResolver::exists($autosaveSnapshot, $field)) {
                PathResolver::set($values, $field, PathResolver::get($autosaveSnapshot, $field));
            } else {
                PathResolver::set($values, $field, null);
            }
        }

        return $values;
    }

    public function expireIfOverdue(
        FormTimedSession $session,
        int $graceSeconds,
        ?CarbonImmutable $now = null,
    ): bool {
        if ($session->status !== TimerStatus::Running->value || $session->deadline_at === null) {
            return false;
        }

        $clock = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $grace = max(0, $graceSeconds);
        if (! $clock->greaterThan($session->deadline_at->addSeconds($grace))) {
            return false;
        }

        /** @var array{didExpire: bool, expiredAt: CarbonImmutable|null} $outcome */
        $outcome = DB::transaction(function () use ($session, $clock, $grace): array {
            $locked = FormTimedSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->first();

            if (
                $locked === null
                || $locked->status !== TimerStatus::Running->value
                || $locked->deadline_at === null
                || ! $clock->greaterThan($locked->deadline_at->addSeconds($grace))
            ) {
                return ['didExpire' => false, 'expiredAt' => null];
            }

            $didExpire = $this->markExpired($locked, $clock, dispatchEvent: false);

            return ['didExpire' => $didExpire, 'expiredAt' => $didExpire ? $locked->expired_at : null];
        });

        if (! $outcome['didExpire']) {
            return false;
        }

        $session->status = TimerStatus::Expired->value;
        $session->expired_at = $outcome['expiredAt'] ?? $clock;
        $session->syncOriginalAttributes(['status', 'expired_at']);

        $this->dispatchEvent(new TimerExpired(
            timerId: $session->id,
            formKey: $session->form_key,
            scope: $session->scope,
            expiredAt: $clock->toIso8601String(),
            tenantId: $session->tenant_id,
        ));

        return true;
    }

    public function expireOverdueTimers(
        ?int $graceSeconds = null,
        ?string $formKey = null,
        ?string $sessionRef = null,
        ?string $tenantId = null,
        bool $matchNullTenant = false,
    ): int {
        $now = CarbonImmutable::now('UTC');
        $defaultGrace = $graceSeconds ?? $this->defaultGraceSeconds();
        // When resolving per-form grace, filter against $now (minimum grace 0s) and evaluate each session precisely.
        $sqlCutoff = $graceSeconds !== null
            ? $now->subSeconds(max(0, $graceSeconds))
            : $now;

        $batchSize = 200;
        $maxBatches = 25;
        $expired = 0;
        $lastId = null;
        /** @var array<string, int> $formGraceCache */
        $formGraceCache = [];

        for ($batch = 0; $batch < $maxBatches; $batch++) {
            $query = FormTimedSession::query()
                ->where('status', TimerStatus::Running->value)
                ->whereNotNull('deadline_at')
                ->where('deadline_at', '<=', $sqlCutoff->toDateTimeString())
                ->orderBy('id')
                ->limit($batchSize);

            if ($formKey !== null) {
                $query->where('form_key', $formKey);
            }

            if ($sessionRef !== null) {
                $query->where('session_ref', $sessionRef);
            }

            if ($tenantId !== null) {
                $query->where('tenant_id', $tenantId);
            } elseif ($matchNullTenant) {
                $query->whereNull('tenant_id');
            }

            if ($lastId !== null) {
                $query->where('id', '>', $lastId);
            }

            $rows = $query->get();
            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $session) {
                $lastId = $session->id;

                $effectiveGrace = $graceSeconds ?? $this->resolveSessionGraceSeconds($session, $defaultGrace, $formGraceCache);
                if ($session->deadline_at === null || ! $now->greaterThan($session->deadline_at->addSeconds(max(0, $effectiveGrace)))) {
                    continue;
                }

                if ($this->markExpired($session, $now)) {
                    $expired++;
                }
            }

            if ($rows->count() < $batchSize) {
                break;
            }
        }

        return $expired;
    }

    public function toState(
        FormTimedSession $session,
        TimerConfig|StepTimerConfig $config,
        ?TimerConfig $parentConfig = null,
    ): TimerState {
        $extension = null;
        $pause = null;
        $essential = $config instanceof StepTimerConfig
            ? ($config->essential ?? ($parentConfig->essential ?? false))
            : $config->essential;
        $onExpire = $config->onExpire;
        $graceSeconds = $config instanceof TimerConfig
            ? $config->graceSeconds()
            : max(0, $config->grace ?? ($parentConfig !== null ? $parentConfig->graceSeconds() : $this->defaultGraceSeconds()));

        $effectiveExtendable = $config instanceof StepTimerConfig
            ? ($config->extendable ?? $parentConfig?->extendable)
            : $config->extendable;

        if ($effectiveExtendable !== null) {
            $defaultPromptSeconds = $config instanceof TimerConfig
                ? $config->defaultExtendPromptSeconds()
                : ($parentConfig !== null
                    ? $parentConfig->defaultExtendPromptSeconds()
                    : $config->defaultExtendPromptSeconds());

            $extension = [
                'seconds' => $effectiveExtendable->seconds,
                'remaining' => max(0, $effectiveExtendable->times - $session->extensions_used),
                'promptSeconds' => $effectiveExtendable->resolvedPromptSeconds($defaultPromptSeconds),
            ];
        }

        if ($config instanceof TimerConfig && $config->pausable->enabled) {
            $pause = [
                'remainingPauses' => max(0, $config->pausable->maxPauses - $session->pause_count),
                'remainingSeconds' => max(0, $config->pausable->maxTotalSeconds - $session->paused_seconds),
            ];
        }

        $status = TimerStatus::tryFrom($session->status) ?? TimerStatus::Pending;

        return new TimerState(
            id: $session->id,
            scope: $session->scope,
            status: $status,
            startedAt: $session->started_at?->utc()->toIso8601String(),
            deadlineAt: $session->deadline_at?->utc()->toIso8601String(),
            durationSeconds: $session->duration_seconds,
            multiplier: $session->multiplier,
            onExpire: $onExpire,
            warnAt: $config->warnAt,
            graceSeconds: $graceSeconds,
            extension: $extension,
            pause: $pause,
            essential: $essential,
        );
    }

    public function markSubmitted(FormTimedSession $session): void
    {
        $session->status = TimerStatus::Submitted->value;
        $session->submitted_at = CarbonImmutable::now('UTC');
        $session->save();
    }

    private function markExpired(FormTimedSession $session, CarbonImmutable $now, bool $dispatchEvent = true): bool
    {
        if ($session->status === TimerStatus::Expired->value) {
            return false;
        }

        $nowStr = $now->toDateTimeString();
        $affected = FormTimedSession::query()
            ->whereKey($session->id)
            ->where('status', TimerStatus::Running->value)
            ->update([
                'status' => TimerStatus::Expired->value,
                'expired_at' => $nowStr,
                'updated_at' => $nowStr,
            ]);

        if ($affected !== 1) {
            return false;
        }

        $session->status = TimerStatus::Expired->value;
        $session->expired_at = $now;
        $session->syncOriginalAttributes(['status', 'expired_at']);

        if ($dispatchEvent) {
            $this->dispatchEvent(new TimerExpired(
                timerId: $session->id,
                formKey: $session->form_key,
                scope: $session->scope,
                expiredAt: $now->toIso8601String(),
                tenantId: $session->tenant_id,
            ));
        }

        return true;
    }

    /**
     * @param  array<string, int>  $cache
     */
    private function resolveSessionGraceSeconds(FormTimedSession $session, int $defaultGrace, array &$cache): int
    {
        $cacheKey = $session->form_key."\0".$session->scope;
        if (array_key_exists($cacheKey, $cache)) {
            return $cache[$cacheKey];
        }

        $grace = $defaultGrace;
        $container = IlluminateContainer::getInstance();
        if ($container->bound(FormBuilderRegistry::class)) {
            $registry = $container->make(FormBuilderRegistry::class);
            if ($registry->hasForm($session->form_key)) {
                try {
                    $form = $registry->resolve($session->form_key);
                    $formTimerConfig = $form->getConfig()->getTimerConfig();
                    if ($formTimerConfig instanceof TimerConfig) {
                        $grace = $formTimerConfig->graceSeconds();
                    }

                    if (str_starts_with($session->scope, 'step:')) {
                        $stepName = substr($session->scope, 5);
                        $stepGrace = $this->findStepGraceSeconds($form->resolvedSchema(), $stepName);
                        if ($stepGrace !== null) {
                            $grace = $stepGrace;
                        }
                    }
                } catch (\Throwable) {
                    $grace = $defaultGrace;
                }
            }
        }

        $cache[$cacheKey] = max(0, $grace);

        return $cache[$cacheKey];
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    private function findStepGraceSeconds(array $nodes, string $stepName): ?int
    {
        foreach ($nodes as $node) {
            if (! $node instanceof ContainerContract) {
                continue;
            }

            if ($node instanceof Step && $node->getName() === $stepName) {
                return $node->getTimeLimit()?->grace;
            }

            $nested = $this->findStepGraceSeconds($node->getChildren(), $stepName);
            if ($nested !== null) {
                return $nested;
            }
        }

        return null;
    }

    private function isUniqueConstraintViolation(QueryException $exception): bool
    {
        $code = (string) $exception->getCode();
        if (in_array($code, ['23000', '23505', '19'], true)) {
            return true;
        }

        $msg = strtolower($exception->getMessage());

        return str_contains($msg, 'unique constraint') || str_contains($msg, 'duplicate entry');
    }

    private function defaultGraceSeconds(): int
    {
        $raw = $this->config->get('form-builder.timers.grace_seconds', 30);

        return is_int($raw) && $raw >= 0 ? $raw : 30;
    }

    private function earlyToleranceSeconds(): int
    {
        $raw = $this->config->get('form-builder.timers.auto_submit_early_tolerance_seconds', 5);

        return is_int($raw) && $raw >= 0 ? $raw : 5;
    }

    private function lockSubmitWindowSeconds(): int
    {
        $raw = $this->config->get('form-builder.timers.lock_submit_window_seconds', 300);

        return is_int($raw) && $raw >= 0 ? $raw : 300;
    }

    private function finalizeFromAutosaveEnabled(): bool
    {
        return $this->config->get('form-builder.timers.finalize_from_autosave', false) === true;
    }

    private function dispatchEvent(object $event): void
    {
        if (function_exists('event')) {
            event($event);
        }
    }
}
