<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Closure;
use Illuminate\Database\Eloquent\Model;

final class MorphReference
{
    private ?Model $resolvedModel;

    private bool $loaded;

    /**
     * @param  (Closure(): ?Model)|null  $resolver
     */
    public function __construct(
        public readonly string $type,
        public readonly int|string $id,
        ?Model $model = null,
        private readonly ?Closure $resolver = null,
    ) {
        $this->resolvedModel = $model;
        $this->loaded = $model !== null;
    }

    /**
     * @param  (Closure(): ?Model)|null  $resolver
     */
    public static function make(
        string $type,
        int|string $id,
        ?Model $model = null,
        ?Closure $resolver = null,
    ): self {
        return new self(
            type: $type,
            id: $id,
            model: $model,
            resolver: $resolver,
        );
    }

    public function model(): ?Model
    {
        if (! $this->loaded) {
            $this->loaded = true;
            $this->resolvedModel = $this->resolver !== null ? ($this->resolver)() : null;
        }

        return $this->resolvedModel;
    }

    public function isLoaded(): bool
    {
        return $this->loaded;
    }

    public function __get(string $name): mixed
    {
        if ($name === 'model') {
            return $this->model();
        }

        throw new \LogicException("Undefined property [{$name}] on ".self::class.'.');
    }

    public function __isset(string $name): bool
    {
        return $name === 'model' && $this->model() !== null;
    }

    /**
     * @return array{type: string, id: int|string}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'id' => $this->id,
        ];
    }
}
