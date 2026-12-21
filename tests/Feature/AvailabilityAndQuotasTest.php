<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Availability\AvailabilityGuard;
use Eidos\Forms\Availability\AvailabilityState;
use Eidos\Forms\Contracts\TenantResolverContract;
use Eidos\Forms\Exceptions\FormClosedException;
use Eidos\Forms\Exceptions\QuotaExceededException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\Config\AvailabilityConfig;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Persistence\FormTransactionManager;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    FormBuilder::resolveTenantUsing(null);
});

final class AvailabilityTestHeaderResolver implements TenantResolverContract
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

final class AvailabilityTestWindowForm extends AbstractForm
{
    public static ?DateTimeInterface $opensAt = null;

    public static ?DateTimeInterface $closesAt = null;

    public static ?string $closedTitle = 'Registrations closed';

    public static ?string $closedMessage = 'This form is currently outside its submission window.';

    public static int $handleCalls = 0;

    public function id(): string
    {
        return 'availability-test-window';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/availability-test-window', 'POST')
            ->availableBetween(self::$opensAt, self::$closesAt);

        if (self::$closedTitle !== null && self::$closedMessage !== null) {
            $config->closedView(self::$closedTitle, self::$closedMessage);
        }
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        self::$handleCalls++;

        return ['ok' => true, 'data' => $data];
    }
}

final class AvailabilityTestQuotaForm extends AbstractForm
{
    public static ?int $maxSubmissions = 2;

    public static string $quotaScope = AvailabilityConfig::SCOPE_GLOBAL;

    public static ?string $closedTitle = 'Quota reached';

    public static ?string $closedMessage = 'No remaining submission slots are available.';

    public static bool $throwInHandle = false;

    public static ?string $externalErrorInHandle = null;

    public static int $handleCalls = 0;

    public function id(): string
    {
        return 'availability-test-quota';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/availability-test-quota', 'POST')
            ->maxSubmissions(self::$maxSubmissions, self::$quotaScope);

        if (self::$closedTitle !== null && self::$closedMessage !== null) {
            $config->closedView(self::$closedTitle, self::$closedMessage);
        }
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        self::$handleCalls++;

        if (self::$externalErrorInHandle !== null) {
            $this->addExternalError('title', self::$externalErrorInHandle);

            return null;
        }

        if (self::$throwInHandle) {
            throw new RuntimeException('Simulated persistence failure inside handle().');
        }

        return ['ok' => true, 'data' => $data];
    }
}

function availabilityTestRequestFor(?TestUser $user = null, ?string $tenantId = null, string $sessionId = 'availSess0000000000000000000000000000001'): Request
{
    $request = Request::create('/availability-form', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), $sessionId);
    $session->start();
    $request->setLaravelSession($session);

    if ($user !== null) {
        $request->setUserResolver(static fn (): TestUser => $user);
    }

    if ($tenantId !== null) {
        $request->headers->set('X-Tenant-ID', $tenantId);
    }

    return $request;
}

function availabilityTestFreezeAt(CarbonImmutable $instant): void
{
    Carbon::setTestNow($instant);
    CarbonImmutable::setTestNow($instant);
}

