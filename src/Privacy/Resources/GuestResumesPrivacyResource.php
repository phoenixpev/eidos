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
use Eidos\Forms\Privacy\PrivacyManager;
use Eidos\Forms\Privacy\Retention\AnonymisationPlan;
use Eidos\Forms\Privacy\Retention\Anonymiser;
use Eidos\Forms\Privacy\Retention\LegalHoldSubjectRef;
use Eidos\Forms\Privacy\Retention\RetentionAnchor;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Eidos\Forms\Privacy\Retention\StoredFileRef;
use Eidos\Forms\Privacy\SubjectIdentifierType;
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Resume\Models\FormGuestResume;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use Throwable;

final class GuestResumesPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_guest_resumes';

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
        $days = 30;
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.guest_resume.ttl_days', 30);
            if (is_int($raw) && $raw >= 0) {
                $days = $raw;
            } elseif (is_numeric($raw) && (int) $raw >= 0) {
                $days = (int) $raw;
            }
        }

        return RetentionPolicy::days($days)->from(RetentionAnchor::updatedAt());
    }

    public function supportsAnonymise(): bool
    {
        return true;
    }

    /**
     * @return Builder<FormGuestResume>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormGuestResume> $query */
        $query = FormGuestResume::query()->withoutTenantScope();

        if ($tenantId !== null) {
            $normalized = TenantContext::normalize($tenantId);
            if ($normalized !== null) {
                $query->where('tenant_id', $normalized);
            } else {
                $query->whereNull('tenant_id');
            }
        }

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
            $query->where('email_hash', '!=', '');
        }

        $now = CarbonImmutable::now('UTC');
        $anchor = $policy->getAnchor(RetentionAnchor::updatedAt());
        $column = $anchor->column === RetentionAnchor::CREATED_AT ? 'created_at' : 'updated_at';

        $query->where(static function (Builder $scope) use ($now, $column, $cutoff): void {
            $scope->where('expires_at', '<=', $now)
                ->orWhere(static function (Builder $revoked) use ($cutoff): void {
                    $revoked->whereNotNull('revoked_at')
                        ->where('revoked_at', '<=', $cutoff);
                })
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
        $resume = $this->requireGuestResume($record);
        $ownerKey = $resume->draftOwnerKey();
        $tenantId = $resume->tenant_id;

        DB::transaction(function () use ($resume): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $resume->id,
                $resume->tenant_id,
            );
            $resume->delete();
        });

        $this->purgeLinkedDraft($ownerKey, $tenantId);
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        $resume = $this->requireGuestResume($record);
        $ownerKey = $resume->draftOwnerKey();
        $tenantId = $resume->tenant_id;

        DB::transaction(function () use ($resume): void {
            $resume->email = '';
            $resume->email_hash = '';
            $resume->return_url = '';
            $resume->client_timezone = null;
            $resume->selector = null;
            $resume->verifier_hash = null;
            $resume->revoked_at ??= CarbonImmutable::now('UTC');
            $resume->save();

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $resume->id,
                $resume->tenant_id,
            );
        });

        $this->purgeLinkedDraft($ownerKey, $tenantId);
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
        $resume = $this->requireGuestResume($record);
        $normalizedTenant = TenantContext::normalize($resume->tenant_id);
        $hashes = [];

        if ($resume->email_hash !== '') {
            try {
                $email = $resume->email;
                if ($email !== '') {
                    $hashes[] = [
                        'type' => SubjectIdentifierType::Email->value,
                        'hash' => $this->resolveNormalizer()->hash(SubjectIdentifierType::Email->value, $email),
                    ];
                }
            } catch (Throwable) {
                // Skip unreadable encrypted email when building hold key.
            }
        }

        return new LegalHoldSubjectRef(
            tenantId: $normalizedTenant,
            formKey: $resume->form_key,
            submissionId: null,
            subjectHashes: $hashes,
            resource: self::RESOURCE_NAME,
            recordId: $resume->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        if (! Schema::hasTable(FormGuestResume::configuredTable())) {
            /** @var LazyCollection<int, PrivacyRecordRef> $empty */
            $empty = new LazyCollection([]);

            return $empty;
        }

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

        $emailHashes = $this->buildGuestEmailHashes($subject);
        if ($emailHashes !== []) {
            foreach (array_chunk($emailHashes, 500) as $hashChunk) {
                $query = FormGuestResume::query()
                    ->withoutTenantScope()
                    ->whereIn('email_hash', $hashChunk);
                $this->applyTenantFilter($query, $normalizedTenant);

                foreach ($query->get(['id']) as $row) {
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

        $draftIds = $this->locateDraftIds($subject, $index, $hashes, $normalizedTenant);
        if ($draftIds !== []) {
            foreach (array_chunk($draftIds, 500) as $draftChunk) {
                $query = FormGuestResume::query()
                    ->withoutTenantScope()
                    ->whereIn('draft_id', $draftChunk);
                $this->applyTenantFilter($query, $normalizedTenant);

                foreach ($query->get(['id']) as $row) {
                    if (! isset($matches[$row->id])) {
                        $matches[$row->id] = [
                            'role' => 'subject',
                            'fieldPaths' => ['email', 'draft_id'],
                            'matchedBy' => 'draft_id',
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
                $query = FormGuestResume::query()
                    ->withoutTenantScope()
                    ->whereIn('id', $idChunk);
                $this->applyTenantFilter($query, $normalizedTenant);

                foreach ($query->lazyById(200) as $resume) {
                    $match = $matches[$resume->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $resume->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'] !== [] ? $match['fieldPaths'] : ['email'],
                        tenantId: $resume->tenant_id,
                        formKey: $resume->form_key,
                        submissionId: null,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $resume = $this->findGuestResume($ref->recordId, $ref->tenantId);
        if ($resume === null) {
            return;
        }

        // Never export selector, verifier_hash, or email_hash.
        $email = null;
        if ($resume->email_hash !== '') {
            try {
                // Read via getAttribute() so encrypted-cast decryption failures stay catchable during export.
                $rawEmail = $resume->getAttribute('email');
                $email = is_string($rawEmail) && $rawEmail !== '' ? $rawEmail : null;
            } catch (Throwable) {
                $email = null;
            }
        }

        $writer->addJson("guest_resumes/{$resume->id}.json", [
            'id' => $resume->id,
            'form_key' => $resume->form_key,
            'draft_id' => $resume->draft_id,
            'email' => $email,
            'return_url' => $resume->return_url,
            'reminder_consent_at' => $resume->reminder_consent_at?->toIso8601String(),
            'client_timezone' => $resume->client_timezone,
            'sends_count' => $resume->sends_count,
            'last_sent_at' => $resume->last_sent_at?->toIso8601String(),
            'last_resumed_at' => $resume->last_resumed_at?->toIso8601String(),
            'expires_at' => $resume->expires_at->toIso8601String(),
            'revoked_at' => $resume->revoked_at?->toIso8601String(),
            'created_at' => $resume->created_at?->toIso8601String(),
            'updated_at' => $resume->updated_at?->toIso8601String(),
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

        $resume = $this->findGuestResume($item->recordId, $item->tenantId);
        if ($resume === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, $item->action === 'anonymise' ? 'anonymised' : 'deleted');
        }

        if ($item->action === 'anonymise') {
            $this->anonymise($resume, AnonymisationPlan::make(Anonymiser::null()));

            return new ErasureOutcome(self::RESOURCE_NAME, $resume->id, 'anonymised');
        }

        $this->delete($resume);

        return new ErasureOutcome(self::RESOURCE_NAME, $resume->id, 'deleted');
    }

    /**
     * Match `GuestResumeService::hashEmail()` (`type:guest_email:` blind-index domain prefix).
     *
     * @return list<string>
     */
    private function buildGuestEmailHashes(SubjectIdentity $subject): array
    {
        $seen = [];
        $hashes = [];

        foreach ($subject->identifiers() as $entry) {
            if ($entry['type'] !== SubjectIdentifierType::Email->value) {
                continue;
            }

            $hash = GuestResumeService::hashEmail($entry['value']);
            if (! isset($seen[$hash])) {
                $seen[$hash] = true;
                $hashes[] = $hash;
            }
        }

        return $hashes;
    }

    /**
     * @param  list<array{type: string, hash: string}>  $hashes
     * @return list<string>
     */
    private function locateDraftIds(
        SubjectIdentity $subject,
        SubjectIndex $index,
        array $hashes,
        ?string $normalizedTenant,
    ): array {
        $seen = [];

        foreach ($index->groupedByRecord(DraftsPrivacyResource::RESOURCE_NAME, $hashes, $normalizedTenant) as $entry) {
            if ($entry['role'] === 'subject' && $entry['recordId'] !== '') {
                $seen[$entry['recordId']] = true;
            }
        }

        $ownerKey = $subject->ownerKey();
        if ($ownerKey !== null) {
            $draftsTable = $this->draftsTableName();
            if (Schema::hasTable($draftsTable)) {
                $query = DB::table($draftsTable)->where('owner_key', $ownerKey);
                if ($normalizedTenant !== null) {
                    $query->where('tenant_id', $normalizedTenant);
                } else {
                    $query->whereNull('tenant_id');
                }

                foreach ($query->pluck('id') as $draftId) {
                    if (is_string($draftId) && $draftId !== '') {
                        $seen[$draftId] = true;
                    }
                }
            }
        }

        $ids = array_keys($seen);
        sort($ids);

        return $ids;
    }

    /**
     * @param  Builder<FormGuestResume>  $query
     */
    private function applyTenantFilter(Builder $query, ?string $normalizedTenant): void
    {
        if ($normalizedTenant !== null) {
            $query->where('tenant_id', $normalizedTenant);
        } else {
            $query->whereNull('tenant_id');
        }
    }

    private function findGuestResume(string $id, ?string $tenantId): ?FormGuestResume
    {
        if (! Schema::hasTable(FormGuestResume::configuredTable())) {
            return null;
        }

        $query = FormGuestResume::query()
            ->withoutTenantScope()
            ->whereKey($id);

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        } else {
            $query->whereNull('tenant_id');
        }

        return $query->first();
    }

    private function requireGuestResume(Model $record): FormGuestResume
    {
        if (! $record instanceof FormGuestResume) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormGuestResume::class.'.');
        }

        return $record;
    }

    private function draftsTableName(): string
    {
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.drafts.table', 'form_drafts');
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return 'form_drafts';
    }

    private function resolveNormalizer(): SubjectNormalizer
    {
        if ($this->normalizer !== null) {
            return $this->normalizer;
        }

        $container = $this->resolveContainer();

        return $container->bound(SubjectNormalizer::class)
            ? $container->make(SubjectNormalizer::class)
            : new SubjectNormalizer($container);
    }

    private function resolvePrivacyManager(): PrivacyManager
    {
        if ($this->privacy !== null) {
            return $this->privacy;
        }

        $container = $this->resolveContainer();

        return $container->bound(PrivacyManager::class)
            ? $container->make(PrivacyManager::class)
            : new PrivacyManager($container);
    }

    private function purgeLinkedDraft(string $ownerKey, ?string $tenantId): void
    {
        try {
            $privacy = $this->resolvePrivacyManager();
            $resource = $privacy->subjectResource(DraftsPrivacyResource::RESOURCE_NAME)
                ?? $privacy->retainableResource(DraftsPrivacyResource::RESOURCE_NAME);

            $draftsResource = $resource instanceof DraftsPrivacyResource
                ? $resource
                : new DraftsPrivacyResource(
                    normalizer: $this->resolveNormalizer(),
                    privacy: $privacy,
                );

            $draftsResource->deleteForOwner($ownerKey, TenantContext::normalize($tenantId));
        } catch (Throwable) {
            // Best-effort purge: linked draft may already have been deleted by DraftsPrivacyResource.
        }
    }

    private function resolveContainer(): Container
    {
        return IlluminateContainer::getInstance();
    }
}
