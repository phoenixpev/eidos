<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms\Config;

use InvalidArgumentException;

final readonly class SubmissionConfig
{
    private const PREFIX_PATTERN = '/\A[A-Z0-9][A-Z0-9_-]{0,15}\z/';

    public ?string $referencePrefix;

    public ?string $guestEmailField;

    public function __construct(
        public bool $enabled = true,
        ?string $referencePrefix = null,
        public bool $storePayload = true,
        ?string $guestEmailField = null,
    ) {
        $normalizedPrefix = $referencePrefix !== null ? strtoupper(trim($referencePrefix)) : null;
        if ($normalizedPrefix === '') {
            $normalizedPrefix = null;
        }

        if ($normalizedPrefix !== null && preg_match(self::PREFIX_PATTERN, $normalizedPrefix) !== 1) {
            throw new InvalidArgumentException(
                "Invalid submission reference prefix [{$referencePrefix}]. Expected 1-16 alphanumeric, hyphen, or underscore characters.",
            );
        }

        $normalizedEmailField = $guestEmailField !== null ? trim($guestEmailField) : null;
        if ($normalizedEmailField === '') {
            $normalizedEmailField = null;
        }

        $this->referencePrefix = $normalizedPrefix;
        $this->guestEmailField = $normalizedEmailField;
    }

    public static function make(
        bool $enabled = true,
        ?string $referencePrefix = null,
        bool $storePayload = true,
        ?string $guestEmailField = null,
    ): self {
        return new self(
            enabled: $enabled,
            referencePrefix: $referencePrefix,
            storePayload: $storePayload,
            guestEmailField: $guestEmailField,
        );
    }

    public function resolvedPrefix(string $default = 'FB'): string
    {
        if ($this->referencePrefix !== null) {
            return $this->referencePrefix;
        }

        $normalized = strtoupper(trim($default));

        return preg_match(self::PREFIX_PATTERN, $normalized) === 1 ? $normalized : 'FB';
    }
}