it('enforces availableBetween() window boundaries and serializes closedView only when closed', function (): void {
    $opensAt = CarbonImmutable::parse('2026-12-21 10:00:00 UTC');
    $closesAt = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');

    AvailabilityTestWindowForm::$opensAt = $opensAt;
    AvailabilityTestWindowForm::$closesAt = $closesAt;
    AvailabilityTestWindowForm::$closedTitle = 'Registrations closed';
    AvailabilityTestWindowForm::$closedMessage = 'Open between 10:00 and 12:00 UTC.';
    AvailabilityTestWindowForm::$handleCalls = 0;

    FormBuilder::register(AvailabilityTestWindowForm::class);
    Route::post('/__test-availability-window', static fn (Request $request) => AvailabilityTestWindowForm::make()->submit($request));

    $user = TestUser::query()->create(['name' => 'Window User', 'email' => 'window-user@test.local']);

    // 1 second before opensAt -> not_yet_open, closedView serialized, submit returns 410 form_closed.
    availabilityTestFreezeAt($opensAt->subSecond());
    $beforeProps = AvailabilityTestWindowForm::make()->toInertiaProps(availabilityTestRequestFor($user));
    expect($beforeProps['availability'])->toBe([
        'open' => false,
        'status' => AvailabilityState::STATUS_NOT_YET_OPEN,
        'opensAt' => $opensAt->format(DateTimeInterface::ATOM),
        'closesAt' => $closesAt->format(DateTimeInterface::ATOM),
        'remaining' => null,
        'closedView' => [
            'title' => 'Registrations closed',
            'message' => 'Open between 10:00 and 12:00 UTC.',
        ],
    ]);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $beforeProps['contextToken'])
        ->postJson('/__test-availability-window', ['title' => 'Too Early'])
        ->assertStatus(410)
        ->assertJsonPath('error', FormClosedException::ERROR_CODE)
        ->assertJsonPath('message', 'Open between 10:00 and 12:00 UTC.')
        ->assertJsonPath('availability.open', false)
        ->assertJsonPath('availability.status', AvailabilityState::STATUS_NOT_YET_OPEN)
        ->assertJsonPath('availability.closedView.title', 'Registrations closed')
        ->assertJsonPath('availability.closedView.message', 'Open between 10:00 and 12:00 UTC.');

    expect(AvailabilityTestWindowForm::$handleCalls)->toBe(0);

    // Exact opensAt boundary -> open: true, closedView: null, submit succeeds.
    availabilityTestFreezeAt($opensAt);
    $atOpenProps = AvailabilityTestWindowForm::make()->toInertiaProps(availabilityTestRequestFor($user));
    expect($atOpenProps['availability'])->toBe([
        'open' => true,
        'status' => AvailabilityState::STATUS_OPEN,
        'opensAt' => $opensAt->format(DateTimeInterface::ATOM),
        'closesAt' => $closesAt->format(DateTimeInterface::ATOM),
        'remaining' => null,
        'closedView' => null,
    ]);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $atOpenProps['contextToken'])
        ->postJson('/__test-availability-window', ['title' => 'Exact Open'])
        ->assertOk();

    // Inside window -> open: true, closedView: null, submit succeeds.
    availabilityTestFreezeAt($opensAt->addHour());
    $insideProps = AvailabilityTestWindowForm::make()->toInertiaProps(availabilityTestRequestFor($user));
    expect($insideProps['availability']['open'])->toBeTrue();
    expect($insideProps['availability']['closedView'])->toBeNull();

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $insideProps['contextToken'])
        ->postJson('/__test-availability-window', ['title' => 'Inside Window'])
        ->assertOk();

    // Exact closesAt boundary -> open: true, closedView: null, submit succeeds.
    availabilityTestFreezeAt($closesAt);
    $atCloseProps = AvailabilityTestWindowForm::make()->toInertiaProps(availabilityTestRequestFor($user));
    expect($atCloseProps['availability']['open'])->toBeTrue();
    expect($atCloseProps['availability']['closedView'])->toBeNull();

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $atCloseProps['contextToken'])
        ->postJson('/__test-availability-window', ['title' => 'Exact Close'])
        ->assertOk();

    expect(AvailabilityTestWindowForm::$handleCalls)->toBe(3);

    // 1 second after closesAt -> closed, closedView serialized, submit returns 410 form_closed.
    availabilityTestFreezeAt($closesAt->addSecond());
    $afterProps = AvailabilityTestWindowForm::make()->toInertiaProps(availabilityTestRequestFor($user));
    expect($afterProps['availability'])->toBe([
        'open' => false,
        'status' => AvailabilityState::STATUS_CLOSED,
        'opensAt' => $opensAt->format(DateTimeInterface::ATOM),
        'closesAt' => $closesAt->format(DateTimeInterface::ATOM),
        'remaining' => null,
        'closedView' => [
            'title' => 'Registrations closed',
            'message' => 'Open between 10:00 and 12:00 UTC.',
        ],
    ]);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $afterProps['contextToken'])
        ->postJson('/__test-availability-window', ['title' => 'Too Late'])
        ->assertStatus(410)
        ->assertJsonPath('error', FormClosedException::ERROR_CODE)
        ->assertJsonPath('message', 'Open between 10:00 and 12:00 UTC.')
        ->assertJsonPath('availability.open', false)
        ->assertJsonPath('availability.status', AvailabilityState::STATUS_CLOSED)
        ->assertJsonPath('availability.closedView.title', 'Registrations closed')
        ->assertJsonPath('availability.closedView.message', 'Open between 10:00 and 12:00 UTC.');

    expect(AvailabilityTestWindowForm::$handleCalls)->toBe(3);
    expect(DB::table('form_quota_counters')->count())->toBe(0);
});

