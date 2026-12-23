<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Privacy\Retention\RetentionRunner;
use Illuminate\Console\Command;

final class ApplyRetentionCommand extends Command
{
    protected $signature = 'form-builder:apply-retention
        {--dry-run : Preview actions and counts without modifying data}
        {--resource= : Restrict retention to a single registered resource name}
        {--form= : Restrict submission retention to a single form key}
        {--tenant= : Restrict retention to a single tenant ID}
        {--chunk= : Number of records processed per chunk}
        {--max-seconds= : Maximum runtime budget in seconds}
        {--json : Output the retention run summary as JSON}';

    protected $description = 'Apply Eidos form privacy retention policies with legal-hold protection and audit logging';

    public function handle(RetentionRunner $runner): int
    {
        $rawResource = $this->option('resource');
        $resource = is_string($rawResource) && trim($rawResource) !== '' ? trim($rawResource) : null;

        $rawForm = $this->option('form');
        $form = is_string($rawForm) && trim($rawForm) !== '' ? trim($rawForm) : null;

        $rawTenant = $this->option('tenant');
        $tenant = is_string($rawTenant) && trim($rawTenant) !== '' ? trim($rawTenant) : null;

        $chunk = $this->parsePositiveIntOption('chunk');
        if ($chunk === false) {
            return self::FAILURE;
        }

        $maxSeconds = $this->parsePositiveIntOption('max-seconds');
        if ($maxSeconds === false) {
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $run = $runner->run(
            dryRun: $dryRun,
            onlyResource: $resource,
            onlyForm: $form,
            tenantId: $tenant,
            singleTenantOnly: $tenant !== null,
            chunkSize: $chunk,
            maxSeconds: $maxSeconds,
            triggeredBy: 'cli',
            actor: null,
            throwOnLock: false,
        );

        $asJson = (bool) $this->option('json');

        if ($run === null) {
            if ($asJson) {
                $this->line(json_encode([
                    'status' => 'skipped',
                    'reason' => 'retention_running',
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            } else {
                $this->info('Retention run skipped: retention already running.');
            }

            return self::SUCCESS;
        }

        $totals = $run->totals;
        $totalFileErrors = 0;
        foreach ($totals as $stats) {
            $totalFileErrors += $stats['file_errors'];
        }

        if ($asJson) {
            $this->line(json_encode([
                'id' => $run->id,
                'dry_run' => $run->dry_run,
                'status' => $run->status,
                'totals' => $totals,
                'file_errors' => $totalFileErrors,
                'error' => $run->error,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return $run->status === 'failed' ? self::FAILURE : self::SUCCESS;
        }

        $mode = $run->dry_run ? 'dry-run' : 'live';
        $summary = "Retention run [{$run->id}] ({$mode}) finished with status [{$run->status}].";
        if ($run->status === 'failed') {
            $this->error($summary);
        } elseif ($run->status === 'partial') {
            $this->warn($summary);
        } else {
            $this->info($summary);
        }

        foreach ($totals as $resourceName => $stats) {
            $deleted = $stats['deleted'];
            $anonymised = $stats['anonymised'];
            $fieldsPurged = $stats['fields_purged'];
            $skippedHold = $stats['skipped_hold'];
            $fileErrors = $stats['file_errors'];

            $line = "  - {$resourceName}: deleted={$deleted} anonymised={$anonymised} fields_purged={$fieldsPurged} skipped_hold={$skippedHold} file_errors={$fileErrors}";
            if ($fileErrors > 0) {
                $this->warn($line);
            } else {
                $this->line($line);
            }
        }

        if ($run->status === 'partial') {
            $this->warn("WARNING: Retention run [{$run->id}] finished partially (time budget exceeded or file_errors={$totalFileErrors}).");
        }

        return $run->status === 'failed' ? self::FAILURE : self::SUCCESS;
    }

    private function parsePositiveIntOption(string $name): int|false|null
    {
        $raw = $this->option($name);
        if ($raw === null || $raw === '') {
            return null;
        }

        $validated = is_int($raw)
            ? ($raw >= 1 ? $raw : false)
            : (is_string($raw) ? filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false);

        if ($validated === false) {
            $this->error("The --{$name} option must be a positive integer.");

            return false;
        }

        return $validated;
    }
}
