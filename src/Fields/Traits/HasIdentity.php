<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Traits;

trait HasIdentity
{
    protected string $name;

    protected ?string $path = null;

    protected ?string $deprecatedMessage = null;

    /** @var list<string> */
    protected array $aliases = [];

    public function getName(): string
    {
        return $this->name;
    }

    public function path(string $path): static
    {
        $this->path = $path;

        return $this;
    }

    public function getPath(): string
    {
        return $this->path ?? $this->name;
    }

    /**
     * @param  string|list<string>  $aliases
     */
    public function aliasFrom(string|array $aliases): static
    {
        $incoming = is_array($aliases) ? $aliases : [$aliases];
        $merged = [...$this->aliases];

        foreach ($incoming as $alias) {
            if ($alias !== '' && ! in_array($alias, $merged, true)) {
                $merged[] = $alias;
            }
        }

        $this->aliases = $merged;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getAliases(): array
    {
        return $this->aliases;
    }

    public function deprecated(string $message = 'This field is deprecated.'): static
    {
        $this->deprecatedMessage = $message;

        return $this;
    }

    public function getDeprecated(): ?string
    {
        return $this->deprecatedMessage;
    }
}
