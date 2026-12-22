<?php

declare(strict_types=1);

namespace Eidos\Forms\Notifications;

use Eidos\Forms\Events\RecipientUnsubscribed;
use Eidos\Forms\Notifications\Models\FormNotificationLog;
use Eidos\Forms\Notifications\Models\FormNotificationSuppression;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;

final class SuppressionList
{
    public const MAX_SCOPE_LENGTH = 200;

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email), 'UTF-8');
    }

    public static function hashEmail(string $email): string
    {
        $normalized = self::normalizeEmail($email);
        $key = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);

        return hash_hmac('sha256', 'email:'.$normalized, $key);
    }

    public static function normalizeScope(string $scope): string
    {
        $trimmed = trim($scope);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            throw new InvalidArgumentException('Suppression scope must be a non-empty string without control characters.');
        }

        if (strlen($trimmed) > self::MAX_SCOPE_LENGTH) {
            throw new InvalidArgumentException('Suppression scope must not exceed '.self::MAX_SCOPE_LENGTH.' characters.');
        }

        if ($trimmed !== FormNotificationSuppression::SCOPE_ALL && ! str_starts_with($trimmed, 'form:')) {
            throw new InvalidArgumentException("Suppression scope [{$trimmed}] must be 'all' or start with 'form:'.");
        }

        if (str_starts_with($trimmed, 'form:') && strlen($trimmed) <= 5) {
            throw new InvalidArgumentException('Form-scoped suppression must include a non-empty form key.');
        }

        return $trimmed;
    }

    public static function scopeHash(?string $tenantId, string $emailHash, string $scope): string
    {
        return ScopeHash::make(
            TenantContext::normalize($tenantId),
            'suppression',
            $emailHash,
            $scope,
        );
    }

    public static function assertValidReason(string $reason): string
    {
        $normalized = strtolower(trim($reason));
        if (! in_array($normalized, FormNotificationSuppression::ALL_REASONS, true)) {
            throw new InvalidArgumentException("Invalid suppression reason [{$reason}].");
        }

        return $normalized;
    }

    public function suppress(
        string $email,
        string $reason,
        string $scope = FormNotificationSuppression::SCOPE_ALL,
        int|string|null $tenantId = null,
    ): FormNotificationSuppression {
        $normalizedEmail = self::normalizeEmail($email);
        if ($normalizedEmail === '' || filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('A valid email address is required for suppression.');
        }

        return $this->suppressHash(
            emailHash: self::hashEmail($normalizedEmail),
            reason: $reason,
            scope: $scope,
            tenantId: $tenantId,
        );
    }

    public function suppressHash(
        string $emailHash,
        string $reason,
        string $scope = FormNotificationSuppression::SCOPE_ALL,
        int|string|null $tenantId = null,
    ): FormNotificationSuppression {
        $normalizedHash = strtolower(trim($emailHash));
        if (preg_match('/\A[a-f0-9]{64}\z/', $normalizedHash) !== 1) {
            throw new InvalidArgumentException('Suppression email hash must be a 64-character lowercase hexadecimal SHA-256 digest.');
        }

        $normalizedReason = self::assertValidReason($reason);
        $normalizedScope = self::normalizeScope($scope);
        $normalizedTenant = TenantContext::normalize($tenantId);
        $scopeHash = self::scopeHash($normalizedTenant, $normalizedHash, $normalizedScope);

        $existing = FormNotificationSuppression::query()
            ->withoutTenantScope()
            ->where('scope_hash', $scopeHash)
            ->first();

        if ($existing instanceof FormNotificationSuppression) {
            $existing->reason = $this->mergeReason($existing->reason, $normalizedReason);
            if ($existing->isDirty('reason')) {
                $existing->save();
            }

            Event::dispatch(new RecipientUnsubscribed(
                emailHash: $normalizedHash,
                scope: $normalizedScope,
                reason: $existing->reason,
                tenantId: $normalizedTenant,
            ));

            return $existing;
        }

        $model = new FormNotificationSuppression;
        $model->fill([
            'scope_hash' => $scopeHash,
            'tenant_id' => $normalizedTenant,
            'email_hash' => $normalizedHash,
            'scope' => $normalizedScope,
            'reason' => $normalizedReason,
        ]);

        try {
            $model->save();
        } catch (UniqueConstraintViolationException) {
            $raced = FormNotificationSuppression::query()
                ->withoutTenantScope()
                ->where('scope_hash', $scopeHash)
                ->firstOrFail();

            $raced->reason = $this->mergeReason($raced->reason, $normalizedReason);
            if ($raced->isDirty('reason')) {
                $raced->save();
            }

            $model = $raced;
        }

        Event::dispatch(new RecipientUnsubscribed(
            emailHash: $normalizedHash,
            scope: $normalizedScope,
            reason: $model->reason,
            tenantId: $normalizedTenant,
        ));

        return $model;
    }

    public function unsuppress(
        string $email,
        string $scope = FormNotificationSuppression::SCOPE_ALL,
        int|string|null $tenantId = null,
    ): bool {
        $normalizedHash = self::hashEmail($email);
        $normalizedScope = self::normalizeScope($scope);
        $normalizedTenant = TenantContext::normalize($tenantId);
        $scopeHash = self::scopeHash($normalizedTenant, $normalizedHash, $normalizedScope);

        return FormNotificationSuppression::query()
            ->withoutTenantScope()
            ->where('scope_hash', $scopeHash)
            ->delete() > 0;
    }

    public function isSuppressed(
        string $email,
        string $category = FormNotificationLog::CATEGORY_TRANSACTIONAL,
        ?string $formKey = null,
        int|string|null $tenantId = null,
    ): bool {
        return $this->isHashSuppressed(
            emailHash: self::hashEmail($email),
            category: $category,
            formKey: $formKey,
            tenantId: $tenantId,
        );
    }

    public function isHashSuppressed(
        string $emailHash,
        string $category = FormNotificationLog::CATEGORY_TRANSACTIONAL,
        ?string $formKey = null,
        int|string|null $tenantId = null,
    ): bool {
        return $this->matchingReason($emailHash, $category, $formKey, $tenantId) !== null;
    }

    public function matchingReason(
        string $emailHash,
        string $category = FormNotificationLog::CATEGORY_TRANSACTIONAL,
        ?string $formKey = null,
        int|string|null $tenantId = null,
    ): ?string {
        $normalizedHash = strtolower(trim($emailHash));
        if (preg_match('/\A[a-f0-9]{64}\z/', $normalizedHash) !== 1) {
            return null;
        }

        $normalizedTenant = TenantContext::normalize($tenantId);
        $scopes = [FormNotificationSuppression::SCOPE_ALL];
        if ($formKey !== null && trim($formKey) !== '') {
            $scopes[] = 'form:'.trim($formKey);
        }

        $query = FormNotificationSuppression::query()
            ->withoutTenantScope()
            ->where('email_hash', $normalizedHash)
            ->whereIn('scope', $scopes);

        if ($normalizedTenant === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $normalizedTenant);
        }

        $rows = $query->get();
        $unsubscribeReason = null;

        foreach ($rows as $row) {
            if (! $row instanceof FormNotificationSuppression) {
                continue;
            }

            if (! $row->suppressesCategory($category)) {
                continue;
            }

            if (in_array($row->reason, FormNotificationSuppression::HARD_REASONS, true)) {
                return $row->reason;
            }

            $unsubscribeReason = $row->reason;
        }

        return $unsubscribeReason;
    }

    /**
     * Never downgrade a hard suppression (`bounce`, `complaint`, `manual`) to `unsubscribe`.
     */
    private function mergeReason(string $existing, string $incoming): string
    {
        $priority = [
            FormNotificationSuppression::REASON_UNSUBSCRIBE => 1,
            FormNotificationSuppression::REASON_MANUAL => 2,
            FormNotificationSuppression::REASON_BOUNCE => 3,
            FormNotificationSuppression::REASON_COMPLAINT => 4,
        ];

        $existingScore = $priority[$existing] ?? 0;
        $incomingScore = $priority[$incoming] ?? 0;

        return $incomingScore >= $existingScore ? $incoming : $existing;
    }
}
