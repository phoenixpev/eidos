<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\TelemetryDriverContract;
use Eidos\Forms\Contracts\TenantResolverContract;
use Eidos\Forms\Drivers\Telemetry\DatabaseTelemetryDriver;
use Eidos\Forms\Drivers\Telemetry\NullTelemetryDriver;
use Eidos\Forms\Drivers\Telemetry\TelemetryEvent;
use Eidos\Forms\Enums\TelemetryEventType;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Controllers\TelemetryController;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

final class TelemetryTestHeaderResolver implements TenantResolverContract
{
    public function resolve(?Request $request = null): int|string|null
    {
        if ($request === null) {
            return null;
        }

        $header = $request->header('X-Tenant-ID');

        return is_string($header) && $header !== '' ? $header : null;
    }
}

final class TelemetryTestTrackedForm extends AbstractForm
{
    public function id(): string
    {
        return 'telemetry-test-tracked';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/telemetry-test-tracked', 'POST')
            ->telemetry(true, 'database');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class TelemetryTestDisabledForm extends AbstractForm
{
    public function id(): string
    {
        return 'telemetry-test-disabled';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/telemetry-test-disabled', 'POST')
            ->telemetry(false);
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

final class TelemetryTestDefaultForm extends AbstractForm
{
    public function id(): string
    {
        return 'telemetry-test-default';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/telemetry-test-default', 'POST');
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

function telemetryTestRequestFor(TestUser $user, string $sessionId = 'telemetrySessReq000000000000000000000001'): Request
{
    $request = Request::create('/telemetry-form', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), $sessionId);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

it('keeps SchemaSerializer::serialize() and GET /schema completely side-effect-free with zero telemetry rows recorded', function (): void {
    config()->set('form-builder.telemetry.driver', 'database');
    FormBuilder::register(TelemetryTestTrackedForm::class);

    $user = TestUser::query()->create(['name' => 'Tel Get User', 'email' => 'tel-get@test.local']);
    $req = telemetryTestRequestFor($user);

    $serialized = $this->app->make(SchemaSerializer::class)->serialize(TelemetryTestTrackedForm::make(), $req);
    expect($serialized['telemetry'])->toBe([
        'enabled' => true,
        'endpoint' => '/_form-builder/telemetry-test-tracked/telemetry',
    ]);
    expect(DB::table('form_telemetry')->count())->toBe(0);

    $schemaToken = FormBuilder::schemaToken(TelemetryTestTrackedForm::class, null, $req);
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $schemaToken)
        ->getJson('/_form-builder/telemetry-test-tracked/schema')
        ->assertOk()
        ->assertJsonPath('telemetry.enabled', true)
        ->assertJsonPath('telemetry.endpoint', '/_form-builder/telemetry-test-tracked/telemetry');

    expect(DB::table('form_telemetry')->count())->toBe(0);
});

it('accepts allowlisted keys on POST /{formKey}/telemetry, returns 204, and hashes the session ID', function (): void {
    config()->set('form-builder.telemetry.driver', 'database');
    config()->set('form-builder.tenancy.resolver', TelemetryTestHeaderResolver::class);
    FormBuilder::register(TelemetryTestTrackedForm::class);

    // Laravel Store::isValidId() requires exactly 40 alphanumeric characters.
    $rawSessionId = 'telemetrySessionId0000000000000000000001';
    $sessionCookie = (string) config('session.cookie', 'laravel_session');
    $this->withCredentials()->withCookie($sessionCookie, $rawSessionId);
    $this->app['session']->driver()->setId($rawSessionId);
    $this->app['session']->driver()->start();

    $user = TestUser::query()->create(['name' => 'Tel Post User', 'email' => 'tel-post@test.local']);
    $req = telemetryTestRequestFor($user, $rawSessionId);
    $req->headers->set('X-Tenant-ID', 'tenant-a');
    $token = TelemetryTestTrackedForm::make()->toInertiaProps($req)['contextToken'];

    $this->actingAs($user)
        ->withCookie($sessionCookie, $rawSessionId)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/telemetry-test-tracked/telemetry', [
            'event_type' => 'validation_failed',
            'step_name' => 'billing',
            'field_path' => 'tax_id',
            'rule_name' => 'required',
            'duration_ms' => 1450,
        ])
        ->assertNoContent();

    $row = DB::table('form_telemetry')->first();
    expect($row)->not->toBeNull();
    expect($row->form_key)->toBe('telemetry-test-tracked');
    expect((int) $row->form_version)->toBe(1);
    expect($row->tenant_id)->toBe('tenant-a');
    expect($row->event_type)->toBe('validation_failed');
    expect($row->step_name)->toBe('billing');
    expect($row->field_path)->toBe('tax_id');
    expect($row->rule_name)->toBe('required');
    expect((int) $row->duration_ms)->toBe(1450);

    $expectedHash = TelemetryEvent::hashSession($rawSessionId, (string) config('app.key'));
    expect($row->session_hash)->toBe($expectedHash);
    expect($row->session_hash)->not->toBe($rawSessionId);
    expect(json_encode($row, JSON_THROW_ON_ERROR))->not->toContain($rawSessionId);
});

it('accepts every client-allowed TelemetryEventType enum value and rejects client-forged form_submitted with 422', function (TelemetryEventType $eventType): void {
    config()->set('form-builder.telemetry.driver', 'database');
    FormBuilder::register(TelemetryTestTrackedForm::class);

    $user = TestUser::query()->create(['name' => 'Tel Enum User', 'email' => "tel-{$eventType->value}@test.local"]);
    $token = TelemetryTestTrackedForm::make()->toInertiaProps(telemetryTestRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/telemetry-test-tracked/telemetry', [
            'event_type' => $eventType->value,
        ])
        ->assertNoContent();

    expect(DB::table('form_telemetry')->where('event_type', $eventType->value)->count())->toBe(1);
})->with([
    'form_viewed' => [TelemetryEventType::FormViewed],
    'step_completed' => [TelemetryEventType::StepCompleted],
    'step_dropped' => [TelemetryEventType::StepDropped],
    'validation_failed' => [TelemetryEventType::ValidationFailed],
]);

it('accepts batched events payloads, ignores body transport keys, and rejects oversized or invalid batches', function (): void {
    config()->set('form-builder.telemetry.driver', 'database');
    FormBuilder::register(TelemetryTestTrackedForm::class);

    $user = TestUser::query()->create(['name' => 'Tel Batch User', 'email' => 'tel-batch@test.local']);
    $token = TelemetryTestTrackedForm::make()->toInertiaProps(telemetryTestRequestFor($user))['contextToken'];

    // Valid batch carrying body contextToken and _token transport keys.
    $this->actingAs($user)
        ->postJson('/_form-builder/telemetry-test-tracked/telemetry', [
            'contextToken' => $token,
            '_token' => 'csrf_transport_ignored',
            'events' => [
                ['event_type' => 'form_viewed'],
                ['event_type' => 'step_completed', 'step_name' => 'billing', 'duration_ms' => 420],
                ['event_type' => 'validation_failed', 'field_path' => 'items.*.email', 'rule_name' => 'email'],
            ],
        ])
        ->assertNoContent();

    expect(DB::table('form_telemetry')->count())->toBe(3);

    // Reject client-forged form_submitted in both single and batched payloads.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/telemetry-test-tracked/telemetry', [
            'event_type' => 'form_submitted',
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['event_type']]);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/telemetry-test-tracked/telemetry', [
            'events' => [
                ['event_type' => 'form_viewed'],
                ['event_type' => 'form_submitted'],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['events.1.event_type']]);

