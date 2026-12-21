<?php

declare(strict_types=1);

use Eidos\Forms\Contracts\PdfDriverContract;
use Eidos\Forms\Drivers\Pdf\PdfOptions;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Persistence\EloquentPersister;
use Eidos\Forms\Security\FormLogRedactionTap;
use Eidos\Forms\Security\InertiaHistoryEncryptor;
use Eidos\Forms\Security\RedactingLogProcessor;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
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