it('supports open-ended availability windows and throws HttpException on non-JSON closed submits', function (): void {
    $opensAt = CarbonImmutable::parse('2026-12-21 10:00:00 UTC');
    $closesAt = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    availabilityTestFreezeAt(CarbonImmutable::parse('2026-12-21 11:00:00 UTC'));

    $guard = new AvailabilityGuard($this->app->make('db'));

    $onlyOpens = (new AvailabilityConfig)->withWindow($opensAt, null);
    expect($guard->evaluate('open-ended-a', $onlyOpens)->open)->toBeTrue();
    expect($guard->evaluate('open-ended-a', $onlyOpens)->closesAt)->toBeNull();

    $onlyCloses = (new AvailabilityConfig)->withWindow(null, $closesAt);
    expect($guard->evaluate('open-ended-b', $onlyCloses)->open)->toBeTrue();
    expect($guard->evaluate('open-ended-b', $onlyCloses)->opensAt)->toBeNull();

    // Closed form without custom closedView returns null closedView and default error message.
    AvailabilityTestWindowForm::$opensAt = $closesAt->addHour();
    AvailabilityTestWindowForm::$closesAt = null;
    AvailabilityTestWindowForm::$closedTitle = null;
    AvailabilityTestWindowForm::$closedMessage = null;
    AvailabilityTestWindowForm::$handleCalls = 0;

    $user = TestUser::query()->create(['name' => 'NoView User', 'email' => 'noview@test.local']);
    $props = AvailabilityTestWindowForm::make()->toInertiaProps(availabilityTestRequestFor($user));
    expect($props['availability']['open'])->toBeFalse();
    expect($props['availability']['status'])->toBe(AvailabilityState::STATUS_NOT_YET_OPEN);
    expect($props['availability']['closedView'])->toBeNull();

    $nonJsonReq = Request::create('/availability-test-window', 'POST', ['title' => 'Blocked']);
    $nonJsonReq->headers->set('X-Form-Context-Token', $props['contextToken']);
    $nonJsonReq->setUserResolver(static fn (): TestUser => $user);

    $caught = null;
    try {
        AvailabilityTestWindowForm::make()->submit($nonJsonReq);
    } catch (HttpException $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(HttpException::class);
    expect($caught?->getStatusCode())->toBe(410);
    expect($caught?->getPrevious())->toBeInstanceOf(FormClosedException::class);
    expect($caught?->getMessage())->toBe('This form is not yet open for submissions.');
    expect(AvailabilityTestWindowForm::$handleCalls)->toBe(0);
});

it('keeps GET /schema and SchemaSerializer::serialize() completely side-effect-free without inserting form_quota_counters rows', function (string $scope, int $max): void {
    config()->set('form-builder.tenancy.resolver', AvailabilityTestHeaderResolver::class);

    AvailabilityTestQuotaForm::$maxSubmissions = $max;
    AvailabilityTestQuotaForm::$quotaScope = $scope;
    AvailabilityTestQuotaForm::$closedTitle = 'Full';
    AvailabilityTestQuotaForm::$closedMessage = 'Quota exhausted.';
    AvailabilityTestQuotaForm::$throwInHandle = false;
    AvailabilityTestQuotaForm::$externalErrorInHandle = null;

    FormBuilder::register(AvailabilityTestQuotaForm::class);

    $user = TestUser::query()->create([
        'name' => 'Quota Get User',
        'email' => "quota-get-{$scope}-{$max}@test.local",
    ]);
    $req = availabilityTestRequestFor($user, 'tenant-a');

    $serialized = $this->app->make(SchemaSerializer::class)->serialize(AvailabilityTestQuotaForm::make(), $req);
    expect($serialized['availability']['remaining'])->toBe($max);
    expect($serialized['availability']['open'])->toBe($max > 0);
    expect(DB::table('form_quota_counters')->count())->toBe(0);

    $schemaToken = FormBuilder::schemaToken(AvailabilityTestQuotaForm::class, null, $req);
    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $schemaToken)
        ->getJson('/_form-builder/availability-test-quota/schema')
        ->assertOk()
        ->assertJsonPath('availability.open', $max > 0)
        ->assertJsonPath('availability.remaining', $max)
        ->assertJsonPath(
            'availability.status',
            $max > 0 ? AvailabilityState::STATUS_OPEN : AvailabilityState::STATUS_QUOTA_REACHED,
        );

    expect(DB::table('form_quota_counters')->count())->toBe(0);
})->with([
    'global quota 3' => [AvailabilityConfig::SCOPE_GLOBAL, 3],
    'per_tenant quota 2' => [AvailabilityConfig::SCOPE_PER_TENANT, 2],
    'per_user quota 1' => [AvailabilityConfig::SCOPE_PER_USER, 1],
    'global quota 0' => [AvailabilityConfig::SCOPE_GLOBAL, 0],
]);

