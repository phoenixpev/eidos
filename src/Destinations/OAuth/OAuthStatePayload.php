<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\OAuth;

use Eidos\Forms\Support\Redactor;
use InvalidArgumentException;
use SensitiveParameter;

final readonly class OAuthStatePayload
{
    /**
     * @param  list<string>  $scopes
     */
    public function __construct(
        public string $driver,
        public string $tenantScope,
        public ?string $tenantId,
        public string $userId,
        public string $key,
        public ?string $label,
        #[SensitiveParameter] public string $codeVerifier,
        #[SensitiveParameter] public string $nonce,
        public int $expiresAt,
        public string $redirectUri,
        public array $scopes = [],
    ) {}

    /**
     * @return array{
     *     driver: string,
     *     tenant_scope: string,
     *     tenant_id: string|null,
     *     user_id: string,
     *     key: string,
     *     label: string|null,
     *     code_verifier: string,
     *     nonce: string,
     *     exp: int,
     *     redirect_uri: string,
     *     scopes: list<string>,
     * }
     */
    public function toArray(): array
    {
        return [
            'driver' => $this->driver,
            'tenant_scope' => $this->tenantScope,
            'tenant_id' => $this->tenantId,
            'user_id' => $this->userId,
            'key' => $this->key,
            'label' => $this->label,
            'code_verifier' => $this->codeVerifier,
            'nonce' => $this->nonce,
            'exp' => $this->expiresAt,
            'redirect_uri' => $this->redirectUri,
            'scopes' => $this->scopes,
        ];
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $driver = self::requireString($data, 'driver');
        $tenantScope = self::requireString($data, 'tenant_scope');
        $userId = self::requireString($data, 'user_id');
        $key = self::requireString($data, 'key');
        $codeVerifier = self::requireString($data, 'code_verifier');
        $nonce = self::requireString($data, 'nonce');
        $redirectUri = self::requireString($data, 'redirect_uri');

        $expiresAt = $data['exp'] ?? null;
        if (! is_int($expiresAt)) {
            throw new InvalidArgumentException('OAuth state payload is missing a valid expiration timestamp.');
        }

        $tenantId = self::optionalString($data, 'tenant_id');
        $label = self::optionalString($data, 'label');

        if (! OAuthPkce::isValidVerifier($codeVerifier)) {
            throw new InvalidArgumentException('OAuth state payload contains an invalid PKCE code_verifier.');
        }

        $scopes = [];
        $rawScopes = $data['scopes'] ?? [];
        if (is_array($rawScopes)) {
            foreach ($rawScopes as $scope) {
                if (is_string($scope) && trim($scope) !== '') {
                    $scopes[] = trim($scope);
                }
            }
        }

        return new self(
            driver: $driver,
            tenantScope: $tenantScope,
            tenantId: $tenantId,
            userId: $userId,
            key: $key,
            label: $label,
            codeVerifier: $codeVerifier,
            nonce: $nonce,
            expiresAt: $expiresAt,
            redirectUri: $redirectUri,
            scopes: $scopes,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'driver' => $this->driver,
            'tenantScope' => $this->tenantScope,
            'tenantId' => $this->tenantId,
            'userId' => $this->userId,
            'key' => $this->key,
            'label' => $this->label,
            'codeVerifier' => Redactor::MASK,
            'nonce' => Redactor::MASK,
            'expiresAt' => $this->expiresAt,
            'redirectUri' => $this->redirectUri,
            'scopes' => $this->scopes,
        ];
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    private static function requireString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException("OAuth state payload is missing [{$key}].");
        }

        return $value;
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    private static function optionalString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("OAuth state payload has an invalid [{$key}] value.");
        }

        return $value === '' ? null : $value;
    }
}
