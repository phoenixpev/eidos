<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\BotDetection\BotFailMode;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Duplicates\DuplicateCheck;
use Eidos\Forms\Duplicates\Matcher;
use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Events\RecordsPurged;
use Eidos\Forms\Events\RetentionRunCompleted;
use Eidos\Forms\Events\RetentionRunStarted;
use Eidos\Forms\Events\SubmissionDeleted;
use Eidos\Forms\Exceptions\InvalidPrivacyStateException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Facades\Privacy;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Models\FormSchemaVersion;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Privacy\Dsr\DsrExportWriter;
use Eidos\Forms\Privacy\Dsr\ErasureOutcome;
use Eidos\Forms\Privacy\Dsr\ErasurePlanItem;
use Eidos\Forms\Privacy\Dsr\PrivacyRecordRef;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Dsr\SubjectIndex;
use Eidos\Forms\Privacy\ErasureStrategy;
use Eidos\Forms\Privacy\LawfulBasis;
use Eidos\Forms\Privacy\Masking\MaskStrategy;
use Eidos\Forms\Privacy\Masking\RevealReason;
use Eidos\Forms\Privacy\Models\FormRetentionAction;
use Eidos\Forms\Privacy\Models\FormRetentionRun;
use Eidos\Forms\Privacy\PrivacyDefaultsResolver;
use Eidos\Forms\Privacy\Resources\SubmissionsPrivacyResource;
use Eidos\Forms\Privacy\Resources\TempUploadsPrivacyResource;
use Eidos\Forms\Privacy\Retention\AnonymisationPlan;
use Eidos\Forms\Privacy\Retention\Anonymiser;
use Eidos\Forms\Privacy\Retention\LegalHoldScope;
use Eidos\Forms\Privacy\Retention\LegalHoldService;
use Eidos\Forms\Privacy\Retention\LegalHoldSubjectRef;
use Eidos\Forms\Privacy\Retention\RetentionAnchor;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Eidos\Forms\Privacy\Retention\RetentionRunner;
use Eidos\Forms\Privacy\Sensitivity;
use Eidos\Forms\Privacy\SpecialCategoryCondition;
use Eidos\Forms\Privacy\SubjectIdentifierType;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\FormLinter;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;