it('enforces global maxSubmissions quota shared across tenants and users and returns 409 quota_exceeded at remaining 0', function (): void {
    config()->set('form-builder.tenancy.resolver', AvailabilityTestHeaderResolver::class);

    AvailabilityTestQuotaForm::$maxSubmissions = 2;
    AvailabilityTestQuotaForm::$quotaScope = AvailabilityConfig::SCOPE_GLOBAL;
    AvailabilityTestQuotaForm::$closedTitle = 'Global cap reached';
    AvailabilityTestQuotaForm::$closedMessage = 'The global submission limit has been reached.';
    AvailabilityTestQuotaForm::$throwInHandle = false;
    AvailabilityTestQuotaForm::$externalErrorInHandle = null;
    AvailabilityTestQuotaForm::$handleCalls = 0;

    FormBuilder::register(AvailabilityTestQuotaForm::class);
    Route::post('/__test-availability-global', static fn (Request $request) => AvailabilityTestQuotaForm::make()->submit($request));

    $userA = TestUser::query()->create(['name' => 'Global User A', 'email' => 'global-a@test.local']);
    $userB = TestUser::query()->create(['name' => 'Global User B', 'email' => 'global-b@test.local']);

    // Submit 1 as User A in tenant-a (remaining 2 -> 1).
    $tokenA = AvailabilityTestQuotaForm::make()->toInertiaProps(availabilityTestRequestFor($userA, 'tenant-a'))['contextToken'];
    $this->actingAs($userA)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->postJson('/__test-availability-global', ['title' => 'Slot 1'])
        ->assertOk();

    // User B in tenant-b sees remaining: 1 (shared global counter).
    $propsB1 = AvailabilityTestQuotaForm::make()->toInertiaProps(availabilityTestRequestFor($userB, 'tenant-b'));
    expect($propsB1['availability']['open'])->toBeTrue();
    expect($propsB1['availability']['remaining'])->toBe(1);
    expect($propsB1['availability']['closedView'])->toBeNull();

    // Submit 2 as User B in tenant-b (remaining 1 -> 0).
    $this->actingAs($userB)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $propsB1['contextToken'])
        ->postJson('/__test-availability-global', ['title' => 'Slot 2'])
        ->assertOk();

    // Submit 3 as User A in tenant-a -> 409 quota_exceeded with remaining === 0 and closedView.
    $propsA2 = AvailabilityTestQuotaForm::make()->toInertiaProps(availabilityTestRequestFor($userA, 'tenant-a'));
    expect($propsA2['availability']['open'])->toBeFalse();
    expect($propsA2['availability']['status'])->toBe(AvailabilityState::STATUS_QUOTA_REACHED);
    expect($propsA2['availability']['remaining'])->toBe(0);
    expect($propsA2['availability']['closedView'])->toBe([
        'title' => 'Global cap reached',
        'message' => 'The global submission limit has been reached.',
    ]);

    $this->actingAs($userA)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $propsA2['contextToken'])
        ->postJson('/__test-availability-global', ['title' => 'Slot 3 Blocked'])
        ->assertStatus(409)
        ->assertJsonPath('error', QuotaExceededException::ERROR_CODE)
        ->assertJsonPath('message', 'The global submission limit has been reached.')
        ->assertJsonPath('availability.open', false)
        ->assertJsonPath('availability.status', AvailabilityState::STATUS_QUOTA_REACHED)
        ->assertJsonPath('availability.remaining', 0)
        ->assertJsonPath('availability.closedView.title', 'Global cap reached');

    expect(AvailabilityTestQuotaForm::$handleCalls)->toBe(2);

    $rows = DB::table('form_quota_counters')->get();
    expect($rows)->toHaveCount(1);
    expect($rows[0]->tenant_id)->toBeNull();
    expect($rows[0]->actor_key)->toBeNull();
    expect((int) $rows[0]->submission_count)->toBe(2);
});

it('isolates per_tenant quota counters cleanly across tenants', function (): void {
    config()->set('form-builder.tenancy.resolver', AvailabilityTestHeaderResolver::class);

    AvailabilityTestQuotaForm::$maxSubmissions = 2;
    AvailabilityTestQuotaForm::$quotaScope = AvailabilityConfig::SCOPE_PER_TENANT;
    AvailabilityTestQuotaForm::$closedTitle = 'Tenant cap reached';
    AvailabilityTestQuotaForm::$closedMessage = 'Your organization has reached its limit.';
    AvailabilityTestQuotaForm::$throwInHandle = false;
    AvailabilityTestQuotaForm::$externalErrorInHandle = null;
    AvailabilityTestQuotaForm::$handleCalls = 0;

    Route::post('/__test-availability-tenant', static fn (Request $request) => AvailabilityTestQuotaForm::make()->submit($request));

    $user = TestUser::query()->create(['name' => 'Tenant User', 'email' => 'tenant-quota@test.local']);

    // Exhaust tenant-a's quota of 2.
    for ($i = 1; $i <= 2; $i++) {
        $token = AvailabilityTestQuotaForm::make()->toInertiaProps(availabilityTestRequestFor($user, 'tenant-a'))['contextToken'];
        $this->actingAs($user)
            ->withHeader('X-Tenant-ID', 'tenant-a')
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson('/__test-availability-tenant', ['title' => "Tenant A #{$i}"])
            ->assertOk();
    }

    $tokenABlocked = AvailabilityTestQuotaForm::make()->toInertiaProps(availabilityTestRequestFor($user, 'tenant-a'))['contextToken'];
    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $tokenABlocked)
        ->postJson('/__test-availability-tenant', ['title' => 'Tenant A Blocked'])
        ->assertStatus(409)
        ->assertJsonPath('error', QuotaExceededException::ERROR_CODE)
        ->assertJsonPath('availability.remaining', 0);

    // tenant-b remains untouched with remaining: 2 and can submit.
    $propsB = AvailabilityTestQuotaForm::make()->toInertiaProps(availabilityTestRequestFor($user, 'tenant-b'));
    expect($propsB['availability']['open'])->toBeTrue();
    expect($propsB['availability']['remaining'])->toBe(2);
    expect($propsB['availability']['closedView'])->toBeNull();

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $propsB['contextToken'])
        ->postJson('/__test-availability-tenant', ['title' => 'Tenant B #1'])
        ->assertOk();

    expect(AvailabilityTestQuotaForm::$handleCalls)->toBe(3);
    expect((int) DB::table('form_quota_counters')->where('tenant_id', 'tenant-a')->value('submission_count'))->toBe(2);
    expect((int) DB::table('form_quota_counters')->where('tenant_id', 'tenant-b')->value('submission_count'))->toBe(1);
});

