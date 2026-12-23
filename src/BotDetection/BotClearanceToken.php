<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

use Carbon\CarbonImmutable;
use Eidos\Forms\Exceptions\BotClearanceRequiredException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;
use JsonException;

final class BotClearanceToken
{
    public const HEADER = 'X-Form-Bot-Clearance';

    public const DEFAULT_TTL_SECONDS = 900;

    /**
     * @param  list<string>  $scopes
     * @return array{token: string, expiresAt: CarbonImmutable, scopes: list<string>}
     */
    public static function issue(
        string $formKey,
        int|string|null $tenantId,
        string $contextFingerprint,
        array $scopes,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        ?float $aggregateScore = null,
    ): array {
        if ($formKey === '') {
            throw new InvalidArgumentException('Bot clearance formKey must not be empty.');
        }

        if ($contextFingerprint === '') {
            throw new InvalidArgumentException('Bot clearance contextFingerprint must not be empty.');
        }

        $normalizedScopes = [];
        foreach ($scopes as $scope) {
            $trimmed = trim($scope);
            if ($trimmed !== '' && ! in_array($trimmed, $normalizedScopes, true)) {
                $normalizedScopes[] = $trimmed;
            }
        }

        $ttl = max(1, $ttlSeconds);
        $expiresAt = CarbonImmutable::now()->addSeconds($ttl);
        $normalizedTenant = TenantContext::normalize($tenantId);

        $payload = [
            'v' => 1,
            'f' => $formKey,
            't' => $normalizedTenant,
            'c' => $contextFingerprint,
            's' => $normalizedScopes,
            'd' => BotDecision::Allow->value,
            'sc' => $aggregateScore,
            'exp' => $expiresAt->getTimestamp(),
        ];

        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new BotClearanceRequiredException('invalid', 'Unable to encode bot clearance token.', previous: $exception);
        }

        return [
            'token' => Crypt::encryptString($json),
            'expiresAt' => $expiresAt,
            'scopes' => $normalizedScopes,
        ];
    }

    /**
     * @return array{scopes: list<string>, score: float|null, expiresAt: int}
     *
     * @throws BotClearanceRequiredException
     */
    public static function verify(
        string $token,
        string $expectedFormKey,
        int|string|null $expectedTenantId,
        string $expectedContextFingerprint,
        string $endpoint,
    ): array {
        $trimmed = trim($token);
        if ($trimmed === '') {
            throw new BotClearanceRequiredException('missing');
        }

        try {
            $json = Crypt::decryptString($trimmed);
        } catch (DecryptException $exception) {
            throw new BotClearanceRequiredException('invalid', previous: $exception);
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new BotClearanceRequiredException('invalid', previous: $exception);
        }

        if (! is_array($decoded) || ($decoded['v'] ?? null) !== 1 || ($decoded['d'] ?? null) !== BotDecision::Allow->value) {
            throw new BotClearanceRequiredException('invalid');
        }

        $expiresAt = $decoded['exp'] ?? null;
        $formKey = $decoded['f'] ?? null;
        $rawTenant = $decoded['t'] ?? null;
        $fingerprint = $decoded['c'] ?? null;
        $rawScopes = $decoded['s'] ?? null;
        $rawScore = $decoded['sc'] ?? null;

        if (
            ! is_int($expiresAt)
            || ! is_string($formKey)
            || $formKey === ''
            || ($rawTenant !== null && ! is_string($rawTenant) && ! is_int($rawTenant))
            || ! is_string($fingerprint)
            || $fingerprint === ''
            || ! is_array($rawScopes)
            || ! array_is_list($rawScopes)
        ) {
            throw new BotClearanceRequiredException('invalid');
        }

        if ($expiresAt <= CarbonImmutable::now()->getTimestamp()) {
            throw new BotClearanceRequiredException('expired', 'Bot detection clearance has expired.');
        }

        if ($expectedFormKey === '' || ! hash_equals($expectedFormKey, $formKey)) {
            throw new BotClearanceRequiredException('form_mismatch');
        }

        try {
            $normalizedExpectedTenant = TenantContext::normalize($expectedTenantId);
            $normalizedTokenTenant = TenantContext::normalize($rawTenant);
        } catch (InvalidTenantContextException $exception) {
            throw new BotClearanceRequiredException('tenant_mismatch', previous: $exception);
        }

        if ($normalizedExpectedTenant !== null || $normalizedTokenTenant !== null) {
            if (
                $normalizedExpectedTenant === null
                || $normalizedTokenTenant === null
                || ! hash_equals($normalizedExpectedTenant, $normalizedTokenTenant)
            ) {
                throw new BotClearanceRequiredException('tenant_mismatch');
            }
        }

        if ($expectedContextFingerprint === '' || ! hash_equals($expectedContextFingerprint, $fingerprint)) {
            throw new BotClearanceRequiredException('context_mismatch');
        }

        $scopes = [];
        foreach ($rawScopes as $scope) {
            if (! is_string($scope) || $scope === '') {
                throw new BotClearanceRequiredException('invalid');
            }

            $scopes[] = $scope;
        }

        if (! in_array($endpoint, $scopes, true)) {
            throw new BotClearanceRequiredException('scope_mismatch');
        }

        $score = null;
        if (is_int($rawScore) || is_float($rawScore)) {
            $floatScore = (float) $rawScore;
            if (is_finite($floatScore)) {
                $score = $floatScore;
            }
        }

        return [
            'scopes' => $scopes,
            'score' => $score,
            'expiresAt' => $expiresAt,
        ];
    }
}
