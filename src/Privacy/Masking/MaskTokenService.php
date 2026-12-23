<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Masking;

use Carbon\CarbonImmutable;
use Eidos\Forms\Exceptions\InvalidPrivacyStateException;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use JsonException;

final class MaskTokenService
{
    public const TOKEN_PREFIX = 'mt_';

    private readonly Container $container;

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    public function issue(
        int|string|null $tenantId,
        string $formKey,
        string $fieldPath,
        ?string $subjectType,
        int|string|null $subjectId,
        ?string $submissionId,
        string $viewerKey,
        mixed $value,
        int $expiresAt,
    ): string {
        $tenantScope = TenantContext::normalize($tenantId) ?? '';
        $payload = [
            'v' => 1,
            'tenant_scope' => $tenantScope,
            'formKey' => $formKey,
            'fieldPath' => $fieldPath,
            'subjectType' => $subjectType,
            'subjectId' => $subjectId !== null ? (string) $subjectId : null,
            'submissionId' => $submissionId,
            'viewerKey' => $viewerKey,
            'valueHash' => $this->hashValue($value),
            'exp' => $expiresAt,
        ];

        $json = json_encode($payload, JSON_THROW_ON_ERROR);

        return self::TOKEN_PREFIX.Crypt::encryptString($json);
    }

    /**
     * Decrypt and validate token structure, expiry, tenant, form, field, and viewer bindings.
     *
     * @return array{
     *     v: int,
     *     tenant_scope: string,
     *     formKey: string,
     *     fieldPath: string,
     *     subjectType: string|null,
     *     subjectId: string|null,
     *     submissionId: string|null,
     *     viewerKey: string,
     *     valueHash: string,
     *     exp: int,
     * }
     *
     * @throws InvalidPrivacyStateException
     */
    public function verify(
        string $token,
        int|string|null $expectedTenantId,
        string $expectedFormKey,
        string $expectedFieldPath,
        string $expectedViewerKey,
    ): array {
        if (! str_starts_with($token, self::TOKEN_PREFIX)) {
            throw InvalidPrivacyStateException::maskInvalid();
        }

        $ciphertext = substr($token, strlen(self::TOKEN_PREFIX));
        if ($ciphertext === '') {
            throw InvalidPrivacyStateException::maskInvalid();
        }

        try {
            $json = Crypt::decryptString($ciphertext);
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            throw InvalidPrivacyStateException::maskInvalid();
        }

        if (! is_array($decoded) || ($decoded['v'] ?? null) !== 1) {
            throw InvalidPrivacyStateException::maskInvalid();
        }

        $exp = $decoded['exp'] ?? null;
        $tenantScope = $decoded['tenant_scope'] ?? null;
        $formKey = $decoded['formKey'] ?? null;
        $fieldPath = $decoded['fieldPath'] ?? null;
        $viewerKey = $decoded['viewerKey'] ?? null;
        $valueHash = $decoded['valueHash'] ?? null;

        if (
            ! is_int($exp)
            || ! is_string($tenantScope)
            || ! is_string($formKey)
            || ! is_string($fieldPath)
            || ! is_string($viewerKey)
            || ! is_string($valueHash)
        ) {
            throw InvalidPrivacyStateException::maskInvalid();
        }

        if ($exp < CarbonImmutable::now()->getTimestamp()) {
            throw InvalidPrivacyStateException::maskTokenExpired();
        }

        $expectedScope = TenantContext::normalize($expectedTenantId) ?? '';
        if (! hash_equals($expectedScope, $tenantScope)) {
            throw InvalidPrivacyStateException::revealForbidden('Mask token tenant does not match current context.');
        }

        if (! hash_equals($expectedFormKey, $formKey)) {
            throw InvalidPrivacyStateException::maskInvalid('Mask token does not match this form.');
        }

        if (! hash_equals($expectedFieldPath, $fieldPath)) {
            throw InvalidPrivacyStateException::maskInvalid('Mask token does not match this field path.');
        }

        if (! hash_equals($expectedViewerKey, $viewerKey)) {
            throw InvalidPrivacyStateException::revealForbidden('Mask token does not match the current viewer.');
        }

        $subjectType = isset($decoded['subjectType']) && is_string($decoded['subjectType']) ? $decoded['subjectType'] : null;
        $subjectId = isset($decoded['subjectId']) && is_string($decoded['subjectId']) ? $decoded['subjectId'] : null;
        $submissionId = isset($decoded['submissionId']) && is_string($decoded['submissionId']) ? $decoded['submissionId'] : null;

        return [
            'v' => 1,
            'tenant_scope' => $tenantScope,
            'formKey' => $formKey,
            'fieldPath' => $fieldPath,
            'subjectType' => $subjectType,
            'subjectId' => $subjectId,
            'submissionId' => $submissionId,
            'viewerKey' => $viewerKey,
            'valueHash' => $valueHash,
            'exp' => $exp,
        ];
    }

    /**
     * @param  array{valueHash: string}  $claims
     */
    public function matchesValue(array $claims, mixed $currentValue): bool
    {
        return hash_equals($claims['valueHash'], $this->hashValue($currentValue));
    }

    public function hashValue(mixed $value): string
    {
        $canonical = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $masterKey = $this->resolveMasterKey();
        $key = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX, $masterKey);

        return hash_hmac('sha256', 'mask:'.$canonical, $key);
    }

    private function resolveMasterKey(): ?string
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        $config = $this->container->make('config');
        $key = $config->get('form-builder.security.blind_index_key');
        if (! is_string($key) || trim($key) === '') {
            $key = $config->get('form-builder.privacy.blind_index.key');
        }

        return is_string($key) && trim($key) !== '' ? $key : null;
    }
}