it('isolates per_user quota counters per actor and rejects missing actorKey cleanly on enforcement', function (): void {
    AvailabilityTestQuotaForm::$maxSubmissions = 1;
    AvailabilityTestQuotaForm::$quotaScope = AvailabilityConfig::SCOPE_PER_USER;
    AvailabilityTestQuotaForm::$closedTitle = 'User cap reached';
    AvailabilityTestQuotaForm::$closedMessage = 'You have already submitted this form.';
    AvailabilityTestQuotaForm::$throwInHandle = false;
    AvailabilityTestQuotaForm::$externalErrorInHandle = null;
    AvailabilityTestQuotaForm::$handleCalls = 0;

    Route::post('/__test-availability-user', static fn (Request $request) => AvailabilityTestQuotaForm::make()->submit($request));

    $userOne = TestUser::query()->create(['name' => 'Actor One', 'email' => 'actor-one@test.local']);
    $userTwo = TestUser::query()->create(['name' => 'Actor Two', 'email' => 'actor-two@test.local']);

    // Actor One consumes their quota of 1.
    $tokenOneFirst = AvailabilityTestQuotaForm::make()->toInertiaProps(availabilityTestRequestFor($userOne))['contextToken'];
    $this->actingAs($userOne)
        ->withHeader('X-Form-Context-Token', $tokenOneFirst)
        ->postJson('/__test-availability-user', ['title' => 'User One Submission'])
        ->assertOk();

    // Actor One's second submission is rejected with 409 quota_exceeded.
    $tokenOneSecond = AvailabilityTestQuotaForm::make()->toInertiaProps(availabilityTestRequestFor($userOne))['contextToken'];
    $this->actingAs($userOne)
        ->withHeader('X-Form-Context-Token', $tokenOneSecond)
        ->postJson('/__test-availability-user', ['title' => 'User One Duplicate'])
        ->assertStatus(409)
        ->assertJsonPath('error', QuotaExceededException::ERROR_CODE)
        ->assertJsonPath('availability.remaining', 0);

    // Actor Two still has remaining: 1 and succeeds.
    $propsTwo = AvailabilityTestQuotaForm::make()->toInertiaProps(availabilityTestRequestFor($userTwo));
    expect($propsTwo['availability']['open'])->toBeTrue();
    expect($propsTwo['availability']['remaining'])->toBe(1);

    $this->actingAs($userTwo)
        ->withHeader('X-Form-Context-Token', $propsTwo['contextToken'])
        ->postJson('/__test-availability-user', ['title' => 'User Two Submission'])
        ->assertOk();

    expect(AvailabilityTestQuotaForm::$handleCalls)->toBe(2);

    // Guard behavior when actorKey is missing for per_user:
    $guard = new AvailabilityGuard($this->app->make('db'));
    $config = (new AvailabilityConfig)->withMaxSubmissions(1, AvailabilityConfig::SCOPE_PER_USER);

    // evaluate() is side-effect-free and does not throw without an actorKey.
    $anonState = $guard->evaluate('availability-test-user', $config, tenantId: null, actorKey: null);
    expect($anonState->open)->toBeTrue();
    expect($anonState->status)->toBe(AvailabilityState::STATUS_OPEN);
    expect($anonState->remaining)->toBeNull();

    // assertOpen() and reserveSlot() reject missing or blank actorKey cleanly.
    expect(static fn () => $guard->assertOpen('availability-test-user', $config, tenantId: null, actorKey: null))
        ->toThrow(InvalidArgumentException::class);
    expect(static fn () => $guard->reserveSlot('availability-test-user', $config, tenantId: null, actorKey: '   '))
        ->toThrow(InvalidArgumentException::class);
});

it('short-circuits maxSubmissions(0) cleanly to 409 quota_exceeded with remaining 0 and zero DB writes', function (): void {
    AvailabilityTestQuotaForm::$maxSubmissions = 0;
    AvailabilityTestQuotaForm::$quotaScope = AvailabilityConfig::SCOPE_GLOBAL;
    AvailabilityTestQuotaForm::$closedTitle = 'Disabled';
    AvailabilityTestQuotaForm::$closedMessage = 'Submissions are paused.';
    AvailabilityTestQuotaForm::$throwInHandle = false;
    AvailabilityTestQuotaForm::$externalErrorInHandle = null;
    AvailabilityTestQuotaForm::$handleCalls = 0;

    Route::post('/__test-availability-zero', static fn (Request $request) => AvailabilityTestQuotaForm::make()->submit($request));

    $user = TestUser::query()->create(['name' => 'Zero Cap User', 'email' => 'zero-cap@test.local']);
    $props = AvailabilityTestQuotaForm::make()->toInertiaProps(availabilityTestRequestFor($user));

    expect($props['availability'])->toBe([
        'open' => false,
        'status' => AvailabilityState::STATUS_QUOTA_REACHED,
        'opensAt' => null,
        'closesAt' => null,
        'remaining' => 0,
        'closedView' => [
            'title' => 'Disabled',
            'message' => 'Submissions are paused.',
        ],
    ]);
    expect(DB::table('form_quota_counters')->count())->toBe(0);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $props['contextToken'])
        ->postJson('/__test-availability-zero', ['title' => 'Zero Blocked'])
        ->assertStatus(409)
        ->assertJsonPath('error', QuotaExceededException::ERROR_CODE)
        ->assertJsonPath('message', 'Submissions are paused.')
        ->assertJsonPath('availability.open', false)
        ->assertJsonPath('availability.status', AvailabilityState::STATUS_QUOTA_REACHED)
        ->assertJsonPath('availability.remaining', 0);

    expect(AvailabilityTestQuotaForm::$handleCalls)->toBe(0);
    expect(DB::table('form_quota_counters')->count())->toBe(0);

    $guard = new AvailabilityGuard($this->app->make('db'));
    $zeroConfig = (new AvailabilityConfig)->withMaxSubmissions(0, AvailabilityConfig::SCOPE_PER_USER);

    // Direct guard reserveSlot() with maxSubmissions(0) short-circuits cleanly without inserting a counter row.
    $caught = null;
    try {
        $guard->reserveSlot('zero-direct', $zeroConfig, null, 'user:1');
    } catch (QuotaExceededException $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(QuotaExceededException::class);
    expect($caught?->state->remaining)->toBe(0);
    expect(DB::table('form_quota_counters')->count())->toBe(0);
});

