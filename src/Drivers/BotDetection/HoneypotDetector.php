<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\BotDetection;

use Carbon\CarbonImmutable;
use Eidos\Forms\BotDetection\BotClientDescriptor;
use Eidos\Forms\BotDetection\BotDetectionContext;
use Eidos\Forms\BotDetection\BotVerdict;
use Eidos\Forms\BotDetection\BotVerificationRequest;
use Eidos\Forms\Contracts\BotDetectorContract;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use JsonException;
use Throwable;

final class HoneypotDetector implements BotDetectorContract
{
    /** @var list<string> */
    private const DEFAULT_FIELD_NAMES = ['website', 'company_url', 'fax_number'];

    private const DEFAULT_MIN_SECONDS = 3;

    private const DEFAULT_MAX_NONCE_USES = 10;

    private const MAX_NONCE_LENGTH = 2048;

    private const MAX_POW_DIFFICULTY = 20;

    private const MAX_POW_PROOF_LENGTH = 16;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly string $name = 'honeypot',
        private readonly array $config = [],
        private readonly ?CacheRepository $cache = null,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function driver(): string
    {
        return 'honeypot';
    }

    public function isLocal(): bool
    {
        return true;
    }

    public function clientDescriptor(BotDetectionContext $context): BotClientDescriptor
    {
        $effective = $this->effectiveConfig($context);
        $fieldName = $this->resolveFieldName($context->formKey, $effective);
        $proofSettings = $this->resolveJsProof($effective);

        $noncePayload = [
            'f' => $context->formKey,
            't' => CarbonImmutable::now()->getTimestamp(),
            'r' => bin2hex(random_bytes(8)),
            'c' => $context->contextFingerprint ?? '',
        ];

        $nonce = Crypt::encryptString(json_encode($noncePayload, JSON_THROW_ON_ERROR));

        return new BotClientDescriptor($this->name, 'honeypot', [
            'fieldName' => $fieldName,
            'nonce' => $nonce,
            'jsProof' => $proofSettings,
        ]);
    }

    public function verify(BotVerificationRequest $request, BotDetectionContext $context): BotVerdict
    {
        $effective = $this->effectiveConfig($context);
        $rawNonce = $request->payload['nonce'] ?? null;

        if (! is_string($rawNonce) || $rawNonce === '' || strlen($rawNonce) > self::MAX_NONCE_LENGTH) {
            return BotVerdict::fail($this->name, 'honeypot', 'honeypot.nonce_invalid', hard: true);
        }

        $decoded = $this->decryptNonce($rawNonce);
        if ($decoded === null) {
            return BotVerdict::fail($this->name, 'honeypot', 'honeypot.nonce_invalid', hard: true);
        }

        if (
            ! hash_equals($context->formKey, $decoded['f'])
            || ! hash_equals($context->contextFingerprint ?? '', $decoded['c'])
        ) {
            return BotVerdict::fail($this->name, 'honeypot', 'honeypot.nonce_invalid', hard: true);
        }

        $maxNonceUses = $this->positiveInt($effective['max_nonce_uses'] ?? null, self::DEFAULT_MAX_NONCE_USES);
        $ttl = max(60, $context->contextTtlSeconds ?? 3600);
        if ($this->incrementNonceUses($rawNonce, $ttl) > $maxNonceUses) {
            return BotVerdict::fail($this->name, 'honeypot', 'honeypot.nonce_reused', hard: true);
        }

        if ($this->isDecoyFilled($request->payload['value'] ?? null)) {
            return BotVerdict::fail($this->name, 'honeypot', 'honeypot.filled', hard: true, score: 0.0);
        }

        $minSeconds = $this->nonNegativeInt($effective['min_fill_seconds'] ?? $effective['min_seconds'] ?? null, self::DEFAULT_MIN_SECONDS);
        $elapsed = CarbonImmutable::now()->getTimestamp() - $decoded['t'];
        if ($elapsed < 0 || $elapsed < $minSeconds) {
            $tooFast = $effective['too_fast'] ?? 'fail';
            if ($tooFast === 'challenge') {
                return BotVerdict::challenge($this->name, 'honeypot', 0.2, 'honeypot.too_fast');
            }

            return BotVerdict::fail($this->name, 'honeypot', 'honeypot.too_fast', hard: false, score: 0.0);
        }

        $rawMaxSeconds = $effective['max_age_seconds'] ?? $effective['max_seconds'] ?? null;
        if ($rawMaxSeconds !== null) {
            $maxSeconds = $this->positiveInt($rawMaxSeconds, 0);
            if ($maxSeconds > 0 && $elapsed > $maxSeconds) {
                return BotVerdict::fail($this->name, 'honeypot', 'honeypot.too_slow', hard: false, score: 0.0);
            }
        }

        $proofSettings = $this->resolveJsProof($effective);
        if ($proofSettings['enabled']) {
            $proof = $request->payload['proof'] ?? null;
            if (! $this->verifyProof($rawNonce, $proof, $proofSettings['difficulty'])) {
                return BotVerdict::fail($this->name, 'honeypot', 'honeypot.js_proof_invalid', hard: true, score: 0.0);
            }
        }

        return BotVerdict::pass($this->name, 'honeypot', score: 1.0);
    }

