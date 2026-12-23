<?php

declare(strict_types=1);

namespace Eidos\Forms\Signing;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Documents\DocumentGenerator;
use Eidos\Forms\Events\Signing\EnvelopeCompleted;
use Eidos\Forms\Events\Signing\EnvelopeCreated;
use Eidos\Forms\Events\Signing\EnvelopeDeclined;
use Eidos\Forms\Events\Signing\EnvelopeExpired;
use Eidos\Forms\Events\Signing\EnvelopeStarted;
use Eidos\Forms\Events\Signing\EnvelopeVoided;
use Eidos\Forms\Events\Signing\SignerDeclined;
use Eidos\Forms\Events\Signing\SignerNotified;
use Eidos\Forms\Events\Signing\SignerReassigned;
use Eidos\Forms\Events\Signing\SignerReminded;
use Eidos\Forms\Events\Signing\SignerSigned;
use Eidos\Forms\Events\Signing\SignerViewed;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidUploadTokenException;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Models\FormGeneratedDocument;
use Eidos\Forms\Models\FormSigningEnvelope;
use Eidos\Forms\Models\FormSigningEvent;
use Eidos\Forms\Models\FormSigningSigner;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Notifications\Models\FormNotificationLog;
use Eidos\Forms\Notifications\SuppressionList;
use Eidos\Forms\Persistence\TempUploadStore;
use Eidos\Forms\Reminders\QuietHours;
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Resume\ResumeToken;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Validation\FormValidator;
use Eidos\Forms\Workflows\Resolvers\AbilityApproverResolver;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use SensitiveParameter;
use Throwable;

/**
 * Coordinates signing envelope lifecycle transitions, token issuance/rotation,
 * locked sign/decline operations, reminders, expiry, and completion certificates.
 */
final class EnvelopeService
{
    public const string SESSION_KEY_PREFIX = 'form-builder.signing.';

    public const string DEFAULT_CONSENT_TEXT = 'I agree that my electronic signature is the legal equivalent of my handwritten signature on this document.';

    private readonly Container $container;

    private readonly ConfigRepository $config;

    private bool $faking = false;

    /** @var list<array{envelopeId: string, key: string, submissionId: string, roles: list<string>}> */
    private array $recorded = [];

    public function __construct(
        private readonly SigningAuditLog $auditLog,
        private readonly CompletionCertificate $certificates,
        private readonly DocumentGenerator $documents,
        private readonly SuppressionList $suppressions,
        private readonly FormBuilderRegistry $registry,
        ?ConfigRepository $config = null,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
        $this->config = $config ?? $this->container->make(ConfigRepository::class);
    }

    public static function sessionKey(string $signerId): string
    {
        return self::SESSION_KEY_PREFIX.$signerId;
    }

    public static function hashEmail(string $email): string
    {
        $normalized = mb_strtolower(trim($email), 'UTF-8');
        $key = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);

