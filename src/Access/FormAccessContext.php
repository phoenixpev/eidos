<?php

declare(strict_types=1);

namespace Eidos\Forms\Access;

use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;

final readonly class FormAccessContext
{
    public function __construct(
        public string $formKey,
        public int|string|null $tenantId = null,
        public ?Request $request = null,
        public ?Authenticatable $user = null,
        public ?ContextTokenPayload $contextPayload = null,
        public ?AbstractForm $form = null,
        public ?string $accessGrantHeader = null,
    ) {}

    public function normalizedTenantId(): ?string
    {
        return TenantContext::normalize($this->tenantId);
    }

    public function session(): ?Session
    {
        if ($this->request === null || ! $this->request->hasSession()) {
            return null;
        }

        return $this->request->session();
    }

    public function accessGrant(): ?string
    {
        if ($this->accessGrantHeader !== null && trim($this->accessGrantHeader) !== '') {
            return trim($this->accessGrantHeader);
        }

        $header = $this->request?->header('X-Form-Access');
        if (is_string($header) && trim($header) !== '') {
            return trim($header);
        }

        return null;
    }

    public function ipHash(): ?string
    {
        $ip = $this->request?->ip();
        if (! is_string($ip) || trim($ip) === '') {
            return null;
        }

        $key = KeyDerivation::deriveKey(KeyDerivation::INFO_IP_HASH);

        return substr(hash_hmac('sha256', trim($ip), $key), 0, 32);
    }
}
