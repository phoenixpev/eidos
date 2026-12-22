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

        if ($this->container instanceof Application) {
            $this->container->terminating(function () use ($table, $rows): void {
                $this->upsertRows($table, $rows);
            });

            return;
        }

        $this->upsertRows($table, $rows);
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

        $this->upsertRows($this->table(), $rows);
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

            $action = $verdict->action !== null
                ? mb_substr($verdict->action, 0, 100, 'UTF-8')
                : ($context->expectedAction !== null ? mb_substr($context->expectedAction, 0, 100, 'UTF-8') : null);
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
    private function upsertRows(string $table, array $rows): void
    {
        if (! $this->container->bound('db')) {
            return;
        }

        $nowTimestamp = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');

        foreach ($rows as $row) {
            try {
                DB::table($table)->upsert(
                    [$row],
                    ['bucket_key'],
                    [
                        'count' => DB::raw("{$table}.count + 1"),
                        'updated_at' => $nowTimestamp,
                    ],
                );
            } catch (Throwable $exception) {
                $this->reportException($exception);
            }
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