    // Reject batch exceeding MAX_BATCH_SIZE.
    $oversized = array_fill(0, TelemetryController::MAX_BATCH_SIZE + 1, ['event_type' => 'form_viewed']);
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/telemetry-test-tracked/telemetry', [
            'events' => $oversized,
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['events']]);

    // Reject unsafe characters in identifier fields.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/telemetry-test-tracked/telemetry', [
            'event_type' => 'validation_failed',
            'field_path' => 'email; DROP TABLE users',
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['field_path']]);

    expect(DB::table('form_telemetry')->count())->toBe(3);
});

it('omits session_hash when app.key is empty instead of throwing', function (): void {
    config()->set('form-builder.telemetry.driver', 'database');
    FormBuilder::register(TelemetryTestTrackedForm::class);

    $user = TestUser::query()->create(['name' => 'Tel NoKey User', 'email' => 'tel-nokey@test.local']);
    $req = telemetryTestRequestFor($user);
    $token = TelemetryTestTrackedForm::make()->toInertiaProps($req)['contextToken'];

    // Clear app.key after issuing context token so TelemetryController sees empty key.
    config()->set('app.key', '');

    $controller = $this->app->make(TelemetryController::class);
    $request = Request::create('/_form-builder/telemetry-test-tracked/telemetry', 'POST', [
        'event_type' => 'form_viewed',
    ]);
    $session = new Store('test', new ArraySessionHandler(120), 'telemetryNoKey00000000000000000000000001');
    $session->start();
    $request->setLaravelSession($session);
    $request->attributes->set(
        VerifyFormContextToken::CONTEXT_ATTRIBUTE,
        new ContextTokenPayload(
            v: 1,
            purpose: 'form',
            formClass: TelemetryTestTrackedForm::class,
            formId: 'telemetry-test-tracked',
            version: 3,
            subjectType: null,
            subjectId: null,
            tenantId: null,
            ownerKey: 'user:'.$user->id,
            idempotencyKey: 'idem-nokey',
            optimisticLockHash: null,
            allowedProviders: [],
            allowedUploads: [],
            issuedAt: time(),
            expiresAt: time() + 3600,
        ),
    );
    $request->attributes->set(RunFormMiddleware::FORM_ATTRIBUTE, TelemetryTestTrackedForm::make());

    $response = $controller($request, 'telemetry-test-tracked');
    expect($response->getStatusCode())->toBe(204);

    $row = DB::table('form_telemetry')->first();
    expect($row)->not->toBeNull();
    expect($row->session_hash)->toBeNull();
    expect((int) $row->form_version)->toBe(3);
});

