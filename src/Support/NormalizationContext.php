<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Illuminate\Support\Arr;

final class NormalizationContext
{
    /** @var array<string, mixed> */
    private array $meta;

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly string $fieldPath = '',
        public readonly array $state = [],
        public readonly array $context = [],
        public readonly ?string $locale = null,
        array $meta = [],
    ) {
        $this->meta = $meta;
    }

    public function withFieldPath(string $fieldPath): self
    {
        return new self(
            fieldPath: $fieldPath,
            state: $this->state,
            context: $this->context,
            locale: $this->locale,
            meta: $this->meta,
        );
    }

    public function state(string $path, mixed $default = null): mixed
    {
        return Arr::get($this->state, $path, $default);
    }

    public function setMeta(string $key, mixed $value): void
    {
        $this->meta[$key] = $value;
    }

    public function getMeta(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->meta)
            ? $this->meta[$key]
            : $default;
    }

    public function hasMeta(string $key): bool
    {
        return array_key_exists($key, $this->meta);
    }

    /**
     * @return array<string, mixed>
     */
    public function allMeta(): array
    {
        return $this->meta;
    }
}
