<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Compliance\ConsentSnapshotRecorder;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\Checkbox;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Jobs\ProcessDeferredSubmissionJob;
use Eidos\Forms\Persistence\DeferredSubmissionStore;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

afterEach(function (): void {
    FormBuilder::resolveTenantUsing(null);
    FormBuilder::initializeTenantForJobUsing(null);
});

function deferredRequestFor(
    TestUser $user,
    string $method = 'GET',
    string $uri = '/deferred-test',
    array $payload = [],
    bool $json = false,
): Request {
    if ($json) {
        $request = Request::create(
            $uri,
            $method,
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            json_encode($payload, JSON_THROW_ON_ERROR),
        );
    } else {
        $request = Request::create($uri, $method, $payload);
    }

    $session = new Store('test', new ArraySessionHandler(120), 'sess_def_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);

    app()->instance('request', $request);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

final class DeferredTestQueuedForm extends AbstractForm
{
    public static int $executions = 0;

    public static bool $throwTransient = false;

    public static ?string $observedTenantId = null;

    public function id(): string
    {
        return 'deferred-queued-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->queued(enabled: true, queue: 'forms', maxAttempts: 2, backoff: [5, 15])
            ->revisions(true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->required(),
            TextInput::make('notes')->nullable(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        self::$executions++;
        self::$observedTenantId = FormBuilder::resolveTenantId() !== null
            ? (string) FormBuilder::resolveTenantId()
            : null;

        if (self::$throwTransient) {
            throw new RuntimeException('Temporary downstream outage');
        }

        Project::query()->create([
            'title' => (string) $data['title'],
            'status' => 'queued_done',
        ]);

        return FormSubmissionResult::showReceipt(
            receipt: [
                'title' => 'Completed',
                'status' => 'completed',
                'reference' => 'Q-100',
            ],
            message: 'Processed in background.',
        );
    }
}

final class DeferredScheduledTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'deferred-scheduled-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->deferred(
            enabled: true,
            scheduledForField: 'publish_at',
            queue: 'scheduled-forms',
            maxAttempts: 3,
        );
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->required(),
            TextInput::make('publish_at')->nullable(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        Project::query()->create(['title' => (string) $data['title'], 'status' => 'scheduled_done']);

        return null;
    }
}

it('validates synchronously (422 never queued), stores encrypted payload with zero plaintext, dispatches scalar job, executes once idempotently, and completes', function (): void {
    Queue::fake();
    DeferredTestQueuedForm::$executions = 0;
    DeferredTestQueuedForm::$throwTransient = false;

    $user = TestUser::query()->create(['name' => 'Queue User', 'email' => 'queue@test.local']);
    $form = new DeferredTestQueuedForm;

    // 1. Validation failure returns 422 and never inserts or dispatches.
    $badToken = $form->toInertiaProps(deferredRequestFor($user))['contextToken'];
    expect(static fn () => $form->submit(deferredRequestFor($user, 'POST', '/submit', [
        'contextToken' => $badToken,
        'title' => '',
    ], json: true)))->toThrow(FormValidationException::class);

    expect(DB::table('form_deferred_submissions')->count())->toBe(0);
    Queue::assertNothingPushed();

    // 2. Valid submission stores encrypted row (zero plaintext!) and dispatches scalar-only job.
    $token = $form->toInertiaProps(deferredRequestFor($user))['contextToken'];
    $response = $form->submit(deferredRequestFor($user, 'POST', '/submit', [
        'contextToken' => $token,
        'title' => 'Confidential Deal 99',
        'notes' => 'SuperSensitiveNoteXYZ',
    ], json: true));

    $body = $response->getData(true);
    expect($body['postSubmit'])->toBe('show_receipt');
    expect($body['receipt']['status'])->toBe('queued');
    $submissionId = (string) $body['receipt']['submissionId'];
    expect($body['receipt']['statusEndpoint'])->toBe("/_form-builder/deferred-queued-form/submissions/{$submissionId}/status");

    $row = DB::table('form_deferred_submissions')->where('id', $submissionId)->first();
    expect($row)->not->toBeNull();
    expect((string) $row->payload)->not->toContain('Confidential Deal 99');
    expect((string) $row->payload)->not->toContain('SuperSensitiveNoteXYZ');
    expect($row->status)->toBe('queued');

    $pushedJob = null;
    Queue::assertPushed(ProcessDeferredSubmissionJob::class, static function (ProcessDeferredSubmissionJob $job) use ($submissionId, &$pushedJob): bool {
        $pushedJob = $job;

        return $job->deferredSubmissionId === $submissionId
            && $job->queue === 'forms'
            && $job->tries === 2
            && $job->backoff() === [5, 15];
    });

    // 3. Replaying the submit with the same token does NOT insert duplicate row or push duplicate job.
    $form->submit(deferredRequestFor($user, 'POST', '/submit', [
        'contextToken' => $token,
        'title' => 'Confidential Deal 99',
        'notes' => 'SuperSensitiveNoteXYZ',
    ], json: true));
    expect(DB::table('form_deferred_submissions')->count())->toBe(1);
    Queue::assertPushed(ProcessDeferredSubmissionJob::class, 1);

    // 4. Executing the job twice executes handle() exactly once (CAS claim idempotency).
    $pushedJob->handle();
    $pushedJob->handle();

    expect(DeferredTestQueuedForm::$executions)->toBe(1);
    expect(Project::query()->count())->toBe(1);
    expect(Project::query()->firstOrFail()->title)->toBe('Confidential Deal 99');

    $completed = DB::table('form_deferred_submissions')->where('id', $submissionId)->first();
    expect($completed->status)->toBe('completed');
    expect($completed->attempts)->toBe(1);
    expect($completed->completed_at)->not->toBeNull();
    $decodedResult = json_decode((string) $completed->result, true, 512, JSON_THROW_ON_ERROR);
    expect($decodedResult['receipt']['reference'])->toBe('Q-100');
});

it('schedules deferred submissions in UTC when scheduledForField is in the future and queues immediately when in the past', function (): void {
    Queue::fake();

    $user = TestUser::query()->create(['name' => 'Sched User', 'email' => 'sched@test.local']);
    $form = new DeferredScheduledTestForm;

    $future = CarbonImmutable::now('UTC')->addHours(2);
    $tokenFuture = $form->toInertiaProps(deferredRequestFor($user))['contextToken'];
    $respFuture = $form->submit(deferredRequestFor($user, 'POST', '/submit', [
        'contextToken' => $tokenFuture,
        'title' => 'Future Launch',
        'publish_at' => $future->format(DateTimeInterface::ATOM),
    ], json: true));

    $futureData = $respFuture->getData(true);
    expect($futureData['receipt']['status'])->toBe('scheduled');
    expect($futureData['receipt']['scheduledFor'])->not->toBeNull();

    $futureId = (string) $futureData['receipt']['submissionId'];
    $futureRow = DB::table('form_deferred_submissions')->where('id', $futureId)->first();
    expect($futureRow->status)->toBe('scheduled');
    expect($futureRow->scheduled_for)->not->toBeNull();

    Queue::assertPushed(ProcessDeferredSubmissionJob::class, static fn (ProcessDeferredSubmissionJob $job): bool => $job->deferredSubmissionId === $futureId && $job->delay !== null);

    // Past schedule falls back to immediate 'queued'.
    $tokenPast = $form->toInertiaProps(deferredRequestFor($user))['contextToken'];
    $respPast = $form->submit(deferredRequestFor($user, 'POST', '/submit', [
        'contextToken' => $tokenPast,
        'title' => 'Past Launch',
        'publish_at' => CarbonImmutable::now('UTC')->subMinutes(30)->format(DateTimeInterface::ATOM),
    ], json: true));

    $pastData = $respPast->getData(true);
    expect($pastData['receipt']['status'])->toBe('queued');
    expect($pastData['receipt']['scheduledFor'])->toBeNull();
});

it('re-binds and restores tenant context inside ProcessDeferredSubmissionJob and enforces strict 404 on status endpoint', function (): void {
    Queue::fake();
    DeferredTestQueuedForm::$executions = 0;
    DeferredTestQueuedForm::$throwTransient = false;
    DeferredTestQueuedForm::$observedTenantId = null;

    $activeTenant = 'tenant-alpha';
    $initializedTenants = [];
    $tornDown = false;

    FormBuilder::resolveTenantUsing(static function () use (&$activeTenant): ?string {
        return $activeTenant;
    });
    FormBuilder::initializeTenantForJobUsing(static function (?string $tenantId) use (&$initializedTenants, &$tornDown): Closure {
        $initializedTenants[] = $tenantId;

        return static function () use (&$tornDown): void {
            $tornDown = true;
        };
    });

    $alice = TestUser::query()->create(['name' => 'Alice T', 'email' => 'alice-def@test.local']);
    $bob = TestUser::query()->create(['name' => 'Bob T', 'email' => 'bob-def@test.local']);

    $form = new DeferredTestQueuedForm;
    $aliceAlphaToken = $form->toInertiaProps(deferredRequestFor($alice))['contextToken'];
    $bobAlphaToken = $form->toInertiaProps(deferredRequestFor($bob))['contextToken'];

    $resp = $form->submit(deferredRequestFor($alice, 'POST', '/submit', [
        'contextToken' => $aliceAlphaToken,
        'title' => 'Tenant Alpha Submission',
    ], json: true));
    $submissionId = (string) $resp->getData(true)['receipt']['submissionId'];

    // Switch ambient tenant to tenant-beta before running the job.
    $activeTenant = 'tenant-beta';
    $aliceBetaToken = $form->toInertiaProps(deferredRequestFor($alice))['contextToken'];

    $job = new ProcessDeferredSubmissionJob($submissionId, 'tenant-alpha');
    $job->handle();

    expect(DeferredTestQueuedForm::$observedTenantId)->toBe('tenant-alpha');
    expect($initializedTenants)->toBe(['tenant-alpha']);
    expect($tornDown)->toBeTrue();
    // Resolver restored back to tenant-beta after job exit.
    expect(FormBuilder::resolveTenantId())->toBe('tenant-beta');

    // Status polling: same tenant + same owner -> 200 OK.
    $activeTenant = 'tenant-alpha';
    $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceAlphaToken)
        ->getJson("/_form-builder/deferred-queued-form/submissions/{$submissionId}/status")
        ->assertOk()
        ->assertJsonPath('id', $submissionId)
        ->assertJsonPath('status', 'completed')
        ->assertJsonPath('attempts', 1);

    // Same tenant, different owner -> 404.
    $this->actingAs($bob)
        ->withHeader('X-Form-Context-Token', $bobAlphaToken)
        ->getJson("/_form-builder/deferred-queued-form/submissions/{$submissionId}/status")
        ->assertNotFound()
        ->assertJsonPath('error', 'submission_not_found');

    // Invalid UUID -> 404.
    $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceAlphaToken)
        ->getJson('/_form-builder/deferred-queued-form/submissions/not-a-uuid/status')
        ->assertNotFound()
        ->assertJsonPath('error', 'submission_not_found');

    // Different tenant, same owner -> 404.
    $activeTenant = 'tenant-beta';
    $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceBetaToken)
        ->getJson("/_form-builder/deferred-queued-form/submissions/{$submissionId}/status")
        ->assertNotFound()
        ->assertJsonPath('error', 'submission_not_found');
});

