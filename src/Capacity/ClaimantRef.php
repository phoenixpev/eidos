<?php

declare(strict_types=1);

namespace Eidos\Forms\Capacity;

final readonly class ClaimantRef
{
    /** @var list<string> */
    private const ALLOWED_TYPES = ['submission', 'session', 'custom'];

    public function __construct(
        public string $type,
        public string $ref,
        public ?string $submissionId = null,
    ) {
        if (! in_array($this->type, self::ALLOWED_TYPES, true)) {
            throw new \InvalidArgumentException("Invalid claimant type [{$this->type}].");
        }

        if (trim($this->ref) === '') {
            throw new \InvalidArgumentException('Claimant reference must not be empty.');
        }
    }

    public static function forSubmission(string $submissionId): self
    {
        return new self('submission', $submissionId, $submissionId);
    }

    public static function forSession(string $ownerKey, string $idempotencyKey, string $fieldPath): self
    {
        return new self('session', hash('sha256', "{$ownerKey}|{$idempotencyKey}|{$fieldPath}"));
    }

    public static function custom(string $ref, ?string $submissionId = null): self
    {
        return new self('custom', $ref, $submissionId);
    }
}
