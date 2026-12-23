<?php

declare(strict_types=1);

namespace Eidos\Forms\Verification;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Events\FieldVerificationFailed;
use Eidos\Forms\Events\FieldVerificationLocked;
use Eidos\Forms\Events\FieldVerificationSent;
use Eidos\Forms\Events\FieldVerified;
use Eidos\Forms\Events\VerificationSendThrottled;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Verification\Models\FormVerification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use JsonException;
use RuntimeException;

final class VerificationService
{
    private bool $faking = false;

    /**
     * @var array<string, string>
     */
    private array $fakeCodes = [];

    /**
     * @var list<array{field: string, channel: string, targetHint: string}>
     */
    private array $fakeSent = [];

    public function __construct(
        private readonly VerificationManager $manager,
        private readonly ?ConfigRepository $config = null,
    ) {}

    public function fake(): self
    {
        $this->faking = true;
        $this->fakeCodes = [];
        $this->fakeSent = [];

        return $this;
    }

    public function isFaking(): bool
    {
        return $this->faking;
    }

    public function codeFor(string $fieldPath): ?string
    {
        return $this->fakeCodes[$fieldPath] ?? null;
    }

    public function assertSent(string $fieldPath, ?string $channel = null): void
    {
        foreach ($this->fakeSent as $entry) {
            if ($entry['field'] === $fieldPath && ($channel === null || $entry['channel'] === $channel)) {
                return;
            }
        }

        $channelDesc = $channel !== null ? " via channel [{$channel}]" : '';

        throw new RuntimeException("Expected a verification code to be sent for field [{$fieldPath}]{$channelDesc}.");
    }

    public function blindIndex(string $channel, string $normalizedTarget): string
    {
        $key = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);

