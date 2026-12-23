<?php

declare(strict_types=1);

namespace Eidos\Forms\Resume;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Drivers\Draft\DraftPayload;
use Eidos\Forms\Drivers\Draft\DraftRecord;
use Eidos\Forms\Events\GuestResumeConsumed;
use Eidos\Forms\Events\GuestResumeLinkIssued;
use Eidos\Forms\Events\GuestResumeRevoked;
use Eidos\Forms\Exceptions\GuestResumeDriverException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Notifications\Models\FormNotificationLog;
use Eidos\Forms\Notifications\SuppressionList;
use Eidos\Forms\Resume\Mail\ResumeLinkMail;
use Eidos\Forms\Resume\Models\FormGuestResume;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class GuestResumeService
{
    public const OWNER_PREFIX = 'guest_resume:';

    public const SESSION_KEY_PREFIX = 'form-builder.resume.';

    public const MAX_RETURN_URL_LENGTH = 2048;

    public const MAX_TIMEZONE_LENGTH = 64;

    public const DEFAULT_MESSAGE = 'If you can continue this form by email, we have sent a link to your address.';

    public const DEFAULT_RESEND_MESSAGE = 'If matching saved progress exists, we have sent a fresh resume link.';

    private readonly Container $container;

    private readonly ConfigRepository $config;

    public function __construct(
        private readonly DraftManager $drafts,
        private readonly SuppressionList $suppressions,
        ?ConfigRepository $config = null,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
        $this->config = $config ?? $this->container->make(ConfigRepository::class);
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email), 'UTF-8');
    }

    /**
     * Compute the blind-indexed HMAC-SHA256 matching E01 `form_submissions.guest_email_hash`.
     */
    public static function hashEmail(string $email): string
    {
        $key = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);

        return hash_hmac('sha256', 'type:guest_email:'.self::normalizeEmail($email), $key);
    }

    /**
     * Mask an email address for anti-enumeration display (`a•••@e•••.com`).
     */
    public static function maskEmail(string $email): string
    {
        $normalized = self::normalizeEmail($email);
        if (! str_contains($normalized, '@')) {
            return '•••';
        }

        [$local, $domain] = explode('@', $normalized, 2);
        if ($local === '' || $domain === '') {
            return '•••';
        }

        $maskedLocal = mb_substr($local, 0, 1, 'UTF-8').'•••';
        $lastDot = strrpos($domain, '.');
        if ($lastDot === false || $lastDot === 0) {
            $maskedDomain = mb_substr($domain, 0, 1, 'UTF-8').'•••';
        } else {
            $tld = substr($domain, $lastDot);
            $maskedDomain = mb_substr($domain, 0, 1, 'UTF-8').'•••'.$tld;
        }

        return $maskedLocal.'@'.$maskedDomain;
    }

    public static function ownerKey(string $resumeId): string
    {
        return self::OWNER_PREFIX.$resumeId;
    }

    public static function sessionKey(string $formKey): string
    {
        return self::SESSION_KEY_PREFIX.$formKey;
    }

    /**
     * Strictly validate a relative return URL to prevent open redirects and header/CRLF injection.
     */
    public static function isValidReturnUrl(string $url): bool
    {
        if ($url === '' || strlen($url) > self::MAX_RETURN_URL_LENGTH) {
            return false;
        }

        if (! str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return false;
        }

        if (str_contains($url, '\\') || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return false;
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        return ! isset($parts['scheme'])
            && ! isset($parts['host'])
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ! isset($parts['port']);
    }

    public static function assertValidReturnUrl(string $url): string
    {
        if (! self::isValidReturnUrl($url)) {
            throw new InvalidArgumentException('Return URL must be a relative path starting with a single slash, without backslashes or control characters.');
        }

        return $url;
    }

    /**
     * Validate an optional IANA timezone identifier against PHP's timezone database.
     */
    public static function validateTimezone(?string $timezone): ?string
    {
        if ($timezone === null) {
            return null;
        }

        $trimmed = trim($timezone);
        if ($trimmed === '') {
            return null;
        }

        if (strlen($trimmed) > self::MAX_TIMEZONE_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            throw new InvalidArgumentException('Invalid client timezone identifier.');
        }

        if (! in_array($trimmed, DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException("Unknown IANA timezone identifier [{$trimmed}].");
        }

        return $trimmed;
    }

    /**
     * Reject device-bound or non-persistent draft drivers for guest resume.
     *
     * @throws GuestResumeDriverException
     */
    public static function assertSupportedDraftDriver(string $driver): void
    {
        $normalized = strtolower(trim($driver));
        if ($normalized === '' || $normalized === 'session' || $normalized === 'null') {
            throw GuestResumeDriverException::unsupportedDriver($normalized === '' ? 'unknown' : $normalized);
        }
    }

    /**
     * @throws GuestResumeDriverException
     */
    public function assertFormSupported(AbstractForm $form): string
    {
        $driver = $form->getConfig()->getDraftDriver();
        self::assertSupportedDraftDriver($driver);

        return $driver;
    }

    /**
     * Save or update a guest draft, rotate its selector/verifier token, and conditionally queue `ResumeLinkMail`.
     *
     * Callers MUST return a byte-identical 202 body using `message`, `maskedEmail`, and `expiresAt`
     * regardless of `mailQueued`, `suppressed`, or `rateLimited`.
     *
     * @param  array<string, mixed>  $values
     * @return array{
     *     message: string,
     *     maskedEmail: string,
     *     expiresAt: string,
     *     resume: FormGuestResume|null,
     *     mailQueued: bool,
     *     suppressed: bool,
     *     rateLimited: bool,
     *     plainUrl: string|null,
     * }
     *
     * @throws GuestResumeDriverException
     * @throws InvalidArgumentException
     */
    public function issue(
        AbstractForm $form,
        string $email,
        array $values = [],
        ?string $returnUrl = null,
        ?string $lastActiveStep = null,
        ?string $clientTimezone = null,
        bool $reminderConsent = false,
        ?string $configuredReturnUrl = null,
        ?int $ttlDays = null,
        ?string $boundResumeId = null,
        int|string|null $tenantId = null,
        ?Request $request = null,
    ): array {
        $driverName = $this->assertFormSupported($form);
        $normalizedTenant = TenantContext::normalize($tenantId);
        $formKey = $form->id();
        $now = CarbonImmutable::now('UTC');

        $existing = null;
        if ($boundResumeId !== null && $boundResumeId !== '') {
            $candidateQuery = FormGuestResume::query()
                ->withoutTenantScope()
                ->where('id', $boundResumeId)
                ->where('form_key', $formKey);

            if ($normalizedTenant === null) {
                $candidateQuery->whereNull('tenant_id');
            } else {
                $candidateQuery->where('tenant_id', $normalizedTenant);
            }

            $candidate = $candidateQuery->first();

            if ($candidate instanceof FormGuestResume && $candidate->isActive($now)) {
                $existing = $candidate;
            }
        }

        // Re-saves on a bound session always send to the stored address rather than replacing it.
        $effectiveEmail = $existing !== null
            ? self::normalizeEmail($existing->email)
            : $this->assertValidEmail($email);
        $emailHash = $existing !== null ? $existing->email_hash : self::hashEmail($effectiveEmail);

        $configuredReturnUrl ??= $form->getConfig()->getGuestResumeConfig()?->returnUrl;
        $effectiveReturnUrl = ($configuredReturnUrl !== null && trim($configuredReturnUrl) !== '')
            ? self::assertValidReturnUrl(trim($configuredReturnUrl))
            : self::assertValidReturnUrl($returnUrl ?? $existing->return_url ?? '/');

        $validatedTimezone = self::validateTimezone($clientTimezone) ?? $existing?->client_timezone;

        $draftTtlDays = max(1, $form->getConfig()->getDraftTtlDays());
        $configTtlDays = $this->readPositiveIntConfig('form-builder.guest_resume.ttl_days', 30);
        $effectiveTtlDays = min($draftTtlDays, $ttlDays !== null ? max(1, $ttlDays) : $configTtlDays);
        $expiresAt = $now->addDays($effectiveTtlDays);

        $suppressed = $this->suppressions->isHashSuppressed(
            emailHash: SuppressionList::hashEmail($effectiveEmail),
            category: FormNotificationLog::CATEGORY_TRANSACTIONAL,
            formKey: $formKey,
            tenantId: $normalizedTenant,
        );

        $rateLimited = ! $suppressed && ! $this->acquireEmailSendSlot($normalizedTenant, $formKey, $emailHash);
        $shouldSendMail = ! $suppressed && ! $rateLimited;

        // Avoid persisting unbounded new draft/resume rows when suppressed or already rate-limited.
        if ($existing === null && ! $shouldSendMail) {
            return [
                'message' => self::DEFAULT_MESSAGE,
                'maskedEmail' => self::maskEmail($effectiveEmail),
                'expiresAt' => $expiresAt->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z'),
                'resume' => null,
                'mailQueued' => false,
                'suppressed' => $suppressed,
                'rateLimited' => $rateLimited,
                'plainUrl' => null,
            ];
        }

        $resumeId = $existing !== null ? $existing->id : (string) Str::ulid();
        $draftKey = new DraftKey(
            formKey: $formKey,
            ownerKey: self::ownerKey($resumeId),
            subjectId: null,
            tenantId: $normalizedTenant,
        );

        $cleanValues = $this->prepareDraftValues($form, $values);
        $encryptionContext = FieldEncryption::scopeContext($draftKey->scopeHash());
        $encryptedValues = FieldEncryption::encryptPayload($cleanValues, $form->getEncryptedPaths(), $encryptionContext);

        $driver = $this->resolveDraftDriver($driverName);
        $draftRecord = $driver->save($draftKey, new DraftPayload(
            payload: $encryptedValues,
            version: $form->version(),
            draftId: $existing?->draft_id,
            label: null,
            schemaHash: null,
            lastActiveStep: $lastActiveStep,
            expiresAt: $expiresAt,
        ));

        $token = $shouldSendMail ? ResumeToken::generate() : null;

        /** @var FormGuestResume $resume */
        $resume = DB::transaction(static function () use (
            $existing,
            $resumeId,
            $normalizedTenant,
            $formKey,
            $draftRecord,
            $effectiveEmail,
            $emailHash,
            $effectiveReturnUrl,
            $token,
            $reminderConsent,
            $validatedTimezone,
            $expiresAt,
            $now,
        ): FormGuestResume {
            $model = $existing ?? new FormGuestResume;
            if ($existing === null) {
                $model->id = $resumeId;
                $model->binding_version = 0;
                $model->sends_count = 0;
            }

            $model->tenant_id = $normalizedTenant;
            $model->form_key = $formKey;
            $model->draft_id = $draftRecord->id;
            $model->email = $effectiveEmail;
            $model->email_hash = $emailHash;
            $model->return_url = $effectiveReturnUrl;
            $model->client_timezone = $validatedTimezone;
            $model->expires_at = $expiresAt;

            if ($reminderConsent && $model->reminder_consent_at === null) {
                $model->reminder_consent_at = $now;
            }

            if ($token !== null) {
                $model->selector = $token->selector;
                $model->verifier_hash = $token->verifierHash;
                $model->token_issued_at = $now;
                $model->sends_count = $model->sends_count + 1;
                $model->last_sent_at = $now;
            }

            $model->save();

            return $model;
        });

        $plainUrl = null;
        if ($token !== null) {
            $plainUrl = $this->buildResumeUrl($formKey, $token->raw(), $request);
            $this->queueResumeMail(
                email: $effectiveEmail,
                formLabel: Str::headline($formKey),
                formKey: $formKey,
                resumeUrl: $plainUrl,
                expiresAt: $expiresAt,
                clientTimezone: $validatedTimezone,
            );

            Event::dispatch(new GuestResumeLinkIssued(
                resumeId: $resume->id,
                formKey: $formKey,
                sendsCount: $resume->sends_count,
                expiresAt: $expiresAt->toIso8601String(),
                tenantId: $normalizedTenant,
            ));
        }

        $showLinkOnScreen = $this->config->get('form-builder.guest_resume.show_link_on_screen', false) === true;

        return [
            'message' => self::DEFAULT_MESSAGE,
            'maskedEmail' => self::maskEmail($effectiveEmail),
            'expiresAt' => $expiresAt->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z'),
            'resume' => $resume,
            'mailQueued' => $shouldSendMail,
            'suppressed' => $suppressed,
            'rateLimited' => $rateLimited,
            'plainUrl' => $showLinkOnScreen ? $plainUrl : null,
        ];
    }

    /**
     * Re-issue tokens for all active resumes belonging to `(tenant, form_key, email_hash)`.
     */
    public function resend(
        AbstractForm $form,
        string $email,
        int|string|null $tenantId = null,
        ?Request $request = null,
    ): int {
        $this->assertFormSupported($form);
        $normalizedEmail = self::normalizeEmail($email);
        if ($normalizedEmail === '' || filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL) === false) {
            return 0;
        }

        $normalizedTenant = TenantContext::normalize($tenantId);
        $formKey = $form->id();
        $emailHash = self::hashEmail($normalizedEmail);
        $now = CarbonImmutable::now('UTC');

        if ($this->suppressions->isHashSuppressed(
            emailHash: SuppressionList::hashEmail($normalizedEmail),
            category: FormNotificationLog::CATEGORY_TRANSACTIONAL,
            formKey: $formKey,
            tenantId: $normalizedTenant,
        )) {
            return 0;
        }

        [$maxAttempts] = $this->parseSilentEmailLimit();

        $query = FormGuestResume::query()
            ->withoutTenantScope()
            ->where('form_key', $formKey)
            ->where('email_hash', $emailHash)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', $now->toDateTimeString())
            ->orderByDesc('updated_at');

        if ($normalizedTenant === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $normalizedTenant);
        }

        if ($maxAttempts > 0) {
            $query->limit($maxAttempts);
        }

        $resumes = $query->get();
        $queued = 0;

        foreach ($resumes as $resume) {
            if (! $this->acquireEmailSendSlot($normalizedTenant, $formKey, $emailHash)) {
                break;
            }

            $token = ResumeToken::generate();
            $resume->selector = $token->selector;
            $resume->verifier_hash = $token->verifierHash;
            $resume->token_issued_at = $now;
            $resume->sends_count = $resume->sends_count + 1;
            $resume->last_sent_at = $now;
            $resume->save();

            $plainUrl = $this->buildResumeUrl($formKey, $token->raw(), $request);
            $this->queueResumeMail(
                email: $normalizedEmail,
                formLabel: Str::headline($formKey),
                formKey: $formKey,
                resumeUrl: $plainUrl,
                expiresAt: $resume->expires_at,
                clientTimezone: $resume->client_timezone,
            );

            Event::dispatch(new GuestResumeLinkIssued(
                resumeId: $resume->id,
                formKey: $formKey,
                sendsCount: $resume->sends_count,
                expiresAt: $resume->expires_at->setTimezone('UTC')->toIso8601String(),
                tenantId: $normalizedTenant,
            ));

            $queued++;
        }

        return $queued;
    }

    /**
     * Strictly read-only verification for scanner-safe GET interstitials.
     */
    public function preview(string $formKey, string $rawToken, int|string|null $tenantId = null): ?FormGuestResume
    {
        $parsed = ResumeToken::parse($rawToken);
        if ($parsed === null) {
            return null;
        }

        $normalizedTenant = TenantContext::normalize($tenantId);
        $query = FormGuestResume::query()
            ->withoutTenantScope()
            ->where('form_key', $formKey)
            ->where('selector', $parsed['selector']);

        if ($normalizedTenant === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $normalizedTenant);
        }

        $resume = $query->first();
        if (! $resume instanceof FormGuestResume || ! $resume->isActive()) {
            return null;
        }

        if (! ResumeToken::verify($resume->verifier_hash, $parsed['verifier'])) {
            return null;
        }

        return $resume;
    }

    /**
     * Atomically verify and consume a magic resume token, increment `binding_version`, and bind session.
     */
    public function consume(
        string $formKey,
        string $rawToken,
        int|string|null $tenantId = null,
        ?Session $session = null,
    ): ?FormGuestResume {
        $parsed = ResumeToken::parse($rawToken);
        if ($parsed === null) {
            return null;
        }

        $normalizedTenant = TenantContext::normalize($tenantId);
        $now = CarbonImmutable::now('UTC');

        /** @var FormGuestResume|null $consumed */
        $consumed = DB::transaction(static function () use ($formKey, $parsed, $normalizedTenant, $now): ?FormGuestResume {
            $query = FormGuestResume::query()
                ->withoutTenantScope()
                ->where('form_key', $formKey)
                ->where('selector', $parsed['selector'])
                ->lockForUpdate();

            if ($normalizedTenant === null) {
                $query->whereNull('tenant_id');
            } else {
                $query->where('tenant_id', $normalizedTenant);
            }

            $resume = $query->first();
            if (! $resume instanceof FormGuestResume || ! $resume->isActive($now)) {
                return null;
            }

            if (! ResumeToken::verify($resume->verifier_hash, $parsed['verifier'])) {
                return null;
            }

            $resume->selector = null;
            $resume->verifier_hash = null;
            $resume->binding_version = $resume->binding_version + 1;
            $resume->last_resumed_at = $now;
            $resume->save();

            return $resume;
        });

        if ($consumed === null) {
            return null;
        }

        if ($session !== null) {
            $this->bindSession($session, $consumed);
        }

        Event::dispatch(new GuestResumeConsumed(
            resumeId: $consumed->id,
            formKey: $consumed->form_key,
            bindingVersion: $consumed->binding_version,
            tenantId: $consumed->tenant_id,
        ));

        return $consumed;
    }

    public function bindSession(Session $session, FormGuestResume $resume): void
    {
        $session->put(self::sessionKey($resume->form_key), [
            'id' => $resume->id,
            'binding_version' => $resume->binding_version,
        ]);
    }

    public function clearSession(Session $session, string $formKey): void
    {
        $session->forget(self::sessionKey($formKey));
    }

    /**
     * @return array{id: string, binding_version: int}|null
     */
    public function getBoundSession(string $formKey, Session $session): ?array
    {
        $raw = $session->get(self::sessionKey($formKey));
        if (! is_array($raw)) {
            return null;
        }

        $id = $raw['id'] ?? null;
        $version = $raw['binding_version'] ?? null;
        if (! is_string($id) || $id === '' || ! is_int($version)) {
            return null;
        }

        return [
            'id' => $id,
            'binding_version' => $version,
        ];
    }

    /**
     * @return array{resume: FormGuestResume, bindingVersion: int, superseded: bool}|null
     */
    public function resolveBoundResume(string $formKey, Session $session, int|string|null $tenantId = null): ?array
    {
        $binding = $this->getBoundSession($formKey, $session);
        if ($binding === null) {
            return null;
        }

        $normalizedTenant = TenantContext::normalize($tenantId);
        $query = FormGuestResume::query()
            ->withoutTenantScope()
            ->where('id', $binding['id'])
            ->where('form_key', $formKey);

        if ($normalizedTenant === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $normalizedTenant);
        }

        $resume = $query->first();
        if (! $resume instanceof FormGuestResume) {
            return null;
        }

        return [
            'resume' => $resume,
            'bindingVersion' => $binding['binding_version'],
            'superseded' => $binding['binding_version'] < $resume->binding_version,
        ];
    }

    public function isSessionSuperseded(string $formKey, Session $session, int|string|null $tenantId = null): bool
    {
        $resolved = $this->resolveBoundResume($formKey, $session, $tenantId);

        return $resolved !== null && $resolved['superseded'];
    }

    public function revoke(
        FormGuestResume $resume,
        string $reason = 'manual',
        bool $purgeDraft = false,
        ?string $draftDriver = null,
    ): FormGuestResume {
        if (! $resume->isRevoked()) {
            $resume->revoked_at = CarbonImmutable::now('UTC');
            $resume->selector = null;
            $resume->verifier_hash = null;
            $resume->save();
        }

        if ($purgeDraft) {
            $this->resolveDraftDriver($draftDriver)->deleteForOwner($resume->draftOwnerKey(), $resume->tenant_id);
        }

        Event::dispatch(new GuestResumeRevoked(
            resumeId: $resume->id,
            formKey: $resume->form_key,
            reason: $reason,
            tenantId: $resume->tenant_id,
        ));

        return $resume;
    }

    public function revokeForSession(
        string $formKey,
        Session $session,
        string $reason = 'submitted',
        bool $purgeDraft = true,
        ?string $draftDriver = null,
        int|string|null $tenantId = null,
    ): ?FormGuestResume {
        $resolved = $this->resolveBoundResume($formKey, $session, $tenantId);
        $this->clearSession($session, $formKey);

        if ($resolved === null) {
            return null;
        }

        return $this->revoke($resolved['resume'], $reason, $purgeDraft, $draftDriver);
    }

    public function hydrateBoundDraft(AbstractForm $form, FormGuestResume $resume): ?DraftRecord
    {
        $driver = $this->resolveDraftDriver($form->getConfig()->getDraftDriver());
        $key = new DraftKey(
            formKey: $resume->form_key,
            ownerKey: $resume->draftOwnerKey(),
            subjectId: null,
            tenantId: $resume->tenant_id,
        );

        $record = $driver->find($key, $resume->draft_id);
        if ($record === null) {
            $this->revoke($resume, 'draft_missing', purgeDraft: false);

            return null;
        }

        return $record;
    }

    /**
     * Pad request duration to `guest_resume.min_response_ms` to blunt timing-based email enumeration.
     */
    public function padResponseTime(int|float $startedAtNs, ?int $minResponseMs = null): void
    {
        $targetMs = $minResponseMs ?? $this->readNonNegativeIntConfig('form-builder.guest_resume.min_response_ms', 400);
        if ($targetMs <= 0) {
            return;
        }

        $elapsedNs = hrtime(true) - $startedAtNs;
        $targetNs = $targetMs * 1_000_000;
        if ($elapsedNs >= $targetNs) {
            return;
        }

        $remainingUs = (int) ceil(($targetNs - $elapsedNs) / 1000);
        if ($remainingUs > 0) {
            usleep($remainingUs);
        }
    }

    public function buildResumeUrl(string $formKey, string $rawToken, ?Request $request = null): string
    {
        if ($this->container->bound('router')) {
            $router = $this->container->make('router');
            if ($router->has('form-builder.resume.confirm')) {
                return URL::route('form-builder.resume.confirm', [
                    'formKey' => $formKey,
                    'token' => $rawToken,
                ]);
            }
        }

        $prefix = $this->config->get('form-builder.route_prefix', '_form-builder');
        $cleanPrefix = is_string($prefix) ? trim($prefix, '/') : '_form-builder';
        $relative = '/'.$cleanPrefix.'/'.rawurlencode($formKey).'/resume/'.rawurlencode($rawToken);

        if ($request !== null) {
            return rtrim($request->getSchemeAndHttpHost(), '/').$relative;
        }

        return URL::to($relative);
    }

    /**
     * Update the `last_activity_at` timestamp on a bound guest-resume draft row.
     */
    public function touchBoundDraftActivity(string $draftId, ?CarbonImmutable $at = null): void
    {
        $trimmedId = trim($draftId);
        if ($trimmedId === '') {
            return;
        }

        $table = $this->config->get('form-builder.drafts.table', 'form_drafts');
        $tableName = is_string($table) && trim($table) !== '' ? trim($table) : 'form_drafts';
        $timestamp = ($at ?? CarbonImmutable::now('UTC'))->setTimezone('UTC')->toDateTimeString();

        DB::table($tableName)
            ->where('id', $trimmedId)
            ->update(['last_activity_at' => $timestamp]);
    }

    private function assertValidEmail(string $email): string
    {
        $normalized = self::normalizeEmail($email);
        if ($normalized === '' || preg_match('/[\r\n\0]/', $normalized) === 1 || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('A valid email address is required.');
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function prepareDraftValues(AbstractForm $form, array $values): array
    {
        $withoutExcluded = PathResolver::forgetAtPaths($values, $form->getExcludedFromDraftPaths());
        $stripped = FieldEncryption::stripMarkers($withoutExcluded);
        if (! is_array($stripped)) {
            return [];
        }

        /** @var array<string, mixed> $clean */
        $clean = [];
        foreach ($stripped as $key => $value) {
            if (is_string($key)) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    private function resolveDraftDriver(?string $driverName): DraftDriverContract
    {
        $driver = $this->drafts->driver($driverName);
        if (! $driver instanceof DraftDriverContract) {
            throw GuestResumeDriverException::unsupportedDriver($driverName ?? 'default');
        }

        return $driver;
    }

    private function queueResumeMail(
        string $email,
        string $formLabel,
        string $formKey,
        string $resumeUrl,
        CarbonImmutable $expiresAt,
        ?string $clientTimezone,
    ): void {
        $configured = $this->config->get('form-builder.guest_resume.mailable', ResumeLinkMail::class);
        $mailableClass = is_string($configured) && trim($configured) !== '' ? trim($configured) : ResumeLinkMail::class;

        if (! class_exists($mailableClass) || ! is_a($mailableClass, Mailable::class, true)) {
            throw new InvalidArgumentException("Configured guest_resume.mailable [{$mailableClass}] must extend ".Mailable::class.'.');
        }

        if ($mailableClass === ResumeLinkMail::class) {
            $mailable = new ResumeLinkMail(
                formLabel: $formLabel,
                resumeUrl: $resumeUrl,
                expiresAt: $expiresAt,
                clientTimezone: $clientTimezone,
                formKey: $formKey,
            );
        } else {
            $made = $this->container->make($mailableClass, [
                'formLabel' => $formLabel,
                'resumeUrl' => $resumeUrl,
                'expiresAt' => $expiresAt,
                'clientTimezone' => $clientTimezone,
                'formKey' => $formKey,
            ]);
            if (! $made instanceof Mailable) {
                throw new InvalidArgumentException("Configured guest_resume.mailable [{$mailableClass}] must extend ".Mailable::class.'.');
            }
            $mailable = $made;
        }

        /** @var MailFactory $mailFactory */
        $mailFactory = $this->container->bound('mail.manager')
            ? $this->container->make('mail.manager')
            : $this->container->make(MailFactory::class);

        $mailFactory->mailer()->to($email)->queue($mailable);
    }

    /**
     * Atomically claim one email send slot within the rolling `silent_email_limit` window.
     *
     * Returns `true` when sending is permitted and `false` when the cap has been exceeded.
     */
    private function acquireEmailSendSlot(?string $tenantId, string $formKey, string $emailHash): bool
    {
        [$maxAttempts, $decayMinutes] = $this->parseSilentEmailLimit();
        if ($maxAttempts <= 0) {
            return true;
        }

        $cache = $this->resolveCache();
        if ($cache === null) {
            return true;
        }

        $key = $this->silentLimitCacheKey($tenantId, $formKey, $emailHash);
        $ttlSeconds = max(60, $decayMinutes * 60);

        foreach ([false, true] as $isRetry) {
            if ($cache->add($key, 1, $ttlSeconds)) {
                return true;
            }

            if ($isRetry) {
                break;
            }

            $next = $cache->increment($key);
            if (is_int($next)) {
                return $next <= $maxAttempts;
            }

            // Key may have expired between add() and increment(); retry add() once.
            if ($next !== false) {
                return false;
            }
        }

        return false;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function parseSilentEmailLimit(): array
    {
        $raw = $this->config->get('form-builder.guest_resume.silent_email_limit', '5,60');
        if (! is_string($raw) || ! str_contains($raw, ',')) {
            return [5, 60];
        }

        [$attempts, $minutes] = explode(',', $raw, 2);
        $maxAttempts = is_numeric(trim($attempts)) ? max(0, (int) trim($attempts)) : 5;
        $decayMinutes = is_numeric(trim($minutes)) ? max(1, (int) trim($minutes)) : 60;

        return [$maxAttempts, $decayMinutes];
    }

    private function silentLimitCacheKey(?string $tenantId, string $formKey, string $emailHash): string
    {
        return 'fb:guest_resume:email:'.ScopeHash::make($tenantId, $formKey, 'resume_mail', $emailHash);
    }

    private function resolveCache(): ?CacheRepository
    {
        if (! $this->container->bound('cache.store')) {
            return null;
        }

        return $this->container->make('cache.store');
    }

    private function readPositiveIntConfig(string $key, int $default): int
    {
        $value = $this->config->get($key, $default);

        return is_int($value) && $value >= 1
            ? $value
            : (is_numeric($value) && (int) $value >= 1 ? (int) $value : $default);
    }

    private function readNonNegativeIntConfig(string $key, int $default): int
    {
        $value = $this->config->get($key, $default);

        return is_int($value) && $value >= 0
            ? $value
            : (is_numeric($value) && (int) $value >= 0 ? (int) $value : $default);
    }
}
