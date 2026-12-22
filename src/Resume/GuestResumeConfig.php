<?php

declare(strict_types=1);

namespace Eidos\Forms\Resume;

use InvalidArgumentException;

final readonly class GuestResumeConfig
{
    public ?string $returnUrl;

    public ?string $prefillEmailField;

    public function __construct(
        public bool $enabled = true,
        public string|int|null $ttl = null,
        ?string $returnUrl = null,
        public bool $askReminderConsent = true,
        ?string $prefillEmailField = null,
    ) {
        if ($returnUrl !== null && trim($returnUrl) !== '') {
            $this->returnUrl = GuestResumeService::assertValidReturnUrl($returnUrl);
        } else {
            $this->returnUrl = null;
        }

        $normalizedPrefill = $prefillEmailField !== null ? trim($prefillEmailField) : null;
        $this->prefillEmailField = $normalizedPrefill !== '' ? $normalizedPrefill : null;
    }

    public static function make(
        bool $enabled = true,
        string|int|null $ttl = null,
        ?string $returnUrl = null,
        bool $askReminderConsent = true,
        ?string $prefillEmailField = null,
    ): self {
        return new self(
            enabled: $enabled,
            ttl: $ttl,
            returnUrl: $returnUrl,
            askReminderConsent: $askReminderConsent,
            prefillEmailField: $prefillEmailField,
        );
    }

    public function resolveTtlDays(int $draftTtlDays, ?int $defaultConfigDays = null): int
    {
        $maxDays = max(1, $draftTtlDays);

        if ($this->ttl === null || (is_string($this->ttl) && trim($this->ttl) === '')) {
            $fallback = $defaultConfigDays !== null && $defaultConfigDays >= 1 ? $defaultConfigDays : 30;

            return min($maxDays, $fallback);
        }

        if (is_int($this->ttl)) {
            if ($this->ttl < 1) {
                throw new InvalidArgumentException('Guest resume TTL must be at least 1 day.');
            }

            return min($maxDays, $this->ttl);
        }

        $trimmed = strtolower(trim($this->ttl));
        if (ctype_digit($trimmed)) {
            return min($maxDays, max(1, (int) $trimmed));
        }

        if (preg_match('/\A(\d+)\s*(day|days|week|weeks|hour|hours)\z/', $trimmed, $matches) !== 1) {
            throw new InvalidArgumentException("Invalid guest resume TTL [{$this->ttl}].");
        }

        $amount = max(1, (int) $matches[1]);
        $days = match ($matches[2]) {
            'week', 'weeks' => $amount * 7,
            'hour', 'hours' => max(1, (int) ceil($amount / 24)),
            default => $amount,
        };

        return min($maxDays, $days);
    }

    /**
     * Serialize to the `GuestResumeConfig` frontend contract shape.
     *
     * @param  array{maskedEmail: string, expiresAt: string}|null  $bound
     * @return array{
     *     enabled: bool,
     *     endpoint: string,
     *     resendEndpoint: string,
     *     bound: array{maskedEmail: string, expiresAt: string}|null,
     *     askReminderConsent: bool,
     * }
     */
    public function toSchemaArray(string $endpoint, string $resendEndpoint, ?array $bound = null): array
    {
        return [
            'enabled' => $this->enabled,
            'endpoint' => $endpoint,
            'resendEndpoint' => $resendEndpoint,
            'bound' => $bound,
            'askReminderConsent' => $this->askReminderConsent,
        ];
    }
}
