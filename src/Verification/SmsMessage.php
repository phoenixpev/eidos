<?php

declare(strict_types=1);

namespace Eidos\Forms\Verification;

final readonly class SmsMessage
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string $to,
        public string $body,
        public string $idempotencyKey,
        public array $meta = [],
    ) {}
}
