<?php

declare(strict_types=1);

namespace Eidos\Forms\DataProviders;

final readonly class OptionQuery
{
    /**
     * @param  array<string, mixed>  $dependencies
     * @param  list<string|int>  $selected
     */
    public function __construct(
        public string $search = '',
        public int $page = 1,
        public int $perPage = 20,
        public array $dependencies = [],
        public array $selected = [],
        public ?OptionContext $context = null,
        public ?string $locale = null,
        public ?string $mode = null,
        public int|string|null $parent = null,
        public ?string $type = null,
    ) {}

    public function offset(): int
    {
        $page = max(1, $this->page) - 1;
        $perPage = max(1, $this->perPage);
        if ($page > intdiv(PHP_INT_MAX, $perPage)) {
            return PHP_INT_MAX;
        }

        return $page * $perPage;
    }

    public function dependency(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->dependencies)
            ? $this->dependencies[$key]
            : $default;
    }
}
