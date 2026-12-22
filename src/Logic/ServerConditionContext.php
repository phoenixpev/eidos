<?php

declare(strict_types=1);

namespace Eidos\Forms\Logic;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Restricted context passed to server-evaluated condition handlers (E10 §4).
 * Exposes ONLY declared `dependsOn` paths — undeclared paths always return null.
 */
final readonly class ServerConditionContext
{
    /**
     * @param  array<string, mixed>  $values  Normalized, sanitized values keyed by declared `dependsOn` path.
     * @param  array<string, mixed>|null  $scopeRow  Declared row values when repeater-scoped.
     * @param  array{context: array<string, mixed>, user: array<string, mixed>}  $variables
     */
    public function __construct(
        private array $values,
        private ?array $scopeRow = null,
        private ?Authenticatable $user = null,
        private string|int|null $tenantId = null,
        private ?Model $subject = null,
        private array $variables = ['context' => [], 'user' => []],
    ) {}

    public function value(string $path): mixed
    {
        return array_key_exists($path, $this->values) ? $this->values[$path] : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function declaredValues(): array
    {
        return $this->values;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function scopeRow(): ?array
    {
        return $this->scopeRow;
    }

    public function user(): ?Authenticatable
    {
        return $this->user;
    }

    public function tenantId(): string|int|null
    {
        return $this->tenantId;
    }

    public function subject(): ?Model
    {
        return $this->subject;
    }

    /**
     * @return array{context: array<string, mixed>, user: array<string, mixed>}
     */
    public function variables(): array
    {
        return $this->variables;
    }
}
