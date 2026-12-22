<?php

declare(strict_types=1);

namespace Eidos\Forms\Moderation;

final readonly class ModerationInput
{
    /**
     * @param  list<ModerationCategory>  $categories
     */
    public function __construct(
        public string $text,
        public string $fieldPath,
        public array $categories,
        public ?string $locale,
        public string $formKey,
        public string|int|null $tenantId,
    ) {}
}
