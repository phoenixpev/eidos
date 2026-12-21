<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ReferenceGeneratorContract;
use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Events\FormSubmitted;
use Eidos\Forms\Events\SubmissionDeleted;
use Eidos\Forms\Events\SubmissionProcessed;
use Eidos\Forms\Events\SubmissionProcessingFailed;
use Eidos\Forms\Events\SubmissionReceived;
use Eidos\Forms\Exceptions\ReferenceCollisionException;
use Eidos\Forms\Exceptions\UnauthorizedFieldActionException;
use Eidos\Forms\Exceptions\UnknownInboxFieldException;
use Eidos\Forms\Exceptions\UnsupportedInboxOperatorException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Submissions\ReferenceContext;
use Eidos\Forms\Submissions\SubmissionStore;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

final class E01EventTrace
{
    /** @var list<array{name: string, txLevel: int, processingStatus?: string|null}> */
    public static array $entries = [];

    public static function reset(): void
    {
        self::$entries = [];
    }
}

final class E01StoreTestForm extends AbstractForm
{
    public static bool $shouldThrow = false;

    public static bool $storeEnabled = true;

    public static string $failureMessage = 'SUPER_SECRET_DB_PASSWORD_999';

    public function id(): string
    {
        return 'e01-store-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/e01-store-test', 'POST')
            ->storeSubmissions(
                enabled: self::$storeEnabled,
                referencePrefix: 'REQ',
                guestEmailField: 'email',
            );
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')
                ->label('Title')
                ->required()
                ->inboxColumn(label: 'Title', order: 1)
                ->searchableInInbox(),
            TextInput::make('email')
                ->label('Email')
                ->email()
                ->required()
                ->filterableInInbox(),
            Select::make('priority')
                ->label('Priority')
                ->options([
                    'low' => 'Low',
                    'high' => 'High',
                ])
                ->filterableInInbox(),
            NumberInput::make('amount')
                ->label('Amount')
                ->integer()
                ->filterableInInbox(),
            TextInput::make('notes')
                ->label('Notes')
                ->searchableInInbox(),
            Group::make('location')
                ->schema([
                    TextInput::make('city')
                        ->label('City')
                        ->filterableInInbox(),
                ]),
            TextInput::make('internal_note')
                ->label('Internal Note')
                ->canSee(static fn (array $ctx): bool => ($ctx['user'] ?? null) instanceof TestUser && $ctx['user']->isAdmin())
                ->inboxColumn(label: 'Internal Note', order: 2),
            PasswordInput::make('password')
                ->label('Password'),
            TextInput::make('transient_code')
                ->label('Transient Code')
                ->saveWhen(false),
            TextInput::make('internal_secret')
                ->label('Internal Secret')
                ->excludeFromSubmissionStore(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        E01EventTrace::$entries[] = [
            'name' => 'handle',
            'txLevel' => DB::transactionLevel(),
        ];

        if (self::$shouldThrow) {
            throw new RuntimeException(self::$failureMessage);
        }

        return FormSubmissionResult::showReceipt(
            receipt: ['title' => 'Request received'],
            message: 'Submission saved.',
        );
    }
}

