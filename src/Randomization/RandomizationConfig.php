<?php

declare(strict_types=1);

namespace Eidos\Forms\Randomization;

final readonly class RandomizationConfig
{
    public function __construct(
        public SeedSource $seedSource = SeedSource::PerRespondent,
        public ?int $fixedSeed = null,
        public int $seedVersion = 1,
    ) {
        if ($this->seedSource === SeedSource::Fixed && ($this->fixedSeed === null || $this->fixedSeed < 0)) {
            throw new \InvalidArgumentException('RandomizationConfig with SeedSource::Fixed requires a non-negative fixedSeed.');
        }

        if ($this->seedVersion < 1) {
            throw new \InvalidArgumentException('RandomizationConfig seedVersion must be at least 1.');
        }
    }

    /**
     * @return array{seeded: bool}
     */
    public function toPublicArray(): array
    {
        return [
            'seeded' => $this->seedSource !== SeedSource::Disabled,
        ];
    }
}
