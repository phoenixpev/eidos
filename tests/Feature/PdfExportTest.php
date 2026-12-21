<?php

declare(strict_types=1);

use Eidos\Forms\Contracts\PdfDriverContract;
use Eidos\Forms\Drivers\Pdf\BrowsershotPdfDriver;
use Eidos\Forms\Drivers\Pdf\DompdfPdfDriver;
use Eidos\Forms\Drivers\Pdf\GotenbergPdfDriver;
use Eidos\Forms\Drivers\Pdf\NullPdfDriver;
use Eidos\Forms\Drivers\Pdf\PdfManager;
use Eidos\Forms\Drivers\Pdf\PdfOptions;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\PdfDriverNotConfiguredException;
use Eidos\Forms\Exceptions\WebhookSecurityException;
use Eidos\Forms\Export\FormHtmlRenderer;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Support\WebhookUrlGuard;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

final class PdfExportTestDompdfOptionsStub
{
    /** @var array<string, mixed> */
    public array $settings = [];

    public function set(string $key, mixed $value): void
    {
        $this->settings[$key] = $value;
    }
}

final class PdfExportTestDompdfStub
{
    public static ?PdfExportTestDompdfOptionsStub $lastOptions = null;

    public static ?string $capturedHtml = null;

    public static ?string $capturedPaper = null;

    public static ?string $capturedOrientation = null;

    public static string $nextOutput = '%PDF-1.4 dompdf-stub';

    public function __construct(PdfExportTestDompdfOptionsStub $options)
    {
        self::$lastOptions = $options;
    }

    public function setPaper(string $paper, string $orientation): void
    {
        self::$capturedPaper = $paper;
        self::$capturedOrientation = $orientation;
    }

    public function loadHtml(string $html, string $encoding = 'UTF-8'): void
    {
        self::$capturedHtml = $html;
    }

    public function render(): void {}

    public function output(): string
    {
        return self::$nextOutput;
    }
}

final class PdfExportTestBrowsershotStub
{
    /** @var list<array{method: string, args: list<mixed>}> */
    public static array $calls = [];

    public static string $nextOutput = '%PDF-1.4 browsershot-stub';

    public static function html(string $html): self
    {
        self::$calls = [['method' => 'html', 'args' => [$html]]];

        return new self;
    }

    /**
     * @param  list<mixed>  $arguments
     */
    public function __call(string $name, array $arguments): self
    {
        self::$calls[] = ['method' => $name, 'args' => $arguments];

        return $this;
    }

    public function pdf(): string
    {
        return self::$nextOutput;
    }
}

final class PdfExportTestEnabledForm extends AbstractForm
{
    public function id(): string
    {
        return 'pdf-export-enabled';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/pdf-export-enabled', 'POST')
            ->pdfExport(enabled: true, driver: 'fake_pdf', options: [
                'title' => 'Customer Summary',
                'filename' => 'customer/report:2026',
            ]);
    }

