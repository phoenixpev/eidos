<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\BotDetection\BotStatsRecorder;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class BotStatsCommand extends Command
{
    /** @var list<int> */
    private const ESSENTIALS_BUCKETS = [1, 3, 7, 9];

    protected $signature = 'form-builder:bot-stats
        {form? : Filter stats to a specific form key}
        {--since=7d : Time window such as 24h or 7d}
        {--detector= : Filter by detector name}
        {--action= : Filter by provider action}
        {--tenant= : Filter by tenant ID}
        {--json : Output machine-readable JSON}';

    protected $description = 'Inspect aggregated bot detection score histograms, decisions, and top reasons';

    public function handle(BotStatsRecorder $recorder): int
    {
        $asJson = (bool) $this->option('json');
        $rawSince = $this->option('since');
        $since = $this->parseSince(is_string($rawSince) ? $rawSince : '7d');
        if ($since === null) {
            return $this->failWithMessage(
                'The --since option must be a positive duration using h (hours) or d (days), e.g. 24h or 7d.',
                $asJson,
            );
        }

        $table = $recorder->table();
        $formArg = $this->argument('form');
        $formKey = is_string($formArg) && trim($formArg) !== '' ? trim($formArg) : null;
        $detectorOpt = $this->option('detector');
        $detector = is_string($detectorOpt) && trim($detectorOpt) !== '' ? trim($detectorOpt) : null;
        $actionOpt = $this->option('action');
        $action = is_string($actionOpt) && trim($actionOpt) !== '' ? trim($actionOpt) : null;
        $tenantOpt = $this->option('tenant');
        $tenantId = is_string($tenantOpt) && trim($tenantOpt) !== '' ? trim($tenantOpt) : null;
        if ($tenantId !== null) {
            try {
                $tenantId = TenantContext::normalize($tenantId);
            } catch (InvalidTenantContextException $exception) {
                return $this->failWithMessage($exception->getMessage(), $asJson);
            }
        }

        $connection = DB::connection();
        $wrappedCount = $connection->getQueryGrammar()->wrap('count');
        $baseQuery = $connection->table($table)
            ->where('period_start', '>=', $since->utc()->format('Y-m-d H:i:s'));

        if ($formKey !== null) {
            $baseQuery->where('form_key', $formKey);
        }

        if ($detector !== null) {
            $baseQuery->where('detector', $detector);
        } else {
            $baseQuery->where('detector', BotStatsRecorder::STACK_DETECTOR);
        }

        if ($action !== null) {
            $baseQuery->where('action', $action);
        }

        if ($tenantId !== null) {
            $baseQuery->where('tenant_id', $tenantId);
        }

        $rows = $baseQuery
            ->select(['decision', 'score_bucket', 'reason'])
            ->selectRaw("SUM({$wrappedCount}) as total")
            ->groupBy(['decision', 'score_bucket', 'reason'])
            ->get();

        /** @var array<int, int> $histogram */
        $histogram = array_fill(0, 10, 0);
        /** @var array<string, int> $decisions */
        $decisions = [];
        /** @var array<string, int> $reasons */
        $reasons = [];

        foreach ($rows as $row) {
            $count = is_numeric($row->total ?? null) ? (int) $row->total : 0;
            $decision = is_string($row->decision ?? null) ? $row->decision : 'unknown';
            $decisions[$decision] = ($decisions[$decision] ?? 0) + $count;

            $bucket = $row->score_bucket ?? null;
            if (is_numeric($bucket)) {
                $bucketIndex = max(0, min(9, (int) $bucket));
                $histogram[$bucketIndex] += $count;
            }

            $reason = $row->reason ?? null;
            if (is_string($reason) && $reason !== '') {
                $reasons[$reason] = ($reasons[$reason] ?? 0) + $count;
            }
        }

        arsort($decisions);
        arsort($reasons);
        $topReasons = array_slice($reasons, 0, 10, true);

        $populatedBuckets = [];
        foreach ($histogram as $bucket => $count) {
            if ($count > 0) {
                $populatedBuckets[] = $bucket;
            }
        }

        $looksLikeEssentials = $populatedBuckets !== []
            && array_diff($populatedBuckets, self::ESSENTIALS_BUCKETS) === [];

        $payload = [
            'table' => $table,
            'since' => $since->toIso8601String(),
            'form' => $formKey,
            'detector' => $detector ?? BotStatsRecorder::STACK_DETECTOR,
            'action' => $action,
            'tenant' => $tenantId,
            'decisions' => $decisions,
            'histogram' => $histogram,
            'top_reasons' => $topReasons,
            'essentials_tier_note' => $looksLikeEssentials,
        ];

        if ($asJson) {
            $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            $this->line(is_string($encoded) ? $encoded : '{}');

            return self::SUCCESS;
        }

        $this->info('Bot detection stats since '.$since->toIso8601String());
        $this->line('Decisions:');
        if ($decisions === []) {
            $this->line('  (no records)');
        } else {
            foreach ($decisions as $decision => $count) {
                $this->line("  {$decision}: {$count}");
            }
        }

        $this->line('Score histogram (0.0-0.9):');
        foreach ($histogram as $bucket => $count) {
            $this->line(sprintf('  0.%d: %d', $bucket, $count));
        }

        $this->line('Top reasons:');
        if ($topReasons === []) {
            $this->line('  (none)');
        } else {
            foreach ($topReasons as $reason => $count) {
                $this->line("  {$reason}: {$count}");
            }
        }

        if ($looksLikeEssentials) {
            $this->warn('Only score buckets 0.1/0.3/0.7/0.9 are populated — this matches the reCAPTCHA Essentials tier four-level scoring model.');
        }

        return self::SUCCESS;
    }

    private function failWithMessage(string $message, bool $asJson): int
    {
        if ($asJson) {
            $encoded = json_encode(['error' => $message], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            $this->line(is_string($encoded) ? $encoded : '{"error":"Invalid arguments."}');
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }

    private function parseSince(string $raw): ?CarbonImmutable
    {
        if (preg_match('/^([1-9][0-9]*)([hd])\z/i', trim($raw), $matches) !== 1) {
            return null;
        }

        $amount = (int) $matches[1];
        $unit = strtolower($matches[2]);
        $now = CarbonImmutable::now('UTC');

        return $unit === 'h' ? $now->subHours($amount) : $now->subDays($amount);
    }
}
