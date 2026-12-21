<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Models\FormSubmission;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

final class PruneSubmissionsCommand extends Command
{
    private const DEFAULT_TTL_HOURS = 24;

    private const BATCH_SIZE = 500;

    protected $signature = 'form-builder:prune-submissions
        {--hours= : Delete expired transient submissions older than this many hours}
        {--dry-run : Report how many expired transient submissions would be deleted without deleting them}';

    protected $description = 'Permanently delete expired transient Eidos form submissions';

    public function handle(ConfigRepository $config): int
    {
        $rawHours = $this->option('hours');
        if ($rawHours !== null && $rawHours !== '') {
            $validatedHours = is_int($rawHours)
                ? ($rawHours >= 1 ? $rawHours : false)
                : (is_string($rawHours) ? filter_var($rawHours, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false);

            if ($validatedHours === false) {
                $this->error('The --hours option must be a positive integer.');

                return self::FAILURE;
            }

            $hours = $validatedHours;
        } else {
            $configured = $config->get('form-builder.submissions.transient_ttl_hours', self::DEFAULT_TTL_HOURS);
            $hours = is_int($configured) && $configured >= 1
                ? $configured
                : (is_numeric($configured) && (int) $configured >= 1 ? (int) $configured : self::DEFAULT_TTL_HOURS);
        }

        $model = new FormSubmission;
        $table = $model->getTable();
        if (! $model->getConnection()->getSchemaBuilder()->hasTable($table)) {
            $this->warn("Table [{$table}] does not exist; skipping submission pruning.");

            return self::SUCCESS;
        }

        $cutoff = CarbonImmutable::now('UTC')->subHours($hours)->toDateTimeString();

        if ((bool) $this->option('dry-run')) {
            $wouldDelete = $this->expiredTransientQuery($cutoff)->count();
            $this->info("[dry-run] Would prune {$wouldDelete} expired transient submission(s) older than {$hours} hour(s).");

            return self::SUCCESS;
        }

        $totalDeleted = 0;

        while (true) {
            $ids = [];
            foreach ($this->expiredTransientQuery($cutoff)->orderBy('id')->limit(self::BATCH_SIZE)->pluck('id') as $id) {
                if (is_string($id) && $id !== '') {
                    $ids[] = $id;
                }
            }

            if ($ids === []) {
                break;
            }

            // Use query-level hard delete so expired transient rows never linger as soft-deleted records.
            $deleted = $this->expiredTransientQuery($cutoff)
                ->whereIn('id', $ids)
                ->toBase()
                ->delete();

            $totalDeleted += $deleted;

            if (count($ids) < self::BATCH_SIZE || $deleted === 0) {
                break;
            }
        }

        $this->info("Pruned {$totalDeleted} expired transient submission(s) older than {$hours} hour(s).");

        return self::SUCCESS;
    }

    /**
     * @return Builder<FormSubmission>
     */
    private function expiredTransientQuery(string $cutoff): Builder
    {
        return FormSubmission::query()
            ->withTransient()
            ->withoutTenantScope()
            ->withoutGlobalScope(SoftDeletingScope::class)
            ->where('transient', true)
            ->where('submitted_at', '<=', $cutoff);
    }
}