it('fails tampered payloads immediately without retry and transitions transient failures to failed after max_attempts', function (): void {
    Queue::fake();
    DeferredTestQueuedForm::$executions = 0;
    DeferredTestQueuedForm::$throwTransient = true;

    $store = app(DeferredSubmissionStore::class);

    // 1. Tampered ciphertext context (__fb_ctx mismatch) fails immediately on attempt 1.
    $createdTampered = $store->createOrFind(
        tenantId: 'tenant-1',
        formKey: 'deferred-queued-form',
        formClass: DeferredTestQueuedForm::class,
        formVersion: 1,
        ownerKey: 'user:1',
        actorType: TestUser::class,
        actorId: '1',
        subjectType: null,
        subjectId: null,
        actionName: null,
        idempotencyKey: 'idem-tampered',
        status: 'queued',
        queueConnection: null,
        queueName: null,
        scheduledFor: null,
        maxAttempts: 3,
        envelope: ['validated' => ['title' => 'Real']],
    );
    $tamperedId = (string) $createdTampered['row']->id;

    // Overwrite encrypted payload with mismatched context.
    DB::table('form_deferred_submissions')->where('id', $tamperedId)->update([
        'payload' => Crypt::encryptString(json_encode([
            '__fb_ctx' => 'deferred:other-tenant:deferred-queued-form:'.$tamperedId,
            'validated' => ['title' => 'Transplanted'],
        ], JSON_THROW_ON_ERROR)),
    ]);

    (new ProcessDeferredSubmissionJob($tamperedId, 'tenant-1'))->handle();

    $tamperedRow = DB::table('form_deferred_submissions')->where('id', $tamperedId)->first();
    expect($tamperedRow->status)->toBe('failed');
    expect($tamperedRow->failed_at)->not->toBeNull();
    expect(DeferredTestQueuedForm::$executions)->toBe(0);

    // 2. Transient failure requeues on attempt 1 (< max_attempts=2) and marks failed on attempt 2.
    $createdTransient = $store->createOrFind(
        tenantId: null,
        formKey: 'deferred-queued-form',
        formClass: DeferredTestQueuedForm::class,
        formVersion: 1,
        ownerKey: 'user:1',
        actorType: null,
        actorId: null,
        subjectType: null,
        subjectId: null,
        actionName: null,
        idempotencyKey: 'idem-transient',
        status: 'queued',
        queueConnection: null,
        queueName: null,
        scheduledFor: null,
        maxAttempts: 2,
        envelope: ['validated' => ['title' => 'Retry Me'], 'persistable' => ['title' => 'Retry Me']],
    );
    $transientId = (string) $createdTransient['row']->id;

    $job = new ProcessDeferredSubmissionJob($transientId, null, tries: 2);
    expect(static fn () => $job->handle())->toThrow(RuntimeException::class, 'Temporary downstream outage');

    $afterFirst = DB::table('form_deferred_submissions')->where('id', $transientId)->first();
    expect($afterFirst->status)->toBe('queued');
    expect($afterFirst->attempts)->toBe(1);

    // Attempt 2 exhausts max_attempts and marks failed.
    $job->handle();
    $afterSecond = DB::table('form_deferred_submissions')->where('id', $transientId)->first();
    expect($afterSecond->status)->toBe('failed');
    expect($afterSecond->attempts)->toBe(2);
    expect($afterSecond->failed_at)->not->toBeNull();
    expect($afterSecond->error_message)->toBe('max_attempts_exceeded');
    expect($tamperedRow->error_message)->toBe('payload_verification_failed');
    expect($store->toStatusArray($afterFirst)['error'])->toBeNull();
    expect($store->toStatusArray($afterSecond)['error'])->toBe('The submission failed after the maximum number of attempts.');
    expect($store->toStatusArray($afterSecond)['error'])->not->toContain('Temporary downstream outage');
});

