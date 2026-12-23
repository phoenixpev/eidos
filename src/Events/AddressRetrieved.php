<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class AddressRetrieved implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $formKey,
        public string $fieldPath,
        public string $provider,
        public ?string $country,
        public int|string|null $tenantId = null,
    ) {}

    /**
     * Redacted payload containing zero address text or query strings.
     *
     * @return array{
     *     form_key: string,
     *     field_path: string,
     *     provider: string,
     *     country: string|null,
     *     tenant_id: int|string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'form_key' => $this->formKey,
            'field_path' => $this->fieldPath,
            'provider' => $this->provider,
            'country' => $this->country,
            'tenant_id' => $this->tenantId,
        ];
    }
}
