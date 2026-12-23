<?php

declare(strict_types=1);

namespace Eidos\Forms\Signing;

final readonly class SignerIdentity
{
    public function __construct(
        public string $name,
        public string $email,
        public ?string $userType = null,
        public ?string $userId = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'name' => '[REDACTED]',
            'email' => '[REDACTED]',
            'userType' => $this->userType,
            'userId' => $this->userId,
        ];
    }
}