it('rejects cross-owner idempotency collisions, marks dispatch failures cleanly, logs safe correlation keys, and dead-letters exhausted jobs', function (): void {
    Log::spy();
    DeferredTestQueuedForm::$executions = 0;
    DeferredTestQueuedForm::$throwTransient = true;

    $store = app(DeferredSubmissionStore::class);

    // 1. Cross-owner idempotency collision throws InvalidContextTokenException.
    $store->createOrFind(
        tenantId: 'tenant-x',
        formKey: 'deferred-queued-form',
        formClass: DeferredTestQueuedForm::class,
        formVersion: 1,
        ownerKey: 'user:alice',
        actorType: TestUser::class,
        actorId: '1',
        subjectType: null,
        subjectId: null,
        actionName: null,
        idempotencyKey: 'shared-idem-key',
        status: 'queued',
        queueConnection: null,
        queueName: null,
        scheduledFor: null,
        maxAttempts: 2,
        envelope: ['validated' => ['title' => 'Alice Only']],
    );

    expect(static fn () => $store->createOrFind(
        tenantId: 'tenant-x',
        formKey: 'deferred-queued-form',
        formClass: DeferredTestQueuedForm::class,
        formVersion: 1,
        ownerKey: 'user:bob',
        actorType: TestUser::class,
        actorId: '2',
        subjectType: null,
        subjectId: null,
        actionName: null,
        idempotencyKey: 'shared-idem-key',
        status: 'queued',
        queueConnection: null,
        queueName: null,
        scheduledFor: null,
        maxAttempts: 2,
        envelope: ['validated' => ['title' => 'Bob Steal']],
    ))->toThrow(InvalidContextTokenException::class);

    // 2. Dispatch failure marks orphaned row failed with dispatch_failed and logs structured error.
    $originalDispatcher = app(BusDispatcher::class);
    $failingDispatcher = new class implements BusDispatcher
    {
        public function dispatch($command)
        {
            throw new RuntimeException('REDIS_SECRET_URI');
        }

        public function dispatchSync($command, $handler = null)
        {
            throw new RuntimeException('REDIS_SECRET_URI');
        }

        public function dispatchNow($command, $handler = null)
        {
            throw new RuntimeException('REDIS_SECRET_URI');
        }

        public function hasCommandHandler($command): bool
        {
            return false;
        }

        public function getCommandHandler($command)
        {
            return false;
        }

        public function pipeThrough(array $pipes)
        {
            return $this;
        }

        public function map(array $map)
        {
            return $this;
        }
    };
    app()->instance(BusDispatcher::class, $failingDispatcher);

    $user = TestUser::query()->create(['name' => 'Dispatch Fail', 'email' => 'df@test.local']);
    $form = new DeferredTestQueuedForm;
    $token = $form->toInertiaProps(deferredRequestFor($user))['contextToken'];

    try {
        expect(static fn () => $form->submit(deferredRequestFor($user, 'POST', '/submit', [
            'contextToken' => $token,
            'title' => 'Will Fail Dispatch',
        ], json: true)))->toThrow(RuntimeException::class, 'REDIS_SECRET_URI');
    } finally {
        app()->instance(BusDispatcher::class, $originalDispatcher);
    }

    $failedDispatchRow = DB::table('form_deferred_submissions')
        ->where('owner_key', 'user:'.$user->id)
        ->first();
    expect($failedDispatchRow)->not->toBeNull();
    expect($failedDispatchRow->status)->toBe('failed');
    expect($failedDispatchRow->error_message)->toBe('dispatch_failed');

    // Retrying with the same token does NOT fake queued status.
    $retryResp = $form->submit(deferredRequestFor($user, 'POST', '/submit', [
        'contextToken' => $token,
        'title' => 'Will Fail Dispatch',
    ], json: true))->getData(true);
    expect($retryResp['receipt']['status'])->toBe('failed');
    expect($retryResp['receipt']['message'])->toBe('The submission could not be queued for processing.');

    Log::shouldHaveReceived('error')->withArgs(static function (string $message, array $context): bool {
        return $message === 'Failed to dispatch deferred form submission job.'
            && $context['reason_code'] === 'dispatch_failed'
            && $context['exception'] === RuntimeException::class
            && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'REDIS_SECRET_URI');
    });

    // 3. Exhausted attempts dead-letter via $this->job->fail($exception) and emit structured error log.
    $exhausted = $store->createOrFind(
        tenantId: null,
        formKey: 'deferred-queued-form',
        formClass: DeferredTestQueuedForm::class,
        formVersion: 1,
        ownerKey: 'user:1',
        actorType: null,
        actorId: null,
        subjectType: null,
        subjectId: null,
        actionName: null,
        idempotencyKey: 'idem-deadletter',
        status: 'queued',
        queueConnection: null,
        queueName: null,
        scheduledFor: null,
        maxAttempts: 1,
        envelope: ['validated' => ['title' => 'Dead Letter'], 'persistable' => ['title' => 'Dead Letter']],
    );

    $failedThrowable = null;
    $mockQueueJob = Mockery::mock(QueueJob::class);
    $mockQueueJob->shouldReceive('fail')->once()->withArgs(static function (Throwable $e) use (&$failedThrowable): bool {
        $failedThrowable = $e;

        return true;
    });

    $deadLetterJob = new ProcessDeferredSubmissionJob((string) $exhausted['row']->id, null, tries: 1);
    $deadLetterJob->setJob($mockQueueJob);
    $deadLetterJob->handle();

    expect($failedThrowable)->toBeInstanceOf(RuntimeException::class);
    Log::shouldHaveReceived('error')->withArgs(static function (string $message, array $context): bool {
        return $message === 'Deferred submission exhausted maximum retry attempts.'
            && $context['reason_code'] === 'max_attempts_exceeded'
            && $context['attempt'] === 1
            && $context['max_attempts'] === 1
            && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'Temporary downstream outage');
    });
});

