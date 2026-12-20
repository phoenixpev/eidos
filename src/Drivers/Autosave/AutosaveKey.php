<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Autosave;

use Eidos\Forms\Support\ScopeHash;

final readonly class AutosaveKey
{
    public function __construct(
        public string $formKey,
        public string $ownerKey,
        public int|string|null $subjectId = null,
        public int|string|null $tenantId = null,
    ) {}

    public function subjectIdString(): ?string
    {
        return $this->subjectId !== null ? (string) $this->subjectId : null;
    }

    public function tenantIdString(): ?string
    {
        return $this->tenantId !== null ? (string) $this->tenantId : null;
    }

    public function scopeHash(): string
    {
        return ScopeHash::make(
            $this->tenantIdString(),
            $this->formKey,
            $this->ownerKey,
            $this->subjectIdString(),
        );
    }

    public function cacheKey(): string
    {
        return 'fb:autosave:'.$this->scopeHash();
    }
}