        return hash_hmac('sha256', $channel.':'.$normalizedTarget, $key);
    }

    public function hashCode(string $code): string
    {
        $key = KeyDerivation::deriveKey(KeyDerivation::INFO_OTP_HMAC);

        return hash_hmac('sha256', $code, $key);
    }

    public function hashIp(?string $ip): ?string
    {
        if ($ip === null || trim($ip) === '') {
            return null;
        }

        $key = KeyDerivation::deriveKey(KeyDerivation::INFO_IP_HASH);

        return substr(hash_hmac('sha256', trim($ip), $key), 0, 32);
    }

    public function hashSession(?string $sessionId): ?string
    {
        if ($sessionId === null || trim($sessionId) === '') {
            return null;
        }

        $key = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);

        return hash_hmac('sha256', 'session:'.trim($sessionId), $key);
    }

    public function contextFingerprint(string $idempotencyKey): string
    {
        return hash('sha256', $idempotencyKey);
    }

    /**
     * Validate a target value and send (or resend) an OTP verification code.
     *
     * @return array{
     *     status: 'verified',
     *     verificationToken: string,
     *     verifiedAt: string,
     *     skipped: true,
     * }|array{
     *     verificationId: string,
     *     status: 'sent',
     *     channel: string,
     *     targetHint: string,
     *     codeLength: int,
     *     expiresAt: string,
     *     resendAvailableAt: string,
     *     sendsRemaining: int,
     * }
     *
     * @throws FormBuilderException
     */
    public function send(
        string $formKey,
        int|string|null $tenantId,
        FieldContract $field,
        string $fieldPath,
        string $rawValue,
        string $idempotencyKey,
        FieldVerificationConfig $fieldConfig,
        ?string $sessionId = null,
        ?string $ip = null,
        ?Authenticatable $user = null,
        ?string $host = null,
    ): array {
        $normalizedTenant = TenantContext::normalize($tenantId);
        $channelDriver = $this->manager->channel($fieldConfig->channel);
        $normalized = $channelDriver->normalize($rawValue, $field);

        $validationError = $channelDriver->validateTarget($normalized, $field);
        if ($validationError !== null) {
            $reason = str_contains(strtolower($validationError), 'country')
                ? 'country_not_allowed'
                : 'target_invalid';

            throw new FormBuilderException(
                message: $validationError,
                errorCode: FormErrorCode::ValidationFailed->value,
                statusCode: 422,
                details: ['reason' => $reason],
            );
        }

        $targetHash = $this->blindIndex($channelDriver->name(), $normalized);
        $targetHint = $channelDriver->mask($normalized);
        $contextFingerprint = $this->contextFingerprint($idempotencyKey);
        $sessionHash = $this->hashSession($sessionId);
        $ipHash = $this->hashIp($ip);
        $now = CarbonImmutable::now('UTC');

        $codeLength = $fieldConfig->codeLength ?? $this->readIntConfig('form-builder.verification.code_length', 6);
        $ttlMinutes = $fieldConfig->ttlMinutes ?? $this->readIntConfig('form-builder.verification.ttl_minutes', 10);
        $maxAttempts = $fieldConfig->maxAttempts ?? $this->readIntConfig('form-builder.verification.max_attempts', 5);
        $maxSends = $fieldConfig->maxSends ?? $this->readIntConfig('form-builder.verification.max_sends', 5);
        $cooldowns = $fieldConfig->cooldowns ?? $this->readCooldowns();

        if ($fieldConfig->skipWhen !== null && ($fieldConfig->skipWhen)($user, $normalized) === true) {
            $row = new FormVerification;
            $row->fill([
                'tenant_id' => $normalizedTenant,
                'form_key' => $formKey,
                'field_path' => $fieldPath,
                'channel' => $channelDriver->name(),
                'target_hash' => $targetHash,
                'target_hint' => $targetHint,
                'code_hash' => $this->hashCode(''),
                'attempts' => 0,
                'max_attempts' => $maxAttempts,
                'send_count' => 0,
                'last_sent_at' => $now,
                'expires_at' => $now->addMinutes($ttlMinutes),
                'verified_at' => $now,
                'context_fingerprint' => $contextFingerprint,
                'session_hash' => $sessionHash,
                'ip_hash' => $ipHash,
            ]);
            $row->save();

            return [
                'status' => 'verified',
                'verificationToken' => $this->issueToken($row, $contextFingerprint),
                'verifiedAt' => $now->toIso8601String(),
                'skipped' => true,
            ];
        }

        // Cross-tenant anti-SMS-pumping limits + per-form global brake.
        $this->enforceAbuseLimits($formKey, $tenantId, $normalizedTenant, $fieldPath, $channelDriver->name(), $targetHash, $ipHash);

        $code = $this->generateCode($codeLength);
        $codeHash = $this->hashCode($code);
        $expiresAt = $now->addMinutes($ttlMinutes);

        /** @var array{row?: FormVerification, error?: FormBuilderException, throttledScope?: string} $sendOutcome */
        $sendOutcome = DB::transaction(function () use (
            $normalizedTenant,
            $formKey,
            $fieldPath,
            $channelDriver,
            $targetHash,
            $targetHint,
            $codeHash,
            $maxAttempts,
            $maxSends,
            $cooldowns,
            $contextFingerprint,
            $sessionHash,
            $ipHash,
            $now,
            $expiresAt,
        ): array {
            $existing = FormVerification::query()
                ->where('form_key', $formKey)
                ->where('field_path', $fieldPath)
                ->where('channel', $channelDriver->name())
                ->where('target_hash', $targetHash)
                ->where('context_fingerprint', $contextFingerprint)
                ->whereNull('verified_at')
                ->forTenant($normalizedTenant)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if ($existing->send_count >= $maxSends) {
                    return [
                        'throttledScope' => 'max_sends',
                        'error' => new FormBuilderException(
                            message: 'Maximum verification code sends reached.',
                            errorCode: FormErrorCode::RateLimited->value,
                            statusCode: 429,
                            details: ['reason' => 'max_sends'],
                        ),
                    ];
                }

                $cooldownSeconds = $this->cooldownForSendCount($existing->send_count, $cooldowns);
                $resendAvailableAt = $existing->last_sent_at->addSeconds($cooldownSeconds);
                if ($cooldownSeconds > 0 && $resendAvailableAt->isAfter($now)) {
                    $retryAfter = max(1, (int) $now->diffInSeconds($resendAvailableAt, true));

                    return [
                        'throttledScope' => 'cooldown',
                        'error' => new FormBuilderException(
                            message: 'Please wait before requesting another verification code.',
                            errorCode: FormErrorCode::RateLimited->value,
                            statusCode: 429,
                            details: [
                                'reason' => 'cooldown',
                                'retryAfter' => $retryAfter,
                                'resendAvailableAt' => $resendAvailableAt->toIso8601String(),
                            ],
                        ),
                    ];
                }

                $existing->code_hash = $codeHash;
                $existing->attempts = 0;
                $existing->max_attempts = $maxAttempts;
                $existing->send_count++;
                $existing->last_sent_at = $now;
                $existing->expires_at = $expiresAt;
                $existing->session_hash = $sessionHash;
                $existing->ip_hash = $ipHash;
                $existing->save();

                return ['row' => $existing];
            }

            $created = new FormVerification;
            $created->fill([
                'tenant_id' => $normalizedTenant,
                'form_key' => $formKey,
                'field_path' => $fieldPath,
                'channel' => $channelDriver->name(),
                'target_hash' => $targetHash,
                'target_hint' => $targetHint,
                'code_hash' => $codeHash,
                'attempts' => 0,
                'max_attempts' => $maxAttempts,
                'send_count' => 1,
                'last_sent_at' => $now,
                'expires_at' => $expiresAt,
                'context_fingerprint' => $contextFingerprint,
                'session_hash' => $sessionHash,
                'ip_hash' => $ipHash,
            ]);
            $created->save();

            return ['row' => $created];
        });

        if (isset($sendOutcome['error'])) {
            Event::dispatch(new VerificationSendThrottled(
                formKey: $formKey,
                tenantId: $tenantId,
                scope: $sendOutcome['throttledScope'] ?? 'cooldown',
                field: $fieldPath,
                channel: $channelDriver->name(),
            ));

            throw $sendOutcome['error'];
        }

        if (! isset($sendOutcome['row'])) {
            throw new RuntimeException('Unexpected verification send transaction outcome.');
        }

        $row = $sendOutcome['row'];

        $this->hitAbuseLimiters($formKey, $normalizedTenant, $targetHash, $ipHash);

        if ($this->faking) {
            $this->fakeCodes[$fieldPath] = $code;
            $this->fakeSent[] = [
                'field' => $fieldPath,
                'channel' => $channelDriver->name(),
                'targetHint' => $targetHint,
            ];
        }

        $configuredQueue = $this->config?->get('form-builder.verification.queue');
        $queue = is_string($configuredQueue) && $configuredQueue !== '' ? $configuredQueue : null;

        $channelDriver->send(new VerificationMessage(
            channel: $channelDriver->name(),
            target: $normalized,
            targetHint: $targetHint,
            code: $code,
            formKey: $formKey,
            fieldPath: $fieldPath,
            ttlMinutes: $ttlMinutes,
            idempotencyKey: $row->id.':'.$row->send_count,
            tenantId: $tenantId,
            host: $host,
            queue: $queue,
        ));

        Event::dispatch(new FieldVerificationSent(
            formKey: $formKey,
            tenantId: $tenantId,
            field: $fieldPath,
            channel: $channelDriver->name(),
            targetHint: $targetHint,
            sendCount: $row->send_count,
        ));

        $nextCooldown = $this->cooldownForSendCount($row->send_count, $cooldowns);

        return [
            'verificationId' => $row->id,
            'status' => 'sent',
            'channel' => $channelDriver->name(),
            'targetHint' => $targetHint,
            'codeLength' => $codeLength,
            'expiresAt' => $expiresAt->toIso8601String(),
            'resendAvailableAt' => $now->addSeconds($nextCooldown)->toIso8601String(),
            'sendsRemaining' => max(0, $maxSends - $row->send_count),
        ];
    }

    /**
     * Confirm an OTP code using constant-time HMAC verification and atomic CAS attempt counting.
     *
     * @param  (callable(FormVerification): bool)|null  $alreadySubmittedResolver
     * @return array{
     *     status: 'verified',
     *     verificationToken: string,
     *     verifiedAt: string,
     *     alreadySubmitted?: bool,
     * }
     *
     * @throws FormBuilderException
     */
    public function confirm(
        string $verificationId,
        string $formKey,
        int|string|null $tenantId,
        string $fieldPath,
        string $code,
        string $idempotencyKey,
        ?string $sessionId = null,
        ?callable $alreadySubmittedResolver = null,
    ): array {
        $normalizedTenant = TenantContext::normalize($tenantId);
        $contextFingerprint = $this->contextFingerprint($idempotencyKey);
        $sessionHash = $this->hashSession($sessionId);
        $now = CarbonImmutable::now('UTC');
        $expectedCodeHash = $this->hashCode($code);

        /** @var array{row?: FormVerification, error?: FormBuilderException} $outcome */
        $outcome = DB::transaction(static function () use (
            $verificationId,
            $formKey,
            $tenantId,
            $normalizedTenant,
            $fieldPath,
            $contextFingerprint,
            $sessionHash,
            $now,
            $expectedCodeHash,
        ): array {
            $row = FormVerification::query()
                ->where('id', $verificationId)
                ->where('form_key', $formKey)
                ->where('field_path', $fieldPath)
                ->forTenant($normalizedTenant)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return [
                    'error' => new FormBuilderException(
                        message: 'Verification record not found.',
                        errorCode: FormErrorCode::RecordNotFound->value,
                        statusCode: 404,
                    ),
                ];
            }

            $fingerprintMatches = hash_equals($row->context_fingerprint, $contextFingerprint);
            $sessionMatches = $sessionHash !== null
                && $row->session_hash !== null
                && hash_equals($row->session_hash, $sessionHash);

            if (! $fingerprintMatches && ! $sessionMatches) {
                return [
                    'error' => new FormBuilderException(
                        message: 'Verification record not found.',
                        errorCode: FormErrorCode::RecordNotFound->value,
                        statusCode: 404,
                    ),
                ];
            }

            if ($row->verified_at !== null) {
                return ['row' => $row];
            }

            if ($row->expires_at->lessThanOrEqualTo($now)) {
                return [
                    'error' => new FormBuilderException(
                        message: 'This verification code has expired. Please request a new code.',
                        errorCode: FormErrorCode::VerificationExpired->value,
                        statusCode: 422,
                    ),
                ];
            }

            if ($row->attempts >= $row->max_attempts) {
                return [
                    'error' => new FormBuilderException(
                        message: 'Maximum verification attempts exceeded. Please request a new code.',
                        errorCode: FormErrorCode::VerificationInvalid->value,
                        statusCode: 423,
                        details: ['reason' => 'attempts_exhausted'],
                    ),
                ];
            }

            if (! hash_equals($row->code_hash, $expectedCodeHash)) {
                // Atomic CAS attempt increment MUST commit (never throw inside the transaction).
                $affected = FormVerification::query()
                    ->where('id', $row->id)
                    ->whereNull('verified_at')
                    ->where('attempts', '<', $row->max_attempts)
                    ->increment('attempts');

                if ($affected === 0) {
                    return [
                        'error' => new FormBuilderException(
                            message: 'Maximum verification attempts exceeded. Please request a new code.',
                            errorCode: FormErrorCode::VerificationInvalid->value,
                            statusCode: 423,
                            details: ['reason' => 'attempts_exhausted'],
                        ),
                    ];
                }

                $newAttempts = $row->attempts + 1;
                $attemptsRemaining = max(0, $row->max_attempts - $newAttempts);

                Event::dispatch(new FieldVerificationFailed(
                    formKey: $formKey,
                    tenantId: $tenantId,
                    field: $fieldPath,
                    channel: $row->channel,
                    verificationId: $row->id,
                    attemptsRemaining: $attemptsRemaining,
                ));

                if ($attemptsRemaining === 0) {
                    Event::dispatch(new FieldVerificationLocked(
                        formKey: $formKey,
                        tenantId: $tenantId,
                        field: $fieldPath,
                        channel: $row->channel,
                        verificationId: $row->id,
                    ));
                }

                return [
                    'error' => new FormBuilderException(
                        message: 'The verification code is incorrect.',
                        errorCode: FormErrorCode::VerificationInvalid->value,
                        statusCode: 422,
                        details: [
                            'reason' => 'code_incorrect',
                            'attemptsRemaining' => $attemptsRemaining,
                        ],
                    ),
                ];
            }

            $updated = FormVerification::query()
                ->where('id', $row->id)
                ->whereNull('verified_at')
                ->where('attempts', '<', $row->max_attempts)
                ->update(['verified_at' => $now->toDateTimeString()]);

            if ($updated === 0) {
                $row->refresh();
                if ($row->verified_at !== null) {
                    return ['row' => $row];
                }

                return [
                    'error' => new FormBuilderException(
                        message: 'Maximum verification attempts exceeded. Please request a new code.',
                        errorCode: FormErrorCode::VerificationInvalid->value,
                        statusCode: 423,
                        details: ['reason' => 'attempts_exhausted'],
                    ),
                ];
            }

            $row->verified_at = $now;

            Event::dispatch(new FieldVerified(
                formKey: $formKey,
                tenantId: $tenantId,
                field: $fieldPath,
                channel: $row->channel,
                verificationId: $row->id,
            ));

            return ['row' => $row];
        });

        if (isset($outcome['error'])) {
            throw $outcome['error'];
        }

        if (! isset($outcome['row'])) {
            throw new RuntimeException('Unexpected verification confirm transaction outcome.');
        }

        $row = $outcome['row'];
        $verifiedAt = $row->verified_at ?? $now;

        $response = [
            'status' => 'verified',
            'verificationToken' => $this->issueToken($row, $contextFingerprint),
            'verifiedAt' => $verifiedAt->toIso8601String(),
        ];

        if ($alreadySubmittedResolver !== null) {
            $response['alreadySubmitted'] = $alreadySubmittedResolver($row);
        }

        return $response;
    }

    /**
     * Validate a verification token and atomically consume the row once for a submission.
     *
     * @throws FormBuilderException
     */
    public function consumeForSubmission(
        string $token,
        string $formKey,
        int|string|null $tenantId,
        string $templatePath,
        FieldContract $field,
        string $channel,
        string $submittedValue,
        string $idempotencyKey,
        ?string $sessionId = null,
        ?string $submissionId = null,
    ): FormVerification {
        $claims = $this->decryptToken($token);
        if ($claims === null) {
            throw $this->verificationRequiredException();
        }

        $normalizedTenant = TenantContext::normalize($tenantId);
        $now = CarbonImmutable::now('UTC');

        if (($claims['v'] ?? null) !== 1) {
            throw $this->verificationRequiredException();
        }

        if (($claims['f'] ?? null) !== $formKey) {
            throw $this->verificationRequiredException();
        }

        if (($claims['t'] ?? null) !== $normalizedTenant) {
            throw $this->verificationRequiredException();
        }

        if (($claims['p'] ?? null) !== $templatePath) {
            throw $this->verificationRequiredException();
        }

        $exp = $claims['exp'] ?? null;
        if (! is_int($exp) || $exp <= $now->getTimestamp()) {
            throw $this->verificationRequiredException();
        }

        $id = $claims['id'] ?? null;
        $claimTargetHash = $claims['h'] ?? null;
        $claimContext = $claims['c'] ?? null;

        if (! is_string($id) || $id === '' || ! is_string($claimTargetHash) || ! is_string($claimContext)) {
            throw $this->verificationRequiredException();
        }

        $channelDriver = $this->manager->channel($channel);
        $normalized = $channelDriver->normalize($submittedValue, $field);
        $expectedTargetHash = $this->blindIndex($channelDriver->name(), $normalized);

        if (! hash_equals($expectedTargetHash, $claimTargetHash)) {
            throw $this->verificationRequiredException();
        }

        $contextFingerprint = $this->contextFingerprint($idempotencyKey);
        $sessionHash = $this->hashSession($sessionId);

        /** @var FormVerification $consumed */
        $consumed = DB::transaction(function () use (
            $id,
            $normalizedTenant,
            $formKey,
            $templatePath,
            $expectedTargetHash,
            $contextFingerprint,
            $sessionHash,
            $claimContext,
            $submissionId,
            $now,
        ): FormVerification {
            $row = FormVerification::query()
                ->where('id', $id)
                ->where('form_key', $formKey)
                ->where('field_path', $templatePath)
                ->where('target_hash', $expectedTargetHash)
                ->whereNotNull('verified_at')
                ->forTenant($normalizedTenant)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                throw $this->verificationRequiredException();
            }

            $contextMatches = hash_equals($claimContext, $contextFingerprint)
                && hash_equals($row->context_fingerprint, $contextFingerprint);
            $sessionMatches = $sessionHash !== null
                && $row->session_hash !== null
                && hash_equals($row->session_hash, $sessionHash);

            if (! $contextMatches && ! $sessionMatches) {
                throw $this->verificationRequiredException();
            }

            $affected = FormVerification::query()
                ->where('id', $row->id)
                ->whereNotNull('verified_at')
                ->where(static function (Builder $nested) use ($submissionId): void {
                    $nested->whereNull('consumed_at');
                    if ($submissionId !== null && $submissionId !== '') {
                        $nested->orWhere('submission_id', $submissionId);
                    }
                })
                ->update([
                    'consumed_at' => $now->toDateTimeString(),
                    'submission_id' => $submissionId,
                ]);

            if ($affected === 0) {
                throw $this->verificationRequiredException();
            }

            $row->consumed_at = $now;
            $row->submission_id = $submissionId;

            return $row;
        });

        return $consumed;
    }

    /**
     * Check without consuming whether a submitted verification token is currently valid for a field value.
     */
    public function isTokenValidForField(
        string $token,
        string $formKey,
        int|string|null $tenantId,
        string $templatePath,
        FieldContract $field,
        string $channel,
        string $submittedValue,
        ?string $idempotencyKey = null,
        ?string $sessionId = null,
    ): bool {
        $claims = $this->decryptToken($token);
        if ($claims === null) {
            return false;
        }

        $normalizedTenant = TenantContext::normalize($tenantId);
        $now = CarbonImmutable::now('UTC');

        if (
            ($claims['v'] ?? null) !== 1
            || ($claims['f'] ?? null) !== $formKey
            || ($claims['t'] ?? null) !== $normalizedTenant
            || ($claims['p'] ?? null) !== $templatePath
        ) {
            return false;
        }

        $exp = $claims['exp'] ?? null;
        if (! is_int($exp) || $exp <= $now->getTimestamp()) {
            return false;
        }

        $id = $claims['id'] ?? null;
        $claimTargetHash = $claims['h'] ?? null;
        $claimContext = $claims['c'] ?? null;

        if (! is_string($id) || $id === '' || ! is_string($claimTargetHash) || ! is_string($claimContext)) {
            return false;
        }

        $channelDriver = $this->manager->channel($channel);
        $normalized = $channelDriver->normalize($submittedValue, $field);
        $expectedTargetHash = $this->blindIndex($channelDriver->name(), $normalized);

        if (! hash_equals($expectedTargetHash, $claimTargetHash)) {
            return false;
        }

        $row = FormVerification::query()
            ->where('id', $id)
            ->where('form_key', $formKey)
            ->where('field_path', $templatePath)
            ->where('target_hash', $expectedTargetHash)
            ->whereNotNull('verified_at')
            ->whereNull('consumed_at')
            ->forTenant($normalizedTenant)
            ->first();

        if ($row === null) {
            return false;
        }

        $contextFingerprint = ($idempotencyKey !== null && $idempotencyKey !== '')
            ? $this->contextFingerprint($idempotencyKey)
            : null;
        $sessionHash = $this->hashSession($sessionId);

        $contextMatches = $contextFingerprint !== null
            && hash_equals($claimContext, $contextFingerprint)
            && hash_equals($row->context_fingerprint, $contextFingerprint);
        $sessionMatches = $sessionHash !== null
            && $row->session_hash !== null
            && hash_equals($row->session_hash, $sessionHash);

        return $contextMatches || $sessionMatches;
    }

    /**
     * Find a recently verified, unconsumed verification matching the same session and value.
     *
     * @return array{value: string, token: string}|null
     */
    public function findPreverified(
        string $formKey,
        int|string|null $tenantId,
        string $templatePath,
        FieldContract $field,
        string $channel,
        string $value,
        string $sessionId,
        string $idempotencyKey,
    ): ?array {
        $sessionHash = $this->hashSession($sessionId);
        if ($sessionHash === null) {
            return null;
        }

        $channelDriver = $this->manager->channel($channel);
        $normalized = $channelDriver->normalize($value, $field);
        $targetHash = $this->blindIndex($channelDriver->name(), $normalized);
        $reuseMinutes = $this->readIntConfig('form-builder.verification.reuse_window_minutes', 30);
        $cutoff = CarbonImmutable::now('UTC')->subMinutes($reuseMinutes);

        $row = FormVerification::query()
            ->where('form_key', $formKey)
            ->where('field_path', $templatePath)
            ->where('channel', $channelDriver->name())
            ->where('target_hash', $targetHash)
            ->where('session_hash', $sessionHash)
            ->whereNotNull('verified_at')
            ->whereNull('consumed_at')
            ->where('verified_at', '>=', $cutoff->toDateTimeString())
            ->forTenant($tenantId)
            ->orderByDesc('verified_at')
            ->first();

        if ($row === null) {
            return null;
        }

        return [
            'value' => $value,
            'token' => $this->issueToken($row, $this->contextFingerprint($idempotencyKey)),
        ];
    }

    public function issueToken(FormVerification $row, string $contextFingerprint): string
    {
        $reuseMinutes = $this->readIntConfig('form-builder.verification.reuse_window_minutes', 30);
        $payload = [
            'v' => 1,
            'id' => $row->id,
            'f' => $row->form_key,
            't' => TenantContext::normalize($row->tenant_id),
            'p' => $row->field_path,
            'h' => $row->target_hash,
            'c' => $contextFingerprint,
            'exp' => CarbonImmutable::now('UTC')->addMinutes($reuseMinutes)->getTimestamp(),
        ];

        return Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decryptToken(string $token): ?array
    {
        if (trim($token) === '') {
            return null;
        }

        try {
            $decoded = json_decode(Crypt::decryptString($token), true, 16, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function enforceAbuseLimits(
        string $formKey,
        int|string|null $tenantId,
        ?string $normalizedTenant,
        string $fieldPath,
        string $channel,
        string $targetHash,
        ?string $ipHash,
    ): void {
        $perTarget = $this->readIntConfig('form-builder.verification.limits.per_target_per_day', 10);
        if (RateLimiter::tooManyAttempts('fb-verify-target:'.$targetHash, $perTarget)) {
            $this->throwThrottled($formKey, $tenantId, $fieldPath, $channel, 'target', 'fb-verify-target:'.$targetHash);
        }

        if ($ipHash !== null) {
            $perIp = $this->readIntConfig('form-builder.verification.limits.per_ip_per_hour', 20);
            if (RateLimiter::tooManyAttempts('fb-verify-ip:'.$ipHash, $perIp)) {
                $this->throwThrottled($formKey, $tenantId, $fieldPath, $channel, 'ip', 'fb-verify-ip:'.$ipHash);
            }
        }

        $formKeyLimiter = 'fb-verify-form:'.ScopeHash::make($normalizedTenant, $formKey, 'verify-form', 'form');
        $perForm = $this->readIntConfig('form-builder.verification.limits.per_form_per_minute', 60);
        if (RateLimiter::tooManyAttempts($formKeyLimiter, $perForm)) {
            $this->throwThrottled($formKey, $tenantId, $fieldPath, $channel, 'form', $formKeyLimiter);
        }
    }

    private function hitAbuseLimiters(
        string $formKey,
        ?string $normalizedTenant,
        string $targetHash,
        ?string $ipHash,
    ): void {
        RateLimiter::hit('fb-verify-target:'.$targetHash, 86400);

        if ($ipHash !== null) {
            RateLimiter::hit('fb-verify-ip:'.$ipHash, 3600);
        }

        $formKeyLimiter = 'fb-verify-form:'.ScopeHash::make($normalizedTenant, $formKey, 'verify-form', 'form');
        RateLimiter::hit($formKeyLimiter, 60);
    }

    /**
     * @throws FormBuilderException
     */
    private function throwThrottled(
        string $formKey,
        int|string|null $tenantId,
        string $fieldPath,
        string $channel,
        string $scope,
        string $limiterKey,
    ): never {
        Event::dispatch(new VerificationSendThrottled(
            formKey: $formKey,
            tenantId: $tenantId,
            scope: $scope,
            field: $fieldPath,
            channel: $channel,
        ));

        throw new FormBuilderException(
            message: 'Too many verification code requests. Please try again later.',
            errorCode: FormErrorCode::RateLimited->value,
            statusCode: 429,
            details: [
                'reason' => 'rate_limited',
                'retryAfter' => max(1, RateLimiter::availableIn($limiterKey)),
            ],
        );
    }

    private function verificationRequiredException(): FormBuilderException
    {
        return new FormBuilderException(
            message: 'Please verify this field before submitting.',
            errorCode: FormErrorCode::VerificationRequired->value,
            statusCode: 422,
        );
    }

    private function generateCode(int $length): string
    {
        $max = (10 ** $length) - 1;

        return str_pad((string) random_int(0, $max), $length, '0', STR_PAD_LEFT);
    }

    /**
     * @param  list<int>  $cooldowns
     */
    private function cooldownForSendCount(int $sendCount, array $cooldowns): int
    {
        if ($cooldowns === []) {
            return 0;
        }

        $index = max(0, min($sendCount - 1, count($cooldowns) - 1));

        return $cooldowns[$index];
    }

    /**
     * @return list<int>
     */
    private function readCooldowns(): array
    {
        $raw = $this->config?->get('form-builder.verification.cooldowns', [30, 60, 120, 300]);
        if (! is_array($raw)) {
            return [30, 60, 120, 300];
        }

        $cooldowns = [];
        foreach ($raw as $seconds) {
            if (is_int($seconds) && $seconds >= 0) {
                $cooldowns[] = $seconds;
            }
        }

        return $cooldowns !== [] ? $cooldowns : [30, 60, 120, 300];
    }

    private function readIntConfig(string $key, int $default): int
    {
        $value = $this->config?->get($key, $default) ?? $default;

        return is_int($value) && $value >= 1 ? $value : $default;
    }
}