    public function schema(): array
    {
        return [
            Section::make('Profile')->schema([
                TextInput::make('name')->label('Full Name')->required(),
                TextInput::make('tax_id')->label('Tax ID')->redacted(),
                TextInput::make('ssn')->label('SSN')->encrypted(),
                TextInput::make('notes')->label('Internal Notes')->sensitive(),
                PasswordInput::make('account_password')->label('Password'),
                TextInput::make('hidden_admin_note')->label('Admin Note')->canSee(false),
            ]),
            Repeater::make('tokens')->schema([
                TextInput::make('label')->label('Label'),
                TextInput::make('api_key')->label('API Key')->redacted(),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class PdfExportTestDisabledForm extends AbstractForm
{
    public function id(): string
    {
        return 'pdf-export-disabled';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/pdf-export-disabled', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('name')->label('Name'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function pdfTestRequestFor(TestUser $user, string $sessionId = 'sess_pdf_test'): Request
{
    $request = Request::create('/pdf-form', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), $sessionId);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

it('escapes XSS payloads and redacts redacted, encrypted, sensitive, and PasswordInput values in FormHtmlRenderer', function (): void {
    $renderer = new FormHtmlRenderer;

    $nodes = [
        [
            'nodeType' => 'display',
            'component' => 'alert',
            'props' => [
                'title' => 'Alert "Title" <script>alert(1)</script>',
                'body' => '<img src=x onerror="evil(\'boom\')">',
            ],
        ],
        [
            'nodeType' => 'container',
            'component' => 'section',
            'label' => '<script>section()</script>',
            'description' => 'Desc with "quotes" & \'apostrophes\'',
            'children' => [
                [
                    'nodeType' => 'field',
                    'component' => 'text',
                    'name' => 'bio',
                    'path' => 'bio',
                    'label' => 'Bio <script>',
                    'props' => [],
                ],
                [
                    'nodeType' => 'field',
                    'component' => 'text',
                    'name' => 'redacted_val',
                    'path' => 'redacted_val',
                    'label' => 'Redacted',
                    'props' => ['redacted' => true],
                ],
                [
                    'nodeType' => 'field',
                    'component' => 'text',
                    'name' => 'encrypted_val',
                    'path' => 'encrypted_val',
                    'label' => 'Encrypted',
                    'props' => ['encrypted' => true],
                ],
                [
                    'nodeType' => 'field',
                    'component' => 'text',
                    'name' => 'sensitive_val',
                    'path' => 'sensitive_val',
                    'label' => 'Sensitive',
                    'props' => ['sensitive' => true],
                ],
                [
                    'nodeType' => 'field',
                    'component' => 'password',
                    'name' => 'pw',
                    'path' => 'pw',
                    'label' => 'Password',
                    'props' => [],
                ],
                [
                    'nodeType' => 'container',
                    'component' => 'repeater',
                    'name' => 'credentials',
                    'path' => 'credentials',
                    'label' => 'Credentials',
                    'children' => [
                        [
                            'nodeType' => 'field',
                            'component' => 'text',
                            'name' => 'service',
                            'path' => 'service',
                            'label' => 'Service',
                            'props' => [],
                        ],
                        [
                            'nodeType' => 'field',
                            'component' => 'text',
                            'name' => 'api_key',
                            'path' => 'api_key',
                            'label' => 'API Key',
                            'props' => [],
                        ],
                    ],
                ],
                [
                    'nodeType' => 'field',
                    'component' => 'text',
                    'name' => 'sig',
                    'path' => 'sig',
                    'label' => 'Signature',
                    'props' => [],
                ],
            ],
        ],
    ];

    $html = $renderer->render(
        nodes: $nodes,
        values: [
            'bio' => '<script>alert("xss")</script><img src=x onerror="steal(\'cookie\')">',
            'redacted_val' => 'SECRET_REDACTED_VALUE',
            'encrypted_val' => 'SECRET_ENCRYPTED_VALUE',
            'sensitive_val' => 'SECRET_SENSITIVE_VALUE',
            'pw' => 'SECRET_PASSWORD_VALUE',
            'credentials' => [
                ['service' => 'Stripe', 'api_key' => 'sk_live_secret_value'],
            ],
            'sig' => [
                'format' => 'png',
                'dataUrl' => 'data:image/png;base64,RAW_DATA_URL_SHOULD_NOT_DUMP',
                'signedAt' => '2026-12-21T12:00:00Z',
                'typedName' => 'Ada <script>',
            ],
        ],
        title: 'Report <script>"quoted"</script>',
        redactedPaths: ['credentials.*.api_key'],
        options: new PdfOptions(paper: 'letter', orientation: 'landscape', marginMm: 10),
    );

    // XSS payloads escaped properly.
    expect($html)->not->toContain('<script>');
    expect($html)->not->toContain('<img src=x onerror=');
    expect($html)->toContain('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;');
    expect($html)->toContain('onerror=&quot;evil(&#039;boom&#039;)&quot;');
    expect($html)->toContain('Report &lt;script&gt;&quot;quoted&quot;&lt;/script&gt;');
    expect($html)->toContain('size: letter landscape;');

    // Sensitive values masked and never leaked.
    expect($html)->not->toContain('SECRET_REDACTED_VALUE');
    expect($html)->not->toContain('SECRET_ENCRYPTED_VALUE');
    expect($html)->not->toContain('SECRET_SENSITIVE_VALUE');
    expect($html)->not->toContain('SECRET_PASSWORD_VALUE');
    expect($html)->not->toContain('sk_live_secret_value');
    expect($html)->not->toContain('RAW_DATA_URL_SHOULD_NOT_DUMP');
    expect($html)->toContain('Stripe');
    expect($html)->toContain('[REDACTED]');
    expect($html)->toContain('Signed on 2026-12-21T12:00:00Z (Ada &lt;script&gt;)');
});

it('throws PdfDriverNotConfiguredException from NullPdfDriver and default PdfManager', function (): void {
    expect(static fn () => (new NullPdfDriver)->render('<p>Hello</p>', new PdfOptions))
        ->toThrow(PdfDriverNotConfiguredException::class);

    $manager = $this->app->make(PdfManager::class);
    expect($manager->driver())->toBeInstanceOf(NullPdfDriver::class);
    expect(static fn () => PdfExportTestDisabledForm::make()->toPdf(['name' => 'Ada']))
        ->toThrow(PdfDriverNotConfiguredException::class);
});

it('throws PdfDriverNotConfiguredException when Dompdf and Browsershot packages are absent and supports dynamic class stubs', function (): void {
    // Missing optional packages fail cleanly.
    expect(static fn () => (new DompdfPdfDriver)->render('<p>Hi</p>', new PdfOptions))
        ->toThrow(PdfDriverNotConfiguredException::class);

    expect(static fn () => (new BrowsershotPdfDriver)->render('<p>Hi</p>', new PdfOptions))
        ->toThrow(PdfDriverNotConfiguredException::class);

    // Dompdf dynamic stub: remote disabled, PHP always disabled, maxPdfBytes enforced.
    PdfExportTestDompdfStub::$lastOptions = null;
    PdfExportTestDompdfStub::$capturedHtml = null;
    PdfExportTestDompdfStub::$nextOutput = '%PDF-1.4 dompdf-ok';

    $dompdfDriver = new DompdfPdfDriver(
        enableRemote: false,
        maxPdfBytes: 64,
        dompdfClass: PdfExportTestDompdfStub::class,
        optionsClass: PdfExportTestDompdfOptionsStub::class,
    );

    $dompdfBytes = $dompdfDriver->render('<p>Invoice</p>', new PdfOptions(paper: 'letter', orientation: 'landscape'));
    expect($dompdfBytes)->toBe('%PDF-1.4 dompdf-ok');
    expect(PdfExportTestDompdfStub::$lastOptions?->settings)->toBe([
        'isRemoteEnabled' => false,
        'isPhpEnabled' => false,
        'chroot' => [sys_get_temp_dir()],
        'allowedProtocols' => ['data://' => ['rules' => []]],
    ]);
    expect(PdfExportTestDompdfStub::$capturedPaper)->toBe('letter');
    expect(PdfExportTestDompdfStub::$capturedOrientation)->toBe('landscape');
    expect(PdfExportTestDompdfStub::$capturedHtml)->toBe('<p>Invoice</p>');

    // Non-%PDF- magic bytes are rejected by DompdfPdfDriver.
    PdfExportTestDompdfStub::$nextOutput = '<html>not a pdf</html>';
    expect(static fn () => $dompdfDriver->render('<p>Bad magic</p>', new PdfOptions))
        ->toThrow(FormBuilderException::class);

    PdfExportTestDompdfStub::$nextOutput = str_repeat('x', 100);
    expect(static fn () => $dompdfDriver->render('<p>Too big</p>', new PdfOptions))
        ->toThrow(FormBuilderException::class);

    // Browsershot dynamic stub: fluent options forwarded and maxPdfBytes enforced.
    PdfExportTestBrowsershotStub::$calls = [];
    PdfExportTestBrowsershotStub::$nextOutput = '%PDF-1.4 browsershot-ok';

    $browsershotDriver = new BrowsershotPdfDriver(
        nodeBinary: '/usr/bin/node',
        chromePath: '/usr/bin/chromium',
        noSandbox: true,
        timeoutSeconds: 15,
        maxPdfBytes: 64,
        browsershotClass: PdfExportTestBrowsershotStub::class,
    );

    $bsBytes = $browsershotDriver->render(
        '<p>Summary</p>',
        new PdfOptions(paper: 'a4', orientation: 'landscape', headerHtml: '<div>H</div>', footerHtml: '<div>F</div>'),
    );
    expect($bsBytes)->toBe('%PDF-1.4 browsershot-ok');

    $methods = array_column(PdfExportTestBrowsershotStub::$calls, 'method');
    expect($methods)->toContain('html', 'format', 'showBackground', 'landscape', 'setNodeBinary', 'setChromePath', 'noSandbox', 'timeout', 'showBrowserHeaderAndFooter', 'headerHtml', 'footerHtml');

    // Non-%PDF- magic bytes are rejected by BrowsershotPdfDriver.
    PdfExportTestBrowsershotStub::$nextOutput = 'not-a-pdf-bytes';
    expect(static fn () => $browsershotDriver->render('<p>Bad magic</p>', new PdfOptions))
        ->toThrow(FormBuilderException::class);

    PdfExportTestBrowsershotStub::$nextOutput = str_repeat('y', 100);
    expect(static fn () => $browsershotDriver->render('<p>Too big</p>', new PdfOptions))
        ->toThrow(FormBuilderException::class);
});

it('renders PDF bytes via GotenbergPdfDriver and enforces max_pdf_bytes cap', function (): void {
    Http::fake([
        'https://gotenberg.example.com/forms/chromium/convert/html' => Http::sequence()
            ->push('%PDF-1.4 gotenberg-bytes', 200, ['Content-Type' => 'application/pdf'])
            ->push(str_repeat('a', 64), 200, ['Content-Type' => 'application/pdf'])
            ->push('%PDF-1.4 small', 200, ['Content-Length' => '9999']),
    ]);

    $guard = new WebhookUrlGuard(static fn (): array => ['93.184.216.34']);
    $driver = new GotenbergPdfDriver(
        url: 'https://gotenberg.example.com',
        maxPdfBytes: 32,
        urlGuard: $guard,
    );

    $bytes = $driver->render('<p>Hello PDF</p>', new PdfOptions(paper: 'a4', orientation: 'portrait'));
    expect($bytes)->toBe('%PDF-1.4 gotenberg-bytes');

    Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === 'https://gotenberg.example.com/forms/chromium/convert/html');

    // Body exceeding max_pdf_bytes throws 413 FormBuilderException.
    $bodyTooLarge = null;
    try {
        $driver->render('<p>Huge</p>', new PdfOptions);
    } catch (FormBuilderException $exception) {
        $bodyTooLarge = $exception;
    }
    expect($bodyTooLarge)->toBeInstanceOf(FormBuilderException::class);
    expect($bodyTooLarge?->errorCode)->toBe('pdf_too_large');
    expect($bodyTooLarge?->statusCode)->toBe(413);

    // Content-Length exceeding max_pdf_bytes throws 413 FormBuilderException.
    $headerTooLarge = null;
    try {
        $driver->render('<p>Header Huge</p>', new PdfOptions);
    } catch (FormBuilderException $exception) {
        $headerTooLarge = $exception;
    }
    expect($headerTooLarge)->toBeInstanceOf(FormBuilderException::class);
    expect($headerTooLarge?->errorCode)->toBe('pdf_too_large');
    expect($headerTooLarge?->statusCode)->toBe(413);
});

it('rejects SSRF URLs and empty URL in GotenbergPdfDriver and sanitizes 3xx, 500, and connection failures', function (): void {
    Http::fake([
        'https://gotenberg-err.example.com/forms/chromium/convert/html' => Http::sequence()
            ->push('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/'])
            ->push('SELECT * FROM secrets_internal_stacktrace', 500)
            ->push('', 200),
        'https://gotenberg-conn.example.com/forms/chromium/convert/html' => static function (): never {
            throw new ConnectionException('internal connection details');
        },
    ]);

    // Empty / null URL throws PdfDriverNotConfiguredException.
    expect(static fn () => (new GotenbergPdfDriver(url: ''))->render('<p>x</p>', new PdfOptions))
        ->toThrow(PdfDriverNotConfiguredException::class);
    expect(static fn () => (new GotenbergPdfDriver(url: null))->render('<p>x</p>', new PdfOptions))
        ->toThrow(PdfDriverNotConfiguredException::class);

    // Default config rejects metadata IP and localhost immediately.
    $defaultDriverMeta = new GotenbergPdfDriver(url: 'http://169.254.169.254');
    expect(static fn () => $defaultDriverMeta->render('<p>x</p>', new PdfOptions))
        ->toThrow(WebhookSecurityException::class);

    $defaultDriverLocal = new GotenbergPdfDriver(url: 'http://localhost:3000');
    expect(static fn () => $defaultDriverLocal->render('<p>x</p>', new PdfOptions))
        ->toThrow(WebhookSecurityException::class);

    // Even with https, metadata IP and localhost remain blocked by default.
    expect(static fn () => (new GotenbergPdfDriver(url: 'https://169.254.169.254'))->render('<p>x</p>', new PdfOptions))
        ->toThrow(WebhookSecurityException::class);
    expect(static fn () => (new GotenbergPdfDriver(url: 'https://localhost:3000'))->render('<p>x</p>', new PdfOptions))
        ->toThrow(WebhookSecurityException::class);

    // Query string / fragment rejected.
    expect(static fn () => (new GotenbergPdfDriver(url: 'https://gotenberg.example.com?debug=1'))->render('<p>x</p>', new PdfOptions))
        ->toThrow(FormBuilderException::class);

    Http::assertNothingSent();

    // 3xx, 500, empty 200, and ConnectionException throw sanitized FormBuilderException (502).
    $guard = new WebhookUrlGuard(static fn (): array => ['93.184.216.34']);
    $driver = new GotenbergPdfDriver(url: 'https://gotenberg-err.example.com', urlGuard: $guard);

    $redirectEx = null;
    try {
        $driver->render('<p>x</p>', new PdfOptions);
    } catch (FormBuilderException $exception) {
        $redirectEx = $exception;
    }
    expect($redirectEx?->errorCode)->toBe('pdf_render_failed');
    expect($redirectEx?->statusCode)->toBe(502);
    expect($redirectEx?->getMessage() ?? '')->not->toContain('169.254.169.254');

    $serverEx = null;
    try {
        $driver->render('<p>x</p>', new PdfOptions);
    } catch (FormBuilderException $exception) {
        $serverEx = $exception;
    }
    expect($serverEx?->errorCode)->toBe('pdf_render_failed');
    expect($serverEx?->statusCode)->toBe(502);
    expect($serverEx?->getMessage() ?? '')->not->toContain('secrets_internal_stacktrace');

    $emptyEx = null;
    try {
        $driver->render('<p>x</p>', new PdfOptions);
    } catch (FormBuilderException $exception) {
        $emptyEx = $exception;
    }
    expect($emptyEx?->errorCode)->toBe('pdf_render_failed');
    expect($emptyEx?->statusCode)->toBe(502);

    $connDriver = new GotenbergPdfDriver(url: 'https://gotenberg-conn.example.com', urlGuard: $guard);
    $connEx = null;
    try {
        $connDriver->render('<p>x</p>', new PdfOptions);
    } catch (FormBuilderException $exception) {
        $connEx = $exception;
    }
    expect($connEx?->errorCode)->toBe('pdf_render_failed');
    expect($connEx?->statusCode)->toBe(502);
    expect($connEx?->getMessage() ?? '')->not->toContain('internal connection details');
});

it('enforces opt-in 403 pdf_export_disabled and serves 200 application/pdf with security headers on POST /{formKey}/pdf', function (): void {
    $fakeDriver = new class implements PdfDriverContract
    {
        public ?string $capturedHtml = null;

        public function render(string $html, PdfOptions $options): string
        {
            $this->capturedHtml = $html;

            return '%PDF-1.4 fake-export-bytes';
        }
    };

    FormBuilder::registerPdfDriver('fake_pdf', static fn (): PdfDriverContract => $fakeDriver);
    FormBuilder::register(PdfExportTestEnabledForm::class);
    FormBuilder::register(PdfExportTestDisabledForm::class);

    $user = TestUser::query()->create(['name' => 'PDF User', 'email' => 'pdf@test.local']);

    // Disabled form omits pdf metadata and returns 403 pdf_export_disabled with canonical 'error' key.
    $disabledProps = PdfExportTestDisabledForm::make()->toInertiaProps(pdfTestRequestFor($user));
    expect($disabledProps)->not->toHaveKey('pdf');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $disabledProps['contextToken'])
        ->postJson('/_form-builder/pdf-export-disabled/pdf', ['values' => ['name' => 'Ada']])
        ->assertForbidden()
        ->assertJsonPath('error', 'pdf_export_disabled');

    // Enabled form exposes pdf metadata and returns 200 application/pdf with safe headers.
    $enabledProps = PdfExportTestEnabledForm::make()->toInertiaProps(pdfTestRequestFor($user));
    expect($enabledProps['pdf'])->toBe([
        'enabled' => true,
        'endpoint' => '/_form-builder/pdf-export-enabled/pdf',
    ]);

    $response = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $enabledProps['contextToken'])
        ->postJson('/_form-builder/pdf-export-enabled/pdf', [
            'values' => [
                'name' => 'Ada <script>alert(1)</script>',
                'tax_id' => 'TAX-SECRET-001',
                'ssn' => 'SSN-SECRET-002',
                'notes' => 'NOTE-SECRET-003',
                'account_password' => 'PW-SECRET-004',
                'hidden_admin_note' => 'HIDDEN-ADMIN-005',
                'tokens' => [
                    ['label' => 'Primary', 'api_key' => 'TOK-SECRET-006'],
                ],
            ],
        ])
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'attachment; filename="customer-report-2026.pdf"')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect((string) $response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');

    expect($response->getContent())->toBe('%PDF-1.4 fake-export-bytes');
    expect($fakeDriver->capturedHtml)->toBeString();
    expect($fakeDriver->capturedHtml)->toContain('Ada &lt;script&gt;alert(1)&lt;/script&gt;');
    expect($fakeDriver->capturedHtml)->not->toContain('<script>');
    expect($fakeDriver->capturedHtml)->not->toContain('TAX-SECRET-001');
    expect($fakeDriver->capturedHtml)->not->toContain('SSN-SECRET-002');
    expect($fakeDriver->capturedHtml)->not->toContain('NOTE-SECRET-003');
    expect($fakeDriver->capturedHtml)->not->toContain('PW-SECRET-004');
    expect($fakeDriver->capturedHtml)->not->toContain('HIDDEN-ADMIN-005');
    expect($fakeDriver->capturedHtml)->not->toContain('TOK-SECRET-006');
    expect($fakeDriver->capturedHtml)->toContain('[REDACTED]');

    // Rejects invalid PDF option values with 422.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $enabledProps['contextToken'])
        ->postJson('/_form-builder/pdf-export-enabled/pdf', [
            'options' => ['orientation' => 'diagonal'],
        ])
        ->assertStatus(422);

    // Rejects missing context token with 403.
    $this->actingAs($user)
        ->withoutHeader('X-Form-Context-Token')
        ->postJson('/_form-builder/pdf-export-enabled/pdf')
        ->assertForbidden();

    // Direct downloadPdf() returns identical security headers.
    $direct = PdfExportTestEnabledForm::make()->downloadPdf(['name' => 'Grace']);
    expect($direct->getStatusCode())->toBe(200);
    expect($direct->headers->get('Content-Type'))->toBe('application/pdf');
    expect($direct->headers->get('Content-Disposition'))->toBe('attachment; filename="customer-report-2026.pdf"');
    expect($direct->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    expect((string) $direct->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
});

it('rejects non-PDF Content-Type, non-%PDF- magic bytes, and oversized chunked streams in GotenbergPdfDriver', function (): void {
    Http::fake([
        'https://gotenberg-mime.example.com/forms/chromium/convert/html' => Http::sequence()
            ->push('%PDF-1.4 wrong-mime', 200, ['Content-Type' => 'text/html'])
            ->push('<html>not pdf</html>', 200, ['Content-Type' => 'application/pdf'])
            ->pushResponse(Create::promiseFor(new Psr7Response(200, ['Content-Type' => 'application/pdf'], Utils::streamFor('%PDF-'.str_repeat('Z', 100))))),
    ]);

    $guard = new WebhookUrlGuard(static fn (): array => ['93.184.216.34']);
    $driver = new GotenbergPdfDriver(
        url: 'https://gotenberg-mime.example.com',
        maxPdfBytes: 32,
        urlGuard: $guard,
    );

    $badMime = null;
    try {
        $driver->render('<p>mime</p>', new PdfOptions);
    } catch (FormBuilderException $exception) {
        $badMime = $exception;
    }
    expect($badMime?->errorCode)->toBe('pdf_render_failed');
    expect($badMime?->statusCode)->toBe(502);

    $badMagic = null;
    try {
        $driver->render('<p>magic</p>', new PdfOptions);
    } catch (FormBuilderException $exception) {
        $badMagic = $exception;
    }
    expect($badMagic?->errorCode)->toBe('pdf_render_failed');
    expect($badMagic?->statusCode)->toBe(502);

    $oversizedStream = null;
    try {
        $driver->render('<p>stream</p>', new PdfOptions);
    } catch (FormBuilderException $exception) {
        $oversizedStream = $exception;
    }
    expect($oversizedStream?->errorCode)->toBe('pdf_too_large');
    expect($oversizedStream?->statusCode)->toBe(413);
});

it('merges bound-model shrinking repeaters without resurrecting stale items in a single serialize() pass', function (): void {
    $modelClass = new class extends Model
    {
        protected $table = 'projects';

        protected $guarded = [];

        /** @var array<string, string> */
        protected $casts = [
            'internal_code' => 'array',
        ];
    };

    $formClass = new class extends AbstractForm
    {
        public static int $beforeFillCalls = 0;

        public function id(): string
        {
            return 'pdf-shrink-repeater';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/pdf-shrink-repeater', 'POST')
                ->pdfExport(enabled: true, driver: 'shrink_pdf');
        }

        public function schema(): array
        {
            return [
                TextInput::make('title')->label('Title'),
                Repeater::make('internal_code')->label('Items')->schema([
                    TextInput::make('name')->label('Item Name'),
                ]),
            ];
        }

        public function beforeFill(array $data): array
        {
            self::$beforeFillCalls++;

            return $data;
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $capturedHtml = '';
    FormBuilder::registerPdfDriver('shrink_pdf', static function () use (&$capturedHtml): PdfDriverContract {
        return new class($capturedHtml) implements PdfDriverContract
        {
            public function __construct(private string &$capturedHtml) {}

            public function render(string $html, PdfOptions $options): string
            {
                $this->capturedHtml = $html;

                return '%PDF-1.4 shrink-ok';
            }
        };
    });
    FormBuilder::register($formClass::class);

    $record = $modelClass::query()->create([
        'title' => 'Alpha Project',
        'internal_code' => [
            ['name' => 'Keep Row'],
            ['name' => 'Stale Removed Row'],
        ],
    ]);

    $user = TestUser::query()->create(['name' => 'Shrink PDF User', 'email' => 'shrink-pdf@test.local']);
    $props = $formClass::make()->forRecord($record)->toInertiaProps(pdfTestRequestFor($user));

    $formClass::$beforeFillCalls = 0;
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $props['contextToken'])
        ->postJson('/_form-builder/pdf-shrink-repeater/pdf', [
            'values' => [
                'title' => 'Alpha Updated',
                'internal_code' => [
                    ['name' => 'Keep Row'],
                ],
            ],
        ])
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    expect($formClass::$beforeFillCalls)->toBe(1);
    expect($capturedHtml)->toContain('Keep Row');
    expect($capturedHtml)->not->toContain('Stale Removed Row');
});

it('returns canonical error key with client-safe messages and logs sanitized failures for FormBuilderException and unexpected Throwable', function (): void {
    Log::spy();

    $unconfiguredForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'pdf-unconfigured-driver';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/pdf-unconfigured-driver', 'POST')
                ->pdfExport(enabled: true, driver: 'dompdf');
        }

        public function schema(): array
        {
            return [TextInput::make('name')->label('Name')];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $throwingForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'pdf-unexpected-throw';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/pdf-unexpected-throw', 'POST')
                ->pdfExport(enabled: true, driver: 'exploding_pdf');
        }

        public function schema(): array
        {
            return [TextInput::make('name')->label('Name')];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    FormBuilder::registerPdfDriver('exploding_pdf', static fn (): PdfDriverContract => new class implements PdfDriverContract
    {
        public function render(string $html, PdfOptions $options): string
        {
            throw new RuntimeException('INTERNAL_SECRET_HTML_TRACE_XYZ');
        }
    });
    FormBuilder::register($unconfiguredForm::class);
    FormBuilder::register($throwingForm::class);

    $user = TestUser::query()->create(['name' => 'PDF Err User', 'email' => 'pdf-err@test.local']);

    $unconfProps = $unconfiguredForm::make()->toInertiaProps(pdfTestRequestFor($user));
    $unconfResp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $unconfProps['contextToken'])
        ->postJson('/_form-builder/pdf-unconfigured-driver/pdf', ['values' => ['name' => 'Ada']])
        ->assertStatus(500)
        ->assertJsonPath('error', 'pdf_driver_not_configured');

    $unconfJson = (string) $unconfResp->getContent();
    expect($unconfJson)->not->toContain('dompdf/dompdf');
    expect($unconfJson)->not->toContain('config/form-builder.php');
    expect($unconfJson)->not->toContain('form-builder.pdf.driver');
    expect($unconfResp->json())->not->toHaveKey('code');

    $throwProps = $throwingForm::make()->toInertiaProps(pdfTestRequestFor($user));
    $throwResp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $throwProps['contextToken'])
        ->postJson('/_form-builder/pdf-unexpected-throw/pdf', ['values' => ['name' => 'SECRET_VALUE_999']])
        ->assertStatus(500)
        ->assertJsonPath('error', 'pdf_render_failed');

    expect((string) $throwResp->getContent())->not->toContain('INTERNAL_SECRET_HTML_TRACE_XYZ');
    expect((string) $throwResp->getContent())->not->toContain('SECRET_VALUE_999');
    expect($throwResp->json())->not->toHaveKey('code');

    Log::shouldHaveReceived('error')->withArgs(static function (string $message, array $context = []): bool {
        $encoded = json_encode([$message, $context], JSON_THROW_ON_ERROR);

        return ($context['form_id'] ?? null) === 'pdf-unexpected-throw'
            && ($context['driver'] ?? null) === 'exploding_pdf'
            && ($context['error_code'] ?? null) === 'pdf_render_failed'
            && ($context['exception'] ?? null) === RuntimeException::class
            && ! str_contains($encoded, 'INTERNAL_SECRET_HTML_TRACE_XYZ')
            && ! str_contains($encoded, 'SECRET_VALUE_999');
    })->once();
});

it('logs Gotenberg 5xx failures at error level with upstream_status and skips blocks when props.blocks is empty', function (): void {
    Log::spy();

    Http::fake([
        'https://gotenberg-log.example.com/forms/chromium/convert/html' => Http::response('internal error', 503),
    ]);

    $gotenbergForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'pdf-gotenberg-error-log';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/pdf-gotenberg-error-log', 'POST')
                ->pdfExport(enabled: true, driver: 'gotenberg_log_test');
        }

        public function schema(): array
        {
            return [TextInput::make('name')->label('Name')];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $guard = new WebhookUrlGuard(static fn (): array => ['93.184.216.34']);
    FormBuilder::registerPdfDriver('gotenberg_log_test', static fn (): PdfDriverContract => new GotenbergPdfDriver(
        url: 'https://gotenberg-log.example.com',
        urlGuard: $guard,
    ));
    FormBuilder::register($gotenbergForm::class);

    $user = TestUser::query()->create(['name' => 'Gotenberg Log', 'email' => 'gotenberg-log@test.local']);
    $props = $gotenbergForm::make()->toInertiaProps(pdfTestRequestFor($user));

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $props['contextToken'])
        ->postJson('/_form-builder/pdf-gotenberg-error-log/pdf', ['values' => ['name' => 'Ada']])
        ->assertStatus(502)
        ->assertJsonPath('error', 'pdf_render_failed');

    Log::shouldHaveReceived('error')->withArgs(static function (string $message, array $context = []): bool {
        return ($context['form_id'] ?? null) === 'pdf-gotenberg-error-log'
            && ($context['status_code'] ?? null) === 502
            && ($context['upstream_status'] ?? null) === 503;
    })->once();

    // When props['blocks'] is explicitly empty (all blocks gated), unknown block rows must be skipped.
    $html = (new FormHtmlRenderer)->render(
        nodes: [
            [
                'nodeType' => 'container',
                'component' => 'block_builder',
                'name' => 'blocks',
                'path' => 'blocks',
                'label' => 'Blocks',
                'props' => [
                    'typeKey' => 'type',
                    'dataKey' => 'data',
                    'blocks' => [],
                ],
            ],
        ],
        values: [
            'blocks' => [
                ['type' => 'gated_secret', 'data' => ['body' => 'MUST_NOT_RENDER_GATED_BLOCK']],
            ],
        ],
    );
    expect($html)->not->toContain('MUST_NOT_RENDER_GATED_BLOCK');
});
