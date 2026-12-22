<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Retention;

use Eidos\Forms\Contracts\PiiCategoryContract;

final class AnonymisationPlan
{
    /** @var array<string, Anonymiser> */
    private array $fields = [];

    /** @var array<string, PiiCategoryContract> */
    private array $categories = [];

    private Anonymiser $defaultAnonymiser;

    public function __construct(?Anonymiser $defaultAnonymiser = null)
    {
        $this->defaultAnonymiser = $defaultAnonymiser ?? Anonymiser::null();
    }

    public static function make(?Anonymiser $defaultAnonymiser = null): self
    {
        return new self($defaultAnonymiser);
    }

    public function field(string $path, Anonymiser $anonymiser, ?PiiCategoryContract $category = null): self
    {
        $this->fields[$path] = $anonymiser;
        if ($category !== null) {
            $this->categories[$path] = $category;
        }

        return $this;
    }

    public function defaultAnonymiser(): Anonymiser
    {
        return $this->defaultAnonymiser;
    }

    public function forField(string $path): Anonymiser
    {
        return $this->fields[$path] ?? $this->defaultAnonymiser;
    }

    public function categoryForField(string $path): ?PiiCategoryContract
    {
        return $this->categories[$path] ?? null;
    }

    /**
     * @return list<string>
     */
    public function paths(): array
    {
        return array_keys($this->fields);
    }

    /**
     * @return array<string, Anonymiser>
     */
    public function entries(): array
    {
        return $this->fields;
    }

    public function isEmpty(): bool
    {
        return $this->fields === [];
    }
}