        return hash_hmac('sha256', 'type:signing_email:'.$normalized, $key);
    }

    public function fake(bool $enabled = true): void
    {
        $this->faking = $enabled;
        if ($enabled) {
            $this->recorded = [];
        }
    }

    public function isFaking(): bool
    {
        return $this->faking;
    }

    /**
     * @return list<array{envelopeId: string, key: string, submissionId: string, roles: list<string>}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }

    /**
     * Create and start a new signing envelope for a persisted submission.
     *
     * @param  array<string, mixed>  $inlineSignerValues  Values captured inline for `Signer::submitter()->atSubmission()`.
     */
    public function start(
        AbstractForm $form,
        FormSubmission $submission,
        SigningEnvelope $definition,
        array $inlineSignerValues = [],
        ?Request $request = null,
    ): FormSigningEnvelope {
        $now = CarbonImmutable::now('UTC');
        $expiresAt = $now->add($definition->getExpiresAfter());

        $rawPayload = $submission->getAttribute('payload');
        /** @var array<string, mixed> $payload */
        $payload = is_array($rawPayload) ? $rawPayload : [];

        // Freeze optional F5 unsigned document prior to computing envelope content hash.
        $frozenDoc = null;
        $documentKey = $definition->getDocumentKey();
        if ($documentKey !== null) {
            $template = $this->documents->resolveTemplate($form, $documentKey);
            if ($template !== null) {
                $frozenDoc = $this->documents->generateSynchronously(
                    form: $form,
                    submission: $submission,
                    template: $template,
                    envelopeId: null,
                    kind: FormGeneratedDocument::KIND_TEMPLATE,
                );
            }
        }

        $signerFieldPaths = $this->collectSignerFieldPaths($form);
        $nonSignerPayload = $signerFieldPaths !== []
            ? PathResolver::forgetAtPaths($payload, $signerFieldPaths)
            : $payload;

        $contentHash = SigningAuditLog::computeContentHash(
            nonSignerPayload: $nonSignerPayload,
            schemaHash: $submission->schema_hash,
            frozenDocumentSha256: $frozenDoc?->sha256,
        );

        /** @var list<array{role: string, order: int, signer: Signer, identity: SignerIdentity|null, skipped: bool}> $resolvedSigners */
        $resolvedSigners = [];
        foreach ($definition->getSigners() as $role => $entry) {
            $when = $entry['when'];
            if ($when !== null && ! (bool) $when($payload)) {
                $resolvedSigners[] = [
                    'role' => $role,
                    'order' => $entry['order'],
                    'signer' => $entry['signer'],
                    'identity' => null,
                    'skipped' => true,
                ];

                continue;
            }

            $identity = $entry['signer']->resolveIdentity($submission, $payload);
            if ($identity === null) {
                if ($entry['signer']->isOptional()) {
                    $resolvedSigners[] = [
                        'role' => $role,
                        'order' => $entry['order'],
                        'signer' => $entry['signer'],
                        'identity' => null,
                        'skipped' => true,
                    ];

                    continue;
                }

                Log::error('form_builder.signing.signer_identity_missing', [
                    'submission_id' => $submission->id,
                    'envelope_key' => $definition->getKey(),
                    'role' => $role,
                ]);

                throw new SigningConfigurationException(
                    "Unable to resolve identity for required signer role [{$role}] on envelope [{$definition->getKey()}].",
                );
            }

            $resolvedSigners[] = [
                'role' => $role,
                'order' => $entry['order'],
                'signer' => $entry['signer'],
                'identity' => $identity,
                'skipped' => false,
            ];
        }

        $activeOrders = [];
        foreach ($resolvedSigners as $slot) {
            if (! $slot['skipped']) {
                $activeOrders[] = $slot['order'];
            }
        }
        $initialOrder = $activeOrders !== [] ? min($activeOrders) : 1;

        /** @var array{envelope: FormSigningEnvelope, toNotify: list<array{signer: FormSigningSigner, rawToken: string}>, completed: bool, inlineRoles: list<string>} $result */
        $result = DB::transaction(function () use (
            $submission,
            $definition,
            $frozenDoc,
            $contentHash,
            $expiresAt,
            $initialOrder,
            $resolvedSigners,
            $inlineSignerValues,
            $request,
            $now,
        ): array {
            $envelope = new FormSigningEnvelope;
            $envelope->fill([
                'tenant_id' => $submission->tenant_id,
                'submission_id' => $submission->id,
                'envelope_key' => $definition->getKey(),
                'status' => FormSigningEnvelope::STATUS_PENDING,
                'current_order' => $initialOrder,
                'content_hash' => $contentHash,
                'frozen_document_id' => $frozenDoc?->id,
                'expires_at' => $expiresAt,
            ]);
            $envelope->save();

            if ($frozenDoc !== null) {
                $frozenDoc->envelope_id = $envelope->id;
                $frozenDoc->save();
            }

            $this->auditLog->append(
                envelope: $envelope,
                type: FormSigningEvent::TYPE_CREATED,
                actorLabel: 'system',
                meta: ['content_hash' => $contentHash],
            );

            $inlineRoles = [];
            $signedInlineEvents = [];
            $createdSigners = [];

            foreach ($resolvedSigners as $slot) {
                $identity = $slot['identity'];
                $signerModel = new FormSigningSigner;
                $signerModel->fill([
                    'tenant_id' => $submission->tenant_id,
                    'envelope_id' => $envelope->id,
                    'role' => $slot['role'],
                    'order' => $slot['order'],
                    'name' => $identity !== null ? $identity->name : 'Skipped',
                    'email' => $identity !== null ? $identity->email : 'skipped@invalid.local',
                    'email_hash' => $identity !== null ? self::hashEmail($identity->email) : str_repeat('0', 64),
                    'user_type' => $identity?->userType,
                    'user_id' => $identity?->userId,
                    'status' => $slot['skipped'] ? FormSigningSigner::STATUS_SKIPPED : FormSigningSigner::STATUS_WAITING,
                ]);

                if (! $slot['skipped'] && $slot['signer']->signsAtSubmission()) {
                    $signerModel->status = FormSigningSigner::STATUS_SIGNED;
                    $signerModel->field_values = $inlineSignerValues;
                    $signerModel->consent_text = $this->resolveConsentText();
                    $signerModel->signed_at = $now;
                    $signerModel->ip = $this->auditLog->normalizeIpForStorage($request?->ip());
                    $signerModel->user_agent = $this->truncateUserAgent($request?->userAgent());
                    $inlineRoles[] = $slot['role'];
                    $signedInlineEvents[] = $signerModel;
                }

                $signerModel->save();
                $createdSigners[] = $signerModel;
            }

            foreach ($signedInlineEvents as $inlineSigner) {
                $actor = $inlineSigner->maskedRecipient();
                $this->auditLog->append(
                    envelope: $envelope,
                    type: FormSigningEvent::TYPE_CONSENTED,
                    signer: $inlineSigner,
                    actorLabel: $actor,
                    ip: $request?->ip(),
                    userAgent: $request?->userAgent(),
                );
                $this->auditLog->append(
                    envelope: $envelope,
                    type: FormSigningEvent::TYPE_SIGNED,
                    signer: $inlineSigner,
                    actorLabel: $actor,
                    ip: $request?->ip(),
                    userAgent: $request?->userAgent(),
                    meta: ['content_hash' => $contentHash, 'inline' => true],
                );
            }

            $envelope->status = FormSigningEnvelope::STATUS_IN_PROGRESS;
            $envelope->save();

            $advance = $this->advanceEnvelopeLocked($envelope, $createdSigners, $now);

            return [
                'envelope' => $envelope,
                'toNotify' => $advance['toNotify'],
                'completed' => $advance['completed'],
                'inlineRoles' => $inlineRoles,
            ];
        });

        $envelope = $result['envelope'];

        if ($this->faking) {
            $roles = [];
            foreach ($resolvedSigners as $slot) {
                if (! $slot['skipped']) {
                    $roles[] = $slot['role'];
                }
            }
            $this->recorded[] = [
                'envelopeId' => $envelope->id,
                'key' => $envelope->baseEnvelopeKey(),
                'submissionId' => $submission->id,
                'roles' => $roles,
            ];
        }

        Event::dispatch(new EnvelopeCreated(
            envelopeId: $envelope->id,
            submissionId: $submission->id,
            envelopeKey: $envelope->baseEnvelopeKey(),
            contentHash: $envelope->content_hash,
            expiresAt: $envelope->expires_at->toIso8601String(),
            tenantId: $envelope->tenant_id,
        ));

        Event::dispatch(new EnvelopeStarted(
            envelopeId: $envelope->id,
            submissionId: $submission->id,
            envelopeKey: $envelope->baseEnvelopeKey(),
            currentOrder: $envelope->current_order,
            tenantId: $envelope->tenant_id,
        ));

        foreach ($result['toNotify'] as $item) {
            $this->sendInviteEmail($form, $envelope, $definition, $item['signer'], $item['rawToken'], isReminder: false);
        }

        if ($result['completed']) {
            $this->finalizeCompletedEnvelope($envelope, $submission, $form, $definition);
        }

        return $envelope;
    }

    /**
     * Strictly read-only token lookup for scanner-safe GET `/sign/{token}` interstitials.
     *
     * @return array{envelope: FormSigningEnvelope, signer: FormSigningSigner}|null
     */
    public function previewToken(
        string $formKey,
        #[SensitiveParameter] string $rawToken,
        ?string $tenantId,
    ): ?array {
        $parsed = ResumeToken::parse($rawToken);
        if ($parsed === null) {
            return null;
        }

        $signer = FormSigningSigner::query()
            ->forTenant($tenantId)
            ->where('selector', $parsed['selector'])
            ->first();

        if (! $signer instanceof FormSigningSigner) {
            return null;
        }

        if (! ResumeToken::verify($signer->verifier_hash, $parsed['verifier'])) {
            return null;
        }

        $envelope = FormSigningEnvelope::query()
            ->forTenant($tenantId)
            ->whereKey($signer->envelope_id)
            ->first();

        if (! $envelope instanceof FormSigningEnvelope) {
            return null;
        }

        $submission = FormSubmission::query()
            ->forTenant($tenantId)
            ->where('form_key', $formKey)
            ->whereKey($envelope->submission_id)
            ->first();

        if (! $submission instanceof FormSubmission) {
            return null;
        }

        return [
            'envelope' => $envelope,
            'signer' => $signer,
        ];
    }

    /**
     * Validate token on POST `/sign/{token}`, bind session selector, and record `viewed` once.
     *
     * @return array{ok: bool, reason: string|null, envelope: FormSigningEnvelope|null, signer: FormSigningSigner|null}
     */
    public function openSession(
        string $formKey,
        #[SensitiveParameter] string $rawToken,
        ?string $tenantId,
        Request $request,
    ): array {
        $parsed = ResumeToken::parse($rawToken);
        if ($parsed === null) {
            return ['ok' => false, 'reason' => 'invalid', 'envelope' => null, 'signer' => null];
        }

        $now = CarbonImmutable::now('UTC');

        /** @var array{ok: bool, reason: string|null, envelope: FormSigningEnvelope|null, signer: FormSigningSigner|null, recordedView: bool} $outcome */
        $outcome = DB::transaction(function () use ($formKey, $parsed, $tenantId, $request, $now): array {
            $signer = FormSigningSigner::query()
                ->forTenant($tenantId)
                ->where('selector', $parsed['selector'])
                ->first();

            if (! $signer instanceof FormSigningSigner || ! ResumeToken::verify($signer->verifier_hash, $parsed['verifier'])) {
                return ['ok' => false, 'reason' => 'invalid', 'envelope' => null, 'signer' => null, 'recordedView' => false];
            }

            $envelope = FormSigningEnvelope::query()
                ->forTenant($tenantId)
                ->whereKey($signer->envelope_id)
                ->lockForUpdate()
                ->first();

            if (! $envelope instanceof FormSigningEnvelope) {
                return ['ok' => false, 'reason' => 'invalid', 'envelope' => null, 'signer' => null, 'recordedView' => false];
            }

            $submissionExists = FormSubmission::query()
                ->forTenant($tenantId)
                ->where('form_key', $formKey)
                ->whereKey($envelope->submission_id)
                ->exists();
            if (! $submissionExists) {
                return ['ok' => false, 'reason' => 'invalid', 'envelope' => null, 'signer' => null, 'recordedView' => false];
            }

            if ($envelope->status === FormSigningEnvelope::STATUS_VOIDED) {
                return ['ok' => false, 'reason' => 'voided', 'envelope' => $envelope, 'signer' => $signer, 'recordedView' => false];
            }

            if ($envelope->status === FormSigningEnvelope::STATUS_DECLINED) {
                return ['ok' => false, 'reason' => 'declined', 'envelope' => $envelope, 'signer' => $signer, 'recordedView' => false];
            }

            if ($envelope->status === FormSigningEnvelope::STATUS_EXPIRED || $envelope->isExpired($now) || $signer->isTokenExpired($now)) {
                return ['ok' => false, 'reason' => 'expired', 'envelope' => $envelope, 'signer' => $signer, 'recordedView' => false];
            }

            if ($signer->status === FormSigningSigner::STATUS_SIGNED || $envelope->status === FormSigningEnvelope::STATUS_COMPLETED) {
                return ['ok' => false, 'reason' => 'already_signed', 'envelope' => $envelope, 'signer' => $signer, 'recordedView' => false];
            }

            if ($envelope->status !== FormSigningEnvelope::STATUS_IN_PROGRESS || $signer->order !== $envelope->current_order || ! $signer->isActionable()) {
                return ['ok' => false, 'reason' => 'not_your_turn', 'envelope' => $envelope, 'signer' => $signer, 'recordedView' => false];
            }

            $recordedView = false;
            if ($signer->viewed_at === null) {
                $signer->viewed_at = $now;
                $signer->status = FormSigningSigner::STATUS_VIEWED;
                $signer->save();

                $this->auditLog->append(
                    envelope: $envelope,
                    type: FormSigningEvent::TYPE_VIEWED,
                    signer: $signer,
                    actorLabel: $signer->maskedRecipient(),
                    ip: $request->ip(),
                    userAgent: $request->userAgent(),
                );
                $recordedView = true;
            }

            return ['ok' => true, 'reason' => null, 'envelope' => $envelope, 'signer' => $signer, 'recordedView' => $recordedView];
        });

        if ($outcome['ok'] && $outcome['signer'] instanceof FormSigningSigner && $request->hasSession()) {
            $request->session()->put(self::sessionKey($outcome['signer']->id), $outcome['signer']->selector);
        }

        if ($outcome['recordedView'] && $outcome['signer'] instanceof FormSigningSigner && $outcome['envelope'] instanceof FormSigningEnvelope) {
            Event::dispatch(new SignerViewed(
                envelopeId: $outcome['envelope']->id,
                signerId: $outcome['signer']->id,
                role: $outcome['signer']->role,
                viewedAt: $now->toIso8601String(),
                tenantId: $outcome['envelope']->tenant_id,
            ));
        }

        return [
            'ok' => $outcome['ok'],
            'reason' => $outcome['reason'],
            'envelope' => $outcome['envelope'],
            'signer' => $outcome['signer'],
        ];
    }

    /**
     * Atomically record a signature inside a `SELECT ... FOR UPDATE` transaction on the envelope row.
     *
     * @param  array<string, mixed>  $values
     */
    public function sign(
        FormSigningSigner $signer,
        AbstractForm $form,
        array $values,
        bool $consent,
        string $expectedContentHash,
        Request $request,
        bool $otpVerified = false,
    ): FormSigningEnvelope {
        if (! $consent) {
            throw new FormBuilderException(
                'You must accept the electronic signature consent statement before signing.',
                FormErrorCode::ConsentRequired->value,
                422,
            );
        }

        $now = CarbonImmutable::now('UTC');
        $consentText = $this->resolveConsentText();

        /** @var array{envelope: FormSigningEnvelope, submission: FormSubmission, definition: SigningEnvelope|null, toNotify: list<array{signer: FormSigningSigner, rawToken: string}>, completed: bool} $outcome */
        $outcome = DB::transaction(function () use (
            $signer,
            $form,
            $values,
            $expectedContentHash,
            $consentText,
            $request,
            $otpVerified,
            $now,
        ): array {
            [$lockedEnvelope, $lockedSigner, $submission, $definition] = $this->lockAndAssertActionable(
                signer: $signer,
                form: $form,
                expectedContentHash: $expectedContentHash,
                request: $request,
                otpVerified: $otpVerified,
                now: $now,
            );

            $rawPayload = $submission->getAttribute('payload');
            /** @var array<string, mixed> $existingPayload */
            $existingPayload = is_array($rawPayload) ? $rawPayload : [];

            $validatedValues = $this->validateAndSanitizeSignerValues(
                form: $form,
                role: $lockedSigner->role,
                submittedValues: $values,
                existingPayload: $existingPayload,
                request: $request,
                tenantId: $lockedEnvelope->tenant_id,
            );

            $lockedSigner->field_values = $validatedValues;
            $lockedSigner->consent_text = $consentText;
            $lockedSigner->status = FormSigningSigner::STATUS_SIGNED;
            $lockedSigner->signed_at = $now;
            $lockedSigner->selector = null;
            $lockedSigner->verifier_hash = null;
            $lockedSigner->ip = $this->auditLog->normalizeIpForStorage($request->ip());
            $lockedSigner->user_agent = $this->truncateUserAgent($request->userAgent());
            $lockedSigner->save();

            // Merge only this signer role's allowlisted, validated values into the submission payload.
            if ($validatedValues !== []) {
                $merged = $existingPayload;
                foreach ($validatedValues as $path => $val) {
                    PathResolver::set($merged, $path, $val);
                }
                $submission->setAttribute('payload', $merged);
                $submission->save();
            }

            $actor = $lockedSigner->maskedRecipient();
            $this->auditLog->append(
                envelope: $lockedEnvelope,
                type: FormSigningEvent::TYPE_CONSENTED,
                signer: $lockedSigner,
                actorLabel: $actor,
                ip: $request->ip(),
                userAgent: $request->userAgent(),
            );
            $this->auditLog->append(
                envelope: $lockedEnvelope,
                type: FormSigningEvent::TYPE_SIGNED,
                signer: $lockedSigner,
                actorLabel: $actor,
                ip: $request->ip(),
                userAgent: $request->userAgent(),
                meta: ['content_hash' => $lockedEnvelope->content_hash],
            );

            $allSigners = array_values(
                FormSigningSigner::query()
                    ->withoutTenantScope()
                    ->where('envelope_id', $lockedEnvelope->id)
                    ->orderBy('order')
                    ->orderBy('id')
                    ->get()
                    ->all(),
            );

            $advance = $this->advanceEnvelopeLocked($lockedEnvelope, $allSigners, $now);

            return [
                'envelope' => $lockedEnvelope,
                'submission' => $submission,
                'definition' => $definition,
                'toNotify' => $advance['toNotify'],
                'completed' => $advance['completed'],
            ];
        });

        if ($request->hasSession()) {
            $request->session()->forget(self::sessionKey($signer->id));
        }

        Event::dispatch(new SignerSigned(
            envelopeId: $outcome['envelope']->id,
            signerId: $signer->id,
            role: $signer->role,
            order: $signer->order,
            signedAt: $now->toIso8601String(),
            tenantId: $outcome['envelope']->tenant_id,
        ));

        foreach ($outcome['toNotify'] as $item) {
            $this->sendInviteEmail($form, $outcome['envelope'], $outcome['definition'], $item['signer'], $item['rawToken'], isReminder: false);
        }

        if ($outcome['completed']) {
            $this->finalizeCompletedEnvelope($outcome['envelope'], $outcome['submission'], $form, $outcome['definition']);
        }

        return $outcome['envelope'];
    }

    /**
     * Atomically record a signer decline inside a `SELECT ... FOR UPDATE` transaction on the envelope row.
     */
    public function decline(
        FormSigningSigner $signer,
        AbstractForm $form,
        ?string $reason,
        string $expectedContentHash,
        Request $request,
        bool $otpVerified = false,
    ): FormSigningEnvelope {
        $now = CarbonImmutable::now('UTC');
        $cleanReason = $reason !== null ? trim($reason) : '';

        /** @var array{envelope: FormSigningEnvelope, policy: DeclinePolicy} $outcome */
        $outcome = DB::transaction(function () use (
            $signer,
            $form,
            $cleanReason,
            $expectedContentHash,
            $request,
            $otpVerified,
            $now,
        ): array {
            [$lockedEnvelope, $lockedSigner, , $definition] = $this->lockAndAssertActionable(
                signer: $signer,
                form: $form,
                expectedContentHash: $expectedContentHash,
                request: $request,
                otpVerified: $otpVerified,
                now: $now,
            );

            $policy = $definition?->getDeclinePolicy() ?? DeclinePolicy::Void;
            if (($definition?->isDeclineReasonRequired() ?? false) && $cleanReason === '') {
                throw new FormBuilderException(
                    'A reason is required to decline this document.',
                    FormErrorCode::ReasonRequired->value,
                    422,
                );
            }

            $lockedSigner->status = FormSigningSigner::STATUS_DECLINED;
            $lockedSigner->declined_at = $now;
            $lockedSigner->decline_reason = $cleanReason !== '' ? mb_substr($cleanReason, 0, 2000, 'UTF-8') : null;
            $lockedSigner->selector = null;
            $lockedSigner->verifier_hash = null;
            $lockedSigner->ip = $this->auditLog->normalizeIpForStorage($request->ip());
            $lockedSigner->user_agent = $this->truncateUserAgent($request->userAgent());
            $lockedSigner->save();

            $lockedEnvelope->status = FormSigningEnvelope::STATUS_DECLINED;
            $lockedEnvelope->declined_at = $now;

            if ($policy === DeclinePolicy::Void) {
                $lockedEnvelope->envelope_key = FormSigningEnvelope::buildClosedKey($lockedEnvelope->envelope_key, $lockedEnvelope->id);
                // Invalidate all remaining bearer tokens under DeclinePolicy::Void.
                FormSigningSigner::query()
                    ->withoutTenantScope()
                    ->where('envelope_id', $lockedEnvelope->id)
                    ->whereNotNull('selector')
                    ->update([
                        'selector' => null,
                        'verifier_hash' => null,
                        'updated_at' => $now->toDateTimeString(),
                    ]);
            }

            $lockedEnvelope->save();

            $this->auditLog->append(
                envelope: $lockedEnvelope,
                type: FormSigningEvent::TYPE_DECLINED,
                signer: $lockedSigner,
                actorLabel: $lockedSigner->maskedRecipient(),
                ip: $request->ip(),
                userAgent: $request->userAgent(),
                meta: ['reason_present' => $cleanReason !== '', 'policy' => $policy->value],
            );

            return [
                'envelope' => $lockedEnvelope,
                'policy' => $policy,
            ];
        });

        if ($request->hasSession()) {
            $request->session()->forget(self::sessionKey($signer->id));
        }

        Event::dispatch(new SignerDeclined(
            envelopeId: $outcome['envelope']->id,
            signerId: $signer->id,
            role: $signer->role,
            declinedAt: $now->toIso8601String(),
            reasonProvided: $cleanReason !== '',
            tenantId: $outcome['envelope']->tenant_id,
        ));

        Event::dispatch(new EnvelopeDeclined(
            envelopeId: $outcome['envelope']->id,
            submissionId: $outcome['envelope']->submission_id,
            envelopeKey: $outcome['envelope']->baseEnvelopeKey(),
            declinedAt: $now->toIso8601String(),
            policy: $outcome['policy']->value,
            tenantId: $outcome['envelope']->tenant_id,
        ));

        return $outcome['envelope'];
    }

    /**
     * Void an active (or paused-declined) envelope and rewrite `envelope_key` safely within 128 chars.
     */
    public function void(
        FormSigningEnvelope $envelope,
        string $reason,
        ?Authenticatable $actor = null,
        ?string $ip = null,
        ?string $userAgent = null,
    ): FormSigningEnvelope {
        $now = CarbonImmutable::now('UTC');
        $cleanReason = trim($reason);

        /** @var FormSigningEnvelope $voided */
        $voided = DB::transaction(function () use ($envelope, $cleanReason, $actor, $ip, $userAgent, $now): FormSigningEnvelope {
            $locked = FormSigningEnvelope::query()
                ->withoutTenantScope()
                ->whereKey($envelope->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->isActive() && $locked->status !== FormSigningEnvelope::STATUS_DECLINED) {
                throw new FormBuilderException(
                    'Only active or paused envelopes can be voided.',
                    FormErrorCode::InvalidState->value,
                    409,
                );
            }

            $locked->status = FormSigningEnvelope::STATUS_VOIDED;
            $locked->voided_at = $now;
            $locked->void_reason = $cleanReason !== '' ? mb_substr($cleanReason, 0, 2000, 'UTF-8') : null;
            $locked->envelope_key = FormSigningEnvelope::buildClosedKey($locked->envelope_key, $locked->id);
            $locked->save();

            FormSigningSigner::query()
                ->withoutTenantScope()
                ->where('envelope_id', $locked->id)
                ->whereNotNull('selector')
                ->update([
                    'selector' => null,
                    'verifier_hash' => null,
                    'updated_at' => $now->toDateTimeString(),
                ]);

            $this->auditLog->append(
                envelope: $locked,
                type: FormSigningEvent::TYPE_VOIDED,
                actorLabel: $this->describeActor($actor),
                ip: $ip,
                userAgent: $userAgent,
                meta: ['reason_present' => $cleanReason !== ''],
            );

            return $locked;
        });

        Event::dispatch(new EnvelopeVoided(
            envelopeId: $voided->id,
            submissionId: $voided->submission_id,
            envelopeKey: $voided->baseEnvelopeKey(),
            voidedAt: $now->toIso8601String(),
            tenantId: $voided->tenant_id,
        ));

        return $voided;
    }

    /**
     * Rotate the signing link token and resend the invitation email for an active signer.
     */
    public function resend(FormSigningSigner $signer, ?Authenticatable $actor = null): FormSigningSigner
    {
        $now = CarbonImmutable::now('UTC');

        /** @var array{envelope: FormSigningEnvelope, signer: FormSigningSigner, rawToken: string} $result */
        $result = DB::transaction(function () use ($signer, $actor, $now): array {
            $lockedEnvelope = FormSigningEnvelope::query()
                ->withoutTenantScope()
                ->whereKey($signer->envelope_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedSigner = FormSigningSigner::query()
                ->withoutTenantScope()
                ->whereKey($signer->id)
                ->firstOrFail();

            if (! $lockedEnvelope->isActive() || ! $lockedSigner->isActionable()) {
                throw new FormBuilderException(
                    'This signer link cannot be resent in its current state.',
                    FormErrorCode::InvalidState->value,
                    409,
                );
            }

            $token = ResumeToken::generate();
            $lockedSigner->selector = $token->selector;
            $lockedSigner->verifier_hash = $token->verifierHash;
            $lockedSigner->token_expires_at = $this->computeTokenExpiry($lockedEnvelope, $now);
            $lockedSigner->notified_at = $now;
            $lockedSigner->save();

            $this->auditLog->append(
                envelope: $lockedEnvelope,
                type: FormSigningEvent::TYPE_NOTIFIED,
                signer: $lockedSigner,
                actorLabel: $this->describeActor($actor),
                meta: ['resent' => true],
            );

            return [
                'envelope' => $lockedEnvelope,
                'signer' => $lockedSigner,
                'rawToken' => $token->raw(),
            ];
        });

        $form = $this->resolveFormForEnvelope($result['envelope']);
        $definition = $form !== null ? $this->resolveEnvelopeDefinition($form, $result['envelope']->baseEnvelopeKey()) : null;
        $this->sendInviteEmail($form, $result['envelope'], $definition, $result['signer'], $result['rawToken'], isReminder: false);

        Event::dispatch(new SignerNotified(
            envelopeId: $result['envelope']->id,
            signerId: $result['signer']->id,
            role: $result['signer']->role,
            order: $result['signer']->order,
            notifiedAt: $now->toIso8601String(),
            tenantId: $result['envelope']->tenant_id,
        ));

        return $result['signer'];
    }

    /**
     * Reassign a signer role to a new name/email, rotating token and resuming `declined` envelopes when paused.
     */
    public function reassign(
        FormSigningSigner $signer,
        string $email,
        string $name,
        ?Authenticatable $actor = null,
    ): FormSigningEnvelope {
        $cleanEmail = trim($email);
        if ($cleanEmail === '' || preg_match('/[\r\n\0]/', $cleanEmail) === 1 || filter_var($cleanEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new FormBuilderException('A valid email address is required to reassign a signer.', FormErrorCode::ValidationFailed->value, 422);
        }

        $cleanName = trim($name) !== '' ? trim($name) : $cleanEmail;
        $now = CarbonImmutable::now('UTC');

        /** @var array{envelope: FormSigningEnvelope, signer: FormSigningSigner, oldEmailHash: string, newEmailHash: string, rawToken: string|null} $result */
        $result = DB::transaction(function () use ($signer, $cleanEmail, $cleanName, $actor, $now): array {
            $lockedEnvelope = FormSigningEnvelope::query()
                ->withoutTenantScope()
                ->whereKey($signer->envelope_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedSigner = FormSigningSigner::query()
                ->withoutTenantScope()
                ->whereKey($signer->id)
                ->firstOrFail();

            $canReassign = ($lockedEnvelope->isActive() && in_array($lockedSigner->status, [
                FormSigningSigner::STATUS_WAITING,
                FormSigningSigner::STATUS_NOTIFIED,
                FormSigningSigner::STATUS_VIEWED,
            ], true)) || (
                $lockedEnvelope->status === FormSigningEnvelope::STATUS_DECLINED
                && ! str_contains($lockedEnvelope->envelope_key, FormSigningEnvelope::CLOSED_MARKER)
                && $lockedSigner->status === FormSigningSigner::STATUS_DECLINED
            );

            if (! $canReassign) {
                throw new FormBuilderException(
                    'This signer cannot be reassigned in the current envelope state.',
                    FormErrorCode::InvalidState->value,
                    409,
                );
            }

            $oldEmailHash = $lockedSigner->email_hash;
            $newEmailHash = self::hashEmail($cleanEmail);

            $lockedSigner->name = $cleanName;
            $lockedSigner->email = $cleanEmail;
            $lockedSigner->email_hash = $newEmailHash;
            $lockedSigner->user_type = null;
            $lockedSigner->user_id = null;
            $lockedSigner->viewed_at = null;
            $lockedSigner->declined_at = null;
            $lockedSigner->decline_reason = null;

            $rawToken = null;
            if ($lockedEnvelope->status === FormSigningEnvelope::STATUS_DECLINED || $lockedSigner->isActionable()) {
                $token = ResumeToken::generate();
                $lockedSigner->selector = $token->selector;
                $lockedSigner->verifier_hash = $token->verifierHash;
                $lockedSigner->token_expires_at = $this->computeTokenExpiry($lockedEnvelope, $now);
                $lockedSigner->status = FormSigningSigner::STATUS_NOTIFIED;
                $lockedSigner->notified_at = $now;
                $rawToken = $token->raw();

                if ($lockedEnvelope->status === FormSigningEnvelope::STATUS_DECLINED) {
                    $lockedEnvelope->status = FormSigningEnvelope::STATUS_IN_PROGRESS;
                    $lockedEnvelope->declined_at = null;
                    $lockedEnvelope->save();
                }
            }

            $lockedSigner->save();

            $this->auditLog->append(
                envelope: $lockedEnvelope,
                type: FormSigningEvent::TYPE_REASSIGNED,
                signer: $lockedSigner,
                actorLabel: $this->describeActor($actor),
                meta: [
                    'old_email_hash' => $oldEmailHash,
                    'new_email_hash' => $newEmailHash,
                ],
            );

            return [
                'envelope' => $lockedEnvelope,
                'signer' => $lockedSigner,
                'oldEmailHash' => $oldEmailHash,
                'newEmailHash' => $newEmailHash,
                'rawToken' => $rawToken,
            ];
        });

        Event::dispatch(new SignerReassigned(
            envelopeId: $result['envelope']->id,
            signerId: $result['signer']->id,
            role: $result['signer']->role,
            oldEmailHash: $result['oldEmailHash'],
            newEmailHash: $result['newEmailHash'],
            tenantId: $result['envelope']->tenant_id,
        ));

        if ($result['rawToken'] !== null) {
            $form = $this->resolveFormForEnvelope($result['envelope']);
            $definition = $form !== null ? $this->resolveEnvelopeDefinition($form, $result['envelope']->baseEnvelopeKey()) : null;
            $this->sendInviteEmail($form, $result['envelope'], $definition, $result['signer'], $result['rawToken'], isReminder: false);
        }

        return $result['envelope'];
    }

    /**
     * Expire overdue active envelopes and send due signer reminders.
     *
     * @return array{expired: int, reminded: int}
     */
    public function processDue(int $maxReminders = 1000, ?string $tenantFilter = null, ?CarbonImmutable $now = null): array
    {
        $referenceNow = ($now ?? CarbonImmutable::now('UTC'))->setTimezone('UTC');
        $expiredCount = 0;
        $remindedCount = 0;

        if (! Schema::hasTable(FormSigningEnvelope::configuredTable()) || ! Schema::hasTable(FormSigningSigner::configuredTable())) {
            return ['expired' => 0, 'reminded' => 0];
        }

        // 1. Expire overdue envelopes atomically.
        $expiredQuery = FormSigningEnvelope::query()
            ->withoutTenantScope()
            ->whereIn('status', FormSigningEnvelope::ACTIVE_STATUSES)
            ->where('expires_at', '<=', $referenceNow->toDateTimeString());

        if ($tenantFilter !== null) {
            $normalized = TenantContext::normalize($tenantFilter);
            $normalized === null ? $expiredQuery->whereNull('tenant_id') : $expiredQuery->where('tenant_id', $normalized);
        }

        $overdueIds = $expiredQuery->pluck('id')->all();
        foreach ($overdueIds as $envelopeId) {
            if (! is_string($envelopeId) || $envelopeId === '') {
                continue;
            }

            $expired = DB::transaction(function () use ($envelopeId, $referenceNow): ?FormSigningEnvelope {
                $locked = FormSigningEnvelope::query()
                    ->withoutTenantScope()
                    ->whereKey($envelopeId)
                    ->lockForUpdate()
                    ->first();

                if (! $locked instanceof FormSigningEnvelope || ! $locked->isActive() || ! $locked->isExpired($referenceNow)) {
                    return null;
                }

                $locked->status = FormSigningEnvelope::STATUS_EXPIRED;
                $locked->envelope_key = FormSigningEnvelope::buildClosedKey($locked->envelope_key, $locked->id);
                $locked->save();

                FormSigningSigner::query()
                    ->withoutTenantScope()
                    ->where('envelope_id', $locked->id)
                    ->whereIn('status', [FormSigningSigner::STATUS_WAITING, FormSigningSigner::STATUS_NOTIFIED, FormSigningSigner::STATUS_VIEWED])
                    ->update([
                        'status' => FormSigningSigner::STATUS_EXPIRED,
                        'selector' => null,
                        'verifier_hash' => null,
                        'updated_at' => $referenceNow->toDateTimeString(),
                    ]);

                $this->auditLog->append(
                    envelope: $locked,
                    type: FormSigningEvent::TYPE_EXPIRED,
                    actorLabel: 'system',
                );

                return $locked;
            });

            if ($expired instanceof FormSigningEnvelope) {
                $expiredCount++;
                Event::dispatch(new EnvelopeExpired(
                    envelopeId: $expired->id,
                    submissionId: $expired->submission_id,
                    envelopeKey: $expired->baseEnvelopeKey(),
                    expiredAt: $referenceNow->toIso8601String(),
                    tenantId: $expired->tenant_id,
                ));
            }
        }

        // 2. Send due reminders for active signers honoring quiet hours and per-envelope reminder max.
        $quietHours = $this->defaultQuietHours();
        $activeSignersQuery = FormSigningSigner::query()
            ->withoutTenantScope()
            ->whereIn('status', FormSigningSigner::ACTIONABLE_STATUSES)
            ->with(['envelope' => static fn (BelongsTo $query): BelongsTo => $query->withoutGlobalScope('tenant')]);

        if ($tenantFilter !== null) {
            $normalized = TenantContext::normalize($tenantFilter);
            $normalized === null ? $activeSignersQuery->whereNull('tenant_id') : $activeSignersQuery->where('tenant_id', $normalized);
        }

        $activeSignersQuery->chunkById(200, function (EloquentCollection $signers) use (
            $maxReminders,
            $referenceNow,
            $quietHours,
            &$remindedCount,
        ): bool {
            foreach ($signers as $signer) {
                if ($remindedCount >= $maxReminders) {
                    return false;
                }

                $envelope = $signer->envelope;
                if (! $envelope instanceof FormSigningEnvelope || $envelope->status !== FormSigningEnvelope::STATUS_IN_PROGRESS || $envelope->isExpired($referenceNow)) {
                    continue;
                }

                if ($signer->order !== $envelope->current_order) {
                    continue;
                }

                $form = $this->resolveFormForEnvelope($envelope);
                $definition = $form !== null ? $this->resolveEnvelopeDefinition($form, $envelope->baseEnvelopeKey()) : null;
                $every = $definition?->getReminderEvery();
                $max = $definition?->getReminderMax() ?? 0;

                if ($every === null || $max <= 0 || $signer->reminder_count >= $max) {
                    continue;
                }

                $anchor = $signer->last_reminded_at ?? $signer->notified_at;
                if ($anchor === null || $anchor->add($every)->greaterThan($referenceNow)) {
                    continue;
                }

                if ($quietHours !== null && $quietHours->isQuietAt($referenceNow, $this->defaultTimezone())) {
                    continue;
                }

                $email = $this->safeDecryptEmail($signer);
                if ($email === null) {
                    continue;
                }

                $formKey = $form->id();
                if ($this->suppressions->isHashSuppressed(SuppressionList::hashEmail($email), FormNotificationLog::CATEGORY_TRANSACTIONAL, $formKey, $envelope->tenant_id)) {
                    continue;
                }

                /** @var array{signer: FormSigningSigner, rawToken: string}|null $updated */
                $updated = DB::transaction(function () use ($envelope, $signer, $referenceNow, $max): ?array {
                    $lockedEnvelope = FormSigningEnvelope::query()
                        ->withoutTenantScope()
                        ->whereKey($envelope->id)
                        ->lockForUpdate()
                        ->first();

                    $lockedSigner = FormSigningSigner::query()
                        ->withoutTenantScope()
                        ->whereKey($signer->id)
                        ->first();

                    if (
                        ! $lockedEnvelope instanceof FormSigningEnvelope
                        || ! $lockedSigner instanceof FormSigningSigner
                        || $lockedEnvelope->status !== FormSigningEnvelope::STATUS_IN_PROGRESS
                        || ! $lockedSigner->isActionable()
                        || $lockedSigner->reminder_count >= $max
                    ) {
                        return null;
                    }

                    $token = ResumeToken::generate();
                    $lockedSigner->selector = $token->selector;
                    $lockedSigner->verifier_hash = $token->verifierHash;
                    $lockedSigner->token_expires_at = $this->computeTokenExpiry($lockedEnvelope, $referenceNow);
                    $lockedSigner->reminder_count = $lockedSigner->reminder_count + 1;
                    $lockedSigner->last_reminded_at = $referenceNow;
                    $lockedSigner->save();

                    $this->auditLog->append(
                        envelope: $lockedEnvelope,
                        type: FormSigningEvent::TYPE_REMINDED,
                        signer: $lockedSigner,
                        actorLabel: 'system',
                        meta: ['reminder_count' => $lockedSigner->reminder_count],
                    );

                    return [
                        'signer' => $lockedSigner,
                        'rawToken' => $token->raw(),
                    ];
                });

                if ($updated !== null) {
                    $this->sendInviteEmail($form, $envelope, $definition, $updated['signer'], $updated['rawToken'], isReminder: true);
                    $remindedCount++;

                    Event::dispatch(new SignerReminded(
                        envelopeId: $envelope->id,
                        signerId: $updated['signer']->id,
                        role: $updated['signer']->role,
                        reminderCount: $updated['signer']->reminder_count,
                        remindedAt: $referenceNow->toIso8601String(),
                        tenantId: $envelope->tenant_id,
                    ));
                }
            }

            return true;
        });

        Log::info('form_builder.signing.processed_due', [
            'expired' => $expiredCount,
            'reminded' => $remindedCount,
            'has_tenant_filter' => $tenantFilter !== null && $tenantFilter !== '',
        ]);

        return [
            'expired' => $expiredCount,
            'reminded' => $remindedCount,
        ];
    }

    public function hasActiveEnvelope(string $submissionId, ?string $tenantId = null): bool
    {
        if (! Schema::hasTable(FormSigningEnvelope::configuredTable())) {
            return false;
        }

        return FormSigningEnvelope::query()
            ->forTenant($tenantId)
            ->where('submission_id', $submissionId)
            ->whereIn('status', FormSigningEnvelope::ACTIVE_STATUSES)
            ->exists();
    }

    public function signingUrl(string $formKey, #[SensitiveParameter] string $rawToken): string
    {
        if ($this->container->bound('router') && $this->container->make('router')->has('form-builder.signing.start')) {
            return URL::route('form-builder.signing.start', [
                'formKey' => $formKey,
                'token' => $rawToken,
            ]);
        }

        $prefix = $this->config->get('form-builder.route_prefix', '_form-builder');
        $cleanPrefix = is_string($prefix) ? trim($prefix, '/') : '_form-builder';

        return URL::to('/'.$cleanPrefix.'/'.rawurlencode($formKey).'/sign/'.rawurlencode($rawToken));
    }

    public function resolveConsentText(): string
    {
        $key = $this->config->get('form-builder.signing.consent_text_key', 'form-builder::signing.consent');
        if (is_string($key) && $this->container->bound('translator')) {
            $translated = $this->container->make('translator')->get($key);
            if (is_string($translated) && $translated !== '' && $translated !== $key) {
                return $translated;
            }
        }

        return self::DEFAULT_CONSENT_TEXT;
    }

    /**
     * @return array{0: FormSigningEnvelope, 1: FormSigningSigner, 2: FormSubmission, 3: SigningEnvelope|null}
     */
    private function lockAndAssertActionable(
        FormSigningSigner $signer,
        AbstractForm $form,
        string $expectedContentHash,
        Request $request,
        bool $otpVerified,
        CarbonImmutable $now,
    ): array {
        $lockedEnvelope = FormSigningEnvelope::query()
            ->withoutTenantScope()
            ->whereKey($signer->envelope_id)
            ->lockForUpdate()
            ->firstOrFail();

        $lockedSigner = FormSigningSigner::query()
            ->withoutTenantScope()
            ->whereKey($signer->id)
            ->firstOrFail();

        // (a) Verify session selector binding matches active stored selector.
        if (! $request->hasSession()) {
            throw new FormBuilderException('A valid signing session is required.', FormErrorCode::Forbidden->value, 403);
        }
        $sessionSelector = $request->session()->get(self::sessionKey($lockedSigner->id));
        if (! is_string($sessionSelector) || ! is_string($lockedSigner->selector) || ! hash_equals($lockedSigner->selector, $sessionSelector)) {
            throw new FormBuilderException('This signing session is invalid or has been replaced.', FormErrorCode::Forbidden->value, 403);
        }

        // (b) Verify authenticated user match for user-bound signers.
        if ($lockedSigner->user_type !== null && $lockedSigner->user_id !== null) {
            $user = $request->user();
            if (! $user instanceof Authenticatable) {
                throw new FormBuilderException('Authentication is required for this signer role.', FormErrorCode::Unauthenticated->value, 401);
            }
            $identity = AbilityApproverResolver::actorIdentity($user);
            if (! hash_equals($lockedSigner->user_type, $identity['type']) || ! hash_equals($lockedSigner->user_id, $identity['id'])) {
                throw new FormBuilderException('You are not authorized to sign as this recipient.', FormErrorCode::Forbidden->value, 403);
            }
        }

        // Expiry check before state mismatch.
        if ($lockedEnvelope->status === FormSigningEnvelope::STATUS_EXPIRED || $lockedEnvelope->isExpired($now) || $lockedSigner->isTokenExpired($now)) {
            throw new FormBuilderException('This signing request has expired.', FormErrorCode::EnvelopeExpired->value, 410);
        }

        // (c) Verify envelope status, signer status, and sequential turn order.
        if (
            $lockedEnvelope->status !== FormSigningEnvelope::STATUS_IN_PROGRESS
            || ! $lockedSigner->isActionable()
            || $lockedSigner->order !== $lockedEnvelope->current_order
        ) {
            throw new FormBuilderException('This signing document is no longer available for signing.', FormErrorCode::EnvelopeChanged->value, 409);
        }

        // Content hash integrity check.
        if (! hash_equals(strtolower($lockedEnvelope->content_hash), strtolower($expectedContentHash))) {
            throw new FormBuilderException('This document changed since your signing session started.', FormErrorCode::EnvelopeChanged->value, 409);
        }

        $submission = FormSubmission::query()
            ->withoutTenantScope()
            ->whereKey($lockedEnvelope->submission_id)
            ->firstOrFail();

        $definition = $this->resolveEnvelopeDefinition($form, $lockedEnvelope->baseEnvelopeKey());

        // (e) Require E05 OTP verification when configured on the envelope.
        if ($definition?->getVerificationChannel() !== null && ! $otpVerified) {
            throw new FormBuilderException(
                'Signer verification is required before completing this action.',
                FormErrorCode::VerificationRequired->value,
                403,
            );
        }

        return [$lockedEnvelope, $lockedSigner, $submission, $definition];
    }

    /**
     * Advance `current_order` across parallel/sequential signer groups, issuing fresh tokens for the next order.
     *
     * @param  list<FormSigningSigner>  $signers
     * @return array{toNotify: list<array{signer: FormSigningSigner, rawToken: string}>, completed: bool}
     */
    private function advanceEnvelopeLocked(FormSigningEnvelope $envelope, array $signers, CarbonImmutable $now): array
    {
        $pendingOrders = [];
        foreach ($signers as $signer) {
            if (in_array($signer->status, [FormSigningSigner::STATUS_WAITING, FormSigningSigner::STATUS_NOTIFIED, FormSigningSigner::STATUS_VIEWED], true)) {
                $pendingOrders[] = $signer->order;
            }
        }

        if ($pendingOrders === []) {
            $envelope->status = FormSigningEnvelope::STATUS_COMPLETED;
            $envelope->completed_at = $now;
            $envelope->save();

            $this->auditLog->append(
                envelope: $envelope,
                type: FormSigningEvent::TYPE_COMPLETED,
                actorLabel: 'system',
            );

            return ['toNotify' => [], 'completed' => true];
        }

        $nextOrder = min($pendingOrders);
        $envelope->current_order = $nextOrder;
        $envelope->save();

        $toNotify = [];
        foreach ($signers as $signer) {
            if ($signer->order !== $nextOrder || $signer->status !== FormSigningSigner::STATUS_WAITING) {
                continue;
            }

            $token = ResumeToken::generate();
            $signer->selector = $token->selector;
            $signer->verifier_hash = $token->verifierHash;
            $signer->token_expires_at = $this->computeTokenExpiry($envelope, $now);
            $signer->status = FormSigningSigner::STATUS_NOTIFIED;
            $signer->notified_at = $now;
            $signer->save();

            $this->auditLog->append(
                envelope: $envelope,
                type: FormSigningEvent::TYPE_NOTIFIED,
                signer: $signer,
                actorLabel: 'system',
                meta: ['order' => $signer->order],
            );

            $toNotify[] = [
                'signer' => $signer,
                'rawToken' => $token->raw(),
            ];
        }

        return ['toNotify' => $toNotify, 'completed' => false];
    }

    private function finalizeCompletedEnvelope(
        FormSigningEnvelope $envelope,
        FormSubmission $submission,
        AbstractForm $form,
        ?SigningEnvelope $definition,
    ): void {
        $finalDocumentId = null;
        $documentKey = $definition?->getDocumentKey();
        if ($documentKey !== null) {
            $template = $this->documents->resolveTemplate($form, $documentKey);
            if ($template !== null) {
                try {
                    $finalDoc = $this->documents->generateSynchronously(
                        form: $form,
                        submission: $submission,
                        template: $template,
                        envelopeId: $envelope->id,
                        kind: FormGeneratedDocument::KIND_TEMPLATE,
                    );
                    $envelope->final_document_id = $finalDoc->id;
                    $envelope->save();
                    $finalDocumentId = $finalDoc->id;
                } catch (Throwable $exception) {
                    Log::error('form_builder.signing.final_document_failed', [
                        'envelope_id' => $envelope->id,
                        'submission_id' => $submission->id,
                        'exception' => $exception::class,
                    ]);
                }
            }
        }

        $certDocumentId = null;
        try {
            $cert = $this->certificates->generate(
                envelope: $envelope,
                submission: $submission,
                label: $definition?->getLabel(),
                submissionTimezone: $form->getConfig()->getTimezone(),
            );
            $certDocumentId = $cert->id;
        } catch (Throwable $exception) {
            Log::error('form_builder.signing.certificate_failed', [
                'envelope_id' => $envelope->id,
                'submission_id' => $submission->id,
                'exception' => $exception::class,
            ]);
        }

        Event::dispatch(new EnvelopeCompleted(
            envelopeId: $envelope->id,
            submissionId: $submission->id,
            envelopeKey: $envelope->baseEnvelopeKey(),
            completedAt: ($envelope->completed_at ?? CarbonImmutable::now('UTC'))->toIso8601String(),
            finalDocumentId: $finalDocumentId,
            certificateDocumentId: $certDocumentId,
            tenantId: $envelope->tenant_id,
        ));
    }

    private function sendInviteEmail(
        ?AbstractForm $form,
        FormSigningEnvelope $envelope,
        ?SigningEnvelope $definition,
        FormSigningSigner $signer,
        #[SensitiveParameter] string $rawToken,
        bool $isReminder,
    ): void {
        if ($this->faking) {
            return;
        }

        $email = $this->safeDecryptEmail($signer);
        if ($email === null) {
            return;
        }

        $formKey = $form?->id() ?? $this->resolveFormKeyForEnvelope($envelope);
        if ($this->suppressions->isHashSuppressed(SuppressionList::hashEmail($email), FormNotificationLog::CATEGORY_TRANSACTIONAL, $formKey, $envelope->tenant_id)) {
            return;
        }

        $url = $this->signingUrl($formKey, $rawToken);
        $expiresAt = $signer->token_expires_at ?? $envelope->expires_at;
        $mailable = new SigningInviteMail(
            envelopeLabel: $definition?->getLabel() ?? $envelope->baseEnvelopeKey(),
            signerRole: $signer->role,
            signingUrl: $url,
            expiresAt: $expiresAt,
            isReminder: $isReminder,
        );

        /** @var MailFactory $mail */
        $mail = $this->container->make(MailFactory::class);
        $mail->to($email)->queue($mailable);
    }

    private function computeTokenExpiry(FormSigningEnvelope $envelope, CarbonImmutable $now): CarbonImmutable
    {
        $rawDays = $this->config->get('form-builder.signing.link_ttl_days', 14);
        $ttlDays = is_numeric($rawDays) && (int) $rawDays > 0 ? (int) $rawDays : 14;
        $candidate = $now->addDays($ttlDays);

        return $candidate->greaterThan($envelope->expires_at) ? $envelope->expires_at : $candidate;
    }

    private function resolveFormForEnvelope(FormSigningEnvelope $envelope): ?AbstractForm
    {
        $submission = FormSubmission::query()
            ->withoutTenantScope()
            ->whereKey($envelope->submission_id)
            ->first();

        if (! $submission instanceof FormSubmission) {
            return null;
        }

        try {
            if ($submission->form_class !== null && $submission->form_class !== '') {
                return $submission->form();
            }

            if ($this->registry->hasForm($submission->form_key)) {
                return $this->registry->resolve($submission->form_key);
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    private function resolveFormKeyForEnvelope(FormSigningEnvelope $envelope): string
    {
        $formKey = FormSubmission::query()
            ->withoutTenantScope()
            ->whereKey($envelope->submission_id)
            ->value('form_key');

        return is_string($formKey) && $formKey !== '' ? $formKey : 'form';
    }

    public function resolveEnvelopeDefinition(AbstractForm $form, string $envelopeKey): ?SigningEnvelope
    {
        $baseKey = FormSigningEnvelope::stripClosedSuffix($envelopeKey);
        $envelopes = $this->resolveSigningEnvelopesConfig($form->getConfig());
        if ($envelopes === null) {
            return null;
        }

        foreach ($envelopes as $item) {
            if ($item instanceof SigningEnvelope && $item->getKey() === $baseKey) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function resolveSigningEnvelopesConfig(object $config): ?array
    {
        if (! method_exists($config, 'getSigningEnvelopes')) {
            return null;
        }

        $envelopes = $config->getSigningEnvelopes();

        return is_array($envelopes) ? $envelopes : null;
    }

    /**
     * @return list<string>
     */
    private function collectSignerFieldPaths(AbstractForm $form): array
    {
        $paths = [];
        $this->walkSignerFieldPaths($form->resolvedSchema(), null, $paths);

        return array_values(array_unique($paths));
    }

    /**
     * Validate and sanitize submitted signing values strictly against the fields assigned
     * to `$role` (and editable/visible) in `$form->resolvedSchema()`.
     *
     * @param  array<string, mixed>  $submittedValues
     * @param  array<string, mixed>  $existingPayload
     * @return array<string, mixed>
     */
    private function validateAndSanitizeSignerValues(
        AbstractForm $form,
        string $role,
        array $submittedValues,
        array $existingPayload,
        Request $request,
        ?string $tenantId,
    ): array {
        $nodes = $form->resolvedSchema();
        $authContext = [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        /** @var array<string, NodeContract> $allowedFields */
        $allowedFields = [];
        $this->walkEditableSignerFieldsForRole($nodes, $role, $authContext, null, false, false, $allowedFields);

        $flattened = $this->flattenAndAssertAllowedSignerValues($submittedValues, $allowedFields);

        if ($allowedFields === []) {
            return [];
        }

        // Verify ownership for any temp upload tokens submitted on signer FileUpload fields.
        $this->verifySignerUploadTokens($flattened, $allowedFields, $existingPayload, $form, $request, $tenantId);

        $validationInput = $existingPayload;
        foreach ($flattened as $path => $value) {
            PathResolver::set($validationInput, $path, $value);
        }

        $validator = $this->container->bound(FormValidator::class)
            ? $this->container->make(FormValidator::class)
            : new FormValidator(container: $this->container);

        $validation = $validator->validate(
            nodes: $nodes,
            data: $validationInput,
            formId: $form->id(),
            formMessages: $form->messages(),
            originalState: $existingPayload,
            context: $authContext,
            onlyKeys: array_keys($allowedFields),
            bailByDefault: $form->getConfig()->bailsByDefault(),
            isSubmit: true,
            computedVariables: $form->getConfig()->getComputedVariables(),
            today: CarbonImmutable::now($form->getConfig()->getTimezone())->toDateString(),
            formSoftRules: $form->softRules(),
            formSoftMessages: $form->softMessages(),
            formActionableMessages: $form->actionableMessages(),
            softValidationMode: $form->getConfig()->getSoftValidationMode(),
        );

        if (! $validation['valid']) {
            throw new FormBuilderException(
                'The submitted signing values failed validation.',
                FormErrorCode::ValidationFailed->value,
                422,
                details: ['errors' => $validation['errors']],
            );
        }

        /** @var array<string, mixed> $clean */
        $clean = [];
        foreach (array_keys($flattened) as $allowedPath) {
            if (PathResolver::exists($validation['data'], $allowedPath)) {
                $clean[$allowedPath] = PathResolver::get($validation['data'], $allowedPath);
            }
        }

        return $clean;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  array<string, NodeContract>  $allowedFields
     * @return array<string, mixed>
     */
    private function flattenAndAssertAllowedSignerValues(array $values, array $allowedFields, string $prefix = ''): array
    {
        $forbiddenSegments = ['__proto__', 'constructor', 'prototype'];
        /** @var array<string, mixed> $flattened */
        $flattened = [];

        foreach ($values as $key => $value) {
            if (! is_string($key) || $key === '') {
                throw new FormBuilderException(
                    'Signing field keys must be non-empty strings.',
                    FormErrorCode::ValidationFailed->value,
                    422,
                );
            }

            foreach (explode('.', $key) as $segment) {
                if ($segment === '' || in_array($segment, $forbiddenSegments, true)) {
                    throw new FormBuilderException(
                        "Field [{$key}] is not allowed for signing.",
                        FormErrorCode::ValidationFailed->value,
                        422,
                        details: ['field' => $key],
                    );
                }
            }

            $fullPath = $prefix === '' ? $key : $prefix.'.'.$key;
            if (array_key_exists($fullPath, $allowedFields)) {
                $flattened[$fullPath] = $value;

                continue;
            }

            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                $nestedPrefix = $fullPath.'.';
                $hasAllowedDescendant = false;
                foreach (array_keys($allowedFields) as $allowedPath) {
                    if (str_starts_with($allowedPath, $nestedPrefix)) {
                        $hasAllowedDescendant = true;

                        break;
                    }
                }

                if ($hasAllowedDescendant) {
                    $flattened = [...$flattened, ...$this->flattenAndAssertAllowedSignerValues($value, $allowedFields, $fullPath)];

                    continue;
                }
            }

            throw new FormBuilderException(
                "Field [{$fullPath}] is not assigned to this signer role or cannot be edited.",
                FormErrorCode::ValidationFailed->value,
                422,
                details: ['field' => $fullPath],
            );
        }

        return $flattened;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, NodeContract>  $allowedFields
     */
    private function walkEditableSignerFieldsForRole(
        array $nodes,
        string $role,
        array $authContext,
        ?string $prefix,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        array &$allowedFields,
    ): void {
        foreach ($nodes as $node) {
            $cannotSee = $ancestorCannotSee || ! CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext);
            $cannotEdit = $ancestorCannotEdit || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext);

            if ($node instanceof Repeater || $node instanceof BlockBuilder) {
                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->walkEditableSignerFieldsForRole(
                    nodes: $node->getChildren(),
                    role: $role,
                    authContext: $authContext,
                    prefix: $nextPrefix,
                    ancestorCannotSee: $cannotSee,
                    ancestorCannotEdit: $cannotEdit,
                    allowedFields: $allowedFields,
                );

                continue;
            }

            if (! method_exists($node, 'getSignerRole') || $node->getSignerRole() !== $role) {
                continue;
            }

            if ($cannotSee || $cannotEdit) {
                continue;
            }

            if (method_exists($node, 'isReadonly') && $node->isReadonly()) {
                continue;
            }

            if (method_exists($node, 'isDisabled') && $node->isDisabled()) {
                continue;
            }

            $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            if ($path !== '') {
                $allowedFields[$path] = $node;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $flattened
     * @param  array<string, NodeContract>  $allowedFields
     * @param  array<string, mixed>  $existingPayload
     */
    private function verifySignerUploadTokens(
        array $flattened,
        array $allowedFields,
        array $existingPayload,
        AbstractForm $form,
        Request $request,
        ?string $tenantId,
    ): void {
        $tokensToCheck = [];
        foreach ($flattened as $path => $value) {
            $field = $allowedFields[$path] ?? null;
            if (! $field instanceof FileUpload) {
                continue;
            }

            $existingValue = PathResolver::get($existingPayload, $path);
            $extracted = [];
            $this->collectStrictSignerUploadTokens($value, $existingValue, $field->isMultiple(), $path, $extracted);
            foreach ($extracted as $token) {
                $tokensToCheck[] = ['path' => $path, 'token' => $token];
            }
        }

        if ($tokensToCheck === []) {
            return;
        }

        $ownerKey = ContextSigner::resolveOwnerKey($request);
        $tempUploads = $this->container->bound(TempUploadStore::class)
            ? $this->container->make(TempUploadStore::class)
            : new TempUploadStore($this->container);

        foreach ($tokensToCheck as $item) {
            try {
                $meta = $tempUploads->find($item['token'], $ownerKey, $form->id(), $tenantId);
            } catch (InvalidUploadTokenException) {
                throw new FormBuilderException(
                    'The uploaded file token is invalid or does not belong to this signing session.',
                    FormErrorCode::ValidationFailed->value,
                    422,
                    details: ['errors' => [$item['path'] => ['The uploaded file token is invalid or expired.']]],
                );
            }

            $storedFieldPath = is_string($meta['fieldPath'] ?? null) ? $meta['fieldPath'] : '';
            if ($storedFieldPath === '' || ! hash_equals($item['path'], $storedFieldPath)) {
                throw new FormBuilderException(
                    'The uploaded file does not match this field.',
                    FormErrorCode::ValidationFailed->value,
                    422,
                    details: ['errors' => [$item['path'] => ['The uploaded file does not match this field.']]],
                );
            }
        }
    }

    /**
     * Strictly allowlist every non-null/non-empty value for a signer FileUpload/ImageUpload field:
     * only verified `tmp_<uuid>` strings (or `['token' => 'tmp_<uuid>']` without `disk`/`path` keys)
     * or exact verbatim matches to already-stored values on the submission are accepted.
     *
     * @param  list<string>  $tokens
     */
    private function collectStrictSignerUploadTokens(
        mixed $value,
        mixed $existingValue,
        bool $multiple,
        string $path,
        array &$tokens,
    ): void {
        if ($value === null || $value === '' || $value === []) {
            return;
        }

        if ($this->uploadValuesMatchVerbatim($value, $existingValue)) {
            return;
        }

        $existingEntries = $multiple && is_array($existingValue) && array_is_list($existingValue)
            ? $existingValue
            : [];

        if ($multiple && is_array($value) && array_is_list($value)) {
            foreach ($value as $entry) {
                if ($entry === null || $entry === '' || $entry === []) {
                    continue;
                }

                if ($this->matchesAnyUploadEntryVerbatim($entry, $existingEntries)) {
                    continue;
                }

                $tokens[] = $this->extractVerifiedUploadTokenOrFail($entry, $path);
            }

            return;
        }

        if ($this->matchesAnyUploadEntryVerbatim($value, $existingEntries)) {
            return;
        }

        $tokens[] = $this->extractVerifiedUploadTokenOrFail($value, $path);
    }

    private function extractVerifiedUploadTokenOrFail(mixed $entry, string $path): string
    {
        if (is_string($entry)) {
            if (preg_match('/\Atmp_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $entry) === 1) {
                return $entry;
            }

            throw $this->invalidUploadEntryException($path);
        }

        if (is_array($entry) && ! array_is_list($entry)) {
            foreach (array_keys($entry) as $key) {
                $normalizedKey = strtolower((string) $key);
                if (in_array($normalizedKey, ['disk', 'path', 'storedpath', 'stored_path'], true)) {
                    throw $this->invalidUploadEntryException($path);
                }
            }

            $token = $entry['token'] ?? null;
            if (is_string($token) && preg_match('/\Atmp_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $token) === 1) {
                return $token;
            }
        }

        throw $this->invalidUploadEntryException($path);
    }

    /**
     * @param  list<mixed>  $existingEntries
     */
    private function matchesAnyUploadEntryVerbatim(mixed $candidate, array $existingEntries): bool
    {
        foreach ($existingEntries as $existing) {
            if ($this->uploadValuesMatchVerbatim($candidate, $existing)) {
                return true;
            }
        }

        return false;
    }

    private function uploadValuesMatchVerbatim(mixed $candidate, mixed $existing): bool
    {
        if (! is_array($candidate) || ! is_array($existing)) {
            return $candidate === $existing;
        }

        if (count($candidate) !== count($existing)) {
            return false;
        }

        foreach ($candidate as $key => $value) {
            if (! array_key_exists($key, $existing)) {
                return false;
            }

            if (! $this->uploadValuesMatchVerbatim($value, $existing[$key])) {
                return false;
            }
        }

        return true;
    }

    private function invalidUploadEntryException(string $path): FormBuilderException
    {
        return new FormBuilderException(
            'Only verified temporary upload tokens or unchanged existing files may be submitted.',
            FormErrorCode::ValidationFailed->value,
            422,
            details: ['errors' => [$path => ['Invalid file reference submitted.']]],
        );
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  list<string>  $paths
     */
    private function walkSignerFieldPaths(array $nodes, ?string $prefix, array &$paths): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Repeater || $node instanceof BlockBuilder) {
                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->walkSignerFieldPaths($node->getChildren(), $nextPrefix, $paths);

                continue;
            }

            if (method_exists($node, 'getSignerRole')) {
                $role = $node->getSignerRole();
                $name = $node->getName();
                if (is_string($role) && $role !== '' && $name !== '') {
                    $paths[] = CapabilityAllowlistCollector::joinPath($prefix, $name);
                }
            }
        }
    }

    private function safeDecryptEmail(FormSigningSigner $signer): ?string
    {
        try {
            $raw = $signer->getAttribute('email');
            if (! is_string($raw)) {
                return null;
            }

            $trimmed = trim($raw);

            return $trimmed !== '' && filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false ? $trimmed : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function describeActor(?Authenticatable $actor): string
    {
        if (! $actor instanceof Authenticatable) {
            return 'system';
        }

        $email = $actor instanceof Model ? $actor->getAttribute('email') : null;
        if (is_string($email) && filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false) {
            return GuestResumeService::maskEmail(trim($email));
        }

        $id = $actor->getAuthIdentifier();

        return 'User #'.($id !== null ? (string) $id : 'unknown');
    }

    private function truncateUserAgent(?string $userAgent): ?string
    {
        if ($userAgent === null || trim($userAgent) === '') {
            return null;
        }

        return mb_substr(trim($userAgent), 0, 512, 'UTF-8');
    }

    private function defaultQuietHours(): ?QuietHours
    {
        $raw = $this->config->get('form-builder.reminders.quiet_hours', ['from' => '21:00', 'to' => '08:00']);
        if (! is_array($raw)) {
            return null;
        }

        /** @var array{from?: mixed, to?: mixed} $raw */
        return QuietHours::fromConfig($raw);
    }

    private function defaultTimezone(): string
    {
        $tz = $this->config->get('form-builder.reminders.default_timezone')
            ?? $this->config->get('app.timezone', 'UTC');

        return is_string($tz) && trim($tz) !== '' ? trim($tz) : 'UTC';
    }
}
