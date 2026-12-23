<?php

declare(strict_types=1);

namespace Eidos\Forms\FilterPresets;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;

final class FilterPresetDefinition
{
    private string $label;

    /** @var array<string, mixed>|Closure */
    private array|Closure $values = [];

    private bool $isDefault = false;

    private function __construct(
        private readonly string $name,
    ) {
        $this->label = $name;
    }

    public static function make(string $name): self
    {
        return new self($name);
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    /**
     * @param  array<string, mixed>|Closure(?Authenticatable): array<string, mixed>  $values
     */
    public function values(array|Closure $values): static
    {
        $this->values = $values;

        return $this;
    }

    public function default(bool $default = true): static
    {
        $this->isDefault = $default;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getRef(): string
    {
        return 'system:'.$this->name;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveValues(?Authenticatable $user): array
    {
        if ($this->values instanceof Closure) {
            $resolved = ($this->values)($user);
            if (! is_array($resolved)) {
                return [];
            }

            /** @var array<string, mixed> $resolved */
            return $resolved;
        }

        return $this->values;
    }
}