it('rolls back reserved quota slots when handle() throws or records an external error inside FormTransactionManager::run()', function (): void {
    AvailabilityTestQuotaForm::$maxSubmissions = 2;
    AvailabilityTestQuotaForm::$quotaScope = AvailabilityConfig::SCOPE_GLOBAL;
    AvailabilityTestQuotaForm::$closedTitle = 'Full';
    AvailabilityTestQuotaForm::$closedMessage = 'Full.';
    AvailabilityTestQuotaForm::$throwInHandle = false;
    AvailabilityTestQuotaForm::$externalErrorInHandle = null;
    AvailabilityTestQuotaForm::$handleCalls = 0;

    Route::post('/__test-availability-rollback', static fn (Request $request) => AvailabilityTestQuotaForm::make()->submit($request));

    $user = TestUser::query()->create(['name' => 'Rollback User', 'email' => 'quota-rollback@test.local']);

    // 1. First submit fails with external error before any counter row existed -> 422 and zero rows persisted.
    AvailabilityTestQuotaForm::$externalErrorInHandle = 'Upstream rejected order.';
    $token1 = AvailabilityTestQuotaForm::make()->toInertiaProps(availabilityTestRequestFor($user))['contextToken'];
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token1)
        ->postJson('/__test-availability-rollback', ['title' => 'External Error'])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['title']]);

    expect(DB::table('form_quota_counters')->count())->toBe(0);

    // 2. Second submit throws inside handle() -> exception propagates and counter row stays rolled back.
    AvailabilityTestQuotaForm::$externalErrorInHandle = null;
    AvailabilityTestQuotaForm::$throwInHandle = true;
    $token2 = AvailabilityTestQuotaForm::make()->toInertiaProps(availabilityTestRequestFor($user))['contextToken'];

    $reqThrow = Request::create('/__test-availability-rollback', 'POST', ['title' => 'Boom']);
    $reqThrow->headers->set('X-Form-Context-Token', $token2);
    $reqThrow->setUserResolver(static fn (): TestUser => $user);

    expect(static fn () => AvailabilityTestQuotaForm::make()->submit($reqThrow))
        ->toThrow(RuntimeException::class);

    expect(DB::table('form_quota_counters')->count())->toBe(0);

    // 3. Valid submit succeeds and takes slot 1 (submission_count = 1, remaining = 1).
    AvailabilityTestQuotaForm::$throwInHandle = false;
    $token3 = AvailabilityTestQuotaForm::make()->toInertiaProps(availabilityTestRequestFor($user))['contextToken'];
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token3)
        ->postJson('/__test-availability-rollback', ['title' => 'Committed Slot 1'])
        ->assertOk();

    expect((int) DB::table('form_quota_counters')->value('submission_count'))->toBe(1);

    // 4. Subsequent rollback on existing counter row leaves submission_count at 1 (remaining still 1).
    AvailabilityTestQuotaForm::$externalErrorInHandle = 'Card declined.';
    $token4 = AvailabilityTestQuotaForm::make()->toInertiaProps(availabilityTestRequestFor($user))['contextToken'];
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token4)
        ->postJson('/__test-availability-rollback', ['title' => 'Declined Slot 2'])
        ->assertStatus(422);

    expect((int) DB::table('form_quota_counters')->value('submission_count'))->toBe(1);

    // 5. Direct FormTransactionManager::run() rollback test.
    $tx = $this->app->make(FormTransactionManager::class);
    $guard = $this->app->make(AvailabilityGuard::class);
    $config = (new AvailabilityConfig)->withMaxSubmissions(2, AvailabilityConfig::SCOPE_GLOBAL);

    expect(static fn () => $tx->run(static function () use ($guard, $config): never {
        $guard->reserveSlot('availability-test-quota', $config);

        throw new RuntimeException('Abort transaction after reserveSlot().');
    }))->toThrow(RuntimeException::class);

    expect((int) DB::table('form_quota_counters')->value('submission_count'))->toBe(1);

    // 6. Final valid submit succeeds and takes slot 2 cleanly.
    AvailabilityTestQuotaForm::$externalErrorInHandle = null;
    $token5 = AvailabilityTestQuotaForm::make()->toInertiaProps(availabilityTestRequestFor($user))['contextToken'];
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token5)
        ->postJson('/__test-availability-rollback', ['title' => 'Committed Slot 2'])
        ->assertOk();

    expect((int) DB::table('form_quota_counters')->value('submission_count'))->toBe(2);
});