final class PrivacyMapTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'privacy-map-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/privacy-map', 'POST')
            ->storeSubmissions(true)
            ->privacy(
                purpose: 'Patient intake',
                lawfulBasis: LawfulBasis::Consent,
                specialCategoryCondition: SpecialCategoryCondition::ExplicitConsent,
                erasure: ErasureStrategy::Anonymise,
                controller: 'Acme Clinic Ltd',
            )
            ->retention(RetentionPolicy::days(90)->from(RetentionAnchor::submittedAt())->anonymise());
    }

    public function schema(): array
    {
        return [
            TextInput::make('email')
                ->pii(PiiCategory::Email)
                ->subjectIdentifier(true),
            TextInput::make('national_id')
                ->pii(PiiCategory::GovernmentId)
                ->retention(RetentionPolicy::days(30)->delete()),
            TextInput::make('ticket_code')
                ->notPii(),
            Section::make('Medical History', 'medical_history')
                ->pii(PiiCategory::Health)
                ->schema([
                    TextInput::make('diagnosis'),
                    TextInput::make('clinic_room')->notPii(),
                ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class PrivacyRetentionShortForm extends AbstractForm
{
    public function id(): string
    {
        return 'retention-short-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/retention-short', 'POST')
            ->storeSubmissions(true)
            ->retention(RetentionPolicy::days(30)->from(RetentionAnchor::submittedAt())->delete());
    }

    public function schema(): array
    {
        return [
            TextInput::make('email')->pii(PiiCategory::Email)->subjectIdentifier(true),
            TextInput::make('secret_note')->pii(PiiCategory::FreeText),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class PrivacyRetentionGlobalFallbackForm extends AbstractForm
{
    public function id(): string
    {
        return 'retention-global-fallback-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/retention-global-fallback', 'POST')
            ->storeSubmissions(true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('email')->pii(PiiCategory::Email)->subjectIdentifier(true),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class PrivacyRetentionLongForm extends AbstractForm
{
    public function id(): string
    {
        return 'retention-long-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/retention-long', 'POST')
            ->storeSubmissions(true)
            ->retention(RetentionPolicy::days(365)->from(RetentionAnchor::submittedAt())->delete());
    }

    public function schema(): array
    {
        return [
            TextInput::make('email')->pii(PiiCategory::Email)->subjectIdentifier(true),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class PrivacyLinterDirtyForm extends AbstractForm
{
    public function id(): string
    {
        return 'privacy-linter-dirty';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/privacy-linter-dirty', 'POST')
            ->storeSubmissions(true)
            ->withoutBotDetection()
            ->privacy(purpose: 'Hiring', lawfulBasis: LawfulBasis::Consent);
    }

    public function schema(): array
    {
        return [
            TextInput::make('untagged_note'),
            TextInput::make('health_summary')
                ->pii(PiiCategory::Health)
                ->revealable(true)
                ->moderate()
                ->allowRemoteModeration(true),
            TextInput::make('phone')
                ->pii(PiiCategory::Phone)
                ->verify('sms'),
            TextInput::make('candidate_name')
                ->pii(PiiCategory::Name)
                ->duplicateCheck(
                    DuplicateCheck::eloquent(TestUser::class, 'name')
                        ->matcher(Matcher::fuzzy(0.85)),
                ),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class PrivacyLinterBotFailOpenForm extends AbstractForm
{
    public function id(): string
    {
        return 'privacy-linter-bot-fail-open';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/privacy-linter-bot-fail-open', 'POST')
            ->botDetection(static function (BotDetectionStack $stack): void {
                $stack->use('honeypot')->failMode(BotFailMode::Open);
            });
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->notPii(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class PrivacyLinterCleanForm extends AbstractForm
{
    public function id(): string
    {
        return 'privacy-linter-clean';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/privacy-linter-clean', 'POST')
            ->storeSubmissions(true)
            ->botDetection(static function (BotDetectionStack $stack): void {
                $stack->use('honeypot')->failMode(BotFailMode::Closed);
            })
            ->privacy(
                purpose: 'Support',
                lawfulBasis: LawfulBasis::Consent,
                specialCategoryCondition: SpecialCategoryCondition::ExplicitConsent,
            )
            ->retention(RetentionPolicy::days(90)->delete());
    }

    public function schema(): array
    {
        return [
            TextInput::make('subject')->notPii(),
            TextInput::make('medical_note')->pii(PiiCategory::Health)->revealable(true),
            TextInput::make('candidate_name')
                ->pii(PiiCategory::Name)
                ->duplicateCheck(
                    DuplicateCheck::eloquent(TestUser::class, 'name')
                        ->matcher(Matcher::fuzzy(0.85))
                        ->blockingKey(static fn (array $state): string => substr((string) ($state['candidate_name'] ?? ''), 0, 1)),
                ),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class PrivacyArchivedSchemaForm extends AbstractForm
{
    public function id(): string
    {
        return 'privacy-archived-schema';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/privacy-archived', 'POST')
            ->storeSubmissions(true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('non_pii_note')->notPii(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

/**
 * @param  array<string, mixed>  $overrides
 */
function createRetentionSubmission(array $overrides = []): FormSubmission
{
    $now = CarbonImmutable::now('UTC');

    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create(array_merge([
        'tenant_id' => null,
        'reference' => 'RET-'.Str::upper(Str::random(10)),
        'form_key' => 'retention-short-form',
        'form_class' => PrivacyRetentionShortForm::class,
        'form_version' => 1,
        'schema_hash' => hash('sha256', 'retention-schema-v1'),
        'status' => 'submitted',
        'processing_status' => 'processed',
        'payload' => ['email' => 'alice@example.test', 'secret_note' => 'keep confidential'],
        'submitted_at' => $now->subDays(60),
    ], $overrides));

    return $submission;
}

/**
 * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: mixed}>  $diagnostics
 * @return list<string>
 */
function lintRuleNames(array $diagnostics): array
{
    return array_values(array_map(
        static fn (array $diagnostic): string => $diagnostic['rule'],
        $diagnostics,
    ));
}

/**
 * @return list<string>
 */
function fourCMigrationStubsInOrder(): array
{
    return [
        'create_form_bot_detection_stats_table.php.stub',
        'create_form_invitations_table.php.stub',
        'create_form_submission_claims_table.php.stub',
        'create_form_verifications_table.php.stub',
        'create_form_subject_index_table.php.stub',
        'create_form_legal_holds_table.php.stub',
        'create_form_retention_runs_table.php.stub',
        'create_form_retention_actions_table.php.stub',
        'create_form_dsr_requests_table.php.stub',
        'create_form_field_access_logs_table.php.stub',
    ];
}

it('preserves all 22 PiiCategory cases including Credential and maps sensitivities accurately', function (): void {
    $expected = [
        'name' => Sensitivity::Standard,
        'email' => Sensitivity::Standard,
        'phone' => Sensitivity::Standard,
        'postal_address' => Sensitivity::Standard,
        'online_identifier' => Sensitivity::Standard,
        'demographic' => Sensitivity::Standard,
        'free_text' => Sensitivity::Standard,
        'other' => Sensitivity::Standard,
        'date_of_birth' => Sensitivity::Sensitive,
        'precise_location' => Sensitivity::Sensitive,
        'government_id' => Sensitivity::Sensitive,
        'financial' => Sensitivity::Sensitive,
        'credential' => Sensitivity::Sensitive,
        'criminal_record' => Sensitivity::Special,
        'health' => Sensitivity::Special,
        'biometric' => Sensitivity::Special,
        'genetic' => Sensitivity::Special,
        'racial_ethnic_origin' => Sensitivity::Special,
        'political_opinion' => Sensitivity::Special,
        'religious_belief' => Sensitivity::Special,
        'trade_union' => Sensitivity::Special,
        'sex_life_orientation' => Sensitivity::Special,
    ];

    $cases = PiiCategory::cases();

    expect($cases)->toHaveCount(22)
        ->and(PiiCategory::Credential->value)->toBe('credential');

    $actual = [];
    foreach ($cases as $case) {
        $actual[$case->key()] = $case->sensitivity();
    }

    expect($actual)->toEqual($expected);
});

it('defines all 11 new E06 FormErrorCode cases with canonical wire values', function (): void {
    expect(FormErrorCode::RetentionRunning->value)->toBe('retention_running')
        ->and(FormErrorCode::RetentionDisabled->value)->toBe('retention_disabled')
        ->and(FormErrorCode::AlreadyReleased->value)->toBe('already_released')
        ->and(FormErrorCode::InvalidState->value)->toBe('invalid_state')
        ->and(FormErrorCode::PlanExpired->value)->toBe('plan_expired')
        ->and(FormErrorCode::PlanChanged->value)->toBe('plan_changed')
        ->and(FormErrorCode::SecondApproverRequired->value)->toBe('second_approver_required')
        ->and(FormErrorCode::ExportExpired->value)->toBe('export_expired')
        ->and(FormErrorCode::ReasonRequired->value)->toBe('reason_required')
        ->and(FormErrorCode::ReasonTooShort->value)->toBe('reason_too_short')
        ->and(FormErrorCode::AccessLogFailed->value)->toBe('access_log_failed');
});

it('keeps explicit encrypted(false) and other privacy overrides independent of fluent call order', function (): void {
    $resolver = app(PrivacyDefaultsResolver::class);

    $before = TextInput::make('gov_id')
        ->encrypted(false)
        ->redacted(false)
        ->sensitive(false)
        ->masked(false)
        ->pii(PiiCategory::GovernmentId);

    $after = TextInput::make('gov_id')
        ->pii(PiiCategory::GovernmentId)
        ->encrypted(false)
        ->redacted(false)
        ->sensitive(false)
        ->masked(false);

    $resolvedBefore = $resolver->resolve($before);
    $resolvedAfter = $resolver->resolve($after);

    foreach ([$resolvedBefore, $resolvedAfter] as $resolved) {
        expect($resolved['sensitivity'])->toBe(Sensitivity::Sensitive)
            ->and($resolved['encrypted'])->toBeFalse()
            ->and($resolved['redacted'])->toBeFalse()
            ->and($resolved['sensitive'])->toBeFalse()
            ->and($resolved['masked'])->toBeNull()
            ->and($resolved['revealable'])->toBeFalse()
            ->and($resolved['excludeFromAutosave'])->toBeTrue()
            ->and($resolved['destinations'])->toBeFalse();
    }

    $implicitDefault = $resolver->resolve(TextInput::make('gov_default')->pii(PiiCategory::GovernmentId));
    expect($implicitDefault['encrypted'])->toBeTrue()
        ->and($implicitDefault['redacted'])->toBeTrue()
        ->and($implicitDefault['sensitive'])->toBeTrue()
        ->and($implicitDefault['masked'])->toBeInstanceOf(MaskStrategy::class)
        ->and($implicitDefault['masked']?->describe())->toBe('last4')
        ->and($implicitDefault['revealable'])->toBeTrue()
        ->and($implicitDefault['revealReason'])->toBe(RevealReason::Optional);
});

it('accepts bool, SubjectIdentifierType, string, and null on HasPrivacy::subjectIdentifier()', function (): void {
    $inferred = TextInput::make('email')->pii(PiiCategory::Email)->subjectIdentifier(true);
    $enumType = TextInput::make('gov')->pii(PiiCategory::GovernmentId)->subjectIdentifier(SubjectIdentifierType::GovernmentId);
    $customString = TextInput::make('member_no')->subjectIdentifier('MEMBER_NO');
    $nullInferred = TextInput::make('phone')->pii(PiiCategory::Phone)->subjectIdentifier(null);
    $disabled = TextInput::make('opt_out')->pii(PiiCategory::Email)->subjectIdentifier(true)->subjectIdentifier(false);

    expect($inferred->isSubjectIdentifier())->toBeTrue()
        ->and($inferred->getSubjectIdentifierType())->toBe('email')
        ->and($enumType->getSubjectIdentifierType())->toBe('government_id')
        ->and($customString->getSubjectIdentifierType())->toBe('member_no')
        ->and($nullInferred->isSubjectIdentifier())->toBeTrue()
        ->and($nullInferred->getSubjectIdentifierType())->toBe('phone')
        ->and($disabled->isSubjectIdentifier())->toBeFalse()
        ->and($disabled->getSubjectIdentifierType())->toBeNull();
});

it('inherits container PII categories onto child fields and allows notPii() opt-out', function (): void {
    $container = Section::make('Health', 'health')->pii(PiiCategory::Health);
    $diagnosis = TextInput::make('diagnosis');
    $room = TextInput::make('clinic_room')->notPii();
    $container->schema([$diagnosis, $room]);

    $resolver = app(PrivacyDefaultsResolver::class);
    $inherited = $resolver->resolve($diagnosis, [], $container->getPiiCategories());
    $optedOut = $resolver->resolve($room, [], $container->getPiiCategories());

    expect($inherited['sensitivity'])->toBe(Sensitivity::Special)
        ->and($inherited['encrypted'])->toBeTrue()
        ->and($inherited['masked']?->describe())->toBe('full')
        ->and($inherited['revealReason'])->toBe(RevealReason::Required)
        ->and($inherited['excludeFromTelemetryTiming'])->toBeTrue()
        ->and($optedOut['sensitivity'])->toBeNull()
        ->and($optedOut['categories'])->toBe([])
        ->and($optedOut['encrypted'])->toBeFalse()
        ->and($optedOut['masked'])->toBeNull();
});

it('registers all 37 built-in privacy resources and supports custom Privacy::registerResource()', function (): void {
    $expected = [
        'form_submissions',
        'form_drafts',
        'form_autosaves',
        'form_revisions',
        'form_consent_snapshots',
        'form_partial_submissions',
        'form_review_comments',
        'form_draft_handoffs',
        'form_temp_uploads',
        'form_invitations',
        'form_submission_claims',
        'form_verifications',
        'form_field_access_logs',
        'form_dsr_requests',
        'form_guest_resumes',
        'form_notification_logs',
        'form_notification_suppressions',
        'form_webhook_deliveries',
        'form_webhook_delivery_attempts',
        'form_idempotency_records',
        'form_payments',
        'form_payment_events',
        'form_upload_sessions',
        'form_capacity_claims',
        'form_quiz_attempts',
        'form_timed_sessions',
        'form_submission_transitions',
        'form_submission_approvals',
        'form_submission_exports',
        'form_draft_reminders',
        'form_generated_documents',
        'form_signing_envelopes',
        'form_signing_signers',
        'form_signing_events',
        'form_filter_presets',
        'form_filter_preset_defaults',
        'form_ai_runs',
    ];

    $retainable = array_keys(Privacy::retainableResources());
    $subject = array_keys(Privacy::subjectResources());

    expect($retainable)->toHaveCount(37)
        ->and($subject)->toHaveCount(37);

    foreach ($expected as $name) {
        expect(Privacy::retainableResource($name))->not->toBeNull()
            ->and(Privacy::subjectResource($name))->not->toBeNull();
    }

    $custom = new class implements RetainableResourceContract, SubjectDataResourceContract
    {
        public function name(): string
        {
            return 'custom_privacy_audit_items';
        }

        public function defaultPolicy(): ?RetentionPolicy
        {
            return null;
        }

        public function supportsAnonymise(): bool
        {
            return false;
        }

        public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
        {
            return FormRetentionRun::query()->whereRaw('1 = 0');
        }

        public function files(Model $record): iterable
        {
            return [];
        }

        public function delete(Model $record): void {}

        public function anonymise(Model $record, AnonymisationPlan $plan): void {}

        public function purgeFields(Model $record, array $paths, Anonymiser $anonymiser): void {}

        public function legalHoldKey(Model $record): LegalHoldSubjectRef
        {
            return new LegalHoldSubjectRef(null, null, null, [], $this->name(), null);
        }

        public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
        {
            return new LazyCollection([]);
        }

        public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void {}

        public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
        {
            return new ErasurePlanItem($this->name(), $ref->recordId, $ref->role, 'delete');
        }

        public function erase(ErasurePlanItem $item): ErasureOutcome
        {
            return new ErasureOutcome($this->name(), $item->recordId, 'deleted');
        }
    };

    Privacy::registerResource($custom);

    expect(Privacy::retainableResource('custom_privacy_audit_items'))->toBe($custom)
        ->and(Privacy::subjectResource('custom_privacy_audit_items'))->toBe($custom);
});

it('renders markdown, json, and output file via form-builder:privacy:map and rejects unknown format', function (): void {
    FormBuilder::register(PrivacyMapTestForm::class);

    $exitMd = Artisan::call('form-builder:privacy:map', ['--format' => 'md']);
    $mdOutput = Artisan::output();

    expect($exitMd)->toBe(Command::SUCCESS)
        ->and($mdOutput)->toContain('privacy-map-test')
        ->and($mdOutput)->toContain('Patient intake')
        ->and($mdOutput)->toContain('explicit_consent')
        ->and($mdOutput)->toContain('diagnosis')
        ->and($mdOutput)->toContain('health')
        ->and($mdOutput)->toContain('clinic_room')
        ->and($mdOutput)->toContain('not-pii');

    $exitJson = Artisan::call('form-builder:privacy:map', ['--format' => 'json']);
    /** @var array{forms: list<array<string, mixed>>, fields: array<string, list<array<string, mixed>>>} $decoded */
    $decoded = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($exitJson)->toBe(Command::SUCCESS)
        ->and($decoded['forms'][0]['key'] ?? null)->toBe('privacy-map-test')
        ->and($decoded['forms'][0]['hasSpecialFields'] ?? null)->toBeTrue()
        ->and($decoded['forms'][0]['hasRetentionPolicy'] ?? null)->toBeTrue();

    $paths = array_column($decoded['fields']['privacy-map-test'], null, 'path');
    expect($paths['national_id']['retention'] ?? null)->toBe('delete:30d')
        ->and($paths['email']['subjectIdentifier'] ?? null)->toBe('email')
        ->and($paths['diagnosis']['sensitivity'] ?? null)->toBe('special')
        ->and($paths['clinic_room']['notPii'] ?? null)->toBeTrue();

    $tempDir = storage_path('framework/testing/privacy-map-'.Str::random(8));
    $tempFile = $tempDir.'/privacy-map.md';

    try {
        $exitFile = Artisan::call('form-builder:privacy:map', [
            '--format' => 'md',
            '--output' => $tempFile,
        ]);

        expect($exitFile)->toBe(Command::SUCCESS)
            ->and(is_file($tempFile))->toBeTrue()
            ->and((string) file_get_contents($tempFile))->toContain('# Privacy Data Map');
    } finally {
        @unlink($tempFile);
        @rmdir($tempDir);
    }

    expect(Artisan::call('form-builder:privacy:map', ['--format' => 'xml']))->toBe(Command::FAILURE);
});

it('reports E04, E05, and E06 linter warnings on unsafe forms and stays clean on compliant forms', function (): void {
    $originalEnv = app()->environment();
    config()->set('form-builder.privacy.access_log.enabled', false);
    config()->set('form-builder.verification.sms.driver', 'log');
    app()->instance('env', 'production');

    try {
        $linter = app(FormLinter::class);

        $dirtyRules = lintRuleNames($linter->lint(new PrivacyLinterDirtyForm, 'privacy-linter-dirty')['diagnostics']);
        $botFailOpenRules = lintRuleNames($linter->lint(new PrivacyLinterBotFailOpenForm, 'privacy-linter-bot-fail-open')['diagnostics']);

        expect($dirtyRules)->toContain('privacy_untagged_field')
            ->and($dirtyRules)->toContain('privacy_special_missing_condition')
            ->and($dirtyRules)->toContain('privacy_store_without_retention')
            ->and($dirtyRules)->toContain('privacy_reveal_without_access_log')
            ->and($dirtyRules)->toContain('bot_detection_disabled')
            ->and($dirtyRules)->toContain('sms_log_driver_in_production')
            ->and($dirtyRules)->toContain('moderation_remote_on_sensitive_field')
            ->and($dirtyRules)->toContain('duplicate_fuzzy_missing_blocking_key')
            ->and($botFailOpenRules)->toContain('bot_fail_open_in_production');

        config()->set('form-builder.privacy.access_log.enabled', true);
        $cleanRules = lintRuleNames($linter->lint(new PrivacyLinterCleanForm, 'privacy-linter-clean')['diagnostics']);

        foreach ([
            'privacy_untagged_field',
            'privacy_special_missing_condition',
            'privacy_store_without_retention',
            'privacy_reveal_without_access_log',
            'bot_detection_disabled',
            'bot_fail_open_in_production',
            'sms_log_driver_in_production',
            'moderation_remote_on_sensitive_field',
            'duplicate_fuzzy_missing_blocking_key',
        ] as $rule) {
            expect($cleanRules)->not->toContain($rule);
        }
    } finally {
        app()->instance('env', $originalEnv);
    }
});

it('resolves retention policy precedence across field, form, and global layers', function (): void {
    $now = CarbonImmutable::parse('2026-12-22T00:00:00Z');
    $delete30 = RetentionPolicy::days(30)->delete();
    $anonymise30 = RetentionPolicy::days(30)->anonymise();
    $delete90 = RetentionPolicy::days(90)->delete();
    $forever = RetentionPolicy::forever();

    expect(RetentionPolicy::comparePrecedence($delete30, $delete90, $now))->toBeLessThan(0)
        ->and(RetentionPolicy::comparePrecedence($delete30, $anonymise30, $now))->toBeLessThan(0)
        ->and(RetentionPolicy::comparePrecedence($delete90, $forever, $now))->toBeLessThan(0);

    config()->set('form-builder.privacy.pii.defaults.sensitive', [
        'retention' => ['days' => 180, 'action' => 'anonymise'],
    ]);
    config()->set('form-builder.privacy.pii.categories.government_id', [
        'retention' => ['days' => 90, 'action' => 'delete'],
    ]);

    $resolver = app(PrivacyDefaultsResolver::class);
    $govCategory = $resolver->resolve(TextInput::make('gov')->pii(PiiCategory::GovernmentId));
    $govForm = $resolver->resolve(
        TextInput::make('gov')->pii(PiiCategory::GovernmentId),
        ['retention' => ['days' => 60, 'action' => 'delete']],
    );
    $govField = $resolver->resolve(
        TextInput::make('gov')->pii(PiiCategory::GovernmentId)->retention(RetentionPolicy::days(15)->delete()),
        ['retention' => ['days' => 60, 'action' => 'delete']],
    );

    expect($govCategory['retention']?->describe())->toBe('delete:90d')
        ->and($govForm['retention']?->describe())->toBe('delete:60d')
        ->and($govField['retention']?->describe())->toBe('delete:15d');

    FormBuilder::register(PrivacyRetentionShortForm::class);
    FormBuilder::register(PrivacyRetentionGlobalFallbackForm::class);
    config()->set('form-builder.privacy.retention.tables.form_submissions', [
        'days' => 365,
        'from' => 'submitted_at',
        'action' => 'delete',
    ]);

    $shortExpired = createRetentionSubmission([
        'form_key' => 'retention-short-form',
        'form_class' => PrivacyRetentionShortForm::class,
        'submitted_at' => CarbonImmutable::now('UTC')->subDays(45),
    ]);
    $globalFresh = createRetentionSubmission([
        'form_key' => 'retention-global-fallback-form',
        'form_class' => PrivacyRetentionGlobalFallbackForm::class,
        'submitted_at' => CarbonImmutable::now('UTC')->subDays(45),
    ]);
    $globalExpired = createRetentionSubmission([
        'form_key' => 'retention-global-fallback-form',
        'form_class' => PrivacyRetentionGlobalFallbackForm::class,
        'submitted_at' => CarbonImmutable::now('UTC')->subDays(400),
    ]);

    $run = app(RetentionRunner::class)->run(onlyResource: 'form_submissions');

    expect($run)->not->toBeNull()
        ->and($run?->status)->toBe('completed')
        ->and(FormSubmission::withTrashed()->find($shortExpired->id))->toBeNull()
        ->and(FormSubmission::withTrashed()->find($globalFresh->id))->not->toBeNull()
        ->and(FormSubmission::withTrashed()->find($globalExpired->id))->toBeNull();

    $formAction = FormRetentionAction::query()->where('run_id', $run?->id)->where('policy_source', 'form')->first();
    $tableAction = FormRetentionAction::query()->where('run_id', $run?->id)->where('policy_source', 'table')->first();

    expect($formAction?->record_ids)->toContain($shortExpired->id)
        ->and($tableAction?->record_ids)->toContain($globalExpired->id);
});

it('does not let a shorter global table policy override a longer explicit form retention policy', function (): void {
    FormBuilder::register(PrivacyRetentionLongForm::class);
    config()->set('form-builder.privacy.retention.tables.form_submissions', [
        'days' => 30,
        'from' => 'submitted_at',
        'action' => 'delete',
    ]);

    $sub = createRetentionSubmission([
        'form_key' => 'retention-long-form',
        'form_class' => PrivacyRetentionLongForm::class,
        'submitted_at' => CarbonImmutable::now('UTC')->subDays(60),
    ]);

    app(RetentionRunner::class)->run(onlyResource: 'form_submissions');

    expect(FormSubmission::withTrashed()->find($sub->id))->not->toBeNull();
});

it('previews retention via --dry-run without mutating rows or deleting files', function (): void {
    Storage::fake('local');
    Storage::disk('local')->put('uploads/dry-run-doc.txt', 'synthetic-content');
    FormBuilder::register(PrivacyRetentionShortForm::class);

    $submission = createRetentionSubmission([
        'payload' => [
            'email' => 'dryrun.secret@example.test',
            'attachment' => ['disk' => 'local', 'path' => 'uploads/dry-run-doc.txt', 'name' => 'dry-run-doc.txt'],
        ],
        'submitted_at' => CarbonImmutable::now('UTC')->subDays(90),
    ]);

    $exit = Artisan::call('form-builder:apply-retention', [
        '--dry-run' => true,
        '--resource' => 'form_submissions',
        '--form' => 'retention-short-form',
    ]);

    $run = FormRetentionRun::query()->latest('created_at')->first();
    $action = FormRetentionAction::query()->where('run_id', $run?->id)->first();

    expect($exit)->toBe(Command::SUCCESS)
        ->and($run?->dry_run)->toBeTrue()
        ->and($run?->status)->toBe('completed')
        ->and($action?->action)->toBe('delete')
        ->and($action?->record_count)->toBe(1)
        ->and($action?->record_ids)->toBe([$submission->id])
        ->and(FormSubmission::withTrashed()->find($submission->id))->not->toBeNull()
        ->and(Storage::disk('local')->exists('uploads/dry-run-doc.txt'))->toBeTrue();
});

it('deletes files before rows for form_submissions and form_temp_uploads including quarantine objects', function (): void {
    Event::fake([SubmissionDeleted::class, RecordsPurged::class, RetentionRunStarted::class, RetentionRunCompleted::class]);
    Storage::fake('local');
    Storage::fake('quarantine_private');

    Storage::disk('local')->put('uploads/sub-file.pdf', 'harmless-pdf-bytes');
    Storage::disk('local')->put('form-builder/tmp/staged.bin', 'harmless-staged-bytes');
    Storage::disk('quarantine_private')->put('form-builder/quarantine/flagged.bin', 'harmless-quarantine-placeholder');

    FormBuilder::register(PrivacyRetentionShortForm::class);

    $submission = createRetentionSubmission([
        'payload' => [
            'email' => 'purge.me@example.test',
            'secret_note' => 'TOP-SECRET-SSN-999-88-7777',
            'doc' => ['disk' => 'local', 'path' => 'uploads/sub-file.pdf', 'name' => 'sub-file.pdf'],
        ],
        'submitted_at' => CarbonImmutable::now('UTC')->subDays(90),
    ]);

    /** @var TempUpload $tempUpload */
    $tempUpload = TempUpload::query()->create([
        'token_hash' => hash('sha256', 'tok-1'),
        'form_key' => 'retention-short-form',
        'field_path' => 'doc',
        'owner_key_hash' => hash('sha256', 'user:1'),
        'status' => TempUploadStatus::Quarantined,
        'disk' => 'local',
        'path' => 'form-builder/tmp/staged.bin',
        'quarantine_disk' => 'quarantine_private',
        'quarantine_path' => 'form-builder/quarantine/flagged.bin',
        'original_name' => 'flagged.bin',
        'size' => 31,
        'expires_at' => CarbonImmutable::now('UTC')->subHour(),
    ]);

    $run = app(RetentionRunner::class)->run();

    expect($run)->not->toBeNull()
        ->and($run?->status)->toBe('completed')
        ->and(Storage::disk('local')->exists('uploads/sub-file.pdf'))->toBeFalse()
        ->and(FormSubmission::withTrashed()->find($submission->id))->toBeNull()
        ->and(Storage::disk('local')->exists('form-builder/tmp/staged.bin'))->toBeFalse()
        ->and(Storage::disk('quarantine_private')->exists('form-builder/quarantine/flagged.bin'))->toBeFalse()
        ->and(TempUpload::query()->find($tempUpload->id))->toBeNull();

    Event::assertDispatched(SubmissionDeleted::class, static fn (SubmissionDeleted $e): bool => $e->submission->id === $submission->id && $e->permanent === true);
    Event::assertDispatched(RecordsPurged::class, static fn (RecordsPurged $e): bool => $e->resource === 'form_submissions' && $e->count === 1);
    Event::assertDispatched(RetentionRunStarted::class);
    Event::assertDispatched(RetentionRunCompleted::class);

    // Zero PII in retention audit tables.
    $rawAuditDump = json_encode([
        'runs' => DB::table('form_retention_runs')->get()->all(),
        'actions' => DB::table('form_retention_actions')->get()->all(),
    ], JSON_THROW_ON_ERROR);

    expect($rawAuditDump)->not->toContain('purge.me@example.test')
        ->and($rawAuditDump)->not->toContain('TOP-SECRET-SSN-999-88-7777')
        ->and($rawAuditDump)->not->toContain('flagged.bin');
});

it('preserves database rows when file deletion returns false or throws on disk failure', function (): void {
    $failingDisk = Mockery::mock(Filesystem::class);
    $failingDisk->shouldReceive('exists')->andReturn(true);
    $failingDisk->shouldReceive('delete')->andReturn(false);
    Storage::set('failing-return-false', $failingDisk);

    $throwingDisk = Mockery::mock(Filesystem::class);
    $throwingDisk->shouldReceive('exists')->andReturn(true);
    $throwingDisk->shouldReceive('delete')->andThrow(new RuntimeException('disk unreachable'));
    Storage::set('failing-throws', $throwingDisk);

    FormBuilder::register(PrivacyRetentionShortForm::class);

    $subFalse = createRetentionSubmission([
        'payload' => ['attachment' => ['disk' => 'failing-return-false', 'path' => 'uploads/a.bin']],
        'submitted_at' => CarbonImmutable::now('UTC')->subDays(90),
    ]);
    $tempThrow = TempUpload::query()->create([
        'token_hash' => hash('sha256', 'tok-fail'),
        'form_key' => 'retention-short-form',
        'field_path' => 'attachment',
        'owner_key_hash' => hash('sha256', 'user:2'),
        'status' => TempUploadStatus::Expired,
        'disk' => 'failing-throws',
        'path' => 'tmp/b.bin',
        'original_name' => 'b.bin',
        'size' => 12,
        'expires_at' => CarbonImmutable::now('UTC')->subHour(),
    ]);

    $run = app(RetentionRunner::class)->run();

    expect($run?->status)->toBe('partial')
        ->and($run?->totals['form_submissions']['file_errors'] ?? 0)->toBeGreaterThanOrEqual(1)
        ->and($run?->totals['form_temp_uploads']['file_errors'] ?? 0)->toBeGreaterThanOrEqual(1)
        ->and(FormSubmission::withTrashed()->find($subFalse->id))->not->toBeNull()
        ->and(TempUpload::query()->find($tempThrow->id))->not->toBeNull();
});

it('anonymises historical submissions using SchemaArchive privacy metadata while preserving non-PII fields', function (): void {
    $schemaHash = hash('sha256', 'historical-schema-v1');
    $compiled = [
        'nodes' => [
            [
                'nodeType' => 'field',
                'component' => 'text',
                'name' => 'legacy_ssn',
                'path' => 'legacy_ssn',
                'privacy' => ['pii' => true, 'categories' => ['government_id']],
            ],
            [
                'nodeType' => 'field',
                'component' => 'text',
                'name' => 'non_pii_note',
                'path' => 'non_pii_note',
            ],
        ],
    ];

    FormSchemaVersion::query()->create([
        'schema_hash' => $schemaHash,
        'tenant_id' => null,
        'form_key' => 'privacy-archived-schema',
        'form_class' => PrivacyArchivedSchemaForm::class,
        'form_version' => 1,
        'package_version' => '0.3.0',
        'format_version' => 1,
        'locale' => 'en',
        'compiled_schema' => json_encode($compiled, JSON_THROW_ON_ERROR),
        'size_bytes' => strlen(json_encode($compiled, JSON_THROW_ON_ERROR)),
        'first_seen_at' => CarbonImmutable::now('UTC')->subYear(),
    ]);

    $submission = createRetentionSubmission([
        'form_key' => 'privacy-archived-schema',
        'form_class' => PrivacyArchivedSchemaForm::class,
        'schema_hash' => $schemaHash,
        'guest_email' => 'legacy@example.test',
        'guest_email_hash' => hash('sha256', 'legacy'),
        'submitter_type' => TestUser::class,
        'submitter_id' => '42',
        'payload' => ['legacy_ssn' => '123-45-6789', 'non_pii_note' => 'keep-this-note'],
        'display_snapshot' => ['legacy_ssn' => ['label' => '123-45-6789']],
        'index_data' => ['legacy_ssn' => '123-45-6789'],
        'search_text' => '123-45-6789 legacy@example.test',
        'meta' => ['ip' => '203.0.113.10', 'user_agent' => 'TestBrowser/1.0', 'channel' => 'web'],
    ]);

    app(SubmissionsPrivacyResource::class)->anonymise($submission, AnonymisationPlan::make(Anonymiser::null()));
    $fresh = $submission->fresh();

    expect($fresh)->not->toBeNull()
        ->and($fresh?->anonymised_at)->not->toBeNull()
        ->and($fresh?->guest_email)->toBeNull()
        ->and($fresh?->guest_email_hash)->toBeNull()
        ->and($fresh?->submitter_type)->toBeNull()
        ->and($fresh?->submitter_id)->toBeNull()
        ->and($fresh?->display_snapshot)->toBeNull()
        ->and($fresh?->index_data)->toBeNull()
        ->and($fresh?->search_text)->toBeNull()
        ->and($fresh?->payload)->toBe(['non_pii_note' => 'keep-this-note'])
        ->and($fresh?->privacy_purged_fields)->toContain('legacy_ssn')
        ->and($fresh?->meta)->toBe(['channel' => 'web']);
});

it('blocks retention with skipped_hold for submission, subject, form, and tenant holds until expired or released', function (): void {
    Storage::fake('local');
    FormBuilder::register(PrivacyRetentionShortForm::class);
    $holds = app(LegalHoldService::class);
    $indexer = Privacy::indexer();

    $createHeldSub = static function (string $tenant, string $formKey, string $email, string $fileName): FormSubmission {
        Storage::disk('local')->put("uploads/{$fileName}", 'protected-bytes');

        return createRetentionSubmission([
            'tenant_id' => $tenant,
            'form_key' => $formKey,
            'payload' => [
                'email' => $email,
                'doc' => ['disk' => 'local', 'path' => "uploads/{$fileName}"],
            ],
            'submitted_at' => CarbonImmutable::now('UTC')->subDays(90),
        ]);
    };

    $bySubmission = $createHeldSub('t1', 'retention-short-form', 'sub-hold@example.test', 'sub-hold.txt');
    $bySubject = $createHeldSub('t1', 'retention-short-form', 'subj-hold@example.test', 'subj-hold.txt');
    $indexer->upsertEntry('form_submissions', $bySubject->id, 't1', 'email', 'subj-hold@example.test', 'email', 'subject');

    $byForm = $createHeldSub('t2', 'retention-short-form', 'form-hold@example.test', 'form-hold.txt');
    $byTenant = $createHeldSub('t3', 'retention-short-form', 'tenant-hold@example.test', 'tenant-hold.txt');
    $expiredHoldSub = $createHeldSub('t4', 'retention-short-form', 'expired@example.test', 'expired.txt');
    $releasedHoldSub = $createHeldSub('t5', 'retention-short-form', 'released@example.test', 'released.txt');

    $holds->place(LegalHoldScope::submission($bySubmission->id), 'Litigation A', tenantId: 't1');
    $holds->place(LegalHoldScope::subject(SubjectIdentity::make('t1')->email('subj-hold@example.test')), 'Litigation B', tenantId: 't1');
    $holds->place(LegalHoldScope::form('retention-short-form'), 'Audit freeze', tenantId: 't2');
    $holds->place(LegalHoldScope::tenant('t3'), 'Tenant preservation', tenantId: 't3');
    $holds->place(LegalHoldScope::submission($expiredHoldSub->id), 'Expired hold', expiresAt: CarbonImmutable::now('UTC')->subMinute(), tenantId: 't4');

    $activeRelease = $holds->place(LegalHoldScope::submission($releasedHoldSub->id), 'Temporary hold', tenantId: 't5');
    $holds->release($activeRelease->id, note: 'Resolved', tenantId: 't5');

    try {
        $holds->release($activeRelease->id, tenantId: 't5');
        $this->fail('Releasing an already-released hold must throw InvalidPrivacyStateException.');
    } catch (InvalidPrivacyStateException $exception) {
        expect($exception->errorCode)->toBe('already_released')
            ->and($exception->statusCode)->toBe(409);
    }

    $run = app(RetentionRunner::class)->run(onlyResource: 'form_submissions', onlyForm: 'retention-short-form');

    expect($run?->totals['form_submissions']['skipped_hold'] ?? 0)->toBe(4)
        ->and($run?->totals['form_submissions']['deleted'] ?? 0)->toBe(2)
        ->and(FormSubmission::withTrashed()->find($bySubmission->id))->not->toBeNull()
        ->and(FormSubmission::withTrashed()->find($bySubject->id))->not->toBeNull()
        ->and(FormSubmission::withTrashed()->find($byForm->id))->not->toBeNull()
        ->and(FormSubmission::withTrashed()->find($byTenant->id))->not->toBeNull()
        ->and(Storage::disk('local')->exists('uploads/sub-hold.txt'))->toBeTrue()
        ->and(Storage::disk('local')->exists('uploads/subj-hold.txt'))->toBeTrue()
        ->and(Storage::disk('local')->exists('uploads/form-hold.txt'))->toBeTrue()
        ->and(Storage::disk('local')->exists('uploads/tenant-hold.txt'))->toBeTrue()
        ->and(FormSubmission::withTrashed()->find($expiredHoldSub->id))->toBeNull()
        ->and(FormSubmission::withTrashed()->find($releasedHoldSub->id))->toBeNull();
});

it('enforces retention concurrency lock with 409 retention_running and skips gracefully in CLI', function (): void {
    $lock = Cache::store()->lock(RetentionRunner::LOCK_KEY, 60);
    expect($lock->get())->toBeTrue();

    try {
        expect(app(RetentionRunner::class)->run(throwOnLock: false))->toBeNull();
        expect(Artisan::call('form-builder:apply-retention'))->toBe(Command::SUCCESS);

        try {
            app(RetentionRunner::class)->run(throwOnLock: true);
            $this->fail('Expected InvalidPrivacyStateException(retention_running).');
        } catch (InvalidPrivacyStateException $exception) {
            expect($exception->errorCode)->toBe('retention_running')
                ->and($exception->statusCode)->toBe(409);
        }
    } finally {
        $lock->release();
    }
});

it('stops partially when --max-seconds budget is exceeded', function (): void {
    $resource = new class implements RetainableResourceContract
    {
        public int $deletedCount = 0;

        public function name(): string
        {
            return 'budget_test_resource';
        }

        public function defaultPolicy(): RetentionPolicy
        {
            return RetentionPolicy::days(1)->delete();
        }

        public function supportsAnonymise(): bool
        {
            return false;
        }

        public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
        {
            return FormSubmission::query()->withoutGlobalScope('tenant')->orderBy('id');
        }

        public function files(Model $record): iterable
        {
            return [];
        }

        public function delete(Model $record): void
        {
            $this->deletedCount++;
            if ($this->deletedCount === 1) {
                usleep(1_100_000);
            }
        }

        public function anonymise(Model $record, AnonymisationPlan $plan): void {}

        public function purgeFields(Model $record, array $paths, Anonymiser $anonymiser): void {}

        public function legalHoldKey(Model $record): LegalHoldSubjectRef
        {
            return new LegalHoldSubjectRef(null, null, (string) $record->getKey(), [], $this->name(), (string) $record->getKey());
        }
    };

    createRetentionSubmission();
    createRetentionSubmission();
    Privacy::registerResource($resource);

    $run = app(RetentionRunner::class)->run(
        onlyResource: 'budget_test_resource',
        chunkSize: 1,
        maxSeconds: 1,
    );

    expect($run?->status)->toBe('partial')
        ->and($resource->deletedCount)->toBe(1);
});

it('verifies SQLite up, down, and up reversibility for all 10 new 4C migration stubs', function (): void {
    $migrations = [];
    foreach (fourCMigrationStubsInOrder() as $filename) {
        $migrations[$filename] = require __DIR__.'/../../database/migrations/'.$filename;
    }

    $tables = [
        'form_bot_detection_stats',
        'form_invitations',
        'form_submission_claims',
        'form_verifications',
        'form_subject_index',
        'form_legal_holds',
        'form_retention_runs',
        'form_retention_actions',
        'form_dsr_requests',
        'form_field_access_logs',
    ];

    // Drop in reverse order so form_retention_actions drops before form_retention_runs (FK constraint).
    foreach (array_reverse($migrations) as $migration) {
        $migration->down();
    }

    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }

    // Migrate up in forward order (form_retention_runs before form_retention_actions).
    foreach ($migrations as $migration) {
        $migration->up();
    }

    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    // Second down -> up pass confirms full idempotent reversibility.
    foreach (array_reverse($migrations) as $migration) {
        $migration->down();
    }

    foreach ($migrations as $migration) {
        $migration->up();
    }

    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }
});

it('supports TempUploadsPrivacyResource candidate discovery and safe deletion of orphan files', function (): void {
    Storage::fake('local');
    Storage::disk('local')->put('form-builder/tmp/orphan.txt', 'orphan-bytes');

    $upload = TempUpload::query()->create([
        'token_hash' => hash('sha256', 'orphan-tok'),
        'form_key' => 'retention-short-form',
        'field_path' => 'doc',
        'owner_key_hash' => hash('sha256', 'user:9'),
        'status' => TempUploadStatus::Expired,
        'disk' => 'local',
        'path' => 'form-builder/tmp/orphan.txt',
        'original_name' => 'orphan.txt',
        'size' => 12,
        'expires_at' => CarbonImmutable::now('UTC')->subDays(2),
    ]);

    app(TempUploadsPrivacyResource::class)->delete($upload);

    expect(Storage::disk('local')->exists('form-builder/tmp/orphan.txt'))->toBeFalse()
        ->and(TempUpload::query()->find($upload->id))->toBeNull();
});
