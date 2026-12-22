<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Masking;

use Closure;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Events\FieldRevealDenied;
use Eidos\Forms\Events\FieldValueRevealed;
use Eidos\Forms\Exceptions\InvalidPrivacyStateException;
use Eidos\Forms\Exceptions\PrivacyAccessLogException;
use Eidos\Forms\Privacy\Models\FormFieldAccessLog;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Throwable;

final class RevealService
{
    private readonly Container $container;

    /** @var (Closure(mixed, mixed, string, list<PiiCategoryContract>): bool)|null */
    private ?Closure $authorizer = null;

    public function __construct(
        private readonly MaskTokenService $tokens,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    /**
     * @param  (Closure(mixed, mixed, string, list<PiiCategoryContract>): bool)|null  $callback
     */
    public function authorizeRevealUsing(?Closure $callback): void
    {
        $this->authorizer = $callback;
    }

    public function isAccessLogEnabled(): bool
    {
        if (! $this->container->bound('config')) {
            return true;
        }

        return $this->container->make('config')->get('form-builder.privacy.access_log.enabled', true) === true;
    }

    /**
     * @param  list<PiiCategoryContract>  $categories
     */
    public function canReveal(
        ?Authenticatable $viewer,
        mixed $subject,
        string $fieldPath,
        array $categories = [],
        ?string $ability = null,
        bool $canSee = true,
    ): bool {
        if (! $this->isAccessLogEnabled() || ! $canSee) {
            return false;
        }

        if ($this->authorizer !== null) {
            return (bool) ($this->authorizer)($viewer, $subject, $fieldPath, array_values($categories));
        }

        if ($viewer === null) {
            return false;
        }

        $effectiveAbility = $ability !== null && trim($ability) !== ''
            ? trim($ability)
            : $this->readStringConfig('form-builder.privacy.masking.default_ability', 'form-builder.reveal');

        if (! $this->container->bound(Gate::class)) {
            return false;
        }

        return $this->container->make(Gate::class)
            ->forUser($viewer)
            ->allows($effectiveAbility, [$subject, $fieldPath]);
    }

    /**
     * Fail-closed reveal: synchronously inserts an append-only `FormFieldAccessLog`
     * row BEFORE returning the plaintext value. If the log write fails, throws
     * `PrivacyAccessLogException` (HTTP 500 `access_log_failed`) and returns nothing.
     *
     * @param  list<PiiCategoryContract>  $categories
     * @param  callable(array{
     *     v: int,
     *     tenant_scope: string,
     *     formKey: string,
     *     fieldPath: string,
     *     subjectType: string|null,
     *     subjectId: string|null,
     *     submissionId: string|null,
     *     viewerKey: string,
     *     valueHash: string,
     *     exp: int,
     * }): mixed  $valueLoader
     * @return array{
     *     value: mixed,
     *     remaskAfterSeconds: int,
     *     maxExtensions: int,
     *     accessLogId: string,
     * }
     *
     * @throws InvalidPrivacyStateException
     * @throws PrivacyAccessLogException
     */
    public function reveal(
        string $maskToken,
        int|string|null $tenantId,
        string $formKey,
        string $fieldPath,
        string $viewerKey,
        ?Authenticatable $viewer,
        mixed $subject,
        bool $canSee,
        ?string $ability,
        RevealReason $reasonPolicy,
        ?string $reason,
        int $remaskAfterSeconds,
        array $categories,
        callable $valueLoader,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?string $requestId = null,
    ): array {
        // Fail closed: reveal is disabled when access logging is disabled.
        if (! $this->isAccessLogEnabled()) {
            $this->dispatch(new FieldRevealDenied(
                formKey: $formKey,
                fieldPath: $fieldPath,
                reasonCode: 'access_log_disabled',
                viewerType: $viewer !== null ? $viewer::class : null,
                viewerId: $viewer !== null ? (string) $viewer->getAuthIdentifier() : null,
                tenantId: TenantContext::normalize($tenantId),
            ));

            throw InvalidPrivacyStateException::revealForbidden('Field reveal is disabled because access logging is disabled.');
        }

        $claims = $this->tokens->verify(
            token: $maskToken,
            expectedTenantId: $tenantId,
            expectedFormKey: $formKey,
            expectedFieldPath: $fieldPath,
            expectedViewerKey: $viewerKey,
        );

        if (! $canSee) {
            $this->dispatch(new FieldRevealDenied(
                formKey: $formKey,
                fieldPath: $fieldPath,
                reasonCode: 'can_see',
                viewerType: $viewer !== null ? $viewer::class : null,
                viewerId: $viewer !== null ? (string) $viewer->getAuthIdentifier() : null,
                tenantId: TenantContext::normalize($tenantId),
            ));

            throw InvalidPrivacyStateException::revealForbidden();
        }

        if (! $this->canReveal($viewer, $subject, $fieldPath, $categories, $ability, true)) {
            $this->dispatch(new FieldRevealDenied(
                formKey: $formKey,
                fieldPath: $fieldPath,
                reasonCode: 'ability',
                viewerType: $viewer !== null ? $viewer::class : null,
                viewerId: $viewer !== null ? (string) $viewer->getAuthIdentifier() : null,
                tenantId: TenantContext::normalize($tenantId),
            ));

            throw InvalidPrivacyStateException::revealForbidden();
        }

        $trimmedReason = $reason !== null ? trim($reason) : '';
        if ($reasonPolicy === RevealReason::Required) {
            if ($trimmedReason === '') {
                throw InvalidPrivacyStateException::reasonRequired();
            }

            $minLength = max(1, $this->readIntConfig('form-builder.privacy.masking.reason_min_length', 10));
            if (mb_strlen($trimmedReason, 'UTF-8') < $minLength) {
                throw InvalidPrivacyStateException::reasonTooShort($minLength);
            }
        }

        $value = $valueLoader($claims);
        if (! $this->tokens->matchesValue($claims, $value)) {
            throw InvalidPrivacyStateException::maskStale();
        }

        $categoryKeys = array_map(
            static fn (PiiCategoryContract $cat): string => $cat->key(),
            $categories,
        );

        $log = $this->recordAccessLog(
            tenantId: $tenantId,
            formKey: $formKey,
            submissionId: $claims['submissionId'],
            subjectType: $claims['subjectType'],
            subjectId: $claims['subjectId'],
            fieldPath: $fieldPath,
            piiCategories: $categoryKeys,
            action: 'reveal',
            recordCount: 1,
            viewer: $viewer,
            reason: $trimmedReason !== '' ? $trimmedReason : null,
            ipAddress: $ipAddress,
            userAgent: $userAgent,
            requestId: $requestId,
        );

        $this->dispatch(new FieldValueRevealed($log));

        $maxExtensions = max(0, $this->readIntConfig('form-builder.privacy.masking.max_extensions', 10));

        return [
            'value' => $value,
            'remaskAfterSeconds' => max(1, $remaskAfterSeconds),
            'maxExtensions' => $maxExtensions,
            'accessLogId' => $log->id,
        ];
    }

    /**
     * Synchronously write an append-only access-log entry (for reveals, unmasked exports, DSR downloads).
     *
     * @param  list<string>  $piiCategories
     *
     * @throws PrivacyAccessLogException
     */
    public function recordAccessLog(
        int|string|null $tenantId,
        string $formKey,
        ?string $submissionId,
        ?string $subjectType,
        ?string $subjectId,
        ?string $fieldPath,
        array $piiCategories,
        string $action,
        int $recordCount = 1,
        ?Authenticatable $viewer = null,
        ?string $reason = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?string $requestId = null,
    ): FormFieldAccessLog {
        try {
            $log = new FormFieldAccessLog;
            $log->tenant_id = TenantContext::normalize($tenantId);
            $log->form_key = $formKey;
            $log->submission_id = $submissionId;
            $log->subject_type = $subjectType;
            $log->subject_id = $subjectId;
            $log->field_path = $fieldPath;
            $log->pii_categories = array_values($piiCategories);
            $log->action = $action;
            $log->record_count = max(1, $recordCount);
            $log->viewer_type = $viewer !== null ? $viewer::class : null;
            $log->viewer_id = $viewer !== null ? (string) $viewer->getAuthIdentifier() : null;
            $log->reason = $reason;
            $log->ip_hash = $this->hashIp($ipAddress);
            $log->user_agent = $this->truncateUserAgent($userAgent);
            $log->request_id = $requestId !== null ? mb_substr($requestId, 0, 64) : null;
            $log->save();

            return $log;
        } catch (Throwable $exception) {
            throw new PrivacyAccessLogException(previous: $exception);
        }
    }

    private function hashIp(?string $ipAddress): ?string
    {
        if ($ipAddress === null || trim($ipAddress) === '') {
            return null;
        }

        $enabled = $this->container->bound('config')
            ? $this->container->make('config')->get('form-builder.privacy.access_log.ip_hash', true) === true
            : true;

        if (! $enabled) {
            return null;
        }

        $masterKey = $this->resolveMasterKey();
        $key = KeyDerivation::deriveKey(KeyDerivation::INFO_IP_HASH, $masterKey);

        return hash_hmac('sha256', trim($ipAddress), $key);
    }

    private function truncateUserAgent(?string $userAgent): ?string
    {
        if ($userAgent === null || trim($userAgent) === '') {
            return null;
        }

        $storeUa = $this->container->bound('config')
            ? $this->container->make('config')->get('form-builder.privacy.access_log.store_user_agent', true) === true
            : true;

        if (! $storeUa) {
            return null;
        }

        return mb_substr(trim($userAgent), 0, 255);
    }

    private function resolveMasterKey(): ?string
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        $config = $this->container->make('config');
        $key = $config->get('form-builder.security.blind_index_key');
        if (! is_string($key) || trim($key) === '') {
            $key = $config->get('form-builder.privacy.blind_index.key');
        }

        return is_string($key) && trim($key) !== '' ? $key : null;
    }

    private function readStringConfig(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }

    private function readIntConfig(string $key, int $default): int
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }

    private function dispatch(object $event): void
    {
        if ($this->container->bound(Dispatcher::class)) {
            $this->container->make(Dispatcher::class)->dispatch($event);
        }
    }
}
