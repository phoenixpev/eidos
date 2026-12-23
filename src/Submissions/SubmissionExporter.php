<?php

declare(strict_types=1);

namespace Eidos\Forms\Submissions;

use Eidos\Forms\Contracts\SubmissionExporterContract;
use Eidos\Forms\Events\Submissions\SubmissionDecryptionFailed;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class SubmissionExporter implements SubmissionExporterContract
{
    public const MAX_REPEATER_COLUMNS = 50;

    public const UNREADABLE_MARKER = '[UNREADABLE]';

    private const CSV_INJECTION_CHARS = "=+-@\t\r'";

    private int $decryptionFailureCount = 0;

    private bool $fileUrlFailureLogged = false;

    public function __construct(
        private readonly ?Container $container = null,
    ) {}

    public function decryptionFailureCount(): int
    {
        return $this->decryptionFailureCount;
    }

    /**
     * Neutralize spreadsheet formula injection on string cells starting with `=`, `+`, `-`, `@`, `\t`, `\r`, or `'`.
     */
    public static function neutralizeCsvCell(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (str_contains(self::CSV_INJECTION_CHARS, $value[0])) {
            return "'".$value;
        }

        return $value;
    }

    public static function isXlsxAvailable(): bool
    {
        return class_exists('OpenSpout\\Writer\\XLSX\\Writer')
            && class_exists('OpenSpout\\Common\\Entity\\Row');
    }

    /**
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
     *
     * @throws FormBuilderException
     */
    public function export(array $request, iterable $rows, array $columns): array
    {
        $format = $this->normalizeFormat($request['format']);
        $disk = isset($request['disk']) && trim($request['disk']) !== ''
            ? trim($request['disk'])
            : null;
        $rawPath = isset($request['path']) && trim($request['path']) !== ''
            ? self::sanitizeStoragePath($request['path'])
            : null;
        $filename = $this->resolveFilename($request['filename'] ?? null, $format);
        $mime = $format === 'xlsx'
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            : 'text/csv; charset=UTF-8';

        $tempPath = tempnam(sys_get_temp_dir(), 'fb_export_');
        if ($tempPath === false) {
            throw new RuntimeException('Unable to allocate temporary file for submission export.');
        }

        try {
            $rowCount = $format === 'xlsx'
                ? $this->writeXlsxFile($tempPath, $request, $rows, $columns)
                : $this->writeCsvFile($tempPath, $request, $rows, $columns);

            $sizeBytes = is_file($tempPath) ? (int) filesize($tempPath) : 0;
            $sha256 = is_file($tempPath) ? (hash_file('sha256', $tempPath) ?: null) : null;

            if ($disk !== null && $rawPath !== null) {
                $stream = fopen($tempPath, 'rb');
                if ($stream === false) {
                    throw new RuntimeException('Unable to read generated submission export file.');
                }

                try {
                    $stored = Storage::disk($disk)->writeStream($rawPath, $stream);
                    if (! $stored) {
                        throw new RuntimeException("Failed to write submission export to disk [{$disk}].");
                    }
                } finally {
                    fclose($stream);
                }

                return [
                    'format' => $format,
                    'disk' => $disk,
                    'path' => $rawPath,
                    'filename' => $filename,
                    'mime' => $mime,
                    'rowCount' => $rowCount,
                    'sizeBytes' => $sizeBytes,
                    'sha256' => $sha256,
                ];
            }

            return [
                'format' => $format,
                'disk' => null,
                'path' => $tempPath,
                'filename' => $filename,
                'mime' => $mime,
                'rowCount' => $rowCount,
                'sizeBytes' => $sizeBytes,
                'sha256' => $sha256,
            ];
        } catch (Throwable $exception) {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }

            throw $exception;
        } finally {
            if ($disk !== null && $rawPath !== null && is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    /**
     * Stream a synchronous CSV or XLSX download directly to HTTP output (O(1) memory).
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
     */
    public function streamResponse(array $request, iterable $rows, array $columns): StreamedResponse
    {
        $format = $this->normalizeFormat($request['format']);
        $filename = $this->resolveFilename($request['filename'] ?? null, $format);
        $safeFilename = str_replace(['"', "\r", "\n", '\\', '/'], '_', $filename);
        $mime = $format === 'xlsx'
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            : 'text/csv; charset=UTF-8';

        $headers = [
            'Content-Type' => $mime,
            'Content-Disposition' => "attachment; filename=\"{$safeFilename}\"",
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($format === 'csv') {
            return new StreamedResponse(function () use ($request, $rows, $columns): void {
                $handle = fopen('php://output', 'wb');
                if ($handle === false) {
                    throw new RuntimeException('Unable to open output stream for CSV export.');
                }

                try {
                    $this->writeCsvStream($handle, $request, $rows, $columns);
                } finally {
                    fclose($handle);
                }
            }, 200, $headers);
        }

        return new StreamedResponse(function () use ($request, $rows, $columns): void {
            $tempPath = tempnam(sys_get_temp_dir(), 'fb_xlsx_');
            if ($tempPath === false) {
                throw new RuntimeException('Unable to allocate temporary file for XLSX export.');
            }

            try {
                $this->writeXlsxFile($tempPath, $request, $rows, $columns);
                $handle = fopen($tempPath, 'rb');
                if ($handle === false) {
                    throw new RuntimeException('Unable to open temporary XLSX export for streaming.');
                }

                try {
                    fpassthru($handle);
                } finally {
                    fclose($handle);
                }
            } finally {
                if (is_file($tempPath)) {
                    @unlink($tempPath);
                }
            }
        }, 200, $headers);
    }

    public static function sanitizeStoragePath(string $path): string
    {
        if (str_contains($path, "\0")) {
            throw new InvalidArgumentException('Export path must not contain null bytes.');
        }

        if (str_contains($path, '\\') || str_starts_with($path, '/')) {
            throw new InvalidArgumentException('Export path must be a relative POSIX path.');
        }

        $trimmed = trim($path);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Export path must not be empty.');
        }

        foreach (explode('/', $trimmed) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException("Export path [{$path}] contains an invalid segment.");
            }
        }

        return $trimmed;
    }

    /**
     * @param  array<string, mixed>  $request
     * @param  iterable<FormSubmission>  $rows
     * @param  list<array{key: string, label: string, path?: string|null, redacted?: bool, encrypted?: bool}>  $columns
     */
    private function writeCsvFile(string $tempPath, array $request, iterable $rows, array $columns): int
    {
        $handle = fopen($tempPath, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Unable to open temporary file for CSV export.');
        }

        try {
            return $this->writeCsvStream($handle, $request, $rows, $columns);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  resource  $handle
     * @param  array<string, mixed>  $request
     * @param  iterable<FormSubmission>  $rows
     * @param  list<array{key: string, label: string, path?: string|null, redacted?: bool, encrypted?: bool}>  $columns
     */
    private function writeCsvStream($handle, array $request, iterable $rows, array $columns): int
    {
        $this->decryptionFailureCount = 0;
        $this->fileUrlFailureLogged = false;
        $guard = $this->resolveCsvInjectionGuard($request);
        $effectiveColumns = $this->filterColumns($columns, $request);
        $repeaterStrategy = $this->normalizeRepeaterStrategy($request['repeaterStrategy'] ?? 'json');
        $includeRedacted = ($request['includeRedacted'] ?? false) === true;
        $includeFileUrls = ($request['includeFileUrls'] ?? false) === true;
        $viewer = $this->extractViewer($request);
        $optionPaths = $this->extractStringList($request['meta']['optionPaths'] ?? null);
        $repeaterPaths = $this->extractRepeaterColumnSpec($request['meta']['repeaterColumns'] ?? null);
        $fieldDisks = $this->extractFieldDisks($request['meta']['fieldDisks'] ?? null);

        $header = $this->buildHeaders($effectiveColumns, $optionPaths, $repeaterStrategy, $repeaterPaths);
        if ($guard) {
            $header = array_map(self::neutralizeCsvCell(...), $header);
        }
        fputcsv($handle, $header, ',', '"', '');

        $rowCount = 0;
        foreach ($rows as $submission) {
            $expandedRows = $this->formatSubmissionRows(
                submission: $submission,
                columns: $effectiveColumns,
                optionPaths: $optionPaths,
                repeaterStrategy: $repeaterStrategy,
                repeaterColumns: $repeaterPaths,
                includeRedacted: $includeRedacted,
                includeFileUrls: $includeFileUrls,
                viewer: $viewer,
                fieldDisks: $fieldDisks,
            );

            foreach ($expandedRows as $values) {
                if ($guard) {
                    $values = array_map(self::neutralizeCsvCell(...), $values);
                }
                fputcsv($handle, $values, ',', '"', '');
                $rowCount++;
            }
        }

        return $rowCount;
    }

    /**
     * @param  array<string, mixed>  $request
     * @param  iterable<FormSubmission>  $rows
     * @param  list<array{key: string, label: string, path?: string|null, redacted?: bool, encrypted?: bool}>  $columns
     */
    private function writeXlsxFile(string $tempPath, array $request, iterable $rows, array $columns): int
    {
        if (! self::isXlsxAvailable()) {
            throw new FormBuilderException(
                message: 'XLSX export requires openspout/openspout to be installed.',
                errorCode: FormErrorCode::ExportFormatUnavailable->value,
                statusCode: 422,
            );
        }

        $this->decryptionFailureCount = 0;
        $this->fileUrlFailureLogged = false;
        $guard = $this->resolveCsvInjectionGuard($request);
        $effectiveColumns = $this->filterColumns($columns, $request);
        $repeaterStrategy = $this->normalizeRepeaterStrategy($request['repeaterStrategy'] ?? 'json');
        $includeRedacted = ($request['includeRedacted'] ?? false) === true;
        $includeFileUrls = ($request['includeFileUrls'] ?? false) === true;
        $viewer = $this->extractViewer($request);
        $optionPaths = $this->extractStringList($request['meta']['optionPaths'] ?? null);
        $repeaterPaths = $this->extractRepeaterColumnSpec($request['meta']['repeaterColumns'] ?? null);
        $fieldDisks = $this->extractFieldDisks($request['meta']['fieldDisks'] ?? null);

        $writerClass = 'OpenSpout\\Writer\\XLSX\\Writer';
        $rowClass = 'OpenSpout\\Common\\Entity\\Row';
        if (! class_exists($writerClass) || ! class_exists($rowClass)) {
            throw new FormBuilderException(
                message: 'XLSX export requires openspout/openspout to be installed.',
                errorCode: FormErrorCode::ExportFormatUnavailable->value,
                statusCode: 422,
            );
        }

        $writer = $this->instantiateOptionalClass($writerClass);
        $rowFactory = [$rowClass, 'fromValues'];
        if (! is_callable($rowFactory)) {
            throw new FormBuilderException(
                message: 'Installed openspout/openspout package does not support Row::fromValues().',
                errorCode: FormErrorCode::ExportFormatUnavailable->value,
                statusCode: 422,
            );
        }

        $this->invokeWriterMethod($writer, 'openToFile', [$tempPath]);

        try {
            $header = $this->buildHeaders($effectiveColumns, $optionPaths, $repeaterStrategy, $repeaterPaths);
            if ($guard) {
                $header = array_map(self::neutralizeCsvCell(...), $header);
            }
            $this->invokeWriterMethod($writer, 'addRow', [$rowFactory($header)]);

            $rowCount = 0;
            foreach ($rows as $submission) {
                $expandedRows = $this->formatSubmissionRows(
                    submission: $submission,
                    columns: $effectiveColumns,
                    optionPaths: $optionPaths,
                    repeaterStrategy: $repeaterStrategy,
                    repeaterColumns: $repeaterPaths,
                    includeRedacted: $includeRedacted,
                    includeFileUrls: $includeFileUrls,
                    viewer: $viewer,
                    fieldDisks: $fieldDisks,
                );

                foreach ($expandedRows as $values) {
                    if ($guard) {
                        $values = array_map(self::neutralizeCsvCell(...), $values);
                    }
                    $this->invokeWriterMethod($writer, 'addRow', [$rowFactory($values)]);
                    $rowCount++;
                }
            }

            return $rowCount;
        } finally {
            $this->invokeWriterMethod($writer, 'close');
        }
    }

    private function instantiateOptionalClass(string $className): object
    {
        if (! class_exists($className)) {
            throw new FormBuilderException(
                message: 'XLSX export requires openspout/openspout to be installed.',
                errorCode: FormErrorCode::ExportFormatUnavailable->value,
                statusCode: 422,
            );
        }

        return (new ReflectionClass($className))->newInstance();
    }

    /**
     * @param  list<mixed>  $arguments
     */
    private function invokeWriterMethod(object $writer, string $method, array $arguments = []): void
    {
        $callback = [$writer, $method];
        if (! is_callable($callback)) {
            throw new FormBuilderException(
                message: "Installed openspout/openspout package does not support Writer::{$method}().",
                errorCode: FormErrorCode::ExportFormatUnavailable->value,
                statusCode: 422,
            );
        }

        $callback(...$arguments);
    }

    /**
     * @param  list<array{key: string, label: string, path?: string|null, redacted?: bool, encrypted?: bool}>  $columns
     * @param  array<string, mixed>  $request
     * @return list<array{key: string, label: string, path?: string|null, redacted?: bool, encrypted?: bool}>
     */
    private function filterColumns(array $columns, array $request): array
    {
        $includeEncrypted = ($request['includeEncrypted'] ?? false) === true;
        $filtered = [];

        foreach ($columns as $column) {
            if (($column['encrypted'] ?? false) === true && ! $includeEncrypted) {
                continue;
            }

            $filtered[] = $column;
        }

        return $filtered;
    }

    /**
     * @param  list<array{key: string, label: string, path?: string|null, redacted?: bool, encrypted?: bool}>  $columns
     * @param  list<string>  $optionPaths
     * @param  array<string, list<string>>  $repeaterColumns
     * @return list<string>
     */
    private function buildHeaders(array $columns, array $optionPaths, string $repeaterStrategy, array $repeaterColumns): array
    {
        $headers = [
            'reference',
            'status',
            'submitted_at',
            'submitter',
            'form_version',
        ];

        $labelCounts = [];
        foreach ($columns as $column) {
            $labelCounts[$column['label']] = ($labelCounts[$column['label']] ?? 0) + 1;
        }

        foreach ($columns as $column) {
            $path = $column['path'] ?? $column['key'];
            $label = ($labelCounts[$column['label']] ?? 0) > 1
                ? "{$column['label']} ({$path})"
                : $column['label'];

            if ($repeaterStrategy === 'columns' && isset($repeaterColumns[$path])) {
                $subKeys = $repeaterColumns[$path];
                for ($i = 0; $i < self::MAX_REPEATER_COLUMNS; $i++) {
                    foreach ($subKeys as $subKey) {
                        $headers[] = "{$path}.{$i}.{$subKey}";
                    }
                }

                continue;
            }

            $headers[] = $label;
            if (in_array($path, $optionPaths, true)) {
                $headers[] = "{$path}__value";
            }
        }

        return $headers;
    }

    /**
     * @param  list<array{key: string, label: string, path?: string|null, redacted?: bool, encrypted?: bool}>  $columns
     * @param  list<string>  $optionPaths
     * @param  array<string, list<string>>  $repeaterColumns
     * @param  array<string, string>  $fieldDisks
     * @return list<list<string>>
     */
    private function formatSubmissionRows(
        FormSubmission $submission,
        array $columns,
        array $optionPaths,
        string $repeaterStrategy,
        array $repeaterColumns,
        bool $includeRedacted,
        bool $includeFileUrls,
        ?Authenticatable $viewer,
        array $fieldDisks = [],
    ): array {
        $decryptionFailed = false;
        $values = [];
        $displaySnapshot = [];

        try {
            $values = $submission->values($viewer);
        } catch (DecryptException $exception) {
            $decryptionFailed = true;
            $this->handleDecryptionFailure($submission, $exception);
        }

        try {
            $rawSnapshot = $submission->getAttribute('display_snapshot');
            if (is_array($rawSnapshot)) {
                $displaySnapshot = $rawSnapshot;
            }
        } catch (DecryptException $exception) {
            if (! $decryptionFailed) {
                $decryptionFailed = true;
                $this->handleDecryptionFailure($submission, $exception);
            }
        }

        $baseCells = [
            $submission->reference,
            $submission->status,
            $submission->submitted_at?->setTimezone('UTC')->toIso8601String() ?? '',
            $this->formatSubmitter($submission),
            (string) $submission->form_version,
        ];

        $rowRepeaterPath = null;
        $rowRepeaterItems = [];
        if ($repeaterStrategy === 'rows') {
            foreach ($columns as $column) {
                $path = $column['path'] ?? $column['key'];
                if (isset($repeaterColumns[$path])) {
                    $raw = PathResolver::get($values, $path);
                    if (is_array($raw) && $raw !== [] && array_is_list($raw)) {
                        $rowRepeaterPath = $path;
                        $rowRepeaterItems = $raw;

                        break;
                    }
                }
            }
        }

        if ($rowRepeaterPath !== null) {
            $output = [];
            foreach ($rowRepeaterItems as $item) {
                $itemValues = $values;
                PathResolver::set($itemValues, $rowRepeaterPath, $item);
                $output[] = $this->assembleRow(
                    baseCells: $baseCells,
                    values: $itemValues,
                    displaySnapshot: $displaySnapshot,
                    columns: $columns,
                    optionPaths: $optionPaths,
                    repeaterStrategy: 'json',
                    repeaterColumns: $repeaterColumns,
                    includeRedacted: $includeRedacted,
                    includeFileUrls: $includeFileUrls,
                    decryptionFailed: $decryptionFailed,
                    tenantId: TenantContext::normalize($submission->tenant_id),
                    fieldDisks: $fieldDisks,
                );
            }

            return $output;
        }

        return [
            $this->assembleRow(
                baseCells: $baseCells,
                values: $values,
                displaySnapshot: $displaySnapshot,
                columns: $columns,
                optionPaths: $optionPaths,
                repeaterStrategy: $repeaterStrategy,
                repeaterColumns: $repeaterColumns,
                includeRedacted: $includeRedacted,
                includeFileUrls: $includeFileUrls,
                decryptionFailed: $decryptionFailed,
                tenantId: TenantContext::normalize($submission->tenant_id),
                fieldDisks: $fieldDisks,
            ),
        ];
    }

    /**
     * @param  list<string>  $baseCells
     * @param  array<string, mixed>  $values
     * @param  array<array-key, mixed>  $displaySnapshot
     * @param  list<array{key: string, label: string, path?: string|null, redacted?: bool, encrypted?: bool}>  $columns
     * @param  list<string>  $optionPaths
     * @param  array<string, list<string>>  $repeaterColumns
     * @param  array<string, string>  $fieldDisks
     * @return list<string>
     */
    private function assembleRow(
        array $baseCells,
        array $values,
        array $displaySnapshot,
        array $columns,
        array $optionPaths,
        string $repeaterStrategy,
        array $repeaterColumns,
        bool $includeRedacted,
        bool $includeFileUrls,
        bool $decryptionFailed,
        ?string $tenantId = null,
        array $fieldDisks = [],
    ): array {
        $cells = $baseCells;

        foreach ($columns as $column) {
            $path = $column['path'] ?? $column['key'];
            $isRedacted = ($column['redacted'] ?? false) === true;

            if ($repeaterStrategy === 'columns' && isset($repeaterColumns[$path])) {
                $subKeys = $repeaterColumns[$path];
                $rawItems = $decryptionFailed ? [] : PathResolver::get($values, $path);
                $items = is_array($rawItems) && array_is_list($rawItems) ? $rawItems : [];

                for ($i = 0; $i < self::MAX_REPEATER_COLUMNS; $i++) {
                    $item = $items[$i] ?? null;
                    foreach ($subKeys as $subKey) {
                        if ($decryptionFailed) {
                            $cells[] = self::UNREADABLE_MARKER;

                            continue;
                        }
                        if ($isRedacted && ! $includeRedacted) {
                            $cells[] = Redactor::MASK;

                            continue;
                        }
                        $val = is_array($item) ? ($item[$subKey] ?? null) : null;
                        $subPath = "{$path}.*.{$subKey}";
                        $cells[] = $this->stringifyCell($val, $includeFileUrls, $tenantId, $fieldDisks[$subPath] ?? ($fieldDisks[$path] ?? null));
                    }
                }

                continue;
            }

            if ($decryptionFailed) {
                $cells[] = self::UNREADABLE_MARKER;
                if (in_array($path, $optionPaths, true)) {
                    $cells[] = self::UNREADABLE_MARKER;
                }

                continue;
            }

            if ($isRedacted && ! $includeRedacted) {
                $cells[] = Redactor::MASK;
                if (in_array($path, $optionPaths, true)) {
                    $cells[] = Redactor::MASK;
                }

                continue;
            }

            $rawValue = PathResolver::get($values, $path);
            $fieldDisk = $fieldDisks[$path] ?? null;

            if (in_array($path, $optionPaths, true)) {
                $labelMap = $displaySnapshot[$path] ?? null;
                $cells[] = $this->formatOptionLabel($rawValue, is_array($labelMap) ? $labelMap : []);
                $cells[] = $this->stringifyCell($rawValue, $includeFileUrls, $tenantId, $fieldDisk);

                continue;
            }

            $cells[] = $this->stringifyCell($rawValue, $includeFileUrls, $tenantId, $fieldDisk);
        }

        return $cells;
    }

    /**
     * @param  array<array-key, mixed>  $labelMap
     */
    private function formatOptionLabel(mixed $value, array $labelMap): string
    {
        if ($value === null) {
            return '';
        }

        if (is_array($value)) {
            $labels = [];
            foreach ($value as $item) {
                if (is_int($item) || is_string($item)) {
                    $key = (string) $item;
                    $labels[] = isset($labelMap[$key]) && is_string($labelMap[$key]) ? $labelMap[$key] : $key;
                }
            }

            return implode('; ', $labels);
        }

        if (is_int($value) || is_string($value)) {
            $key = (string) $value;

            return isset($labelMap[$key]) && is_string($labelMap[$key]) ? $labelMap[$key] : $key;
        }

        return $this->stringifyCell($value, false);
    }

    private function stringifyCell(mixed $value, bool $includeFileUrls, ?string $tenantId = null, ?string $fieldDisk = null): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value) || is_string($value)) {
            return (string) $value;
        }

        if (is_array($value)) {
            if ($this->isFileRef($value)) {
                return $this->formatFileRef($value, $includeFileUrls, $tenantId, $fieldDisk);
            }

            if (array_is_list($value) && $value !== [] && $this->isFileRef($value[0])) {
                $parts = [];
                foreach ($value as $item) {
                    if (is_array($item) && $this->isFileRef($item)) {
                        $parts[] = $this->formatFileRef($item, $includeFileUrls, $tenantId, $fieldDisk);
                    }
                }

                return implode('; ', $parts);
            }

            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return is_string($encoded) ? $encoded : '';
        }

        return '';
    }

    private function isFileRef(mixed $value): bool
    {
        return is_array($value)
            && isset($value['disk'], $value['path'])
            && is_string($value['disk'])
            && is_string($value['path'])
            && $value['disk'] !== ''
            && $value['path'] !== '';
    }

    /**
     * Format a file reference, restricting temporary URL generation strictly to the field's
     * configured upload disk and active tenant path prefix (SEC-014 defense-in-depth).
     *
     * @param  array<array-key, mixed>  $file
     */
    private function formatFileRef(array $file, bool $includeFileUrls, ?string $tenantId = null, ?string $fieldDisk = null): string
    {
        $name = isset($file['name']) && is_string($file['name']) && $file['name'] !== ''
            ? $file['name']
            : (isset($file['path']) && is_string($file['path']) ? basename($file['path']) : 'file');

        if (! $includeFileUrls) {
            return $name;
        }

        $diskName = isset($file['disk']) && is_string($file['disk']) ? trim($file['disk']) : '';
        $path = isset($file['path']) && is_string($file['path']) ? trim($file['path']) : '';
        if (
            $diskName === ''
            || $path === ''
            || str_contains($path, "\0")
            || str_contains($path, '\\')
            || str_starts_with($path, '/')
            || str_starts_with($path, '//')
            || str_contains($path, '..')
            || preg_match('/\A[a-z][a-z0-9+.-]*:/i', $path) === 1
        ) {
            return $name;
        }

        $allowedDisk = $this->resolveAllowedUploadDisk($fieldDisk);
        if (! hash_equals($allowedDisk, $diskName)) {
            return $name;
        }

        if (! $this->pathMatchesTenantPrefix($path, $tenantId)) {
            return $name;
        }

        try {
            $downloadTtl = $this->readIntConfig('form-builder.export.download_ttl_minutes', 1440);
            // File URLs embedded in exports must use a strictly shorter TTL than the export download itself.
            $fileUrlTtl = max(1, min(60, $downloadTtl > 1 ? intdiv($downloadTtl, 4) : 1));
            $expiresAt = now()->addMinutes($fileUrlTtl);
            $disk = Storage::disk($allowedDisk);
            $url = $disk->temporaryUrl($path, $expiresAt);

            return "{$name} ({$url})";
        } catch (Throwable $exception) {
            $this->handleFileUrlFailure($allowedDisk, $exception);

            return $name;
        }
    }

    private function resolveAllowedUploadDisk(?string $fieldDisk): string
    {
        if (is_string($fieldDisk) && trim($fieldDisk) !== '') {
            return trim($fieldDisk);
        }

        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $config = $container->make('config');
            foreach (['form-builder.uploads.disk', 'form-builder.uploads.temp_disk', 'filesystems.default'] as $key) {
                $value = $config->get($key);
                if (is_string($value) && trim($value) !== '') {
                    return trim($value);
                }
            }
        }

        return 'local';
    }

    private function pathMatchesTenantPrefix(string $normalizedPath, ?string $tenantId): bool
    {
        $segments = explode('/', $normalizedPath);
        array_pop($segments);

        if ($tenantId === null) {
            foreach ($segments as $segment) {
                if (preg_match('/\At_[0-9a-f]{24}\z/i', $segment) === 1) {
                    return false;
                }
            }

            return true;
        }

        $tenantSegment = TenantContext::pathSegment($tenantId);
        $hasActiveTenantPrefix = ($segments[0] ?? null) === $tenantId
            || ($tenantSegment !== null && in_array($tenantSegment, $segments, true));

        if (! $hasActiveTenantPrefix) {
            return false;
        }

        foreach ($segments as $segment) {
            if (
                preg_match('/\At_[0-9a-f]{24}\z/i', $segment) === 1
                && ($tenantSegment === null || ! hash_equals(strtolower($tenantSegment), strtolower($segment)))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, string>
     */
    private function extractFieldDisks(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $path => $disk) {
            if (is_string($path) && $path !== '' && is_string($disk) && trim($disk) !== '') {
                $result[$path] = trim($disk);
            }
        }

        return $result;
    }

    private function formatSubmitter(FormSubmission $submission): string
    {
        if ($submission->submitter_id !== null && $submission->submitter_id !== '') {
            return ($submission->submitter_type ?? 'user').':'.$submission->submitter_id;
        }

        if ($submission->guest_email_hash !== null && $submission->guest_email_hash !== '') {
            return 'guest';
        }

        return 'anonymous';
    }

    private function handleDecryptionFailure(FormSubmission $submission, DecryptException $exception): void
    {
        $this->decryptionFailureCount++;
        $container = $this->resolveContainer();

        if ($container->bound(Dispatcher::class)) {
            $container->make(Dispatcher::class)->dispatch(new SubmissionDecryptionFailed(
                submissionId: $submission->id,
                formKey: $submission->form_key,
                tenantId: $submission->tenant_id,
                exceptionClass: $exception::class,
            ));
        }

        try {
            if ($container->bound('log')) {
                Log::warning('Submission payload decryption failed during export.', [
                    'submission_id' => $submission->id,
                    'form_key' => $submission->form_key,
                    'exception' => $exception::class,
                ]);
            }
        } catch (Throwable) {
            // Logging failures must not abort export streaming.
        }
    }

    private function handleFileUrlFailure(string $disk, Throwable $exception): void
    {
        if ($this->fileUrlFailureLogged) {
            return;
        }

        $this->fileUrlFailureLogged = true;
        $container = $this->resolveContainer();

        try {
            if ($container->bound('log')) {
                $context = [
                    'disk' => $disk,
                    'exception' => $exception::class,
                ];

                if ($exception::class === RuntimeException::class) {
                    Log::debug('form_builder.export.file_url_generation_unavailable', $context);
                } else {
                    Log::warning('form_builder.export.file_url_generation_failed', $context);
                }
            }
        } catch (Throwable) {
            // Logging failures must not abort export streaming.
        }
    }

    private function normalizeFormat(string $format): string
    {
        $normalized = strtolower(trim($format));
        if ($normalized !== 'csv' && $normalized !== 'xlsx') {
            throw new FormBuilderException(
                message: "Unsupported export format [{$format}].",
                errorCode: FormErrorCode::ExportFormatUnavailable->value,
                statusCode: 422,
            );
        }

        return $normalized;
    }

    private function normalizeRepeaterStrategy(mixed $strategy): string
    {
        $normalized = is_string($strategy) ? strtolower(trim($strategy)) : 'json';

        return in_array($normalized, ['json', 'columns', 'rows'], true) ? $normalized : 'json';
    }

    private function resolveFilename(mixed $filename, string $format): string
    {
        if (is_string($filename) && trim($filename) !== '') {
            $clean = basename(str_replace('\\', '/', trim($filename)));
            $clean = preg_replace('/[^A-Za-z0-9._-]/', '_', $clean) ?? 'submissions';
            if ($clean !== '') {
                return str_ends_with(strtolower($clean), ".{$format}") ? $clean : "{$clean}.{$format}";
            }
        }

        return "submissions.{$format}";
    }

    /**
     * @param  array<string, mixed>  $request
     */
    private function resolveCsvInjectionGuard(array $request): bool
    {
        if (array_key_exists('csvInjectionGuard', $request) && is_bool($request['csvInjectionGuard'])) {
            return $request['csvInjectionGuard'];
        }

        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return true;
        }

        return (bool) $container->make('config')->get('form-builder.export.csv_injection_guard', true);
    }

    /**
     * @param  array<string, mixed>  $request
     */
    private function extractViewer(array $request): ?Authenticatable
    {
        $viewer = $request['meta']['viewer'] ?? null;

        return $viewer instanceof Authenticatable ? $viewer : null;
    }

    /**
     * @return list<string>
     */
    private function extractStringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $item) {
            if (is_string($item) && $item !== '') {
                $result[] = $item;
            }
        }

        return $result;
    }

    /**
     * @return array<string, list<string>>
     */
    private function extractRepeaterColumnSpec(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $path => $subKeys) {
            if (! is_string($path) || $path === '' || ! is_array($subKeys)) {
                continue;
            }

            $keys = $this->extractStringList($subKeys);
            if ($keys !== []) {
                $result[$path] = $keys;
            }
        }

        return $result;
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? IlluminateContainer::getInstance();
    }

    private function readIntConfig(string $key, int $default): int
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return $default;
        }

        $raw = $container->make('config')->get($key, $default);

        return is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : $default);
    }
}
