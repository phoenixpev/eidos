<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\BotDetection\BotStatsRecorder;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\DB;

final class PruneBotStatsCommand extends Command
{
    private const BATCH_SIZE = 1000;

    protected $signature = 'form-builder:prune-bot-stats
        {--days= : Delete bot detection stat buckets older than this many days}';

    protected $description = 'Prune expired bot detection stats buckets';

    public function handle(BotStatsRecorder $recorder, ConfigRepository $config): int
    {
        $rawDays = $this->option('days');
        if ($rawDays !== null && $rawDays !== '') {
            $validatedDays = is_int($rawDays)
                ? ($rawDays >= 0 ? $rawDays : false)
                : (is_string($rawDays) ? filter_var($rawDays, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false);

            if ($validatedDays === false) {
                $this->error('The --days option must be a non-negative integer.');

                return self::FAILURE;
            }

            $days = $validatedDays;
        } else {
            $configured = $config->get('form-builder.bot_detection.telemetry.retention_days', 90);
            $days = is_numeric($configured) && (int) $configured >= 0 ? (int) $configured : 90;
        }

        $table = $recorder->table();
        $cutoff = CarbonImmutable::now('UTC')->subDays($days)->format('Y-m-d H:i:s');
        $totalDeleted = 0;

        do {
            $ids = DB::table($table)
                ->where('period_start', '<', $cutoff)
                ->orderBy('id')
                ->limit(self::BATCH_SIZE)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $deleted = DB::table($table)->whereIn('id', $ids)->delete();
            $totalDeleted += $deleted;
        } while (count($ids) === self::BATCH_SIZE);

        $this->info("Pruned {$totalDeleted} bot detection stat row(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
