<?php

declare(strict_types=1);

namespace Eidos\Forms\Payments;

use Illuminate\Contracts\Auth\Authenticatable;

final readonly class PaymentContext
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string $formKey,
        public string $fieldPath,
        public int|string|null $tenantId = null,
        public ?Authenticatable $user = null,
        public ?string $ownerKey = null,
        public ?string $contextHash = null,
        public ?string $draftId = null,
        public ?string $locale = null,
        public array $meta = [],
    ) {}
}
