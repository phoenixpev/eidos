<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Autosave;

use DateTimeInterface;

final readonly class AutosavePayload
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public array $payload,
        public int $version = 1,
        public ?string $lastActiveStep = null,
        public ?string $clientTabId = null,
        public ?DateTimeInterface $expiresAt = null,
    ) {}
}
