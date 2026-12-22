<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Retention;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Access\OnePerEmailConstraint;
use Eidos\Forms\Events\LegalHoldPlaced;
use Eidos\Forms\Events\LegalHoldReleased;
use Eidos\Forms\Exceptions\InvalidPrivacyStateException;
use Eidos\Forms\Privacy\Dsr\SubjectNormalizer;
use Eidos\Forms\Privacy\Models\FormLegalHold;
use Eidos\Forms\Privacy\Models\FormSubjectIndex;
use Eidos\Forms\Privacy\SubjectIdentifierType;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class LegalHoldService
{
    private readonly Container $container;

    public function __construct(
        private readonly ?SubjectNormalizer $normalizer = null,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    public function place(
        LegalHoldScope $scope,
        string $reason,
        ?Authenticatable $by = null,
        ?DateTimeInterface $expiresAt = null,
        int|string|null $tenantId = null,
    ): FormLegalHold {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new InvalidArgumentException('A reason is required when placing a legal hold.');
        }

        $normalizedTenant = TenantContext::normalize($tenantId);
        if ($scope->type === LegalHoldScope::TYPE_TENANT && $normalizedTenant === null) {
            $normalizedTenant = TenantContext::normalize($scope->ref);
        }

        $subjectHashes = null;
        if ($scope->type === LegalHoldScope::TYPE_SUBJECT && $scope->subject !== null) {
            $normalizer = $this->resolveNormalizer();
            /** @var list<array{type: string, hash: string}> $resolvedHashes */
            $resolvedHashes = $normalizer->hashesForIdentity($scope->subject);
            /** @var array<string, true> $seenHashes */
            $seenHashes = [];
            foreach ($resolvedHashes as $entry) {
                $seenHashes[$entry['type'].'|'.$entry['hash']] = true;
            }

            $addHash = static function (string $type, string $hash) use (&$seenHashes, &$resolvedHashes): void {
                if ($type === '' || $hash === '') {
                    return;
                }

                $key = $type.'|'.$hash;
                if (! isset($seenHashes[$key])) {
                    $seenHashes[$key] = true;
                    $resolvedHashes[] = ['type' => $type, 'hash' => $hash];
                }
            };

            $ownerKey = $scope->subject->ownerKey();
            if ($ownerKey !== null && $ownerKey !== '') {
                $addHash('owner_key_hash', hash('sha256', $ownerKey));
            }

            $blindIndexKey = null;
            foreach ($scope->subject->identifiers() as $identifier) {
                if ($identifier['type'] === SubjectIdentifierType::Phone->value) {
                    $normalizedPhone = OnePerEmailConstraint::normalizePhone($identifier['value']);
                    if ($normalizedPhone !== '') {
                        $blindIndexKey ??= KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);
                        $addHash('sms', hash_hmac('sha256', 'sms:'.$normalizedPhone, $blindIndexKey));
                    }
                } elseif ($identifier['type'] === SubjectIdentifierType::Email->value) {
                    $normalizedEmail = OnePerEmailConstraint::normalizeEmail($identifier['value'], false);
                    if ($normalizedEmail !== '') {
                        $blindIndexKey ??= KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);
                        $addHash('guest_email', hash_hmac('sha256', 'type:guest_email:'.$normalizedEmail, $blindIndexKey));

                        $canonicalEmail = OnePerEmailConstraint::normalizeEmail($identifier['value'], true);
                        if ($canonicalEmail !== '' && $canonicalEmail !== $normalizedEmail) {
                            $addHash(
                                SubjectIdentifierType::Email->value,
                                hash_hmac('sha256', SubjectIdentifierType::Email->value.':'.$canonicalEmail, $blindIndexKey),
                            );
                        }
                    }
                }
            }

            if ($resolvedHashes === []) {
                throw new InvalidArgumentException('Subject legal hold resolved zero indexable identifiers.');
            }

            $subjectHashes = $resolvedHashes;
        }

        $hold = new FormLegalHold;
        $hold->tenant_id = $normalizedTenant;
        $hold->scope_type = $scope->type;
        $hold->scope_ref = $scope->ref;
        $hold->subject_hashes = $subjectHashes;
        $hold->reason = $trimmedReason;
        $hold->placed_by_type = $by !== null ? $by::class : null;
        $hold->placed_by_id = $by !== null ? (string) $by->getAuthIdentifier() : null;
        $hold->placed_at = CarbonImmutable::now();
        $hold->expires_at = $expiresAt !== null ? CarbonImmutable::instance($expiresAt) : null;
        $hold->save();

        $this->dispatch(new LegalHoldPlaced($hold));

        return $hold;
    }

    public function release(
        string $holdId,
        ?Authenticatable $by = null,
        ?string $note = null,
        int|string|null $tenantId = null,
        bool $scopeByTenant = false,
    ): FormLegalHold {
        $query = FormLegalHold::query()->whereKey($holdId);
        if ($scopeByTenant || $tenantId !== null) {
            $query->forTenant($tenantId);
        }

        /** @var FormLegalHold $hold */
        $hold = $query->firstOrFail();

        if ($hold->released_at !== null) {
            throw InvalidPrivacyStateException::alreadyReleased();
        }

        $hold->released_at = CarbonImmutable::now();
        $hold->released_by_type = $by !== null ? $by::class : null;
        $hold->released_by_id = $by !== null ? (string) $by->getAuthIdentifier() : null;
        $hold->release_note = $note !== null && trim($note) !== '' ? trim($note) : null;
        $hold->save();

        $this->dispatch(new LegalHoldReleased($hold));

        return $hold;
    }

    public function isHeld(Model|LegalHoldSubjectRef $target, int|string|null $tenantId = null): bool
    {
        $ref = $target instanceof LegalHoldSubjectRef
            ? $target
            : $this->refFromModel($target, $tenantId);

        return $this->matchingHolds($ref, $tenantId ?? $ref->tenantId)->isNotEmpty();
    }

    /**
     * Return all active legal holds matching the given record reference.
     *
     * Legal holds strictly override both retention and DSR erasure.
     *
     * @return Collection<int, FormLegalHold>
     */
    public function matchingHolds(
        LegalHoldSubjectRef $ref,
        int|string|null $tenantId = null,
        ?CarbonImmutable $at = null,
    ): Collection {
        return $this->matchingHoldsForChunk([$ref], $tenantId, $at)[0];
    }

    /**
     * Batch-resolve active legal holds matching each record reference in a chunk.
     *
     * Fetches active holds once for the chunk, short-circuits when none exist,
     * and runs a single bulk `form_subject_index` query only when at least one
     * active hold has `scope_type = 'subject'`. Every ref's `$subjectHashes`
     * are always honored directly even when `form_subject_index` has zero rows.
     *
     * Preserves the exact keys of `$refs`.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, LegalHoldSubjectRef>  $refs
     * @return array<TKey, Collection<int, FormLegalHold>>
     */
    public function matchingHoldsForChunk(
        array $refs,
        int|string|null $tenantId = null,
        ?CarbonImmutable $at = null,
    ): array {
        if ($refs === []) {
            return [];
        }

        $fallbackTenant = TenantContext::normalize($tenantId);
        /** @var array<TKey, Collection<int, FormLegalHold>> $results */
        $results = [];
        /** @var array<TKey, string|null> $refTenants */
        $refTenants = [];
        $hasNullTenant = false;
        /** @var array<string, true> $nonNullTenantSet */
        $nonNullTenantSet = [];

        foreach ($refs as $key => $ref) {
            /** @var Collection<int, FormLegalHold> $empty */
            $empty = new Collection;
            $results[$key] = $empty;

            $resolvedTenant = TenantContext::normalize($ref->tenantId ?? $fallbackTenant);
            $refTenants[$key] = $resolvedTenant;

            if ($resolvedTenant === null) {
                $hasNullTenant = true;
            } else {
                $nonNullTenantSet[$resolvedTenant] = true;
            }
        }

        $nonNullTenants = array_keys($nonNullTenantSet);
        $query = FormLegalHold::query()->active($at);

        if ($hasNullTenant && $nonNullTenants !== []) {
            $query->where(static function ($q) use ($nonNullTenants): void {
                $q->whereNull('tenant_id')
                    ->orWhereIn('tenant_id', $nonNullTenants)
                    ->orWhere(static function ($tenantHold) use ($nonNullTenants): void {
                        $tenantHold->where('scope_type', LegalHoldScope::TYPE_TENANT)
                            ->whereIn('scope_ref', $nonNullTenants);
                    });
            });
        } elseif ($nonNullTenants !== []) {
            $query->where(static function ($q) use ($nonNullTenants): void {
                $q->whereIn('tenant_id', $nonNullTenants)
                    ->orWhere(static function ($tenantHold) use ($nonNullTenants): void {
                        $tenantHold->where('scope_type', LegalHoldScope::TYPE_TENANT)
                            ->whereIn('scope_ref', $nonNullTenants);
                    });
            });
        } else {
            $query->whereNull('tenant_id');
        }

        /** @var Collection<int, FormLegalHold> $activeHolds */
        $activeHolds = $query->get();
        if ($activeHolds->isEmpty()) {
            return $results;
        }

        $hasSubjectHoldForNull = false;
        /** @var array<string, true> $subjectHoldTenants */
        $subjectHoldTenants = [];
        foreach ($activeHolds as $hold) {
            if ($hold->scope_type !== LegalHoldScope::TYPE_SUBJECT) {
                continue;
            }

            if ($hold->tenant_id === null) {
                $hasSubjectHoldForNull = true;
            } else {
                $subjectHoldTenants[$hold->tenant_id] = true;
            }
        }

        /** @var array<string, array<string, true>> $indexHashLookups */
        $indexHashLookups = [];

        if ($hasSubjectHoldForNull || $subjectHoldTenants !== []) {
            /** @var array<string, true> $chunkRecordIdSet */
            $chunkRecordIdSet = [];
            /** @var array<string, true> $chunkResourceSet */
            $chunkResourceSet = [];
            $queryNullTenantIndex = false;
            /** @var array<string, true> $queryNonNullTenantIndex */
            $queryNonNullTenantIndex = [];

            foreach ($refs as $key => $ref) {
                if ($ref->resource === null || $ref->recordId === null) {
                    continue;
                }

                $refTenant = $refTenants[$key];
                $needsLookup = $refTenant === null
                    ? $hasSubjectHoldForNull
                    : isset($subjectHoldTenants[$refTenant]);

                if (! $needsLookup) {
                    continue;
                }

                $chunkRecordIdSet[$ref->recordId] = true;
                $chunkResourceSet[$ref->resource] = true;

                if ($refTenant === null) {
                    $queryNullTenantIndex = true;
                } else {
                    $queryNonNullTenantIndex[$refTenant] = true;
                }
            }

            if ($chunkRecordIdSet !== []) {
                $chunkIds = array_keys($chunkRecordIdSet);
                $chunkResources = array_keys($chunkResourceSet);
                $indexNonNullTenants = array_keys($queryNonNullTenantIndex);

                foreach (array_chunk($chunkIds, 500) as $idBatch) {
                    $indexQuery = FormSubjectIndex::query()
                        ->whereIn('record_id', $idBatch)
                        ->whereIn('resource', $chunkResources);

                    if ($queryNullTenantIndex && $indexNonNullTenants !== []) {
                        $indexQuery->where(static function ($q) use ($indexNonNullTenants): void {
                            $q->whereNull('tenant_id')
                                ->orWhereIn('tenant_id', $indexNonNullTenants);
                        });
                    } elseif ($indexNonNullTenants !== []) {
                        $indexQuery->whereIn('tenant_id', $indexNonNullTenants);
                    } else {
                        $indexQuery->whereNull('tenant_id');
                    }

                    foreach ($indexQuery->get(['tenant_id', 'resource', 'record_id', 'identifier_type', 'identifier_hash']) as $row) {
                        $compositeKey = self::recordIndexKey($row->tenant_id, $row->resource, $row->record_id);
                        $indexHashLookups[$compositeKey][$row->identifier_type.'|'.$row->identifier_hash] = true;
                    }
                }
            }
        }

        foreach ($refs as $key => $ref) {
            $refTenant = $refTenants[$key];
            /** @var array<string, true> $hashLookup */
            $hashLookup = [];

            foreach ($ref->subjectHashes as $entry) {
                $hashLookup[$entry['type'].'|'.$entry['hash']] = true;
            }

            if ($ref->resource !== null && $ref->recordId !== null) {
                $compositeKey = self::recordIndexKey($refTenant, $ref->resource, $ref->recordId);
                if (isset($indexHashLookups[$compositeKey])) {
                    $hashLookup = $hashLookup + $indexHashLookups[$compositeKey];
                }
            }

            /** @var Collection<int, FormLegalHold> $matched */
            $matched = $activeHolds->filter(static function (FormLegalHold $hold) use ($ref, $refTenant, $hashLookup): bool {
                if ($hold->scope_type === LegalHoldScope::TYPE_TENANT) {
                    return $refTenant !== null && $hold->scope_ref === $refTenant;
                }

                if ($hold->tenant_id !== $refTenant) {
                    return false;
                }

                return match ($hold->scope_type) {
                    LegalHoldScope::TYPE_FORM => $ref->formKey !== null && $hold->scope_ref === $ref->formKey,
                    LegalHoldScope::TYPE_SUBMISSION => $ref->submissionId !== null && $hold->scope_ref === $ref->submissionId,
                    LegalHoldScope::TYPE_SUBJECT => self::subjectHashesIntersect($hold->subject_hashes ?? [], $hashLookup),
                    default => false,
                };
            })->values();

            $results[$key] = $matched;
        }

        return $results;
    }

    private static function recordIndexKey(?string $tenantId, string $resource, string $recordId): string
    {
        return ($tenantId ?? "\0")."\0".$resource."\0".$recordId;
    }

    /**
     * @param  list<array{type: string, hash: string}>  $holdHashes
     * @param  array<string, true>  $recordHashLookup
     */
    private static function subjectHashesIntersect(array $holdHashes, array $recordHashLookup): bool
    {
        if ($holdHashes === [] || $recordHashLookup === []) {
            return false;
        }

        foreach ($holdHashes as $entry) {
            if (isset($recordHashLookup[$entry['type'].'|'.$entry['hash']])) {
                return true;
            }
        }

        return false;
    }

    private function refFromModel(Model $model, int|string|null $tenantId): LegalHoldSubjectRef
    {
        $rawTenant = $tenantId ?? $model->getAttribute('tenant_id');
        $normalizedTenant = is_int($rawTenant) || is_string($rawTenant)
            ? TenantContext::normalize($rawTenant)
            : null;

        $formKey = $model->getAttribute('form_key');
        $key = $model->getKey();

        return new LegalHoldSubjectRef(
            tenantId: $normalizedTenant,
            formKey: is_string($formKey) && $formKey !== '' ? $formKey : null,
            submissionId: is_string($key) || is_int($key) ? (string) $key : null,
            subjectHashes: [],
            resource: $model->getTable(),
            recordId: is_string($key) || is_int($key) ? (string) $key : null,
        );
    }

    private function resolveNormalizer(): SubjectNormalizer
    {
        if ($this->normalizer !== null) {
            return $this->normalizer;
        }

        if ($this->container->bound(SubjectNormalizer::class)) {
            return $this->container->make(SubjectNormalizer::class);
        }

        return new SubjectNormalizer($this->container);
    }

    private function dispatch(object $event): void
    {
        if ($this->container->bound(Dispatcher::class)) {
            $this->container->make(Dispatcher::class)->dispatch($event);
        }
    }
}
