<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Masking;

use Eidos\Forms\Exceptions\InvalidPrivacyStateException;

final class MaskedValueResolver
{
    public function __construct(
        private readonly MaskTokenService $tokens,
    ) {}

    /**
     * Replace untouched `MaskedValue` objects in `$data` with the verified stored plaintext
     * before sanitization and validation run.
     *
     * @param  array<string, mixed>  $data
     * @param  callable(array{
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
     * }): mixed  $valueLoader
     * @return array<string, mixed>
     *
     * @throws InvalidPrivacyStateException
     */
    public function resolve(
        array $data,
        int|string|null $tenantId,
        string $formKey,
        string $viewerKey,
        callable $valueLoader,
    ): array {
        /** @var array<string, mixed> $resolved */
        $resolved = $this->walk($data, '', $tenantId, $formKey, $viewerKey, $valueLoader);

        return $resolved;
    }

    /**
     * @param  array<int|string, mixed>  $data
     * @param  callable(array{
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
     * }): mixed  $valueLoader
     * @return array<int|string, mixed>
     */
    private function walk(
        array $data,
        string $prefix,
        int|string|null $tenantId,
        string $formKey,
        string $viewerKey,
        callable $valueLoader,
    ): array {
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : "{$prefix}.{$key}";

            if (MaskedValue::isMaskedPayload($value)) {
                /** @var string $token */
                $token = $value['maskToken'];
                $claims = $this->tokens->verify(
                    token: $token,
                    expectedTenantId: $tenantId,
                    expectedFormKey: $formKey,
                    expectedFieldPath: $path,
                    expectedViewerKey: $viewerKey,
                );

                $storedValue = $valueLoader($claims);
                if (! $this->tokens->matchesValue($claims, $storedValue)) {
                    throw InvalidPrivacyStateException::maskStale();
                }

                $data[$key] = $storedValue;

                continue;
            }

            if (is_array($value)) {
                $data[$key] = $this->walk($value, $path, $tenantId, $formKey, $viewerKey, $valueLoader);
            }
        }

        return $data;
    }
}
