<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Access\InvitationManager;
use Eidos\Forms\Access\Models\FormInvitation;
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
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;

final class InvitationsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_invitations';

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

    public function defaultPolicy(): ?RetentionPolicy
    {
        return null;
    }

    public function supportsAnonymise(): bool
    {
        return true;
    }

    /**
     * @return Builder<FormInvitation>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormInvitation> $query */
        $query = FormInvitation::query();

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
            $query->where('status', '!=', FormInvitation::STATUS_ANONYMISED);
        }

        $statuses = $policy->getStatuses();
        if ($statuses !== []) {
            $query->whereIn('status', $statuses);
        }

        $anchor = $policy->getAnchor(RetentionAnchor::createdAt());
        $column = $anchor->column === RetentionAnchor::UPDATED_AT ? 'updated_at' : 'created_at';
        $query->where($column, '<=', $cutoff);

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
        $invitation = $this->requireInvitation($record);

        DB::transaction(function () use ($invitation): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $invitation->id,
                $invitation->tenant_id,
            );
            $invitation->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        $invitation = $this->requireInvitation($record);

        DB::transaction(function () use ($invitation): void {
            $anonymisedHash = hash('sha256', 'anonymised:'.$invitation->id);

            $invitation->forceFill([
                'email' => '',
                'email_hash' => $anonymisedHash,
                'name' => null,
                'attributes' => null,
                'token_hash' => hash('sha256', 'anonymised-token:'.$invitation->id),
                'status' => FormInvitation::STATUS_ANONYMISED,
                'revoked_at' => $invitation->revoked_at ?? CarbonImmutable::now('UTC'),
            ])->save();

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $invitation->id,
                $invitation->tenant_id,
            );
        });
    }

    /**
     * @param  list<string>  $paths
     */
    public function purgeFields(Model $record, array $paths, Anonymiser $anonymiser): void
    {
        $this->anonymise($record, AnonymisationPlan::make($anonymiser));
    }

    public function legalHoldKey(Model $record): LegalHoldSubjectRef
    {
        $invitation = $this->requireInvitation($record);
        $normalizedTenant = TenantContext::normalize($invitation->tenant_id);
        $hashes = [];
        if ($invitation->status !== FormInvitation::STATUS_ANONYMISED && $invitation->email_hash !== '') {
            $hashes[] = [
                'type' => SubjectIdentifierType::Email->value,
                'hash' => $invitation->email_hash,
            ];
        }
        $hashes = $this->mergeIndexHashes($hashes, $normalizedTenant, $invitation->id);

        return new LegalHoldSubjectRef(
            tenantId: $normalizedTenant,
            formKey: $invitation->form_key,
            submissionId: $invitation->last_submission_id,
            subjectHashes: $hashes,
            resource: self::RESOURCE_NAME,
            recordId: $invitation->id,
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

        $emailHashes = [];
        foreach ($subject->identifiers() as $entry) {
            if ($entry['type'] === SubjectIdentifierType::Email->value) {
                $emailHashes[] = InvitationManager::hashEmail($entry['value']);
            }
        }

        if ($emailHashes !== []) {
            foreach (array_chunk(array_values(array_unique($emailHashes)), 500) as $hashChunk) {
                $directQuery = FormInvitation::query()->whereIn('email_hash', $hashChunk);
                if ($normalizedTenant !== null) {
                    $directQuery->forTenant($normalizedTenant);
                } else {
                    $directQuery->whereNull('tenant_id');
                }

                foreach ($directQuery->get(['id']) as $row) {
                    if (! isset($matches[$row->id])) {
                        $matches[$row->id] = [
                            'role' => 'subject',
                            'fieldPaths' => ['email'],
                            'matchedBy' => 'email_hash',
                        ];
                    } else {
                        $matches[$row->id]['role'] = 'subject';
                    }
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
                $query = FormInvitation::query()->whereIn('id', $idChunk);
                if ($normalizedTenant !== null) {
                    $query->forTenant($normalizedTenant);
                } else {
                    $query->whereNull('tenant_id');
                }

                foreach ($query->lazyById(200) as $invitation) {
                    $match = $matches[$invitation->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $invitation->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'],
                        tenantId: $invitation->tenant_id,
                        formKey: $invitation->form_key,
                        submissionId: $invitation->last_submission_id,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $invitation = $this->findInvitation($ref->recordId, $ref->tenantId);
        if ($invitation === null) {
            return;
        }

        // Never export token_hash, email_hash, or scope_hash.
        $writer->addJson("invitations/{$invitation->id}.json", [
            'id' => $invitation->id,
            'form_key' => $invitation->form_key,
            'email' => $invitation->email,
            'name' => $invitation->name,
            'attributes' => $invitation->attributes,
            'status' => $invitation->status,
            'max_submissions' => $invitation->max_submissions,
            'submissions_count' => $invitation->submissions_count,
            'expires_at' => $invitation->expires_at?->toIso8601String(),
            'opened_at' => $invitation->opened_at?->toIso8601String(),
            'last_submitted_at' => $invitation->last_submitted_at?->toIso8601String(),
            'last_sent_at' => $invitation->last_sent_at?->toIso8601String(),
            'revoked_at' => $invitation->revoked_at?->toIso8601String(),
            'created_at' => $invitation->created_at?->toIso8601String(),
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        $action = $ref->role === 'subject' && $strategy === ErasureStrategy::Anonymise
            ? 'anonymise'
            : 'delete';

        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: $action,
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

        $invitation = $this->findInvitation($item->recordId, $item->tenantId);
        if ($invitation === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
        }

        if ($item->action === 'anonymise' || $item->action === 'purge_fields') {
            $this->anonymise($invitation, AnonymisationPlan::make(Anonymiser::null()));

            return new ErasureOutcome(self::RESOURCE_NAME, $invitation->id, 'anonymised');
        }

        $this->delete($invitation);

        return new ErasureOutcome(self::RESOURCE_NAME, $invitation->id, 'deleted');
    }

    private function findInvitation(string $id, ?string $tenantId): ?FormInvitation
    {
        $query = FormInvitation::query()->whereKey($id);
        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        return $query->first();
    }

    private function requireInvitation(Model $record): FormInvitation
    {
        if (! $record instanceof FormInvitation) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormInvitation::class.'.');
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
