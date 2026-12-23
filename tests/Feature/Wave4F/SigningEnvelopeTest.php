<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Eidos\Forms\Events\Signing\SignerReminded;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Models\FormSigningEnvelope;
use Eidos\Forms\Models\FormSigningEvent;
use Eidos\Forms\Models\FormSigningSigner;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Privacy\Resources\SigningEnvelopesPrivacyResource;
use Eidos\Forms\Privacy\Resources\SigningSignersPrivacyResource;
use Eidos\Forms\Privacy\Retention\AnonymisationPlan;
use Eidos\Forms\Privacy\Retention\Anonymiser;
use Eidos\Forms\Signing\EnvelopeService;
use Eidos\Forms\Signing\Signer;
use Eidos\Forms\Signing\SigningAuditLog;
use Eidos\Forms\Signing\SigningEnvelope;
use Eidos\Forms\Signing\SigningInviteMail;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\Redactor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $stubs = [
        'form_generated_documents' => 'create_form_generated_documents_table.php.stub',
        'form_signing_envelopes' => 'create_form_signing_envelopes_table.php.stub',
        'form_signing_signers' => 'create_form_signing_signers_table.php.stub',
        'form_signing_events' => 'create_form_signing_events_table.php.stub',
    ];

    foreach ($stubs as $table => $stub) {
        if (! Schema::hasTable($table)) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }
    }
});

function w4fSigningFixture(?string $envelopeKey = null, ?string $tenantId = null): array
{
    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => $tenantId,
        'reference' => 'W4SG-'.strtoupper(Str::random(8)),
        'form_key' => 'w4f-signing-form',
        'form_version' => 1,
        'schema_hash' => str_repeat('9', 64),
        'status' => 'submitted',
        'processing_status' => 'completed',
        'submitted_at' => CarbonImmutable::now('UTC'),
    ]);

    /** @var FormSigningEnvelope $envelope */
    $envelope = FormSigningEnvelope::query()->create([
        'tenant_id' => $tenantId,
        'submission_id' => $submission->id,
        'envelope_key' => $envelopeKey ?? 'nda-primary',
        'status' => FormSigningEnvelope::STATUS_IN_PROGRESS,
        'current_order' => 1,
        'content_hash' => str_repeat('a', 64),
        'expires_at' => CarbonImmutable::now('UTC')->addDays(7),
        'void_reason' => 'Sensitive reason',
    ]);

    /** @var FormSigningSigner $signer */
    $signer = FormSigningSigner::query()->create([
        'tenant_id' => $tenantId,
        'envelope_id' => $envelope->id,
        'role' => 'applicant',
        'order' => 1,
        'name' => 'Jane Signer',
        'email' => 'jane.signer@example.test',
        'email_hash' => EnvelopeService::hashEmail('jane.signer@example.test'),
        'user_type' => 'App\\Models\\User',
        'user_id' => '99',
        'status' => FormSigningSigner::STATUS_NOTIFIED,
        'selector' => Str::random(22),
        'verifier_hash' => hash('sha256', 'secret-verifier'),
        'field_values' => ['initials' => 'JS'],
        'decline_reason' => 'Private reason',
        'ip' => '203.0.113.10',
        'user_agent' => 'TestBrowser/1.0',
    ]);

    return [$submission, $envelope, $signer];
}

