<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\IdempotencyStoreContract;
use Eidos\Forms\Destinations\Models\FormIdempotencyRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;

final class DatabaseIdempotencyStore implements IdempotencyStoreContract
{
    public function __construct(
        private readonly int $retentionHours = 192,
        private readonly int $lockSeconds = 60,
    ) {}

    public function claim(IdempotencyKey $key, string $fingerprint): IdempotencyClaim
    {
        $now = CarbonImmutable::now('UTC');
        $expiresAt = $now->addHours(max(1, $this->retentionHours));
        $lockedUntil = $now->addSeconds(max(1, $this->lockSeconds));

        try {
            FormIdempotencyRecord::query()->create([
                'scope_hash' => $key->scopeHash,
                'tenant_id' => $key->tenantId,
                'form_key' => $key->formKey,
                'idempotency_key' => $key->key,
                'token_id' => $key->tokenId,
                'owner_key' => $key->ownerKey,
                'fingerprint' => $fingerprint,
                'status' => 'processing',
                'source' => $key->source,
                'client_item_id' => $key->clientItemId,
                'client_captured_at' => $key->clientCapturedAt,
                'locked_until' => $lockedUntil,
                'expires_at' => $expiresAt,
            ]);

            return IdempotencyClaim::claimed();
        } catch (UniqueConstraintViolationException) {
            return $this->resolveExistingClaim($key, $fingerprint, $now, $lockedUntil, $expiresAt);
        } catch (QueryException $exception) {
            if ($this->isUniqueConstraintError($exception)) {
                return $this->resolveExistingClaim($key, $fingerprint, $now, $lockedUntil, $expiresAt);
            }

            throw $exception;
        }
    }

    public function complete(IdempotencyKey $key, StoredResponse $response, ?string $submissionId = null): void
    {
        $resolvedSubmissionId = $submissionId ?? $response->submissionId;

        /** @var FormIdempotencyRecord|null $record */
        $record = FormIdempotencyRecord::query()
            ->where('scope_hash', $key->scopeHash)
            ->first();

        if ($record === null) {
            return;
        }

        $record->fill([
            'status' => 'completed',
            'response_status' => $response->status,
            'response_body' => $response->body,
            'submission_id' => $resolvedSubmissionId,
            'locked_until' => null,
        ]);
        $record->save();
    }

    public function release(IdempotencyKey $key): void
    {
        FormIdempotencyRecord::query()
            ->where('scope_hash', $key->scopeHash)
            ->where('status', '!=', 'completed')
            ->delete();
    }

    public function pruneExpired(?CarbonImmutable $now = null): int
    {
        $cutoff = $now ?? CarbonImmutable::now('UTC');

        return (int) FormIdempotencyRecord::query()
            ->where('expires_at', '<=', $cutoff)
            ->delete();
    }

    private function resolveExistingClaim(
        IdempotencyKey $key,
        string $fingerprint,
        CarbonImmutable $now,
        CarbonImmutable $lockedUntil,
        CarbonImmutable $expiresAt,
    ): IdempotencyClaim {
        /** @var FormIdempotencyRecord|null $existing */
        $existing = FormIdempotencyRecord::query()
            ->where('scope_hash', $key->scopeHash)
            ->first();

        if ($existing === null) {
            return IdempotencyClaim::inProgress();
        }

        if (! hash_equals($existing->fingerprint, $fingerprint)) {
            return IdempotencyClaim::mismatch();
        }

        if ($existing->status === 'completed') {
            $body = $existing->response_body;

            return IdempotencyClaim::completed(
                new StoredResponse(
                    status: $existing->response_status ?? 200,
                    body: is_array($body) ? $body : [],
                    submissionId: $existing->submission_id,
                ),
                $existing->submission_id,
            );
        }

        // Crash recovery: re-claim stale processing locks atomically when locked_until has expired.
        if ($existing->status === 'failed' || ($existing->locked_until !== null && $existing->locked_until->lessThanOrEqualTo($now))) {
            $updated = FormIdempotencyRecord::query()
                ->where('id', $existing->id)
                ->where('fingerprint', $fingerprint)
                ->where(static function (Builder $query) use ($now): void {
                    $query->where('status', 'failed')
                        ->orWhere(static function (Builder $inner) use ($now): void {
                            $inner->where('status', 'processing')
                                ->where('locked_until', '<=', $now);
                        });
                })
                ->update([
                    'status' => 'processing',
                    'locked_until' => $lockedUntil,
                    'expires_at' => $expiresAt,
                    'updated_at' => $now,
                ]);

            if ($updated === 1) {
                return IdempotencyClaim::claimed();
            }
        }

        return IdempotencyClaim::inProgress();
    }

    private function isUniqueConstraintError(QueryException $exception): bool
    {
        $sqlState = $exception->errorInfo[0] ?? null;
        $driverCode = $exception->errorInfo[1] ?? null;

        if ($sqlState === '23000' || $sqlState === '23505') {
            return true;
        }

        return in_array($driverCode, [19, 1062], true);
    }
}