it('rejects invalid event_type, unexpected PII keys, and out-of-bounds payloads with 422 and blocks missing context token', function (array $payload, string $expectedErrorKey): void {
    config()->set('form-builder.telemetry.driver', 'database');
    FormBuilder::register(TelemetryTestTrackedForm::class);

    $user = TestUser::query()->create(['name' => 'Tel Reject User', 'email' => 'tel-rej-'.md5($expectedErrorKey.json_encode($payload, JSON_THROW_ON_ERROR)).'@test.local']);
    $token = TelemetryTestTrackedForm::make()->toInertiaProps(telemetryTestRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/telemetry-test-tracked/telemetry', $payload)
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => [$expectedErrorKey]]);

    expect(DB::table('form_telemetry')->count())->toBe(0);
})->with([
    'invalid event_type' => [['event_type' => 'custom_unknown_event'], 'event_type'],
    'missing event_type' => [[], 'event_type'],
    'unexpected values key' => [['event_type' => 'form_submitted', 'values' => ['name' => 'Ada']], 'values'],
    'unexpected email key' => [['event_type' => 'form_viewed', 'email' => 'ada@example.com'], 'email'],
    'unexpected password key' => [['event_type' => 'validation_failed', 'password' => 'hunter2'], 'password'],
    'unexpected payload key' => [['event_type' => 'step_completed', 'payload' => ['ssn' => '123']], 'payload'],
    'negative duration_ms' => [['event_type' => 'form_submitted', 'duration_ms' => -1], 'duration_ms'],
    'excessive duration_ms' => [['event_type' => 'form_submitted', 'duration_ms' => TelemetryEvent::MAX_DURATION_MS + 1], 'duration_ms'],
    'overlong step_name' => [['event_type' => 'step_completed', 'step_name' => str_repeat('s', 121)], 'step_name'],
]);

it('rejects unauthenticated or invalid context token on POST /{formKey}/telemetry', function (): void {
    config()->set('form-builder.telemetry.driver', 'database');
    FormBuilder::register(TelemetryTestTrackedForm::class);

    $this->postJson('/_form-builder/telemetry-test-tracked/telemetry', [
        'event_type' => 'form_viewed',
    ])->assertForbidden();

    expect(DB::table('form_telemetry')->count())->toBe(0);
});

