<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Models\FormSigningEnvelope;
use Eidos\Forms\Models\FormSigningEvent;
use Eidos\Forms\Models\FormSigningSigner;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Privacy\Resources\SigningEnvelopesPrivacyResource;
use Eidos\Forms\Privacy\Resources\SigningSignersPrivacyResource;
use Eidos\Forms\Privacy\Retention\AnonymisationPlan;
use Eidos\Forms\Privacy\Retention\Anonymiser;
use Eidos\Forms\Signing\EnvelopeService;
use Eidos\Forms\Signing\SigningAuditLog;
use Eidos\Forms\Support\Redactor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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
