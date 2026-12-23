<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\QuizAnswerKeyProviderContract;
use Eidos\Forms\Events\QuizAnswerChecked;
use Eidos\Forms\Events\QuizAttemptGraded;
use Eidos\Forms\Events\QuizAttemptRegraded;
use Eidos\Forms\Events\QuizAttemptStarted;
use Eidos\Forms\Events\QuizAttemptSubmitted;
use Eidos\Forms\Events\QuizFailed;
use Eidos\Forms\Events\QuizPassed;
use Eidos\Forms\Exceptions\QuizAttemptException;
use Eidos\Forms\Quiz\Models\FormQuizAttempt;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\ScopeHash;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class QuizService
{
    public function __construct(
        private readonly QuizGrader $grader,
        private readonly ConfigRepository $config,
        private readonly Container $container,
    ) {}

    public function resolveRespondentKey(
        AttemptScope $scope,
        string $ownerKey,
        ?string $userMorph = null,
        string|int|null $userId = null,
        ?string $verifiedEmail = null,
    ): string {
        return match ($scope) {
            AttemptScope::User => $userMorph !== null && $userMorph !== '' && $userId !== null && $userId !== ''
                ? "user:{$userMorph}:{$userId}"
                : throw new QuizAttemptException('Authentication is required for this quiz.', 'unauthenticated', 401),
            AttemptScope::Email => $verifiedEmail !== null && trim($verifiedEmail) !== ''
                ? 'email:'.hash('sha256', mb_strtolower(trim($verifiedEmail), 'UTF-8'))
                : throw new QuizAttemptException('A verified email address is required for this quiz.', 'verification_required', 403),
            AttemptScope::Session => $ownerKey,
        };
    }

    /**
     * Start a new attempt or resume an existing `in_progress` attempt.
     *
     * @param  list<string>  $drawnQuestions
     *
     * @throws QuizAttemptException
     */
    public function startOrResumeAttempt(
        QuizConfig $config,
        string $formKey,
        string $formClass,
        int $formVersion,
        string $schemaHash,
        string $respondentKey,
        array $drawnQuestions,
        ?string $tenantId = null,
        ?string $respondentType = null,
        string|int|null $respondentId = null,
        ?int $seed = null,
        ?CarbonImmutable $deadlineAt = null,
    ): FormQuizAttempt {
        $existing = FormQuizAttempt::query()
            ->where('form_key', $formKey)
            ->where('respondent_key', $respondentKey)
            ->where('status', 'in_progress')
            ->when(
                $tenantId === null,
                static fn ($q) => $q->whereNull('tenant_id'),
                static fn ($q) => $q->where('tenant_id', $tenantId),
            )
            ->orderByDesc('attempt_number')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $now = CarbonImmutable::now('UTC');

        try {
            /** @var FormQuizAttempt $attempt */
            $attempt = DB::transaction(function () use (
                $config,
                $formKey,
                $formClass,
                $formVersion,
                $schemaHash,
                $respondentKey,
                $drawnQuestions,
                $tenantId,
                $respondentType,
                $respondentId,
                $seed,
                $deadlineAt,
                $now,
            ): FormQuizAttempt {
                $history = FormQuizAttempt::query()
                    ->where('form_key', $formKey)
                    ->where('respondent_key', $respondentKey)
                    ->when(
                        $tenantId === null,
                        static fn ($q) => $q->whereNull('tenant_id'),
                        static fn ($q) => $q->where('tenant_id', $tenantId),
                    )
                    ->orderByDesc('attempt_number')
                    ->get();

                $completedCount = $history->whereIn('status', ['submitted', 'graded', 'expired'])->count();
                if ($config->attempts !== null && $completedCount >= $config->attempts) {
                    throw QuizAttemptException::noAttemptsLeft();
                }

                $latestFinished = $history->first(
                    static fn (FormQuizAttempt $item): bool => in_array($item->status, ['submitted', 'graded', 'expired'], true),
                );
                if ($config->retryAfter !== null && $latestFinished !== null) {
                    $finishedAt = $latestFinished->submitted_at ?? $latestFinished->graded_at ?? $latestFinished->updated_at;
                    if ($finishedAt !== null) {
                        $retryAt = CarbonImmutable::instance($finishedAt)->utc()->add($config->retryAfter);
                        if ($now->lessThan($retryAt)) {
                            throw QuizAttemptException::retryLater($retryAt->toIso8601String());
                        }
                    }
                }

                $maxNumber = (int) ($history->max('attempt_number') ?? 0);
                $nextNumber = $maxNumber + 1;
                if ($config->attempts !== null && $nextNumber > $config->attempts) {
                    throw QuizAttemptException::noAttemptsLeft();
                }

                $scopeHash = ScopeHash::make($tenantId, $formKey, $respondentKey, (string) $nextNumber);

                $created = FormQuizAttempt::query()->create([
                    'scope_hash' => $scopeHash,
                    'tenant_id' => $tenantId,
                    'form_key' => $formKey,
                    'form_class' => $formClass,
                    'form_version' => $formVersion,
                    'schema_hash' => $schemaHash,
                    'respondent_type' => $respondentType,
                    'respondent_id' => $respondentId !== null ? (string) $respondentId : null,
                    'respondent_key' => $respondentKey,
                    'attempt_number' => $nextNumber,
                    'seed' => $seed ?? random_int(1, 4_294_967_295),
                    'drawn_questions' => $drawnQuestions,
                    'locked_answers' => [],
                    'status' => 'in_progress',
                    'started_at' => $now,
                    'deadline_at' => $deadlineAt,
                ]);

                $this->dispatchEvent(new QuizAttemptStarted(
                    attemptId: $created->id,
                    formKey: $formKey,
                    attemptNumber: $nextNumber,
                    tenantId: $tenantId,
                ));

                return $created;
            });

            return $attempt;
        } catch (QueryException $exception) {
            if ($this->isUniqueConstraintViolation($exception)) {
                throw QuizAttemptException::noAttemptsLeft('Concurrent quiz attempt creation collided.');
            }

            throw $exception;
        }
    }

    /**
     * One-shot immediate answer check; locks answer + result inside encrypted JSON.
     *
     * @param  array<string, mixed>  $state
     * @param  list<string>|null  $correctAnswerLabels
     * @return array<string, mixed>
     *
     * @throws QuizAttemptException
     */
    public function checkAnswer(
        FormQuizAttempt $attempt,
        QuizConfig $config,
        string $questionPath,
        mixed $answer,
        QuestionKey $key,
        array $state = [],
        string $kind = 'single',
        ?array $correctAnswerLabels = null,
    ): array {
        if ($config->feedback !== QuizFeedback::Immediate || ! $this->immediateCheckEnabled()) {
            throw new QuizAttemptException(
                message: 'Immediate answer checking is not enabled for this quiz.',
                errorCode: 'validation_failed',
                statusCode: 422,
            );
        }

        /** @var array{result: array<string, mixed>, attemptId: string, formKey: string, outcome: string, tenantId: string|null} $checked */
        $checked = DB::transaction(function () use (
            $attempt,
            $config,
            $questionPath,
            $answer,
            $key,
            $state,
            $kind,
            $correctAnswerLabels,
        ): array {
            $lockedAttempt = FormQuizAttempt::query()
                ->whereKey($attempt->id)
                ->lockForUpdate()
                ->first();

            if ($lockedAttempt === null || $lockedAttempt->status !== 'in_progress') {
                throw QuizAttemptException::attemptClosed();
            }

            if ($lockedAttempt->deadline_at !== null && $lockedAttempt->deadline_at->isPast()) {
                throw QuizAttemptException::attemptClosed('This quiz attempt deadline has passed.');
            }

            if (! in_array($questionPath, $lockedAttempt->drawn_questions, true)) {
                throw new QuizAttemptException(
                    message: "Question [{$questionPath}] is not part of this attempt.",
                    errorCode: 'validation_failed',
                    statusCode: 422,
                );
            }

            $locked = $lockedAttempt->locked_answers ?? [];
            if (isset($locked[$questionPath])) {
                throw QuizAttemptException::alreadyChecked($locked[$questionPath]['result']);
            }

            $grade = $this->grader->gradeQuestion(
                answer: $answer,
                key: $key,
                context: new QuestionContext(
                    questionPath: $questionPath,
                    formKey: $lockedAttempt->form_key,
                    attemptId: $lockedAttempt->id,
                    state: $state,
                    key: $key,
                    tenantId: $lockedAttempt->tenant_id,
                ),
                allowNegative: $config->allowNegative,
                kind: $kind,
            );

            $revealed = $this->grader->shouldReveal($config, isCheck: true, isSubmitted: false);
            $checkResult = new QuizCheckResult(
                question: $questionPath,
                outcome: $grade->outcome,
                awarded: $grade->awarded,
                feedback: $key->feedbackFor($grade->outcome),
                explanation: $key->explanation,
                hasCorrectAnswer: $key->correct !== null,
                correctAnswer: $key->correct,
                correctAnswerLabels: $correctAnswerLabels,
            );

            $serialized = $checkResult->toArray(
                showPoints: $config->showPoints,
                revealed: $revealed,
            );

            $locked[$questionPath] = [
                'answer' => $answer,
                'result' => $serialized,
            ];
            $lockedAttempt->locked_answers = $locked;
            $lockedAttempt->save();

            return [
                'result' => $serialized,
                'attemptId' => $lockedAttempt->id,
                'formKey' => $lockedAttempt->form_key,
                'outcome' => $grade->outcome->value,
                'tenantId' => $lockedAttempt->tenant_id,
            ];
        });

        $this->dispatchEvent(new QuizAnswerChecked(
            attemptId: $checked['attemptId'],
            formKey: $checked['formKey'],
            questionPath: $questionPath,
            outcome: $checked['outcome'],
            tenantId: $checked['tenantId'],
        ));

        return $checked['result'];
    }

    /**
     * Override submitted values with locked immediate-check answers.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function applyLockedAnswers(FormQuizAttempt $attempt, array $values): array
    {
        $locked = $attempt->locked_answers;
        if (! is_array($locked) || $locked === []) {
            return $values;
        }

        foreach ($locked as $questionPath => $entry) {
            PathResolver::set($values, (string) $questionPath, $entry['answer']);
        }

        return $values;
    }

    /**
     * Grade an attempt synchronously and persist results.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, QuestionKey>  $keysByPath
     * @param  array<string, array{label: string, section: string|null, sectionLabel: string|null, kind: string, yourAnswerLabels: list<string>, correctAnswerLabels: list<string>}>  $metaByPath
     */
    public function gradeAttempt(
        FormQuizAttempt $attempt,
        QuizConfig $config,
        array $values,
        array $keysByPath,
        array $metaByPath = [],
        ?string $submissionId = null,
        bool $markExpired = false,
    ): QuizResult {
        /** @var list<object> $events */
        $events = [];

        /** @var QuizResult $result */
        $result = DB::transaction(function () use (
            $attempt,
            $config,
            $values,
            $keysByPath,
            $metaByPath,
            $submissionId,
            $markExpired,
            &$events,
        ): QuizResult {
            $lockedQuery = FormQuizAttempt::query()
                ->whereKey($attempt->id)
                ->where('form_key', $attempt->form_key);

            if ($attempt->tenant_id !== null) {
                $lockedQuery->where('tenant_id', $attempt->tenant_id);
            } else {
                $lockedQuery->whereNull('tenant_id');
            }

            /** @var FormQuizAttempt|null $lockedAttempt */
            $lockedAttempt = $lockedQuery->lockForUpdate()->first();
            if ($lockedAttempt === null || $lockedAttempt->status !== 'in_progress') {
                throw QuizAttemptException::attemptClosed();
            }

            $effectiveValues = $this->applyLockedAnswers($lockedAttempt, $values);
            $now = CarbonImmutable::now('UTC');

            $lockedAttempt->status = $markExpired ? 'expired' : 'submitted';
            $lockedAttempt->submitted_at = $lockedAttempt->submitted_at ?? $now;
            if ($submissionId !== null) {
                $lockedAttempt->submission_id = $submissionId;
            }
            $lockedAttempt->save();

            $events[] = new QuizAttemptSubmitted(
                attemptId: $lockedAttempt->id,
                formKey: $lockedAttempt->form_key,
                attemptNumber: $lockedAttempt->attempt_number,
                submissionId: $submissionId,
                tenantId: $lockedAttempt->tenant_id,
            );

            return $this->computeAndPersistGrade(
                attempt: $lockedAttempt,
                config: $config,
                values: $effectiveValues,
                keysByPath: $keysByPath,
                metaByPath: $metaByPath,
                isRegrade: false,
                deferredEvents: $events,
            );
        });

        if (is_array($events) && $events !== []) {
            DB::afterCommit(function () use ($events): void {
                foreach ($events as $event) {
                    $this->dispatchEvent($event);
                }
            });
        }

        return $result;
    }

    /**
     * Regrade an already-graded attempt with updated answer keys.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, QuestionKey>  $keysByPath
     * @param  array<string, array{label: string, section: string|null, sectionLabel: string|null, kind: string, yourAnswerLabels: list<string>, correctAnswerLabels: list<string>}>  $metaByPath
     */
    public function regradeAttempt(
        FormQuizAttempt $attempt,
        QuizConfig $config,
        array $values,
        array $keysByPath,
        array $metaByPath = [],
    ): QuizResult {
        return $this->computeAndPersistGrade(
            attempt: $attempt,
            config: $config,
            values: $this->applyLockedAnswers($attempt, $values),
            keysByPath: $keysByPath,
            metaByPath: $metaByPath,
            isRegrade: true,
        );
    }

    /**
     * Resolve external DB-backed answer keys if configured.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, QuestionKey>
     */
    public function resolveExternalKeys(QuizConfig $config, string $formKey, ?FormQuizAttempt $attempt = null, ?string $tenantId = null, array $context = []): array
    {
        if ($config->answerKey === null) {
            return [];
        }

        $provider = is_string($config->answerKey)
            ? $this->container->make($config->answerKey)
            : $config->answerKey;

        if (! $provider instanceof QuizAnswerKeyProviderContract) {
            return [];
        }

        return $provider->keys(new QuizContext(
            formKey: $formKey,
            attemptId: $attempt?->id,
            respondentKey: $attempt?->respondent_key,
            attemptNumber: $attempt->attempt_number ?? 1,
            tenantId: $tenantId,
            context: $context,
        ));
    }

    public function pruneAbandoned(?int $ttlHours = null, ?string $tenantId = null): int
    {
        $effectiveTtl = $ttlHours ?? $this->attemptTtlHours();
        $cutoff = CarbonImmutable::now('UTC')->subHours(max(1, $effectiveTtl));
        $cutoffStr = $cutoff->toDateTimeString();
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $batchSize = 200;
        $maxBatches = 25;
        $pruned = 0;
        $lastId = null;

        for ($batch = 0; $batch < $maxBatches; $batch++) {
            $rawIds = FormQuizAttempt::query()
                ->where('status', 'in_progress')
                ->where('updated_at', '<=', $cutoffStr)
                ->when($tenantId !== null, static fn ($q) => $q->where('tenant_id', $tenantId))
                ->when($lastId !== null, static fn ($q) => $q->where('id', '>', $lastId))
                ->orderBy('id')
                ->limit($batchSize)
                ->pluck('id')
                ->all();

            $ids = [];
            foreach ($rawIds as $rawId) {
                if (is_string($rawId) && $rawId !== '') {
                    $ids[] = $rawId;
                }
            }

            if ($ids === []) {
                break;
            }

            $lastId = $ids[count($ids) - 1];

            $pruned += FormQuizAttempt::query()
                ->whereIn('id', $ids)
                ->where('status', 'in_progress')
                ->where('updated_at', '<=', $cutoffStr)
                ->update([
                    'status' => 'abandoned',
                    'updated_at' => $now,
                ]);

            if (count($rawIds) < $batchSize) {
                break;
            }
        }

        return $pruned;
    }

    public function attemptsRemaining(FormQuizAttempt $attempt, QuizConfig $config): ?int
    {
        if ($config->attempts === null) {
            return null;
        }

        $used = FormQuizAttempt::query()
            ->where('form_key', $attempt->form_key)
            ->where('respondent_key', $attempt->respondent_key)
            ->when(
                $attempt->tenant_id === null,
                static fn ($q) => $q->whereNull('tenant_id'),
                static fn ($q) => $q->where('tenant_id', $attempt->tenant_id),
            )
            ->whereIn('status', ['submitted', 'graded', 'expired'])
            ->count();

        return max(0, $config->attempts - $used);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, QuestionKey>  $keysByPath
     * @param  array<string, array{label: string, section: string|null, sectionLabel: string|null, kind: string, yourAnswerLabels: list<string>, correctAnswerLabels: list<string>}>  $metaByPath
     * @param  list<object>|null  $deferredEvents
     */
    private function computeAndPersistGrade(
        FormQuizAttempt $attempt,
        QuizConfig $config,
        array $values,
        array $keysByPath,
        array $metaByPath,
        bool $isRegrade,
        ?array &$deferredEvents = null,
    ): QuizResult {
        $oldScorePercent = $attempt->score_percent;
        $oldPassed = $attempt->passed;

        /** @var list<array{path: string, section: string|null, grade: Grade, answered: bool}> $gradedItems */
        $gradedItems = [];
        /** @var list<array{path: string, key: QuestionKey, grade: Grade, meta: array{label: string, section: string|null, sectionLabel: string|null, kind: string, yourAnswerLabels: list<string>, correctAnswerLabels: list<string>}}> $details */
        $details = [];
        /** @var array<string, array{awarded: float, max: float, outcome: string}> $storedResults */
        $storedResults = [];
        /** @var array<string, string> $sectionLabels */
        $sectionLabels = [];

        foreach ($attempt->drawn_questions as $path) {
            if (! isset($keysByPath[$path])) {
                continue;
            }
            $key = $keysByPath[$path];
            if ($key->ungraded) {
                continue;
            }

            $meta = $metaByPath[$path] ?? [
                'label' => $path,
                'section' => null,
                'sectionLabel' => null,
                'kind' => 'single',
                'yourAnswerLabels' => [],
                'correctAnswerLabels' => [],
            ];

            $answer = PathResolver::get($values, $path);
            $grade = $this->grader->gradeQuestion(
                answer: $answer,
                key: $key,
                context: new QuestionContext(
                    questionPath: $path,
                    formKey: $attempt->form_key,
                    attemptId: $attempt->id,
                    state: $values,
                    key: $key,
                    tenantId: $attempt->tenant_id,
                ),
                allowNegative: $config->allowNegative,
                kind: $meta['kind'],
            );

            $gradedItems[] = [
                'path' => $path,
                'section' => $meta['section'],
                'grade' => $grade,
                'answered' => $grade->outcome !== QuizOutcome::Unanswered,
            ];

            $details[] = [
                'path' => $path,
                'key' => $key,
                'grade' => $grade,
                'meta' => $meta,
            ];

            if ($meta['section'] !== null && $meta['section'] !== '') {
                $sectionLabels[$meta['section']] = $meta['sectionLabel'] ?? $meta['section'];
            }
        }

        $scored = $this->grader->score($gradedItems, $config, $attempt->form_key, $attempt->id);
        $attemptsRemaining = $this->attemptsRemaining($attempt, $config);
        $revealed = $this->grader->shouldReveal(
            config: $config,
            isCheck: false,
            isSubmitted: true,
            passed: $scored['passed'],
            attemptsRemaining: $attemptsRemaining,
        );

        $questionResults = [];
        foreach ($details as $entry) {
            $questionResult = new QuizQuestionResult(
                question: $entry['path'],
                label: $entry['meta']['label'],
                outcome: $entry['grade']->outcome,
                awarded: $entry['grade']->awarded,
                max: $entry['grade']->max,
                yourAnswerLabels: $entry['meta']['yourAnswerLabels'],
                feedback: $config->feedback === QuizFeedback::None ? null : $entry['key']->feedbackFor($entry['grade']->outcome),
                explanation: $entry['key']->explanation,
                hasCorrectAnswer: $entry['key']->correct !== null,
                correctAnswer: $entry['key']->correct,
                correctAnswerLabels: $entry['meta']['correctAnswerLabels'],
            );
            $questionResults[] = $questionResult;
            $storedResults[$entry['path']] = $questionResult->toStorageSummary();
        }

        $sections = [];
        foreach ($scored['metrics']['section'] as $name => $totals) {
            $sections[] = [
                'name' => $name,
                'label' => $sectionLabels[$name] ?? $name,
                'raw' => $totals['raw'],
                'max' => $totals['max'],
            ];
        }

        $attempt->status = 'graded';
        $attempt->graded_at = CarbonImmutable::now('UTC');
        $attempt->score_raw = $scored['raw'];
        $attempt->score_max = $scored['max'];
        $attempt->score_percent = $scored['percent'];
        $attempt->passed = $scored['passed'];
        $attempt->question_results = $storedResults;
        $attempt->save();

        /** @var list<object> $toEmit */
        $toEmit = [];
        if ($isRegrade) {
            $toEmit[] = new QuizAttemptRegraded(
                attemptId: $attempt->id,
                formKey: $attempt->form_key,
                oldScorePercent: $oldScorePercent,
                newScorePercent: $scored['percent'],
                oldPassed: $oldPassed,
                newPassed: $scored['passed'],
                tenantId: $attempt->tenant_id,
            );
        } else {
            $toEmit[] = new QuizAttemptGraded(
                attemptId: $attempt->id,
                formKey: $attempt->form_key,
                scoreRaw: $scored['raw'],
                scoreMax: $scored['max'],
                scorePercent: $scored['percent'],
                passed: $scored['passed'],
                tenantId: $attempt->tenant_id,
            );

            if ($scored['passed'] === true) {
                $toEmit[] = new QuizPassed(
                    attemptId: $attempt->id,
                    formKey: $attempt->form_key,
                    scorePercent: $scored['percent'],
                    passMark: $config->passMark,
                    tenantId: $attempt->tenant_id,
                );
            } elseif ($scored['passed'] === false) {
                $toEmit[] = new QuizFailed(
                    attemptId: $attempt->id,
                    formKey: $attempt->form_key,
                    scorePercent: $scored['percent'],
                    passMark: $config->passMark,
                    tenantId: $attempt->tenant_id,
                );
            }
        }

        if ($deferredEvents !== null) {
            array_push($deferredEvents, ...$toEmit);
        } else {
            foreach ($toEmit as $event) {
                $this->dispatchEvent($event);
            }
        }

        $retryAvailableAt = null;
        if ($config->retryAfter !== null && ($attemptsRemaining === null || $attemptsRemaining > 0)) {
            $retryAvailableAt = CarbonImmutable::now('UTC')->add($config->retryAfter)->toIso8601String();
        }

        return new QuizResult(
            attemptId: $attempt->id,
            attemptNumber: $attempt->attempt_number,
            attemptsRemaining: $attemptsRemaining,
            retryAvailableAt: $retryAvailableAt,
            scoreRaw: $scored['raw'],
            scoreMax: $scored['max'],
            scorePercent: $scored['percent'],
            passMark: $config->passMark,
            passed: $scored['passed'],
            revealed: $revealed,
            view: $config->resultView,
            sections: $sections,
            questions: $questionResults,
            showPoints: $config->showPoints,
        );
    }

    private function immediateCheckEnabled(): bool
    {
        return $this->config->get('form-builder.quiz.immediate_check', true) === true;
    }

    private function attemptTtlHours(): int
    {
        $raw = $this->config->get('form-builder.quiz.attempt_ttl_hours', 72);

        return is_int($raw) && $raw >= 1 ? $raw : 72;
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

    private function dispatchEvent(object $event): void
    {
        if (function_exists('event')) {
            event($event);
        }
    }
}
