<?php

declare(strict_types=1);

namespace Eidos\Forms\Units;

final readonly class UnitDefinition
{
    public function __construct(
        public string $key,
        public string $dimension,
        public float $factor,
        public float $offset,
        public string $symbol,
        public string $labelKey,
        public ?string $label = null,
    ) {}

    public function toBase(float $value): float
    {
        return ($value * $this->factor) + $this->offset;
    }

    public function fromBase(float $base): float
    {
        return ($base - $this->offset) / $this->factor;
    }

    /**
     * @return array{
     *     key: string,
     *     dimension: string,
     *     factor: float,
     *     offset: float,
     *     symbol: string,
     *     label: string,
     * }
     */
    public function toArray(): array
    {
        $resolvedLabel = $this->label ?? $this->resolveLabel();

        return [
            'key' => $this->key,
            'dimension' => $this->dimension,
            'factor' => $this->factor,
            'offset' => $this->offset,
            'symbol' => $this->symbol,
            'label' => $resolvedLabel,
        ];
    }

    private function resolveLabel(): string
    {
        try {
            if (function_exists('trans')) {
                $translated = trans($this->labelKey);
                if (is_string($translated) && $translated !== '' && $translated !== $this->labelKey) {
                    return $translated;
                }
            }
        } catch (\Throwable) {
            // Fall back cleanly when translator is unavailable outside Laravel bootstrap.
        }

        return $this->symbol;
    }
}
