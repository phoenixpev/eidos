<?php

declare(strict_types=1);

namespace Eidos\Forms\Timers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Events\TimedStepCommitted;
use Eidos\Forms\Events\TimerExpired;
use Eidos\Forms\Events\TimerExtended;
use Eidos\Forms\Events\TimerPaused;
use Eidos\Forms\Events\TimerResumed;
use Eidos\Forms\Events\TimerStarted;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Timers\Models\FormTimedSession;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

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
            if ($timerConfig instanceof TimerConfig && $timerConfig->adjustable !== null) {
                if ($adjustMultiplier < 1.0 || $adjustMultiplier > $timerConfig->adjustable->maxMultiplier) {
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
            $existing->duration_seconds = $durationSeconds;
            $existing->multiplier = $effectiveMultiplier;
            $existing->status = TimerStatus::Running->value;
            $existing->started_at = $now;
            $existing->deadline_at = $deadline;
            $existing->save();
            $session = $existing;
        } else {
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
        if ($session->status !== TimerStatus::Running->value) {
            throw new FormBuilderException(
                message: 'Timer is not currently running.',
                errorCode: FormErrorCode::NotRunning->value,
                statusCode: 409,
            );
        }

        if (! $timerConfig->pausable->enabled || $session->pause_count >= $timerConfig->pausable->maxPauses) {
            throw new FormBuilderException(
                message: 'Timer pause limit reached.',
                errorCode: FormErrorCode::PauseLimit->value,
                statusCode: 409,
            );
        }

        if ($session->paused_seconds >= $timerConfig->pausable->maxTotalSeconds) {
            throw new FormBuilderException(
                message: 'Timer pause budget is exhausted.',
                errorCode: FormErrorCode::PauseBudgetExhausted->value,
                statusCode: 409,
            );
        }

        $now = CarbonImmutable::now('UTC');
        $session->status = TimerStatus::Paused->value;
        $session->paused_at = $now;
        $session->pause_count += 1;
        $session->save();

        $this->dispatchEvent(new TimerPaused(
            timerId: $session->id,
            formKey: $session->form_key,
            scope: $session->scope,
            pauseCount: $session->pause_count,
            tenantId: $session->tenant_id,
        ));

        return $session;
    }

    public function resume(
        FormTimedSession $session,
        TimerConfig $timerConfig,
        ?CarbonImmutable $availableUntil = null,
    ): FormTimedSession {
        if ($session->status !== TimerStatus::Paused->value || $session->paused_at === null) {
            throw new FormBuilderException(
                message: 'Timer is not currently paused.',
                errorCode: FormErrorCode::NotPaused->value,
                statusCode: 409,
            );
        }

        $remainingBudget = max(0, $timerConfig->pausable->maxTotalSeconds - $session->paused_seconds);
        if ($remainingBudget === 0) {
            $session->status = TimerStatus::Running->value;
            $session->paused_at = null;
            $session->save();

            throw new FormBuilderException(
                message: 'Timer pause budget is exhausted.',
                errorCode: FormErrorCode::PauseBudgetExhausted->value,
                statusCode: 409,
            );
        }

        $now = CarbonImmutable::now('UTC');
        $elapsed = max(0, (int) $session->paused_at->diffInSeconds($now));
        $appliedPause = min($elapsed, $remainingBudget);

        $session->paused_seconds += $appliedPause;
        if ($session->deadline_at !== null) {
            $newDeadline = $session->deadline_at->addSeconds($appliedPause);
            if ($availableUntil !== null && $newDeadline->greaterThan($availableUntil)) {
                $newDeadline = $availableUntil;
            }
            $session->deadline_at = $newDeadline;
        }
        $session->paused_at = null;
        $session->status = TimerStatus::Running->value;
        $session->save();

        $this->dispatchEvent(new TimerResumed(
            timerId: $session->id,
            formKey: $session->form_key,
            scope: $session->scope,
            pausedSeconds: $session->paused_seconds,
            deadlineAt: $session->deadline_at?->toIso8601String(),
            tenantId: $session->tenant_id,
        ));

        return $session;
    }

    public function extend(
        FormTimedSession $session,
        TimerConfig $timerConfig,
        ?CarbonImmutable $availableUntil = null,
    ): FormTimedSession {
        $now = CarbonImmutable::now('UTC');
        if ($session->status === TimerStatus::Expired->value || $session->status === TimerStatus::Submitted->value) {
            throw new FormBuilderException(
                message: 'Timer has already expired.',
                errorCode: FormErrorCode::TimerExpired->value,
                statusCode: 409,
            );
        }

        if ($session->deadline_at !== null && $now->greaterThan($session->deadline_at->addSeconds($timerConfig->graceSeconds()))) {
            $this->markExpired($session, $now);

            throw new FormBuilderException(
                message: 'Timer has already expired.',
                errorCode: FormErrorCode::TimerExpired->value,
                statusCode: 409,
            );
        }

        if ($timerConfig->extendable === null || $session->extensions_used >= $timerConfig->extendable->times) {
            throw new FormBuilderException(
                message: 'No timer extensions remaining.',
                errorCode: FormErrorCode::ExtensionsExhausted->value,
                statusCode: 409,
            );
        }

        $addedSeconds = $timerConfig->extendable->seconds;
        $newDeadline = ($session->deadline_at ?? $now)->addSeconds($addedSeconds);
        if ($availableUntil !== null && $newDeadline->greaterThan($availableUntil)) {
            $newDeadline = $availableUntil;
        }

        $session->extensions_used += 1;
        $session->deadline_at = $newDeadline;
        $session->save();

        $this->dispatchEvent(new TimerExtended(
            timerId: $session->id,
            formKey: $session->form_key,
            scope: $session->scope,
            extensionsUsed: $session->extensions_used,
            addedSeconds: $addedSeconds,
            deadlineAt: $newDeadline->toIso8601String(),
            tenantId: $session->tenant_id,
        ));

        return $session;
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
    ): FormTimedSession {
        $now = CarbonImmutable::now('UTC');
        $grace = $stepConfig->grace ?? $this->defaultGraceSeconds();

        if ($session->status === TimerStatus::Expired->value) {
            throw new FormBuilderException(
                message: 'Step timer has already expired.',
                errorCode: FormErrorCode::TimerExpired->value,
                statusCode: 409,
            );
        }

        if ($session->deadline_at !== null && $now->greaterThan($session->deadline_at->addSeconds($grace))) {
            $this->markExpired($session, $now);

            throw new FormBuilderException(
                message: 'Step timer has already expired.',
                errorCode: FormErrorCode::TimerExpired->value,
                statusCode: 409,
            );
        }

        $allowedMap = array_fill_keys($allowedStepFields, true);
        foreach (array_keys($values) as $key) {
            if (! isset($allowedMap[$key])) {
                throw new FormBuilderException(
                    message: "Field [{$key}] does not belong to timed step [{$session->scope}].",
                    errorCode: FormErrorCode::ValidationFailed->value,
                    statusCode: 422,
                );
            }
        }

        $session->committed_values = $values;
        $session->status = TimerStatus::Committed->value;
        $session->save();

        $this->dispatchEvent(new TimedStepCommitted(
            timerId: $session->id,
            formKey: $session->form_key,
            scope: $session->scope,
            committedPaths: array_values(array_keys($values)),
            tenantId: $session->tenant_id,
        ));

        return $session;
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
            if (is_array($committed) && array_key_exists($field, $committed)) {
                $values[$field] = $committed[$field];
            } elseif (is_array($autosaveSnapshot) && array_key_exists($field, $autosaveSnapshot)) {
                $values[$field] = $autosaveSnapshot[$field];
            } else {
                $values[$field] = null;
            }
        }

        return $values;
    }

    public function expireOverdueTimers(?int $graceSeconds = null, ?string $formKey = null, ?string $sessionRef = null): int
    {
        $now = CarbonImmutable::now('UTC');
        $effectiveGrace = $graceSeconds ?? $this->defaultGraceSeconds();
        $cutoff = $now->subSeconds(max(0, $effectiveGrace));

        $query = FormTimedSession::query()
            ->where('status', TimerStatus::Running->value)
            ->whereNotNull('deadline_at')
            ->where('deadline_at', '<=', $cutoff->toDateTimeString());

        if ($formKey !== null) {
            $query->where('form_key', $formKey);
        }

        if ($sessionRef !== null) {
            $query->where('session_ref', $sessionRef);
        }

        $rows = $query->get();
        $expired = 0;

        foreach ($rows as $session) {
            $this->markExpired($session, $now);
            $expired++;
        }

        return $expired;
    }

    public function toState(FormTimedSession $session, TimerConfig|StepTimerConfig $config): TimerState
    {
        $extension = null;
        $pause = null;
        $essential = false;
        $onExpire = $config->onExpire;
        $graceSeconds = $config->grace ?? $this->defaultGraceSeconds();

        if ($config instanceof TimerConfig) {
            $essential = $config->essential;
            $graceSeconds = $config->graceSeconds();

            if ($config->extendable !== null) {
                $extension = [
                    'seconds' => $config->extendable->seconds,
                    'remaining' => max(0, $config->extendable->times - $session->extensions_used),
                    'promptSeconds' => $config->extendable->resolvedPromptSeconds($config->defaultExtendPromptSeconds()),
                ];
            }

            if ($config->pausable->enabled) {
                $pause = [
                    'remainingPauses' => max(0, $config->pausable->maxPauses - $session->pause_count),
                    'remainingSeconds' => max(0, $config->pausable->maxTotalSeconds - $session->paused_seconds),
                ];
            }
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

    private function markExpired(FormTimedSession $session, CarbonImmutable $now): void
    {
        if ($session->status === TimerStatus::Expired->value) {
            return;
        }

        $session->status = TimerStatus::Expired->value;
        $session->expired_at = $now;
        $session->save();

        $this->dispatchEvent(new TimerExpired(
            timerId: $session->id,
            formKey: $session->form_key,
            scope: $session->scope,
            expiredAt: $now->toIso8601String(),
            tenantId: $session->tenant_id,
        ));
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
