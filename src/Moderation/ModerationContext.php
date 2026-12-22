<?php

declare(strict_types=1);

namespace Eidos\Forms\Moderation;

final readonly class ModerationContext
{
    /**
     * @param  array<string, mixed>  $defaults  Optional form-level moderation defaults.
     */
    public function __construct(
        public string $formKey,
        public string|int|null $tenantId = null,
        public ?string $locale = null,
        public bool $isPrecognition = false,
        public bool $allowRemote = true,
        public ?string $fieldPath = null,
        public array $defaults = [],
    ) {}
}
