<?php

declare(strict_types=1);

namespace Eidos\Forms\Experiments;

final readonly class ExperimentContext
{
    /**
     * @param  array<string, string>  $variants
     */
    public function __construct(
        private array $variants = [],
    ) {}

    public function variant(string $key, string $default = 'control'): string
    {
        $resolved = $this->variants[$key] ?? null;

        return is_string($resolved) && $resolved !== '' ? $resolved : $default;
    }

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        return $this->variants;
    }

    /**
     * @return list<array{key: string, variant: string}>
     */
    public function toSchemaList(): array
    {
        $list = [];
        foreach ($this->variants as $key => $variant) {
            $list[] = [
                'key' => $key,
                'variant' => $variant,
            ];
        }

        return $list;
    }
}
