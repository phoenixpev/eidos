<?php

declare(strict_types=1);

namespace Eidos\Forms\Access;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Access\Models\FormInvitation;
use Eidos\Forms\Access\Notifications\FormInvitationNotification;
use Eidos\Forms\Events\FormInvitationCreated;
use Eidos\Forms\Events\FormInvitationOpened;
use Eidos\Forms\Events\FormInvitationRedeemed;
use Eidos\Forms\Events\FormInvitationRevoked;
use Eidos\Forms\Events\FormInvitationSent;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class InvitationManager
{
    /**
     * @param  array<string, mixed>  $defaultRouteParams
     */
    public function __construct(
        private readonly ?ConfigRepository $config = null,
        private readonly ?string $formKey = null,
        private readonly int|string|null $tenantId = null,
        private readonly ?string $defaultLandingRoute = null,
        private readonly array $defaultRouteParams = [],
        private readonly ?int $defaultExpiresAfterDays = null,
        private readonly ?int $defaultMaxSubmissions = null,
    ) {}

    /**
     * Return a scoped manager instance bound to a specific form and tenant.
     *
     * @param  array<string, mixed>  $routeParams
     */
    public function forForm(
        string $formKey,
        int|string|null $tenantId = null,
        ?string $landingRoute = null,
        array $routeParams = [],
        ?int $expiresAfterDays = null,
        ?int $maxSubmissions = null,
    ): self {
        return new self(
            config: $this->config,
            formKey: $formKey,
            tenantId: $tenantId,
            defaultLandingRoute: $landingRoute,
            defaultRouteParams: $routeParams,
            defaultExpiresAfterDays: $expiresAfterDays,
            defaultMaxSubmissions: $maxSubmissions,
        );
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public static function hashEmail(string $email): string
    {
        $normalized = self::normalizeEmail($email);
        $key = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);

        return hash_hmac('sha256', 'email:'.$normalized, $key);
    }

    public static function hashToken(string $plainToken): string
    {
        return hash('sha256', $plainToken);
    }

    /**
     * Create a new personal invitation with a 48-char random token stored SHA-256 hashed only.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $routeParams
     */
    public function create(
        string $email,
        ?string $name = null,
        array $attributes = [],
        ?DateTimeInterface $expiresAt = null,
        ?int $maxSubmissions = null,
        ?Model $invitedBy = null,
        ?string $landingRoute = null,
        array $routeParams = [],
        ?string $formKey = null,
        int|string|null $tenantId = null,
    ): FormInvitation {
        $resolvedFormKey = $this->requireFormKey($formKey);
        $resolvedTenantId = TenantContext::normalize($tenantId ?? $this->tenantId);
        $normalizedEmail = self::normalizeEmail($email);

        if ($normalizedEmail === '' || filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Invitation email must be a valid email address.');
        }

        $plainToken = Str::random(48);
        $emailHash = self::hashEmail($normalizedEmail);
        $scopeHash = ScopeHash::make($resolvedTenantId, $resolvedFormKey, 'invite', $emailHash);
        $resolvedMax = $maxSubmissions ?? $this->defaultMaxSubmissions ?? $this->readIntConfig('form-builder.access.invitations.max_submissions', 1);
        $resolvedExpires = $expiresAt !== null
            ? CarbonImmutable::instance($expiresAt)->utc()
            : CarbonImmutable::now('UTC')->addDays($this->defaultExpiresAfterDays ?? $this->readIntConfig('form-builder.access.invitations.expires_after_days', 14));

        $invitation = new FormInvitation;
        $invitation->fill([
            'scope_hash' => $scopeHash,
            'tenant_id' => $resolvedTenantId,
            'form_key' => $resolvedFormKey,
            'email' => $normalizedEmail,
            'email_hash' => $emailHash,
            'name' => $name !== null && trim($name) !== '' ? trim($name) : null,
            'attributes' => $attributes !== [] ? $attributes : null,
            'token_hash' => self::hashToken($plainToken),
            'status' => FormInvitation::STATUS_PENDING,
            'max_submissions' => max(1, $resolvedMax),
            'submissions_count' => 0,
            'expires_at' => $resolvedExpires,
            'send_count' => 0,
            'invited_by_type' => $invitedBy?->getMorphClass(),
            'invited_by_id' => $invitedBy !== null ? (string) $invitedBy->getKey() : null,
        ]);
        $invitation->save();

        $invitation->setPlainTokenContext(
            $plainToken,
            $landingRoute ?? $this->defaultLandingRoute,
            $routeParams !== [] ? $routeParams : $this->defaultRouteParams,
        );

        Event::dispatch(new FormInvitationCreated(
            invitationId: $invitation->id,
            formKey: $invitation->form_key,
            tenantId: $invitation->tenant_id,
        ));

        return $invitation;
    }

    public function findByToken(string $plainToken, ?string $formKey = null, int|string|null $tenantId = null): ?FormInvitation
    {
        if (trim($plainToken) === '') {
            return null;
        }

        $resolvedFormKey = $this->requireFormKey($formKey);
        $resolvedTenantId = TenantContext::normalize($tenantId ?? $this->tenantId);

        return FormInvitation::query()
            ->where('token_hash', self::hashToken($plainToken))
            ->where('form_key', $resolvedFormKey)
            ->forTenant($resolvedTenantId)
            ->first();
    }

    public function findById(string $id, ?string $formKey = null, int|string|null $tenantId = null): ?FormInvitation
    {
        if (trim($id) === '') {
            return null;
        }

        $resolvedFormKey = $this->requireFormKey($formKey);
        $resolvedTenantId = TenantContext::normalize($tenantId ?? $this->tenantId);

        return FormInvitation::query()
            ->where('id', $id)
            ->where('form_key', $resolvedFormKey)
            ->forTenant($resolvedTenantId)
            ->first();
    }

    public function findByEmail(string $email, ?string $formKey = null, int|string|null $tenantId = null): ?FormInvitation
    {
        $resolvedFormKey = $this->requireFormKey($formKey);
        $resolvedTenantId = TenantContext::normalize($tenantId ?? $this->tenantId);
        $emailHash = self::hashEmail($email);
        $scopeHash = ScopeHash::make($resolvedTenantId, $resolvedFormKey, 'invite', $emailHash);

        return FormInvitation::query()
            ->where('scope_hash', $scopeHash)
            ->first();
    }

    public function markOpened(FormInvitation $invitation): FormInvitation
    {
        $dirty = false;
        if ($invitation->opened_at === null) {
            $invitation->opened_at = CarbonImmutable::now('UTC');
            $dirty = true;
        }

        if ($invitation->status === FormInvitation::STATUS_PENDING) {
            $invitation->status = FormInvitation::STATUS_OPENED;
            $dirty = true;
        }

        if ($dirty) {
            $invitation->save();
        }

        Event::dispatch(new FormInvitationOpened(
            invitationId: $invitation->id,
            formKey: $invitation->form_key,
            tenantId: $invitation->tenant_id,
        ));

        return $invitation;
    }

    /**
     * Rotate an invitation token and send a fresh link if eligible.
     *
     * @param  array<string, mixed>  $routeParams
     */
    public function resend(
        FormInvitation $invitation,
        ?string $landingRoute = null,
        array $routeParams = [],
        bool $enforceLimits = true,
    ): bool {
        $resolvedLandingRoute = $landingRoute ?? $this->defaultLandingRoute;
        $resolvedRouteParams = $routeParams !== [] ? $routeParams : $this->defaultRouteParams;
        $maxSends = $this->readIntConfig('form-builder.access.invitations.max_sends', 5);
        $cooldown = $this->readIntConfig('form-builder.access.invitations.resend_cooldown_seconds', 60);
        // Validate the configured notification class before rotating the token or incrementing send_count.
        $notificationConfig = $this->resolveInvitationNotificationConfig();

        /** @var array{invitation: FormInvitation, plainToken: string, url: string}|null $sent */
        $sent = DB::transaction(static function () use (
            $invitation,
            $resolvedLandingRoute,
            $resolvedRouteParams,
            $enforceLimits,
            $maxSends,
            $cooldown,
        ): ?array {
            $locked = FormInvitation::query()
                ->where('id', $invitation->id)
                ->where('form_key', $invitation->form_key)
                ->forTenant($invitation->tenant_id)
                ->lockForUpdate()
                ->first();

            if ($locked === null || $locked->unavailableReason() !== null) {
                return null;
            }

            if ($enforceLimits) {
                if ($locked->send_count >= $maxSends) {
                    return null;
                }

                if ($locked->last_sent_at !== null && $locked->last_sent_at->addSeconds($cooldown)->isFuture()) {
                    return null;
                }
            }

            $plainToken = Str::random(48);
            $locked->setPlainTokenContext($plainToken, $resolvedLandingRoute, $resolvedRouteParams);

            $url = $locked->url();
            if ($url === null) {
                return null;
            }

            $locked->token_hash = self::hashToken($plainToken);
            $locked->send_count++;
            $locked->last_sent_at = CarbonImmutable::now('UTC');
            $locked->save();

            return [
                'invitation' => $locked,
                'plainToken' => $plainToken,
                'url' => $url,
            ];
        });

        if ($sent === null) {
            return false;
        }

        // Dispatch notification and event after commit so mail I/O never holds the SELECT ... FOR UPDATE lock.
        $this->dispatchInvitationNotification($sent['invitation'], $sent['url'], $notificationConfig);

        $invitation->setRawAttributes($sent['invitation']->getAttributes(), true);
        $invitation->setPlainTokenContext($sent['plainToken'], $resolvedLandingRoute, $resolvedRouteParams);

        return true;
    }

    /**
     * Enumeration-safe resend: always returns void/bool internally while callers respond 202 identically.
     *
     * @param  array<string, mixed>  $routeParams
     */
    public function selfServiceResend(
        string $email,
        ?string $formKey = null,
        int|string|null $tenantId = null,
        ?string $landingRoute = null,
        array $routeParams = [],
    ): bool {
        $normalizedEmail = self::normalizeEmail($email);
        if ($normalizedEmail === '' || filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        $invitation = $this->findByEmail($normalizedEmail, $formKey, $tenantId);
        if ($invitation === null) {
            return false;
        }

        return $this->resend($invitation, $landingRoute, $routeParams, enforceLimits: true);
    }

    public function revoke(FormInvitation $invitation): FormInvitation
    {
        if (! $invitation->isRevoked()) {
            $invitation->status = FormInvitation::STATUS_REVOKED;
            $invitation->revoked_at = CarbonImmutable::now('UTC');
            $invitation->save();

            Event::dispatch(new FormInvitationRevoked(
                invitationId: $invitation->id,
                formKey: $invitation->form_key,
                tenantId: $invitation->tenant_id,
            ));
        }

        return $invitation;
    }

    /**
     * Atomically lock and redeem one submission slot on the invitation (`SELECT ... FOR UPDATE`).
     *
     * @throws FormBuilderException
     */
    public function redeem(
        string $invitationId,
        ?string $formKey = null,
        int|string|null $tenantId = null,
        ?string $submissionId = null,
    ): FormInvitation {
        $resolvedFormKey = $this->requireFormKey($formKey);
        $resolvedTenantId = TenantContext::normalize($tenantId ?? $this->tenantId);

        /** @var FormInvitation $redeemed */
        $redeemed = DB::transaction(static function () use ($invitationId, $resolvedFormKey, $resolvedTenantId, $submissionId): FormInvitation {
            $invitation = FormInvitation::query()
                ->where('id', $invitationId)
                ->where('form_key', $resolvedFormKey)
                ->forTenant($resolvedTenantId)
                ->lockForUpdate()
                ->first();

            if ($invitation === null) {
                throw new FormBuilderException(
                    message: 'This invitation is invalid.',
                    errorCode: FormErrorCode::InvitationInvalid->value,
                    statusCode: 422,
                    details: ['reason' => 'invitation_invalid'],
                );
            }

            $reason = $invitation->unavailableReason();
            if ($reason !== null) {
                throw new FormBuilderException(
                    message: 'This invitation is no longer available.',
                    errorCode: FormErrorCode::InvitationInvalid->value,
                    statusCode: 422,
                    details: ['reason' => $reason],
                );
            }

            $invitation->submissions_count++;
            $invitation->last_submitted_at = CarbonImmutable::now('UTC');
            $invitation->last_submission_id = $submissionId;

            if ($invitation->submissions_count >= $invitation->max_submissions) {
                $invitation->status = FormInvitation::STATUS_SUBMITTED;
            }

            $invitation->save();

            $event = new FormInvitationRedeemed(
                invitationId: $invitation->id,
                formKey: $invitation->form_key,
                tenantId: $invitation->tenant_id,
                submissionId: $submissionId,
                submissionsCount: $invitation->submissions_count,
            );
            DB::afterCommit(static function () use ($event): void {
                Event::dispatch($event);
            });

            return $invitation;
        });

        return $redeemed;
    }

    /**
     * Apply invitation prefill values, overwriting client input when $lockPrefilled is true.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $prefillMap
     * @return array<string, mixed>
     */
    public function applyPrefill(array $input, FormInvitation $invitation, array $prefillMap, bool $lockPrefilled): array
    {
        foreach ($prefillMap as $source => $targetPath) {
            $value = $this->resolvePrefillSource($invitation, $source);
            if ($value === null) {
                continue;
            }

            if ($lockPrefilled || ! PathResolver::exists($input, $targetPath)) {
                PathResolver::set($input, $targetPath, $value);
            }
        }

        return $input;
    }

    /**
     * Import invitations from a CSV file, deduping by normalized blind index.
     *
     * @param  array<string, string>  $map  Map of invitation key ('email'|'name'|attribute key) => CSV header name
     * @param  array<string, mixed>  $routeParams
     */
    public function import(
        string $csvPath,
        array $map = ['email' => 'email', 'name' => 'name'],
        bool $send = false,
        ?Model $invitedBy = null,
        ?string $landingRoute = null,
        array $routeParams = [],
        ?DateTimeInterface $expiresAt = null,
        ?int $maxSubmissions = null,
        ?string $formKey = null,
        int|string|null $tenantId = null,
        ?int $maxRows = null,
    ): ImportReport {
        $resolvedFormKey = $this->requireFormKey($formKey);
        $resolvedTenantId = TenantContext::normalize($tenantId ?? $this->tenantId);
        $resolvedMaxRows = $maxRows !== null
            ? max(1, $maxRows)
            : $this->readIntConfig('form-builder.access.invitations.import_max_rows', 10_000);

        if (! is_file($csvPath) || ! is_readable($csvPath)) {
            throw new InvalidArgumentException("CSV file [{$csvPath}] does not exist or is not readable.");
        }

        $handle = fopen($csvPath, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Unable to open CSV file [{$csvPath}].");
        }

        $created = 0;
        $skippedDuplicates = 0;
        /** @var list<array{row: int, errors: list<string>}> $invalid */
        $invalid = [];
        /** @var array<string, true> $seenHashes */
        $seenHashes = [];

        try {
            $rawHeaders = fgetcsv($handle, 0, ',', '"', '\\');
            if (! is_array($rawHeaders)) {
                return new ImportReport(0, 0, []);
            }

            /** @var array<string, int> $headerIndex */
            $headerIndex = [];
            foreach ($rawHeaders as $index => $header) {
                if (! is_string($header)) {
                    continue;
                }

                $cleaned = $index === 0 ? preg_replace('/^\xEF\xBB\xBF/', '', $header) : $header;
                $normalizedHeader = mb_strtolower(trim(is_string($cleaned) ? $cleaned : $header));
                if ($normalizedHeader !== '') {
                    $headerIndex[$normalizedHeader] = $index;
                }
            }

            $emailHeader = mb_strtolower(trim($map['email'] ?? 'email'));
            $emailCol = $headerIndex[$emailHeader] ?? null;
            if ($emailCol === null) {
                throw new InvalidArgumentException("CSV header [{$emailHeader}] for invitation email was not found.");
            }

            $nameCol = isset($map['name']) ? ($headerIndex[mb_strtolower(trim($map['name']))] ?? null) : null;
            $rowNumber = 1;
            $dataRows = 0;

            while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                $rowNumber++;
                if ($row === [null]) {
                    continue;
                }

                $dataRows++;
                if ($dataRows > $resolvedMaxRows) {
                    throw new InvalidArgumentException("CSV import exceeds maximum allowed rows ({$resolvedMaxRows}).");
                }

                $rawEmail = isset($row[$emailCol]) ? $row[$emailCol] : '';
                if (preg_match('/[\x00-\x1F\x7F]/', $rawEmail) === 1) {
                    $invalid[] = ['row' => $rowNumber, 'errors' => ['Invalid email address.']];

                    continue;
                }

                $normalizedEmail = self::normalizeEmail($rawEmail);

                if ($normalizedEmail === '' || filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL) === false) {
                    $invalid[] = ['row' => $rowNumber, 'errors' => ['Invalid email address.']];

                    continue;
                }

                $emailHash = self::hashEmail($normalizedEmail);
                if (isset($seenHashes[$emailHash])) {
                    $skippedDuplicates++;

                    continue;
                }
                $seenHashes[$emailHash] = true;

                $name = null;
                if ($nameCol !== null && isset($row[$nameCol])) {
                    $sanitizedName = $this->sanitizeCsvCell($row[$nameCol]);
                    $name = $sanitizedName !== '' ? $sanitizedName : null;
                }

                /** @var array<string, mixed> $extraAttributes */
                $extraAttributes = [];
                foreach ($map as $targetKey => $headerName) {
                    if ($targetKey === 'email' || $targetKey === 'name') {
                        continue;
                    }

                    $colIndex = $headerIndex[mb_strtolower(trim($headerName))] ?? null;
                    if ($colIndex === null || ! isset($row[$colIndex])) {
                        continue;
                    }

                    $extraAttributes[$targetKey] = $this->sanitizeCsvCell($row[$colIndex]);
                }

                $scopeHash = ScopeHash::make($resolvedTenantId, $resolvedFormKey, 'invite', $emailHash);
                if (FormInvitation::query()->where('scope_hash', $scopeHash)->exists()) {
                    $skippedDuplicates++;

                    continue;
                }

                try {
                    $invitation = $this->create(
                        email: $normalizedEmail,
                        name: $name,
                        attributes: $extraAttributes,
                        expiresAt: $expiresAt,
                        maxSubmissions: $maxSubmissions,
                        invitedBy: $invitedBy,
                        landingRoute: $landingRoute,
                        routeParams: $routeParams,
                        formKey: $resolvedFormKey,
                        tenantId: $resolvedTenantId,
                    );
                } catch (UniqueConstraintViolationException) {
                    $skippedDuplicates++;

                    continue;
                }

                if ($send) {
                    $invitation->send();
                }

                $created++;
            }
        } finally {
            fclose($handle);
        }

        return new ImportReport(
            created: $created,
            skippedDuplicates: $skippedDuplicates,
            invalid: $invalid,
        );
    }

    private function sanitizeCsvCell(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x1F\x7F]/', '', $value) ?? '';
        $trimmed = trim($cleaned);
        if ($trimmed === '') {
            return '';
        }

        if (in_array($trimmed[0], ['=', '+', '-', '@'], true)) {
            return "'".$trimmed;
        }

        return $trimmed;
    }

    private function resolvePrefillSource(FormInvitation $invitation, string $source): mixed
    {
        if ($source === 'email') {
            return $invitation->email;
        }

        if ($source === 'name') {
            return $invitation->name;
        }

        if (str_starts_with($source, 'attributes.')) {
            $attrs = $invitation->getAttribute('attributes');
            if (! is_array($attrs)) {
                return null;
            }

            return PathResolver::get($attrs, substr($source, 11));
        }

        return null;
    }

    private function requireFormKey(?string $formKey): string
    {
        $resolved = $formKey ?? $this->formKey;
        if ($resolved === null || trim($resolved) === '') {
            throw new InvalidArgumentException('A form key is required for InvitationManager operations.');
        }

        return trim($resolved);
    }

    /**
     * @return array{class: class-string<BaseNotification>, queue: string|null}
     */
    private function resolveInvitationNotificationConfig(): array
    {
        $container = IlluminateContainer::getInstance();
        $config = $this->config ?? ($container->bound('config') ? $container->make('config') : null);

        $configuredClass = $config?->get('form-builder.access.invitations.notification', FormInvitationNotification::class);
        $resolvedClass = is_string($configuredClass) && $configuredClass !== ''
            ? $configuredClass
            : FormInvitationNotification::class;

        $configuredQueue = $config?->get('form-builder.access.invitations.queue');
        $resolvedQueue = is_string($configuredQueue) && $configuredQueue !== '' ? $configuredQueue : null;

        if (! class_exists($resolvedClass) || ! is_a($resolvedClass, BaseNotification::class, true)) {
            throw new RuntimeException("Configured invitation notification [{$resolvedClass}] must extend ".BaseNotification::class.'.');
        }

        return [
            'class' => $resolvedClass,
            'queue' => $resolvedQueue,
        ];
    }

    /**
     * @param  array{class: class-string<BaseNotification>, queue: string|null}  $notificationConfig
     */
    private function dispatchInvitationNotification(FormInvitation $invitation, string $url, array $notificationConfig): void
    {
        $resolvedClass = $notificationConfig['class'];
        $resolvedQueue = $notificationConfig['queue'];

        if ($resolvedClass === FormInvitationNotification::class) {
            $notification = new FormInvitationNotification(
                formKey: $invitation->form_key,
                invitationUrl: $url,
                inviteeName: $invitation->name,
                expiresAt: $invitation->expires_at,
                queue: $resolvedQueue,
            );
        } else {
            $container = IlluminateContainer::getInstance();
            $made = $container->make($resolvedClass, [
                'formKey' => $invitation->form_key,
                'invitationUrl' => $url,
                'inviteeName' => $invitation->name,
                'expiresAt' => $invitation->expires_at,
                'queue' => $resolvedQueue,
            ]);

            if (! $made instanceof BaseNotification) {
                throw new RuntimeException("Configured invitation notification [{$resolvedClass}] must extend ".BaseNotification::class.'.');
            }

            $notification = $made;
        }

        Notification::route('mail', $invitation->email)->notify($notification);

        Event::dispatch(new FormInvitationSent(
            invitationId: $invitation->id,
            formKey: $invitation->form_key,
            tenantId: $invitation->tenant_id,
            sendCount: $invitation->send_count,
        ));
    }

    private function readIntConfig(string $key, int $default): int
    {
        $value = $this->config?->get($key, $default) ?? $default;

        return is_int($value) && $value >= 1 ? $value : $default;
    }
}