final class E01NoPayloadTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'e01-no-payload-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/e01-no-payload-test', 'POST')
            ->storeSubmissions(
                enabled: true,
                referencePrefix: 'NOP',
                storePayload: false,
            );
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')
                ->label('Title')
                ->required(),
            PasswordInput::make('password')
                ->label('Password'),
            TextInput::make('transient_code')
                ->label('Transient Code')
                ->saveWhen(false),
            TextInput::make('internal_secret')
                ->label('Internal Secret')
                ->excludeFromSubmissionStore(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E01NestedTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'e01-nested-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/e01-nested-test', 'POST')
            ->storeSubmissions(
                enabled: true,
                referencePrefix: 'NST',
            );
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')
                ->label('Title')
                ->required(),
            Repeater::make('items')->schema([
                TextInput::make('label')->label('Label'),
                TextInput::make('admin_note')
                    ->label('Admin Note')
                    ->canSee(static fn (array $ctx): bool => ($ctx['user'] ?? null) instanceof TestUser && $ctx['user']->isAdmin()),
                PasswordInput::make('item_password')->label('Item Password'),
                TextInput::make('item_transient')
                    ->label('Item Transient')
                    ->saveWhen(false),
                TextInput::make('item_secret')
                    ->label('Item Secret')
                    ->excludeFromSubmissionStore(),
                Repeater::make('sub_items')
                    ->canSee(static fn (array $ctx): bool => ($ctx['user'] ?? null) instanceof TestUser && $ctx['user']->isAdmin())
                    ->schema([
                        TextInput::make('detail')->label('Detail'),
                    ]),
                BlockBuilder::make('blocks')->blocks([
                    Block::make('note')->schema([
                        TextInput::make('body')->label('Body'),
                        TextInput::make('restricted_body')
                            ->label('Restricted Body')
                            ->canSee(static fn (array $ctx): bool => ($ctx['user'] ?? null) instanceof TestUser && $ctx['user']->isAdmin()),
                        PasswordInput::make('block_password')->label('Block Password'),
                        TextInput::make('block_secret')
                            ->label('Block Secret')
                            ->excludeFromSubmissionStore(),
                    ]),
                    Block::make('internal')
                        ->canSee(static fn (array $ctx): bool => ($ctx['user'] ?? null) instanceof TestUser && $ctx['user']->isAdmin())
                        ->schema([
                            TextInput::make('classified')->label('Classified'),
                        ]),
                ]),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E01CustomReferencePrefix
{
    public function __construct(public readonly string $value = 'CaseRef') {}
}

final class E01CustomDiReferenceGenerator implements ReferenceGeneratorContract
{
    public function __construct(private readonly E01CustomReferencePrefix $prefix) {}

    public function generate(ReferenceContext $context): string
    {
        return $this->prefix->value.'-AbCd-0001';
    }
}

final class E01SequentialReferenceGenerator implements ReferenceGeneratorContract
{
    /** @var list<string> */
    private array $sequence;

    private int $index = 0;

    /**
     * @param  list<string>  $sequence
     */
    public function __construct(array $sequence)
    {
        $this->sequence = $sequence;
    }

    public function generate(ReferenceContext $context): string
    {
        $value = $this->sequence[$this->index] ?? $this->sequence[array_key_last($this->sequence)];
        $this->index++;

        return $value;
    }
}

beforeEach(function (): void {
    E01EventTrace::reset();
    E01StoreTestForm::$shouldThrow = false;
    E01StoreTestForm::$storeEnabled = true;
    E01StoreTestForm::$failureMessage = 'SUPER_SECRET_DB_PASSWORD_999';
    FormBuilder::resolveTenantUsing(null);
});

afterEach(function (): void {
    E01EventTrace::reset();
    E01StoreTestForm::$shouldThrow = false;
    E01StoreTestForm::$storeEnabled = true;
    FormBuilder::resolveTenantUsing(null);
    config()->set('form-builder.submissions.reference.generator', 'random');
    $this->app->forgetScopedInstances();
});

it('persists one encrypted submission row with HKDF hashes, display snapshot, receipt reference, and excluded secrets', function (): void {
    $testable = E01StoreTestForm::test()
        ->fill([
            'title' => 'Acme Procurement',
            'email' => 'Guest@Example.Test',
            'priority' => 'high',
            'amount' => 250,
            'notes' => 'Expedite Q4 delivery',
            'city' => 'Lisbon',
            'password' => 'super-secret-password',
            'transient_code' => 'discard-on-save',
            'internal_secret' => 'do-not-store-this',
        ])
        ->submit()
        ->assertSuccessful()
        ->assertSubmissionStored(static function (FormSubmission $submission): void {
            expect($submission->processing_status)->toBe('completed')
                ->and($submission->status)->toBe('submitted')
                ->and($submission->processed_at)->not->toBeNull()
                ->and($submission->submitted_at)->not->toBeNull()
                ->and($submission->form_key)->toBe('e01-store-test')
                ->and($submission->form_class)->toBe(E01StoreTestForm::class)
                ->and($submission->form_version)->toBe(1)
                ->and($submission->schema_hash)->toMatch('/\A[0-9a-f]{64}\z/')
                ->and($submission->submitter_type)->toBeNull()
                ->and($submission->submitter_id)->toBeNull();
        })
        ->assertReferenceMatches('/\AREQ-[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}\z/');

    expect(FormSubmission::query()->withoutTenantScope()->count())->toBe(1);

    $submission = $testable->submission()->fresh();
    expect($submission)->not->toBeNull();
    assert($submission instanceof FormSubmission);

    $response = $testable->response();
    expect($response)->toBeInstanceOf(JsonResponse::class);
    $json = $response->getData(true);
    expect($json['receipt']['reference'] ?? null)->toBe($submission->reference);

    $rawRow = DB::table('form_submissions')->where('id', $submission->id)->first();
    expect($rawRow)->not->toBeNull();

    // Raw DB columns must be encrypted and free of plaintext values or raw IPs.
    expect($rawRow->payload)->not->toContain('Acme Procurement')
        ->and($rawRow->payload)->not->toContain('Guest@Example.Test')
        ->and($rawRow->payload)->not->toContain('super-secret-password')
        ->and($rawRow->payload)->not->toContain('discard-on-save')
        ->and($rawRow->payload)->not->toContain('do-not-store-this')
        ->and($rawRow->guest_email)->not->toBe('Guest@Example.Test')
        ->and($rawRow->display_snapshot)->not->toContain('High')
        ->and($rawRow->meta)->not->toContain('127.0.0.1');

    $expectedEmailHash = hash_hmac(
        'sha256',
        'type:guest_email:guest@example.test',
        KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX),
    );
    $expectedIpHash = hash_hmac(
        'sha256',
        '127.0.0.1',
        KeyDerivation::deriveKey(KeyDerivation::INFO_IP_HASH),
    );

    expect($submission->guest_email)->toBe('Guest@Example.Test')
        ->and($submission->guest_email_hash)->toBe($expectedEmailHash)
        ->and($submission->meta)->toHaveKey('ip_hash', $expectedIpHash)
        ->and($submission->meta)->not->toHaveKey('ip')
        ->and($submission->meta)->not->toHaveKey('ip_address')
        ->and($submission->display_snapshot)->toBe(['priority' => ['high' => 'High']]);

    $decryptedPayload = $submission->payload;
    expect($decryptedPayload)->toBeArray()
        ->and($decryptedPayload)->toHaveKey('title', 'Acme Procurement')
        ->and($decryptedPayload)->not->toHaveKey('password')
        ->and($decryptedPayload)->not->toHaveKey('transient_code')
        ->and($decryptedPayload)->not->toHaveKey('internal_secret');

    expect($submission->search_text)
        ->toContain('Acme Procurement')
        ->toContain('Expedite Q4 delivery')
        ->not->toContain('super-secret-password')
        ->not->toContain('discard-on-save')
        ->not->toContain('do-not-store-this')
        ->not->toContain('127.0.0.1');

    // Model serialization must hide sensitive columns.
    $serialized = $submission->toArray();
    expect($serialized)->not->toHaveKey('payload')
        ->and($serialized)->not->toHaveKey('display_snapshot')
        ->and($serialized)->not->toHaveKey('guest_email')
        ->and($serialized)->not->toHaveKey('guest_email_hash')
        ->and($serialized)->not->toHaveKey('idempotency_key');
});

it('strips password, saveWhen(false), excludeFromSubmissionStore(), and raw IP meta even when SubmissionStore::record() is called directly', function (): void {
    $form = new E01StoreTestForm;
    $user = TestUser::query()->create([
        'name' => 'Submitter',
        'email' => 'submitter@example.test',
        'role' => 'user',
    ]);
    $request = Request::create('/test/direct', 'POST', server: ['REMOTE_ADDR' => '192.0.2.55']);

    $submission = app(SubmissionStore::class)->record(
        form: $form,
        values: [
            'title' => 'Direct Record',
            'email' => 'ignored-guest@example.test',
            'password' => 'plain-password',
            'transient_code' => 'skip-save-when',
            'internal_secret' => 'skip-excluded',
        ],
        request: $request,
        submitter: $user,
        meta: [
            'ip' => '203.0.113.42',
            'ip_address' => '198.51.100.7',
            'source' => 'api',
        ],
    );

    $expectedIpHash = hash_hmac(
        'sha256',
        '192.0.2.55',
        KeyDerivation::deriveKey(KeyDerivation::INFO_IP_HASH),
    );

    expect($submission->payload)->toBe([
        'title' => 'Direct Record',
        'email' => 'ignored-guest@example.test',
    ])
        ->and($submission->submitter_type)->toBe($user->getMorphClass())
        ->and($submission->submitter_id)->toBe((string) $user->getKey())
        ->and($submission->guest_email)->toBeNull()
        ->and($submission->guest_email_hash)->toBeNull()
        ->and($submission->meta)->toBe([
            'source' => 'api',
            'ip_hash' => $expectedIpHash,
            'user_agent' => 'Symfony',
        ]);

    $rawMeta = (string) DB::table('form_submissions')->where('id', $submission->id)->value('meta');
    expect($rawMeta)
        ->not->toContain('203.0.113.42')
        ->not->toContain('198.51.100.7')
        ->not->toContain('192.0.2.55');
});

it('rolls back the submission, clears lastRecorded, and fires SubmissionProcessingFailed without leaking the exception message when handle() throws', function (): void {
    E01StoreTestForm::$shouldThrow = true;
    E01StoreTestForm::$failureMessage = 'SENSITIVE_SQL_CREDENTIALS_12345';

    $fired = [];
    $failedEvent = null;
    $receivedEvent = null;

    Event::listen(SubmissionReceived::class, static function (SubmissionReceived $event) use (&$fired, &$receivedEvent): void {
        $fired[] = 'SubmissionReceived';
        $receivedEvent = $event;
    });
    Event::listen(SubmissionProcessed::class, static function () use (&$fired): void {
        $fired[] = 'SubmissionProcessed';
    });
    Event::listen(FormSubmitted::class, static function () use (&$fired): void {
        $fired[] = 'FormSubmitted';
    });
    Event::listen(SubmissionProcessingFailed::class, static function (SubmissionProcessingFailed $event) use (&$fired, &$failedEvent): void {
        $fired[] = 'SubmissionProcessingFailed';
        $failedEvent = $event;
    });

    $testable = E01StoreTestForm::test()->fill([
        'title' => 'Rollback Me',
        'email' => 'rollback@example.test',
        'priority' => 'low',
        'amount' => 10,
    ]);

    expect(static fn () => $testable->submit())
        ->toThrow(RuntimeException::class, 'SENSITIVE_SQL_CREDENTIALS_12345');

    expect(DB::table('form_submissions')->count())->toBe(0)
        ->and(app(SubmissionStore::class)->lastRecorded('e01-store-test'))->toBeNull()
        ->and($testable->form()->lastStoredSubmission())->toBeNull()
        ->and($fired)->toBe(['SubmissionReceived', 'SubmissionProcessingFailed'])
        ->and($failedEvent)->toBeInstanceOf(SubmissionProcessingFailed::class)
        ->and($failedEvent->errorClass)->toBe(RuntimeException::class)
        ->and($failedEvent->errorCode)->toBeNull()
        ->and($receivedEvent)->toBeInstanceOf(SubmissionReceived::class);

    $failedPayload = json_encode($failedEvent->toArray(), JSON_THROW_ON_ERROR);
    $receivedPayload = json_encode($receivedEvent->toArray(), JSON_THROW_ON_ERROR);

    expect($failedPayload)
        ->not->toContain('SENSITIVE_SQL_CREDENTIALS_12345')
        ->not->toContain('Rollback Me')
        ->not->toContain('rollback@example.test')
        ->and($receivedPayload)
        ->not->toContain('Rollback Me')
        ->not->toContain('rollback@example.test');
});

it('dispatches SubmissionReceived -> handle() -> SubmissionProcessed (after commit) -> FormSubmitted in strict order', function (): void {
    expect(is_subclass_of(SubmissionProcessed::class, ShouldDispatchAfterCommit::class))->toBeTrue();

    Event::listen(SubmissionReceived::class, static function (SubmissionReceived $event): void {
        E01EventTrace::$entries[] = [
            'name' => 'SubmissionReceived',
            'txLevel' => DB::transactionLevel(),
            'processingStatus' => $event->submission->processing_status,
        ];
    });
    Event::listen(SubmissionProcessed::class, static function (SubmissionProcessed $event): void {
        E01EventTrace::$entries[] = [
            'name' => 'SubmissionProcessed',
            'txLevel' => DB::transactionLevel(),
            'processingStatus' => $event->submission->processing_status,
        ];
    });
    Event::listen(FormSubmitted::class, static function (): void {
        E01EventTrace::$entries[] = [
            'name' => 'FormSubmitted',
            'txLevel' => DB::transactionLevel(),
        ];
    });

    E01StoreTestForm::test()
        ->fill([
            'title' => 'Ordered Events',
            'email' => 'order@example.test',
        ])
        ->submit()
        ->assertSuccessful()
        ->assertSubmissionStored();

    expect(array_column(E01EventTrace::$entries, 'name'))->toBe([
        'SubmissionReceived',
        'handle',
        'SubmissionProcessed',
        'FormSubmitted',
    ])
        ->and(E01EventTrace::$entries[0]['txLevel'])->toBeGreaterThan(0)
        ->and(E01EventTrace::$entries[0]['processingStatus'])->toBe('processing')
        ->and(E01EventTrace::$entries[1]['txLevel'])->toBeGreaterThan(0)
        ->and(E01EventTrace::$entries[2]['txLevel'])->toBe(0)
        ->and(E01EventTrace::$entries[2]['processingStatus'])->toBe('completed')
        ->and(E01EventTrace::$entries[3]['txLevel'])->toBe(0);
});

it('dispatches SubmissionDeleted with accurate permanent flag for soft and permanent deletes', function (): void {
    expect(is_subclass_of(SubmissionDeleted::class, ShouldDispatchAfterCommit::class))->toBeTrue();

    /** @var list<array{permanent: bool, payload: array<string, int|string|bool|null>}> $deletedEvents */
    $deletedEvents = [];
    Event::listen(SubmissionDeleted::class, static function (SubmissionDeleted $event) use (&$deletedEvents): void {
        $deletedEvents[] = [
            'permanent' => $event->permanent,
            'payload' => $event->toArray(),
        ];
    });

    $softTarget = FormSubmission::factory()
        ->forForm('e01-store-test', E01StoreTestForm::class)
        ->withPayload(['title' => 'Secret Soft Title'])
        ->withGuestEmail('soft@example.test')
        ->create();

    $hardTarget = FormSubmission::factory()
        ->forForm('e01-store-test', E01StoreTestForm::class)
        ->withPayload(['title' => 'Secret Hard Title'])
        ->withGuestEmail('hard@example.test')
        ->create();

    $store = app(SubmissionStore::class);

    expect($store->delete($softTarget, permanent: false))->toBeTrue()
        ->and(FormSubmission::query()->withoutTenantScope()->find($softTarget->id))->toBeNull()
        ->and(FormSubmission::withTrashed()->withoutTenantScope()->find($softTarget->id))->not->toBeNull();

    expect($store->delete($hardTarget, permanent: true))->toBeTrue()
        ->and(DB::table('form_submissions')->where('id', $hardTarget->id)->exists())->toBeFalse();

    expect($deletedEvents)->toHaveCount(2)
        ->and($deletedEvents[0]['permanent'])->toBeFalse()
        ->and($deletedEvents[0]['payload']['permanent'])->toBeFalse()
        ->and(json_encode($deletedEvents[0]['payload'], JSON_THROW_ON_ERROR))
        ->not->toContain('Secret Soft Title')
        ->not->toContain('soft@example.test')
        ->and($deletedEvents[1]['permanent'])->toBeTrue()
        ->and($deletedEvents[1]['payload']['permanent'])->toBeTrue()
        ->and(json_encode($deletedEvents[1]['payload'], JSON_THROW_ON_ERROR))
        ->not->toContain('Secret Hard Title')
        ->not->toContain('hard@example.test');
});

it('retries on reference collision and throws ReferenceCollisionException when attempts are exhausted', function (): void {
    FormSubmission::factory()
        ->forForm('e01-store-test', E01StoreTestForm::class)
        ->withReference('REQ-COLL-0001')
        ->create();

    $retryingStore = new SubmissionStore(
        referenceGenerator: new E01SequentialReferenceGenerator(['REQ-COLL-0001', 'REQ-UNIQ-0002']),
    );
    $recovered = $retryingStore->record(
        form: new E01StoreTestForm,
        values: ['title' => 'Recovered After Collision'],
        processingStatus: 'completed',
    );
    expect($recovered->reference)->toBe('REQ-UNIQ-0002');

    config()->set('form-builder.submissions.reference.max_attempts', 3);
    $exhaustingStore = new SubmissionStore(
        referenceGenerator: new E01SequentialReferenceGenerator(['REQ-COLL-0001']),
    );

    expect(static fn () => $exhaustingStore->record(
        form: new E01StoreTestForm,
        values: ['title' => 'Always Collides'],
        processingStatus: 'completed',
    ))->toThrow(ReferenceCollisionException::class);
});

it('asserts assertSubmissionNotStored() when storeSubmissions is disabled', function (): void {
    E01StoreTestForm::$storeEnabled = false;

    E01StoreTestForm::test()
        ->fill([
            'title' => 'Not Persisted',
            'email' => 'nostore@example.test',
        ])
        ->submit()
        ->assertSuccessful()
        ->assertSubmissionNotStored();

    expect(DB::table('form_submissions')->count())->toBe(0);
});

it('supports SubmissionQuery status, operators, search escaping, submittedBy, authorizeFor, findByReference, withTransient, and tenant isolation', function (): void {
    $admin = TestUser::query()->create(['name' => 'Admin', 'email' => 'admin-q@example.test', 'role' => 'admin']);
    $member = TestUser::query()->create(['name' => 'Member', 'email' => 'member-q@example.test', 'role' => 'user']);
    $form = new E01StoreTestForm;

    $rowA1 = FormSubmission::factory()
        ->forForm('e01-store-test', E01StoreTestForm::class)
        ->forTenant('tenant-a')
        ->withReference('REQ-TENA-0001')
        ->withStatus('submitted')
        ->withPayload(['title' => '100% Pure Match', 'internal_note' => 'vip-only'])
        ->withIndexData(
            ['title' => '100% Pure Match', 'priority' => 'high', 'amount' => 150, 'city' => 'Lisbon', 'internal_note' => 'vip-only'],
            '100% pure match expedite',
        )
        ->create([
            'submitter_type' => $member->getMorphClass(),
            'submitter_id' => (string) $member->getKey(),
            'submitted_at' => CarbonImmutable::parse('2026-06-01 10:00:00', 'UTC'),
        ]);

    $rowA2 = FormSubmission::factory()
        ->forForm('e01-store-test', E01StoreTestForm::class)
        ->forTenant('tenant-a')
        ->withReference('REQ-TENA-0002')
        ->withStatus('approved')
        ->withPayload(['title' => '1000 Wildcard Decoy', 'internal_note' => 'routine'])
        ->withIndexData(
            ['title' => '1000 Wildcard Decoy', 'priority' => 'low', 'amount' => 40, 'city' => null, 'internal_note' => 'routine'],
            '1000 wildcard decoy standard',
        )
        ->create([
            'submitter_type' => $admin->getMorphClass(),
            'submitter_id' => (string) $admin->getKey(),
            'submitted_at' => CarbonImmutable::parse('2026-06-02 10:00:00', 'UTC'),
        ]);

    $rowATransient = FormSubmission::factory()
        ->forForm('e01-store-test', E01StoreTestForm::class)
        ->forTenant('tenant-a')
        ->withReference('REQ-TENA-TRAN')
        ->transient()
        ->withIndexData(['title' => 'Transient Preview', 'amount' => 999], 'transient preview')
        ->create();

    $rowAPending = FormSubmission::factory()
        ->forForm('e01-store-test', E01StoreTestForm::class)
        ->forTenant('tenant-a')
        ->withReference('REQ-TENA-PEND')
        ->pending()
        ->withIndexData(['title' => 'Pending Row', 'amount' => 5], 'pending row')
        ->create();

    $rowB = FormSubmission::factory()
        ->forForm('e01-store-test', E01StoreTestForm::class)
        ->forTenant('tenant-b')
        ->withReference('REQ-TENB-0001')
        ->withIndexData(['title' => 'Tenant B Row', 'priority' => 'high', 'amount' => 500], 'tenant b secret')
        ->create();

    $rowNull = FormSubmission::factory()
        ->forForm('e01-store-test', E01StoreTestForm::class)
        ->forTenant(null)
        ->withReference('REQ-NULL-0001')
        ->withIndexData(['title' => 'Null Tenant Row', 'priority' => 'high', 'amount' => 500], 'null tenant secret')
        ->create();

    $baseQuery = FormBuilder::submissions($form, 'tenant-a');

    // Default query returns only completed, non-transient Tenant A rows (strictly excludes Tenant B and null tenant).
    expect($baseQuery->get()->pluck('id')->all())->toEqualCanonicalizing([$rowA1->id, $rowA2->id]);
    expect(FormBuilder::submissions($form, 'tenant-b')->get()->pluck('id')->all())->toBe([$rowB->id]);
    expect(FormBuilder::submissions($form, null)->get()->pluck('id')->all())->toBe([$rowNull->id]);

    // Status filter + query immutability.
    expect($baseQuery->status('approved')->get()->pluck('id')->all())->toBe([$rowA2->id])
        ->and($baseQuery->status(['submitted', 'approved'])->get()->pluck('id')->all())->toEqualCanonicalizing([$rowA1->id, $rowA2->id])
        ->and($baseQuery->status([])->get())->toHaveCount(0)
        ->and($baseQuery->get())->toHaveCount(2);

    // processingStatus filter.
    expect($baseQuery->processingStatus('pending')->get()->pluck('id')->all())->toBe([$rowAPending->id])
        ->and($baseQuery->processingStatus(null)->get()->pluck('id')->all())->toEqualCanonicalizing([$rowA1->id, $rowA2->id, $rowAPending->id]);

    // withTransient().
    expect($baseQuery->withTransient()->get()->pluck('id')->all())->toEqualCanonicalizing([$rowA1->id, $rowA2->id, $rowATransient->id]);

    // whereField() operators.
    expect($baseQuery->whereField('priority', Operator::Equals, 'high')->get()->pluck('id')->all())->toBe([$rowA1->id])
        ->and($baseQuery->whereField('city', Operator::Equals, null)->get()->pluck('id')->all())->toBe([$rowA2->id])
        ->and($baseQuery->whereField('priority', Operator::NotEquals, 'high')->get()->pluck('id')->all())->toBe([$rowA2->id])
        ->and($baseQuery->whereField('priority', Operator::In, ['high'])->get()->pluck('id')->all())->toBe([$rowA1->id])
        ->and($baseQuery->whereField('priority', Operator::In, [])->get())->toHaveCount(0)
        ->and($baseQuery->whereField('priority', Operator::NotIn, ['high'])->get()->pluck('id')->all())->toBe([$rowA2->id])
        ->and($baseQuery->whereField('amount', Operator::Gt, 100)->get()->pluck('id')->all())->toBe([$rowA1->id])
        ->and($baseQuery->whereField('amount', Operator::Gte, 150)->get()->pluck('id')->all())->toBe([$rowA1->id])
        ->and($baseQuery->whereField('amount', Operator::Lt, 100)->get()->pluck('id')->all())->toBe([$rowA2->id])
        ->and($baseQuery->whereField('amount', Operator::Lte, 40)->get()->pluck('id')->all())->toBe([$rowA2->id])
        ->and($baseQuery->whereField('city', Operator::Filled)->get()->pluck('id')->all())->toBe([$rowA1->id])
        ->and($baseQuery->whereField('city', Operator::Empty)->get()->pluck('id')->all())->toBe([$rowA2->id])
        ->and($baseQuery->whereField('title', Operator::Contains, '100%')->get()->pluck('id')->all())->toBe([$rowA1->id])
        ->and($baseQuery->whereField('title', Operator::StartsWith, '100%')->get()->pluck('id')->all())->toBe([$rowA1->id])
        ->and($baseQuery->whereField('title', Operator::EndsWith, 'Decoy')->get()->pluck('id')->all())->toBe([$rowA2->id]);

    // SQL injection / unsafe path / unknown field / unsupported operator rejections.
    foreach ([
        'title; DROP TABLE form_submissions; --',
        "title') OR 1=1 --",
        '../secret',
        '__proto__.polluted',
        'constructor.prototype',
        'prototype.x',
        'password',
        'unknown_field',
        '',
    ] as $badPath) {
        expect(static fn () => $baseQuery->whereField($badPath, Operator::Equals, 'x'))
            ->toThrow(UnknownInboxFieldException::class);
    }

    foreach ([Operator::IsTrue, Operator::IsFalse, Operator::NotContains, Operator::Regex] as $badOperator) {
        expect(static fn () => $baseQuery->whereField('priority', $badOperator, 'high'))
            ->toThrow(UnsupportedInboxOperatorException::class);
    }

    // search() with wildcard escaping & SQL injection safety.
    expect($baseQuery->search('100%')->get()->pluck('id')->all())->toBe([$rowA1->id])
        ->and($baseQuery->search("' OR 1=1 --")->get())->toHaveCount(0)
        ->and($baseQuery->search('   ')->get())->toHaveCount(2);

    // submittedBy() & submittedBetween() & sortBy().
    expect($baseQuery->submittedBy($member)->get()->pluck('id')->all())->toBe([$rowA1->id])
        ->and($baseQuery->submittedBetween(
            CarbonImmutable::parse('2026-06-02 00:00:00', 'UTC'),
            CarbonImmutable::parse('2026-06-03 00:00:00', 'UTC'),
        )->get()->pluck('id')->all())->toBe([$rowA2->id])
        ->and($baseQuery->sortBy('title', 'asc')->get()->pluck('id')->all())->toBe([$rowA1->id, $rowA2->id])
        ->and($baseQuery->sortBy('title', 'desc')->get()->pluck('id')->all())->toBe([$rowA2->id, $rowA1->id]);

    // authorizeFor() prunes columns, guards filters/sorts, and prunes values().
    $memberQuery = $baseQuery->authorizeFor($member);
    $adminQuery = $baseQuery->authorizeFor($admin);

    expect(array_column($memberQuery->columns(), 'path'))->toBe(['title'])
        ->and(array_column($adminQuery->columns(), 'path'))->toBe(['title', 'internal_note'])
        ->and(static fn () => $memberQuery->whereField('internal_note', Operator::Equals, 'vip-only'))
        ->toThrow(UnauthorizedFieldActionException::class)
        ->and(static fn () => $baseQuery->whereField('internal_note', Operator::Equals, 'vip-only')->authorizeFor($member))
        ->toThrow(UnauthorizedFieldActionException::class)
        ->and(static fn () => $memberQuery->sortBy('internal_note', 'asc'))
        ->toThrow(UnauthorizedFieldActionException::class)
        ->and($adminQuery->whereField('internal_note', Operator::Equals, 'vip-only')->get()->pluck('id')->all())
        ->toBe([$rowA1->id]);

    expect($rowA1->values($member))->not->toHaveKey('internal_note')
        ->and($rowA1->values($admin))->toHaveKey('internal_note', 'vip-only');

    // findByReference() enforces case-insensitive lookup, tenant isolation, and transient filtering.
    expect($baseQuery->findByReference('  req-tena-0001  ')?->id)->toBe($rowA1->id)
        ->and($baseQuery->findByReference('REQ-TENB-0001'))->toBeNull()
        ->and($baseQuery->findByReference('REQ-NULL-0001'))->toBeNull()
        ->and($baseQuery->findByReference('REQ-TENA-TRAN'))->toBeNull()
        ->and($baseQuery->withTransient()->findByReference('REQ-TENA-TRAN')?->id)->toBe($rowATransient->id);
});

it('isolates SubmissionStore::lastRecorded() and SubmissionQuery across Octane Tenant A -> Tenant B -> null requests', function (): void {
    $form = new E01StoreTestForm;
    $activeTenant = 'tenant-a';

    FormBuilder::resolveTenantUsing(static function () use (&$activeTenant): ?string {
        return $activeTenant;
    });

    // Request 1: Tenant A.
    $activeTenant = 'tenant-a';
    $tenantATest = E01StoreTestForm::test()
        ->fill(['title' => 'Alpha Tenant Submission', 'email' => 'alpha@example.test'])
        ->submit()
        ->assertSuccessful()
        ->assertSubmissionStored();

    $submissionA = $tenantATest->submission();
    expect($submissionA->tenant_id)->toBe('tenant-a')
        ->and(app(SubmissionStore::class)->lastRecorded('e01-store-test')?->id)->toBe($submissionA->id)
        ->and(FormBuilder::submissions($form)->get()->pluck('id')->all())->toBe([$submissionA->id]);

    $this->app->forgetScopedInstances();
    expect(app(SubmissionStore::class)->lastRecorded('e01-store-test'))->toBeNull();

    // Request 2: Tenant B.
    $activeTenant = 'tenant-b';
    $tenantBTest = E01StoreTestForm::test()
        ->fill(['title' => 'Beta Tenant Submission', 'email' => 'beta@example.test'])
        ->submit()
        ->assertSuccessful()
        ->assertSubmissionStored();

    $submissionB = $tenantBTest->submission();
    expect($submissionB->tenant_id)->toBe('tenant-b')
        ->and(app(SubmissionStore::class)->lastRecorded('e01-store-test')?->id)->toBe($submissionB->id)
        ->and(FormBuilder::submissions($form)->get()->pluck('id')->all())->toBe([$submissionB->id]);

    $this->app->forgetScopedInstances();
    expect(app(SubmissionStore::class)->lastRecorded('e01-store-test'))->toBeNull();

    // Request 3: null tenant.
    $activeTenant = null;
    $nullTenantTest = E01StoreTestForm::test()
        ->fill(['title' => 'Null Tenant Submission', 'email' => 'null@example.test'])
        ->submit()
        ->assertSuccessful()
        ->assertSubmissionStored();

    $submissionNull = $nullTenantTest->submission();
    expect($submissionNull->tenant_id)->toBeNull()
        ->and(app(SubmissionStore::class)->lastRecorded('e01-store-test')?->id)->toBe($submissionNull->id)
        ->and(FormBuilder::submissions($form)->get()->pluck('id')->all())->toBe([$submissionNull->id]);

    $this->app->forgetScopedInstances();
    expect(app(SubmissionStore::class)->lastRecorded('e01-store-test'))->toBeNull();

    // Verify all 3 rows exist with isolated tenant scopes.
    expect(FormSubmission::query()->withoutTenantScope()->count())->toBe(3);
});

it('re-prunes excluded fields and honors storePayload: false in SubmissionStore::markCompleted() with payload and form', function (): void {
    $store = app(SubmissionStore::class);
    $storeForm = new E01StoreTestForm;
    $noPayloadForm = new E01NoPayloadTestForm;

    $submission = $store->record(
        form: $storeForm,
        values: ['title' => 'Initial Title'],
        processingStatus: 'processing',
        dispatchEvent: false,
    );

    $completed = $store->markCompleted(
        submission: $submission,
        dispatchEvent: false,
        payload: [
            'title' => 'Updated Title',
            'password' => 'leak-me-password',
            'transient_code' => 'leak-me-transient',
            'internal_secret' => 'leak-me-secret',
        ],
        form: $storeForm,
    );

    $freshCompleted = $completed->fresh();
    expect($freshCompleted)->not->toBeNull();
    assert($freshCompleted instanceof FormSubmission);
    expect($freshCompleted->processing_status)->toBe('completed')
        ->and($freshCompleted->payload)->toBe(['title' => 'Updated Title']);

    $noPayloadSubmission = $store->record(
        form: $noPayloadForm,
        values: ['title' => 'Metadata Only'],
        processingStatus: 'processing',
        dispatchEvent: false,
    );
    expect($noPayloadSubmission->payload)->toBeNull();

    $completedNoPayload = $store->markCompleted(
        submission: $noPayloadSubmission,
        dispatchEvent: false,
        payload: [
            'title' => 'Must Not Persist',
            'internal_secret' => 'must-not-persist',
        ],
        form: $noPayloadForm,
    );
    expect($completedNoPayload->fresh()?->payload)->toBeNull();

    $submittedNoPayload = E01NoPayloadTestForm::test()
        ->fill([
            'title' => 'Submitted Without Payload',
            'password' => 'pw-secret',
            'transient_code' => 'transient-secret',
            'internal_secret' => 'excluded-secret',
        ])
        ->submit()
        ->assertSuccessful()
        ->assertSubmissionStored(static function (FormSubmission $row): void {
            expect($row->processing_status)->toBe('completed')
                ->and($row->payload)->toBeNull();
        });

    expect($submittedNoPayload->submission()->fresh()?->payload)->toBeNull();
});

it('dispatches SubmissionProcessingFailed without executing a DB UPDATE when markFailed() uses persist: false', function (): void {
    Event::fake([SubmissionProcessingFailed::class]);

    $store = app(SubmissionStore::class);
    $submission = $store->record(
        form: new E01StoreTestForm,
        values: ['title' => 'Abort Safe Row'],
        processingStatus: 'processing',
        dispatchEvent: false,
    );

    $queries = [];
    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $failed = $store->markFailed(
            submission: $submission,
            exception: new RuntimeException('simulated 25P02'),
            dispatchEvent: true,
            persist: false,
        );
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    $updateQueries = array_filter(
        $queries,
        static fn (array $entry): bool => str_starts_with(strtolower(ltrim($entry['query'])), 'update'),
    );

    expect($failed->processing_status)->toBe('failed')
        ->and($updateQueries)->toBe([])
        ->and($submission->fresh()?->processing_status)->toBe('processing');

    Event::assertDispatched(
        SubmissionProcessingFailed::class,
        static fn (SubmissionProcessingFailed $event): bool => $event->submission->id === $submission->id
            && $event->errorClass === RuntimeException::class,
    );
});

it('resolves custom reference generator FQCN via DI and matches mixed-case and lowercase references in findByReference()', function (): void {
    app()->instance(E01CustomReferencePrefix::class, new E01CustomReferencePrefix('MixRef'));
    config()->set('form-builder.submissions.reference.generator', E01CustomDiReferenceGenerator::class);
    $this->app->forgetScopedInstances();

    $form = new E01StoreTestForm;
    $mixedRow = app(SubmissionStore::class)->record(
        form: $form,
        values: ['title' => 'DI Mixed Ref'],
        processingStatus: 'completed',
        dispatchEvent: false,
    );

    expect($mixedRow->reference)->toBe('MixRef-AbCd-0001');

    $lowerRow = FormSubmission::factory()
        ->forForm('e01-store-test', E01StoreTestForm::class)
        ->create(['reference' => 'low-ref-0002']);

    $upperRow = FormSubmission::factory()
        ->forForm('e01-store-test', E01StoreTestForm::class)
        ->withReference('UPPER-REF-0003')
        ->create();

    $query = FormBuilder::submissions($form);
    expect($query->findByReference('MixRef-AbCd-0001')?->id)->toBe($mixedRow->id)
        ->and($query->findByReference('low-ref-0002')?->id)->toBe($lowerRow->id)
        ->and($query->findByReference('  upper-ref-0003  ')?->id)->toBe($upperRow->id);
});

it('prunes nested Repeater and BlockBuilder-in-Repeater secrets in SubmissionStore and wildcard canSee fields in FormSubmission::values()', function (): void {
    $admin = TestUser::query()->create(['name' => 'Nested Admin', 'email' => 'nested-admin@example.test', 'role' => 'admin']);
    $member = TestUser::query()->create(['name' => 'Nested Member', 'email' => 'nested-member@example.test', 'role' => 'user']);

    $submission = app(SubmissionStore::class)->record(
        form: new E01NestedTestForm,
        values: [
            'title' => 'Nested Proposal',
            'items' => [
                [
                    'label' => 'Row One',
                    'admin_note' => 'row-one-admin-only',
                    'item_password' => 'row-one-pw',
                    'item_transient' => 'row-one-transient',
                    'item_secret' => 'row-one-secret',
                    'sub_items' => [
                        ['detail' => 'sub-one-admin-only'],
                    ],
                    'blocks' => [
                        [
                            'type' => 'note',
                            'data' => [
                                'body' => 'public-note-one',
                                'restricted_body' => 'secret-note-one',
                                'block_password' => 'block-one-pw',
                                'block_secret' => 'block-one-secret',
                            ],
                        ],
                        [
                            'type' => 'internal',
                            'data' => [
                                'classified' => 'classified-one',
                            ],
                        ],
                    ],
                ],
                [
                    'label' => 'Row Two',
                    'admin_note' => 'row-two-admin-only',
                    'item_password' => 'row-two-pw',
                    'item_transient' => 'row-two-transient',
                    'item_secret' => 'row-two-secret',
                    'sub_items' => [
                        ['detail' => 'sub-two-admin-only'],
                    ],
                    'blocks' => [
                        [
                            'type' => 'note',
                            'data' => [
                                'body' => 'public-note-two',
                                'restricted_body' => 'secret-note-two',
                                'block_password' => 'block-two-pw',
                                'block_secret' => 'block-two-secret',
                            ],
                        ],
                    ],
                ],
            ],
        ],
        processingStatus: 'completed',
        dispatchEvent: false,
    );

    $storedPayload = $submission->fresh()?->payload;
    expect($storedPayload)->toBeArray();
    assert(is_array($storedPayload));

    foreach ([0, 1] as $index) {
        $storedRow = $storedPayload['items'][$index];
        expect($storedRow)->toHaveKey('label')
            ->and($storedRow)->not->toHaveKey('item_password')
            ->and($storedRow)->not->toHaveKey('item_transient')
            ->and($storedRow)->not->toHaveKey('item_secret');

        $storedNoteData = $storedRow['blocks'][0]['data'];
        expect($storedNoteData)->toHaveKey('body')
            ->and($storedNoteData)->not->toHaveKey('block_password')
            ->and($storedNoteData)->not->toHaveKey('block_secret');
    }

    $memberValues = $submission->values($member);
    expect($memberValues['items'][0])->toHaveKey('label', 'Row One')
        ->and($memberValues['items'][0])->not->toHaveKey('admin_note')
        ->and($memberValues['items'][0])->not->toHaveKey('sub_items')
        ->and($memberValues['items'][0]['blocks'])->toHaveCount(1)
        ->and($memberValues['items'][0]['blocks'][0]['type'])->toBe('note')
        ->and($memberValues['items'][0]['blocks'][0]['data'])->toBe(['body' => 'public-note-one'])
        ->and($memberValues['items'][1])->not->toHaveKey('admin_note')
        ->and($memberValues['items'][1])->not->toHaveKey('sub_items')
        ->and($memberValues['items'][1]['blocks'][0]['data'])->toBe(['body' => 'public-note-two']);

    $adminValues = $submission->values($admin);
    expect($adminValues['items'][0]['admin_note'])->toBe('row-one-admin-only')
        ->and($adminValues['items'][0]['sub_items'])->toBe([['detail' => 'sub-one-admin-only']])
        ->and($adminValues['items'][0]['blocks'])->toHaveCount(2)
        ->and($adminValues['items'][0]['blocks'][0]['data']['restricted_body'])->toBe('secret-note-one')
        ->and($adminValues['items'][0]['blocks'][1]['data']['classified'])->toBe('classified-one');
});

it('fails closed and returns an empty array from FormSubmission::values() when form_class is null and form_key is unregistered', function (): void {
    $admin = TestUser::query()->create(['name' => 'Fallback Admin', 'email' => 'fallback-admin@example.test', 'role' => 'admin']);
    $submission = FormSubmission::factory()
        ->forForm('unregistered-missing-form-xyz')
        ->withPayload(['secret' => 'must-not-leak'])
        ->create(['form_class' => null]);

    expect($submission->payload)->toBe(['secret' => 'must-not-leak'])
        ->and($submission->values())->toBe([])
        ->and($submission->values($admin))->toBe([]);
});
