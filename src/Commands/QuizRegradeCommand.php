<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\RankingField;
use Eidos\Forms\Fields\TreeSelect;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\QuestionPool;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Quiz\Models\FormQuizAttempt;
use Eidos\Forms\Quiz\QuestionContext;
use Eidos\Forms\Quiz\QuestionKey;
use Eidos\Forms\Quiz\QuizConfig;
use Eidos\Forms\Quiz\QuizGrader;
use Eidos\Forms\Quiz\QuizOutcome;
use Eidos\Forms\Quiz\QuizService;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

final class QuizRegradeCommand extends Command
{
    protected $signature = 'form-builder:quiz-regrade
        {form : Form key or fully qualified form class}
        {--attempt=* : Specific attempt ULID(s) to regrade}
        {--since= : Only regrade attempts graded at or after this ISO-8601 date/time}
        {--tenant= : Only regrade attempts belonging to this tenant ID}
        {--dry-run : Report score deltas without persisting changes}';

    protected $description = 'Regrade graded quiz attempts using the current answer keys';

    public function handle(
        FormBuilderRegistry $registry,
        QuizService $quiz,
        QuizGrader $grader,
        Container $container,
    ): int {
        $formArg = $this->argument('form');
        if (! is_string($formArg) || trim($formArg) === '') {
            $this->error('A valid form key or class name is required.');

            return self::FAILURE;
        }

        $form = $this->resolveForm(trim($formArg), $registry, $container);
        if ($form === null) {
            $this->error("Form [{$formArg}] could not be resolved.");

            return self::FAILURE;
        }

        $quizConfig = $form->getConfig()->getQuizConfig();
        if (! $quizConfig instanceof QuizConfig) {
            $this->error("Form [{$formArg}] does not have quiz mode configured.");

            return self::FAILURE;
        }

        $tenantFilter = null;
        $rawTenant = $this->option('tenant');
        if (is_string($rawTenant) && trim($rawTenant) !== '') {
            try {
                $tenantFilter = TenantContext::normalize($rawTenant);
            } catch (InvalidTenantContextException) {
                $this->error("Invalid --tenant identifier [{$rawTenant}].");

                return self::FAILURE;
            }
        }

        $formKey = $form->id() !== '' ? $form->id() : $form::class;

        $query = FormQuizAttempt::query()
            ->where('form_key', $formKey)
            ->where('status', 'graded');

        if ($tenantFilter !== null) {
            $query->where('tenant_id', $tenantFilter);
        }

        $attemptIds = $this->option('attempt');
        if (is_array($attemptIds) && $attemptIds !== []) {
            $filteredIds = array_values(array_filter($attemptIds, static fn (mixed $id): bool => is_string($id) && trim($id) !== ''));
            if ($filteredIds !== []) {
                $query->whereIn('id', $filteredIds);
            }
        }

        $since = $this->option('since');
        if (is_string($since) && trim($since) !== '') {
            try {
                $cutoff = CarbonImmutable::parse($since, 'UTC')->utc();
            } catch (\Throwable) {
                $this->error("Invalid --since timestamp [{$since}].");

                return self::FAILURE;
            }

            $query->where('graded_at', '>=', $cutoff->toDateTimeString());
        }

        $dryRun = (bool) $this->option('dry-run');
        $collected = $this->collectKeysAndMeta($form->schema());
        $keysByPath = $collected['keys'];
        $metaByPath = $collected['meta'];

        $regraded = 0;
        $skipped = 0;

        $query->chunkById(100, function (Collection $attempts) use (
            $quiz,
            $grader,
            $quizConfig,
            $formKey,
            $tenantFilter,
            $dryRun,
            $keysByPath,
            $metaByPath,
            &$regraded,
            &$skipped,
        ): void {
            $submissionsById = $this->preloadSubmissions($attempts, $formKey, $tenantFilter);

            foreach ($attempts as $attempt) {
                $values = $this->loadSubmissionValues($attempt, $submissionsById, $formKey);
                if ($values === null) {
                    $this->warn("Skipping attempt [{$attempt->id}]: submission values unavailable.");
                    $skipped++;

                    continue;
                }

                $effectiveValues = $quiz->applyLockedAnswers($attempt, $values);

                $externalKeys = $quiz->resolveExternalKeys($quizConfig, $formKey, $attempt, $attempt->tenant_id);
                $mergedKeys = [...$keysByPath, ...$externalKeys];

                if ($dryRun) {
                    $gradedItems = [];
                    foreach ($attempt->drawn_questions as $path) {
                        if (! isset($mergedKeys[$path])) {
                            continue;
                        }
                        $key = $mergedKeys[$path];
                        if ($key->ungraded) {
                            continue;
                        }
                        $meta = $metaByPath[$path] ?? ['label' => $path, 'section' => null, 'sectionLabel' => null, 'kind' => 'single', 'yourAnswerLabels' => [], 'correctAnswerLabels' => []];
                        $grade = $grader->gradeQuestion(
                            answer: PathResolver::get($effectiveValues, $path),
                            key: $key,
                            context: new QuestionContext($path, $formKey, $attempt->id, $effectiveValues, $key, $attempt->tenant_id),
                            allowNegative: $quizConfig->allowNegative,
                            kind: $meta['kind'],
                        );
                        $gradedItems[] = [
                            'path' => $path,
                            'section' => $meta['section'],
                            'grade' => $grade,
                            'answered' => $grade->outcome !== QuizOutcome::Unanswered,
                        ];
                    }
                    $scored = $grader->score($gradedItems, $quizConfig, $formKey, $attempt->id);
                    $oldScore = $attempt->score_percent ?? 0.0;
                    $this->line("[dry-run] {$attempt->id}: {$oldScore}% -> {$scored['percent']}%");
                    $regraded++;

                    continue;
                }

                $oldScore = $attempt->score_percent ?? 0.0;
                $result = $quiz->regradeAttempt($attempt, $quizConfig, $values, $mergedKeys, $metaByPath);
                $this->line("{$attempt->id}: {$oldScore}% -> {$result->scorePercent}%");
                $regraded++;
            }
        });

        $prefix = $dryRun ? 'Evaluated' : 'Regraded';
        $this->info("{$prefix} {$regraded} quiz attempt(s).");

        if ($skipped > 0) {
            $this->warn("Skipped {$skipped} quiz attempt(s) with unavailable submission values.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function resolveForm(string $formArg, FormBuilderRegistry $registry, Container $container): ?AbstractForm
    {
        if (class_exists($formArg) && is_subclass_of($formArg, AbstractForm::class)) {
            $instance = $container->make($formArg);

            return $instance instanceof AbstractForm ? $instance : null;
        }

        if ($registry->hasForm($formArg)) {
            return $registry->resolve($formArg);
        }

        return null;
    }

    /**
     * @param  Collection<int, FormQuizAttempt>  $attempts
     * @return array<string, FormSubmission>
     */
    private function preloadSubmissions(Collection $attempts, string $formKey, ?string $tenantFilter): array
    {
        $submissionIds = [];
        foreach ($attempts as $attempt) {
            if ($attempt->submission_id !== null && $attempt->submission_id !== '') {
                $submissionIds[] = $attempt->submission_id;
            }
        }
        $submissionIds = array_values(array_unique($submissionIds));

        if ($submissionIds === []) {
            return [];
        }

        $query = FormSubmission::query()
            ->withoutTenantScope()
            ->whereIn('id', $submissionIds);

        if ($tenantFilter !== null) {
            $query->where('tenant_id', $tenantFilter);
        }

        /** @var array<string, FormSubmission> $submissionsById */
        $submissionsById = [];
        try {
            foreach ($query->get() as $submission) {
                $submissionsById[$submission->id] = $submission;
            }
        } catch (\Throwable $exception) {
            Log::warning('Failed to preload quiz submissions for regrade batch.', [
                'form' => $formKey,
                'tenant_id' => $tenantFilter,
                'submission_count' => count($submissionIds),
                'exception' => $exception::class,
            ]);
        }

        return $submissionsById;
    }

    /**
     * @param  array<string, FormSubmission>  $submissionsById
     * @return array<string, mixed>|null
     */
    private function loadSubmissionValues(FormQuizAttempt $attempt, array $submissionsById, string $formKey): ?array
    {
        if ($attempt->submission_id === null || $attempt->submission_id === '') {
            Log::warning('Skipping quiz regrade because attempt has no submission_id.', [
                'form' => $formKey,
                'attempt_id' => $attempt->id,
                'tenant_id' => $attempt->tenant_id,
            ]);

            return null;
        }

        $submission = $submissionsById[$attempt->submission_id] ?? null;
        if ($submission === null || $submission->tenant_id !== $attempt->tenant_id) {
            Log::warning('Skipping quiz regrade because submission is missing or tenant-mismatched.', [
                'form' => $formKey,
                'attempt_id' => $attempt->id,
                'submission_id' => $attempt->submission_id,
                'tenant_id' => $attempt->tenant_id,
            ]);

            return null;
        }

        try {
            $payload = $submission->getAttribute('payload');
        } catch (\Throwable $exception) {
            Log::warning('Skipping quiz regrade because submission payload could not be read or decrypted.', [
                'form' => $formKey,
                'attempt_id' => $attempt->id,
                'submission_id' => $attempt->submission_id,
                'tenant_id' => $attempt->tenant_id,
                'exception' => $exception::class,
            ]);

            return null;
        }

        if (! is_array($payload)) {
            Log::warning('Skipping quiz regrade because submission payload is not an array.', [
                'form' => $formKey,
                'attempt_id' => $attempt->id,
                'submission_id' => $attempt->submission_id,
                'tenant_id' => $attempt->tenant_id,
            ]);

            return null;
        }

        return $payload;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return array{
     *     keys: array<string, QuestionKey>,
     *     meta: array<string, array{label: string, section: string|null, sectionLabel: string|null, kind: string, yourAnswerLabels: list<string>, correctAnswerLabels: list<string>}>,
     * }
     */
    private function collectKeysAndMeta(
        array $nodes,
        ?string $prefix = null,
        ?string $sectionName = null,
        ?string $sectionLabel = null,
    ): array {
        $keys = [];
        $meta = [];

        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $nextSection = $sectionName;
                $nextLabel = $sectionLabel;

                if ($node instanceof Section || $node instanceof Step || $node instanceof QuestionPool) {
                    $nextSection = $node->getName() !== '' ? $node->getName() : $sectionName;
                    $containerLabel = $node->getLabel();
                    $nextLabel = $containerLabel !== null && $containerLabel !== ''
                        ? $containerLabel
                        : ($nextSection ?? $sectionLabel);
                }

                $groupPrefix = $node->getPrefix();
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $childCollected = $this->collectKeysAndMeta($node->getChildren(), $nextPrefix, $nextSection, $nextLabel);
                $keys = [...$keys, ...$childCollected['keys']];
                $meta = [...$meta, ...$childCollected['meta']];

                continue;
            }

            if (! $node instanceof AbstractField) {
                continue;
            }

            $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            if ($path === '') {
                continue;
            }

            $questionKey = null;
            $kind = 'single';

            if ($node instanceof AbstractOptionField) {
                $optionCorrect = $node->getCorrectOptionValues();
                $useOverride = ! $node->hasCorrectAnswer() && $optionCorrect !== [];
                $isMulti = $node instanceof CheckboxGroup
                    || $node instanceof MultiSelect
                    || ($node instanceof TreeSelect && $node->isMultiple());
                $overrideValue = $isMulti
                    ? $optionCorrect
                    : ($optionCorrect[0] ?? null);
                $questionKey = $node->toQuestionKey($overrideValue, $useOverride);
                $kind = match (true) {
                    $isMulti => 'multi',
                    $node instanceof RankingField => 'ranking',
                    default => 'single',
                };
            } elseif ($node instanceof MatrixField) {
                $questionKey = $node->toQuestionKey();
                $kind = 'matrix';
            } elseif (method_exists($node, 'toQuestionKey')) {
                /** @var mixed $resolvedKey */
                $resolvedKey = $node->toQuestionKey();
                if ($resolvedKey instanceof QuestionKey) {
                    $questionKey = $resolvedKey;
                }
            }

            if ($questionKey === null) {
                continue;
            }

            $keys[$path] = $questionKey;
            $meta[$path] = [
                'label' => $node->getLabel(),
                'section' => $sectionName,
                'sectionLabel' => $sectionLabel,
                'kind' => $kind,
                'yourAnswerLabels' => [],
                'correctAnswerLabels' => [],
            ];
        }

        return ['keys' => $keys, 'meta' => $meta];
    }
}
