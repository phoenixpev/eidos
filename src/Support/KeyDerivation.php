<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Eidos\Forms\Exceptions\MissingBlindIndexKeyException;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

final class KeyDerivation
{
    public const INFO_BLIND_INDEX = 'fb-blind-index-v1';

    public const INFO_OTP_HMAC = 'fb-otp-hmac-v1';

    public const INFO_IP_HASH = 'fb-ip-hash-v1';

    public const INFO_SIGNING_CHAIN = 'fb-signing-chain-v1';

    public const INFO_UNDO_CANCEL_IDEM = 'fb-undo-cancel-idem-v1';

    private const DEV_FALLBACK_INFO = 'fb-dev-fallback';

    private const KEY_LENGTH_BYTES = 32;

    private const MIN_KEY_LENGTH_BYTES = 16;

    /**
     * Derive a 32-byte raw domain-separated key via HKDF-SHA256.
     *
     * @throws MissingBlindIndexKeyException
     */
    public static function deriveKey(
        string $info,
        ?string $masterKey = null,
        ?string $environment = null,
        bool $allowAppKeyFallback = false,
        ?Container $container = null,
    ): string {
        if ($info === '') {
            throw new InvalidArgumentException('HKDF info string must not be empty.');
        }

        $resolvedContainer = $container ?? IlluminateContainer::getInstance();
        $env = strtolower(trim($environment ?? DevToolsGate::currentEnvironment($resolvedContainer)));
        if ($masterKey !== null) {
            $rawMaster = trim($masterKey);
        } else {
            $rawMaster = trim(self::readStringConfig('form-builder.security.blind_index_key', $resolvedContainer));
            if ($rawMaster === '') {
                $rawMaster = trim(self::readStringConfig('form-builder.privacy.blind_index.key', $resolvedContainer));
            }
        }

        if ($rawMaster !== '') {
            $ikm = self::decodeKey($rawMaster);
            if (strlen($ikm) < self::MIN_KEY_LENGTH_BYTES) {
                throw new MissingBlindIndexKeyException('Configured FORM_BUILDER_BLIND_INDEX_KEY must be at least 16 bytes.');
            }
        } elseif (! $allowAppKeyFallback && ! in_array($env, DevToolsGate::DEFAULT_ENVIRONMENTS, true)) {
            throw new MissingBlindIndexKeyException;
        } else {
            $rawAppKey = trim(self::readStringConfig('app.key', $resolvedContainer));
            if ($rawAppKey === '') {
                throw new MissingBlindIndexKeyException('Neither FORM_BUILDER_BLIND_INDEX_KEY nor APP_KEY is configured for key derivation.');
            }

            $ikm = hash_hkdf('sha256', self::decodeKey($rawAppKey), self::KEY_LENGTH_BYTES, self::DEV_FALLBACK_INFO);
        }

        return hash_hkdf('sha256', $ikm, self::KEY_LENGTH_BYTES, $info);
    }

    private static function decodeKey(string $rawKey): string
    {
        if (! str_starts_with($rawKey, 'base64:')) {
            return $rawKey;
        }

        $decoded = base64_decode(substr($rawKey, 7), true);
        if ($decoded === false || $decoded === '') {
            throw new MissingBlindIndexKeyException('Invalid base64-encoded key configured for key derivation.');
        }

        return $decoded;
    }

    private static function readStringConfig(string $key, ?Container $container = null): string
    {
        $resolved = $container ?? IlluminateContainer::getInstance();
        if (! $resolved->bound('config')) {
            return '';
        }

        $value = $resolved->make('config')->get($key);

        return is_string($value) ? $value : '';
    }
}