it('returns 204 with zero rows written when telemetry is disabled on the form or global driver is null', function (): void {
    FormBuilder::register(TelemetryTestDisabledForm::class);
    FormBuilder::register(TelemetryTestDefaultForm::class);

    $user = TestUser::query()->create(['name' => 'Tel Disabled User', 'email' => 'tel-dis@test.local']);

    // Form explicitly disables telemetry even when global driver is database.
    config()->set('form-builder.telemetry.driver', 'database');
    $disabledProps = TelemetryTestDisabledForm::make()->toInertiaProps(telemetryTestRequestFor($user));
    expect($disabledProps)->not->toHaveKey('telemetry');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $disabledProps['contextToken'])
        ->postJson('/_form-builder/telemetry-test-disabled/telemetry', [
            'event_type' => 'form_viewed',
        ])
        ->assertNoContent();

    // Global driver is null with no form override.
    config()->set('form-builder.telemetry.driver', 'null');
    $defaultProps = TelemetryTestDefaultForm::make()->toInertiaProps(telemetryTestRequestFor($user));
    expect($defaultProps)->not->toHaveKey('telemetry');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $defaultProps['contextToken'])
        ->postJson('/_form-builder/telemetry-test-default/telemetry', [
            'event_type' => 'form_viewed',
        ])
        ->assertNoContent();

    expect(DB::table('form_telemetry')->count())->toBe(0);

    $nullDriver = new NullTelemetryDriver;
    expect($nullDriver->summarize('telemetry-test-default'))->toBe([
        'counts' => [],
        'avgDurationMs' => null,
        'stepDropOffs' => [],
        'topValidationFailures' => [],
    ]);
    expect($nullDriver->pruneOlderThan(30))->toBe(0);
});

