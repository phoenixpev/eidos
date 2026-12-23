<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Models\FormSubmissionExport;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class PruneExportsCommand extends Command
{
    private const DEFAULT_PRUNE_AFTER_DAYS = 7;

    private const BATCH_SIZE = 500;

    protected $signature = 'form-builder:prune-exports
        {--days= : Expire and prune exports older than this many days}
        {--dry-run : Report how many exports would be expired or deleted without modifying data}';

    protected $description = 'Delete expired submission export artifacts and prune stale export records';

    public function handle(ConfigRepository $config): int
    {
        $rawDays = $this->option('days');
        if ($rawDays !== null && $rawDays !== '') {
            $validated = is_int($rawDays)
                ? ($rawDays >= 1 ? $rawDays : false)
                : (is_string($rawDays) ? filter_var($rawDays, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false);
            if ($validated === false) {
                $this->error('The --days option must be a positive integer.');

                return self::FAILURE;
            }
            $days = $validated;
        } else {
            $configured = $config->get('form-builder.export.prune_after_days', self::DEFAULT_PRUNE_AFTER_DAYS);
            $days = is_int($configured) && $configured >= 1
                ? $configured
                : (is_numeric($configured) && (int) $configured >= 1 ? (int) $configured : self::DEFAULT_PRUNE_AFTER_DAYS);
        }

        $model = new FormSubmissionExport;
        $table = $model->getTable();
        if (! $model->getConnection()->getSchemaBuilder()->hasTable($table)) {
            $this->warn("Table [{$table}] does not exist; skipping export pruning.");

            return self::SUCCESS;
        }

        $now = CarbonImmutable::now('UTC');
        $cutoff = $now->subDays($days);

        $expiringQuery = FormSubmissionExport::query()
            ->withoutGlobalScope('tenant')
            ->where('status', '!=', FormSubmissionExport::STATUS_EXPIRED)
            ->where(static function ($nested) use ($now, $cutoff): void {
                $nested->where(static function ($expired) use ($now): void {
                    $expired->whereNotNull('expires_at')->where('expires_at', '<=', $now);
                })->orWhere('created_at', '<=', $cutoff);
            });

        $deleteExpiredQuery = FormSubmissionExport::query()
            ->withoutGlobalScope('tenant')
            ->where('status', FormSubmissionExport::STATUS_EXPIRED)
            ->where('created_at', '<=', $cutoff);

        if ((bool) $this->option('dry-run')) {
            $wouldExpire = $expiringQuery->count();
            $wouldDelete = $deleteExpiredQuery->count();
            $this->info("[dry-run] Would expire {$wouldExpire} export(s) and delete {$wouldDelete} expired row(s) older than {$days} day(s).");

            return self::SUCCESS;
        }

        $defaultDisk = $config->get('form-builder.export.disk', 'local');
        $fallbackDisk = is_string($defaultDisk) && trim($defaultDisk) !== '' ? trim($defaultDisk) : 'local';
        $expiredCount = 0;
        $fileErrors = 0;

        $expiringQuery->orderBy('id')->chunkById(self::BATCH_SIZE, function (Collection $exports) use ($fallbackDisk, &$expiredCount, &$fileErrors): void {
            foreach ($exports as $export) {
                if (! $export instanceof FormSubmissionExport) {
                    continue;
                }

                if ($export->path !== null && trim($export->path) !== '' && ! str_contains($export->path, "\0") && ! str_contains($export->path, '..')) {
                    $diskName = $export->disk !== null && trim($export->disk) !== '' ? trim($export->disk) : $fallbackDisk;
                    try {
                        $disk = Storage::disk($diskName);
                        if ($disk->exists($export->path) && ! $disk->delete($export->path)) {
                            $fileErrors++;
                            Log::warning('Skipping export expiration because file deletion returned false.', [
                                'export_id' => $export->id,
                                'disk' => $diskName,
                            ]);

                            continue;
                        }
                    } catch (Throwable $exception) {
                        $fileErrors++;
                        Log::warning('Skipping export expiration because file deletion threw an exception.', [
                            'export_id' => $export->id,
                            'disk' => $diskName,
                            'exception' => $exception::class,
                        ]);

                        continue;
                    }
                }

                $export->forceFill([
                    'status' => FormSubmissionExport::STATUS_EXPIRED,
                    'disk' => null,
                    'path' => null,
                    'byte_size' => null,
                ])->save();
                $expiredCount++;
            }
        });

        $deletedCount = 0;
        while (true) {
            $ids = [];
            foreach ($deleteExpiredQuery->orderBy('id')->limit(self::BATCH_SIZE)->pluck('id') as $id) {
                if (is_string($id) && $id !== '') {
                    $ids[] = $id;
                }
            }

            if ($ids === []) {
                break;
            }

            $deleted = FormSubmissionExport::query()
                ->withoutGlobalScope('tenant')
                ->whereIn('id', $ids)
                ->toBase()
                ->delete();
            $deletedCount += $deleted;

            if (count($ids) < self::BATCH_SIZE || $deleted === 0) {
                break;
            }
        }

        $this->info("Expired {$expiredCount} export(s), deleted {$deletedCount} old expired row(s) (file errors: {$fileErrors}).");

        return self::SUCCESS;
    }
}
