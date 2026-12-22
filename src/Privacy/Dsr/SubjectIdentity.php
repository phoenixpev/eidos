<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Dsr;

use Eidos\Forms\Privacy\SubjectIdentifierType;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Traits\Macroable;
use InvalidArgumentException;

final class SubjectIdentity
{
    use Macroable;

    /** @var list<array{type: string, value: string}> */
    private array $identifiers = [];

    private ?string $userType = null;

    private ?string $userId = null;

    private ?string $tenantId = null;

    private function __construct() {}

    public static function make(?string $tenantId = null): self
    {
        $instance = new self;
        $instance->tenantId = $tenantId !== null ? TenantContext::normalize($tenantId) : null;

        return $instance;
    }

    public function tenant(int|string|null $tenantId): self
    {
        $this->tenantId = TenantContext::normalize($tenantId);

        return $this;
    }

    public function email(string $email): self
    {
        return $this->identifier(SubjectIdentifierType::Email->value, $email);
    }

    public function phone(string $phone): self
    {
        return $this->identifier(SubjectIdentifierType::Phone->value, $phone);
    }

    public function governmentId(string $value): self
    {
        return $this->identifier(SubjectIdentifierType::GovernmentId->value, $value);
    }

    public function user(Authenticatable $user): self
    {
        $id = $user->getAuthIdentifier();
        if (! is_int($id) && ! is_string($id)) {
            throw new InvalidArgumentException('Authenticated user identifier must be an int or string.');
        }

        $this->userType = $user::class;
        $this->userId = (string) $id;

        return $this;
    }

    public function userReference(string $userType, string|int $userId): self
    {
        $this->userType = trim($userType);
        $this->userId = (string) $userId;

        return $this;
    }

    public function identifier(SubjectIdentifierType|string $type, string $value): self
    {
        $typeKey = strtolower(trim($type instanceof SubjectIdentifierType ? $type->value : $type));
        if ($typeKey === '') {
            throw new InvalidArgumentException('Subject identifier type must not be empty.');
        }

        $trimmedValue = trim($value);
        if ($trimmedValue === '') {
            return $this;
        }

        $this->identifiers[] = [
            'type' => $typeKey,
            'value' => $trimmedValue,
        ];

        return $this;
    }

    /**
     * @return list<array{type: string, value: string}>
     */
    public function identifiers(): array
    {
        return $this->identifiers;
    }

    public function userType(): ?string
    {
        return $this->userType;
    }

    public function userId(): ?string
    {
        return $this->userId;
    }

    public function tenantId(): ?string
    {
        return $this->tenantId;
    }

    public function ownerKey(): ?string
    {
        return $this->userId !== null ? 'user:'.$this->userId : null;
    }

    public function isEmpty(): bool
    {
        return $this->identifiers === [] && $this->userId === null;
    }

    /**
     * Return redacted display hints safe for UI summaries and export manifests.
     *
     * @return list<array{type: string, display: string}>
     */
    public function displayList(): array
    {
        $display = [];
        foreach ($this->identifiers as $entry) {
            $type = $entry['type'];
            $value = $entry['value'];

            $masked = match ($type) {
                SubjectIdentifierType::Email->value => self::maskEmailDisplay($value),
                default => self::maskGenericDisplay($value),
            };

            $display[] = [
                'type' => $type,
                'display' => $masked,
            ];
        }

        if ($this->userId !== null) {
            $display[] = [
                'type' => SubjectIdentifierType::UserId->value,
                'display' => 'user:••••',
            ];
        }

        return $display;
    }

    /**
     * Return structured payload intended strictly for encrypted storage (`encrypted:array`).
     *
     * @return array{
     *     identifiers: list<array{type: string, value: string}>,
     *     user_type: string|null,
     *     user_id: string|null,
     *     tenant_id: string|null,
     * }
     */
    public function toEncryptedPayload(): array
    {
        return [
            'identifiers' => $this->identifiers,
            'user_type' => $this->userType,
            'user_id' => $this->userId,
            'tenant_id' => $this->tenantId,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromEncryptedPayload(array $payload): self
    {
        $tenantId = isset($payload['tenant_id']) && is_string($payload['tenant_id']) ? $payload['tenant_id'] : null;
        $identity = self::make($tenantId);

        if (isset($payload['identifiers']) && is_array($payload['identifiers'])) {
            foreach ($payload['identifiers'] as $item) {
                if (is_array($item) && isset($item['type'], $item['value']) && is_string($item['type']) && is_string($item['value'])) {
                    $identity->identifier($item['type'], $item['value']);
                }
            }
        }

        if (
            isset($payload['user_type'], $payload['user_id'])
            && is_string($payload['user_type'])
            && is_string($payload['user_id'])
        ) {
            $identity->userReference($payload['user_type'], $payload['user_id']);
        }

        return $identity;
    }

    private static function maskEmailDisplay(string $email): string
    {
        $at = mb_strpos($email, '@', 0, 'UTF-8');
        if ($at === false || $at === 0) {
            return '•••';
        }

        return mb_substr($email, 0, 1, 'UTF-8').'***@'.mb_substr($email, $at + 1, null, 'UTF-8');
    }

    private static function maskGenericDisplay(string $value): string
    {
        $len = mb_strlen($value, 'UTF-8');
        $tail = $len >= 6 ? mb_substr($value, -min(4, (int) floor($len / 3)), null, 'UTF-8') : '';

        return $tail !== '' ? '•••• '.$tail : '••••••••';
    }
}
