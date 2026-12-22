<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy;

final readonly class PrivacyConfig
{
    public function __construct(
        public ?string $purpose = null,
        public ?LawfulBasis $lawfulBasis = null,
        public ?SpecialCategoryCondition $specialCategoryCondition = null,
        public ErasureStrategy $erasure = ErasureStrategy::Delete,
        public ?string $controller = null,
    ) {}

    public static function make(
        ?string $purpose = null,
        LawfulBasis|string|null $lawfulBasis = null,
        SpecialCategoryCondition|string|null $specialCategoryCondition = null,
        ErasureStrategy|string $erasure = ErasureStrategy::Delete,
        ?string $controller = null,
    ): self {
        $resolvedPurpose = $purpose !== null && trim($purpose) !== '' ? trim($purpose) : null;
        $resolvedController = $controller !== null && trim($controller) !== '' ? trim($controller) : null;
        $resolvedBasis = is_string($lawfulBasis) ? LawfulBasis::from($lawfulBasis) : $lawfulBasis;
        $resolvedCondition = is_string($specialCategoryCondition)
            ? SpecialCategoryCondition::from($specialCategoryCondition)
            : $specialCategoryCondition;
        $resolvedErasure = is_string($erasure) ? ErasureStrategy::from($erasure) : $erasure;

        return new self(
            purpose: $resolvedPurpose,
            lawfulBasis: $resolvedBasis,
            specialCategoryCondition: $resolvedCondition,
            erasure: $resolvedErasure,
            controller: $resolvedController,
        );
    }

    /**
     * @return array{
     *     purpose: string|null,
     *     lawfulBasis: string|null,
     *     specialCategoryCondition: string|null,
     *     erasure: string,
     *     controller: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'purpose' => $this->purpose,
            'lawfulBasis' => $this->lawfulBasis?->value,
            'specialCategoryCondition' => $this->specialCategoryCondition?->value,
            'erasure' => $this->erasure->value,
            'controller' => $this->controller,
        ];
    }
}
