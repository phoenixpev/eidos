<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Eidos\Forms\Events\SensitiveDataExported;
use Eidos\Forms\Exceptions\InvalidPrivacyStateException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Exceptions\PrivacyAccessLogException;
use Eidos\Forms\Privacy\Dsr\DsrService;
use Eidos\Forms\Privacy\Dsr\DsrStatus;
use Eidos\Forms\Privacy\Dsr\DsrType;
use Eidos\Forms\Privacy\Dsr\DsrVerification;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Masking\RevealService;
use Eidos\Forms\Privacy\Models\FormDsrRequest;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class PrivacyDsrController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly DsrService $dsr,
        private readonly RevealService $revealService,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'view', 'form-builder.privacy.view');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;

        $validator = $this->validatorFactory->make($request->query(), [
            'status' => ['nullable', 'string', 'in:received,verified,planning,planned,processing,completed,failed,rejected,cancelled'],
            'type' => ['nullable', 'string', 'in:access,erasure'],
            'overdue' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $query = FormDsrRequest::query()
            ->forTenant($tenantId)
            ->orderByDesc('received_at');

        $status = $request->query('status');
        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        $type = $request->query('type');
        if (is_string($type) && $type !== '') {
            $query->where('type', $type);
        }

        if ($request->query->has('overdue') && $request->boolean('overdue')) {
            $query->where('due_at', '<', CarbonImmutable::now('UTC'))
                ->whereNotIn('status', [
                    DsrStatus::Completed->value,
                    DsrStatus::Rejected->value,
                    DsrStatus::Cancelled->value,
                ]);
        }

        $rawPerPage = $request->query('per_page', 25);
        $perPage = is_numeric($rawPerPage) ? max(1, min(100, (int) $rawPerPage)) : 25;
        $paginator = $query->paginate($perPage);

        $data = [];
        foreach ($paginator->items() as $item) {
            $data[] = $this->serializeRequest($item, includePlan: false);
        }

        return new JsonResponse([
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function store(Request $request): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'dsr', 'form-builder.privacy.dsr');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;

        $validator = $this->validatorFactory->make($request->all(), [
            'type' => ['required', 'string', 'in:access,erasure'],
            'subject' => ['required', 'array'],
            'subject.email' => ['nullable', 'string', 'max:320'],
            'subject.phone' => ['nullable', 'string', 'max:64'],
            'subject.government_id' => ['nullable', 'string', 'max:128'],
            'subject.identifiers' => ['nullable', 'array', 'max:20'],
            'subject.identifiers.*.type' => ['required_with:subject.identifiers', 'string', 'max:32'],
            'subject.identifiers.*.value' => ['required_with:subject.identifiers', 'string', 'max:512'],
            'subject.user_type' => ['nullable', 'string', 'max:255'],
            'subject.user_id' => ['nullable', 'string', 'max:64'],
            'received_at' => ['nullable', 'date'],
            'verification' => ['nullable', 'array'],
            'verification.method' => ['required_with:verification', 'string', 'in:authenticated_account,email_link,document_check,other'],
            'verification.note' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $rawType = $request->input('type');
        $dsrType = DsrType::from(is_string($rawType) ? $rawType : 'access');
        $subject = $this->buildSubjectIdentity($request->input('subject'), $tenantId);

        if ($subject->isEmpty()) {
            return $this->validationFailedResponse(['subject' => ['At least one subject identifier or user reference is required.']]);
        }

        $verification = null;
        $rawVerification = $request->input('verification');
        if (is_array($rawVerification) && isset($rawVerification['method']) && is_string($rawVerification['method'])) {
            $note = isset($rawVerification['note']) && is_string($rawVerification['note'])
                ? $rawVerification['note']
                : null;
            $verification = new DsrVerification($rawVerification['method'], $note);
        }

        $rawReceivedAt = $request->input('received_at');
        $receivedAt = is_string($rawReceivedAt) && trim($rawReceivedAt) !== ''
            ? CarbonImmutable::parse($rawReceivedAt)
            : null;

        try {
            $created = $this->dsr->create(
                type: $dsrType,
                subject: $subject,
                verification: $verification,
                requestedBy: $user,
                receivedAt: $receivedAt,
                tenantId: $tenantId,
            );
        } catch (InvalidPrivacyStateException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        } catch (InvalidArgumentException $exception) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => $exception->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
        }

        return new JsonResponse([
            'data' => $this->serializeRequest($created, includePlan: false),
        ], Response::HTTP_CREATED, self::SECURITY_HEADERS);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'view', 'form-builder.privacy.view');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;
        $record = $this->findScopedRequest($id, $tenantId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        $userGate = Gate::forUser($user);
        $includePlan = $userGate->allows($this->resolveAbility('dsr', 'form-builder.privacy.dsr'))
            || $userGate->allows($this->resolveAbility('erase', 'form-builder.privacy.erase'));

        return new JsonResponse([
            'data' => $this->serializeRequest($record, includePlan: $includePlan),
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function verify(Request $request, string $id): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'dsr', 'form-builder.privacy.dsr');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;
        $record = $this->findScopedRequest($id, $tenantId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'method' => ['required', 'string', 'in:authenticated_account,email_link,document_check,other'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $rawMethod = $request->input('method');
        $method = is_string($rawMethod) ? $rawMethod : '';
        $note = $this->nullableTrimmedString($request->input('note'));

        try {
            $verified = $this->dsr->verify($record, new DsrVerification($method, $note), $user);
        } catch (InvalidPrivacyStateException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        return new JsonResponse([
            'data' => $this->serializeRequest($verified, includePlan: true),
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function dryRun(Request $request, string $id): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'dsr', 'form-builder.privacy.dsr');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;
        $record = $this->findScopedRequest($id, $tenantId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'scan' => ['nullable', 'boolean'],
            'excluded_record_ids' => ['nullable', 'array', 'max:1000'],
            'excluded_record_ids.*' => ['string', 'max:64'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $scan = $request->boolean('scan');
        /** @var list<string> $excluded */
        $excluded = [];
        $rawExcluded = $request->input('excluded_record_ids');
        if (is_array($rawExcluded)) {
            foreach ($rawExcluded as $entry) {
                if (is_string($entry) && trim($entry) !== '') {
                    $excluded[] = trim($entry);
                }
            }
        }

        try {
            $report = $this->dsr->dryRun(
                request: $record,
                by: $user,
                scan: $scan,
                excludedRecordIds: $excluded,
            );
        } catch (InvalidPrivacyStateException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $fresh = $record->fresh() ?? $record;

        return new JsonResponse([
            'data' => $this->serializeRequest($fresh, includePlan: true),
            'report' => $report->toArray(),
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function execute(Request $request, string $id): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'erase', 'form-builder.privacy.erase');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;
        $record = $this->findScopedRequest($id, $tenantId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'confirm_hash' => ['required', 'string', 'max:128'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $rawHash = $request->input('confirm_hash');
        $confirmHash = is_string($rawHash) ? trim($rawHash) : '';

        try {
            $completed = $this->dsr->execute(
                request: $record,
                confirmHash: $confirmHash,
                by: $user,
            );
        } catch (InvalidPrivacyStateException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        return new JsonResponse([
            'data' => $this->serializeRequest($completed, includePlan: true),
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function export(Request $request, string $id): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'export_sensitive', 'form-builder.privacy.export-sensitive');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;
        $record = $this->findScopedRequest($id, $tenantId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'include_pdf' => ['nullable', 'boolean'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        try {
            $exported = $this->dsr->export(
                request: $record,
                by: $user,
                includePdf: $request->boolean('include_pdf'),
            );
        } catch (InvalidPrivacyStateException $exception) {
            if ($exception->statusCode >= 500) {
                $this->reportException($exception);
            }

            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        // Consume the one-time AES-256 ZIP password immediately; it is never persisted or logged.
        $password = $this->dsr->consumeLastExportPassword();

        return new JsonResponse([
            'data' => $this->serializeRequest($exported, includePlan: false),
            'password' => $password,
            'downloadUrl' => $this->buildDownloadUrl($exported->id),
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'dsr', 'form-builder.privacy.dsr');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;
        $record = $this->findScopedRequest($id, $tenantId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'reason' => ['required', 'string', 'min:1', 'max:2000'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $rawReason = $request->input('reason');
        $reason = is_string($rawReason) ? trim($rawReason) : '';

        try {
            $rejected = $this->dsr->reject($record, $reason, $user);
        } catch (InvalidPrivacyStateException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        return new JsonResponse([
            'data' => $this->serializeRequest($rejected, includePlan: false),
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'dsr', 'form-builder.privacy.dsr');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;
        $record = $this->findScopedRequest($id, $tenantId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $reason = $this->nullableTrimmedString($request->input('reason'));

        try {
            $cancelled = $this->dsr->cancel($record, $reason, $user);
        } catch (InvalidPrivacyStateException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        return new JsonResponse([
            'data' => $this->serializeRequest($cancelled, includePlan: false),
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function download(Request $request, string $id): Response
    {
        $authorized = $this->authorizeAndScope($request, 'export_sensitive', 'form-builder.privacy.export-sensitive');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;
        $record = $this->findScopedRequest($id, $tenantId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        // Explicitly confirm tenant match in addition to query scoping.
        if ($tenantId !== null || $record->tenant_id !== null) {
            if ($tenantId === null || $record->tenant_id === null || ! hash_equals($tenantId, $record->tenant_id)) {
                return $this->notFoundResponse();
            }
        }

        // Verify the authenticated user matches the requester or export initiator.
        $currentUserType = $user::class;
        $currentUserId = (string) $user->getAuthIdentifier();
        $isRequester = $record->requested_by_type === $currentUserType && $record->requested_by_id === $currentUserId;
        $isExecutor = $record->executed_by_type === $currentUserType && $record->executed_by_id === $currentUserId;

        if (! $isRequester && ! $isExecutor) {
            return new JsonResponse([
                'error' => FormErrorCode::Forbidden->value,
                'code' => FormErrorCode::Forbidden->value,
                'message' => 'Only the requester or export initiator may download this DSR export package.',
            ], Response::HTTP_FORBIDDEN, self::SECURITY_HEADERS);
        }

        if ($record->export_path === null || trim($record->export_path) === '') {
            return $this->notFoundResponse();
        }

        if (
            $record->export_expires_at !== null
            && $record->export_expires_at->lessThanOrEqualTo(CarbonImmutable::now('UTC'))
        ) {
            $expired = InvalidPrivacyStateException::exportExpired();

            return new JsonResponse($expired->toArray(), $expired->statusCode, self::SECURITY_HEADERS);
        }

        $disk = $this->readStringConfig('form-builder.privacy.dsr.export_disk', 'local');
        $storage = Storage::disk($disk);
        if (! $storage->exists($record->export_path)) {
            $expired = InvalidPrivacyStateException::exportExpired('This DSR export package is no longer available.');

            return new JsonResponse($expired->toArray(), $expired->statusCode, self::SECURITY_HEADERS);
        }

        $recordCount = $this->extractExportRecordCount($record);

        // Synchronously write the append-only dsr_export audit log BEFORE streaming any bytes.
        try {
            $this->revealService->recordAccessLog(
                tenantId: $tenantId,
                formKey: '_dsr',
                submissionId: null,
                subjectType: $record->subject_user_type,
                subjectId: $record->subject_user_id,
                fieldPath: null,
                piiCategories: [],
                action: 'dsr_export',
                recordCount: $recordCount,
                viewer: $user,
                reason: "DSR export download ({$record->id})",
                ipAddress: $request->ip(),
                userAgent: $request->userAgent(),
                requestId: $this->resolveRequestId($request),
            );
        } catch (PrivacyAccessLogException $exception) {
            $this->reportException($exception);

            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $record->export_downloaded_at = CarbonImmutable::now('UTC');
        $record->save();

        $this->dispatch(new SensitiveDataExported(
            formKey: '_dsr',
            fieldPaths: $this->extractExportResourceNames($record),
            recordCount: $recordCount,
            action: 'dsr_export',
            viewerType: $currentUserType,
            viewerId: $currentUserId,
            tenantId: $tenantId,
        ));

        $safeFilename = "dsr-{$record->id}.zip";
        $headers = [
            ...self::SECURITY_HEADERS,
            'Content-Type' => 'application/zip',
            'Content-Disposition' => "attachment; filename=\"{$safeFilename}\"",
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ];

        $stream = $storage->readStream($record->export_path);
        if (! is_resource($stream)) {
            $contents = $storage->get($record->export_path);
            if (! is_string($contents)) {
                $expired = InvalidPrivacyStateException::exportExpired('This DSR export package is no longer available.');

                return new JsonResponse($expired->toArray(), $expired->statusCode, self::SECURITY_HEADERS);
            }

            return new Response($contents, Response::HTTP_OK, $headers);
        }

        return new StreamedResponse(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }, Response::HTTP_OK, $headers);
    }

    private function findScopedRequest(string $id, ?string $tenantId): ?FormDsrRequest
    {
        $record = FormDsrRequest::query()
            ->forTenant($tenantId)
            ->whereKey($id)
            ->first();

        return $record instanceof FormDsrRequest ? $record : null;
    }

    private function buildSubjectIdentity(mixed $rawSubject, ?string $tenantId): SubjectIdentity
    {
        $identity = SubjectIdentity::make($tenantId);
        if (! is_array($rawSubject)) {
            return $identity;
        }

        if (isset($rawSubject['email']) && is_string($rawSubject['email']) && trim($rawSubject['email']) !== '') {
            $identity->email($rawSubject['email']);
        }

        if (isset($rawSubject['phone']) && is_string($rawSubject['phone']) && trim($rawSubject['phone']) !== '') {
            $identity->phone($rawSubject['phone']);
        }

        if (isset($rawSubject['government_id']) && is_string($rawSubject['government_id']) && trim($rawSubject['government_id']) !== '') {
            $identity->governmentId($rawSubject['government_id']);
        }

        if (isset($rawSubject['identifiers']) && is_array($rawSubject['identifiers'])) {
            foreach ($rawSubject['identifiers'] as $entry) {
                if (is_array($entry) && isset($entry['type'], $entry['value']) && is_string($entry['type']) && is_string($entry['value'])) {
                    $identity->identifier($entry['type'], $entry['value']);
                }
            }
        }

        $userType = $rawSubject['user_type'] ?? null;
        $userId = $rawSubject['user_id'] ?? null;
        if (is_string($userType) && trim($userType) !== '' && (is_string($userId) || is_int($userId)) && trim((string) $userId) !== '') {
            $identity->userReference($userType, (string) $userId);
        }

        return $identity;
    }

    /**
     * @return array{0: Authenticatable, 1: string|null}|JsonResponse
     */
    private function authorizeAndScope(Request $request, string $abilityKey, string $defaultAbility): array|JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return new JsonResponse([
                'error' => FormErrorCode::Unauthenticated->value,
                'code' => FormErrorCode::Unauthenticated->value,
                'message' => 'Authentication is required.',
            ], Response::HTTP_UNAUTHORIZED, self::SECURITY_HEADERS);
        }

        $ability = $this->resolveAbility($abilityKey, $defaultAbility);
        if (! Gate::forUser($user)->allows($ability)) {
            return new JsonResponse([
                'error' => FormErrorCode::MissingAbility->value,
                'code' => FormErrorCode::MissingAbility->value,
                'message' => 'You do not have permission to perform this privacy action.',
                'details' => [
                    'ability' => $ability,
                ],
            ], Response::HTTP_FORBIDDEN, self::SECURITY_HEADERS);
        }

        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        return [$user, $tenantId];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeRequest(FormDsrRequest $record, bool $includePlan): array
    {
        $payload = [
            'id' => $record->id,
            'tenant_id' => $record->tenant_id,
            'type' => $record->type->value,
            'status' => $record->status->value,
            'verification_method' => $record->verification_method?->value,
            'verified_by_type' => $record->verified_by_type,
            'verified_by_id' => $record->verified_by_id,
            'verified_at' => $record->verified_at?->toIso8601String(),
            'requested_by_type' => $record->requested_by_type,
            'requested_by_id' => $record->requested_by_id,
            'received_at' => $record->received_at->toIso8601String(),
            'due_at' => $record->due_at->toIso8601String(),
            'overdue' => $record->isOverdue(),
            'dry_run_hash' => $record->dry_run_hash,
            'dry_run_by_type' => $record->dry_run_by_type,
            'dry_run_by_id' => $record->dry_run_by_id,
            'dry_run_at' => $record->dry_run_at?->toIso8601String(),
            'executed_by_type' => $record->executed_by_type,
            'executed_by_id' => $record->executed_by_id,
            'executed_at' => $record->executed_at?->toIso8601String(),
            'result' => $record->result,
            'export_expires_at' => $record->export_expires_at?->toIso8601String(),
            'export_downloaded_at' => $record->export_downloaded_at?->toIso8601String(),
            'completed_at' => $record->completed_at?->toIso8601String(),
        ];

        if ($includePlan && is_array($record->dry_run_report)) {
            $payload['dry_run_report'] = [
                'hash' => $record->dry_run_report['hash'] ?? $record->dry_run_hash,
                'generatedAt' => $record->dry_run_report['generatedAt'] ?? null,
                'rows' => $record->dry_run_report['rows'] ?? [],
                'withheld' => $record->dry_run_report['withheld'] ?? [],
                'recipients' => $record->dry_run_report['recipients'] ?? [],
            ];
        }

        return $payload;
    }

    private function extractExportRecordCount(FormDsrRequest $record): int
    {
        $resources = is_array($record->result) ? ($record->result['resources'] ?? null) : null;
        if (! is_array($resources)) {
            return 1;
        }

        $total = 0;
        foreach ($resources as $count) {
            if (is_int($count) && $count > 0) {
                $total += $count;
            }
        }

        return max(1, $total);
    }

    /**
     * @return list<string>
     */
    private function extractExportResourceNames(FormDsrRequest $record): array
    {
        $resources = is_array($record->result) ? ($record->result['resources'] ?? null) : null;
        if (! is_array($resources)) {
            return [];
        }

        $names = [];
        foreach ($resources as $name => $count) {
            if (is_string($name) && $name !== '' && is_int($count) && $count > 0) {
                $names[] = $name;
            }
        }

        return $names;
    }

    private function reportException(Throwable $exception): void
    {
        try {
            if ($this->container->bound(ExceptionHandler::class)) {
                $this->container->make(ExceptionHandler::class)->report($exception);
            }
        } catch (Throwable) {
            // Reporting failures must not suppress the fail-closed error response.
        }
    }

    private function dispatch(object $event): void
    {
        if ($this->container->bound(Dispatcher::class)) {
            $this->container->make(Dispatcher::class)->dispatch($event);
        }
    }

    private function buildDownloadUrl(string $id): string
    {
        if ($this->container->bound('router') && $this->container->bound('url')) {
            $router = $this->container->make('router');
            if ($router->has('form-builder.admin.privacy.requests.download')) {
                /** @var UrlGenerator $url */
                $url = $this->container->make('url');

                return $url->signedRoute('form-builder.admin.privacy.requests.download', ['id' => $id]);
            }
        }

        $prefix = $this->readStringConfig('form-builder.admin.prefix', 'form-builder/admin');

        return '/'.trim($prefix, '/').'/privacy/requests/'.rawurlencode($id).'/download';
    }

    private function resolveAbility(string $key, string $default): string
    {
        return $this->readStringConfig("form-builder.admin.abilities.privacy.{$key}", $default);
    }

    private function resolveRequestId(Request $request): ?string
    {
        $raw = $request->headers->get('X-Request-Id');

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
    }

    private function readStringConfig(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $configured = $this->container->make('config')->get($key, $default);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : $default;
    }

    private function nullableTrimmedString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param  array<int|string, array<int, string>>  $errors
     */
    private function validationFailedResponse(array $errors): JsonResponse
    {
        return new JsonResponse([
            'error' => FormErrorCode::ValidationFailed->value,
            'code' => FormErrorCode::ValidationFailed->value,
            'message' => 'The given data was invalid.',
            'details' => [
                'errors' => $errors,
            ],
        ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
    }

    private function notFoundResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => FormErrorCode::RecordNotFound->value,
            'code' => FormErrorCode::RecordNotFound->value,
            'message' => 'The requested DSR request could not be found.',
        ], Response::HTTP_NOT_FOUND, self::SECURITY_HEADERS);
    }
}
