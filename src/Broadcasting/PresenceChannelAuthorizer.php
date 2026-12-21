<?php

declare(strict_types=1);

namespace Eidos\Forms\Broadcasting;

use Closure;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

final class PresenceChannelAuthorizer
{
    private const string DEFAULT_PREFIX = 'form-builder';

    private const int MAX_PREFIX_LENGTH = 36;

    private const int MAX_FORM_SEGMENT_LENGTH = 44;

    private const int MAX_SUBJECT_SEGMENT_LENGTH = 40;

    private const int TENANT_HASH_LENGTH = 24;

    private const int MAX_DISPLAY_NAME_LENGTH = 120;

    /**
     * Build a deterministic, tenant-scoped presence channel name safe for Echo/Reverb/Pusher.
     *
     * @throws InvalidArgumentException
     * @throws InvalidTenantContextException
     */
    public function channelName(
        string $prefix,
        string $formKey,
        int|string|null $tenantId = null,
        int|string|null $subjectId = null,
    ): string {
        $trimmedFormKey = trim($formKey);
        if ($trimmedFormKey === '') {
            throw new InvalidArgumentException('Presence channel formKey cannot be empty.');
        }

        $safePrefix = self::sanitizePrefix($prefix);
        $normalizedTenant = TenantContext::normalize($tenantId);

        $parts = [$safePrefix];

        if ($normalizedTenant !== null) {
            $parts[] = 't';
            $parts[] = substr(hash('sha256', $normalizedTenant), 0, self::TENANT_HASH_LENGTH);
        }

        $parts[] = 'f';
        $parts[] = self::sanitizeSegment($trimmedFormKey, self::MAX_FORM_SEGMENT_LENGTH);

        if ($subjectId !== null) {
            $trimmedSubject = trim((string) $subjectId);
            if ($trimmedSubject !== '') {
                $parts[] = 's';
                $parts[] = self::sanitizeSegment($trimmedSubject, self::MAX_SUBJECT_SEGMENT_LENGTH);
            }
        }

        return implode('.', $parts);
    }

    /**
     * Authorize a presence channel subscriber with constant-time tenant matching.
     *
     * @return array<string, mixed>|false
     */
    public function authorize(
        mixed $user,
        string $formKey,
        int|string|null $userTenantId,
        int|string|null $channelTenantId,
        ?Closure $callback = null,
        int|string|null $subjectId = null,
    ): array|false {
        if ($user === null || $user === false || trim($formKey) === '') {
            return false;
        }

        try {
            $normalizedUserTenant = TenantContext::normalize($userTenantId);
            $normalizedChannelTenant = TenantContext::normalize($channelTenantId);
        } catch (InvalidTenantContextException) {
            self::logWarning('invalid_tenant_context', $formKey, $subjectId);

            return false;
        }

        if ($normalizedUserTenant === null && $normalizedChannelTenant === null) {
            // Single-tenant mode match.
        } elseif ($normalizedUserTenant === null || $normalizedChannelTenant === null) {
            self::logWarning('tenant_mismatch', $formKey, $subjectId);

            return false;
        } elseif (! hash_equals($normalizedUserTenant, $normalizedChannelTenant)) {
            self::logWarning('tenant_mismatch', $formKey, $subjectId);

            return false;
        }

        if ($callback !== null) {
            $result = $callback($user, $formKey, $normalizedChannelTenant, $subjectId);
            if (! $result) {
                return false;
            }

            if (is_array($result)) {
                /** @var array<string, mixed> $member */
                $member = [];
                foreach ($result as $key => $value) {
                    if (is_string($key)) {
                        $member[$key] = $value;
                    }
                }

                return $member !== [] ? $member : false;
            }
        }

        $payload = self::defaultMemberPayload($user);
        if ($payload === null) {
            self::logWarning('missing_user_identifier', $formKey, $subjectId);

            return false;
        }

        return $payload;
    }

    private static function logWarning(string $reasonCode, string $formKey, int|string|null $subjectId): void
    {
        try {
            $container = IlluminateContainer::getInstance();
            if (! $container->bound('log')) {
                return;
            }

            Log::warning('Presence channel authorization denied.', [
                'reason_code' => $reasonCode,
                'form_key' => $formKey,
                'has_subject' => $subjectId !== null && trim((string) $subjectId) !== '',
            ]);
        } catch (Throwable) {
            // Logging failures must never break broadcast channel authorization.
        }
    }

    /**
     * @return array{id: int|string, name: string}|null
     */
    private static function defaultMemberPayload(mixed $user): ?array
    {
        if (! is_object($user) || ! method_exists($user, 'getAuthIdentifier')) {
            return null;
        }

        $identifier = $user->getAuthIdentifier();
        if (is_int($identifier)) {
            $id = $identifier;
        } elseif (is_string($identifier) && trim($identifier) !== '') {
            $id = $identifier;
        } else {
            return null;
        }

        return [
            'id' => $id,
            'name' => self::extractDisplayName($user),
        ];
    }

    private static function extractDisplayName(object $user): string
    {
        $rawName = null;

        if ($user instanceof Model) {
            if (
                array_key_exists('name', $user->getAttributes())
                || $user->hasGetMutator('name')
                || $user->hasAttributeGetMutator('name')
            ) {
                $rawName = $user->getAttribute('name');
            }
        } else {
            $vars = get_object_vars($user);
            if (array_key_exists('name', $vars)) {
                $rawName = $vars['name'];
            } elseif ($user instanceof \ArrayAccess && $user->offsetExists('name')) {
                $rawName = $user->offsetGet('name');
            } elseif (
                method_exists($user, '__isset')
                && method_exists($user, '__get')
                && $user->__isset('name')
            ) {
                $rawName = $user->__get('name');
            }
        }

        if (is_string($rawName)) {
            $trimmed = trim($rawName);
            if ($trimmed !== '') {
                return mb_substr($trimmed, 0, self::MAX_DISPLAY_NAME_LENGTH);
            }
        }

        return 'Member';
    }

    public static function sanitizePrefix(string $prefix): string
    {
        $trimmed = trim($prefix);
        if ($trimmed === '') {
            return self::DEFAULT_PREFIX;
        }

        $replaced = preg_replace('/[^A-Za-z0-9_.\-]+/', '-', $trimmed) ?? '';
        $collapsedDots = preg_replace('/\.+/', '.', $replaced) ?? '';
        $collapsedHyphens = preg_replace('/-+/', '-', $collapsedDots) ?? '';
        $clean = trim($collapsedHyphens, '.-');

        if ($clean === '') {
            return self::DEFAULT_PREFIX;
        }

        if (strlen($clean) > self::MAX_PREFIX_LENGTH) {
            $clean = rtrim(substr($clean, 0, self::MAX_PREFIX_LENGTH), '.-');
        }

        return $clean !== '' ? $clean : self::DEFAULT_PREFIX;
    }

    private static function sanitizeSegment(string $value, int $maxLength): string
    {
        $replaced = preg_replace('/[^A-Za-z0-9_-]+/', '-', $value) ?? '';
        $collapsed = preg_replace('/-+/', '-', $replaced) ?? '';
        $clean = trim($collapsed, '-');

        if ($clean === $value && strlen($clean) <= $maxLength) {
            return $clean;
        }

        $hash = substr(hash('sha256', $value), 0, 12);
        $baseBudget = max(0, $maxLength - strlen($hash) - 1);
        $base = $baseBudget > 0 ? rtrim(substr($clean, 0, $baseBudget), '-_') : '';

        return $base !== '' ? "{$base}-{$hash}" : $hash;
    }
}
