<?php

declare(strict_types=1);

namespace Eidos\Forms\Signing;

use Carbon\CarbonImmutable;
use Eidos\Forms\Models\FormSigningEnvelope;
use Eidos\Forms\Models\FormSigningEvent;
use Eidos\Forms\Models\FormSigningSigner;
use Eidos\Forms\Support\KeyDerivation;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;

/**
 * Append-only HKDF-HMAC-SHA256 hash-chained signing audit ledger.
 *
 * Every append acquires `SELECT ... FOR UPDATE` on `form_signing_envelopes` inside
 * a database transaction so concurrent signers never fork the chain.
 */
final class SigningAuditLog
{
    /** @var list<string> */
    private const array FORBIDDEN_META_KEYS = [
        'email',
        'name',
        'reason',
        'decline_reason',
        'void_reason',
        'token',
        'raw_token',
        'selector',
        'verifier',
        'verifier_hash',
        'signing_url',
        'ip',
        'password',
        'secret',
    ];

    private readonly Container $container;

    public function __construct(
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    /**
     * Append a hash-chained event inside a transaction locked on the envelope row.
     *
     * @param  array<string, mixed>  $meta
     */
    public function append(
        FormSigningEnvelope $envelope,
        string $type,
        ?FormSigningSigner $signer = null,
        ?string $actorLabel = null,
        ?string $ip = null,
        ?string $userAgent = null,
        array $meta = [],
    ): FormSigningEvent {
        $envelopeId = $envelope->id;
        $storedIp = $this->normalizeIpForStorage($ip);
        $safeUserAgent = $userAgent !== null && trim($userAgent) !== ''
            ? mb_substr(trim($userAgent), 0, 512, 'UTF-8')
            : null;
        $safeActorLabel = $actorLabel !== null && trim($actorLabel) !== ''
            ? mb_substr(trim($actorLabel), 0, 255, 'UTF-8')
            : null;
        $safeMeta = self::sanitizeMeta($meta);

        /** @var FormSigningEvent $created */
        $created = DB::transaction(function () use (
            $envelopeId,
            $signer,
            $type,
            $safeActorLabel,
            $storedIp,
            $safeUserAgent,
            $safeMeta,
        ): FormSigningEvent {
            // Serialize concurrent chain appends on the parent envelope row.
            $lockedEnvelope = FormSigningEnvelope::query()
                ->withoutTenantScope()
                ->whereKey($envelopeId)
                ->lockForUpdate()
                ->firstOrFail();

            $previous = FormSigningEvent::query()
                ->withoutTenantScope()
                ->where('envelope_id', $lockedEnvelope->id)
                ->orderByDesc('id')
                ->first();

            $prevHash = $previous instanceof FormSigningEvent ? $previous->hash : null;
            $timestamp = CarbonImmutable::now('UTC')->setMicroseconds(0);

            $payload = [
                'tenant_id' => $lockedEnvelope->tenant_id,
                'envelope_id' => $lockedEnvelope->id,
                'signer_id' => $signer?->id,
                'type' => $type,
                'actor_label' => $safeActorLabel,
                'ip' => $storedIp,
                'user_agent' => $safeUserAgent,
                'meta' => $safeMeta,
                'prev_hash' => $prevHash,
                'created_at' => $timestamp->format('Y-m-d\TH:i:s\Z'),
            ];

            $hash = $this->computeEventHash($prevHash, $payload);

            $event = new FormSigningEvent;
            $event->fill([
                'tenant_id' => $lockedEnvelope->tenant_id,
                'envelope_id' => $lockedEnvelope->id,
                'signer_id' => $signer?->id,
                'type' => $type,
                'actor_label' => $safeActorLabel,
                'ip' => $storedIp,
                'user_agent' => $safeUserAgent,
                'meta' => $safeMeta,
                'prev_hash' => $prevHash,
                'hash' => $hash,
            ]);
            $event->setCreatedAt($timestamp);
            $event->setUpdatedAt($timestamp);
            $event->save();

            return $event;
        });

        return $created;
    }

    /**
     * Recompute and verify the entire HKDF-HMAC-SHA256 audit chain for an envelope.
     *
     * @return array{valid: bool, eventCount: int, brokenEventId: int|null, reason: string|null}
     */
    public function verify(FormSigningEnvelope|string $envelope): array
    {
        $envelopeId = $envelope instanceof FormSigningEnvelope ? $envelope->id : trim($envelope);
        if ($envelopeId === '') {
            return [
                'valid' => false,
                'eventCount' => 0,
                'brokenEventId' => null,
                'reason' => 'empty_envelope_id',
            ];
        }

        $events = FormSigningEvent::query()
            ->withoutTenantScope()
            ->where('envelope_id', $envelopeId)
            ->orderBy('id')
            ->get();

        $expectedPrevHash = null;
        $count = 0;

        foreach ($events as $event) {
            $count++;

            if ($event->prev_hash !== $expectedPrevHash) {
                return [
                    'valid' => false,
                    'eventCount' => $count,
                    'brokenEventId' => $event->id,
                    'reason' => 'prev_hash_mismatch',
                ];
            }

            try {
                $rawIp = $event->getAttribute('ip');
                $ip = is_string($rawIp) ? $rawIp : null;
            } catch (DecryptException) {
                return [
                    'valid' => false,
                    'eventCount' => $count,
                    'brokenEventId' => $event->id,
                    'reason' => 'ip_decrypt_failed',
                ];
            }

            $createdAt = $event->created_at?->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z') ?? '';
            $meta = is_array($event->meta) ? $event->meta : null;

            $payload = [
                'tenant_id' => $event->tenant_id,
                'envelope_id' => $event->envelope_id,
                'signer_id' => $event->signer_id,
                'type' => $event->type,
                'actor_label' => $event->actor_label,
                'ip' => $ip,
                'user_agent' => $event->user_agent,
                'meta' => $meta,
                'prev_hash' => $event->prev_hash,
                'created_at' => $createdAt,
            ];

            $expectedHash = $this->computeEventHash($event->prev_hash, $payload);
            if (! hash_equals($expectedHash, strtolower($event->hash))) {
                return [
                    'valid' => false,
                    'eventCount' => $count,
                    'brokenEventId' => $event->id,
                    'reason' => 'hash_mismatch',
                ];
            }

            $expectedPrevHash = $event->hash;
        }

        return [
            'valid' => true,
            'eventCount' => $count,
            'brokenEventId' => null,
            'reason' => null,
        ];
    }

    /**
     * Compute the frozen content hash binding submission answers, schema hash, and unsigned document digest.
     *
     * @param  array<string, mixed>  $nonSignerPayload
     */
    public static function computeContentHash(
        array $nonSignerPayload,
        string $schemaHash,
        ?string $frozenDocumentSha256 = null,
    ): string {
        $canonical = self::canonicalJson($nonSignerPayload);

        return hash('sha256', $canonical.$schemaHash.($frozenDocumentSha256 ?? ''));
    }

    /**
     * Produce canonical JSON with recursively sorted associative array keys.
     *
     * @param  array<mixed, mixed>  $data
     */
    public static function canonicalJson(array $data): string
    {
        $normalized = self::normalizeForCanonicalJson($data);

        return json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Normalize an IP address according to `form-builder.signing.record_ip` (`encrypted` | `hash` | `none`).
     */
    public function normalizeIpForStorage(?string $ip): ?string
    {
        if ($ip === null || trim($ip) === '') {
            return null;
        }

        $trimmed = trim($ip);
        $mode = $this->recordIpMode();

        return match ($mode) {
            'none' => null,
            'hash' => hash_hmac('sha256', 'ip:'.$trimmed, KeyDerivation::deriveKey(KeyDerivation::INFO_IP_HASH)),
            default => $trimmed,
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function computeEventHash(?string $prevHash, array $payload): string
    {
        $key = KeyDerivation::deriveKey(KeyDerivation::INFO_SIGNING_CHAIN);
        $canonical = self::canonicalJson($payload);

        return hash_hmac('sha256', ($prevHash ?? '').$canonical, $key);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>|null
     */
    private static function sanitizeMeta(array $meta): ?array
    {
        if ($meta === []) {
            return null;
        }

        $cleaned = [];
        foreach ($meta as $key => $value) {
            $lower = strtolower(trim($key));
            if (in_array($lower, self::FORBIDDEN_META_KEYS, true)) {
                continue;
            }

            if (is_array($value)) {
                /** @var array<string, mixed> $nested */
                $nested = $value;
                $cleaned[$key] = self::sanitizeMeta($nested);
            } else {
                $cleaned[$key] = $value;
            }
        }

        return $cleaned === [] ? null : $cleaned;
    }

    private static function normalizeForCanonicalJson(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::normalizeForCanonicalJson($item), $value);
        }

        ksort($value);
        $sorted = [];
        foreach ($value as $k => $v) {
            $sorted[$k] = self::normalizeForCanonicalJson($v);
        }

        return $sorted;
    }

    private function recordIpMode(): string
    {
        if (! $this->container->bound('config')) {
            return 'encrypted';
        }

        /** @var ConfigRepository $config */
        $config = $this->container->make('config');
        $raw = $config->get('form-builder.signing.record_ip', 'encrypted');
        if ($raw === false) {
            return 'none';
        }
        if ($raw === true) {
            return 'encrypted';
        }
        $mode = is_string($raw) ? strtolower(trim($raw)) : 'encrypted';

        return in_array($mode, ['encrypted', 'hash', 'none'], true) ? $mode : 'encrypted';
    }
}
