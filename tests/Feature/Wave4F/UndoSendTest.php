<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Events\Submissions\SubmissionSendCancelled;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Models\FormSubmissionTransition;
use Eidos\Forms\Persistence\DeferredSubmissionStore;
use Eidos\Forms\Submissions\UndoSendCoordinator;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class W4FUndoForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-undo-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/__w4f-undo-form', 'POST');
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

beforeEach(function (): void {
    if (! Schema::hasTable('form_submission_transitions')) {
        $migration = require __DIR__.'/../../../database/migrations/create_form_submission_transitions_table.php.stub';
        $migration->up();
    }
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 12:00:00 UTC'));
    config()->set('form-builder.undo_send.clock_skew_ms', 500);
    FormBuilder::register(W4FUndoForm::class);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

function w4fUndoContext(
    string $formKey = 'w4f-undo-form',
    string $idempotencyKey = 'idem-undo-1',
    ?string $tenantId = null,
): ContextTokenPayload {
    $now = CarbonImmutable::now('UTC')->getTimestamp();

    return new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: 'App\\Forms\\DummyForm',
        formId: $formKey,
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: $tenantId,
        ownerKey: 'user:1',
        idempotencyKey: $idempotencyKey,
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: $now,
        expiresAt: $now + 3600,
        meta: [],
    );
}

/**
 * @param  array<string, mixed>  $overrides
 */
function w4fInsertDeferred(string $formKey, string $idempotencyKey, ?string $tenantId = null, array $overrides = []): string
{
    $id = (string) Str::uuid();
    $now = CarbonImmutable::now('UTC')->toDateTimeString();

    DB::table('form_deferred_submissions')->insert([
        'id' => $id,
        'tenant_id' => $tenantId,
        'form_key' => $formKey,
        'form_class' => 'App\\Forms\\DummyForm',
        'form_version' => 1,
        'owner_key' => 'user:1',
        'idempotency_key' => $idempotencyKey,
        'idempotency_hash' => DeferredSubmissionStore::computeIdempotencyHash($tenantId, $formKey, $idempotencyKey),
        'status' => 'pending',
        'payload' => 'encrypted-secret-payload',
        'created_at' => $now,
        'updated_at' => $now,
        ...$overrides,
    ]);

    return $id;
}

it('reconciles pending form_submissions and form_deferred_submissions on cancel and scrubs payloads', function (): void {
    Event::fake([SubmissionSendCancelled::class]);

    $now = CarbonImmutable::now('UTC');
    $idemKey = 'idem-cancel-001';
    $deferredId = w4fInsertDeferred('w4f-undo-form', $idemKey);
    $originalHash = DeferredSubmissionStore::computeIdempotencyHash(null, 'w4f-undo-form', $idemKey);

    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4UN-0001',
        'form_key' => 'w4f-undo-form',
        'form_version' => 1,
        'schema_hash' => str_repeat('a', 64),
        'status' => 'submitted',
        'processing_status' => 'pending',
        'payload' => ['secret' => 'sensitive-answer'],
        'idempotency_key' => $idemKey,
        'meta' => ['deferred_submission_id' => $deferredId],
        'release_at' => $now->addSeconds(15),
        'submitted_at' => $now,
    ]);

    $coordinator = app(UndoSendCoordinator::class);
    $outcome = $coordinator->cancel($submission, w4fUndoContext('w4f-undo-form', $idemKey));

    expect($outcome)->toBe([
        'processingStatus' => 'cancelled',
        'alreadyCancelled' => false,
        'deferredCancelled' => true,
    ]);

    $freshSubmission = DB::table('form_submissions')->where('id', $submission->id)->first();
    expect($freshSubmission)->not->toBeNull()
        ->and($freshSubmission->processing_status)->toBe('cancelled')
        ->and($freshSubmission->payload)->toBeNull()
        ->and($freshSubmission->idempotency_key)->toBeNull();

    $freshDeferred = DB::table('form_deferred_submissions')->where('id', $deferredId)->first();
    expect($freshDeferred)->not->toBeNull()
        ->and($freshDeferred->status)->toBe('cancelled')
        ->and($freshDeferred->payload)->toBe('')
        ->and($freshDeferred->idempotency_key)->toBe('')
        ->and($freshDeferred->idempotency_hash)->not->toBe($originalHash);

    $transition = FormSubmissionTransition::query()->where('submission_id', $submission->id)->first();
    expect($transition)->not->toBeNull()
        ->and($transition->transition)->toBe('cancelled')
        ->and($transition->meta['reason'] ?? null)->toBe('undo');

    Event::assertDispatched(SubmissionSendCancelled::class, 1);

    // Repeating cancel on an already-cancelled row is idempotent and does not re-dispatch.
    $second = $coordinator->cancel($submission->fresh(), w4fUndoContext('w4f-undo-form', $idemKey));
    expect($second)->toBe([
        'processingStatus' => 'cancelled',
        'alreadyCancelled' => true,
        'deferredCancelled' => false,
    ]);
    Event::assertDispatched(SubmissionSendCancelled::class, 1);
});