it('rejects invalid AvailabilityConfig arguments', function (): void {
    $opensAt = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    $closesBefore = CarbonImmutable::parse('2026-12-21 11:00:00 UTC');

    expect(static fn () => new AvailabilityConfig(opensAt: $opensAt, closesAt: $closesBefore))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => new AvailabilityConfig(maxSubmissions: -1))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => new AvailabilityConfig(quotaScope: 'per_organization'))
        ->toThrow(InvalidArgumentException::class);
});

it('short-circuits maxSubmissions(0) for per_user with null actorKey to 409 and reserves hot-path slots via UPDATE-first', function (): void {
    $guard = new AvailabilityGuard($this->app->make('db'));
    $zeroPerUser = (new AvailabilityConfig)->withMaxSubmissions(0, AvailabilityConfig::SCOPE_PER_USER);

    $state = $guard->evaluate('zero-per-user-null', $zeroPerUser, tenantId: null, actorKey: null);
    expect($state->open)->toBeFalse();
    expect($state->status)->toBe(AvailabilityState::STATUS_QUOTA_REACHED);
    expect($state->remaining)->toBe(0);

    $caught = null;
    try {
        $guard->reserveSlot('zero-per-user-null', $zeroPerUser, tenantId: null, actorKey: null);
    } catch (QuotaExceededException $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(QuotaExceededException::class);
    expect($caught?->state->remaining)->toBe(0);
    expect(DB::table('form_quota_counters')->count())->toBe(0);

    // Cold row inserts with submission_count = 1; hot row increments cleanly via UPDATE-first without inserting.
    $hotConfig = (new AvailabilityConfig)->withMaxSubmissions(3, AvailabilityConfig::SCOPE_GLOBAL);
    expect($guard->reserveSlot('update-first-hot', $hotConfig, connectionName: null)->remaining)->toBe(2);
    expect($guard->reserveSlot('update-first-hot', $hotConfig, connectionName: null)->remaining)->toBe(1);
    expect($guard->reserveSlot('update-first-hot', $hotConfig, connectionName: null)->remaining)->toBe(0);
    expect(static fn () => $guard->reserveSlot('update-first-hot', $hotConfig, connectionName: null))
        ->toThrow(QuotaExceededException::class);
    expect((int) DB::table('form_quota_counters')->where('form_key', 'update-first-hot')->value('submission_count'))->toBe(3);
});

it('retries conditional UPDATE on cold-row concurrency race when existingCount is below maxSubmissions and avoids pre-insert lockForUpdate', function (): void {
    $realConnection = DB::connection();
    $config = (new AvailabilityConfig)->withMaxSubmissions(10, AvailabilityConfig::SCOPE_GLOBAL);

    $makeProxyResolver = static function (
        SQLiteConnection $base,
        Closure $onUpdate,
        Closure $onValue,
    ): ConnectionResolverInterface {
        $state = (object) [
            'updateCalls' => 0,
            'lockCalls' => 0,
        ];

        $proxyConnection = new class($base, $state, $onUpdate, $onValue) extends SQLiteConnection
        {
            public function __construct(
                private readonly SQLiteConnection $base,
                private readonly object $state,
                private readonly Closure $onUpdate,
                private readonly Closure $onValue,
            ) {
                parent::__construct($base->getPdo(), $base->getDatabaseName(), $base->getTablePrefix(), $base->getConfig());
            }

            public function query(): QueryBuilder
            {
                return new class($this, $this->getQueryGrammar(), $this->getPostProcessor(), $this->state, $this->onUpdate, $this->onValue) extends QueryBuilder
                {
                    public function __construct(
                        ConnectionInterface $connection,
                        $grammar,
                        $processor,
                        private readonly object $state,
                        private readonly Closure $onUpdate,
                        private readonly Closure $onValue,
                    ) {
                        parent::__construct($connection, $grammar, $processor);
                    }

                    public function lockForUpdate()
                    {
                        $this->state->lockCalls++;

                        return parent::lockForUpdate();
                    }

                    public function update(array $values): int
                    {
                        $this->state->updateCalls++;
                        $override = ($this->onUpdate)($this->state->updateCalls, $values);
                        if (is_int($override)) {
                            return $override;
                        }

                        return parent::update($values);
                    }

                    public function value($column)
                    {
                        ($this->onValue)($this->state->lockCalls, (string) $column);

                        return parent::value($column);
                    }
                };
            }
        };

        return new class($proxyConnection, $state) implements ConnectionResolverInterface
        {
            public function __construct(
                public readonly SQLiteConnection $proxy,
                public readonly object $state,
            ) {}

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
    };

    // 1. Cold-row race: initial UPDATE sees 0 rows, concurrent tx commits submission_count = 1 (< 10),
    //    non-locking SELECT sees 1, retry conditional UPDATE increments 1 -> 2 and returns remaining = 8.
    $raceScopeHash = ScopeHash::make(null, 'cold-race-retry', 'quota:'.AvailabilityConfig::SCOPE_GLOBAL, null);
    $raceInserted = false;
    $lockCallsAtPreRead = null;
    $resolver = $makeProxyResolver(
        $realConnection,
        onUpdate: static function (int $call): ?int {
            return $call === 1 ? 0 : null;
        },
        onValue: static function (int $lockCalls) use ($realConnection, $raceScopeHash, &$raceInserted, &$lockCallsAtPreRead): void {
            if (! $raceInserted) {
                $raceInserted = true;
                $lockCallsAtPreRead = $lockCalls;
                $realConnection->table('form_quota_counters')->insert([
                    'id' => '00000000-0000-4000-8000-000000000101',
                    'scope_hash' => $raceScopeHash,
                    'tenant_id' => null,
                    'form_key' => 'cold-race-retry',
                    'quota_scope' => AvailabilityConfig::SCOPE_GLOBAL,
                    'actor_key' => null,
                    'submission_count' => 1,
                    'max_submissions' => 10,
                    'created_at' => '2026-12-21 12:00:00',
                    'updated_at' => '2026-12-21 12:00:00',
                ]);
            }
        },
    );

    $guard = new AvailabilityGuard($resolver);
    $state = $guard->reserveSlot('cold-race-retry', $config);
    expect($state->open)->toBeTrue();
    expect($state->remaining)->toBe(8);
    expect($lockCallsAtPreRead)->toBe(0);
    expect($resolver->state->lockCalls)->toBe(0);
    expect($resolver->state->updateCalls)->toBe(2);
    expect((int) $realConnection->table('form_quota_counters')->where('scope_hash', $raceScopeHash)->value('submission_count'))->toBe(2);

    // 2. Existing count >= maxSubmissions fast-rejects with QuotaExceededException without lockForUpdate.
    $fullScopeHash = ScopeHash::make(null, 'cold-race-full', 'quota:'.AvailabilityConfig::SCOPE_GLOBAL, null);
    $realConnection->table('form_quota_counters')->insert([
        'id' => '00000000-0000-4000-8000-000000000102',
        'scope_hash' => $fullScopeHash,
        'tenant_id' => null,
        'form_key' => 'cold-race-full',
        'quota_scope' => AvailabilityConfig::SCOPE_GLOBAL,
        'actor_key' => null,
        'submission_count' => 10,
        'max_submissions' => 10,
        'created_at' => '2026-12-21 12:00:00',
        'updated_at' => '2026-12-21 12:00:00',
    ]);
    $fullResolver = $makeProxyResolver(
        $realConnection,
        onUpdate: static fn (): ?int => null,
        onValue: static function (): void {},
    );
    expect(static fn () => (new AvailabilityGuard($fullResolver))->reserveSlot('cold-race-full', $config))
        ->toThrow(QuotaExceededException::class);
    expect($fullResolver->state->lockCalls)->toBe(0);

    // 3. Post-retry failure path (existingCount < max, then retry UPDATE hits 0 because concurrent tx filled quota)
    //    uses lockForUpdate: true strictly on the post-retry failure read and throws QuotaExceededException.
    $exhaustedScopeHash = ScopeHash::make(null, 'cold-race-exhaust', 'quota:'.AvailabilityConfig::SCOPE_GLOBAL, null);
    $realConnection->table('form_quota_counters')->insert([
        'id' => '00000000-0000-4000-8000-000000000103',
        'scope_hash' => $exhaustedScopeHash,
        'tenant_id' => null,
        'form_key' => 'cold-race-exhaust',
        'quota_scope' => AvailabilityConfig::SCOPE_GLOBAL,
        'actor_key' => null,
        'submission_count' => 1,
        'max_submissions' => 10,
        'created_at' => '2026-12-21 12:00:00',
        'updated_at' => '2026-12-21 12:00:00',
    ]);
    $exhaustResolver = $makeProxyResolver(
        $realConnection,
        onUpdate: static function (int $call) use ($realConnection, $exhaustedScopeHash): ?int {
            if ($call === 1) {
                return 0;
            }
            $realConnection->table('form_quota_counters')
                ->where('scope_hash', $exhaustedScopeHash)
                ->update(['submission_count' => 10]);

            return 0;
        },
        onValue: static function (): void {},
    );
    expect(static fn () => (new AvailabilityGuard($exhaustResolver))->reserveSlot('cold-race-exhaust', $config))
        ->toThrow(QuotaExceededException::class);
    expect($exhaustResolver->state->updateCalls)->toBe(2);
    expect($exhaustResolver->state->lockCalls)->toBe(1);
});
