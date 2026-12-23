<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Notifications\Models\FormNotificationSuppression;
use Eidos\Forms\Notifications\SuppressionList;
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
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use LogicException;

final class NotificationSuppressionsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_notification_suppressions';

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
        // Suppressions never auto-expire by default to prevent re-emailing unsubscribed or bounced addresses.
        return null;
    }

    public function supportsAnonymise(): bool
    {
        return false;
    }

    /**
     * @return Builder<FormNotificationSuppression>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormNotificationSuppression> $query */
        $query = FormNotificationSuppression::query()->withoutTenantScope();

        if ($tenantId !== null) {
            $normalized = TenantContext::normalize($tenantId);
            if ($normalized !== null) {
                $query->where('tenant_id', $normalized);
            } else {
                $query->whereNull('tenant_id');
            }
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
        $suppression = $this->requireSuppression($record);

        DB::transaction(function () use ($suppression): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                (string) $suppression->id,
                $suppression->tenant_id,
            );
            $suppression->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        throw new LogicException('Notification suppressions do not support anonymisation; delete records on erasure instead.');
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
        $suppression = $this->requireSuppression($record);

        return new LegalHoldSubjectRef(
            tenantId: TenantContext::normalize($suppression->tenant_id),
            formKey: $this->extractFormKey($suppression->scope),
            submissionId: null,
            subjectHashes: [],
            resource: self::RESOURCE_NAME,
            recordId: (string) $suppression->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        if (! Schema::hasTable(FormNotificationSuppression::configuredTable())) {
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

        $emailHashes = $this->buildSuppressionEmailHashes($subject);
        if ($emailHashes !== []) {
            foreach (array_chunk($emailHashes, 500) as $hashChunk) {
                $query = FormNotificationSuppression::query()
                    ->withoutTenantScope()
                    ->whereIn('email_hash', $hashChunk);
                $this->applyTenantFilter($query, $normalizedTenant);

                foreach ($query->get(['id']) as $row) {
                    $recordId = (string) $row->id;
                    if (! isset($matches[$recordId])) {
                        $matches[$recordId] = [
                            'role' => 'subject',
                            'fieldPaths' => ['email_hash'],
                            'matchedBy' => 'email_hash',
                        ];
                    } else {
                        $matches[$recordId]['role'] = 'subject';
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
                $query = FormNotificationSuppression::query()
                    ->withoutTenantScope()
                    ->whereIn('id', $idChunk);
                $this->applyTenantFilter($query, $normalizedTenant);

                foreach ($query->lazyById(200) as $suppression) {
                    $recordId = (string) $suppression->id;
                    $match = $matches[$recordId] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $recordId,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'] !== [] ? $match['fieldPaths'] : ['email_hash'],
                        tenantId: $suppression->tenant_id,
                        formKey: $this->extractFormKey($suppression->scope),
                        submissionId: null,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $suppression = $this->findSuppression($ref->recordId, $ref->tenantId);
        if ($suppression === null) {
            return;
        }

        // Never export scope_hash or email_hash.
        $writer->addJson("notification_suppressions/{$suppression->id}.json", [
            'id' => $suppression->id,
            'scope' => $suppression->scope,
            'reason' => $suppression->reason,
            'created_at' => $suppression->created_at?->toIso8601String(),
            'updated_at' => $suppression->updated_at?->toIso8601String(),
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

        $suppression = $this->findSuppression($item->recordId, $item->tenantId);
        if ($suppression === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
        }

        $this->delete($suppression);

        return new ErasureOutcome(self::RESOURCE_NAME, (string) $suppression->id, 'deleted');
    }

    /**
     * Match `SuppressionList::hashEmail()` (`email:` blind-index domain prefix).
     *
     * @return list<string>
     */
    private function buildSuppressionEmailHashes(SubjectIdentity $subject): array
    {
        $seen = [];
        $hashes = [];

        foreach ($subject->identifiers() as $entry) {
            if ($entry['type'] !== SubjectIdentifierType::Email->value) {
                continue;
            }

            $hash = SuppressionList::hashEmail($entry['value']);
            if (! isset($seen[$hash])) {
                $seen[$hash] = true;
                $hashes[] = $hash;
            }
        }

        return $hashes;
    }

    private function extractFormKey(string $scope): ?string
    {
        if (str_starts_with($scope, 'form:')) {
            $key = trim(substr($scope, 5));

            return $key !== '' ? $key : null;
        }

        return null;
    }

    /**
     * @param  Builder<FormNotificationSuppression>  $query
     */
    private function applyTenantFilter(Builder $query, ?string $normalizedTenant): void
    {
        if ($normalizedTenant !== null) {
            $query->where('tenant_id', $normalizedTenant);
        } else {
            $query->whereNull('tenant_id');
        }
    }

    private function findSuppression(string $id, ?string $tenantId): ?FormNotificationSuppression
    {
        if (! Schema::hasTable(FormNotificationSuppression::configuredTable())) {
            return null;
        }

        $query = FormNotificationSuppression::query()
            ->withoutTenantScope()
            ->whereKey($id);

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        } else {
            $query->whereNull('tenant_id');
        }

        return $query->first();
    }

    private function requireSuppression(Model $record): FormNotificationSuppression
    {
        if (! $record instanceof FormNotificationSuppression) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormNotificationSuppression::class.'.');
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
