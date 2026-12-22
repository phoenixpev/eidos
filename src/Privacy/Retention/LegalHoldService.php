<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Retention;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Events\LegalHoldPlaced;
use Eidos\Forms\Events\LegalHoldReleased;
use Eidos\Forms\Exceptions\InvalidPrivacyStateException;
use Eidos\Forms\Privacy\Dsr\SubjectNormalizer;
use Eidos\Forms\Privacy\Models\FormLegalHold;
use Eidos\Forms\Privacy\Models\FormSubjectIndex;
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
            $subjectHashes = $this->resolveNormalizer()->hashesForIdentity($scope->subject);
            if ($subjectHashes === []) {
                throw new InvalidArgumentException('Subject legal hold resolved zero indexable identifiers.');
            }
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
        $normalizedTenant = TenantContext::normalize($tenantId ?? $ref->tenantId);
        $query = FormLegalHold::query()->active($at);

        if ($normalizedTenant !== null) {
            $query->where(static function ($q) use ($normalizedTenant): void {
                $q->where('tenant_id', $normalizedTenant)
                    ->orWhere(static function ($tenantHold) use ($normalizedTenant): void {
                        $tenantHold->where('scope_type', LegalHoldScope::TYPE_TENANT)
                            ->where('scope_ref', $normalizedTenant);
                    });
            });
        } else {
            $query->whereNull('tenant_id');
        }

        /** @var Collection<int, FormLegalHold> $activeHolds */
        $activeHolds = $query->get();
        if ($activeHolds->isEmpty()) {
            return $activeHolds;
        }

        $subjectHashes = $ref->subjectHashes;
        if ($subjectHashes === [] && $ref->resource !== null && $ref->recordId !== null) {
            $indexQuery = FormSubjectIndex::query()
                ->where('resource', $ref->resource)
                ->where('record_id', $ref->recordId);

            if ($normalizedTenant !== null) {
                $indexQuery->where('tenant_id', $normalizedTenant);
            } else {
                $indexQuery->whereNull('tenant_id');
            }

            /** @var list<array{type: string, hash: string}> $loadedHashes */
            $loadedHashes = $indexQuery->get(['identifier_type', 'identifier_hash'])
                ->map(static fn (FormSubjectIndex $row): array => [
                    'type' => $row->identifier_type,
                    'hash' => $row->identifier_hash,
                ])
                ->values()
                ->all();

            $subjectHashes = $loadedHashes;
        }

        $hashLookup = [];
        foreach ($subjectHashes as $entry) {
            $hashLookup[$entry['type'].'|'.$entry['hash']] = true;
        }

        /** @var Collection<int, FormLegalHold> $matched */
        $matched = $activeHolds->filter(static function (FormLegalHold $hold) use ($ref, $normalizedTenant, $hashLookup): bool {
            return match ($hold->scope_type) {
                LegalHoldScope::TYPE_TENANT => $normalizedTenant !== null && $hold->scope_ref === $normalizedTenant,
                LegalHoldScope::TYPE_FORM => $ref->formKey !== null && $hold->scope_ref === $ref->formKey,
                LegalHoldScope::TYPE_SUBMISSION => $ref->submissionId !== null && $hold->scope_ref === $ref->submissionId,
                LegalHoldScope::TYPE_SUBJECT => self::subjectHashesIntersect($hold->subject_hashes ?? [], $hashLookup),
                default => false,
            };
        })->values();

        return $matched;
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
            $type = $entry['type'] ?? null;
            $hash = $entry['hash'] ?? null;
            if (is_string($type) && is_string($hash) && isset($recordHashLookup[$type.'|'.$hash])) {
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
