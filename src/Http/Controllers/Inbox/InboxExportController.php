<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Inbox;

use Carbon\CarbonImmutable;
use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Events\Submissions\SubmissionExportRequested;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Jobs\ExportSubmissionsJob;
use Eidos\Forms\Models\FormSubmissionExport;
use Eidos\Forms\Policies\FormSubmissionPolicy;
use Eidos\Forms\Submissions\SubmissionExporter;
use Eidos\Forms\Submissions\SubmissionQuery;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Workflows\Resolvers\AbilityApproverResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class InboxExportController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly FormBuilderRegistry $registry,
        private readonly FormSubmissionPolicy $policy,
        private readonly SubmissionExporter $exporter,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function store(Request $request, string $formKey): Response
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->errorResponse(FormErrorCode::Unauthenticated, 'Authentication is required.', 401);
        }

        if (! $this->policy->export($user, $formKey)) {
            return $this->errorResponse(FormErrorCode::Forbidden, 'You are not allowed to export submissions for this form.', 403);
        }

        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'format' => ['nullable', 'string', 'in:csv,xlsx'],
            'repeaterStrategy' => ['nullable', 'string', 'in:json,columns,rows'],
            'includeRedacted' => ['nullable', 'boolean'],
            'includeEncrypted' => ['nullable', 'boolean'],
            'includeFileUrls' => ['nullable', 'boolean'],
            'filters' => ['nullable', 'array'],
            'columns' => ['nullable', 'array'],
            'columns.*' => ['string', 'max:191'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The given export request is invalid.',
                'details' => ['errors' => $validator->errors()->toArray()],
            ], 422, self::SECURITY_HEADERS);
        }

        $format = strtolower($request->string('format', 'csv')->toString());
        $allowedFormats = $this->readAllowedFormats();
        if (! in_array($format, $allowedFormats, true) || ($format === 'xlsx' && ! SubmissionExporter::isXlsxAvailable())) {
            return $this->errorResponse(
                FormErrorCode::ExportFormatUnavailable,
                "Export format [{$format}] is not available.",
                422,
            );
        }

        $includeRedacted = $request->boolean('includeRedacted');
        $includeEncrypted = $request->boolean('includeEncrypted');
        $includeFileUrls = $request->boolean('includeFileUrls');
        if (($includeRedacted || $includeEncrypted || $includeFileUrls) && ! $this->policy->exportSensitive($user, $formKey)) {
            return $this->errorResponse(
                FormErrorCode::Forbidden,
                'Sensitive export options require the export-sensitive permission.',
                403,
            );
        }

        $identity = AbilityApproverResolver::actorIdentity($user);

        // Enforce at most one active export per (tenant, form, requester).
        $inProgress = FormSubmissionExport::query()
            ->withoutGlobalScope('tenant')
            ->where('form_key', $formKey)
            ->where('requested_by_type', $identity['type'])
            ->where('requested_by_id', $identity['id'])
            ->whereIn('status', [FormSubmissionExport::STATUS_QUEUED, FormSubmissionExport::STATUS_RUNNING]);
        if ($tenantId === null) {
            $inProgress->whereNull('tenant_id');
        } else {
            $inProgress->where('tenant_id', $tenantId);
        }

        $existing = $inProgress->first();
        if ($existing instanceof FormSubmissionExport) {
            return new JsonResponse([
                'error' => FormErrorCode::ExportInProgress->value,
                'code' => FormErrorCode::ExportInProgress->value,
                'message' => 'An export is already in progress for this form.',
                'details' => ['export' => $existing->toStatusArray()],
            ], 409, self::SECURITY_HEADERS);
        }

        $form = $this->registry->hasForm($formKey) ? $this->registry->resolve($formKey) : null;
        $rawFilters = $request->input('filters', $request->query());
        /** @var array<string, mixed> $filters */
        $filters = is_array($rawFilters) ? $rawFilters : [];

        try {
            $query = $this->buildQuery($formKey, $form, $tenantId, $filters, $user);
        } catch (Throwable $exception) {
            return $this->errorResponse(FormErrorCode::ValidationFailed, $exception->getMessage(), 422);
        }

        $columns = $this->resolveColumns($query, $request->input('columns'));
        $repeaterStrategy = $request->string('repeaterStrategy', 'json')->toString();
        $options = [
            'repeaterStrategy' => $repeaterStrategy,
            'includeRedacted' => $includeRedacted,
            'includeEncrypted' => $includeEncrypted,
            'includeFileUrls' => $includeFileUrls,
        ];

        $syncMaxRows = $this->readPositiveIntConfig('form-builder.export.sync_max_rows', 1000);
        $rowCount = $query->toEloquent()->count();

        if ($rowCount <= $syncMaxRows) {
            $safeFormKey = preg_replace('/[^A-Za-z0-9._-]/', '_', $formKey) ?? 'submissions';

            try {
                return $this->exporter->streamResponse(
                    request: [
                        'format' => $format,
                        'filename' => "{$safeFormKey}-export.{$format}",
                        'repeaterStrategy' => $repeaterStrategy,
                        'includeRedacted' => $includeRedacted,
                        'includeEncrypted' => $includeEncrypted,
                        'includeFileUrls' => $includeFileUrls,
                        'meta' => ['viewer' => $user],
                    ],
                    rows: $query->toEloquent()->reorder('id')->lazyById(500),
                    columns: $columns,
                );
            } catch (FormBuilderException $exception) {
                return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
            }
        }

        $export = new FormSubmissionExport;
        $export->fill([
            'tenant_id' => $tenantId,
            'form_key' => $formKey,
            'requested_by_type' => $identity['type'],
            'requested_by_id' => $identity['id'],
            'format' => $format,
            'filters' => $filters,
            'columns' => $columns,
            'options' => $options,
            'status' => FormSubmissionExport::STATUS_QUEUED,
        ]);
        $export->save();

        if ($this->container->bound(Dispatcher::class)) {
            $this->container->make(Dispatcher::class)->dispatch(new SubmissionExportRequested($export));
        }

        $job = new ExportSubmissionsJob($export->id, $tenantId);
        $queueName = $this->readNullableStringConfig('form-builder.export.queue');
        if ($queueName !== null) {
            $job->onQueue($queueName);
        }
        Bus::dispatch($job);

        return new JsonResponse(['export' => $export->toStatusArray()], 202, self::SECURITY_HEADERS);
    }

    public function show(Request $request, string $formKey, string $export): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->errorResponse(FormErrorCode::Unauthenticated, 'Authentication is required.', 401);
        }

        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $record = $this->findScopedExport($formKey, $export, $tenantId);
        if ($record === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested export could not be found.', 404);
        }

        if (! $this->isMatchingRequester($record, $user)) {
            return $this->errorResponse(FormErrorCode::Forbidden, 'You are not allowed to access this export.', 403);
        }

        $downloadUrl = null;
        if (
            $record->status === FormSubmissionExport::STATUS_COMPLETED
            && ! $record->isExpired()
            && $this->container->bound('router')
            && $this->container->make('router')->has('form-builder.admin.inbox.exports.download')
        ) {
            $expiresAt = $record->expires_at ?? CarbonImmutable::now('UTC')->addMinutes(60);
            $downloadUrl = URL::temporarySignedRoute('form-builder.admin.inbox.exports.download', $expiresAt, [
                'formKey' => $record->form_key,
                'export' => $record->id,
            ]);
        }

        return new JsonResponse(['export' => $record->toStatusArray($downloadUrl)], 200, self::SECURITY_HEADERS);
    }

    public function download(Request $request, string $formKey, string $export): Response
    {
        if (! URL::hasValidSignature($request)) {
            return $this->errorResponse(FormErrorCode::InvalidSignature, 'The export download link is invalid or has expired.', 403);
        }

        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->errorResponse(FormErrorCode::Unauthenticated, 'Authentication is required.', 401);
        }

        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $record = $this->findScopedExport($formKey, $export, $tenantId);
        if ($record === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested export could not be found.', 404);
        }

        if (! $this->isMatchingRequester($record, $user)) {
            return $this->errorResponse(FormErrorCode::Forbidden, 'You are not allowed to download this export.', 403);
        }

        if ($record->isExpired()) {
            return $this->errorResponse(FormErrorCode::ExportExpired, 'This export download has expired.', 410);
        }

        if ($record->status !== FormSubmissionExport::STATUS_COMPLETED || $record->path === null || trim($record->path) === '') {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested export artifact is not available.', 404);
        }

        $configuredDisk = $this->readStringConfig('form-builder.export.disk', 'local');
        $diskName = $record->disk !== null && trim($record->disk) !== '' ? trim($record->disk) : $configuredDisk;
        if (! hash_equals($configuredDisk, $diskName)) {
            return $this->errorResponse(FormErrorCode::Forbidden, 'The export storage disk does not match configuration.', 403);
        }

        try {
            $safePath = SubmissionExporter::sanitizeStoragePath($record->path);
        } catch (\InvalidArgumentException) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested export artifact is not available.', 404);
        }

        $disk = Storage::disk($configuredDisk);
        if (! $disk->exists($safePath)) {
            return $this->errorResponse(FormErrorCode::ExportExpired, 'This export artifact is no longer available.', 410);
        }

        $safeFormKey = preg_replace('/[^A-Za-z0-9._-]/', '_', $record->form_key) ?? 'submissions';
        $filename = "{$safeFormKey}-{$record->id}.{$record->format}";

        return $disk->download($safePath, $filename, self::SECURITY_HEADERS);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildQuery(
        string $formKey,
        ?AbstractForm $form,
        ?string $tenantId,
        array $filters,
        Authenticatable $user,
    ): SubmissionQuery {
        $query = (new SubmissionQuery(formKey: $formKey, form: $form, tenantId: $tenantId))
            ->authorizeFor($user);

        if (isset($filters['status']) && is_array($filters['status'])) {
            $statuses = [];
            foreach ($filters['status'] as $status) {
                if (is_string($status) && trim($status) !== '') {
                    $statuses[] = trim($status);
                }
            }
            if ($statuses !== []) {
                $query = $query->status($statuses);
            }
        }

        $from = isset($filters['from']) && is_string($filters['from']) && trim($filters['from']) !== ''
            ? CarbonImmutable::parse($filters['from'])
            : null;
        $to = isset($filters['to']) && is_string($filters['to']) && trim($filters['to']) !== ''
            ? CarbonImmutable::parse($filters['to'])
            : null;
        if ($from !== null || $to !== null) {
            $query = $query->submittedBetween($from, $to);
        }

        if (isset($filters['q']) && is_string($filters['q']) && trim($filters['q']) !== '') {
            $query = $query->search($filters['q']);
        }

        if (isset($filters['filter']) && is_array($filters['filter'])) {
            foreach ($filters['filter'] as $path => $spec) {
                if (! is_string($path) || ! is_array($spec) || ! isset($spec['op']) || ! is_string($spec['op'])) {
                    continue;
                }
                $operator = Operator::tryFrom($spec['op']);
                if ($operator === null) {
                    continue;
                }
                $query = $query->whereField($path, $operator, $spec['value'] ?? null);
            }
        }

        return $query;
    }

    /**
     * @return list<array{key: string, label: string, path?: string|null, redacted?: bool, encrypted?: bool}>
     */
    private function resolveColumns(SubmissionQuery $query, mixed $requestedColumns): array
    {
        $available = $query->columns();
        $allowed = null;
        if (is_array($requestedColumns)) {
            $allowed = [];
            foreach ($requestedColumns as $path) {
                if (is_string($path) && trim($path) !== '') {
                    $allowed[trim($path)] = true;
                }
            }
        }

        $columns = [];
        foreach ($available as $col) {
            if ($allowed !== null && ! isset($allowed[$col['path']])) {
                continue;
            }
            $columns[] = [
                'key' => $col['path'],
                'label' => $col['label'] ?? ucwords(str_replace(['_', '.'], ' ', $col['path'])),
                'path' => $col['path'],
            ];
        }

        return $columns;
    }

    private function findScopedExport(string $formKey, string $exportId, ?string $tenantId): ?FormSubmissionExport
    {
        $query = FormSubmissionExport::query()
            ->withoutGlobalScope('tenant')
            ->where('form_key', $formKey)
            ->whereKey($exportId);

        if ($tenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $tenantId);
        }

        $record = $query->first();

        return $record instanceof FormSubmissionExport ? $record : null;
    }

    private function isMatchingRequester(FormSubmissionExport $export, Authenticatable $user): bool
    {
        $identity = AbilityApproverResolver::actorIdentity($user);

        return $identity['id'] !== ''
            && hash_equals($export->requested_by_type, $identity['type'])
            && hash_equals($export->requested_by_id, $identity['id']);
    }

    /**
     * @return list<string>
     */
    private function readAllowedFormats(): array
    {
        if (! $this->container->bound('config')) {
            return ['csv', 'xlsx'];
        }

        $raw = $this->container->make('config')->get('form-builder.export.formats', ['csv', 'xlsx']);
        if (! is_array($raw)) {
            return ['csv'];
        }

        $formats = [];
        foreach ($raw as $format) {
            if (is_string($format) && trim($format) !== '') {
                $formats[] = strtolower(trim($format));
            }
        }

        return $formats === [] ? ['csv'] : $formats;
    }

    private function readStringConfig(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $raw = $this->container->make('config')->get($key, $default);

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : $default;
    }

    private function readNullableStringConfig(string $key): ?string
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        $raw = $this->container->make('config')->get($key);

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
    }

    private function readPositiveIntConfig(string $key, int $default): int
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $raw = $this->container->make('config')->get($key, $default);

        return is_int($raw) && $raw >= 1 ? $raw : (is_numeric($raw) && (int) $raw >= 1 ? (int) $raw : $default);
    }

    private function errorResponse(FormErrorCode $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'error' => $code->value,
            'code' => $code->value,
            'message' => $message,
        ], $status, self::SECURITY_HEADERS);
    }
}