    /**
     * @param  array<string, mixed>  $effective
     */
    private function resolveFieldName(string $formKey, array $effective): string
    {
        $explicit = $effective['field_name'] ?? null;
        if (is_string($explicit) && trim($explicit) !== '') {
            return trim($explicit);
        }

        $rawNames = $effective['field_names'] ?? self::DEFAULT_FIELD_NAMES;
        $names = [];
        if (is_array($rawNames)) {
            foreach ($rawNames as $candidate) {
                if (is_string($candidate) && trim($candidate) !== '') {
                    $names[] = trim($candidate);
                }
            }
        }

        if ($names === []) {
            $names = self::DEFAULT_FIELD_NAMES;
        }

        $index = (crc32($formKey) & 0x7FFFFFFF) % count($names);

        return $names[$index];
    }

    /**
     * @param  array<string, mixed>  $effective
     * @return array{enabled: bool, difficulty: int}
     */
    private function resolveJsProof(array $effective): array
    {
        $raw = $effective['js_proof'] ?? [];
        $settings = is_array($raw) ? $raw : [];

        $enabled = array_key_exists('enabled', $settings) ? (bool) $settings['enabled'] : true;
        $difficulty = $this->nonNegativeInt($settings['difficulty'] ?? null, 0);

        return [
            'enabled' => $enabled,
            'difficulty' => min(self::MAX_POW_DIFFICULTY, $difficulty),
        ];
    }

    /**
     * @return array{f: string, t: int, r: string, c: string}|null
     */
    private function decryptNonce(string $nonce): ?array
    {
        try {
            $json = Crypt::decryptString($nonce);
        } catch (DecryptException) {
            return null;
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        $formKey = $decoded['f'] ?? null;
        $issuedAt = $decoded['t'] ?? null;
        $random = $decoded['r'] ?? null;
        $fingerprint = $decoded['c'] ?? null;

        if (! is_string($formKey) || ! is_int($issuedAt) || ! is_string($random) || ! is_string($fingerprint)) {
            return null;
        }

        return [
            'f' => $formKey,
            't' => $issuedAt,
            'r' => $random,
            'c' => $fingerprint,
        ];
    }

    private function incrementNonceUses(string $nonce, int $ttl): int
    {
        $cache = $this->cacheRepository();
        if ($cache === null) {
            return 1;
        }

        $key = 'fb:bot:hp:'.hash('sha256', $nonce);

        try {
            $cache->add($key, 0, $ttl);
            $incremented = $cache->increment($key);
            if (is_int($incremented)) {
                return $incremented;
            }

            $raw = $cache->get($key, 0);
            $next = (is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : 0)) + 1;
            $cache->put($key, $next, $ttl);

            return $next;
        } catch (Throwable) {
            return 1;
        }
    }

    private function isDecoyFilled(mixed $value): bool
    {
        if ($value === null || $value === false) {
            return false;
        }

        if (is_string($value)) {
            return trim($value) !== '';
        }

        if (is_array($value)) {
            return $value !== [];
        }

        return true;
    }

    private function verifyProof(string $nonce, mixed $proof, int $difficulty): bool
    {
        if (! is_string($proof) || $proof === '') {
            return false;
        }

        if ($difficulty === 0) {
            return hash_equals($nonce, $proof);
        }

        if (strlen($proof) > self::MAX_POW_PROOF_LENGTH || ! ctype_digit($proof)) {
            return false;
        }

        $digest = hash('sha256', $nonce.':'.$proof, true);

        return $this->hasLeadingZeroBits($digest, $difficulty);
    }

    private function hasLeadingZeroBits(string $binaryHash, int $bits): bool
    {
        $fullBytes = intdiv($bits, 8);
        $remainder = $bits % 8;

        for ($i = 0; $i < $fullBytes; $i++) {
            if (ord($binaryHash[$i]) !== 0) {
                return false;
            }
        }

        if ($remainder > 0) {
            $mask = (0xFF << (8 - $remainder)) & 0xFF;
            if ((ord($binaryHash[$fullBytes]) & $mask) !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function effectiveConfig(BotDetectionContext $context): array
    {
        return [...$this->config, ...$context->detectorConfig];
    }

    private function cacheRepository(): ?CacheRepository
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $container = IlluminateContainer::getInstance();
        if (! $container->bound('cache')) {
            return null;
        }

        try {
            return $container->make('cache')->store();
        } catch (Throwable) {
            return null;
        }
    }

    private function nonNegativeInt(mixed $value, int $default): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }

        if (is_numeric($value) && (int) $value >= 0) {
            return (int) $value;
        }

        return $default;
    }

    private function positiveInt(mixed $value, int $default): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        return $default;
    }
}