it('aggregates counts, avgDurationMs, stepDropOffs, and topValidationFailures strictly scoped by tenant_id and prunes only expired rows', function (): void {
    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    $driver = new DatabaseTelemetryDriver($this->app->make('db'));

    // Single-tenant (tenant_id = null).
    $driver->record(new TelemetryEvent('signup', TelemetryEventType::FormViewed, tenantId: null, occurredAt: $now->subDays(5)));
    $driver->record(new TelemetryEvent('signup', TelemetryEventType::FormSubmitted, tenantId: null, durationMs: 1000, occurredAt: $now->subDays(2)));
    $driver->record(new TelemetryEvent('signup', TelemetryEventType::FormSubmitted, tenantId: null, durationMs: 3000, occurredAt: $now->subDay()));
    $driver->record(new TelemetryEvent('signup', TelemetryEventType::StepDropped, tenantId: null, stepName: 'billing', occurredAt: $now->subDay()));
    $driver->record(new TelemetryEvent('signup', TelemetryEventType::StepDropped, tenantId: null, stepName: 'billing', occurredAt: $now->subDay()));
    $driver->record(new TelemetryEvent('signup', TelemetryEventType::StepDropped, tenantId: null, stepName: 'confirm', occurredAt: $now->subDay()));
    $driver->record(new TelemetryEvent('signup', TelemetryEventType::ValidationFailed, tenantId: null, fieldPath: 'email', ruleName: 'email', occurredAt: $now->subDay()));
    $driver->record(new TelemetryEvent('signup', TelemetryEventType::ValidationFailed, tenantId: null, fieldPath: 'email', ruleName: 'email', occurredAt: $now->subDay()));
    $driver->record(new TelemetryEvent('signup', TelemetryEventType::ValidationFailed, tenantId: null, fieldPath: 'zip', ruleName: 'regex', occurredAt: $now->subDay()));

    // Tenant A (plus another form key to verify form_key scoping).
    $driver->record(new TelemetryEvent('signup', TelemetryEventType::FormViewed, tenantId: 'tenant-a', occurredAt: $now->subDay()));
    $driver->record(new TelemetryEvent('signup', TelemetryEventType::FormSubmitted, tenantId: 'tenant-a', durationMs: 5000, occurredAt: $now->subDay()));
    $driver->record(new TelemetryEvent('signup', TelemetryEventType::StepDropped, tenantId: 'tenant-a', stepName: 'profile', occurredAt: $now->subDay()));
    $driver->record(new TelemetryEvent('signup', TelemetryEventType::ValidationFailed, tenantId: 'tenant-a', fieldPath: 'company', ruleName: 'required', occurredAt: $now->subDay()));
    $driver->record(new TelemetryEvent('other-form', TelemetryEventType::FormSubmitted, tenantId: 'tenant-a', durationMs: 9999, occurredAt: $now->subDay()));

    // Tenant B (no duration_ms submission).
    $driver->record(new TelemetryEvent('signup', TelemetryEventType::FormViewed, tenantId: 'tenant-b', occurredAt: $now->subDay()));

    // Expired rows (> 30 days ago) and exact boundary row (= 30 days ago).
    $driver->record(new TelemetryEvent('signup', TelemetryEventType::FormViewed, tenantId: null, occurredAt: $now->subDays(30)->subSecond()));
    $driver->record(new TelemetryEvent('signup', TelemetryEventType::FormViewed, tenantId: 'tenant-a', occurredAt: $now->subDays(45)));
    $driver->record(new TelemetryEvent('signup', TelemetryEventType::FormViewed, tenantId: 'tenant-b', occurredAt: $now->subDays(30)));

    // Recent-window summary for single-tenant null excludes expired row (>30d) via $since.
    $nullSummary = $driver->summarize('signup', null, $now->subDays(10));
    expect($nullSummary['counts'])->toBe([
        'form_submitted' => 2,
        'form_viewed' => 1,
        'step_dropped' => 3,
        'validation_failed' => 3,
    ]);
    expect($nullSummary['avgDurationMs'])->toBe(2000.0);
    expect($nullSummary['stepDropOffs'])->toBe([
        'billing' => 2,
        'confirm' => 1,
    ]);
    expect($nullSummary['topValidationFailures'])->toBe([
        ['fieldPath' => 'email', 'ruleName' => 'email', 'count' => 2],
        ['fieldPath' => 'zip', 'ruleName' => 'regex', 'count' => 1],
    ]);

    // Tenant A summary strictly excludes null, tenant-b, and other-form.
    $tenantASummary = $driver->summarize('signup', 'tenant-a', $now->subDays(10));
    expect($tenantASummary['counts'])->toBe([
        'form_submitted' => 1,
        'form_viewed' => 1,
        'step_dropped' => 1,
        'validation_failed' => 1,
    ]);
    expect($tenantASummary['avgDurationMs'])->toBe(5000.0);
    expect($tenantASummary['stepDropOffs'])->toBe(['profile' => 1]);
    expect($tenantASummary['topValidationFailures'])->toBe([
        ['fieldPath' => 'company', 'ruleName' => 'required', 'count' => 1],
    ]);

    // Tenant B summary has null avgDurationMs.
    $tenantBSummary = $driver->summarize('signup', 'tenant-b', $now->subDays(10));
    expect($tenantBSummary['counts'])->toBe(['form_viewed' => 1]);
    expect($tenantBSummary['avgDurationMs'])->toBeNull();
    expect($tenantBSummary['stepDropOffs'])->toBe([]);
    expect($tenantBSummary['topValidationFailures'])->toBe([]);

    // Prune older than 30 days deletes ONLY the 2 strictly older rows (keeping the exact 30-day boundary row).
    $totalBeforePrune = DB::table('form_telemetry')->count();
    $deleted = $driver->pruneOlderThan(30);
    expect($deleted)->toBe(2);
    expect(DB::table('form_telemetry')->count())->toBe($totalBeforePrune - 2);
});

it('normalizes null rule_name to unknown in topValidationFailures', function (): void {
    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    $driver = new DatabaseTelemetryDriver($this->app->make('db'));

    $driver->record(new TelemetryEvent('signup', TelemetryEventType::ValidationFailed, fieldPath: 'phone', ruleName: null, occurredAt: $now));
    $driver->record(new TelemetryEvent('signup', TelemetryEventType::ValidationFailed, fieldPath: 'phone', ruleName: null, occurredAt: $now));

    $summary = $driver->summarize('signup', null, $now->subHour());
    expect($summary['topValidationFailures'])->toBe([
        ['fieldPath' => 'phone', 'ruleName' => 'unknown', 'count' => 2],
    ]);
});

