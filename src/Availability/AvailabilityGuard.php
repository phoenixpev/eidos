<?php

declare(strict_types=1);

namespace Eidos\Forms\Availability;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Eidos\Forms\Exceptions\FormClosedException;
use Eidos\Forms\Exceptions\QuotaExceededException;
use Eidos\Forms\Forms\Config\AvailabilityConfig;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class AvailabilityGuard
{
    private const MAX_FORM_KEY_LENGTH = 120;

    private const MAX_ACTOR_KEY_LENGTH = 160;

    private readonly string $table;

    /** @var (Closure(): DateTimeInterface)|null */
    private readonly ?Closure $clock;

    /**
     * @param  (callable(): DateTimeInterface)|null  $clock
     */
    public function __construct(
        private readonly ?ConnectionResolverInterface $db = null,
        string $table = 'form_quota_counters',
        ?callable $clock = null,
    ) {
        $this->table = $table !== '' ? $table : 'form_quota_counters';
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : null;
    }

    /**
     * Evaluate availability without mutating database state (safe for GET/schema loads).
     */
    public function evaluate(
        string $formKey,
        AvailabilityConfig $config,
        int|string|null $tenantId = null,
        ?string $actorKey = null,
        ?string $connectionName = null,
    ): AvailabilityState {
        return $this->evaluateAt(
            formKey: $formKey,
            config: $config,
            tenantId: $tenantId,
            actorKey: $actorKey,
            now: $this->now(),
            requireActor: false,
            connectionName: $connectionName,
        );
    }

    /**
     * Assert that a form is currently open and within quota, throwing on closed or exhausted state.
     *
     * @throws FormClosedException
     * @throws QuotaExceededException
     */
    public function assertOpen(
        string $formKey,
        AvailabilityConfig $config,
        int|string|null $tenantId = null,
        ?string $actorKey = null,
        ?string $connectionName = null,
    ): AvailabilityState {
        $state = $this->evaluateAt(
            formKey: $formKey,
            config: $config,
            tenantId: $tenantId,
            actorKey: $actorKey,
            now: $this->now(),
            requireActor: true,
            connectionName: $connectionName,
        );

        if ($state->open) {
            return $state;
        }

        if ($state->status === AvailabilityState::STATUS_QUOTA_REACHED) {
            throw new QuotaExceededException($state);
        }

        throw new FormClosedException($state);
    }

    /**
     * Atomically reserve one submission slot using an UPDATE-first conditional SQL increment.
     *
     * Falls back to a locking read and SAVEPOINT-wrapped insertOrIgnore only on cold counter rows
     * to avoid InnoDB S-to-X deadlocks and PostgreSQL savepoint/dead-tuple overhead on hot paths.
     * Participates in any active outer transaction so subsequent rollbacks revert the counter.
     *
     * @throws FormClosedException
     * @throws QuotaExceededException
     */
    public function reserveSlot(
        string $formKey,
        AvailabilityConfig $config,
        int|string|null $tenantId = null,
        ?string $actorKey = null,
        ?string $connectionName = null,
    ): AvailabilityState {
        $now = $this->now();
        $windowState = $this->evaluateWindow($config, $now);
        if ($windowState !== null) {
            throw new FormClosedException($windowState);
        }

        $maxSubmissions = $config->maxSubmissions;
        if ($maxSubmissions === null) {
            return $this->buildState(
                open: true,
                status: AvailabilityState::STATUS_OPEN,
                config: $config,
            );
        }

        if ($maxSubmissions === 0) {
            throw new QuotaExceededException($this->buildState(
                open: false,
                status: AvailabilityState::STATUS_QUOTA_REACHED,
                config: $config,
                remaining: 0,
            ));
        }

        $normalizedFormKey = $this->validateFormKey($formKey);
        $scope = $this->resolveScope($normalizedFormKey, $config->quotaScope, $tenantId, $actorKey);

        $connection = $this->connection($connectionName);
        $nowString = $now->format('Y-m-d H:i:s');

        $hotState = $this->incrementAndBuildState($connection, $scope['hash'], $config, $maxSubmissions, $nowString);
        if ($hotState !== null) {
            return $hotState;
        }

        // Non-locking read avoids MySQL REPEATABLE READ gap-lock collisions on brand-new scope_hash rows.
        $existingCount = $this->readSubmissionCount($connection, $scope['hash']);
        if ($existingCount !== null) {
            if ($existingCount >= $maxSubmissions) {
                throw new QuotaExceededException($this->buildState(
                    open: false,
                    status: AvailabilityState::STATUS_QUOTA_REACHED,
                    config: $config,
                    remaining: 0,
                ));
            }

            return $this->retryConditionalIncrementOrFail(
                connection: $connection,
                scopeHash: $scope['hash'],
                normalizedFormKey: $normalizedFormKey,
                config: $config,
                maxSubmissions: $maxSubmissions,
                nowString: $nowString,
            );
        }

        $row = [
            'id' => Str::orderedUuid()->toString(),
            'scope_hash' => $scope['hash'],
            'tenant_id' => $scope['tenant_id'],
            'form_key' => $normalizedFormKey,
            'quota_scope' => $config->quotaScope,
            'actor_key' => $scope['actor_key'],
            'submission_count' => 1,
            'max_submissions' => $maxSubmissions,
            'created_at' => $nowString,
            'updated_at' => $nowString,
        ];

        $inserted = 0;
        try {
            // Nested transaction emits a SAVEPOINT on PostgreSQL so a duplicate-key error cannot abort the outer transaction (SQLSTATE 25P02).
            $inserted = $connection->transaction(function () use ($connection, $row): int {
                return $connection->table($this->table)->insertOrIgnore([$row]);
            });
        } catch (QueryException $exception) {
            if (! $this->isUniqueConstraintViolation($exception)) {
                throw $exception;
            }
            $inserted = 0;
        }

        if ($inserted > 0) {
            return $this->buildState(
                open: true,
                status: AvailabilityState::STATUS_OPEN,
                config: $config,
                remaining: max(0, $maxSubmissions - 1),
            );
        }

        // Concurrent insert won the cold-row race; retry the conditional UPDATE once.
        return $this->retryConditionalIncrementOrFail(
            connection: $connection,
            scopeHash: $scope['hash'],
            normalizedFormKey: $normalizedFormKey,
            config: $config,
            maxSubmissions: $maxSubmissions,
            nowString: $nowString,
        );
    }

    private function incrementAndBuildState(
        ConnectionInterface $connection,
        string $scopeHash,
        AvailabilityConfig $config,
        int $maxSubmissions,
        string $nowString,
    ): ?AvailabilityState {
        $updated = $connection->table($this->table)
            ->where('scope_hash', $scopeHash)
            ->where('submission_count', '<', $maxSubmissions)
            ->update([
                'submission_count' => $connection->raw('submission_count + 1'),
                'max_submissions' => $maxSubmissions,
                'updated_at' => $nowString,
            ]);

        if ($updated === 0) {
            return null;
        }

        $currentCount = $this->readSubmissionCount($connection, $scopeHash);
        $remaining = max(0, $maxSubmissions - ($currentCount ?? $maxSubmissions));

        return $this->buildState(
            open: true,
            status: AvailabilityState::STATUS_OPEN,
            config: $config,
            remaining: $remaining,
        );
    }

    private function retryConditionalIncrementOrFail(
        ConnectionInterface $connection,
        string $scopeHash,
        string $normalizedFormKey,
        AvailabilityConfig $config,
        int $maxSubmissions,
        string $nowString,
    ): AvailabilityState {
        $retriedState = $this->incrementAndBuildState($connection, $scopeHash, $config, $maxSubmissions, $nowString);
        if ($retriedState !== null) {
            return $retriedState;
        }

        $afterRaceCount = $this->readSubmissionCount($connection, $scopeHash, lockForUpdate: true);
        if ($afterRaceCount === null) {
            throw new RuntimeException(
                "Failed to initialize quota counter row in [{$this->table}] for form [{$normalizedFormKey}].",
            );
        }

        throw new QuotaExceededException($this->buildState(
            open: false,
            status: AvailabilityState::STATUS_QUOTA_REACHED,
            config: $config,
            remaining: 0,
        ));
    }

    private function evaluateAt(
        string $formKey,
        AvailabilityConfig $config,
        int|string|null $tenantId,
        ?string $actorKey,
        DateTimeImmutable $now,
        bool $requireActor,
        ?string $connectionName = null,
    ): AvailabilityState {
        $windowState = $this->evaluateWindow($config, $now);
        if ($windowState !== null) {
            return $windowState;
        }

        $maxSubmissions = $config->maxSubmissions;
        if ($maxSubmissions === null) {
            return $this->buildState(
                open: true,
                status: AvailabilityState::STATUS_OPEN,
                config: $config,
            );
        }

        if ($maxSubmissions === 0) {
            return $this->buildState(
                open: false,
                status: AvailabilityState::STATUS_QUOTA_REACHED,
                config: $config,
                remaining: 0,
            );
        }

        $normalizedFormKey = $this->validateFormKey($formKey);

        if (! $requireActor
            && $config->quotaScope === AvailabilityConfig::SCOPE_PER_USER
            && $this->normalizeActorKey($actorKey) === null
        ) {
            return $this->buildState(
                open: true,
                status: AvailabilityState::STATUS_OPEN,
                config: $config,
            );
        }

        $scope = $this->resolveScope($normalizedFormKey, $config->quotaScope, $tenantId, $actorKey);

        $count = $this->readSubmissionCount($this->connection($connectionName), $scope['hash']) ?? 0;
        $remaining = max(0, $maxSubmissions - $count);

        if ($remaining <= 0) {
            return $this->buildState(
                open: false,
                status: AvailabilityState::STATUS_QUOTA_REACHED,
                config: $config,
                remaining: 0,
            );
        }

        return $this->buildState(
            open: true,
            status: AvailabilityState::STATUS_OPEN,
            config: $config,
            remaining: $remaining,
        );
    }

    private function evaluateWindow(AvailabilityConfig $config, DateTimeImmutable $now): ?AvailabilityState
    {
        if ($config->opensAt !== null && $now < $config->opensAt) {
            return $this->buildState(
                open: false,
                status: AvailabilityState::STATUS_NOT_YET_OPEN,
                config: $config,
            );
        }

        if ($config->closesAt !== null && $now > $config->closesAt) {
            return $this->buildState(
                open: false,
                status: AvailabilityState::STATUS_CLOSED,
                config: $config,
            );
        }

        return null;
    }

    private function buildState(
        bool $open,
        string $status,
        AvailabilityConfig $config,
        ?int $remaining = null,
    ): AvailabilityState {
        return new AvailabilityState(
            open: $open,
            status: $status,
            opensAt: $config->opensAt?->format(DateTimeInterface::ATOM),
            closesAt: $config->closesAt?->format(DateTimeInterface::ATOM),
            remaining: $remaining,
            closedView: $open ? null : $config->closedView(),
        );
    }

    /**
     * @return array{hash: string, tenant_id: string|null, actor_key: string|null}
     */
    private function resolveScope(
        string $formKey,
        string $quotaScope,
        int|string|null $tenantId,
        ?string $actorKey,
    ): array {
        $normalizedTenantId = TenantContext::normalize($tenantId);

        if ($quotaScope === AvailabilityConfig::SCOPE_PER_USER) {
            $normalizedActorKey = $this->normalizeActorKey($actorKey);
            if ($normalizedActorKey === null) {
                throw new InvalidArgumentException('A non-empty actorKey is required for per_user quota enforcement.');
            }

            return [
                'hash' => ScopeHash::make($normalizedTenantId, $formKey, 'quota:'.AvailabilityConfig::SCOPE_PER_USER, $normalizedActorKey),
                'tenant_id' => $normalizedTenantId,
                'actor_key' => $normalizedActorKey,
            ];
        }

        if ($quotaScope === AvailabilityConfig::SCOPE_PER_TENANT) {
            return [
                'hash' => ScopeHash::make($normalizedTenantId, $formKey, 'quota:'.AvailabilityConfig::SCOPE_PER_TENANT, null),
                'tenant_id' => $normalizedTenantId,
                'actor_key' => null,
            ];
        }

        return [
            'hash' => ScopeHash::make(null, $formKey, 'quota:'.AvailabilityConfig::SCOPE_GLOBAL, null),
            'tenant_id' => null,
            'actor_key' => null,
        ];
    }

    private function readSubmissionCount(
        ConnectionInterface $connection,
        string $scopeHash,
        bool $lockForUpdate = false,
    ): ?int {
        $query = $connection->table($this->table)
            ->where('scope_hash', $scopeHash);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $raw = $query->value('submission_count');
        if ($raw === null) {
            return null;
        }

        if (is_int($raw)) {
            return max(0, $raw);
        }

        if (is_numeric($raw)) {
            return max(0, (int) $raw);
        }

        return null;
    }

    private function connection(?string $connectionName = null): ConnectionInterface
    {
        if ($this->db === null) {
            throw new RuntimeException('A database connection resolver is required to evaluate or reserve submission quotas.');
        }

        return $this->db->connection($connectionName);
    }

    private function now(): DateTimeImmutable
    {
        if ($this->clock !== null) {
            $instant = ($this->clock)();

            return DateTimeImmutable::createFromInterface($instant)->setTimezone(new DateTimeZone('UTC'));
        }

        return CarbonImmutable::now('UTC');
    }

    private function validateFormKey(string $formKey): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $formKey) === 1) {
            throw new InvalidArgumentException('Form key contains invalid control characters.');
        }

        $trimmed = trim($formKey);
        if ($trimmed === '' || strlen($trimmed) > self::MAX_FORM_KEY_LENGTH) {
            throw new InvalidArgumentException('Form key must be between 1 and '.self::MAX_FORM_KEY_LENGTH.' characters.');
        }

        return $trimmed;
    }

    private function normalizeActorKey(?string $actorKey): ?string
    {
        if ($actorKey === null) {
            return null;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $actorKey) === 1) {
            throw new InvalidArgumentException('Quota actorKey contains invalid control characters.');
        }

        $trimmed = trim($actorKey);
        if ($trimmed === '') {
            return null;
        }

        if (strlen($trimmed) > self::MAX_ACTOR_KEY_LENGTH) {
            throw new InvalidArgumentException('Quota actorKey must not exceed '.self::MAX_ACTOR_KEY_LENGTH.' characters.');
        }

        return $trimmed;
    }

    private function isUniqueConstraintViolation(QueryException $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }

        $sqlState = (string) $exception->getCode();

        return in_array($sqlState, ['23000', '23505'], true);
    }
}
