<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\RankingField;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Quiz\Models\FormQuizAttempt;
use Eidos\Forms\Quiz\QuestionContext;
use Eidos\Forms\Quiz\QuestionKey;
use Eidos\Forms\Quiz\QuizConfig;
use Eidos\Forms\Quiz\QuizGrader;
use Eidos\Forms\Quiz\QuizOutcome;
use Eidos\Forms\Quiz\QuizService;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;

final class QuizRegradeCommand extends Command
{
    protected $signature = 'form-builder:quiz-regrade
        {form : Form key or fully qualified form class}
        {--attempt=* : Specific attempt ULID(s) to regrade}
        {--since= : Only regrade attempts graded at or after this ISO-8601 date/time}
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

        $quizConfig = method_exists($form, 'getQuizConfig') ? $form->getQuizConfig() : null;
        if (! $quizConfig instanceof QuizConfig) {
            $this->error("Form [{$formArg}] does not have quiz mode configured.");

            return self::FAILURE;
        }

        $formKey = $form->id() !== '' ? $form->id() : $form::class;

        $query = FormQuizAttempt::query()
            ->where('form_key', $formKey)
            ->where('status', 'graded');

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

        $attempts = $query->orderBy('id')->get();
        $regraded = 0;

        foreach ($attempts as $attempt) {
            $values = $this->loadSubmissionValues($attempt);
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
                        answer: $effectiveValues[$path] ?? null,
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

        $prefix = $dryRun ? 'Evaluated' : 'Regraded';
        $this->info("{$prefix} {$regraded} quiz attempt(s).");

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
     * @return array<string, mixed>
     */
    private function loadSubmissionValues(FormQuizAttempt $attempt): array
    {
        if ($attempt->submission_id === null || $attempt->submission_id === '') {
            return [];
        }

        try {
            $submission = FormSubmission::query()->find($attempt->submission_id);
            if ($submission !== null && is_array($submission->payload)) {
                return $submission->payload;
            }
        } catch (\Throwable) {
            return [];
        }

        return [];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return array{
     *     keys: array<string, QuestionKey>,
     *     meta: array<string, array{label: string, section: string|null, sectionLabel: string|null, kind: string, yourAnswerLabels: list<string>, correctAnswerLabels: list<string>}>,
     * }
     */
    private function collectKeysAndMeta(array $nodes, ?string $sectionName = null, ?string $sectionLabel = null): array
    {
        $keys = [];
        $meta = [];

        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $nextSection = $node->getName() !== '' ? $node->getName() : $sectionName;
                $nextLabel = method_exists($node, 'getLabel') && is_string($node->getLabel()) && $node->getLabel() !== ''
                    ? $node->getLabel()
                    : ($nextSection ?? $sectionLabel);

                $childCollected = $this->collectKeysAndMeta($node->getChildren(), $nextSection, $nextLabel);
                $keys = [...$keys, ...$childCollected['keys']];
                $meta = [...$meta, ...$childCollected['meta']];

                continue;
            }

            if (! $node instanceof AbstractField) {
                continue;
            }

            $path = $node->getPath();
            $questionKey = null;
            $kind = 'single';

            if ($node instanceof AbstractOptionField) {
                $optionCorrect = $node->getCorrectOptionValues();
                $useOverride = ! $node->hasCorrectAnswer() && $optionCorrect !== [];
                $overrideValue = ($node instanceof CheckboxGroup || $node instanceof MultiSelect)
                    ? $optionCorrect
                    : ($optionCorrect[0] ?? null);
                $questionKey = $node->toQuestionKey($overrideValue, $useOverride);
                $kind = match (true) {
                    $node instanceof CheckboxGroup, $node instanceof MultiSelect => 'multi',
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
