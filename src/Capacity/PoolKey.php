<?php

declare(strict_types=1);

namespace Eidos\Forms\Capacity;

use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;

final readonly class PoolKey
{
    public string $key;

    public ?string $tenantId;

    public function __construct(string $key, int|string|null $tenantId = null)
    {
        $trimmed = trim($key);
        if ($trimmed === '') {
            throw new \InvalidArgumentException('Capacity pool key must not be empty.');
        }

        $this->key = $trimmed;
        $this->tenantId = TenantContext::normalize($tenantId);
    }

    public static function forField(string $formKey, string $fieldPath, int|string|null $tenantId = null): self
    {
        return new self("{$formKey}:{$fieldPath}", $tenantId);
    }

    public function scopeHash(string|int $optionValue): string
    {
        return ScopeHash::make($this->tenantId, 'capacity_pool', $this->key, (string) $optionValue);
    }
}
