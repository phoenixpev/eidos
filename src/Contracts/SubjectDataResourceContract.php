<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Privacy\Dsr\DsrExportWriter;
use Eidos\Forms\Privacy\Dsr\ErasureOutcome;
use Eidos\Forms\Privacy\Dsr\ErasurePlanItem;
use Eidos\Forms\Privacy\Dsr\PrivacyRecordRef;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Dsr\SubjectIndex;
use Eidos\Forms\Privacy\ErasureStrategy;
use Illuminate\Support\LazyCollection;

interface SubjectDataResourceContract
{
    public function name(): string;

    /**
     * Locate records matching the given data subject with role `subject` or `mention`.
     *
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection;

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void;

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem;

    public function erase(ErasurePlanItem $item): ErasureOutcome;
}