it('reserves quota atomically on deferred enqueue without double-counting, persists pre-hashed consent IP, and fails closed on FormClosedException/QuotaExceededException', function (): void {
    Queue::fake();
    Log::spy();

    $salt = 'deferred_consent_salt_2026';
    config()->set('form-builder.compliance.ip_hash_salt', $salt);
    $this->app->forgetInstance(ConsentSnapshotRecorder::class);

    $quotaConsentForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'deferred-quota-consent';
        }

        public function configure(FormConfig $config): void
        {
            $config
                ->queued(enabled: true, maxAttempts: 3)
                ->maxSubmissions(1)
                ->captureConsentSnapshot(true);
        }

        public function schema(): array
        {
            return [
                TextInput::make('full_name')->required(),
                Checkbox::make('accepted_terms')
                    ->label('Terms')
                    ->consentText('I, {{ full_name }}, agree.')
                    ->captureConsentSnapshot()
                    ->required(),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return ['ok' => true];
        }
    };
    $user = TestUser::query()->create(['name' => 'Def Quota User', 'email' => 'def-qc@test.local']);

    $token1 = $quotaConsentForm->toInertiaProps(deferredRequestFor($user))['contextToken'];
    $req1 = deferredRequestFor($user, 'POST', '/submit', [
        'contextToken' => $token1,
        'full_name' => 'Ada',
        'accepted_terms' => true,
    ], json: true);
    $req1->server->set('REMOTE_ADDR', '198.51.100.77');
    $req1->headers->set('User-Agent', 'DeferredAgent/2.0');

    $resp1 = $quotaConsentForm->submit($req1);
    $subId = (string) $resp1->getData(true)['receipt']['submissionId'];

    // Slot reserved immediately on enqueue (submission_count === 1).
    expect((int) DB::table('form_quota_counters')->where('form_key', 'deferred-quota-consent')->value('submission_count'))->toBe(1);

    // Raw IP must NOT appear anywhere in decrypted envelope; ipHash matches HMAC-SHA256.
    $store = app(DeferredSubmissionStore::class);
    $row = $store->findByIdAndTenant($subId, null);
    $envelope = $store->decryptPayload($row);
    expect($envelope['quotaReserved'])->toBeTrue();
    expect($envelope['ipHash'])->toBe(hash_hmac('sha256', '198.51.100.77', $salt));
    expect($envelope['userAgent'])->toBe('DeferredAgent/2.0');
    expect(json_encode($envelope, JSON_THROW_ON_ERROR))->not->toContain('198.51.100.77');

    // Second enqueue hits 409 quota_exceeded and inserts no second deferred row.
    $token2 = $quotaConsentForm->toInertiaProps(deferredRequestFor($user))['contextToken'];
    $req2 = deferredRequestFor($user, 'POST', '/submit', [
        'contextToken' => $token2,
        'full_name' => 'Grace',
        'accepted_terms' => true,
    ], json: true);
    expect($quotaConsentForm->submit($req2)->getStatusCode())->toBe(409);
    expect(DB::table('form_deferred_submissions')->where('form_key', 'deferred-quota-consent')->count())->toBe(1);

    // Executing job does NOT double-count quota AND records pre-hashed IP + User-Agent into form_consent_snapshots.
    (new ProcessDeferredSubmissionJob($subId, null))->handle();
    expect((int) DB::table('form_quota_counters')->where('form_key', 'deferred-quota-consent')->value('submission_count'))->toBe(1);
    $consentRow = DB::table('form_consent_snapshots')->where('form_key', 'deferred-quota-consent')->first();
    expect($consentRow)->not->toBeNull();
    expect($consentRow->ip_hash)->toBe(hash_hmac('sha256', '198.51.100.77', $salt));
    expect($consentRow->user_agent)->toBe('DeferredAgent/2.0');

    // Legacy deferred row with quotaReserved=false hitting FormClosedException or QuotaExceededException
    // fails immediately with no retry and no $job->fail() dead-letter.
    $quotaRow = $store->createOrFind(
        tenantId: null,
        formKey: 'deferred-quota-consent',
        formClass: $quotaConsentForm::class,
        formVersion: 1,
        ownerKey: 'user:'.$user->id,
        actorType: null,
        actorId: null,
        subjectType: null,
        subjectId: null,
        actionName: null,
        idempotencyKey: 'idem-quota-fail-job',
        status: 'queued',
        queueConnection: null,
        queueName: null,
        scheduledFor: null,
        maxAttempts: 3,
        envelope: ['validated' => ['full_name' => 'Late'], 'persistable' => ['full_name' => 'Late'], 'quotaReserved' => false],
    )['row'];

    $mockJob = Mockery::mock(QueueJob::class);
    $mockJob->shouldNotReceive('fail');
    $quotaJob = new ProcessDeferredSubmissionJob((string) $quotaRow->id, null, tries: 3);
    $quotaJob->setJob($mockJob);
    $quotaJob->handle();

    $failedQuotaRow = DB::table('form_deferred_submissions')->where('id', $quotaRow->id)->first();
    expect($failedQuotaRow->status)->toBe('failed');
    expect($failedQuotaRow->error_message)->toBe('quota_exceeded');
    expect($store->toStatusArray($failedQuotaRow)['error'])->toBe('This form has reached its maximum number of submissions.');

    $closedForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'deferred-closed-job';
        }

        public function configure(FormConfig $config): void
        {
            $config->queued(enabled: true)->availableBetween(null, CarbonImmutable::now('UTC')->subMinute());
        }

        public function schema(): array
        {
            return [TextInput::make('title')];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };
    $closedRow = $store->createOrFind(
        tenantId: null,
        formKey: 'deferred-closed-job',
        formClass: $closedForm::class,
        formVersion: 1,
        ownerKey: 'user:'.$user->id,
        actorType: null,
        actorId: null,
        subjectType: null,
        subjectId: null,
        actionName: null,
        idempotencyKey: 'idem-closed-fail-job',
        status: 'queued',
        queueConnection: null,
        queueName: null,
        scheduledFor: null,
        maxAttempts: 3,
        envelope: ['validated' => ['title' => 'Closed'], 'persistable' => ['title' => 'Closed'], 'quotaReserved' => false],
    )['row'];

    $mockClosedJob = Mockery::mock(QueueJob::class);
    $mockClosedJob->shouldNotReceive('fail');
    $closedJob = new ProcessDeferredSubmissionJob((string) $closedRow->id, null, tries: 3);
    $closedJob->setJob($mockClosedJob);
    $closedJob->handle();

    $failedClosedRow = DB::table('form_deferred_submissions')->where('id', $closedRow->id)->first();
    expect($failedClosedRow->status)->toBe('failed');
    expect($failedClosedRow->error_message)->toBe('form_closed');
    expect($store->toStatusArray($failedClosedRow)['error'])->toBe('This form is not currently accepting submissions.');
});

