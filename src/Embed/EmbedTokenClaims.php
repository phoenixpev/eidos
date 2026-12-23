<?php

declare(strict_types=1);

namespace Eidos\Forms\Embed;

final readonly class EmbedTokenClaims
{
    public function __construct(
        public string $formKey,
        public string $origin,
        public int|string|null $tenantId,
        public ?string $userType,
        public ?string $userId,
        public int $issuedAt,
        public int $expiresAt,
    ) {}
}
