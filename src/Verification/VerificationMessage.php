<?php

declare(strict_types=1);

namespace Eidos\Forms\Verification;

final readonly class VerificationMessage
{
    public function __construct(
        public string $channel,
        public string $target,
        public string $targetHint,
        public string $code,
        public string $formKey,
        public string $fieldPath,
        public int $ttlMinutes,
        public string $idempotencyKey,
        public int|string|null $tenantId = null,
        public ?string $host = null,
        public ?string $queue = null,
    ) {}
}