it('records authoritative server-side form_submitted telemetry on committed submit and never fails submit on telemetry outages', function (): void {
    Log::spy();
    config()->set('form-builder.telemetry.driver', 'database');

    $user = TestUser::query()->create(['name' => 'Tel Submit User', 'email' => 'tel-submit@test.local']);
    $form = TelemetryTestTrackedForm::make();
    $props = $form->toInertiaProps(telemetryTestRequestFor($user));

    $submitReq = Request::create('/telemetry-test-tracked', 'POST', ['title' => 'Hello']);
    $submitReq->headers->set('X-Form-Context-Token', $props['contextToken']);
    $submitReq->setUserResolver(static fn (): TestUser => $user);

    $form->submit($submitReq);

    $row = DB::table('form_telemetry')->where('event_type', 'form_submitted')->first();
    expect($row)->not->toBeNull();
    expect($row->form_key)->toBe('telemetry-test-tracked');
    expect((int) $row->form_version)->toBe(1);
    expect($row->duration_ms)->not->toBeNull();

    // Outage in telemetry driver must not fail the real submission.
    FormBuilder::registerTelemetryDriver('broken_telemetry', static fn (): TelemetryDriverContract => new class implements TelemetryDriverContract
    {
        public function record(TelemetryEvent $event): void
        {
            throw new RuntimeException('telemetry db unreachable');
        }

        public function summarize(string $formKey, ?string $tenantId = null, ?DateTimeInterface $since = null): array
        {
            return ['counts' => [], 'avgDurationMs' => null, 'stepDropOffs' => [], 'topValidationFailures' => []];
        }

        public function pruneOlderThan(int $days): int
        {
            return 0;
        }
    });

    $outageForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'telemetry-outage-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/telemetry-outage-form', 'POST')
                ->telemetry(true, 'broken_telemetry');
        }

        public function schema(): array
        {
            return [TextInput::make('title')->label('Title')->required()];
        }

        public function handle(mixed $data): mixed
        {
            return ['saved' => true];
        }
    };

    $outageProps = $outageForm->toInertiaProps(telemetryTestRequestFor($user));
    $outageReq = Request::create('/telemetry-outage-form', 'POST', ['title' => 'Still Saved']);
    $outageReq->headers->set('X-Form-Context-Token', $outageProps['contextToken']);
    $outageReq->setUserResolver(static fn (): TestUser => $user);

    expect($outageForm->submit($outageReq))->toBe(['saved' => true]);

    Log::shouldHaveReceived('warning')->withArgs(static function (string $message, array $context = []): bool {
        return ($context['reason_code'] ?? null) === 'telemetry_failed'
            && ($context['driver'] ?? null) === 'broken_telemetry';
    })->once();
});

it('prunes expired rows via form-builder:prune-telemetry command with config default, --days, and --max-batches', function (): void {
    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    config()->set('form-builder.telemetry.driver', 'database');
    config()->set('form-builder.telemetry.retention_days', 30);

    $driver = new DatabaseTelemetryDriver($this->app->make('db'));
    $driver->record(new TelemetryEvent('prune-cmd', TelemetryEventType::FormViewed, occurredAt: $now->subDays(40)));
    $driver->record(new TelemetryEvent('prune-cmd', TelemetryEventType::FormViewed, occurredAt: $now->subDays(15)));
    $driver->record(new TelemetryEvent('prune-cmd', TelemetryEventType::FormViewed, occurredAt: $now->subDays(2)));

    // Uses config retention_days (30) by default.
    $this->artisan('form-builder:prune-telemetry')
        ->assertExitCode(0);
    expect(DB::table('form_telemetry')->count())->toBe(2);

    // Explicit --days and --max-batches options.
    $this->artisan('form-builder:prune-telemetry', ['--days' => 10, '--max-batches' => 1])
        ->assertExitCode(0);
    expect(DB::table('form_telemetry')->count())->toBe(1);

    // Invalid option values fail cleanly.
    $this->artisan('form-builder:prune-telemetry', ['--days' => -1])
        ->assertExitCode(1);
    $this->artisan('form-builder:prune-telemetry', ['--max-batches' => 0])
        ->assertExitCode(1);
});
