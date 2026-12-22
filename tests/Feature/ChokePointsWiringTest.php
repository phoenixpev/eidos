<?php

declare(strict_types=1);

use Eidos\Forms\Access\FormAccess;
use Eidos\Forms\Access\InvitationAccessGate;
use Eidos\Forms\Access\InvitationManager;
use Eidos\Forms\Access\Models\FormInvitation;
use Eidos\Forms\Access\Models\FormSubmissionClaim;
use Eidos\Forms\Access\OnePerEmailConstraint;
use Eidos\Forms\Access\PasswordAccessGate;
use Eidos\Forms\BotDetection\BotClientDescriptor;
use Eidos\Forms\BotDetection\BotDetectionContext;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\BotDetection\BotVerdict;
use Eidos\Forms\BotDetection\BotVerificationRequest;
use Eidos\Forms\Contracts\BotDetectorContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\ModeratorContract;
use Eidos\Forms\Contracts\SmsSenderContract;
use Eidos\Forms\Contracts\VerificationChannelContract;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Jobs\RunRetentionJob;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Moderation\ModerationInput;
use Eidos\Forms\Moderation\ModerationResult;
use Eidos\Forms\Privacy\Dsr\SubjectNormalizer;
use Eidos\Forms\Privacy\Masking\MaskedValue;
use Eidos\Forms\Privacy\Masking\RevealService;
use Eidos\Forms\Privacy\Models\FormRetentionRun;
use Eidos\Forms\Privacy\PrivacyDefaultsResolver;
use Eidos\Forms\Privacy\PrivacyManager;
use Eidos\Forms\Privacy\Sensitivity;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\FormLinter;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Verification\Models\FormVerification;
use Eidos\Forms\Verification\SmsMessage;
use Eidos\Forms\Verification\SmsSendResult;
use Eidos\Forms\Verification\VerificationMessage;
use Eidos\Forms\Verification\VerificationService;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Hash;

function cpRequest(string $path = '/cp-test', string $method = 'GET', ?TestUser $user = null, array $data = []): Request
{
    $req = Request::create($path, $method, $data);
    $session = new Store('test', new ArraySessionHandler(120), 'sess_cp_'.($user?->id ?? 'guest'));
    $session->start();
    $req->setLaravelSession($session);
    if ($user !== null) {
        $req->setUserResolver(static fn (): TestUser => $user);
    }

    return $req;
}

final class CpInheritedPrivacyForm extends AbstractForm
{
    public function id(): string
    {
        return 'cp-inherited-privacy';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/cp-inherited-privacy', 'POST');
    }

    public function schema(): array
    {
        return [
            Section::make('Sensitive')->pii(PiiCategory::GovernmentId)->schema([
                TextInput::make('tax_id')->label('Tax ID'),
                TextInput::make('public_note')->label('Public Note')->notPii(),
            ]),
            Repeater::make('contacts')->schema([
                TextInput::make('ssn')->label('SSN')->pii(PiiCategory::GovernmentId),
            ]),
            BlockBuilder::make('blocks')->blocks([
                Block::make('secret')->schema([
                    TextInput::make('id_number')->label('ID Number')->pii(PiiCategory::GovernmentId),
                ]),
            ]),
            FileUpload::make('id_doc')->label('ID Document')->pii(PiiCategory::GovernmentId),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return FormSubmissionResult::stayAndRehydrate(
            initialValues: [
                'tax_id' => '123-45-6789',
                'public_note' => 'Visible',
                'contacts' => [['ssn' => '999-88-7777']],
                'blocks' => [['type' => 'secret', 'data' => ['id_number' => 'AB-123456789']]],
                'id_doc' => ['name' => 'passport.pdf', 'mime' => 'application/pdf', 'size' => 2048],
            ],
        );
    }
}

final class CpComparisonForm extends AbstractForm
{
    public function id(): string
    {
        return 'cp-comparison';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/cp-comparison', 'POST')->mode(FormMode::Comparison);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->notPii(),
            TextInput::make('email_masked')
                ->label('Email')
                ->pii(PiiCategory::Email)
                ->encrypted(false)
                ->redacted(false)
                ->sensitive(false)
                ->masked(),
            TextInput::make('email_derived_redacted')
                ->label('Email Derived')
                ->pii(PiiCategory::Email)
                ->masked(),
            TextInput::make('code_masked_only')
                ->label('Code')
                ->masked(),
            TextInput::make('explicit_redacted_masked')
                ->label('Explicit Redacted')
                ->redacted()
                ->masked(),
            TextInput::make('gov_id_sensitive')
                ->label('Gov ID')
                ->pii(PiiCategory::GovernmentId),
        ];
    }

