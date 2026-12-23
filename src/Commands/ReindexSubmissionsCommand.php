<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Events\Submissions\SubmissionDecryptionFailed;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Submissions\SubmissionIndexer;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ReindexSubmissionsCommand extends Command
{
    protected $signature = 'form-builder:reindex-submissions
        {formKey : The form key whose submissions should be reindexed}
        {--tenant= : Optional tenant identifier filter}
        {--chunk=200 : Number of submissions processed per batch}
        {--dry-run : Report how many submissions would be reindexed without writing}';

    protected $description = 'Rebuild plaintext index_data and search_text projections for stored submissions';

    public function handle(FormBuilderRegistry $registry, SubmissionIndexer $indexer, Dispatcher $events): int
    {
        $rawFormKey = $this->argument('formKey');
        $formKey = is_string($rawFormKey) ? trim($rawFormKey) : '';
        if ($formKey === '') {
            $this->error('A valid formKey argument is required.');

            return self::FAILURE;
        }

        $rawChunk = $this->option('chunk');
        $chunk = is_int($rawChunk)
            ? ($rawChunk >= 1 ? $rawChunk : false)
            : (is_string($rawChunk) ? filter_var($rawChunk, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false);
        if ($chunk === false) {
            $this->error('The --chunk option must be a positive integer.');

            return self::FAILURE;
        }

        if (! $registry->hasForm($formKey)) {
            $this->error("Form [{$formKey}] is not registered.");

            return self::FAILURE;
        }

        $form = $registry->resolve($formKey);
        $nodes = $form->resolvedSchema();
        // Fail fast if any projected field violates inbox projection rules before scanning rows.
        $indexer->extractMetadata($nodes);
        $model = new FormSubmission;
        $table = $model->getTable();
        if (! $model->getConnection()->getSchemaBuilder()->hasTable($table)) {
            $this->warn("Table [{$table}] does not exist; skipping reindex.");

            return self::SUCCESS;
        }

        $query = FormSubmission::query()
            ->withoutGlobalScope('tenant')
            ->where('form_key', $formKey)
            ->orderBy('id');

        $rawTenant = $this->option('tenant');
        if (is_string($rawTenant) && trim($rawTenant) !== '') {
            $normalizedTenant = TenantContext::normalize($rawTenant);
            if ($normalizedTenant !== null) {
                $query->where('tenant_id', $normalizedTenant);
            } else {
                $query->whereNull('tenant_id');
            }
        }

        if ((bool) $this->option('dry-run')) {
            $count = $query->count();
            $this->info("[dry-run] Would reindex {$count} submission(s) for form [{$formKey}].");

            return self::SUCCESS;
        }

        $reindexed = 0;
        $skipped = 0;
        $nodes = $form->resolvedSchema();
        unset($metadata);

        $query->chunkById($chunk, function (Collection $submissions) use ($indexer, $nodes, $events, $table, &$reindexed, &$skipped): void {
            foreach ($submissions as $submission) {
                if (! $submission instanceof FormSubmission) {
                    continue;
                }

                try {
                    $rawPayload = $submission->getAttribute('payload');
                    $values = is_array($rawPayload) ? $rawPayload : [];
                } catch (DecryptException $exception) {
                    $skipped++;
                    $events->dispatch(new SubmissionDecryptionFailed(
                        submissionId: $submission->id,
                        formKey: $submission->form_key,
                        tenantId: $submission->tenant_id,
                        exceptionClass: $exception::class,
                    ));

                    try {
                        Log::warning('Skipped submission during reindex because payload decryption failed.', [
                            'submission_id' => $submission->id,
                            'form_key' => $submission->form_key,
                            'exception' => $exception::class,
                        ]);
                    } catch (Throwable) {
                        // Never abort batch on logging failure.
                    }

                    continue;
                }

                /** @var array<string, mixed> $values */
                $built = $indexer->buildIndex($nodes, $values);

                DB::table($table)
                    ->where('id', $submission->id)
                    ->update([
                        'index_data' => $built['index_data'] !== null ? json_encode($built['index_data'], JSON_THROW_ON_ERROR) : null,
                        'search_text' => $built['search_text'],
                    ]);

                $reindexed++;
            }
        });

        $this->info("Reindexed {$reindexed} submission(s) for form [{$formKey}] (skipped {$skipped} unreadable).");

        return self::SUCCESS;
    }
}
