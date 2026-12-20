<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Traits;

use Closure;
use Eidos\Forms\Contracts\CastContract;

trait HasState
{
    protected mixed $default = null;

    protected bool $hasDefault = false;

    protected bool $disabled = false;

    protected bool $readonly = false;

    protected bool $dehydrated = true;

    protected Closure|bool $saveWhen = true;

    protected ?CastContract $cast = null;

    /** @var list<string|callable> */
    protected array $sanitizers = [];

    protected ?Closure $hydrateCallback = null;

    protected ?Closure $dehydrateCallback = null;

    public function default(mixed $value): static
    {
        $this->default = $value;
        $this->hasDefault = true;

        return $this;
    }

    public function getDefault(): mixed
    {
        return $this->default;
    }

    public function hasDefault(): bool
    {
        return $this->hasDefault;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    protected function resolveDefault(array $context = []): mixed
    {
        if ($this->default instanceof Closure) {
            return ($this->default)($context);
        }

        return $this->default;
    }

    public function disabled(bool $disabled = true): static
    {
        $this->disabled = $disabled;

        return $this;
    }

    public function isDisabled(): bool
    {
        return $this->disabled;
    }

    public function readonly(bool $readonly = true): static
    {
        $this->readonly = $readonly;

        return $this;
    }

    public function isReadonly(): bool
    {
        return $this->readonly;
    }

    public function dehydrated(bool $dehydrated = true): static
    {
        $this->dehydrated = $dehydrated;

        return $this;
    }

    public function isDehydrated(): bool
    {
        return $this->dehydrated;
    }

    public function saveWhen(Closure|bool $condition): static
    {
        $this->saveWhen = $condition;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function shouldSave(array $state): bool
    {
        if (! $this->dehydrated) {
            return false;
        }

        if ($this->saveWhen instanceof Closure) {
            return (bool) ($this->saveWhen)($state);
        }

        return $this->saveWhen;
    }

    public function cast(?CastContract $cast): static
    {
        $this->cast = $cast;

        return $this;
    }

    public function getCast(): ?CastContract
    {
        return $this->cast;
    }

    /**
     * @param  string|callable|list<string|callable>  $sanitizers
     */
    public function sanitize(string|callable|array $sanitizers): static
    {
        if (is_string($sanitizers) || is_callable($sanitizers)) {
            $this->sanitizers[] = $sanitizers;

            return $this;
        }

        foreach ($sanitizers as $sanitizer) {
            $this->sanitizers[] = $sanitizer;
        }

        return $this;
    }

    /**
     * @return list<string|callable>
     */
    public function getSanitizers(): array
    {
        return $this->sanitizers;
    }

    public function hydrateUsing(?Closure $callback): static
    {
        $this->hydrateCallback = $callback;

        return $this;
    }

    public function getHydrateCallback(): ?Closure
    {
        return $this->hydrateCallback;
    }

    public function dehydrateUsing(?Closure $callback): static
    {
        $this->dehydrateCallback = $callback;

        return $this;
    }

    public function getDehydrateCallback(): ?Closure
    {
        return $this->dehydrateCallback;
    }
}
