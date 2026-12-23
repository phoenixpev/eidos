<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Preview;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Octane-safe container-bound registry for Preview-as personas and subject resolvers.
 */
final class PreviewRegistry
{
    /** @var array<string, Closure|Authenticatable|null> */
    private array $personas = ['guest' => null];

    /** @var (Closure(string): ?Authenticatable)|null */
    private ?Closure $subjectResolver = null;

    /** @var (Closure(string, int): array{data: list<array{id: string, label: string, description?: string}>, has_more: bool})|null */
    private ?Closure $subjectSearcher = null;

    /**
     * @param  array<string, Closure|Authenticatable|null>  $personas
     */
    public function registerPersonas(array $personas): void
    {
        foreach ($personas as $key => $resolver) {
            if (! is_string($key) || trim($key) === '') {
                continue;
            }
            $this->personas[trim($key)] = $resolver;
        }
    }

    /**
     * @return array<string, Closure|Authenticatable|null>
     */
    public function personas(): array
    {
        return $this->personas;
    }

    public function hasPersona(string $key): bool
    {
        return array_key_exists($key, $this->personas);
    }

    public function resolvePersona(string $key): ?Authenticatable
    {
        $entry = $this->personas[$key] ?? null;
        if ($entry === null) {
            return null;
        }

        if ($entry instanceof Authenticatable) {
            return $entry;
        }

        $resolved = $entry();

        return $resolved instanceof Authenticatable ? $resolved : null;
    }

    /**
     * @param  Closure(string): ?Authenticatable  $resolver
     */
    public function resolveSubjectUsing(Closure $resolver): void
    {
        $this->subjectResolver = $resolver;
    }

    public function resolveSubject(string $id): ?Authenticatable
    {
        if ($this->subjectResolver === null) {
            return null;
        }

        $resolved = ($this->subjectResolver)($id);

        return $resolved instanceof Authenticatable ? $resolved : null;
    }

    public function hasSubjectResolver(): bool
    {
        return $this->subjectResolver !== null;
    }

    /**
     * @param  Closure(string, int): array{data: list<array{id: string, label: string, description?: string}>, has_more: bool}  $searcher
     */
    public function searchSubjectsUsing(Closure $searcher): void
    {
        $this->subjectSearcher = $searcher;
    }

    public function hasSubjectSearcher(): bool
    {
        return $this->subjectSearcher !== null;
    }

    /**
     * @return array{data: list<array{id: string, label: string, description?: string}>, has_more: bool}
     */
    public function searchSubjects(string $search, int $page = 1): array
    {
        if ($this->subjectSearcher === null) {
            return ['data' => [], 'has_more' => false];
        }

        return ($this->subjectSearcher)($search, max(1, $page));
    }
}
