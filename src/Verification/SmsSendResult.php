<?php

declare(strict_types=1);

namespace Eidos\Forms\Verification;

final readonly class SmsSendResult
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public bool $accepted,
        public ?string $providerMessageId = null,
        public ?string $driver = null,
        public array $meta = [],
    ) {}
}
