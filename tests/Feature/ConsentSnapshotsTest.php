<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Compliance\ConsentSnapshotRecorder;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Contracts\TenantResolverContract;
use Eidos\Forms\Fields\Checkbox;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Persistence\FormTransactionManager;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

final class ConsentTestHeaderResolver implements TenantResolverContract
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

final class ConsentTestForm extends AbstractForm
{
    public static bool $captureEnabled = true;

    public static bool $throwInHandle = false;

    public static ?string $externalErrorInHandle = null;

    public static int $handleCalls = 0;

    public function id(): string
    {
        return 'consent-test-form';
    }

    public function version(): int
    {
        return 3;
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__test-consent-submit', 'POST')
            ->captureConsentSnapshot(self::$captureEnabled);
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full Name')->required(),
            TextInput::make('plan')->label('Plan')->required(),
            Checkbox::make('accepted_terms')
                ->label('Terms')
                ->consentText('I, {{ full_name }}, accept the {{ plan | upper }} agreement.')
                ->captureConsentSnapshot()
                ->rules(['accepted'])
                ->required(),
            Checkbox::make('marketing_opt_in')
                ->label('Marketing Opt-In')
                ->consentText('Email updates for {{ full_name }}.')
                ->captureConsentSnapshot(),
            Checkbox::make('custom_consent')
                ->label('Custom Consent')
                ->consentText('Custom confirmation by {{ full_name }}.')
                ->checkedValue('yes')
                ->uncheckedValue('no')
                ->captureConsentSnapshot(),
            Checkbox::make('plain_checkbox')
                ->label('Non-Consent Checkbox'),
            Repeater::make('members')
                ->schema([
                    TextInput::make('member_name')->label('Member Name')->required(),
                    Checkbox::make('member_agreed')
                        ->label('Member Agreement')
                        ->consentText('{{ $.member_name }} agrees on behalf of {{ full_name }}.')
                        ->captureConsentSnapshot(),
                ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        self::$handleCalls++;

        if (self::$externalErrorInHandle !== null) {
            $this->addExternalError('full_name', self::$externalErrorInHandle);

            return null;
        }

        if (self::$throwInHandle) {
            throw new RuntimeException('Simulated persistence failure inside handle().');
        }

        return ['ok' => true, 'data' => $data];
    }
}

final class ConsentTestNoCheckboxForm extends AbstractForm
{
    public function id(): string
    {
        return 'consent-test-no-checkbox';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__test-consent-no-checkbox', 'POST')
            ->captureConsentSnapshot(true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full Name')->required(),
            Checkbox::make('plain_checkbox')->label('Regular Checkbox'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return ['ok' => true, 'data' => $data];
    }
}

final class ConsentTestProjectForm extends AbstractForm
{
    public function id(): string
    {
        return 'consent-test-project';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__test-consent-project', 'POST')
            ->captureConsentSnapshot(true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
            Checkbox::make('accepted_terms')
                ->label('Terms')
                ->consentText('Approved {{ title }}')
                ->dehydrated(false)
                ->captureConsentSnapshot()
                ->rules(['accepted'])
                ->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return ['ok' => true, 'data' => $data];
    }
}

function consentTestRequestFor(TestUser $user, ?string $tenantId = null, string $sessionId = 'consentSess00000000000000000000000000001'): Request
{
    $request = Request::create('/consent-form', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), $sessionId);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    if ($tenantId !== null) {
        $request->headers->set('X-Tenant-ID', $tenantId);
    }

    return $request;
}

it('defines form_consent_snapshots as append-only with no updated_at or raw IP columns and no mutating recorder methods', function (): void {
    $columns = Schema::getColumnListing('form_consent_snapshots');

    expect(Schema::hasColumn('form_consent_snapshots', 'updated_at'))->toBeFalse();
    expect(Schema::hasColumn('form_consent_snapshots', 'created_at'))->toBeTrue();
    expect(Schema::hasColumn('form_consent_snapshots', 'submitted_at_utc'))->toBeTrue();
    expect($columns)->not->toContain('updated_at');
    expect($columns)->not->toContain('ip_address');
    expect($columns)->not->toContain('ip');

    $recorder = $this->app->make(ConsentSnapshotRecorder::class);
    expect(method_exists($recorder, 'update'))->toBeFalse();
    expect(method_exists($recorder, 'delete'))->toBeFalse();
});

it('records an append-only consent snapshot with hashed IP, sanitized/truncated User-Agent, and strictly server-interpolated wording', function (): void {
    $now = CarbonImmutable::parse('2026-12-21 14:30:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    $salt = 'test_compliance_ip_hash_salt_2026';
    config()->set('form-builder.compliance.ip_hash_salt', $salt);
    config()->set('form-builder.tenancy.resolver', ConsentTestHeaderResolver::class);
    $this->app->forgetInstance(ConsentSnapshotRecorder::class);

    ConsentTestForm::$captureEnabled = true;
    ConsentTestForm::$throwInHandle = false;
    ConsentTestForm::$externalErrorInHandle = null;
    ConsentTestForm::$handleCalls = 0;

    $user = TestUser::query()->create(['name' => 'Ada Lovelace', 'email' => 'consent-ada@test.local']);

    $props = ConsentTestForm::make()->toInertiaProps(consentTestRequestFor($user, 'tenant-a'));
    $contextToken = (string) $props['contextToken'];

    $verifyReq = consentTestRequestFor($user, 'tenant-a');
    $tokenPayload = ContextSigner::verify($contextToken, $verifyReq, 'consent-test-form', false, 'tenant-a');

    Route::post('/__test-consent-submit', static fn (Request $request) => ConsentTestForm::make()->submit($request));

    $rawIp = '203.0.113.42';
    $dirtyUserAgent = "Mozilla/5.0\x00\x07\r\n\t\x1F\x7F ".str_repeat('é', 600);

    $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => $rawIp])
        ->withHeaders([
            'X-Tenant-ID' => 'tenant-a',
            'X-Form-Context-Token' => $contextToken,
            'User-Agent' => $dirtyUserAgent,
        ])
        ->postJson('/__test-consent-submit', [
            'full_name' => 'Ada Lovelace',
            'plan' => 'enterprise',
            'accepted_terms' => true,
            'marketing_opt_in' => false,
            'custom_consent' => 'yes',
            'plain_checkbox' => true,
            'members' => [
                ['member_name' => 'Grace Hopper', 'member_agreed' => true],
            ],
            // Forged client wording attempts must never land in the snapshot.
            'consentText' => 'FORGED_CLIENT_WORDING',
            'wording' => 'FORGED_CLIENT_WORDING',
            'accepted_terms_wording' => 'FORGED_CLIENT_WORDING',
            'consents' => [
                ['field' => 'accepted_terms', 'accepted' => true, 'wording' => 'FORGED_CLIENT_WORDING'],
            ],
        ])
        ->assertOk();

    expect(ConsentTestForm::$handleCalls)->toBe(1);

    $rows = DB::table('form_consent_snapshots')->get();
    expect($rows)->toHaveCount(1);

    $row = $rows[0];
    $encodedRow = json_encode($row, JSON_THROW_ON_ERROR);

    expect($row->id)->toBeString()->not->toBe('');
    expect($row->tenant_id)->toBe('tenant-a');
    expect($row->form_key)->toBe('consent-test-form');
    expect($row->form_class)->toBe(ConsentTestForm::class);
    expect((int) $row->form_version)->toBe(3);
    expect($row->subject_type)->toBeNull();
    expect($row->subject_id)->toBeNull();
    expect($row->owner_key)->toBe('user:'.$user->id);
    expect($row->idempotency_key)->toBe($tokenPayload->idempotencyKey);
    expect($row->submitted_at_utc)->toBe($now->format('Y-m-d H:i:s'));
    expect($row->created_at)->toBe($now->format('Y-m-d H:i:s'));

    // Raw IP must never be persisted anywhere in the row; ip_hash must match HMAC-SHA256(ip, salt).
    expect($row->ip_hash)->toBe(hash_hmac('sha256', $rawIp, $salt));
    expect($encodedRow)->not->toContain($rawIp);

    // User-Agent must be stripped of control chars and truncated safely to <= 512 UTF-8 characters.
    expect($row->user_agent)->toBeString();
    expect(mb_strlen((string) $row->user_agent, 'UTF-8'))->toBe(512);
    expect(preg_match('/[\x00-\x1F\x7F]/', (string) $row->user_agent))->toBe(0);
    expect(mb_check_encoding((string) $row->user_agent, 'UTF-8'))->toBeTrue();

    // Wording is strictly server-interpolated; plain checkbox & forged wording never appear.
    expect((string) $row->consents)->not->toContain('FORGED_CLIENT_WORDING');
    $consents = json_decode((string) $row->consents, true, 512, JSON_THROW_ON_ERROR);
    expect($consents)->toBe([
        [
            'field' => 'accepted_terms',
            'accepted' => true,
            'wording' => 'I, Ada Lovelace, accept the ENTERPRISE agreement.',
            'label' => 'Terms',
        ],
        [
            'field' => 'marketing_opt_in',
            'accepted' => false,
            'wording' => 'Email updates for Ada Lovelace.',
            'label' => 'Marketing Opt-In',
        ],
        [
            'field' => 'custom_consent',
            'accepted' => true,
            'wording' => 'Custom confirmation by Ada Lovelace.',
            'label' => 'Custom Consent',
        ],
        [
            'field' => 'members.0.member_agreed',
            'accepted' => true,
            'wording' => 'Grace Hopper agrees on behalf of Ada Lovelace.',
            'label' => 'Member Agreement',
        ],
    ]);

    // Model-bound form records subject_type and subject_id accurately while keeping consent checkbox dehydrated(false).
    $project = Project::query()->create(['title' => 'Original Project'])->refresh();
    $projectToken = ConsentTestProjectForm::make()
        ->forRecord($project)
        ->toInertiaProps(consentTestRequestFor($user, 'tenant-a'))['contextToken'];
    Route::post('/__test-consent-project', static fn (Request $request) => ConsentTestProjectForm::make()->forRecord($project)->submit($request));

    $this->actingAs($user)
        ->withHeaders([
            'X-Tenant-ID' => 'tenant-a',
            'X-Form-Context-Token' => (string) $projectToken,
        ])
        ->postJson('/__test-consent-project', [
            'title' => 'Compliance Project',
            'accepted_terms' => true,
        ])
        ->assertOk();

    expect($project->fresh()?->title)->toBe('Compliance Project');
    $projectRow = DB::table('form_consent_snapshots')->where('form_key', 'consent-test-project')->first();
    expect($projectRow)->not->toBeNull();
    expect($projectRow->subject_type)->toBe(Project::class);
    expect($projectRow->subject_id)->toBe((string) $project->id);
    expect(json_decode((string) $projectRow->consents, true, 512, JSON_THROW_ON_ERROR))->toBe([
        [
            'field' => 'accepted_terms',
            'accepted' => true,
            'wording' => 'Approved Compliance Project',
            'label' => 'Terms',
        ],
    ]);
});

it('prevents double-interpolation of user input, falls back to label wording, and handles IP hash salt fallback and blank User-Agents', function (): void {
    config()->set('form-builder.compliance.ip_hash_salt', null);
    $this->app->forgetInstance(ConsentSnapshotRecorder::class);

    $recorder = $this->app->make(ConsentSnapshotRecorder::class);

    // Falls back to app.key when compliance.ip_hash_salt is unset.
    $ipv6 = '2001:db8::42';
    $expectedHash = hash_hmac('sha256', $ipv6, (string) config('app.key'));
    expect($recorder->hashIp($ipv6))->toBe($expectedHash);
    expect($recorder->hashIp($ipv6))->not->toContain($ipv6);

    // Blank / control-char-only / null User-Agent normalizes to null.
    expect($recorder->truncateUserAgent(null))->toBeNull();
    expect($recorder->truncateUserAgent(" \x00\r\n\t\x1F\x7F "))->toBeNull();

    // Single-pass AnswerPiper interpolation never re-parses substituted values.
    $nodes = [
        Checkbox::make('accepted_terms')
            ->label('Terms')
            ->consentText('I, {{ full_name }}, accept the {{ plan }} terms.')
            ->captureConsentSnapshot(),
        Checkbox::make('label_fallback')
            ->label('I accept for {{ full_name }}')
            ->captureConsentSnapshot(),
    ];

    $collected = $recorder->collectConsents(
        nodes: $nodes,
        submittedValues: ['accepted_terms' => true, 'label_fallback' => true],
        interpolationData: ['full_name' => '{{ plan }}', 'plan' => 'enterprise'],
    );

    expect($collected)->toBe([
        [
            'field' => 'accepted_terms',
            'accepted' => true,
            'wording' => 'I, {{ plan }}, accept the enterprise terms.',
            'label' => 'Terms',
        ],
        [
            'field' => 'label_fallback',
            'accepted' => true,
            'wording' => 'I accept for {{ plan }}',
            'label' => 'I accept for {{ full_name }}',
        ],
    ]);

    // Throws when neither explicit salt nor app.key is configured.
    config()->set('app.key', '');
    $this->app->forgetInstance(ConsentSnapshotRecorder::class);
    $noSaltRecorder = new ConsentSnapshotRecorder($this->app->make('db'));

    expect(static fn () => $noSaltRecorder->hashIp('198.51.100.7'))
        ->toThrow(RuntimeException::class);
});

it('rolls back consent snapshots atomically when handle() throws or adds an external error', function (): void {
    ConsentTestForm::$captureEnabled = true;
    ConsentTestForm::$throwInHandle = false;
    ConsentTestForm::$externalErrorInHandle = null;
    ConsentTestForm::$handleCalls = 0;

    Route::post('/__test-consent-rollback', static fn (Request $request) => ConsentTestForm::make()->submit($request));

    $user = TestUser::query()->create(['name' => 'Rollback Consent', 'email' => 'consent-rollback@test.local']);

    // 1. handle() throws -> zero consent rows persist.
    ConsentTestForm::$throwInHandle = true;
    $token1 = ConsentTestForm::make()->toInertiaProps(consentTestRequestFor($user))['contextToken'];
    $reqThrow = Request::create('/__test-consent-rollback', 'POST', [
        'full_name' => 'Ada',
        'plan' => 'pro',
        'accepted_terms' => true,
    ]);
    $reqThrow->headers->set('X-Form-Context-Token', $token1);
    $reqThrow->setUserResolver(static fn (): TestUser => $user);

    expect(static fn () => ConsentTestForm::make()->submit($reqThrow))
        ->toThrow(RuntimeException::class);
    expect(DB::table('form_consent_snapshots')->count())->toBe(0);

    // 2. handle() calls addExternalError() -> 422 and zero consent rows persist.
    ConsentTestForm::$throwInHandle = false;
    ConsentTestForm::$externalErrorInHandle = 'External audit service unavailable.';
    $token2 = ConsentTestForm::make()->toInertiaProps(consentTestRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token2)
        ->postJson('/__test-consent-rollback', [
            'full_name' => 'Ada',
            'plan' => 'pro',
            'accepted_terms' => true,
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['full_name']]);
    expect(DB::table('form_consent_snapshots')->count())->toBe(0);

    // 3. Direct FormTransactionManager::run() rollback leaves zero rows in form_consent_snapshots.
    $tx = $this->app->make(FormTransactionManager::class);
    $recorder = $this->app->make(ConsentSnapshotRecorder::class);

    expect(static fn () => $tx->run(static function () use ($recorder, $user): never {
        $recorder->record(
            tenantId: null,
            formKey: 'direct-tx-test',
            formClass: ConsentTestForm::class,
            formVersion: 1,
            subjectType: null,
            subjectId: null,
            ownerKey: 'user:'.$user->id,
            idempotencyKey: 'idem-direct-tx',
            ipAddress: '198.51.100.1',
            userAgent: 'TestAgent/1.0',
            consents: [[
                'field' => 'accepted_terms',
                'accepted' => true,
                'wording' => 'Agreed.',
                'label' => 'Terms',
            ]],
        );

        throw new RuntimeException('Abort transaction after consent insert.');
    }))->toThrow(RuntimeException::class);

    expect(DB::table('form_consent_snapshots')->count())->toBe(0);
});

it('writes zero rows when form opts out of captureConsentSnapshot() or has no consent checkboxes', function (): void {
    $user = TestUser::query()->create(['name' => 'OptOut User', 'email' => 'consent-optout@test.local']);

    // Form opt-out even though schema contains Checkbox::captureConsentSnapshot().
    ConsentTestForm::$captureEnabled = false;
    ConsentTestForm::$throwInHandle = false;
    ConsentTestForm::$externalErrorInHandle = null;
    ConsentTestForm::$handleCalls = 0;

    Route::post('/__test-consent-optout', static fn (Request $request) => ConsentTestForm::make()->submit($request));
    $optOutToken = ConsentTestForm::make()->toInertiaProps(consentTestRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $optOutToken)
        ->postJson('/__test-consent-optout', [
            'full_name' => 'Ada',
            'plan' => 'pro',
            'accepted_terms' => true,
        ])
        ->assertOk();

    expect(ConsentTestForm::$handleCalls)->toBe(1);
    expect(DB::table('form_consent_snapshots')->count())->toBe(0);

    // Form opts in, but schema has no Checkbox calling captureConsentSnapshot().
    Route::post('/__test-consent-no-checkbox', static fn (Request $request) => ConsentTestNoCheckboxForm::make()->submit($request));
    $noCheckboxToken = ConsentTestNoCheckboxForm::make()->toInertiaProps(consentTestRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $noCheckboxToken)
        ->postJson('/__test-consent-no-checkbox', [
            'full_name' => 'Ada',
            'plain_checkbox' => true,
        ])
        ->assertOk();

    expect(DB::table('form_consent_snapshots')->count())->toBe(0);
});

it('skips unauthorized and conditionally hidden consent checkboxes and redacts sensitive piped values', function (): void {
    $recorder = $this->app->make(ConsentSnapshotRecorder::class);

    $nodes = [
        TextInput::make('full_name'),
        TextInput::make('ssn')->sensitive(),
        TextInput::make('plan'),
        Checkbox::make('visible_consent')
            ->label('Visible Consent')
            ->consentText('I, {{ full_name }}, confirm SSN={{ ssn }}.')
            ->captureConsentSnapshot(),
        Checkbox::make('unauthorized_consent')
            ->label('Unauthorized')
            ->canSee(static fn (array $ctx): bool => ($ctx['role'] ?? null) === 'admin')
            ->captureConsentSnapshot(),
        Checkbox::make('conditional_consent')
            ->label('Enterprise Only')
            ->visibleWhen(Condition::equals('plan', 'enterprise'))
            ->captureConsentSnapshot(),
    ];

    $collected = $recorder->collectConsents(
        nodes: $nodes,
        submittedValues: [
            'full_name' => 'Ada',
            'ssn' => '123-45-6789',
            'plan' => 'free',
            'visible_consent' => true,
            'unauthorized_consent' => false,
            'conditional_consent' => false,
        ],
        interpolationData: [
            'full_name' => 'Ada',
            'ssn' => '123-45-6789',
            'plan' => 'free',
        ],
        authContext: ['role' => 'user'],
        redactedPaths: ['ssn'],
    );

    expect($collected)->toBe([
        [
            'field' => 'visible_consent',
            'accepted' => true,
            'wording' => 'I, Ada, confirm SSN=.',
            'label' => 'Visible Consent',
        ],
    ]);

    // Pre-hashed IP is persisted verbatim without double-hashing.
    $preHashed = str_repeat('a', 64);
    $snapshot = $recorder->record(
        tenantId: null,
        formKey: 'consent-prehashed',
        formClass: ConsentTestNoCheckboxForm::class,
        formVersion: 1,
        subjectType: null,
        subjectId: null,
        ownerKey: 'user:1',
        idempotencyKey: null,
        ipAddress: null,
        userAgent: 'Test/1.0',
        consents: $collected,
        preHashedIp: $preHashed,
    );
    expect($snapshot->ipHash)->toBe($preHashed);
});
