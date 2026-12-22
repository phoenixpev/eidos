<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Privacy\Models\FormFieldAccessLog;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

final class PrivacyAccessLogController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return new JsonResponse([
                'error' => FormErrorCode::Unauthenticated->value,
                'code' => FormErrorCode::Unauthenticated->value,
                'message' => 'Authentication is required.',
            ], Response::HTTP_UNAUTHORIZED, self::SECURITY_HEADERS);
        }

        $ability = $this->resolveAbility('audit', 'form-builder.privacy.audit');
        if (! Gate::forUser($user)->allows($ability)) {
            return new JsonResponse([
                'error' => FormErrorCode::MissingAbility->value,
                'code' => FormErrorCode::MissingAbility->value,
                'message' => 'You do not have permission to view privacy access logs.',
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

        $validator = $this->validatorFactory->make($request->query(), [
            'form_key' => ['nullable', 'string', 'max:150'],
            'field_path' => ['nullable', 'string', 'max:255'],
            'action' => ['nullable', 'string', 'max:24'],
            'viewer_id' => ['nullable', 'string', 'max:64'],
            'submission_id' => ['nullable', 'string', 'max:26'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The given data was invalid.',
                'details' => [
                    'errors' => $validator->errors()->toArray(),
                ],
            ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
        }

        $query = FormFieldAccessLog::query()
            ->forTenant($tenantId)
            ->orderByDesc('created_at');

        $formKey = $request->query('form_key');
        if (is_string($formKey) && trim($formKey) !== '') {
            $query->where('form_key', trim($formKey));
        }

        $fieldPath = $request->query('field_path');
        if (is_string($fieldPath) && trim($fieldPath) !== '') {
            $query->where('field_path', trim($fieldPath));
        }

        $action = $request->query('action');
        if (is_string($action) && trim($action) !== '') {
            $query->where('action', trim($action));
        }

        $viewerId = $request->query('viewer_id');
        if (is_string($viewerId) && trim($viewerId) !== '') {
            $query->where('viewer_id', trim($viewerId));
        }

        $submissionId = $request->query('submission_id');
        if (is_string($submissionId) && trim($submissionId) !== '') {
            $query->where('submission_id', trim($submissionId));
        }

        $from = $request->query('from');
        if (is_string($from) && trim($from) !== '') {
            $query->where('created_at', '>=', CarbonImmutable::parse($from));
        }

        $to = $request->query('to');
        if (is_string($to) && trim($to) !== '') {
            $trimmedTo = trim($to);
            $parsedTo = preg_match('/^\d{4}-\d{2}-\d{2}\z/', $trimmedTo) === 1
                ? CarbonImmutable::parse($trimmedTo)->endOfDay()
                : CarbonImmutable::parse($trimmedTo);
            $query->where('created_at', '<=', $parsedTo);
        }

        $rawPerPage = $request->query('per_page', 25);
        $perPage = is_numeric($rawPerPage) ? max(1, min(100, (int) $rawPerPage)) : 25;
        $paginator = $query->paginate($perPage);

        $showReasonToAuditors = $this->readBoolConfig('form-builder.privacy.access_log.show_reason_to_auditors', true);
        $data = [];
        foreach ($paginator->items() as $item) {
            if ($item instanceof FormFieldAccessLog) {
                $data[] = $this->serializeLog($item, $user, $showReasonToAuditors);
            }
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

    /**
     * @return array<string, mixed>
     */
    private function serializeLog(FormFieldAccessLog $log, Authenticatable $currentUser, bool $showReasonToAuditors): array
    {
        $isOwnEntry = $log->viewer_type === $currentUser::class
            && $log->viewer_id === (string) $currentUser->getAuthIdentifier();

        // Hide the viewer's own reason (and honor config opt-out for auditors). Never expose ip_hash.
        $reason = (! $isOwnEntry && $showReasonToAuditors) ? $log->reason : null;

        return [
            'id' => $log->id,
            'tenant_id' => $log->tenant_id,
            'form_key' => $log->form_key,
            'submission_id' => $log->submission_id,
            'subject_type' => $log->subject_type,
            'subject_id' => $log->subject_id,
            'field_path' => $log->field_path,
            'pii_categories' => $log->pii_categories,
            'action' => $log->action,
            'record_count' => $log->record_count,
            'viewer_type' => $log->viewer_type,
            'viewer_id' => $log->viewer_id,
            'reason' => $reason,
            'user_agent' => $log->user_agent,
            'request_id' => $log->request_id,
            'created_at' => $log->created_at?->toIso8601String(),
        ];
    }

    private function resolveAbility(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $configured = $this->container->make('config')->get("form-builder.admin.abilities.privacy.{$key}", $default);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : $default;
    }

    private function readBoolConfig(string $key, bool $default): bool
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        return $this->container->make('config')->get($key, $default) === true;
    }
}
