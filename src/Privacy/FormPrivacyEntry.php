<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy;

final readonly class FormPrivacyEntry
{
    public function __construct(
        public string $key,
        public string $class,
        public ?string $purpose = null,
        public ?LawfulBasis $lawfulBasis = null,
        public ?SpecialCategoryCondition $specialCondition = null,
        public ErasureStrategy $erasure = ErasureStrategy::Delete,
        public ?string $controller = null,
        public bool $hasSpecialFields = false,
        public bool $hasRetentionPolicy = false,
    ) {}

    /**
     * @return array{
     *     key: string,
     *     class: string,
     *     purpose: string|null,
     *     lawfulBasis: string|null,
     *     specialCondition: string|null,
     *     erasure: string,
     *     controller: string|null,
     *     hasSpecialFields: bool,
     *     hasRetentionPolicy: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'class' => $this->class,
            'purpose' => $this->purpose,
            'lawfulBasis' => $this->lawfulBasis?->value,
            'specialCondition' => $this->specialCondition?->value,
            'erasure' => $this->erasure->value,
            'controller' => $this->controller,
            'hasSpecialFields' => $this->hasSpecialFields,
            'hasRetentionPolicy' => $this->hasRetentionPolicy,
        ];
    }
}
