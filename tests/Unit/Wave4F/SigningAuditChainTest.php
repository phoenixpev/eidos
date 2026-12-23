<?php

declare(strict_types=1);

use Eidos\Forms\Exceptions\MissingBlindIndexKeyException;
use Eidos\Forms\Models\FormSigningEnvelope;
use Eidos\Forms\Signing\SigningAuditLog;
use Eidos\Forms\Support\KeyDerivation;

it('derives a domain-separated 32-byte HKDF key for fb-signing-chain-v1 and guards production config', function (): void {
    expect(KeyDerivation::INFO_SIGNING_CHAIN)->toBe('fb-signing-chain-v1');

    $master = 'base64:'.base64_encode(str_repeat('s', 32));
    $signingKey = KeyDerivation::deriveKey(KeyDerivation::INFO_SIGNING_CHAIN, masterKey: $master, environment: 'production');
    $signingKeyRepeat = KeyDerivation::deriveKey(KeyDerivation::INFO_SIGNING_CHAIN, masterKey: $master, environment: 'production');
    $blindKey = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX, masterKey: $master, environment: 'production');
    $otpKey = KeyDerivation::deriveKey(KeyDerivation::INFO_OTP_HMAC, masterKey: $master, environment: 'production');
    $ipKey = KeyDerivation::deriveKey(KeyDerivation::INFO_IP_HASH, masterKey: $master, environment: 'production');

    expect(strlen($signingKey))->toBe(32)
        ->and($signingKey)->toBe($signingKeyRepeat)
        ->and($signingKey)->not->toBe($blindKey)
        ->and($signingKey)->not->toBe($otpKey)
        ->and($signingKey)->not->toBe($ipKey);

    expect(static fn () => KeyDerivation::deriveKey('', masterKey: $master, environment: 'testing'))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => KeyDerivation::deriveKey(KeyDerivation::INFO_SIGNING_CHAIN, masterKey: 'too-short', environment: 'testing'))
        ->toThrow(MissingBlindIndexKeyException::class);

    config()->set('form-builder.security.blind_index_key', '');
    config()->set('form-builder.privacy.blind_index.key', '');
    expect(static fn () => KeyDerivation::deriveKey(KeyDerivation::INFO_SIGNING_CHAIN, masterKey: null, environment: 'production'))
        ->toThrow(MissingBlindIndexKeyException::class);
});

it('canonicalizes JSON recursively while preserving list ordering and computes sensitive content hashes', function (): void {
    $a = SigningAuditLog::canonicalJson([
        'z' => ['b' => 2, 'a' => 1],
        'a' => [3, 1, 2],
    ]);
    $b = SigningAuditLog::canonicalJson([
        'a' => [3, 1, 2],
        'z' => ['a' => 1, 'b' => 2],
    ]);

    expect($a)->toBe($b)
        ->and($a)->toBe('{"a":[3,1,2],"z":{"a":1,"b":2}}');

    $h1 = SigningAuditLog::computeContentHash(['b' => '2', 'a' => '1'], str_repeat('a', 64), str_repeat('b', 64));
    $h2 = SigningAuditLog::computeContentHash(['a' => '1', 'b' => '2'], str_repeat('a', 64), str_repeat('b', 64));
    $h3 = SigningAuditLog::computeContentHash(['a' => '1', 'b' => '2'], str_repeat('a', 64), str_repeat('c', 64));

    expect($h1)->toBe($h2)
        ->and($h1)->not->toBe($h3)
        ->and(strlen($h1))->toBe(64);
});

it('normalizes signer IPs per record_ip mode and caps closed envelope keys at 128 chars', function (): void {
    $auditLog = new SigningAuditLog;

    config()->set('form-builder.signing.record_ip', 'none');
    expect($auditLog->normalizeIpForStorage('203.0.113.10'))->toBeNull();

    config()->set('form-builder.signing.record_ip', 'encrypted');
    expect($auditLog->normalizeIpForStorage('203.0.113.10'))->toBe('203.0.113.10')
        ->and($auditLog->normalizeIpForStorage('   '))->toBeNull();

    config()->set('form-builder.signing.record_ip', 'hash');
    $hashed = $auditLog->normalizeIpForStorage('203.0.113.10');
    expect($hashed)->toBeString()->toHaveLength(64)->not->toBe('203.0.113.10')
        ->and($hashed)->toBe($auditLog->normalizeIpForStorage('203.0.113.10'));

    $id = '01J00000000000000000000001';
    $shortClosed = FormSigningEnvelope::buildClosedKey('nda', $id);
    expect($shortClosed)->toBe('nda:closed:'.$id)
        ->and(FormSigningEnvelope::stripClosedSuffix($shortClosed))->toBe('nda')
        ->and(FormSigningEnvelope::buildClosedKey($shortClosed, 'OTHER'))->toBe($shortClosed);

    $overlongClosed = FormSigningEnvelope::buildClosedKey(str_repeat('x', 160), $id);
    expect(strlen($overlongClosed))->toBe(FormSigningEnvelope::MAX_ENVELOPE_KEY_LENGTH)
        ->and($overlongClosed)->toEndWith(':closed:'.$id);
});