it('wraps createOrFind() inserts in a SAVEPOINT inside outer transactions and honors non-default connection names', function (): void {
    Queue::fake();

    // 1. Force a unique-constraint collision on insert inside an outer transaction:
    //    the nested transaction SAVEPOINT keeps the outer transaction alive and returns created: false.
    $realConnection = DB::connection();
    $state = (object) ['firstCalls' => 0];
    $proxyConnection = new class($realConnection, $state) extends SQLiteConnection
    {
        public function __construct(
            private readonly SQLiteConnection $base,
            private readonly object $state,
        ) {
            parent::__construct($base->getPdo(), $base->getDatabaseName(), $base->getTablePrefix(), $base->getConfig());
        }

        public function query(): QueryBuilder
        {
            return new class($this, $this->getQueryGrammar(), $this->getPostProcessor(), $this->state) extends QueryBuilder
            {
                public function __construct(
                    ConnectionInterface $connection,
                    $grammar,
                    $processor,
                    private readonly object $state,
                ) {
                    parent::__construct($connection, $grammar, $processor);
                }

                public function first($columns = ['*'])
                {
                    $this->state->firstCalls++;
                    // Miss the duplicate call's pre-insert SELECT once to force the INSERT unique-constraint race path.
                    if ($this->state->firstCalls === 3) {
                        return null;
                    }

                    return parent::first($columns);
                }
            };
        }
    };
    $proxyResolver = new class($proxyConnection) implements ConnectionResolverInterface
    {
        public function __construct(private readonly SQLiteConnection $proxy) {}

        public function connection($name = null): ConnectionInterface
        {
            return $this->proxy;
        }

        public function getDefaultConnection(): string
        {
            return 'testing';
        }

        public function setDefaultConnection($name): void {}
    };

    $racyStore = new DeferredSubmissionStore($proxyResolver);

    $result = $proxyConnection->transaction(static function () use ($racyStore): array {
        $initial = $racyStore->createOrFind(
            tenantId: 'tenant-sp',
            formKey: 'deferred-queued-form',
            formClass: DeferredTestQueuedForm::class,
            formVersion: 1,
            ownerKey: 'user:1',
            actorType: null,
            actorId: null,
            subjectType: null,
            subjectId: null,
            actionName: null,
            idempotencyKey: 'idem-savepoint-race',
            status: 'queued',
            queueConnection: null,
            queueName: null,
            scheduledFor: null,
            maxAttempts: 3,
            envelope: ['validated' => ['title' => 'First']],
        );

        $duplicate = $racyStore->createOrFind(
            tenantId: 'tenant-sp',
            formKey: 'deferred-queued-form',
            formClass: DeferredTestQueuedForm::class,
            formVersion: 1,
            ownerKey: 'user:1',
            actorType: null,
            actorId: null,
            subjectType: null,
            subjectId: null,
            actionName: null,
            idempotencyKey: 'idem-savepoint-race',
            status: 'queued',
            queueConnection: null,
            queueName: null,
            scheduledFor: null,
            maxAttempts: 3,
            envelope: ['validated' => ['title' => 'Duplicate']],
        );

        // Subsequent write in the SAME outer transaction proves outer tx was not aborted.
        Project::query()->create(['title' => 'Outer Tx Survived', 'status' => 'ok']);

        return ['initial' => $initial, 'duplicate' => $duplicate];
    });

    expect($result['initial']['created'])->toBeTrue();
    expect($result['duplicate']['created'])->toBeFalse();
    expect($result['duplicate']['row']->id)->toBe($result['initial']['row']->id);
    expect($state->firstCalls)->toBe(4);
    expect(Project::query()->where('title', 'Outer Tx Survived')->exists())->toBeTrue();

    // 2. Non-default connectionName is honored by both DeferredSubmissionStore::createOrFind() and AbstractForm::submit().
    config()->set('database.connections.deferred_alt', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);
    DB::purge('deferred_alt');

    $previousDefault = DB::getDefaultConnection();
    try {
        DB::setDefaultConnection('deferred_alt');
        $migration = require __DIR__.'/../../database/migrations/create_form_deferred_submissions_table.php.stub';
        $migration->up();
        Schema::connection('deferred_alt')->create('projects', static function ($table): void {
            $table->id();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->timestamps();
        });
    } finally {
        DB::setDefaultConnection($previousDefault);
    }

    $store = app(DeferredSubmissionStore::class);
    $altRecord = $store->createOrFind(
        tenantId: null,
        formKey: 'deferred-queued-form',
        formClass: DeferredTestQueuedForm::class,
        formVersion: 1,
        ownerKey: 'user:alt',
        actorType: null,
        actorId: null,
        subjectType: null,
        subjectId: null,
        actionName: null,
        idempotencyKey: 'idem-alt-conn',
        status: 'queued',
        queueConnection: null,
        queueName: null,
        scheduledFor: null,
        maxAttempts: 2,
        envelope: ['validated' => ['title' => 'Alt Conn']],
        connectionName: 'deferred_alt',
    );
    expect($altRecord['created'])->toBeTrue();
    expect(DB::connection('deferred_alt')->table('form_deferred_submissions')->where('id', $altRecord['row']->id)->exists())->toBeTrue();
    expect(DB::connection('testing')->table('form_deferred_submissions')->where('id', $altRecord['row']->id)->exists())->toBeFalse();

    // AbstractForm::submit() passes $this->record?->getConnectionName() to createOrFind().
    $altProject = new Project;
    $altProject->setConnection('deferred_alt');
    $altProject->forceFill(['title' => 'Alt Project', 'status' => 'draft'])->save();

    $user = TestUser::query()->create(['name' => 'Alt User', 'email' => 'alt-conn@test.local']);
    $form = DeferredTestQueuedForm::make()->forRecord($altProject);
    $token = $form->toInertiaProps(deferredRequestFor($user))['contextToken'];
    $resp = $form->submit(deferredRequestFor($user, 'POST', '/submit', [
        'contextToken' => $token,
        'title' => 'Alt Form Submission',
    ], json: true));
    $altSubId = (string) $resp->getData(true)['receipt']['submissionId'];

    expect(DB::connection('deferred_alt')->table('form_deferred_submissions')->where('id', $altSubId)->exists())->toBeTrue();
    expect(DB::connection('testing')->table('form_deferred_submissions')->where('id', $altSubId)->exists())->toBeFalse();
});