it('maintains an append-only HKDF-HMAC-SHA256 audit chain and fails VerifyEnvelopeCommand on tamper', function (): void {
    [, $envelope, $signer] = w4fSigningFixture();
    $auditLog = app(SigningAuditLog::class);

    $e1 = $auditLog->append(
        envelope: $envelope,
        type: FormSigningEvent::TYPE_CREATED,
        actorLabel: 'system',
        ip: '198.51.100.5',
        meta: [
            'round' => 1,
            'email' => 'must-strip@example.test',
            'token' => 'must-strip-token',
            'secret' => 'must-strip-secret',
        ],
    );

    $e2 = $auditLog->append(
        envelope: $envelope,
        type: FormSigningEvent::TYPE_SIGNED,
        signer: $signer,
        actorLabel: 'applicant',
        ip: '203.0.113.10',
        meta: ['order' => 1],
    );

    expect($e1->prev_hash)->toBeNull()
        ->and($e2->prev_hash)->toBe($e1->hash)
        ->and($e1->meta)->toBe(['round' => 1]);

    // Eloquent updates are unconditionally blocked.
    expect(static function () use ($e2): void {
        $e2->actor_label = 'attacker';
        $e2->save();
    })->toThrow(LogicException::class);

    expect($auditLog->verify($envelope))->toBe([
        'valid' => true,
        'eventCount' => 2,
        'brokenEventId' => null,
        'reason' => null,
    ]);

    expect(Artisan::call('form-builder:verify-envelope', ['id' => $envelope->id]))
        ->toBe(Command::SUCCESS);

    // Tamper directly via query builder -> hash_mismatch detected by both verify() and CLI command.
    DB::table('form_signing_events')
        ->where('id', $e2->id)
        ->update(['actor_label' => 'forged']);

    $tampered = $auditLog->verify($envelope);
    expect($tampered['valid'])->toBeFalse()
        ->and($tampered['brokenEventId'])->toBe($e2->id)
        ->and($tampered['reason'])->toBe('hash_mismatch');

    expect(Artisan::call('form-builder:verify-envelope', ['id' => $envelope->id]))
        ->toBe(Command::FAILURE);

    // Missing envelope and tenant mismatch also fail.
    expect(Artisan::call('form-builder:verify-envelope', ['id' => (string) Str::ulid()]))
        ->toBe(Command::FAILURE);
    expect(Artisan::call('form-builder:verify-envelope', ['id' => $envelope->id, '--tenant' => 'other-tenant']))
        ->toBe(Command::FAILURE);
});

it('voids active envelopes within 128-char key limit and anonymises signers while keeping the audit chain intact', function (): void {
    $longKey = str_repeat('k', 120);
    [, $envelope, $signer] = w4fSigningFixture($longKey);

    $auditLog = app(SigningAuditLog::class);
    $auditLog->append($envelope, FormSigningEvent::TYPE_CREATED, actorLabel: 'system');
    $auditLog->append($envelope, FormSigningEvent::TYPE_SENT, signer: $signer, actorLabel: 'applicant');

    $plan = AnonymisationPlan::make(Anonymiser::null());

    // Void active envelope via privacy resource.
    (new SigningEnvelopesPrivacyResource)->anonymise($envelope, $plan);
    $freshEnvelope = FormSigningEnvelope::query()->findOrFail($envelope->id);

    expect($freshEnvelope->status)->toBe(FormSigningEnvelope::STATUS_VOIDED)
        ->and($freshEnvelope->voided_at)->not->toBeNull()
        ->and($freshEnvelope->void_reason)->toBeNull()
        ->and(strlen($freshEnvelope->envelope_key))->toBeLessThanOrEqual(FormSigningEnvelope::MAX_ENVELOPE_KEY_LENGTH)
        ->and($freshEnvelope->envelope_key)->toContain(FormSigningEnvelope::CLOSED_MARKER.$freshEnvelope->id);

    // Bearer tokens invalidated on void.
    $afterVoidSigner = FormSigningSigner::query()->findOrFail($signer->id);
    expect($afterVoidSigner->selector)->toBeNull()
        ->and($afterVoidSigner->verifier_hash)->toBeNull();

    // Anonymise signer PII.
    (new SigningSignersPrivacyResource)->anonymise($afterVoidSigner, $plan);
    $freshSigner = FormSigningSigner::query()->findOrFail($signer->id);

    expect($freshSigner->name)->toBe(Redactor::MASK)
        ->and($freshSigner->email)->toBe(Redactor::MASK)
        ->and($freshSigner->email_hash)->toBe(str_repeat('0', 64))
        ->and($freshSigner->user_type)->toBeNull()
        ->and($freshSigner->user_id)->toBeNull()
        ->and($freshSigner->selector)->toBeNull()
        ->and($freshSigner->verifier_hash)->toBeNull()
        ->and($freshSigner->field_values)->toBeNull()
        ->and($freshSigner->decline_reason)->toBeNull()
        ->and($freshSigner->ip)->toBeNull()
        ->and($freshSigner->user_agent)->toBeNull();

    // Audit chain remains 100% cryptographically valid (created + sent + voided).
    $verification = $auditLog->verify($freshEnvelope);
    expect($verification['valid'])->toBeTrue()
        ->and($verification['eventCount'])->toBe(3);

    expect(Artisan::call('form-builder:verify-envelope', ['id' => $freshEnvelope->id]))
        ->toBe(Command::SUCCESS);
});

