<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Models\FormSubmission;

interface SubmissionExporterContract
{
    /**
     * Stream or materialize a submission export in the requested format.
     *
     * @param  array{
     *     format: string,
     *     disk?: string|null,
     *     path?: string|null,
     *     filename?: string|null,
     *     repeaterStrategy?: string,
     *     includeRedacted?: bool,
     *     includeEncrypted?: bool,
     *     includeFileUrls?: bool,
     *     csvInjectionGuard?: bool,
     *     meta?: array<string, mixed>,
     * }  $request
     * @param  iterable<FormSubmission>  $rows
     * @param  list<array{
     *     key: string,
     *     label: string,
     *     path?: string|null,
     *     redacted?: bool,
     *     encrypted?: bool,
     * }>  $columns
     * @return array{
     *     format: string,
     *     disk: string|null,
     *     path: string|null,
     *     filename: string,
     *     mime: string,
     *     rowCount: int,
     *     sizeBytes: int,
     *     sha256: string|null,
     * }
     */
    public function export(array $request, iterable $rows, array $columns): array;
}
