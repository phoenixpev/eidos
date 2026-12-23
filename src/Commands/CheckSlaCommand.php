<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Events\Submissions\SubmissionSlaBreached;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Models\FormSubmissionTransition;
use Eidos\Forms\Workflows\SubmissionWorkflow;
use Illuminate\Console\Command;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CheckSlaCommand extends Command
{
    protected $signature = 'form-builder:check-sla
        {--chunk=200 : Number of overdue submissions processed per batch}
        {--dry-run : Report overdue submissions without marking them breached}';

    protected $description = 'Detect submission workflow stage SLA breaches idempotently and dispatch breach events';

    public function handle(FormBuilderRegistry $registry, Dispatcher $events): int
    {
        $rawChunk = $this->option('chunk');
        $chunk = is_int($rawChunk)
            ? ($rawChunk >= 1 ? $rawChunk : false)
            : (is_string($rawChunk) ? filter_var($rawChunk, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false);
        if ($chunk === false) {
            $this->error('The --chunk option must be a positive integer.');

            return self::FAILURE;
        }

        $model = new FormSubmission;
        $table = $model->getTable();
        if (! $model->getConnection()->getSchemaBuilder()->hasTable($table)) {
            $this->warn("Table [{$table}] does not exist; skipping SLA check.");

            return self::SUCCESS;
        }

        $now = CarbonImmutable::now('UTC');

        $query = FormSubmission::query()
            ->withoutGlobalScope('tenant')
            ->where('processing_status', 'completed')
            ->whereNotNull('stage_due_at')
            ->where('stage_due_at', '<', $now)
            ->whereNull('sla_breached_at')
            ->whereNull('closed_at')
            ->orderBy('id');

        if ((bool) $this->option('dry-run')) {
            $count = $query->count();
            $this->info("[dry-run] Found {$count} overdue submission(s) pending SLA breach marking.");

            return self::SUCCESS;
        }

        $breachedCount = 0;

        $query->chunkById($chunk, function (Collection $submissions) use ($registry, $events, $now, $table, &$breachedCount): void {
            foreach ($submissions as $submission) {
                if ($submission->stage_due_at === null) {
                    continue;
                }

                $dueAt = $submission->stage_due_at;
                $stageName = $submission->workflow_stage ?? '';

                /** @var bool $marked */
                $marked = DB::transaction(static function () use ($submission, $now, $table, $dueAt, $stageName): bool {
                    $affected = DB::table($table)
                        ->where('id', $submission->id)
                        ->whereNull('sla_breached_at')
                        ->whereNull('closed_at')
                        ->where('stage_due_at', '<', $now->toDateTimeString())
                        ->update([
                            'sla_breached_at' => $now->toDateTimeString(),
                            'updated_at' => $now->toDateTimeString(),
                        ]);

                    if ($affected !== 1) {
                        return false;
                    }

                    $transition = new FormSubmissionTransition;
                    $transition->fill([
                        'tenant_id' => $submission->tenant_id,
                        'submission_id' => $submission->id,
                        'workflow' => $submission->workflow,
                        'transition' => 'sla_breached',
                        'from_status' => $submission->status,
                        'to_status' => $submission->status,
                        'stage' => $stageName !== '' ? $stageName : null,
                        'round' => $submission->workflow_round,
                        'actor_type' => null,
                        'actor_id' => null,
                        'actor_label' => null,
                        'comment' => null,
                        'meta' => [
                            'sla_due_at' => $dueAt->toIso8601String(),
                            'breached_at' => $now->toIso8601String(),
                        ],
                    ]);
                    $transition->save();

                    return true;
                });

                if (! $marked) {
                    continue;
                }

                $submission->sla_breached_at = $now;
                $breachedCount++;

                $events->dispatch(new SubmissionSlaBreached(
                    submission: $submission,
                    stage: $stageName,
                    round: $submission->workflow_round,
                    dueAt: $dueAt,
                    breachedAt: $now,
                ));

                $this->invokeWorkflowCallback($registry, $submission, $stageName);
            }
        });

        $this->info("Marked {$breachedCount} submission(s) as SLA-breached.");

        return self::SUCCESS;
    }

    private function invokeWorkflowCallback(FormBuilderRegistry $registry, FormSubmission $submission, string $stageName): void
    {
        if ($stageName === '' || ! $registry->hasForm($submission->form_key)) {
            return;
        }

        try {
            $workflow = $this->resolveWorkflow($registry->resolve($submission->form_key)->getConfig());
            if ($workflow === null) {
                return;
            }

            $callback = $workflow->slaBreachCallback();
            $stage = $workflow->findStage($stageName);
            if ($callback !== null && $stage !== null) {
                $callback($submission, $stage);
            }
        } catch (Throwable $exception) {
            try {
                Log::error('SLA breach callback threw an exception.', [
                    'submission_id' => $submission->id,
                    'form_key' => $submission->form_key,
                    'stage' => $stageName,
                    'exception' => $exception::class,
                ]);
            } catch (Throwable) {
                // Never abort batch processing on logging failure.
            }
        }
    }

    private function resolveWorkflow(object $config): ?SubmissionWorkflow
    {
        if (! method_exists($config, 'getWorkflow')) {
            return null;
        }

        $workflow = $config->getWorkflow();

        return $workflow instanceof SubmissionWorkflow ? $workflow : null;
    }
}