it('rejects cancel when undo window expired or token scope mismatches', function (): void {
    $now = CarbonImmutable::now('UTC');
    $idemKey = 'idem-expired-1';

    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => 'tenant-a',
        'reference' => 'W4UN-EXP1',
        'form_key' => 'w4f-undo-form',
        'form_version' => 1,
        'schema_hash' => str_repeat('b', 64),
        'status' => 'submitted',
        'processing_status' => 'pending',
        'payload' => ['title' => 'keep'],
        'idempotency_key' => $idemKey,
        'release_at' => $now->addMilliseconds(200), // Inside 500ms clock skew buffer.
        'submitted_at' => $now->subSeconds(10),
    ]);

    $coordinator = app(UndoSendCoordinator::class);

    // Wrong tenant -> 403.
    try {
        $coordinator->cancel($submission, w4fUndoContext('w4f-undo-form', $idemKey, 'tenant-b'));
        $this->fail('Expected 403 for tenant mismatch.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(403)
            ->and($exception->errorCode)->toBe(FormErrorCode::InvalidContextToken->value);
    }

    // Wrong form -> 403.
    try {
        $coordinator->cancel($submission, w4fUndoContext('other-form', $idemKey, 'tenant-a'));
        $this->fail('Expected 403 for form mismatch.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(403);
    }

    // Wrong idempotency key -> 403.
    try {
        $coordinator->cancel($submission, w4fUndoContext('w4f-undo-form', 'wrong-key', 'tenant-a'));
        $this->fail('Expected 403 for idempotency key mismatch.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(403);
    }

    // Expired undo window -> 409 not_cancellable.
    try {
        $coordinator->cancel($submission, w4fUndoContext('w4f-undo-form', $idemKey, 'tenant-a'));
        $this->fail('Expected 409 not_cancellable when inside clock skew cutoff.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(409)
            ->and($exception->errorCode)->toBe(FormErrorCode::NotCancellable->value);
    }

    expect($coordinator->claimForProcessing($submission))->toBeTrue();
    expect($coordinator->claimForProcessing($submission))->toBeFalse();
});

it('validates undo window bounds and collapses to zero on sync queue driver', function (): void {
    config()->set('form-builder.undo_send.min_seconds', 3);
    config()->set('form-builder.undo_send.max_seconds', 30);
    config()->set('form-builder.deferred_submissions.queue_connection', 'database');
    config()->set('queue.connections.database.driver', 'database');

    $coordinator = app(UndoSendCoordinator::class);
    expect($coordinator->resolveWindowSeconds(10))->toBe(10);
    expect($coordinator->resolveWindowSeconds(0))->toBe(0);
    expect(static fn () => $coordinator->resolveWindowSeconds(2))->toThrow(InvalidArgumentException::class);
    expect(static fn () => $coordinator->resolveWindowSeconds(31))->toThrow(InvalidArgumentException::class);

    config()->set('form-builder.deferred_submissions.queue_connection', 'sync');
    config()->set('queue.connections.sync.driver', 'sync');
    expect($coordinator->resolveWindowSeconds(10))->toBe(0);
});

it('recovers stuck pending submissions via PruneSubmissionsCommand --recover-stuck-minutes', function (): void {
    $now = CarbonImmutable::now('UTC');
    $stuckRelease = $now->subMinutes(20);

    $cancelledDeferred = w4fInsertDeferred('w4f-undo-form', 'idem-stuck-cancel', null, ['status' => 'cancelled']);
    $completedDeferred = w4fInsertDeferred('w4f-undo-form', 'idem-stuck-done', null, [
        'status' => 'completed',
        'completed_at' => $now->subMinutes(10)->toDateTimeString(),
    ]);
    $processingDeferred = w4fInsertDeferred('w4f-undo-form', 'idem-stuck-proc', null, ['status' => 'processing']);

    $subCancelled = FormSubmission::query()->create([
        'reference' => 'W4PR-CANC',
        'form_key' => 'w4f-undo-form',
        'form_version' => 1,
        'schema_hash' => str_repeat('c', 64),
        'status' => 'submitted',
        'processing_status' => 'pending',
        'payload' => ['secret' => 'scrub-me'],
        'idempotency_key' => 'idem-stuck-cancel',
        'meta' => ['deferred_submission_id' => $cancelledDeferred],
        'release_at' => $stuckRelease,
        'submitted_at' => $stuckRelease,
    ]);

    $subCompleted = FormSubmission::query()->create([
        'reference' => 'W4PR-DONE',
        'form_key' => 'w4f-undo-form',
        'form_version' => 1,
        'schema_hash' => str_repeat('c', 64),
        'status' => 'submitted',
        'processing_status' => 'queued',
        'idempotency_key' => 'idem-stuck-done',
        'meta' => ['deferred_submission_id' => $completedDeferred],
        'release_at' => $stuckRelease,
        'submitted_at' => $stuckRelease,
    ]);

    $subOrphan = FormSubmission::query()->create([
        'reference' => 'W4PR-ORPH',
        'form_key' => 'w4f-undo-form',
        'form_version' => 1,
        'schema_hash' => str_repeat('c', 64),
        'status' => 'submitted',
        'processing_status' => 'pending',
        'idempotency_key' => 'idem-stuck-missing',
        'release_at' => $stuckRelease,
        'submitted_at' => $stuckRelease,
    ]);

    $subProcessing = FormSubmission::query()->create([
        'reference' => 'W4PR-PROC',
        'form_key' => 'w4f-undo-form',
        'form_version' => 1,
        'schema_hash' => str_repeat('c', 64),
        'status' => 'submitted',
        'processing_status' => 'queued',
        'idempotency_key' => 'idem-stuck-proc',
        'meta' => ['deferred_submission_id' => $processingDeferred],
        'release_at' => $stuckRelease,
        'submitted_at' => $stuckRelease,
    ]);

    $subFresh = FormSubmission::query()->create([
        'reference' => 'W4PR-FRSH',
        'form_key' => 'w4f-undo-form',
        'form_version' => 1,
        'schema_hash' => str_repeat('c', 64),
        'status' => 'submitted',
        'processing_status' => 'pending',
        'idempotency_key' => 'idem-fresh',
        'release_at' => $now->subMinutes(5),
        'submitted_at' => $now->subMinutes(5),
    ]);

    // Invalid negative option fails.
    expect(Artisan::call('form-builder:prune-submissions', ['--recover-stuck-minutes' => -1]))
        ->toBe(Command::FAILURE);

    // Dry-run does not mutate records.
    expect(Artisan::call('form-builder:prune-submissions', ['--recover-stuck-minutes' => 15, '--dry-run' => true]))
        ->toBe(Command::SUCCESS);
    expect($subCancelled->fresh()->processing_status)->toBe('pending');

    // Disabled recovery (0) does not mutate records.
    expect(Artisan::call('form-builder:prune-submissions', ['--recover-stuck-minutes' => 0]))
        ->toBe(Command::SUCCESS);
    expect($subCancelled->fresh()->processing_status)->toBe('pending');

    // Real recovery reconciles cancelled, completed, and orphaned rows while leaving processing and fresh rows untouched.
    expect(Artisan::call('form-builder:prune-submissions', ['--recover-stuck-minutes' => 15]))
        ->toBe(Command::SUCCESS);

    $freshCancelled = DB::table('form_submissions')->where('id', $subCancelled->id)->first();
    expect($freshCancelled->processing_status)->toBe('cancelled')
        ->and($freshCancelled->payload)->toBeNull()
        ->and($freshCancelled->idempotency_key)->toBeNull();

    expect($subCompleted->fresh()->processing_status)->toBe('completed')
        ->and($subCompleted->fresh()->processed_at)->not->toBeNull();
    expect($subOrphan->fresh()->processing_status)->toBe('failed');
    expect($subProcessing->fresh()->processing_status)->toBe('queued');
    expect($subFresh->fresh()->processing_status)->toBe('pending');
});

it('persists HKDF cancelled_idempotency_hash and rejects mismatched idempotencyKey on already-cancelled rows without oracle', function (): void {
    $now = CarbonImmutable::now('UTC');
    $idemKey = 'idem-cancelled-hash-001';

    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4UN-HASH1',
        'form_key' => 'w4f-undo-form',
        'form_class' => W4FUndoForm::class,
        'form_version' => 1,
        'schema_hash' => str_repeat('d', 64),
        'status' => 'submitted',
        'processing_status' => 'pending',
        'payload' => ['title' => 'Scrub me'],
        'idempotency_key' => $idemKey,
        'release_at' => $now->addSeconds(20),
        'submitted_at' => $now,
    ]);

    $coordinator = app(UndoSendCoordinator::class);
    $outcome = $coordinator->cancel($submission, w4fUndoContext('w4f-undo-form', $idemKey));
    expect($outcome['alreadyCancelled'])->toBeFalse();

    $fresh = $submission->fresh();
    $persistedHash = is_array($fresh?->meta) ? ($fresh->meta[UndoSendCoordinator::CANCELLED_IDEMPOTENCY_HASH_META_KEY] ?? null) : null;
    expect($persistedHash)->toBeString()
        ->and($persistedHash)->toMatch('/\A[0-9a-f]{64}\z/')
        ->and($persistedHash)->not->toBe(hash('sha256', $idemKey))
        ->and($persistedHash)->not->toBe(DeferredSubmissionStore::computeIdempotencyHash(null, 'w4f-undo-form', $idemKey));

    // Mismatched idempotencyKey on an already-cancelled row throws 403 invalid_context_token (no status oracle).
    try {
        $coordinator->cancel($fresh, w4fUndoContext('w4f-undo-form', 'idem-wrong-token'));
        $this->fail('Expected 403 invalid_context_token for mismatched idempotencyKey on cancelled row.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(403)
            ->and($exception->errorCode)->toBe(FormErrorCode::InvalidContextToken->value);
    }

    // Matching idempotencyKey returns idempotent alreadyCancelled=true.
    expect($coordinator->cancel($fresh, w4fUndoContext('w4f-undo-form', $idemKey)))->toBe([
        'processingStatus' => 'cancelled',
        'alreadyCancelled' => true,
        'deferredCancelled' => false,
    ]);
});

it('supports valid repeat cancel and rejects mismatched tokens after PruneSubmissionsCommand reconciliation', function (): void {
    $now = CarbonImmutable::now('UTC');
    $stuckRelease = $now->subMinutes(25);
    $idemKey = 'idem-reconciled-001';

    $cancelledDeferred = w4fInsertDeferred('w4f-undo-form', $idemKey, null, ['status' => 'cancelled']);
    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4PR-RECN',
        'form_key' => 'w4f-undo-form',
        'form_class' => W4FUndoForm::class,
        'form_version' => 1,
        'schema_hash' => str_repeat('e', 64),
        'status' => 'submitted',
        'processing_status' => 'pending',
        'payload' => ['title' => 'Reconcile me'],
        'idempotency_key' => $idemKey,
        'meta' => ['deferred_submission_id' => $cancelledDeferred],
        'release_at' => $stuckRelease,
        'submitted_at' => $stuckRelease,
    ]);

    expect(Artisan::call('form-builder:prune-submissions', ['--recover-stuck-minutes' => 15]))
        ->toBe(Command::SUCCESS);

    $reconciled = $submission->fresh();
    $persistedHash = is_array($reconciled?->meta) ? ($reconciled->meta[UndoSendCoordinator::CANCELLED_IDEMPOTENCY_HASH_META_KEY] ?? null) : null;
    expect($reconciled?->processing_status)->toBe('cancelled')
        ->and($persistedHash)->toBeString()
        ->and($persistedHash)->toMatch('/\A[0-9a-f]{64}\z/')
        ->and($persistedHash)->not->toBe(hash('sha256', $idemKey));

    $coordinator = app(UndoSendCoordinator::class);
    expect($coordinator->cancel($reconciled, w4fUndoContext('w4f-undo-form', $idemKey)))->toBe([
        'processingStatus' => 'cancelled',
        'alreadyCancelled' => true,
        'deferredCancelled' => false,
    ]);

    try {
        $coordinator->cancel($reconciled, w4fUndoContext('w4f-undo-form', 'idem-imposter'));
        $this->fail('Expected 403 invalid_context_token for mismatched token after reconciliation.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(403)
            ->and($exception->errorCode)->toBe(FormErrorCode::InvalidContextToken->value);
    }
});

