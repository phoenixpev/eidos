<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use InvalidArgumentException;

final readonly class IdempotencyKey
{
    public string $scopeHash;

    public ?string $tenantId;

    public function __construct(
        ?string $tenantId,
        public string $formKey,
        public string $key,
        public string $ownerKey = '',
        public ?string $tokenId = null,
        public string $source = 'online',
        public ?string $clientItemId = null,
        public ?CarbonImmutable $clientCapturedAt = null,
    ) {
        if (trim($formKey) === '') {
            throw new InvalidArgumentException('Idempotency form key cannot be empty.');
        }

        if (trim($key) === '') {
            throw new InvalidArgumentException('Idempotency key cannot be empty.');
        }

        $this->tenantId = TenantContext::normalize($tenantId);
        $this->scopeHash = ScopeHash::make($this->tenantId, $formKey, $key, null);
    }

    public function cachePrefix(): string
    {
        return 'fb:idem-v2:'.$this->scopeHash;
    }
}
