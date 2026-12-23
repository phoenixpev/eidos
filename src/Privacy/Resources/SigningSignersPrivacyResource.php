<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Models\FormSigningSigner;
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
use Eidos\Forms\Signing\EnvelopeService;
use Eidos\Forms\Support\Redactor;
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

final class SigningSignersPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const string RESOURCE_NAME = 'form_signing_signers';

    private const string ANONYMISED_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    public function __construct(
        private readonly ?SubjectNormalizer $normalizer = null,
        private readonly ?PrivacyManager $privacy = null,
        ?Container $container = null,
    ) {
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
        $days = 2555;
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.signing.retention_days', 2555);
            if (is_int($raw) && $raw >= 0) {
                $days = $raw;
            } elseif (is_numeric($raw) && (int) $raw >= 0) {
                $days = (int) $raw;
            }
        }

        return RetentionPolicy::days($days)->from(RetentionAnchor::createdAt());
    }

    public function supportsAnonymise(): bool
    {
        return true;
    }

    /**
     * @return Builder<FormSigningSigner>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormSigningSigner> $query */
        $query = FormSigningSigner::query()->withoutTenantScope();

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
            $query->where('email_hash', '!=', self::ANONYMISED_HASH);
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
        $signer = $this->requireSigner($record);

        DB::transaction(function () use ($signer): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $signer->id,
                $signer->tenant_id,
            );
            $signer->delete();
        });
    }

    /**
     * Anonymise all signer PII and invalidate bearer tokens while preserving the
     * immutable hash-chained `form_signing_events` audit ledger intact.
     */
    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        $signer = $this->requireSigner($record);

        DB::transaction(function () use ($signer): void {
            $signer->name = Redactor::MASK;
            $signer->email = Redactor::MASK;
            $signer->email_hash = self::ANONYMISED_HASH;
            $signer->user_type = null;
            $signer->user_id = null;
            $signer->selector = null;
            $signer->verifier_hash = null;
            $signer->field_values = null;
            $signer->decline_reason = null;
            $signer->ip = null;
            $signer->user_agent = null;
            $signer->save();

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $signer->id,
                $signer->tenant_id,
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
        $signer = $this->requireSigner($record);

        return new LegalHoldSubjectRef(
            tenantId: TenantContext::normalize($signer->tenant_id),
            formKey: null,
            submissionId: null,
            subjectHashes: [],
            resource: self::RESOURCE_NAME,
            recordId: $signer->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        if (! Schema::hasTable(FormSigningSigner::configuredTable())) {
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

        $emailHashes = [];
        foreach ($subject->identifiers() as $entry) {
            if ($entry['type'] === SubjectIdentifierType::Email->value) {
                $emailHashes[] = EnvelopeService::hashEmail($entry['value']);
            }
        }
        $emailHashes = array_values(array_unique($emailHashes));

        if ($emailHashes !== []) {
            foreach (array_chunk($emailHashes, 500) as $chunk) {
                $query = FormSigningSigner::query()
                    ->withoutTenantScope()
                    ->whereIn('email_hash', $chunk);
                $normalizedTenant !== null
                    ? $query->where('tenant_id', $normalizedTenant)
                    : $query->whereNull('tenant_id');

                foreach ($query->get(['id']) as $row) {
                    if (! isset($matches[$row->id])) {
                        $matches[$row->id] = [
                            'role' => 'subject',
                            'fieldPaths' => ['name', 'email'],
                            'matchedBy' => 'email_hash',
                        ];
                    }
                }
            }
        }

        if ($subject->userId() !== null) {
            $query = FormSigningSigner::query()
                ->withoutTenantScope()
                ->where('user_id', $subject->userId());
            $normalizedTenant !== null
                ? $query->where('tenant_id', $normalizedTenant)
                : $query->whereNull('tenant_id');

            foreach ($query->get(['id']) as $row) {
                if (! isset($matches[$row->id])) {
                    $matches[$row->id] = [
                        'role' => 'subject',
                        'fieldPaths' => ['name', 'email', 'user_id'],
                        'matchedBy' => 'user_id',
                    ];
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
                $query = FormSigningSigner::query()
                    ->withoutTenantScope()
                    ->whereIn('id', $idChunk);
                $normalizedTenant !== null
                    ? $query->where('tenant_id', $normalizedTenant)
                    : $query->whereNull('tenant_id');

                foreach ($query->lazyById(200) as $signer) {
                    $match = $matches[$signer->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $signer->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'],
                        tenantId: $signer->tenant_id,
                        formKey: null,
                        submissionId: null,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $signer = $this->findSigner($ref->recordId, $ref->tenantId);
        if ($signer === null) {
            return;
        }

        // Never export selector, verifier_hash, or email_hash.
        $writer->addJson("signing_signers/{$signer->id}.json", [
            'id' => $signer->id,
            'envelope_id' => $signer->envelope_id,
            'role' => $signer->role,
            'order' => $signer->order,
            'name' => $this->safeDecrypt($signer, 'name'),
            'email' => $this->safeDecrypt($signer, 'email'),
            'status' => $signer->status,
            'consent_text' => $signer->consent_text,
            'notified_at' => $signer->notified_at?->toIso8601String(),
            'viewed_at' => $signer->viewed_at?->toIso8601String(),
            'signed_at' => $signer->signed_at?->toIso8601String(),
            'declined_at' => $signer->declined_at?->toIso8601String(),
            'reminder_count' => $signer->reminder_count,
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: 'anonymise',
            fieldPaths: ['name', 'email', 'email_hash', 'field_values', 'decline_reason', 'ip', 'user_agent'],
            reason: 'preserve_audit_chain',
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

        $signer = $this->findSigner($item->recordId, $item->tenantId);
        if ($signer === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'anonymised');
        }

        $this->anonymise($signer, AnonymisationPlan::make(Anonymiser::null()));

        return new ErasureOutcome(self::RESOURCE_NAME, $signer->id, 'anonymised');
    }

    private function safeDecrypt(FormSigningSigner $signer, string $attribute): ?string
    {
        try {
            $value = $signer->getAttribute($attribute);

            return is_string($value) && $value !== '' ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function findSigner(string $id, ?string $tenantId): ?FormSigningSigner
    {
        if (! Schema::hasTable(FormSigningSigner::configuredTable())) {
            return null;
        }

        return FormSigningSigner::query()
            ->forTenant($tenantId)
            ->whereKey($id)
            ->first();
    }

    private function requireSigner(Model $record): FormSigningSigner
    {
        if (! $record instanceof FormSigningSigner) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormSigningSigner::class.'.');
        }

        return $record;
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

    private function resolveContainer(): Container
    {
        return IlluminateContainer::getInstance();
    }
}
