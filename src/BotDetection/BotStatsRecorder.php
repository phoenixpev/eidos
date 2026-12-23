<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Throwable;

final class BotStatsRecorder
{
    public const DEFAULT_TABLE = 'form_bot_detection_stats';

    public const STACK_DETECTOR = '_stack';

    private readonly Container $container;

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $buffer = [];

    private bool $terminationRegistered = false;

    public function __construct(
        ?Container $container = null,
        private readonly ?ConfigRepository $config = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    public function isEnabled(): bool
    {
        return $this->configRepository()?->get('form-builder.bot_detection.telemetry.stats', false) === true;
    }

    public function table(): string
    {
        $raw = $this->configRepository()?->get('form-builder.bot_detection.telemetry.table', self::DEFAULT_TABLE);
        if (is_string($raw) && preg_match('/^[A-Za-z0-9_]{1,64}$/', $raw) === 1) {
            return $raw;
        }

        return self::DEFAULT_TABLE;
    }

    public function record(
        BotDetectionResult $result,
        BotDetectionContext $context,
        ?CarbonImmutable $occurredAt = null,
    ): void {
        if (! $this->isEnabled()) {
            return;
        }

        $rows = $this->buildRows($result, $context, $occurredAt ?? CarbonImmutable::now('UTC'));
        if ($rows === []) {
            return;
        }

        $table = $this->table();
        $this->bufferRows($table, $rows);

        if ($this->container instanceof Application) {
            if (! $this->terminationRegistered) {
                $this->terminationRegistered = true;
                $this->container->terminating(function (): void {
                    $this->flushBuffer();
                });
            }

            return;
        }

        $this->flushBuffer();
    }

    public function flushNow(
        BotDetectionResult $result,
        BotDetectionContext $context,
        ?CarbonImmutable $occurredAt = null,
    ): void {
        if (! $this->isEnabled()) {
            return;
        }

        $rows = $this->buildRows($result, $context, $occurredAt ?? CarbonImmutable::now('UTC'));
        if ($rows === []) {
            return;
        }

        $this->upsertRows($this->table(), $this->coalesceRows($rows));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildRows(
        BotDetectionResult $result,
        BotDetectionContext $context,
        CarbonImmutable $occurredAt,
    ): array {
        $periodStart = $occurredAt->utc()->startOfHour()->format('Y-m-d H:00:00');
        $nowTimestamp = $occurredAt->utc()->format('Y-m-d H:i:s');
        $tenantId = $this->safeTenantId($context->tenantId);
        $formKey = mb_substr($context->formKey, 0, 191, 'UTF-8');
        $endpoint = mb_substr($result->endpoint, 0, 32, 'UTF-8');
        $observed = $result->observed;
        $rows = [];

        foreach ($result->verdicts as $verdict) {
            $decision = match ($verdict->outcome) {
                BotOutcome::Pass => 'allow',
                BotOutcome::Challenge => 'challenge',
                BotOutcome::Fail => 'block',
                BotOutcome::Skipped => 'skipped',
                BotOutcome::Error => $result->degraded ? 'degraded' : 'block',
            };

            $expectedAction = $context->expectedAction !== null && $context->expectedAction !== ''
                ? mb_substr($context->expectedAction, 0, 100, 'UTF-8')
                : null;
            $action = $expectedAction;
            if (
                $expectedAction !== null
                && $verdict->action !== null
                && $verdict->action !== ''
                && $verdict->action !== $context->expectedAction
            ) {
                $action = '_mismatch';
            }
            $primaryReason = $verdict->primaryReason();
            $reason = $primaryReason !== null
                ? mb_substr($primaryReason, 0, 64, 'UTF-8')
                : null;
            $scoreBucket = $this->scoreBucket($verdict->score);
            $detector = mb_substr($verdict->detector, 0, 64, 'UTF-8');
            $driver = mb_substr($verdict->driver, 0, 32, 'UTF-8');

            $rows[] = [
                'tenant_id' => $tenantId,
                'bucket_key' => $this->bucketKey($tenantId, $formKey, $detector, $action, $endpoint, $decision, $observed, $scoreBucket, $reason, $periodStart),
                'form_key' => $formKey,
                'detector' => $detector,
                'driver' => $driver,
                'action' => $action,
                'endpoint' => $endpoint,
                'decision' => $decision,
                'observed' => $observed,
                'score_bucket' => $scoreBucket,
                'reason' => $reason,
                'period_start' => $periodStart,
                'count' => 1,
                'created_at' => $nowTimestamp,
                'updated_at' => $nowTimestamp,
            ];
        }

        $stackDecision = $result->skipped
            ? 'skipped'
            : ($result->degraded && $result->allowed() && ! $observed
                ? 'degraded'
                : $result->effectiveRecordedDecision()->value);
        $stackAction = $context->expectedAction !== null ? mb_substr($context->expectedAction, 0, 100, 'UTF-8') : null;
        $primaryStackReason = $result->primaryReason();
        $stackReason = $primaryStackReason !== null ? mb_substr($primaryStackReason, 0, 64, 'UTF-8') : null;
        $stackScoreBucket = $this->scoreBucket($result->summaryScore());

        $rows[] = [
            'tenant_id' => $tenantId,
            'bucket_key' => $this->bucketKey($tenantId, $formKey, self::STACK_DETECTOR, $stackAction, $endpoint, $stackDecision, $observed, $stackScoreBucket, $stackReason, $periodStart),
            'form_key' => $formKey,
            'detector' => self::STACK_DETECTOR,
            'driver' => self::STACK_DETECTOR,
            'action' => $stackAction,
            'endpoint' => $endpoint,
            'decision' => $stackDecision,
            'observed' => $observed,
            'score_bucket' => $stackScoreBucket,
            'reason' => $stackReason,
            'period_start' => $periodStart,
            'count' => 1,
            'created_at' => $nowTimestamp,
            'updated_at' => $nowTimestamp,
        ];

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function bufferRows(string $table, array $rows): void
    {
        $bucketed = $this->buffer[$table] ?? [];

        foreach ($rows as $row) {
            $bucketKey = $row['bucket_key'] ?? null;
            if (! is_string($bucketKey)) {
                continue;
            }

            if (isset($bucketed[$bucketKey])) {
                $existingCount = is_int($bucketed[$bucketKey]['count'] ?? null) ? $bucketed[$bucketKey]['count'] : 0;
                $incomingCount = is_int($row['count'] ?? null) ? $row['count'] : 1;
                $bucketed[$bucketKey]['count'] = $existingCount + $incomingCount;
            } else {
                $bucketed[$bucketKey] = $row;
            }
        }

        $this->buffer[$table] = $bucketed;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function coalesceRows(array $rows): array
    {
        /** @var array<string, array<string, mixed>> $bucketed */
        $bucketed = [];

        foreach ($rows as $row) {
            $bucketKey = $row['bucket_key'] ?? null;
            if (! is_string($bucketKey)) {
                continue;
            }

            if (isset($bucketed[$bucketKey])) {
                $existingCount = is_int($bucketed[$bucketKey]['count'] ?? null) ? $bucketed[$bucketKey]['count'] : 0;
                $incomingCount = is_int($row['count'] ?? null) ? $row['count'] : 1;
                $bucketed[$bucketKey]['count'] = $existingCount + $incomingCount;
            } else {
                $bucketed[$bucketKey] = $row;
            }
        }

        return array_values($bucketed);
    }

    private function flushBuffer(): void
    {
        $pending = $this->buffer;
        $this->buffer = [];
        $this->terminationRegistered = false;

        foreach ($pending as $table => $bucketedRows) {
            if ($bucketedRows !== []) {
                $this->upsertRows($table, array_values($bucketedRows));
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function upsertRows(string $table, array $rows): void
    {
        if ($rows === [] || ! $this->container->bound('db')) {
            return;
        }

        $nowTimestamp = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');

        try {
            $connection = DB::connection();
            $grammar = $connection->getQueryGrammar();
            $wrappedTable = $grammar->wrapTable($table);
            $wrappedCount = $grammar->wrap('count');
            $driver = $connection->getDriverName();

            $incrementExpr = match ($driver) {
                'mysql', 'mariadb' => "{$wrappedTable}.{$wrappedCount} + VALUES({$wrappedCount})",
                default => "{$wrappedTable}.{$wrappedCount} + excluded.{$wrappedCount}",
            };

            $connection->table($table)->upsert(
                $rows,
                ['bucket_key'],
                [
                    'count' => DB::raw($incrementExpr),
                    'updated_at' => $nowTimestamp,
                ],
            );
        } catch (Throwable $exception) {
            $this->reportException($exception);
        }
    }

    private function bucketKey(
        ?string $tenantId,
        string $formKey,
        string $detector,
        ?string $action,
        string $endpoint,
        string $decision,
        bool $observed,
        ?int $scoreBucket,
        ?string $reason,
        string $periodStart,
    ): string {
        return hash('sha256', implode('|', [
            $tenantId ?? '',
            $formKey,
            $detector,
            $action ?? '',
            $endpoint,
            $decision,
            $observed ? '1' : '0',
            $scoreBucket === null ? '' : (string) $scoreBucket,
            $reason ?? '',
            $periodStart,
        ]));
    }

    private function scoreBucket(?float $score): ?int
    {
        if ($score === null || ! is_finite($score)) {
            return null;
        }

        $clamped = max(0.0, min(1.0, $score));

        return min(9, max(0, (int) floor($clamped * 10)));
    }

    private function safeTenantId(int|string|null $tenantId): ?string
    {
        try {
            $normalized = TenantContext::normalize($tenantId);
        } catch (Throwable) {
            return null;
        }

        return $normalized !== null ? mb_substr($normalized, 0, 64, 'UTF-8') : null;
    }

    private function configRepository(): ?ConfigRepository
    {
        if ($this->config !== null) {
            return $this->config;
        }

        if (! $this->container->bound('config')) {
            return null;
        }

        return $this->container->make('config');
    }

    private function reportException(Throwable $exception): void
    {
        try {
            if ($this->container->bound(ExceptionHandler::class)) {
                $this->container->make(ExceptionHandler::class)->report($exception);
            }
        } catch (Throwable) {
            // Stats write failures must never break the response cycle.
        }
    }
}
