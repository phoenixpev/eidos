<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Privacy\Dsr\DsrExportWriter;
use Eidos\Forms\Privacy\Dsr\ErasureOutcome;
use Eidos\Forms\Privacy\Dsr\ErasurePlanItem;
use Eidos\Forms\Privacy\Dsr\PrivacyRecordRef;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Dsr\SubjectIndex;
use Eidos\Forms\Privacy\Dsr\SubjectNormalizer;
use Eidos\Forms\Privacy\ErasureStrategy;
use Eidos\Forms\Privacy\Models\FormLegalHold;
use Eidos\Forms\Privacy\Models\FormSubjectIndex;
use Eidos\Forms\Privacy\PrivacyManager;
use Eidos\Forms\Privacy\Retention\AnonymisationPlan;
use Eidos\Forms\Privacy\Retention\Anonymiser;
use Eidos\Forms\Privacy\Retention\LegalHoldScope;
use Eidos\Forms\Privacy\Retention\LegalHoldSubjectRef;
use Eidos\Forms\Privacy\Retention\RetentionAnchor;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Eidos\Forms\Privacy\Retention\StoredFileRef;
use Eidos\Forms\Privacy\SubjectIdentifierType;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Verification\Models\FormVerification;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use LogicException;

final class VerificationsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_verifications';

    public function __construct(
        private readonly ?SubjectNormalizer $normalizer = null,
        private readonly ?PrivacyManager $privacy = null,
        ?Container $container = null,
    ) {
        // Ignore boot-time container capture so dependencies resolve against the active Octane sandbox.
        unset($container);
    }

    public function name(): string
    {
        return self::RESOURCE_NAME;
    }

    public function supportsFormScope(): bool
    {
        return true;
    }

    public function supportsTenantScope(): bool
    {
        return true;
    }

    public function defaultPolicy(): RetentionPolicy
    {
        return RetentionPolicy::days(30)->from(RetentionAnchor::createdAt());
    }

    public function supportsAnonymise(): bool
    {
        return false;
    }

    /**
     * @return Builder<FormVerification>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormVerification> $query */
        $query = FormVerification::query();

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        $anchor = $policy->getAnchor(RetentionAnchor::createdAt());
        $column = $anchor->column === RetentionAnchor::UPDATED_AT ? 'updated_at' : 'created_at';

        $query->where(static function (Builder $scope) use ($column, $cutoff): void {
            $scope->where('expires_at', '<=', $cutoff)
                ->orWhere($column, '<=', $cutoff);
        });

        return $query;
    }

    /**
     * @return iterable<StoredFileRef>
     */
    public function files(Model $record): iterable
    {
        return [];
    }

    public function delete(Model $record): void
    {
        $verification = $this->requireVerification($record);

        DB::transaction(function () use ($verification): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $verification->id,
                $verification->tenant_id,
            );
            $verification->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        throw new LogicException('Verifications do not support anonymisation; delete expired or erased verifications instead.');
    }

    /**
     * @param  list<string>  $paths
     */
    public function purgeFields(Model $record, array $paths, Anonymiser $anonymiser): void
    {
        $this->delete($record);
    }

    public function legalHoldKey(Model $record): LegalHoldSubjectRef
    {
        $verification = $this->requireVerification($record);
        $normalizedTenant = TenantContext::normalize($verification->tenant_id);
        $channel = strtolower(trim($verification->channel));
        $hashes = [];
        if ($channel !== '' && $verification->target_hash !== '') {
            $hashes[] = [
                'type' => $channel,
                'hash' => $verification->target_hash,
            ];
        }
        $hashes = $this->mergeIndexHashes($hashes, $normalizedTenant, $verification->id);

        return new LegalHoldSubjectRef(
            tenantId: $normalizedTenant,
            formKey: $verification->form_key,
            submissionId: $verification->submission_id,
            subjectHashes: $hashes,
            resource: self::RESOURCE_NAME,
            recordId: $verification->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        $hashes = $this->resolveNormalizer()->hashesForIdentity($subject);
        $normalizedTenant = TenantContext::normalize($subject->tenantId());

        /** @var array<string, array{role: 'subject'|'mention', fieldPaths: list<string>, matchedBy: string}> $matches */
        $matches = [];

        foreach ($index->groupedByRecord(self::RESOURCE_NAME, $hashes, $normalizedTenant) as $entry) {
            $matches[$entry['recordId']] = [
                'role' => $entry['role'],
                'fieldPaths' => $entry['fieldPaths'],
                'matchedBy' => 'index',
            ];
        }

        $targetPairs = $this->buildTargetPairs($subject);
        if ($targetPairs !== []) {
            $directQuery = FormVerification::query();
            if ($normalizedTenant !== null) {
                $directQuery->forTenant($normalizedTenant);
            } else {
                $directQuery->whereNull('tenant_id');
            }

            $directQuery->where(static function (Builder $group) use ($targetPairs): void {
                foreach ($targetPairs as $pair) {
                    $group->orWhere(static function (Builder $entry) use ($pair): void {
                        $entry->where('channel', $pair['channel'])
                            ->where('target_hash', $pair['hash']);
                    });
                }
            });

            foreach ($directQuery->get(['id']) as $row) {
                if (! isset($matches[$row->id])) {
                    $matches[$row->id] = [
                        'role' => 'subject',
                        'fieldPaths' => [],
                        'matchedBy' => 'target_hash',
                    ];
                } else {
                    $matches[$row->id]['role'] = 'subject';
                }
            }
        }

        if ($matches === []) {
            /** @var LazyCollection<int, PrivacyRecordRef> $empty */
            $empty = new LazyCollection([]);

            return $empty;
        }

        $ids = array_keys($matches);
        sort($ids);

        return LazyCollection::make(function () use ($ids, $matches, $normalizedTenant) {
            foreach (array_chunk($ids, 500) as $idChunk) {
                $query = FormVerification::query()->whereIn('id', $idChunk);
                if ($normalizedTenant !== null) {
                    $query->forTenant($normalizedTenant);
                } else {
                    $query->whereNull('tenant_id');
                }

                foreach ($query->lazyById(200) as $verification) {
                    $match = $matches[$verification->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $verification->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'] !== [] ? $match['fieldPaths'] : [$verification->field_path],
                        tenantId: $verification->tenant_id,
                        formKey: $verification->form_key,
                        submissionId: $verification->submission_id,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $verification = $this->findVerification($ref->recordId, $ref->tenantId);
        if ($verification === null) {
            return;
        }

        // Never export target_hash, code_hash, context_fingerprint, session_hash, or ip_hash.
        $writer->addJson("verifications/{$verification->id}.json", [
            'id' => $verification->id,
            'form_key' => $verification->form_key,
            'field_path' => $verification->field_path,
            'channel' => $verification->channel,
            'target_hint' => $verification->target_hint,
            'send_count' => $verification->send_count,
            'last_sent_at' => $verification->last_sent_at->toIso8601String(),
            'expires_at' => $verification->expires_at->toIso8601String(),
            'verified_at' => $verification->verified_at?->toIso8601String(),
            'consumed_at' => $verification->consumed_at?->toIso8601String(),
            'submission_id' => $verification->submission_id,
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: 'delete',
            fieldPaths: $ref->matchedFieldPaths,
            tenantId: $ref->tenantId,
            formKey: $ref->formKey,
            matchedBy: $ref->matchedBy,
        );
    }

    public function erase(ErasurePlanItem $item): ErasureOutcome
    {
        if ($item->action === 'withheld') {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'withheld');
        }

        $verification = $this->findVerification($item->recordId, $item->tenantId);
        if ($verification === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
        }

        $this->delete($verification);

        return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
    }

    /**
     * Match VerificationService::blindIndex() domain prefixes ('email:' and 'sms:').
     *
     * @return list<array{channel: string, hash: string}>
     */
    private function buildTargetPairs(SubjectIdentity $subject): array
    {
        $identifiers = $subject->identifiers();
        if ($identifiers === []) {
            return [];
        }

        $key = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);
        $seen = [];
        $pairs = [];

        foreach ($identifiers as $entry) {
            if ($entry['type'] === SubjectIdentifierType::Email->value) {
                $channel = 'email';
                $normalized = mb_strtolower(trim($entry['value']), 'UTF-8');
            } elseif ($entry['type'] === SubjectIdentifierType::Phone->value) {
                $channel = 'sms';
                $digits = preg_replace('/\D+/', '', trim($entry['value'])) ?? '';
                $normalized = $digits !== '' ? '+'.$digits : '';
            } else {
                continue;
            }

            if ($normalized === '') {
                continue;
            }

            $hash = hash_hmac('sha256', $channel.':'.$normalized, $key);
            $dedupeKey = $channel.'|'.$hash;
            if (! isset($seen[$dedupeKey])) {
                $seen[$dedupeKey] = true;
                $pairs[] = ['channel' => $channel, 'hash' => $hash];
            }
        }

        return $pairs;
    }

    private function findVerification(string $id, ?string $tenantId): ?FormVerification
    {
        $query = FormVerification::query()->whereKey($id);
        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        return $query->first();
    }

    private function requireVerification(Model $record): FormVerification
    {
        if (! $record instanceof FormVerification) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormVerification::class.'.');
        }

        return $record;
    }

    /**
     * @param  list<array{type: string, hash: string}>  $hashes
     * @return list<array{type: string, hash: string}>
     */
    private function mergeIndexHashes(array $hashes, ?string $normalizedTenant, ?string $recordId): array
    {
        if ($hashes === [] || $recordId === null) {
            return $hashes;
        }

        // LegalHoldService skips form_subject_index when subjectHashes is non-empty, so union index rows if a subject hold is active.
        $holdQuery = FormLegalHold::query()
            ->active()
            ->where('scope_type', LegalHoldScope::TYPE_SUBJECT);
        if ($normalizedTenant !== null) {
            $holdQuery->where('tenant_id', $normalizedTenant);
        } else {
            $holdQuery->whereNull('tenant_id');
        }

        if (! $holdQuery->exists()) {
            return $hashes;
        }

        $seen = [];
        foreach ($hashes as $entry) {
            $seen[$entry['type'].'|'.$entry['hash']] = true;
        }

        $indexRows = FormSubjectIndex::query()
            ->where('resource', self::RESOURCE_NAME)
            ->where('record_id', $recordId)
            ->when(
                $normalizedTenant !== null,
                static fn ($q) => $q->where('tenant_id', $normalizedTenant),
                static fn ($q) => $q->whereNull('tenant_id'),
            )
            ->get(['identifier_type', 'identifier_hash']);

        foreach ($indexRows as $row) {
            $key = $row->identifier_type.'|'.$row->identifier_hash;
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $hashes[] = ['type' => $row->identifier_type, 'hash' => $row->identifier_hash];
            }
        }

        return $hashes;
    }

    private function resolveNormalizer(): SubjectNormalizer
    {
        if ($this->normalizer !== null) {
            return $this->normalizer;
        }

        $container = $this->resolveContainer();
        if ($container->bound(SubjectNormalizer::class)) {
            return $container->make(SubjectNormalizer::class);
        }

        return new SubjectNormalizer($container);
    }

    private function resolvePrivacyManager(): PrivacyManager
    {
        if ($this->privacy !== null) {
            return $this->privacy;
        }

        $container = $this->resolveContainer();
        if ($container->bound(PrivacyManager::class)) {
            return $container->make(PrivacyManager::class);
        }

        return new PrivacyManager($container);
    }

    private function resolveContainer(): Container
    {
        return IlluminateContainer::getInstance();
    }
}
