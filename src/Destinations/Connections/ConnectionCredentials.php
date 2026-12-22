<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Connections;

use Carbon\CarbonImmutable;

final readonly class ConnectionCredentials
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string $connectionId,
        public string $driver,
        public string $authType,
        public ?string $accessToken = null,
        public ?CarbonImmutable $expiresAt = null,
        public array $meta = [],
    ) {}

    public function serviceAccountEmail(): ?string
    {
        $email = $this->meta['service_account_email'] ?? null;

        return is_string($email) && $email !== '' ? $email : null;
    }
}