final class W4FSigningContractForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-signing-contract';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__w4f-signing-contract', 'POST')
            ->signingEnvelopes([
                SigningEnvelope::make('nda-primary')
                    ->signer('applicant', Signer::email('jane.signer@example.test', 'Jane Signer'), order: 1),
            ]);
    }

    public function schema(): array
    {
        return [
            TextInput::make('contract_amount')->label('Contract Amount'),
            TextInput::make('counterparty_note')->label('Counterparty Note')->signer('counterparty'),
            TextInput::make('applicant_initials')->label('Applicant Initials')->signer('applicant'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

it('rejects unallowlisted and frozen field keys submitted by external signers with 422 without altering submission payload (SEC-001)', function (): void {
    config()->set('form-builder.signing.enabled', true);
    FormBuilder::register(W4FSigningContractForm::class);

    $originalPayload = [
        'contract_amount' => '1000',
        'counterparty_note' => 'Original counterparty note',
    ];
    $schemaHash = str_repeat('9', 64);

    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4SG-SEC001',
        'form_key' => 'w4f-signing-contract',
        'form_class' => W4FSigningContractForm::class,
        'form_version' => 1,
        'schema_hash' => $schemaHash,
        'status' => 'submitted',
        'processing_status' => 'completed',
        'payload' => $originalPayload,
        'submitted_at' => CarbonImmutable::now('UTC'),
    ]);

    $contentHash = SigningAuditLog::computeContentHash($originalPayload, $schemaHash, null);
    /** @var FormSigningEnvelope $envelope */
    $envelope = FormSigningEnvelope::query()->create([
        'tenant_id' => null,
        'submission_id' => $submission->id,
        'envelope_key' => 'nda-primary',
        'status' => FormSigningEnvelope::STATUS_IN_PROGRESS,
        'current_order' => 1,
        'content_hash' => $contentHash,
        'expires_at' => CarbonImmutable::now('UTC')->addDays(7),
    ]);

    $selector = Str::random(22);
    /** @var FormSigningSigner $signer */
    $signer = FormSigningSigner::query()->create([
        'tenant_id' => null,
        'envelope_id' => $envelope->id,
        'role' => 'applicant',
        'order' => 1,
        'name' => 'Jane Signer',
        'email' => 'jane.signer@example.test',
        'email_hash' => EnvelopeService::hashEmail('jane.signer@example.test'),
        'user_type' => null,
        'user_id' => null,
        'status' => FormSigningSigner::STATUS_NOTIFIED,
        'selector' => $selector,
        'verifier_hash' => hash('sha256', 'secret-verifier'),
    ]);

    $sessionCookie = (string) config('session.cookie', 'laravel_session');
    $sessionId = 'signingSec001Session00000000000000000001';
    $this->withCredentials()->withCookie($sessionCookie, $sessionId);
    $this->app['session']->driver()->setId($sessionId);
    $this->app['session']->driver()->start();
    $this->app['session']->driver()->put(EnvelopeService::sessionKey($signer->id), $selector);
    $this->app['session']->driver()->save();

    $now = CarbonImmutable::now('UTC')->getTimestamp();
    $token = ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: W4FSigningContractForm::class,
        formId: 'w4f-signing-contract',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: null,
        ownerKey: 'guest:'.hash_hmac('sha256', $sessionId, (string) config('app.key')),
        idempotencyKey: 'idem-sign-sec001',
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: $now,
        expiresAt: $now + 3600,
        schemaHash: $schemaHash,
        submissionId: $submission->id,
        envelopeId: $envelope->id,
        signerId: $signer->id,
        contentHash: $contentHash,
    ));

    // Frozen non-signer field rejected 422.
    $this->withHeader('X-Form-Context-Token', $token)
        ->postJson("/_form-builder/w4f-signing-contract/signing/{$signer->id}", [
            'consent' => true,
            'values' => ['contract_amount' => '999999'],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', FormErrorCode::ValidationFailed->value)
        ->assertJsonPath('details.field', 'contract_amount');

    // Field belonging to another signer role rejected 422.
    $this->withHeader('X-Form-Context-Token', $token)
        ->postJson("/_form-builder/w4f-signing-contract/signing/{$signer->id}", [
            'consent' => true,
            'values' => ['counterparty_note' => 'Forged note'],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', FormErrorCode::ValidationFailed->value)
        ->assertJsonPath('details.field', 'counterparty_note');

    // Mixed valid + frozen payload rejected atomically with no partial mutation.
    $this->withHeader('X-Form-Context-Token', $token)
        ->postJson("/_form-builder/w4f-signing-contract/signing/{$signer->id}", [
            'consent' => true,
            'values' => [
                'applicant_initials' => 'JS',
                'contract_amount' => '1',
            ],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', FormErrorCode::ValidationFailed->value)
        ->assertJsonPath('details.field', 'contract_amount');

    expect($submission->fresh()?->getAttribute('payload'))->toBe($originalPayload)
        ->and($signer->fresh()?->status)->toBe(FormSigningSigner::STATUS_NOTIFIED);
});

final class W4FSigningFileUploadForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-signing-file-upload';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__w4f-signing-file-upload', 'POST')
            ->signingEnvelopes([
                SigningEnvelope::make('nda-file')
                    ->reminders(CarbonInterval::days(1), max: 3)
                    ->signer('applicant', Signer::email('jane.signer@example.test', 'Jane Signer'), order: 1),
            ]);
    }

    public function schema(): array
    {
        return [
            TextInput::make('contract_amount')->label('Contract Amount'),
            FileUpload::make('id_document')->label('ID Document')->signer('applicant'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

it('rejects forged file metadata arrays and raw path strings on signer FileUpload fields with 422 without altering submission payload (SEC-014)', function (): void {
    config()->set('form-builder.signing.enabled', true);
    FormBuilder::register(W4FSigningFileUploadForm::class);

    $originalPayload = [
        'contract_amount' => '2500',
    ];
    $schemaHash = str_repeat('8', 64);

    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4SG-SEC014',
        'form_key' => 'w4f-signing-file-upload',
        'form_class' => W4FSigningFileUploadForm::class,
        'form_version' => 1,
        'schema_hash' => $schemaHash,
        'status' => 'submitted',
        'processing_status' => 'completed',
        'payload' => $originalPayload,
        'submitted_at' => CarbonImmutable::now('UTC'),
    ]);

    $contentHash = SigningAuditLog::computeContentHash($originalPayload, $schemaHash, null);
    /** @var FormSigningEnvelope $envelope */
    $envelope = FormSigningEnvelope::query()->create([
        'tenant_id' => null,
        'submission_id' => $submission->id,
        'envelope_key' => 'nda-file',
        'status' => FormSigningEnvelope::STATUS_IN_PROGRESS,
        'current_order' => 1,
        'content_hash' => $contentHash,
        'expires_at' => CarbonImmutable::now('UTC')->addDays(7),
    ]);

    $selector = Str::random(22);
    /** @var FormSigningSigner $signer */
    $signer = FormSigningSigner::query()->create([
        'tenant_id' => null,
        'envelope_id' => $envelope->id,
        'role' => 'applicant',
        'order' => 1,
        'name' => 'Jane Signer',
        'email' => 'jane.signer@example.test',
        'email_hash' => EnvelopeService::hashEmail('jane.signer@example.test'),
        'user_type' => null,
        'user_id' => null,
        'status' => FormSigningSigner::STATUS_NOTIFIED,
        'selector' => $selector,
        'verifier_hash' => hash('sha256', 'secret-verifier'),
    ]);

    $sessionCookie = (string) config('session.cookie', 'laravel_session');
    $sessionId = 'signingSec014Session00000000000000000001';
    $this->withCredentials()->withCookie($sessionCookie, $sessionId);
    $this->app['session']->driver()->setId($sessionId);
    $this->app['session']->driver()->start();
    $this->app['session']->driver()->put(EnvelopeService::sessionKey($signer->id), $selector);
    $this->app['session']->driver()->save();

    $now = CarbonImmutable::now('UTC')->getTimestamp();
    $token = ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: W4FSigningFileUploadForm::class,
        formId: 'w4f-signing-file-upload',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: null,
        ownerKey: 'guest:'.hash_hmac('sha256', $sessionId, (string) config('app.key')),
        idempotencyKey: 'idem-sign-sec014',
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: ['id_document'],
        issuedAt: $now,
        expiresAt: $now + 3600,
        schemaHash: $schemaHash,
        submissionId: $submission->id,
        envelopeId: $envelope->id,
        signerId: $signer->id,
        contentHash: $contentHash,
    ));

    $this->withHeader('X-Form-Context-Token', $token)
        ->postJson("/_form-builder/w4f-signing-file-upload/signing/{$signer->id}", [
            'consent' => true,
            'values' => [
                'id_document' => [
                    'disk' => 'local',
                    'path' => 'tenant-b/secret.png',
                    'name' => 'x.png',
                ],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', FormErrorCode::ValidationFailed->value);

    $this->withHeader('X-Form-Context-Token', $token)
        ->postJson("/_form-builder/w4f-signing-file-upload/signing/{$signer->id}", [
            'consent' => true,
            'values' => [
                'id_document' => 'tenant-b/secret.png',
            ],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', FormErrorCode::ValidationFailed->value);

    expect($submission->fresh()?->getAttribute('payload'))->toBe($originalPayload)
        ->and($signer->fresh()?->status)->toBe(FormSigningSigner::STATUS_NOTIFIED);
});

it('sends due reminders for tenant-scoped envelopes when tenancy.strict is true and CLI TenantContext is null (PERF-2)', function (): void {
    Mail::fake();
    Event::fake([SignerReminded::class]);

    config()->set('form-builder.signing.enabled', true);
    config()->set('form-builder.tenancy.strict', true);
    config()->set('form-builder.reminders.default_timezone', 'UTC');
    FormBuilder::resolveTenantUsing(null);
    FormBuilder::register(W4FSigningFileUploadForm::class);

    // Noon UTC falls outside default quiet hours (21:00-08:00).
    $now = CarbonImmutable::parse('2026-12-23 12:00:00', 'UTC');

    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => 'tenant-alpha',
        'reference' => 'W4SG-PERF2',
        'form_key' => 'w4f-signing-file-upload',
        'form_class' => W4FSigningFileUploadForm::class,
        'form_version' => 1,
        'schema_hash' => str_repeat('7', 64),
        'status' => 'submitted',
        'processing_status' => 'completed',
        'payload' => ['contract_amount' => '500'],
        'submitted_at' => $now->subDays(3),
    ]);

    /** @var FormSigningEnvelope $envelope */
    $envelope = FormSigningEnvelope::query()->create([
        'tenant_id' => 'tenant-alpha',
        'submission_id' => $submission->id,
        'envelope_key' => 'nda-file',
        'status' => FormSigningEnvelope::STATUS_IN_PROGRESS,
        'current_order' => 1,
        'content_hash' => str_repeat('b', 64),
        'expires_at' => $now->addDays(7),
    ]);

    /** @var FormSigningSigner $signer */
    $signer = FormSigningSigner::query()->create([
        'tenant_id' => 'tenant-alpha',
        'envelope_id' => $envelope->id,
        'role' => 'applicant',
        'order' => 1,
        'name' => 'Tenant Alpha Signer',
        'email' => 'alpha.signer@example.test',
        'email_hash' => EnvelopeService::hashEmail('alpha.signer@example.test'),
        'status' => FormSigningSigner::STATUS_NOTIFIED,
        'selector' => Str::random(22),
        'verifier_hash' => hash('sha256', 'secret-verifier'),
        'notified_at' => $now->subDays(2),
        'reminder_count' => 0,
    ]);

    $stats = app(EnvelopeService::class)->processDue(maxReminders: 10, tenantFilter: null, now: $now);

    expect($stats)->toBe([
        'expired' => 0,
        'reminded' => 1,
    ]);

    Mail::assertQueued(
        SigningInviteMail::class,
        static fn (SigningInviteMail $mail): bool => $mail->hasTo('alpha.signer@example.test') && $mail->isReminder === true,
    );

    Event::assertDispatched(
        SignerReminded::class,
        static fn (SignerReminded $event): bool => $event->envelopeId === $envelope->id
            && $event->signerId === $signer->id
            && $event->tenantId === 'tenant-alpha'
            && $event->reminderCount === 1,
    );

    $freshSigner = FormSigningSigner::query()->withoutTenantScope()->findOrFail($signer->id);
    expect($freshSigner->reminder_count)->toBe(1)
        ->and($freshSigner->last_reminded_at?->toIso8601String())->toBe($now->toIso8601String());
});
