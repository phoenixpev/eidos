<?php

declare(strict_types=1);

namespace Eidos\Forms\Access;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Eidos\Forms\Contracts\FormAccessGateContract;
use Eidos\Forms\Events\FormUnlocked;
use Eidos\Forms\Events\FormUnlockFailed;
use Eidos\Forms\Events\FormUnlockLockedOut;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\ScopeHash;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class PasswordAccessGate implements FormAccessGateContract
{
    public const GATE_KEY = 'password';

    private int $maxAttempts = 5;

    private int $decaySeconds = 900;

    private int $formWideThreshold = 200;

    private int $formWideDecaySeconds = 900;

    private int $rememberMinutes = 720;

    private ?string $lockedTitle = null;

    private ?string $lockedMessage = null;

    private string $unlockResponse = 'reload';

    public function __construct(
        private readonly string|Closure|null $hash,
    ) {}

    public function key(): string
    {
        return self::GATE_KEY;
    }

    public function lockout(int $maxAttempts, int $decaySeconds): self
    {
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('Lockout maxAttempts must be at least 1.');
        }

        if ($decaySeconds < 1) {
            throw new InvalidArgumentException('Lockout decaySeconds must be at least 1.');
        }

        $this->maxAttempts = $maxAttempts;
        $this->decaySeconds = $decaySeconds;

        return $this;
    }

    public function formWideThreshold(int $maxAttempts, int $decaySeconds): self
    {
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('Form-wide threshold maxAttempts must be at least 1.');
        }

        if ($decaySeconds < 1) {
            throw new InvalidArgumentException('Form-wide threshold decaySeconds must be at least 1.');
        }

        $this->formWideThreshold = $maxAttempts;
        $this->formWideDecaySeconds = $decaySeconds;

        return $this;
    }

    public function remember(int $minutes): self
    {
        if ($minutes < 1) {
            throw new InvalidArgumentException('Remember lifetime must be at least 1 minute.');
        }

        $this->rememberMinutes = $minutes;

        return $this;
    }

    public function lockedView(?string $title = null, ?string $message = null): self
    {
        $this->lockedTitle = $title;
        $this->lockedMessage = $message;

        return $this;
    }

    public function unlockResponse(string $mode): self
    {
        if (! in_array($mode, ['reload', 'schema'], true)) {
            throw new InvalidArgumentException('Password unlock response mode must be "reload" or "schema".');
        }

        $this->unlockResponse = $mode;

        return $this;
    }

    public function getMaxAttempts(): int
    {
        return $this->maxAttempts;
    }

    public function getDecaySeconds(): int
    {
        return $this->decaySeconds;
    }

    public function getFormWideThreshold(): int
    {
        return $this->formWideThreshold;
    }

    public function getFormWideDecaySeconds(): int
    {
        return $this->formWideDecaySeconds;
    }

    public function getRememberMinutes(): int
    {
        return $this->rememberMinutes;
    }

    public function getLockedTitle(): ?string
    {
        return $this->lockedTitle;
    }

    public function getLockedMessage(): ?string
    {
        return $this->lockedMessage;
    }

    public function getUnlockResponse(): string
    {
        return $this->unlockResponse;
    }

    public function isStaticHash(): bool
    {
        return is_string($this->hash);
    }

    public function hasValidHashFormat(): bool
    {
        if (! is_string($this->hash) || trim($this->hash) === '') {
            return false;
        }

        $info = Hash::info($this->hash);

        return $info['algo'] !== null && $info['algoName'] !== 'unknown';
    }

    public function resolve(FormAccessContext $context): FormAccessState
    {
        $storedHash = $this->resolveHash($context);
        if ($storedHash === null) {
            return FormAccessState::locked(self::GATE_KEY, 'password_not_configured');
        }

        $expectedFingerprint = self::fingerprint($storedHash);
        $now = CarbonImmutable::now('UTC')->getTimestamp();

        $session = $context->session();
        if ($session !== null) {
            $grant = $session->get(FormAccess::sessionGrantKey($context->formKey, self::GATE_KEY, $context->normalizedTenantId()));
            if ($this->isValidGrantArray($grant, $expectedFingerprint, $now)) {
                return FormAccessState::granted(self::GATE_KEY);
            }
        }

        $headlessGrant = $this->readHeadlessGrant($context);
        if ($headlessGrant !== null && $this->isValidGrantArray($headlessGrant, $expectedFingerprint, $now)) {
            return FormAccessState::granted(self::GATE_KEY);
        }

        $ipKey = $this->ipLimiterKey($context);
        if (RateLimiter::tooManyAttempts($ipKey, $this->maxAttempts)) {
            $availableIn = max(1, RateLimiter::availableIn($ipKey));

            return FormAccessState::locked(
                self::GATE_KEY,
                'locked_out',
                CarbonImmutable::now('UTC')->addSeconds($availableIn),
            );
        }

        return FormAccessState::locked(self::GATE_KEY, 'password_required');
    }

    public function requiresBotToken(FormAccessContext $context): bool
    {
        return RateLimiter::tooManyAttempts($this->formWideLimiterKey($context), $this->formWideThreshold);
    }

    /**
     * Attempt to unlock the form with a shared password.
     *
     * Checks per-IP lockout BEFORE invoking Hash::check(), escalates to bot token
     * verification beyond the form-wide threshold, regenerates the session on
     * success, and stores a hash-rotation-sensitive fingerprint grant.
     *
     * @throws FormBuilderException
     */
    public function attemptUnlock(FormAccessContext $context, string $password, bool $botTokenVerified = false): FormAccessState
    {
        $tenantId = $context->normalizedTenantId();
        $ipHash = $context->ipHash();
        $ipKey = $this->ipLimiterKey($context, $ipHash);
        $formWideKey = $this->formWideLimiterKey($context);

        // Lockout MUST be checked before Hash::check() to prevent bcrypt/argon CPU exhaustion.
        if (RateLimiter::tooManyAttempts($ipKey, $this->maxAttempts)) {
            $retryAfter = max(1, RateLimiter::availableIn($ipKey));
            $lockedUntil = CarbonImmutable::now('UTC')->addSeconds($retryAfter);

            Event::dispatch(new FormUnlockLockedOut(
                formKey: $context->formKey,
                tenantId: $context->tenantId,
                scope: 'ip',
                ipHash: $ipHash,
            ));

            throw new FormBuilderException(
                message: 'Too many unlock attempts. Please try again later.',
                errorCode: FormErrorCode::RateLimited->value,
                statusCode: 429,
                details: [
                    'reason' => 'locked_out',
                    'lockedUntil' => $lockedUntil->toIso8601String(),
                    'retryAfter' => $retryAfter,
                ],
            );
        }

        // Beyond form-wide threshold, escalate to mandatory E04 bot token verification instead of global lockout.
        if (RateLimiter::tooManyAttempts($formWideKey, $this->formWideThreshold) && ! $botTokenVerified) {
            Event::dispatch(new FormUnlockLockedOut(
                formKey: $context->formKey,
                tenantId: $context->tenantId,
                scope: 'form',
                ipHash: $ipHash,
            ));

            throw new FormBuilderException(
                message: 'Additional bot verification is required to unlock this form.',
                errorCode: FormErrorCode::BotCheckFailed->value,
                statusCode: 422,
                details: ['reason' => 'token_required'],
            );
        }

        $storedHash = $this->resolveHash($context);
        if ($storedHash === null) {
            throw new FormBuilderException(
                message: 'Access password is not configured for this form.',
                errorCode: FormErrorCode::AccessLocked->value,
                statusCode: 403,
                details: ['reason' => 'password_not_configured'],
            );
        }

        if (! Hash::check($password, $storedHash)) {
            RateLimiter::hit($ipKey, $this->decaySeconds);
            RateLimiter::hit($formWideKey, $this->formWideDecaySeconds);

            $attempts = RateLimiter::attempts($ipKey);
            $attemptsRemaining = max(0, $this->maxAttempts - $attempts);

            Event::dispatch(new FormUnlockFailed(
                formKey: $context->formKey,
                tenantId: $context->tenantId,
                attemptsRemaining: $attemptsRemaining,
                ipHash: $ipHash,
            ));

            if ($attemptsRemaining === 0) {
                Event::dispatch(new FormUnlockLockedOut(
                    formKey: $context->formKey,
                    tenantId: $context->tenantId,
                    scope: 'ip',
                    ipHash: $ipHash,
                ));
            }

            throw new FormBuilderException(
                message: 'The password is incorrect.',
                errorCode: FormErrorCode::AccessPasswordInvalid->value,
                statusCode: 403,
                details: ['attemptsRemaining' => $attemptsRemaining],
            );
        }

        RateLimiter::clear($ipKey);

        $session = $context->session();
        if ($session !== null) {
            $session->regenerate(true);
            $session->put(
                FormAccess::sessionGrantKey($context->formKey, self::GATE_KEY, $tenantId),
                [
                    'fp' => self::fingerprint($storedHash),
                    'exp' => CarbonImmutable::now('UTC')->addMinutes($this->rememberMinutes)->getTimestamp(),
                ],
            );
        }

        Event::dispatch(new FormUnlocked(
            formKey: $context->formKey,
            tenantId: $context->tenantId,
            gate: self::GATE_KEY,
            ipHash: $ipHash,
        ));

        return FormAccessState::granted(self::GATE_KEY);
    }

    public function issueHeadlessGrant(FormAccessContext $context): ?string
    {
        $storedHash = $this->resolveHash($context);
        if ($storedHash === null) {
            return null;
        }

        $payload = [
            'gate' => self::GATE_KEY,
            'fp' => self::fingerprint($storedHash),
            'formKey' => $context->formKey,
            'tenant' => $context->normalizedTenantId(),
            'exp' => CarbonImmutable::now('UTC')->addMinutes($this->rememberMinutes)->getTimestamp(),
        ];

        return Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    public function lockedDescriptor(FormAccessContext $context): array
    {
        $state = $this->resolve($context);

        return [
            'state' => $state->status->value,
            'gate' => self::GATE_KEY,
            'reason' => $state->reason,
            'title' => $this->lockedTitle,
            'message' => $this->lockedMessage,
            'lockedUntil' => $state->lockedUntil?->format(DateTimeInterface::ATOM),
            'requiresBotToken' => $this->requiresBotToken($context),
        ];
    }

    public static function fingerprint(string $storedHash): string
    {
        $appKey = self::readAppKey();

        return substr(hash_hmac('sha256', $storedHash, $appKey), 0, 16);
    }

    private function resolveHash(FormAccessContext $context): ?string
    {
        $resolved = $this->hash instanceof Closure
            ? ($this->hash)($context->tenantId, $context->form)
            : $this->hash;

        if (! is_string($resolved) || trim($resolved) === '') {
            return null;
        }

        return trim($resolved);
    }

    private function ipLimiterKey(FormAccessContext $context, ?string $ipHash = null): string
    {
        $segment = $ipHash ?? $context->ipHash() ?? 'no-ip';

        return 'fb-access:'.ScopeHash::make(
            $context->normalizedTenantId(),
            $context->formKey,
            'access-pw-ip',
            $segment,
        );
    }

    private function formWideLimiterKey(FormAccessContext $context): string
    {
        return 'fb-access-all:'.ScopeHash::make(
            $context->normalizedTenantId(),
            $context->formKey,
            'access-pw-all',
            'form',
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readHeadlessGrant(FormAccessContext $context): ?array
    {
        $rawHeader = $context->accessGrant();
        if ($rawHeader === null) {
            return null;
        }

        try {
            $decoded = json_decode(Crypt::decryptString($rawHeader), true, 16, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        if (($decoded['gate'] ?? null) !== self::GATE_KEY) {
            return null;
        }

        if (($decoded['formKey'] ?? null) !== $context->formKey) {
            return null;
        }

        if (($decoded['tenant'] ?? null) !== $context->normalizedTenantId()) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function isValidGrantArray(mixed $grant, string $expectedFingerprint, int $nowTimestamp): bool
    {
        if (! is_array($grant)) {
            return false;
        }

        $fp = $grant['fp'] ?? null;
        $exp = $grant['exp'] ?? null;

        if (! is_string($fp) || ! is_int($exp) || $exp <= $nowTimestamp) {
            return false;
        }

        return hash_equals($expectedFingerprint, $fp);
    }

    private static function readAppKey(): string
    {
        $container = IlluminateContainer::getInstance();
        $appKey = $container->bound('config')
            ? $container->make('config')->get('app.key')
            : null;

        if (! is_string($appKey) || trim($appKey) === '') {
            throw new RuntimeException('Application key is required to fingerprint form access password grants.');
        }

        return trim($appKey);
    }
}
