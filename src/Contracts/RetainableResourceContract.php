<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Carbon\CarbonImmutable;
use Eidos\Forms\Privacy\Retention\AnonymisationPlan;
use Eidos\Forms\Privacy\Retention\Anonymiser;
use Eidos\Forms\Privacy\Retention\LegalHoldSubjectRef;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Eidos\Forms\Privacy\Retention\StoredFileRef;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

interface RetainableResourceContract
{
    public function name(): string;

    public function defaultPolicy(): ?RetentionPolicy;

    public function supportsAnonymise(): bool;

    /**
     * Candidate query for a cutoff; MUST be tenant-scoped when `$tenantId` is given,
     * and MUST exclude already-anonymised rows when the policy action is anonymise.
     *
     * @return Builder<covariant Model>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder;

    /**
     * Return files owned by the record (disk + path) for deletion before rows.
     *
     * @return iterable<StoredFileRef>
     */
    public function files(Model $record): iterable;

    public function delete(Model $record): void;

    public function anonymise(Model $record, AnonymisationPlan $plan): void;

    /**
     * Purge specific field paths inside a retained payload-bearing record.
     *
     * @param  list<string>  $paths
     */
    public function purgeFields(Model $record, array $paths, Anonymiser $anonymiser): void;

    public function legalHoldKey(Model $record): LegalHoldSubjectRef;
}
