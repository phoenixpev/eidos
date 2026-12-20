<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Draft;

use DateTimeInterface;

final readonly class DraftPayload
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public array $payload,
        public int $version = 1,
        public ?string $draftId = null,
        public ?string $label = null,
        public ?string $schemaHash = null,
        public ?string $lastActiveStep = null,
        public ?DateTimeInterface $expiresAt = null,
    ) {}
}
