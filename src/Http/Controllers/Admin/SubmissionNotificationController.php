<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Admin;

use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Notifications\Models\FormNotificationLog;
use Eidos\Forms\Notifications\Models\FormNotificationSuppression;
use Eidos\Forms\Notifications\NotificationDispatcher;
use Eidos\Forms\Notifications\NotificationRule;
use Eidos\Forms\Notifications\SuppressionList;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class SubmissionNotificationController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly NotificationDispatcher $notifications,
        private readonly SuppressionList $suppressions,
        private readonly FormBuilderRegistry $registry,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function index(Request $request, string $formKey, string $submission): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'view', 'form-builder.inbox.view');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;

        $submissionModel = $this->findScopedSubmission($formKey, $submission, $tenantId);
        if ($submissionModel === null) {
            return $this->notFoundResponse('The requested submission could not be found.');
        }

        $form = $this->resolveForm($submissionModel, $formKey);
        $rulesByKey = $form !== null ? $this->collectNotificationRules($form) : [];

        $perPageRaw = $request->query('per_page');
        $perPage = is_string($perPageRaw) && ctype_digit(trim($perPageRaw))
            ? max(1, min(200, (int) trim($perPageRaw)))
            : (is_int($perPageRaw) ? max(1, min(200, $perPageRaw)) : 100);

        $paginator = FormNotificationLog::query()
            ->forTenant($tenantId)
            ->where('form_key', $formKey)
            ->where('submission_id', $submissionModel->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->simplePaginate($perPage);

        /** @var array<int, FormNotificationLog> $logs */
        $logs = $paginator->items();

        $uniqueHashes = [];
        foreach ($logs as $log) {
            $hash = strtolower(trim($log->recipient_hash));
            if (preg_match('/\A[a-f0-9]{64}\z/', $hash) === 1) {
                $uniqueHashes[$hash] = true;
            }
        }

        /** @var array<string, list<FormNotificationSuppression>> $suppressionsByHash */
        $suppressionsByHash = [];
        if ($uniqueHashes !== []) {
            $suppressionRows = FormNotificationSuppression::query()
                ->forTenant($tenantId)
                ->whereIn('email_hash', array_keys($uniqueHashes))
                ->whereIn('scope', [FormNotificationSuppression::SCOPE_ALL, 'form:'.trim($formKey)])
                ->get();

            foreach ($suppressionRows as $row) {
                $suppressionsByHash[strtolower(trim($row->email_hash))][] = $row;
            }
        }

        $data = [];
        foreach ($logs as $log) {
            $rule = $rulesByKey[$log->rule_key] ?? null;
            $canResend = $this->canResendLog($log, $submissionModel, $rule, $suppressionsByHash);
            $data[] = $log->toApiArray($rule?->getLabel(), $canResend);
        }

        return new JsonResponse([
            'data' => $data,
            'meta' => [
                'currentPage' => $paginator->currentPage(),
                'perPage' => $paginator->perPage(),
                'hasMore' => $paginator->hasMorePages(),
            ],
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function resend(Request $request, string $formKey, string $submission, string $log): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'manage', 'form-builder.inbox.manage');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;

        $submissionModel = $this->findScopedSubmission($formKey, $submission, $tenantId);
        if ($submissionModel === null) {
            return $this->notFoundResponse('The requested submission could not be found.');
        }

        $logModel = FormNotificationLog::query()
            ->forTenant($tenantId)
            ->where('form_key', $formKey)
            ->where('submission_id', $submissionModel->id)
            ->whereKey($log)
            ->first();

        if (! $logModel instanceof FormNotificationLog) {
            return $this->notFoundResponse('The requested notification log could not be found.');
        }

        if ($logModel->channel === 'database' || $logModel->channel === '*' || $submissionModel->anonymised_at !== null) {
            return $this->errorResponse(
                FormErrorCode::NotResendable,
                'This notification cannot be resent.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if ($this->suppressions->isHashSuppressed($logModel->recipient_hash, $logModel->category, $logModel->form_key, $logModel->tenant_id)) {
            return $this->errorResponse(
                FormErrorCode::Suppressed,
                'This recipient is currently suppressed and cannot receive this notification.',
                Response::HTTP_CONFLICT,
            );
        }

        $form = $this->resolveForm($submissionModel, $formKey);
        if ($form === null) {
            return $this->errorResponse(
                FormErrorCode::NotResendable,
                'The form definition for this notification is unavailable.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $rulesByKey = $this->collectNotificationRules($form);
        $rule = $rulesByKey[$logModel->rule_key] ?? null;
        if (! $rule instanceof NotificationRule) {
            return $this->errorResponse(
                FormErrorCode::NotResendable,
                'The notification rule is no longer configured on this form.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        try {
            $resent = $this->notifications->resend($logModel, $form, $submissionModel, $rule);
        } catch (FormBuilderException $exception) {
            if ($exception->errorCode === FormErrorCode::Suppressed->value) {
                return $this->errorResponse(
                    FormErrorCode::Suppressed,
                    $exception->getMessage(),
                    Response::HTTP_CONFLICT,
                );
            }

            if ($exception->errorCode === FormErrorCode::NotResendable->value) {
                return $this->errorResponse(
                    FormErrorCode::NotResendable,
                    $exception->getMessage(),
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        return new JsonResponse([
            'data' => $resent->toApiArray($rule->getLabel(), false),
        ], Response::HTTP_ACCEPTED, self::SECURITY_HEADERS);
    }

    private function findScopedSubmission(string $formKey, string $submissionId, ?string $tenantId): ?FormSubmission
    {
        $record = FormSubmission::query()
            ->forTenant($tenantId)
            ->where('form_key', $formKey)
            ->whereKey($submissionId)
            ->first();

        return $record instanceof FormSubmission ? $record : null;
    }

    private function resolveForm(FormSubmission $submission, string $formKey): ?AbstractForm
    {
        try {
            if ($submission->form_class !== null && $submission->form_class !== '') {
                return $submission->form();
            }

            if ($this->registry->hasForm($formKey)) {
                return $this->registry->resolve($formKey);
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * @return array<string, NotificationRule>
     */
    private function collectNotificationRules(AbstractForm $form): array
    {
        $rules = [];
        $config = $form->getConfig();

        foreach ([$config, $form] as $source) {
            $extracted = $this->extractRulesFromObject($source);
            foreach ($extracted as $rule) {
                $rules[$rule->getKey()] = $rule;
            }
        }

        $receipt = $config->getReceipt();
        if ($receipt !== null) {
            try {
                $receiptRule = $receipt->toNotificationRule($form);
                $rules[$receiptRule->getKey()] = $receiptRule;
            } catch (Throwable) {
                // Form may no longer store submissions; preserve other rules.
            }
        }

        return $rules;
    }

    /**
     * @return list<NotificationRule>
     */
    private function extractRulesFromObject(object $source): array
    {
        if (! method_exists($source, 'getNotificationRules')) {
            return [];
        }

        $raw = $source->getNotificationRules();
        if (! is_array($raw)) {
            return [];
        }

        $rules = [];
        foreach ($raw as $item) {
            if ($item instanceof NotificationRule) {
                $rules[] = $item;
            }
        }

        return $rules;
    }

    /**
     * @param  array<string, list<FormNotificationSuppression>>|null  $suppressionsByHash
     */
    private function canResendLog(
        FormNotificationLog $log,
        FormSubmission $submission,
        ?NotificationRule $rule,
        ?array $suppressionsByHash = null,
    ): bool {
        if ($rule === null || $submission->anonymised_at !== null) {
            return false;
        }

        if ($log->channel === 'database' || $log->channel === '*' || $log->status === FormNotificationLog::STATUS_QUEUED) {
            return false;
        }

        if ($suppressionsByHash !== null) {
            return ! $this->isLogSuppressedFromMap($log, $suppressionsByHash);
        }

        return ! $this->suppressions->isHashSuppressed(
            emailHash: $log->recipient_hash,
            category: $log->category,
            formKey: $log->form_key,
            tenantId: $log->tenant_id,
        );
    }

    /**
     * @param  array<string, list<FormNotificationSuppression>>  $suppressionsByHash
     */
    private function isLogSuppressedFromMap(FormNotificationLog $log, array $suppressionsByHash): bool
    {
        $hash = strtolower(trim($log->recipient_hash));
        $rows = $suppressionsByHash[$hash] ?? [];
        $expectedFormScope = 'form:'.trim($log->form_key);

        foreach ($rows as $row) {
            if ($row->scope !== FormNotificationSuppression::SCOPE_ALL && $row->scope !== $expectedFormScope) {
                continue;
            }

            if ($row->suppressesCategory($log->category)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: Authenticatable, 1: string|null}|JsonResponse
     */
    private function authorizeAndScope(Request $request, string $abilityKey, string $defaultAbility): array|JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->errorResponse(
                FormErrorCode::Unauthenticated,
                'Authentication is required.',
                Response::HTTP_UNAUTHORIZED,
            );
        }

        $ability = $this->resolveAbility($abilityKey, $defaultAbility);
        if (! Gate::forUser($user)->allows($ability)) {
            return new JsonResponse([
                'error' => FormErrorCode::MissingAbility->value,
                'code' => FormErrorCode::MissingAbility->value,
                'message' => 'You do not have permission to perform this inbox action.',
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

    private function resolveAbility(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $configured = $this->container->make('config')->get("form-builder.admin.abilities.inbox.{$key}", $default);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : $default;
    }

    private function errorResponse(FormErrorCode $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'error' => $code->value,
            'code' => $code->value,
            'message' => $message,
        ], $status, self::SECURITY_HEADERS);
    }

    private function notFoundResponse(string $message): JsonResponse
    {
        return $this->errorResponse(FormErrorCode::RecordNotFound, $message, Response::HTTP_NOT_FOUND);
    }
}