    public function originalValues(): array
    {
        return [
            'title' => 'Old',
            'email_masked' => 'alice@example.com',
            'email_derived_redacted' => 'old-derived@example.com',
            'code_masked_only' => 'OLD-123456',
            'explicit_redacted_masked' => 'SECRET-OLD',
            'gov_id_sensitive' => 'GOV-OLD-1111',
        ];
    }

    public function proposedValues(): array
    {
        return [
            'title' => 'New',
            'email_masked' => 'bob@example.com',
            'email_derived_redacted' => 'new-derived@example.com',
            'code_masked_only' => 'NEW-654321',
            'explicit_redacted_masked' => 'SECRET-NEW',
            'gov_id_sensitive' => 'GOV-NEW-2222',
        ];
    }

    public function handle(mixed $data): mixed
    {
        return null;
    }
}

final class CpLockedForm extends AbstractForm
{
    public function id(): string
    {
        return 'cp-locked';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/cp-locked', 'POST')
            ->access(new PasswordAccessGate(Hash::make('secret-pass')));
    }

    public function schema(): array
    {
        return [
            TextInput::make('hidden_field_name')->label('Secret'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return null;
    }
}

final class CpAtomicRollbackForm extends AbstractForm
{
    public static bool $shouldThrow = true;

    public function id(): string
    {
        return 'cp-atomic-rollback';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/cp-atomic-rollback', 'POST')
            ->storeSubmissions()
            ->access(new InvitationAccessGate, new OnePerEmailConstraint('email'));
    }

    public function schema(): array
    {
        return [
            TextInput::make('email')->label('Email')->required()->email()->verify('email'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        if (self::$shouldThrow) {
            throw new RuntimeException('Downstream failure');
        }

        return $data;
    }
}

final class CpBotDraftsForm extends AbstractForm
{
    public function id(): string
    {
        return 'cp-bot-drafts';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/cp-bot-drafts', 'POST')
            ->drafts()
            ->botDetection(static function (BotDetectionStack $stack): void {
                $stack->use('cp_draft_bot');
            });
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

it('preserves custom Bot/SMS/Verification/Moderation drivers and PrivacyManager hooks across Octane forgetScopedInstances()', function (): void {
    config()->set('form-builder.bot_detection.detectors.cp_bot', ['driver' => 'cp_bot']);

    $registry = $this->app->make(FormBuilderRegistry::class);

    $registry->registerBotDetector('cp_bot', static fn (): BotDetectorContract => new class implements BotDetectorContract
    {
        public function name(): string
        {
            return 'cp_bot';
        }

        public function driver(): string
        {
            return 'cp_bot';
        }

        public function isLocal(): bool
        {
            return true;
        }

        public function verify(BotVerificationRequest $request, BotDetectionContext $context): BotVerdict
        {
            return BotVerdict::pass('cp_bot', 'cp_bot', 1.0);
        }

        public function clientDescriptor(BotDetectionContext $context): ?BotClientDescriptor
        {
            return null;
        }
    });

    $registry->registerSmsDriver('cp_sms', static fn (): SmsSenderContract => new class implements SmsSenderContract
    {
        public function send(SmsMessage $message): SmsSendResult
        {
            return new SmsSendResult(ok: true, providerId: 'cp-1');
        }
    });

    $registry->registerVerificationChannel('cp_chan', static fn (): VerificationChannelContract => new class implements VerificationChannelContract
    {
        public function name(): string
        {
            return 'cp_chan';
        }

        public function normalize(string $value, FieldContract $field): string
        {
            return strtolower(trim($value));
        }

        public function mask(string $normalized): string
        {
            return '***';
        }

        public function validateTarget(string $normalized, FieldContract $field): ?string
        {
            return null;
        }

        public function send(VerificationMessage $message): void {}
    });

    $registry->registerModerator('cp_mod', static fn (): ModeratorContract => new class implements ModeratorContract
    {
        public function name(): string
        {
            return 'cp_mod';
        }

        public function isRemote(): bool
        {
            return false;
        }

        public function moderate(ModerationInput $input): ModerationResult
        {
            return ModerationResult::clean();
        }
    });

    $privacy = $this->app->make(PrivacyManager::class);
    $privacy->resolveDefaultsUsing(static fn ($field, Sensitivity $s, array $cats): array => ['remask_after' => 77]);
    $privacy->normaliseIdentifierUsing('custom_id', static fn (string $v): string => 'CP_'.strtoupper(trim($v)));
    $privacy->authorizeRevealUsing(static fn (mixed $viewer, mixed $subject, string $path, array $cats): bool => true);

    $this->app->forgetScopedInstances();

    expect($registry->botDetectionManager()->driver('cp_bot'))->toBeInstanceOf(BotDetectorContract::class)
        ->and($registry->smsManager()->driver('cp_sms'))->toBeInstanceOf(SmsSenderContract::class)
        ->and($registry->verificationManager()->driver('cp_chan'))->toBeInstanceOf(VerificationChannelContract::class)
        ->and($registry->moderationManager()->driver('cp_mod'))->toBeInstanceOf(ModeratorContract::class);

    $normalizer = $this->app->make(SubjectNormalizer::class);
    expect($normalizer->normalise('custom_id', ' abc '))->toBe('CP_ABC');

    $resolver = $this->app->make(PrivacyDefaultsResolver::class);
    $resolved = $resolver->resolve(TextInput::make('tin')->pii(PiiCategory::GovernmentId));
    expect($resolved['remaskAfter'])->toBe(77);

    $reveal = $this->app->make(RevealService::class);
    expect($reveal->canReveal(null, null, 'tin', [PiiCategory::GovernmentId], 'form-builder.reveal', true))->toBeTrue();
});

it('recursively masks repeaters, blocks, comparison mode, file uploads, and post-submit Stay responses while honoring container PII inheritance', function (): void {
    $form = CpInheritedPrivacyForm::make();

    expect($form->getEncryptedPaths())->toContain('tax_id', 'contacts.*.ssn', 'blocks.*.data.id_number', 'id_doc')
        ->and($form->getEncryptedPaths())->not->toContain('public_note')
        ->and($form->getRedactedPaths())->toContain('tax_id', 'contacts.*.ssn', 'blocks.*.data.id_number', 'id_doc')
        ->and($form->getSensitivePaths())->toContain('tax_id', 'contacts.*.ssn', 'blocks.*.data.id_number', 'id_doc')
        ->and($form->getExcludedFromAutosavePaths())->toContain('tax_id', 'contacts.*.ssn', 'blocks.*.data.id_number', 'id_doc');

    $user = TestUser::query()->create(['name' => 'Privacy Viewer', 'email' => 'cp-viewer@test.local']);
    $req = cpRequest('/cp-inherited-privacy', 'GET', $user);
    $form->forRecord($user);

    $serializer = $this->app->make(SchemaSerializer::class);
    $schema = $serializer->serialize($form, $req);
    $taxField = $schema['schema'][0]['children'][0];

    expect($schema['session']['sensitivePaths'])->toContain('tax_id', 'contacts.*.ssn', 'blocks.*.data.id_number', 'id_doc')
        ->and($taxField['excludeFromAutosave'])->toBeTrue()
        ->and($taxField['props']['sensitive'])->toBeTrue();

    // Post-submit Stay re-masks top-level, repeater, block, and FileUpload values with zero plaintext leak.
    $submitForm = CpInheritedPrivacyForm::make();
    $submitSchema = $serializer->serialize($submitForm, cpRequest('/cp-inherited-privacy', 'GET', $user));
    $submitReq = cpRequest('/cp-inherited-privacy', 'POST', $user, [
        'tax_id' => '123-45-6789',
        'public_note' => 'Visible',
    ]);
    $submitReq->headers->set('Accept', 'application/json');
    $submitReq->headers->set('X-Form-Context-Token', (string) $submitSchema['contextToken']);

    $response = $submitForm->submit($submitReq);
    $json = $response->getData(true);
    $initial = $json['initialValues'];

    expect(MaskedValue::isMaskedPayload($initial['tax_id']))->toBeTrue()
        ->and($initial['public_note'])->toBe('Visible')
        ->and(MaskedValue::isMaskedPayload($initial['contacts'][0]['ssn']))->toBeTrue()
        ->and(MaskedValue::isMaskedPayload($initial['blocks'][0]['data']['id_number']))->toBeTrue()
        ->and(MaskedValue::isMaskedPayload($initial['id_doc']))->toBeTrue()
        ->and($initial['id_doc']['display'])->toContain('Hidden file');

    // Comparison mode masks mask-only fields (even with derived redacted=true) while still stripping explicit/encrypted/sensitive fields.
    $comparisonSchema = CpComparisonForm::make()->toInertiaProps(cpRequest('/cp-comparison', 'GET', $user));
    expect(MaskedValue::isMaskedPayload($comparisonSchema['originalValues']['email_masked']))->toBeTrue()
        ->and(MaskedValue::isMaskedPayload($comparisonSchema['proposedValues']['email_masked']))->toBeTrue()
        ->and(MaskedValue::isMaskedPayload($comparisonSchema['originalValues']['email_derived_redacted']))->toBeTrue()
        ->and(MaskedValue::isMaskedPayload($comparisonSchema['proposedValues']['email_derived_redacted']))->toBeTrue()
        ->and(MaskedValue::isMaskedPayload($comparisonSchema['originalValues']['code_masked_only']))->toBeTrue()
        ->and(MaskedValue::isMaskedPayload($comparisonSchema['proposedValues']['code_masked_only']))->toBeTrue()
        ->and($comparisonSchema['originalValues'])->not->toHaveKey('explicit_redacted_masked')
        ->and($comparisonSchema['originalValues'])->not->toHaveKey('gov_id_sensitive')
        ->and($comparisonSchema['proposedValues'])->not->toHaveKey('explicit_redacted_masked')
        ->and($comparisonSchema['proposedValues'])->not->toHaveKey('gov_id_sensitive');

    // Locked form includes empty validation, autosave, and drafts defaults without leaking fields.
    $locked = CpLockedForm::make()->toInertiaProps(cpRequest('/cp-locked', 'GET', $user));
    expect($locked['validation'])->toBeArray()
        ->and($locked['autosave'])->toMatchArray(['enabled' => false, 'pendingRestore' => null])
        ->and($locked['drafts'])->toMatchArray(['enabled' => false, 'availableDrafts' => []])
        ->and($locked['schema'])->toBe([]);
});

it('rolls back OTP consumption, claims, and invitation redemption atomically when handle() throws', function (): void {
    CpAtomicRollbackForm::$shouldThrow = true;
    $user = TestUser::query()->create(['name' => 'Atomic User', 'email' => 'cp-atomic@test.local']);
    $invitation = $this->app->make(InvitationManager::class)->create(
        email: 'alice@example.com',
        maxSubmissions: 1,
        formKey: 'cp-atomic-rollback',
    );

    $getReq = cpRequest('/cp-atomic-rollback', 'GET', $user);
    $getReq->session()->put(
        FormAccess::sessionGrantKey('cp-atomic-rollback', InvitationAccessGate::GATE_KEY, null),
        ['invitation_id' => $invitation->id],
    );

    $form = CpAtomicRollbackForm::make();
    $props = $form->toInertiaProps($getReq);
    $contextToken = (string) $props['contextToken'];
    $payload = ContextSigner::verify($contextToken, $getReq, 'cp-atomic-rollback');

    $verificationService = $this->app->make(VerificationService::class);
    $verification = FormVerification::query()->create([
        'form_key' => 'cp-atomic-rollback',
        'field_path' => 'email',
        'channel' => 'email',
        'target_hash' => $verificationService->blindIndex('email', 'alice@example.com'),
        'target_hint' => 'a•••@example.com',
        'code_hash' => $verificationService->hashCode('123456'),
        'max_attempts' => 5,
        'last_sent_at' => now(),
        'context_fingerprint' => $verificationService->contextFingerprint($payload->idempotencyKey),
        'expires_at' => now()->addMinutes(10),
        'verified_at' => now(),
    ]);
    $otpToken = $verificationService->issueToken($verification, $verificationService->contextFingerprint($payload->idempotencyKey));

    $submitReq = cpRequest('/cp-atomic-rollback', 'POST', $user, [
        'email' => 'alice@example.com',
        '_fb_verifications' => ['email' => $otpToken],
    ]);
    $submitReq->session()->put(
        FormAccess::sessionGrantKey('cp-atomic-rollback', InvitationAccessGate::GATE_KEY, null),
        ['invitation_id' => $invitation->id],
    );
    $submitReq->headers->set('Accept', 'application/json');
    $submitReq->headers->set('X-Form-Context-Token', $contextToken);

    expect(fn () => $form->submit($submitReq))->toThrow(RuntimeException::class, 'Downstream failure');

    expect($verification->fresh()?->consumed_at)->toBeNull()
        ->and(FormSubmissionClaim::query()->count())->toBe(0)
        ->and(FormSubmission::query()->count())->toBe(0)
        ->and(FormInvitation::query()->find($invitation->id)?->submissions_count)->toBe(0);

    // Retry succeeding binds submission_id atomically to verification, claim, and invitation.
    CpAtomicRollbackForm::$shouldThrow = false;
    $retryReq = cpRequest('/cp-atomic-rollback', 'POST', $user, [
        'email' => 'alice@example.com',
        '_fb_verifications' => ['email' => $otpToken],
    ]);
    $retryReq->session()->put(
        FormAccess::sessionGrantKey('cp-atomic-rollback', InvitationAccessGate::GATE_KEY, null),
        ['invitation_id' => $invitation->id],
    );
    $retryReq->headers->set('Accept', 'application/json');
    $retryReq->headers->set('X-Form-Context-Token', $contextToken);

    $form->submit($retryReq);
    $stored = FormSubmission::query()->first();

    expect($stored)->not->toBeNull()
        ->and($verification->fresh()?->consumed_at)->not->toBeNull()
        ->and($verification->fresh()?->submission_id)->toBe($stored?->id)
        ->and(FormSubmissionClaim::query()->first()?->submission_id)->toBe($stored?->id)
        ->and(FormInvitation::query()->find($invitation->id)?->submissions_count)->toBe(1)
        ->and(FormInvitation::query()->find($invitation->id)?->last_submission_id)->toBe($stored?->id);
});

it('returns authHash on session recovery and context refresh, gates scheduled RunRetentionJob, enforces draft bot clearance, and lints all 6 gaps', function (): void {
    $user = TestUser::query()->create(['name' => 'Recovery User', 'email' => 'cp-rec@test.local']);
    $getReq = cpRequest('/cp-locked', 'GET', $user);
    $props = CpLockedForm::make()->toInertiaProps($getReq);
    $token = (string) $props['contextToken'];
    $expectedAuthHash = ContextSigner::computeAuthHash($getReq);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/cp-locked/context/refresh')
        ->assertOk()
        ->assertJsonPath('authHash', $expectedAuthHash);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->getJson('/_form-builder/cp-locked/session/csrf')
        ->assertOk()
        ->assertJsonPath('authHash', $expectedAuthHash);

    $unlockedProps = CpComparisonForm::make()->toInertiaProps(cpRequest('/cp-comparison', 'GET', $user));
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', (string) $unlockedProps['contextToken'])
        ->postJson('/_form-builder/cp-comparison/session/keepalive')
        ->assertOk()
        ->assertJsonPath('authHash', $expectedAuthHash);

    $this->actingAs($user)
        ->getJson('/_form-builder/reauth/complete')
        ->assertOk()
        ->assertJsonPath('authHash', $expectedAuthHash);

    // Scheduled RunRetentionJob is a no-op when retention.enabled is false.
    config()->set('form-builder.privacy.retention.enabled', false);
    (new RunRetentionJob(triggeredBy: 'schedule'))->handle();
    expect(FormRetentionRun::query()->count())->toBe(0);

    // POST /{formKey}/drafts enforces VerifyBotDetection:drafts clearance.
    $this->app->make(FormBuilderRegistry::class)->register(CpBotDraftsForm::class, 'cp-bot-drafts');
    config()->set('form-builder.bot_detection.detectors.cp_draft_bot', ['driver' => 'null']);
    $draftProps = CpBotDraftsForm::make()->toInertiaProps(cpRequest('/cp-bot-drafts', 'GET', $user));
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', (string) $draftProps['contextToken'])
        ->postJson('/_form-builder/cp-bot-drafts/drafts', ['values' => ['title' => 'Nope']])
        ->assertStatus(428)
        ->assertJsonPath('code', FormErrorCode::BotClearanceRequired->value);

    // FormLinter checks global bot default/step-up, container PII inheritance, form moderation defaults, SMS allowlist intersection, and OnePerEmailConstraint.
    config()->set('app.env', 'production');
    config()->set('form-builder.bot_detection.enabled', true);
    config()->set('form-builder.bot_detection.apply_by_default', true);
    config()->set('form-builder.bot_detection.default', 'missing_global');
    config()->set('form-builder.bot_detection.step_up', 'missing_stepup');
    config()->set('form-builder.verification.sms.allowed_countries', ['US']);

    $lintForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'cp-lint-gaps';
        }

        public function configure(FormConfig $config): void
        {
            $config
                ->endpoint('/cp-lint-gaps', 'POST')
                ->privacy(controller: 'Acme')
                ->moderation(['scope' => 'all_free_text', 'allow_remote' => true])
                ->access(new OnePerEmailConstraint('missing_email'), new OnePerEmailConstraint('unverified_email'));
        }

        public function schema(): array
        {
            return [
                Section::make('Tagged')->notPii()->schema([
                    TextInput::make('inherited_ok')->label('Inherited OK'),
                ]),
                TextInput::make('unverified_email')->label('Email')->notPii(),
                TextInput::make('phone')->label('Phone')->notPii()->verify('sms')->verificationAllowedCountries(['GB']),
                Textarea::make('sensitive_bio')->label('Bio')->pii(PiiCategory::Health),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return null;
        }
    };

    $diagnostics = $this->app->make(FormLinter::class)->lint($lintForm, 'cp-lint-gaps')['diagnostics'];
    $rules = array_column($diagnostics, 'rule');
    expect($rules)->toContain('bot_unknown_detector')
        ->and($rules)->toContain('one_per_email_missing_field')
        ->and($rules)->toContain('one_per_email_unverified_field')
        ->and($rules)->toContain('sms_empty_allowed_countries')
        ->and($rules)->toContain('moderation_remote_on_sensitive_field')
        ->and($rules)->toContain('privacy_special_missing_condition');

    // inherited_ok must not trigger privacy_untagged_field.
    $untaggedPaths = array_column(
        array_filter($diagnostics, static fn (array $d): bool => $d['rule'] === 'privacy_untagged_field'),
        'path',
    );
    expect($untaggedPaths)->not->toContain('inherited_ok');
});

it('fails fast in InvitationManager::resend() when notification class is invalid without rotating token or incrementing send_count', function (): void {
    $manager = $this->app->make(InvitationManager::class);
    $invitation = $manager->create(
        email: 'resend-invalid@example.com',
        formKey: 'cp-resend-invalid',
    );
    $originalTokenHash = $invitation->token_hash;
    $originalSendCount = $invitation->send_count;
    $originalLastSentAt = $invitation->last_sent_at;

    config()->set('form-builder.access.invitations.notification', 'App\\Notifications\\MissingInvitationNotification');

    expect(static fn (): bool => $manager->resend($invitation))
        ->toThrow(RuntimeException::class);

    $fresh = $invitation->fresh();
    expect($fresh)->not->toBeNull()
        ->and($fresh?->token_hash)->toBe($originalTokenHash)
        ->and($fresh?->send_count)->toBe($originalSendCount)
        ->and($fresh?->last_sent_at)->toBe($originalLastSentAt);
});
