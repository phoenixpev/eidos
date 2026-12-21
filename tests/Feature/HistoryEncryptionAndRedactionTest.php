<?php

declare(strict_types=1);

use Eidos\Forms\Contracts\PdfDriverContract;
use Eidos\Forms\Drivers\Pdf\PdfOptions;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TagInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Persistence\EloquentPersister;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Security\FormLogRedactionTap;
use Eidos\Forms\Security\InertiaHistoryEncryptor;
use Eidos\Forms\Security\RedactingLogProcessor;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;

final class HistoryTestUncastProject extends Model
{
    protected $table = 'projects';

    protected $guarded = [];
}

final class HistoryTestJsonColumnProject extends Model
{
    protected $table = 'projects';

    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'internal_code' => 'array',
    ];
}

final class HistoryTestNativeEncryptedProject extends Model
{
    protected $table = 'projects';

    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'internal_code' => 'encrypted',
        'conditional_code' => 'encrypted:array',
        'title' => AsEncryptedArrayObject::class,
    ];
}

final class HistoryTestSensitiveForm extends AbstractForm
{
    public function id(): string
    {
        return 'history-test-sensitive';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/history-test-sensitive', 'POST')
            ->pdfExport(enabled: true, driver: 'history_fake_pdf');
    }

    public function schema(): array
    {
        return [
            TextInput::make('name')->label('Name'),
            TextInput::make('ssn')->label('SSN')->sensitive(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class HistoryTestHiddenSensitiveForm extends AbstractForm
{
    public function id(): string
    {
        return 'history-test-hidden-sensitive';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/history-test-hidden-sensitive', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('name')->label('Name'),
            TextInput::make('hidden_ssn')->label('Hidden SSN')->sensitive()->canSee(false),
            Section::make('Restricted')->canSee(false)->schema([
                TextInput::make('secret_note')->label('Secret')->encrypted(),
                PasswordInput::make('hidden_pw')->label('Hidden Password'),
            ]),
            BlockBuilder::make('blocks')->blocks([
                Block::make('secret_block', 'Secret Block')->canSee(false)->schema([
                    TextInput::make('block_secret')->label('Block Secret')->redacted(),
                ]),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class HistoryTestPlainForm extends AbstractForm
{
    public function id(): string
    {
        return 'history-test-plain';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/history-test-plain', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title'),
            TextInput::make('description')->label('Description'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function historyTestRequest(string $uri, string $method = 'GET', ?TestUser $user = null, array $headers = []): Request
{
    $request = Request::create($uri, $method);
    $session = new Store('test', new ArraySessionHandler(120), 'sess_hist_test');
    $session->start();
    $request->setLaravelSession($session);

    if ($user !== null) {
        $request->setUserResolver(static fn (): TestUser => $user);
    }

    foreach ($headers as $name => $value) {
        $request->headers->set($name, $value);
    }

    return $request;
}

it('triggers Inertia::encryptHistory() on Inertia web requests when a visible sensitive, encrypted, redacted, or password node exists', function (string $kind): void {
    Inertia::spy();

    $encryptor = new InertiaHistoryEncryptor($this->app);
    $node = match ($kind) {
        'sensitive' => TextInput::make('s')->sensitive(),
        'encrypted' => TextInput::make('e')->encrypted(),
        'redacted' => TextInput::make('r')->redacted(),
        'password' => PasswordInput::make('p'),
        'nested' => Section::make('Wrap')->schema([TextInput::make('nested_s')->sensitive()]),
        'pivot' => Repeater::make('members')->pivotSchema([TextInput::make('pivot_secret')->sensitive()]),
        default => throw new InvalidArgumentException("Unknown kind [{$kind}]."),
    };

    $req = historyTestRequest('/account/security', 'GET', headers: ['X-Inertia' => 'true']);
    expect($encryptor->encryptForNodes([$node], $req))->toBeTrue();

    Inertia::shouldHaveReceived('encryptHistory')->once();
})->with([
    'sensitive field' => ['sensitive'],
    'encrypted field' => ['encrypted'],
    'redacted field' => ['redacted'],
    'password field' => ['password'],
    'nested sensitive field' => ['nested'],
    'repeater pivot sensitive field' => ['pivot'],
]);

it('does not trigger Inertia::encryptHistory() for canSee(false) nodes, non-sensitive forms, JSON API requests, toPdf(), or package JSON endpoints', function (): void {
    Inertia::spy();

    FormBuilder::registerPdfDriver('history_fake_pdf', static fn (): PdfDriverContract => new class implements PdfDriverContract
    {
        public function render(string $html, PdfOptions $options): string
        {
            return '%PDF-1.4 fake';
        }
    });
    FormBuilder::register(HistoryTestSensitiveForm::class);

    $user = TestUser::query()->create(['name' => 'Hist User', 'email' => 'hist@test.local']);
    $inertiaReq = historyTestRequest('/account', 'GET', $user, ['X-Inertia' => 'true']);

    // Hidden sensitive/encrypted/redacted/password nodes do not trigger history encryption.
    HistoryTestHiddenSensitiveForm::make()->toInertiaProps($inertiaReq);

    // Non-sensitive form does not trigger history encryption.
    HistoryTestPlainForm::make()->toInertiaProps($inertiaReq);

    // JSON API request without X-Inertia does not trigger history encryption.
    $jsonReq = historyTestRequest('/security-json', 'GET', $user, ['Accept' => 'application/json']);
    $jsonRoute = (new RoutingRoute('GET', 'security-json', static fn (): string => 'ok'))->name('security.json');
    $jsonRoute->bind($jsonReq);
    $jsonReq->setRouteResolver(static fn (): RoutingRoute => $jsonRoute);
    HistoryTestSensitiveForm::make()->toInertiaProps($jsonReq);

    // Explicit X-Inertia: false with Accept: application/json is not eligible.
    $nonInertiaReq = historyTestRequest('/security-json', 'GET', $user, [
        'Accept' => 'application/json',
        'X-Inertia' => 'false',
    ]);
    HistoryTestSensitiveForm::make()->toInertiaProps($nonInertiaReq);

    // toPdf() passes encryptHistory: false even on an Inertia request with sensitive nodes.
    expect(HistoryTestSensitiveForm::make()->toPdf(['name' => 'Ada', 'ssn' => '123-45-6789'], request: $inertiaReq))
        ->toBe('%PDF-1.4 fake');

    // Real GET /_form-builder/{formKey}/schema with X-Inertia: true is excluded.
    $schemaToken = FormBuilder::schemaToken(HistoryTestSensitiveForm::class, null, $inertiaReq);
    $this->actingAs($user)
        ->withHeaders([
            'X-Inertia' => 'true',
            'X-Form-Context-Token' => $schemaToken,
        ])
        ->getJson('/_form-builder/history-test-sensitive/schema')
        ->assertOk();

    // Named package JSON endpoints are excluded even with X-Inertia: true on arbitrary paths.
    $encryptor = new InertiaHistoryEncryptor($this->app);
    $sensitiveNodes = [TextInput::make('ssn')->sensitive()];
    foreach ([
        ['form-builder.schema', 'GET', 'custom/schema'],
        ['form-builder.telemetry', 'POST', 'custom/telemetry'],
        ['form-builder.validate', 'POST', 'custom/validate'],
        ['form-builder.options', 'POST', 'custom/options'],
    ] as [$routeName, $method, $path]) {
        $req = historyTestRequest('/'.$path, $method, $user, ['X-Inertia' => 'true']);
        $route = (new RoutingRoute($method, $path, static fn (): string => 'ok'))->name($routeName);
        $route->bind($req);
        $req->setRouteResolver(static fn (): RoutingRoute => $route);
        expect($encryptor->encryptForNodes($sensitiveNodes, $req))->toBeFalse();
    }

    // Config flag auto_encrypt_inertia_history = false disables encryption.
    config()->set('form-builder.security.auto_encrypt_inertia_history', false);
    expect($encryptor->encryptForNodes($sensitiveNodes, $inertiaReq))->toBeFalse();

    Inertia::shouldNotHaveReceived('encryptHistory');
});

it('triggers Inertia::encryptHistory() on a routed Inertia web request for a sensitive form', function (): void {
    Inertia::spy();

    Route::get('/__test-inertia-sensitive-page', static function (Request $request): array {
        return HistoryTestSensitiveForm::make()->toInertiaProps($request);
    })->middleware('web');

    $this->withHeader('X-Inertia', 'true')
        ->get('/__test-inertia-sensitive-page')
        ->assertOk();

    Inertia::shouldHaveReceived('encryptHistory')->once();
});

it('redacts default sensitive keys, dynamic dot-paths/wildcards, nested stdClass/arrays, circular references, and respects max depth', function (): void {
    $processor = new RedactingLogProcessor(maxDepth: 4);
    $processor->registerPaths(['profile.ssn', 'items.*.secret_code', '*']);

    // Circular array reference.
    $circularArray = ['label' => 'safe-arr', 'password' => 'arr-secret'];
    $circularArray['self'] = &$circularArray;

    // Circular stdClass reference.
    $circularObj = new stdClass;
    $circularObj->label = 'safe-obj';
    $circularObj->api_key = 'obj-secret';
    $circularObj->self = $circularObj;

    // Nested stdClass inside array.
    $nestedObj = new stdClass;
    $nestedObj->ssn = '123-45-6789';
    $nestedObj->displayName = 'Ada';

    // Deep structure beyond maxDepth=4.
    $deep = ['l1' => ['l2' => ['l3' => ['l4' => ['leaf' => 'too-deep']]]]];

    $arrayRecord = [
        'message' => 'form log',
        'context' => [
            'PASSWORD' => 'pw1',
            'password_confirmation' => 'pw2',
            'password-confirmation' => 'pw3',
            'X-Form-Context-Token' => 'tok-1',
            'cf-turnstile-response' => 'cf-tok',
            'h-captcha-response' => 'hc-tok',
            'g-recaptcha-response' => 'rc-tok',
            '_fb_hp_token' => 'hp-tok',
            'Authorization' => 'Bearer abc',
            'Set-Cookie' => 'session=raw',
            'profile' => $nestedObj,
            'items' => [
                ['name' => 'first', 'secret_code' => 'sc-1'],
                ['name' => 'second', 'secret_code' => 'sc-2'],
            ],
            'circular_array' => $circularArray,
            'circular_obj' => $circularObj,
            'deep' => $deep,
            'safe_note' => 'visible',
        ],
        'extra' => [
            'secret-key' => 'sk-extra',
            'trace_id' => 'tr-1',
        ],
    ];

    $redacted = $processor($arrayRecord);

    // Default case-insensitive & separator-normalized keys.
    expect($redacted['context']['PASSWORD'])->toBe('[REDACTED]');
    expect($redacted['context']['password_confirmation'])->toBe('[REDACTED]');
    expect($redacted['context']['password-confirmation'])->toBe('[REDACTED]');
    expect($redacted['context']['X-Form-Context-Token'])->toBe('[REDACTED]');
    expect($redacted['context']['cf-turnstile-response'])->toBe('[REDACTED]');
    expect($redacted['context']['h-captcha-response'])->toBe('[REDACTED]');
    expect($redacted['context']['g-recaptcha-response'])->toBe('[REDACTED]');
    expect($redacted['context']['_fb_hp_token'])->toBe('[REDACTED]');
    expect($redacted['context']['Authorization'])->toBe('[REDACTED]');
    expect($redacted['context']['Set-Cookie'])->toBe('[REDACTED]');
    expect($redacted['extra']['secret-key'])->toBe('[REDACTED]');
    expect($redacted['extra']['trace_id'])->toBe('tr-1');

    // Registered dot-path on stdClass and wildcard on array; safe siblings untouched (lone '*' ignored).
    expect($redacted['context']['safe_note'])->toBe('visible');
    expect($redacted['context']['profile'])->toBeInstanceOf(stdClass::class);
    expect($redacted['context']['profile']->ssn)->toBe('[REDACTED]');
    expect($redacted['context']['profile']->displayName)->toBe('Ada');
    expect($redacted['context']['items'][0]['name'])->toBe('first');
    expect($redacted['context']['items'][0]['secret_code'])->toBe('[REDACTED]');
    expect($redacted['context']['items'][1]['secret_code'])->toBe('[REDACTED]');

    // Circular references terminate cleanly with [CIRCULAR].
    expect($redacted['context']['circular_array']['label'])->toBe('safe-arr');
    expect($redacted['context']['circular_array']['password'])->toBe('[REDACTED]');
    expect($redacted['context']['circular_array']['self']['self'])->toBe('[CIRCULAR]');
    expect($redacted['context']['circular_obj']->label)->toBe('safe-obj');
    expect($redacted['context']['circular_obj']->api_key)->toBe('[REDACTED]');
    expect($redacted['context']['circular_obj']->self)->toBe('[CIRCULAR]');

    // Max depth enforced.
    expect($redacted['context']['deep']['l1']['l2']['l3'])->toBe('[REDACTED]');

    // Monolog 3 LogRecord support.
    $logRecord = new LogRecord(
        datetime: new DateTimeImmutable('2026-12-21T12:00:00Z'),
        channel: 'testing',
        level: Level::Warning,
        message: 'Check redaction',
        context: ['profile' => ['ssn' => '999-00-1111'], 'safe' => 'keep'],
        extra: ['api-key' => 'ak-live', 'request_id' => 'req-42'],
    );
    $processedRecord = $processor($logRecord);
    expect($processedRecord)->toBeInstanceOf(LogRecord::class);
    expect($processedRecord->message)->toBe('Check redaction');
    expect($processedRecord->context)->toBe([
        'profile' => ['ssn' => '[REDACTED]'],
        'safe' => 'keep',
    ]);
    expect($processedRecord->extra)->toBe([
        'api-key' => '[REDACTED]',
        'request_id' => 'req-42',
    ]);

    // reset() clears dynamic paths for Octane safety.
    $processor->reset();
    $afterReset = $processor(['profile' => ['ssn' => '111-22-3333']]);
    expect($afterReset['profile']['ssn'])->toBe('111-22-3333');
});

it('attaches RedactingLogProcessor idempotently via FormLogRedactionTap and honors redact_logs config', function (): void {
    $processor = new RedactingLogProcessor;
    $tap = new FormLogRedactionTap($processor);

    $logger = new Logger('forms-test');
    $tap($logger);
    $tap($logger);
    expect($logger->getProcessors())->toHaveCount(1);

    // Works through a Laravel-style logger wrapper exposing getLogger().
    $innerLogger = new Logger('forms-wrapped');
    $wrapper = new class($innerLogger)
    {
        public function __construct(private readonly Logger $inner) {}

        public function getLogger(): Logger
        {
            return $this->inner;
        }
    };
    $tap($wrapper);
    $tap($wrapper);
    expect($innerLogger->getProcessors())->toHaveCount(1);

    // Disabled config skips attachment.
    config()->set('form-builder.security.redact_logs', false);
    $disabledLogger = new Logger('forms-disabled');
    $tap($disabledLogger);
    expect($disabledLogger->getProcessors())->toHaveCount(0);
});

it('applies explicit EloquentPersister encryption policy and prevents double-encryption on native encrypted casts', function (): void {
    $persister = new EloquentPersister;

    // 1. Default encrypted() leaves uncast attribute plaintext (for host casts).
    config()->set('form-builder.security.encrypt_eloquent_attributes', false);
    $defaultRecord = new HistoryTestUncastProject;
    $persister->persist(
        $defaultRecord,
        ['title' => 'Plain Title', 'internal_code' => 'PLAIN-CODE-1'],
        [
            TextInput::make('title'),
            TextInput::make('internal_code')->encrypted(),
        ],
    );
    expect(DB::table('projects')->where('id', $defaultRecord->id)->value('internal_code'))->toBe('PLAIN-CODE-1');

    // 2. Opt-in encrypted(encryptOnModel: true) encrypts uncast column via Crypt::encryptString().
    $optInRecord = new HistoryTestUncastProject;
    $persister->persist(
        $optInRecord,
        ['title' => 'Regular Title', 'internal_code' => 'OPT-IN-SECRET'],
        [
            TextInput::make('title'),
            TextInput::make('internal_code')->encrypted(encryptOnModel: true),
        ],
    );
    $rawOptIn = (string) DB::table('projects')->where('id', $optInRecord->id)->value('internal_code');
    expect($rawOptIn)->not->toBe('OPT-IN-SECRET');
    expect(Crypt::decryptString($rawOptIn))->toBe('OPT-IN-SECRET');
    expect(DB::table('projects')->where('id', $optInRecord->id)->value('title'))->toBe('Regular Title');

    // 3. Global security.encrypt_eloquent_attributes = true encrypts uncast encrypted() fields.
    config()->set('form-builder.security.encrypt_eloquent_attributes', true);
    $globalRecord = new HistoryTestUncastProject;
    $persister->persist(
        $globalRecord,
        ['title' => 'Global Title', 'internal_code' => 'GLOBAL-SECRET'],
        [
            TextInput::make('title'),
            TextInput::make('internal_code')->encrypted(),
        ],
    );
    $rawGlobal = (string) DB::table('projects')->where('id', $globalRecord->id)->value('internal_code');
    expect($rawGlobal)->not->toBe('GLOBAL-SECRET');
    expect(Crypt::decryptString($rawGlobal))->toBe('GLOBAL-SECRET');
    expect(DB::table('projects')->where('id', $globalRecord->id)->value('title'))->toBe('Global Title');

    // 4. Native Laravel encrypted, encrypted:array, and AsEncrypted* casts are NEVER double-encrypted.
    $nativeRecord = new HistoryTestNativeEncryptedProject;
    $persister->persist(
        $nativeRecord,
        [
            'title' => ['k' => 'v'],
            'internal_code' => 'NATIVE-STR-SECRET',
            'conditional_code' => ['code' => 'NATIVE-ARR-SECRET'],
        ],
        [
            TextInput::make('title')->encrypted(encryptOnModel: true),
            TextInput::make('internal_code')->encrypted(encryptOnModel: true),
            TextInput::make('conditional_code')->encrypted(encryptOnModel: true),
        ],
    );

    $freshNative = HistoryTestNativeEncryptedProject::query()->findOrFail($nativeRecord->id);
    expect($freshNative->internal_code)->toBe('NATIVE-STR-SECRET');
    expect($freshNative->conditional_code)->toBe(['code' => 'NATIVE-ARR-SECRET']);
    expect($freshNative->title->getArrayCopy())->toBe(['k' => 'v']);

    $rawNativeStr = (string) DB::table('projects')->where('id', $nativeRecord->id)->value('internal_code');
    $rawNativeArr = (string) DB::table('projects')->where('id', $nativeRecord->id)->value('conditional_code');
    $rawNativeObj = (string) DB::table('projects')->where('id', $nativeRecord->id)->value('title');
    expect(Crypt::decryptString($rawNativeStr))->toBe('NATIVE-STR-SECRET');
    expect(json_decode(Crypt::decryptString($rawNativeArr), true, 512, JSON_THROW_ON_ERROR))->toBe(['code' => 'NATIVE-ARR-SECRET']);
    expect(json_decode(Crypt::decryptString($rawNativeObj), true, 512, JSON_THROW_ON_ERROR))->toBe(['k' => 'v']);

    // Already-wrapped FieldEncryption payload is skipped without double-wrapping.
    $wrapped = FieldEncryption::encryptValue('prewrapped');
    $prewrappedRecord = new HistoryTestJsonColumnProject;
    $persister->persist(
        $prewrappedRecord,
        ['title' => 'Prewrapped', 'internal_code' => $wrapped],
        [
            TextInput::make('title'),
            TextInput::make('internal_code')->encrypted(encryptOnModel: true),
        ],
    );
    $rawPrewrapped = (string) DB::table('projects')->where('id', $prewrappedRecord->id)->value('internal_code');
    expect(json_decode($rawPrewrapped, true, 512, JSON_THROW_ON_ERROR))->toBe($wrapped);
});

it('encrypts prefixed Group, JSON Repeater, BlockBuilder, and BelongsToMany pivot fields, decrypts on edit-mode hydration, handles legacy plaintext, and does not double-encrypt on re-save', function (): void {
    config()->set('form-builder.security.encrypt_eloquent_attributes', false);
    $persister = new EloquentPersister;
    $serializer = app(SchemaSerializer::class);

    // 1. Prefixed Group JSON column round-trip.
    $groupRecord = new HistoryTestJsonColumnProject;
    $groupForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'enc-group-form';
        }

        public function schema(): array
        {
            return [
                TextInput::make('title'),
                Group::make('internal_group')->prefix('internal_code')->schema([
                    TextInput::make('api_key')->encrypted(encryptOnModel: true),
                    TextInput::make('label'),
                ]),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };
    $persister->persist($groupRecord, ['title' => 'Group', 'internal_code' => ['api_key' => 'GRP-SECRET', 'label' => 'Primary']], $groupForm->schema());
    $rawGroup = json_decode((string) DB::table('projects')->where('id', $groupRecord->id)->value('internal_code'), true, 512, JSON_THROW_ON_ERROR);
    expect($rawGroup['api_key'])->not->toBe('GRP-SECRET');
    expect(Crypt::decryptString($rawGroup['api_key']))->toBe('GRP-SECRET');
    expect($rawGroup['label'])->toBe('Primary');

    $hydratedGroup = $serializer->hydrateRecordState($groupForm, $groupRecord->fresh());
    expect($hydratedGroup['internal_code'])->toBe(['api_key' => 'GRP-SECRET', 'label' => 'Primary']);

    // Re-save decrypted plaintext and verify single encryption (not double-encrypted).
    $persister->persist($groupRecord->fresh(), ['title' => 'Group', 'internal_code' => $hydratedGroup['internal_code']], $groupForm->schema());
    $resavedGroup = json_decode((string) DB::table('projects')->where('id', $groupRecord->id)->value('internal_code'), true, 512, JSON_THROW_ON_ERROR);
    expect(Crypt::decryptString($resavedGroup['api_key']))->toBe('GRP-SECRET');

    // 2. JSON Repeater round-trip.
    $repRecord = new HistoryTestJsonColumnProject;
    $repForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'enc-repeater-form';
        }

        public function schema(): array
        {
            return [
                TextInput::make('title'),
                Repeater::make('internal_code')->schema([
                    TextInput::make('name'),
                    TextInput::make('secret')->encrypted(encryptOnModel: true),
                ]),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };
    $persister->persist($repRecord, ['title' => 'Rep', 'internal_code' => [['name' => 'R1', 'secret' => 'REP-SECRET']]], $repForm->schema());
    $rawRep = json_decode((string) DB::table('projects')->where('id', $repRecord->id)->value('internal_code'), true, 512, JSON_THROW_ON_ERROR);
    expect(Crypt::decryptString($rawRep[0]['secret']))->toBe('REP-SECRET');
    expect($serializer->hydrateRecordState($repForm, $repRecord->fresh())['internal_code'])->toBe([
        ['name' => 'R1', 'secret' => 'REP-SECRET'],
    ]);

    // 3. BlockBuilder round-trip.
    $blockRecord = new HistoryTestJsonColumnProject;
    $blockForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'enc-block-form';
        }

        public function schema(): array
        {
            return [
                TextInput::make('title'),
                BlockBuilder::make('internal_code')->blocks([
                    Block::make('cred')->schema([
                        TextInput::make('token')->encrypted(encryptOnModel: true),
                    ]),
                ]),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };
    $persister->persist($blockRecord, ['title' => 'Blk', 'internal_code' => [['type' => 'cred', 'data' => ['token' => 'BLK-SECRET']]]], $blockForm->schema());
    $rawBlk = json_decode((string) DB::table('projects')->where('id', $blockRecord->id)->value('internal_code'), true, 512, JSON_THROW_ON_ERROR);
    expect(Crypt::decryptString($rawBlk[0]['data']['token']))->toBe('BLK-SECRET');
    expect($serializer->hydrateRecordState($blockForm, $blockRecord->fresh())['internal_code'])->toBe([
        ['type' => 'cred', 'data' => ['token' => 'BLK-SECRET']],
    ]);

    // 4. BelongsToMany pivot round-trip.
    $member = TestUser::query()->create(['name' => 'Pivot Member', 'email' => 'pivot-enc@test.local']);
    $project = Project::query()->create(['title' => 'Pivot Project', 'status' => 'active']);
    $pivotForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'enc-pivot-form';
        }

        public function schema(): array
        {
            return [
                TextInput::make('title'),
                Repeater::make('members')->relationship('members')->pivotSchema([
                    TextInput::make('role')->encrypted(encryptOnModel: true),
                ]),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };
    $persister->persist($project, ['title' => 'Pivot Project', 'members' => [['id' => $member->id, 'role' => 'PIVOT-SECRET']]], $pivotForm->schema());
    $rawPivotRole = (string) DB::table('project_members')->where('project_id', $project->id)->where('test_user_id', $member->id)->value('role');
    expect($rawPivotRole)->not->toBe('PIVOT-SECRET');
    expect(Crypt::decryptString($rawPivotRole))->toBe('PIVOT-SECRET');
    $hydratedPivot = $serializer->hydrateRecordState($pivotForm, $project->fresh());
    expect($hydratedPivot['members'][0]['role'])->toBe('PIVOT-SECRET');

    // Re-save decrypted pivot role -> single encryption only.
    $persister->persist($project->fresh(), ['title' => 'Pivot Project', 'members' => [['id' => $member->id, 'role' => 'PIVOT-SECRET']]], $pivotForm->schema());
    $resavedPivotRole = (string) DB::table('project_members')->where('project_id', $project->id)->where('test_user_id', $member->id)->value('role');
    expect(Crypt::decryptString($resavedPivotRole))->toBe('PIVOT-SECRET');

    // 5. Legacy plaintext value on encryptOnModel column survives hydration gracefully.
    $legacyRecord = HistoryTestUncastProject::query()->create(['title' => 'Legacy', 'internal_code' => 'LEGACY-PLAIN-TEXT']);
    $topForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'enc-top-form';
        }

        public function schema(): array
        {
            return [TextInput::make('internal_code')->encrypted(encryptOnModel: true)];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };
    expect($serializer->hydrateRecordState($topForm, $legacyRecord)['internal_code'])->toBe('LEGACY-PLAIN-TEXT');

    // 6. Native Laravel encrypted cast is NOT double-decrypted.
    $nativeRecord = HistoryTestNativeEncryptedProject::query()->create([
        'title' => ['a' => 1],
        'internal_code' => Crypt::encryptString('inner-payload-as-plaintext'),
    ]);
    $hydratedNative = $serializer->hydrateRecordState($topForm, $nativeRecord->fresh());
    expect($hydratedNative['internal_code'])->toBe(Crypt::decryptString((string) DB::table('projects')->where('id', $nativeRecord->id)->value('internal_code')));
});

it('keeps FormLogRedactionTap working across forgetScopedInstances() and redacts Arrayable, ArrayObject, and dotted keys', function (): void {
    $tap = $this->app->make(FormLogRedactionTap::class);
    $logger = new Logger('octane-redaction-test');
    $tap($logger);

    $this->app->make(RedactingLogProcessor::class)->registerPaths(['profile.ssn']);
    $processor = $logger->getProcessors()[0];
    $arrayable = new class implements Arrayable
    {
        /** @return array<string, mixed> */
        public function toArray(): array
        {
            return ['ssn' => '111-11-1111', 'display' => 'Safe'];
        }
    };

    $beforeForget = $processor([
        'context' => [
            'profile' => $arrayable,
            'bag' => new ArrayObject(['password' => 'secret-obj', 'keep' => 'yes']),
            'profile.ssn' => 'dotted-secret',
        ],
    ]);
    expect($beforeForget['context']['profile'])->toBe(['ssn' => '[REDACTED]', 'display' => 'Safe']);
    expect($beforeForget['context']['bag'])->toBe(['password' => '[REDACTED]', 'keep' => 'yes']);
    expect($beforeForget['context']['profile.ssn'])->toBe('[REDACTED]');

    // Simulate Octane request boundary: stale registered path must disappear on the fresh scoped processor.
    $this->app->forgetScopedInstances();
    $afterForget = $processor([
        'context' => [
            'profile' => ['ssn' => 'fresh-request-visible'],
            'password' => 'still-default-redacted',
        ],
    ]);
    expect($afterForget['context']['profile']['ssn'])->toBe('fresh-request-visible');
    expect($afterForget['context']['password'])->toBe('[REDACTED]');
});

it('round-trips non-string TagInput array and scalar values with encryptOnModel back to exact PHP types on edit hydration', function (): void {
    config()->set('form-builder.security.encrypt_eloquent_attributes', false);
    $persister = new EloquentPersister;
    $serializer = app(SchemaSerializer::class);

    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'enc-non-string-form';
        }

        public function schema(): array
        {
            return [
                TextInput::make('title'),
                TagInput::make('internal_code')->encrypted(encryptOnModel: true),
                Group::make('meta')->prefix('conditional_code')->schema([
                    TagInput::make('tags')->encrypted(encryptOnModel: true),
                    TextInput::make('count')->encrypted(encryptOnModel: true),
                    TextInput::make('flag')->encrypted(encryptOnModel: true),
                ]),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $record = new class extends Model
    {
        protected $table = 'projects';

        protected $guarded = [];

        /** @var array<string, string> */
        protected $casts = [
            'conditional_code' => 'array',
        ];
    };
    $persister->persist(
        $record,
        [
            'title' => 'Tagged',
            'internal_code' => ['alpha', 'beta'],
            'conditional_code' => [
                'tags' => ['x', 'y'],
                'count' => 42,
                'flag' => true,
            ],
        ],
        $form->schema(),
    );

    $rawColumn = (string) DB::table('projects')->where('id', $record->id)->value('internal_code');
    expect($rawColumn)->not->toContain('alpha');
    expect(Crypt::decryptString($rawColumn))->toBe(EloquentPersister::JSON_ENCRYPTION_PREFIX.'["alpha","beta"]');

    $hydrated = $serializer->hydrateRecordState($form, $record->fresh());
    expect($hydrated['internal_code'])->toBe(['alpha', 'beta']);
    expect($hydrated['conditional_code']['tags'])->toBe(['x', 'y']);
    expect($hydrated['conditional_code']['count'])->toBe(42);
    expect($hydrated['conditional_code']['flag'])->toBeTrue();
});

it('binds FormLogRedactionTap without capturing the registration container so Octane resolves dynamically', function (): void {
    $tap = $this->app->make(FormLogRedactionTap::class);
    $logger = new Logger('octane-dynamic-tap');
    $tap($logger);

    $processor = $logger->getProcessors()[0];
    $ref = new ReflectionObject($processor);
    $containerProp = $ref->getProperty('container');
    expect($containerProp->getValue($processor))->toBeNull();
});

it('redacts X-Form-Guest-Token, guestToken, and handoffToken keys in RedactingLogProcessor', function (): void {
    $processor = new RedactingLogProcessor;
    $record = $processor([
        'context' => [
            'X-Form-Guest-Token' => 'secret-guest-header',
            'guestToken' => 'secret-guest-token',
            'guest_token' => 'secret-guest-snake',
            'handoffToken' => 'secret-handoff-token',
            'handoff_token' => 'secret-handoff-snake',
            'safe' => 'visible',
        ],
    ]);

    expect($record['context'])->toBe([
        'X-Form-Guest-Token' => '[REDACTED]',
        'guestToken' => '[REDACTED]',
        'guest_token' => '[REDACTED]',
        'handoffToken' => '[REDACTED]',
        'handoff_token' => '[REDACTED]',
        'safe' => 'visible',
    ]);
});