it('prevents attacker-supplied deferredSubmissionId UUID from cancelling another user deferred submission (SEC-002)', function (): void {
    $now = CarbonImmutable::now('UTC');
    $victim = TestUser::query()->create(['name' => 'Victim', 'email' => 'victim-undo@test.local']);
    $attacker = TestUser::query()->create(['name' => 'Attacker', 'email' => 'attacker-undo@test.local']);

    $victimHash = DeferredSubmissionStore::computeIdempotencyHash(null, 'w4f-undo-form', 'idem-victim-001');
    $victimDeferredId = w4fInsertDeferred('w4f-undo-form', 'idem-victim-001', null, [
        'owner_key' => 'user:'.$victim->id,
        'payload' => 'victim-secret-payload',
        'idempotency_hash' => $victimHash,
        'status' => 'pending',
    ]);

    // Direct UndoSendCoordinator::cancel() with explicit attacker-supplied UUID must not touch victim row.
    /** @var FormSubmission $directSub */
    $directSub = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4UN-IDOR1',
        'form_key' => 'w4f-undo-form',
        'form_class' => W4FUndoForm::class,
        'form_version' => 1,
        'schema_hash' => str_repeat('f', 64),
        'status' => 'submitted',
        'processing_status' => 'pending',
        'payload' => ['title' => 'Attacker direct'],
        'idempotency_key' => 'idem-attacker-direct',
        'release_at' => $now->addSeconds(20),
        'submitted_at' => $now,
    ]);

    $directCtx = new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: W4FUndoForm::class,
        formId: 'w4f-undo-form',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: null,
        ownerKey: 'user:'.$attacker->id,
        idempotencyKey: 'idem-attacker-direct',
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: $now->getTimestamp(),
        expiresAt: $now->addMinutes(30)->getTimestamp(),
    );

    $directOutcome = app(UndoSendCoordinator::class)->cancel($directSub, $directCtx, $victimDeferredId);
    expect($directOutcome['deferredCancelled'])->toBeFalse();

    $victimAfterDirect = DB::table('form_deferred_submissions')->where('id', $victimDeferredId)->first();
    expect($victimAfterDirect?->status)->toBe('pending')
        ->and($victimAfterDirect?->payload)->toBe('victim-secret-payload')
        ->and($victimAfterDirect?->idempotency_hash)->toBe($victimHash);

    // HTTP SubmissionCancelController ignores attacker-supplied deferredSubmissionId UUID.
    /** @var FormSubmission $httpSub */
    $httpSub = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4UN-IDOR2',
        'form_key' => 'w4f-undo-form',
        'form_class' => W4FUndoForm::class,
        'form_version' => 1,
        'schema_hash' => str_repeat('f', 64),
        'status' => 'submitted',
        'processing_status' => 'pending',
        'payload' => ['title' => 'Attacker http'],
        'idempotency_key' => 'idem-attacker-http',
        'release_at' => $now->addSeconds(20),
        'submitted_at' => $now,
    ]);

    $httpToken = ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: W4FUndoForm::class,
        formId: 'w4f-undo-form',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: null,
        ownerKey: 'user:'.$attacker->id,
        idempotencyKey: 'idem-attacker-http',
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: $now->getTimestamp(),
        expiresAt: $now->addMinutes(30)->getTimestamp(),
    ));

    $this->actingAs($attacker)
        ->withHeader('X-Form-Context-Token', $httpToken)
        ->postJson("/_form-builder/w4f-undo-form/submissions/{$httpSub->id}/cancel", [
            'deferredSubmissionId' => $victimDeferredId,
        ])
        ->assertOk()
        ->assertJsonPath('processingStatus', 'cancelled');

    expect($httpSub->fresh()?->processing_status)->toBe('cancelled');

    $victimAfterHttp = DB::table('form_deferred_submissions')->where('id', $victimDeferredId)->first();
    expect($victimAfterHttp?->status)->toBe('pending')
        ->and($victimAfterHttp?->payload)->toBe('victim-secret-payload')
        ->and($victimAfterHttp?->idempotency_hash)->toBe($victimHash);
});
