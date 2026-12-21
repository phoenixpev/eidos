<?php

declare(strict_types=1);

use Eidos\Forms\Contracts\DestinationDriverContract;
use Eidos\Forms\Contracts\SubmissionStepContract;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Autosave\PassthroughClientAutosaveDriver;
use Eidos\Forms\Drivers\Destination\DestinationPayload;
use Eidos\Forms\Drivers\Destination\DestinationResult;
use Eidos\Forms\Drivers\Destination\MailDestinationDriver;
use Eidos\Forms\Drivers\Destination\WebhookDestinationDriver;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Mail\FormSubmissionSummaryMail;
use Eidos\Forms\Pipelines\SubmissionContext;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Support\WebhookUrlGuard;
use Eidos\Forms\Tests\Fixtures\Models\LineItem;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Contracts\Mail\Mailer as MailerContract;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Client\Response as HttpClientResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

afterEach(function (): void {
    FormBuilder::resolveTenantUsing(null);
    FormBuilder::initializeTenantForJobUsing(null);
});

function pipelineRequestFor(
    TestUser $user,
    string $method = 'GET',
    string $uri = '/pipeline-test',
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

    $session = new Store('test', new ArraySessionHandler(120), 'sess_pipe_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);

    app()->instance('request', $request);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

final class OrderedPipelineAuditStep implements SubmissionStepContract
{
    /** @var list<string> */
    public static array $log = [];

    public function handle(SubmissionContext $context, Closure $next): mixed
    {
        self::$log[] = 'step_class:before';
        $result = $next($context);
        self::$log[] = 'step_class:after';

        return $result;
    }
}

it('executes SubmissionPipeline steps in declared order and rolls back transactional writes without calling outbound destinations', function (): void {
    OrderedPipelineAuditStep::$log = [];
    Mail::fake();
    Http::fake();

    $this->app->instance(
        WebhookUrlGuard::class,
        new WebhookUrlGuard(static fn (): array => ['93.184.216.34']),
    );

    $user = TestUser::query()->create(['name' => 'Pipe User', 'email' => 'pipe@test.local']);

    $form = new class extends AbstractForm
    {
        public static bool $shouldThrow = false;

        public function id(): string
        {
            return 'pipeline-order-form';
        }

        public function configure(FormConfig $config): void
        {
            $config
                ->pipeline([
                    static function (SubmissionContext $ctx, Closure $next): mixed {
                        OrderedPipelineAuditStep::$log[] = 'closure:before';
                        $res = $next($ctx);
                        OrderedPipelineAuditStep::$log[] = 'closure:after';

                        return $res;
                    },
                    OrderedPipelineAuditStep::class,
                ], transactional: true)
                ->destination('eloquent', ['model' => Project::class])
                ->destination('webhook', [
                    'url' => 'https://hooks.example.com/forms',
                    'secret' => 'whsec_test_secret',
                    'retry_delay_ms' => 0,
                ])
                ->destination('mail', [
                    'to' => 'ops@example.com',
                ]);
        }

        public function schema(): array
        {
            return [
                TextInput::make('title')->required(),
                TextInput::make('status')->default('draft'),
            ];
        }

        public function handle(mixed $data): mixed
        {
            OrderedPipelineAuditStep::$log[] = 'handle';
            if (self::$shouldThrow) {
                throw new RuntimeException('Forced transactional rollback');
            }

            return ['ok' => true];
        }
    };

    $form::$shouldThrow = true;
    $token = $form->toInertiaProps(pipelineRequestFor($user))['contextToken'];
    $submitReq = pipelineRequestFor($user, 'POST', '/submit', [
        'contextToken' => $token,
        'title' => 'Rollback Me',
        'status' => 'active',
    ], json: true);

    expect(static fn () => $form->submit($submitReq))->toThrow(RuntimeException::class, 'Forced transactional rollback');
    expect($form->getRecord())->toBeNull();
    expect(Project::query()->count())->toBe(0);
    Http::assertNothingSent();
    Mail::assertNothingSent();

    // Now succeed and verify declared ordering + post-commit outbound delivery.
    OrderedPipelineAuditStep::$log = [];
    $form::$shouldThrow = false;
    $token2 = $form->toInertiaProps(pipelineRequestFor($user))['contextToken'];
    $submitReq2 = pipelineRequestFor($user, 'POST', '/submit', [
        'contextToken' => $token2,
        'title' => 'Committed Project',
        'status' => 'active',
    ], json: true);

    $form->submit($submitReq2);

    expect(OrderedPipelineAuditStep::$log)->toBe([
        'closure:before',
        'step_class:before',
        'handle',
        'step_class:after',
        'closure:after',
    ]);
    expect(Project::query()->count())->toBe(1);
    expect(Project::query()->firstOrFail()->title)->toBe('Committed Project');
    Http::assertSentCount(1);
    Mail::assertSent(FormSubmissionSummaryMail::class);
});

it('registers custom destination drivers via FormBuilder::registerDestinationDriver and avoids double-saving bound Eloquent models', function (): void {
    $customCalls = 0;

    FormBuilder::registerDestinationDriver('custom_audit', static function () use (&$customCalls): DestinationDriverContract {
        return new class($customCalls) implements DestinationDriverContract
        {
            public function __construct(private int &$calls) {}

            public function deliver(AbstractForm $form, DestinationPayload $payload, array $config = []): DestinationResult
            {
                $this->calls++;

                return DestinationResult::success('custom_audit', externalId: $payload->formId);
            }

            public function isTransactional(): bool
            {
                return false;
            }
        };
    });

    $saveCount = 0;
    Project::saving(static function () use (&$saveCount): void {
        $saveCount++;
    });

    $project = Project::query()->create(['title' => 'Initial Title', 'status' => 'draft'])->refresh();
    $saveCount = 0; // Reset after initial fixture insert.

    $user = TestUser::query()->create(['name' => 'Eloquent Dest User', 'email' => 'edest@test.local']);

    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'eloquent-dest-no-double-save';
        }

        public function configure(FormConfig $config): void
        {
            $config
                ->destination('eloquent')
                ->destination('custom_audit');
        }

        public function schema(): array
        {
            return [
                TextInput::make('title')->required(),
                TextInput::make('status')->required(),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $this->getRecord();
        }
    };

    $form->forRecord($project);
    $token = $form->toInertiaProps(pipelineRequestFor($user))['contextToken'];

    $submitReq = pipelineRequestFor($user, 'POST', '/submit', [
        'contextToken' => $token,
        'title' => 'Updated Once',
        'status' => 'active',
    ], json: true);

    $form->submit($submitReq);

    expect($saveCount)->toBe(1);
    expect($customCalls)->toBe(1);
    expect($project->fresh()?->title)->toBe('Updated Once');
});

it('delivers signed webhooks excluding sensitive fields, retries 503, never follows 302, blocks SSRF, and enforces max_payload_bytes', function (): void {
    $this->app->instance(
        WebhookUrlGuard::class,
        new WebhookUrlGuard(static fn (string $host): array => $host === 'internal.example.com' ? ['127.0.0.1'] : ['93.184.216.34']),
    );

    $secret = 'whsec_super_secret_key';
    $user = TestUser::query()->create(['name' => 'Hook User', 'email' => 'hook@test.local']);

    $captured = null;
    $attempts = 0;
    Http::fake(function (HttpClientRequest $request) use (&$attempts, &$captured) {
        $attempts++;
        if ($request->url() === 'https://hooks.example.com/retry') {
            if ($attempts === 1) {
                return Http::response('temporarily unavailable', 503);
            }
            $captured = $request;

            return Http::response(['ok' => true], 200, ['X-Request-Id' => 'req-abc-123']);
        }

        if ($request->url() === 'https://hooks.example.com/redirect') {
            return Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']);
        }

        return Http::response('bad request', 400);
    });

    $form = new class extends AbstractForm
    {
        public string $targetUrl = 'https://hooks.example.com/retry';

        public int $maxBytes = 1_048_576;

        public function id(): string
        {
            return 'webhook-security-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->destination('webhook', [
                'url' => $this->targetUrl,
                'secret' => 'whsec_super_secret_key',
                'retries' => 2,
                'retry_delay_ms' => 0,
                'max_payload_bytes' => $this->maxBytes,
            ]);
        }

        public function schema(): array
        {
            return [
                TextInput::make('title')->required(),
                TextInput::make('api_secret')->redacted(),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return null;
        }
    };

    // 1. Retries 503, succeeds on attempt 2, verifies HMAC signature, excludes redacted field.
    $token = $form->toInertiaProps(pipelineRequestFor($user))['contextToken'];
    $form->submit(pipelineRequestFor($user, 'POST', '/submit', [
        'contextToken' => $token,
        'title' => 'Order 42',
        'api_secret' => 'top-secret-value',
    ], json: true));

    expect($attempts)->toBe(2);
    expect($captured)->toBeInstanceOf(HttpClientRequest::class);
    $rawBody = $captured->body();
    expect($rawBody)->not->toContain('top-secret-value');
    expect($rawBody)->toContain('api_secret'); // Listed in excluded_fields.

    $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
    expect($decoded['data'])->not->toHaveKey('api_secret');
    expect($decoded['excluded_fields'])->toContain('api_secret');

    $sig = $captured->header('X-Form-Builder-Signature')[0] ?? null;
    $ts = $captured->header('X-Form-Builder-Timestamp')[0] ?? null;
    expect(WebhookDestinationDriver::verifySignature($rawBody, $sig, $ts, $secret, 300, (int) $ts))->toBeTrue();
    expect(WebhookDestinationDriver::verifySignature($rawBody, $sig, $ts, 'wrong-secret', 300, (int) $ts))->toBeFalse();

    // 2. Does NOT follow or retry 302 redirects.
    $attempts = 0;
    $form->targetUrl = 'https://hooks.example.com/redirect';
    $driver = FormBuilder::destinationDriver('webhook');
    $redirectResult = $driver->deliver($form, new DestinationPayload(
        formId: $form->id(),
        formClass: $form::class,
        formVersion: 1,
        data: ['title' => 'x'],
        changes: [],
        idempotencyKey: 'idem-redir',
        ownerKey: 'user:'.$user->id,
    ), ['url' => 'https://hooks.example.com/redirect', 'retries' => 2, 'retry_delay_ms' => 0]);

    expect($redirectResult->ok)->toBeFalse();
    expect($redirectResult->message)->toBe('redirect_not_followed');
    expect($attempts)->toBe(1);

    // 3. Rejects 400 permanently without retry.
    $attempts = 0;
    $badResult = $driver->deliver($form, new DestinationPayload(
        formId: $form->id(),
        formClass: $form::class,
        formVersion: 1,
        data: ['title' => 'x'],
        changes: [],
        idempotencyKey: 'idem-400',
        ownerKey: 'user:'.$user->id,
    ), ['url' => 'https://hooks.example.com/bad', 'retries' => 2, 'retry_delay_ms' => 0]);

    expect($badResult->ok)->toBeFalse();
    expect($badResult->statusCode)->toBe(400);
    expect($attempts)->toBe(1);

    // 4. Blocks SSRF targets (DNS resolving to 127.0.0.1).
    $attempts = 0;
    $ssrfResult = $driver->deliver($form, new DestinationPayload(
        formId: $form->id(),
        formClass: $form::class,
        formVersion: 1,
        data: ['title' => 'x'],
        changes: [],
        idempotencyKey: 'idem-ssrf',
        ownerKey: 'user:'.$user->id,
    ), ['url' => 'https://internal.example.com/hook', 'retries' => 2, 'retry_delay_ms' => 0]);

    expect($ssrfResult->ok)->toBeFalse();
    expect($ssrfResult->meta['error_code'] ?? null)->toBe('ssrf_blocked');
    expect($attempts)->toBe(0);

    // 5. Enforces max_payload_bytes.
    $tooLarge = $driver->deliver($form, new DestinationPayload(
        formId: $form->id(),
        formClass: $form::class,
        formVersion: 1,
        data: ['title' => str_repeat('a', 512)],
        changes: [],
        idempotencyKey: 'idem-large',
        ownerKey: 'user:'.$user->id,
    ), ['url' => 'https://hooks.example.com/retry', 'max_payload_bytes' => 128]);

    expect($tooLarge->ok)->toBeFalse();
    expect($tooLarge->message)->toBe('payload_too_large');
});

it('sends escaped redacted summary email via MailDestinationDriver and rejects CRLF/invalid recipients', function (): void {
    Mail::fake();

    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'mail-dest-form';
        }

        public function schema(): array
        {
            return [
                TextInput::make('title')->required(),
                TextInput::make('secret_token')->redacted(),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return null;
        }
    };

    $driver = FormBuilder::destinationDriver('mail');

    $invalid = $driver->deliver($form, new DestinationPayload(
        formId: $form->id(),
        formClass: $form::class,
        formVersion: 1,
        data: ['title' => 'Test'],
        changes: [],
        idempotencyKey: 'idem-mail-bad',
        ownerKey: 'user:1',
    ), ['to' => "admin@example.com\r\nBcc: evil@example.com"]);

    expect($invalid->ok)->toBeFalse();
    Mail::assertNothingSent();

    $ok = $driver->deliver($form, new DestinationPayload(
        formId: $form->id(),
        formClass: $form::class,
        formVersion: 1,
        data: [
            'title' => '<script>alert(1)</script>',
            'secret_token' => 'super-secret-mail-token',
        ],
        changes: [
            'secret_token' => ['old' => 'old-val', 'new' => 'super-secret-mail-token'],
        ],
        idempotencyKey: 'idem-mail-ok',
        ownerKey: 'user:1',
    ), [
        'to' => 'team@example.com',
        'subject' => "New Lead\r\nInjected: Header",
    ]);

    expect($ok->ok)->toBeTrue();

    Mail::assertSent(FormSubmissionSummaryMail::class, static function (FormSubmissionSummaryMail $mail): bool {
        $html = $mail->render();

        return ! str_contains($html, '<script>')
            && str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;')
            && ! str_contains($html, 'super-secret-mail-token')
            && str_contains($html, Redactor::MASK);
    });
});

it('supports PostSubmitBehavior::ShowReceipt with sanitized action URLs in both JSON and Inertia flash responses', function (): void {
    $user = TestUser::query()->create(['name' => 'Receipt User', 'email' => 'receipt@test.local']);

    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'receipt-form';
        }

        public function schema(): array
        {
            return [
                TextInput::make('title')->required(),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return FormSubmissionResult::showReceipt(
                receipt: [
                    'title' => 'Order Submitted',
                    'reference' => 'ORD-9001',
                    'actions' => [
                        ['label' => 'Evil JS', 'url' => 'javascript:alert(1)'],
                        ['label' => 'Protocol Relative', 'url' => '//evil.example.com/phish'],
                        ['label' => 'View Order', 'url' => '/orders/9001'],
                        ['label' => 'Help Docs', 'url' => 'https://docs.example.com/orders'],
                    ],
                ],
                message: 'Submitted cleanly.',
            );
        }
    };

    // Plain JSON response.
    $tokenJson = $form->toInertiaProps(pipelineRequestFor($user))['contextToken'];
    $jsonResp = $form->submit(pipelineRequestFor($user, 'POST', '/submit', [
        'contextToken' => $tokenJson,
        'title' => 'JSON Order',
    ], json: true));

    expect($jsonResp)->toBeInstanceOf(JsonResponse::class);
    $jsonData = $jsonResp->getData(true);
    expect($jsonData['postSubmit'])->toBe(PostSubmitBehavior::ShowReceipt->value);
    expect($jsonData['receipt']['reference'])->toBe('ORD-9001');
    expect($jsonData['receipt']['actions'])->toBe([
        ['label' => 'View Order', 'url' => '/orders/9001'],
        ['label' => 'Help Docs', 'url' => 'https://docs.example.com/orders'],
    ]);

    // Inertia redirect flash response.
    $tokenInertia = $form->toInertiaProps(pipelineRequestFor($user))['contextToken'];
    $inertiaReq = pipelineRequestFor($user, 'POST', '/submit', [
        'contextToken' => $tokenInertia,
        'title' => 'Inertia Order',
    ]);
    $inertiaReq->headers->set('X-Inertia', 'true');
    $redirectResp = $form->submit($inertiaReq);

    expect($redirectResp)->toBeInstanceOf(RedirectResponse::class);
    $flash = $redirectResp->getSession()?->get('formBuilder');
    expect($flash['postSubmit'] ?? null)->toBe('show_receipt');
    expect($flash['receipt']['actions'] ?? null)->toHaveCount(2);
});

it('clones records via fillFromRecord without binding $record, strips excluded/sensitive/password fields and repeater PKs, and exposes redacted getChanges()', function (): void {
    $source = Project::query()->create([
        'title' => 'Template Project',
        'status' => 'active',
        'internal_code' => 'SECRET-INTERNAL-CODE',
    ])->refresh();
    $sourceItem = LineItem::query()->create([
        'project_id' => $source->id,
        'description' => 'Widget',
        'qty' => 3,
        'unit_price_cents' => 1500,
        'sort_order' => 0,
    ]);
    $source->load('lineItems');

    $user = TestUser::query()->create(['name' => 'Clone User', 'email' => 'clone@test.local']);

    $cloneForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'clone-project-form';
        }

        public function schema(): array
        {
            return [
                TextInput::make('title')->required(),
                TextInput::make('status')->required(),
                TextInput::make('internal_code')->redacted(),
                PasswordInput::make('api_password'),
                Repeater::make('lineItems')
                    ->relationship('lineItems')
                    ->csvImportable(true, 50)
                    ->schema([
                        TextInput::make('description')->required(),
                        NumberInput::make('qty')->required(),
                    ]),
            ];
        }

        public function handle(mixed $data): mixed
        {
            $created = Project::query()->create([
                'title' => $data['title'],
                'status' => $data['status'],
            ]);
            foreach ($data['lineItems'] ?? [] as $row) {
                $created->lineItems()->create([
                    'description' => $row['description'],
                    'qty' => $row['qty'],
                ]);
            }

            return $created;
        }
    };

    $cloneForm->fillFromRecord($source, except: ['status']);
    expect($cloneForm->getRecord())->toBeNull();

    $props = $cloneForm->toInertiaProps(pipelineRequestFor($user));
    $initial = $props['initialValues'];
    expect($initial['title'])->toBe('Template Project');
    expect($initial)->not->toHaveKey('status');
    expect($initial)->not->toHaveKey('internal_code');
    expect($initial)->not->toHaveKey('api_password');
    expect($initial['lineItems'])->toHaveCount(1);
    expect($initial['lineItems'][0]['description'])->toBe('Widget');
    expect($initial['lineItems'][0])->not->toHaveKey('id');

    // Verify Repeater CSV import props serialized cleanly.
    $repeaterNode = collect($props['schema'])->firstWhere('name', 'lineItems');
    expect($repeaterNode['props']['csvImportable'])->toBeTrue();
    expect($repeaterNode['props']['csvMaxRows'])->toBe(50);

    // Submitting creates a brand new record + child row without modifying $source.
    $created = $cloneForm->submit(pipelineRequestFor($user, 'POST', '/submit', [
        'contextToken' => $props['contextToken'],
        'title' => 'Cloned Project',
        'status' => 'draft',
        'lineItems' => [
            ['description' => 'Widget', 'qty' => 3],
        ],
    ], json: true));

    expect($created)->toBeInstanceOf(Project::class);
    expect($created->id)->not->toBe($source->id);
    expect($source->fresh()?->title)->toBe('Template Project');
    expect($sourceItem->fresh()?->project_id)->toBe($source->id);
    expect(Project::query()->count())->toBe(2);
    expect(LineItem::query()->count())->toBe(2);

    // Edit form computes structured redacted diff in getChanges() and passes it to afterSave().
    $capturedInHandle = [];
    $capturedInAfterSave = [];

    $editForm = new class($capturedInHandle, $capturedInAfterSave) extends AbstractForm
    {
        public function __construct(
            private array &$inHandle,
            private array &$inAfterSave,
        ) {}

        public function id(): string
        {
            return 'diff-edit-form';
        }

        public function schema(): array
        {
            return [
                TextInput::make('title')->required(),
                TextInput::make('internal_code')->redacted(),
            ];
        }

        public function handle(mixed $data): mixed
        {
            $this->inHandle = $this->getChanges();

            return 'ok';
        }

        public function afterSave(mixed $result, array $changes): void
        {
            $this->inAfterSave = $changes;
        }
    };

    $editForm->forRecord($source);
    $editToken = $editForm->toInertiaProps(pipelineRequestFor($user))['contextToken'];
    $editForm->submit(pipelineRequestFor($user, 'POST', '/submit', [
        'contextToken' => $editToken,
        'title' => 'Renamed Project',
        'internal_code' => 'NEW-SECRET-CODE',
    ], json: true));

    $expectedDiff = [
        'title' => ['old' => 'Template Project', 'new' => 'Renamed Project'],
        'internal_code' => ['old' => Redactor::MASK, 'new' => Redactor::MASK],
    ];
    expect($capturedInHandle)->toBe($expectedDiff);
    expect($capturedInAfterSave)->toBe($expectedDiff);

    // Verify indexed_db autosave driver is registered and client-only.
    $autosaveManager = app(AutosaveManager::class);
    $indexedDbDriver = $autosaveManager->driver('indexed_db');
    expect($indexedDbDriver)->toBeInstanceOf(PassthroughClientAutosaveDriver::class);
});

it('hardens WebhookDestinationDriver proxy, CURLOPT_RESOLVE, protected headers, empty JSON objects, encoding errors, retry re-signing, ConnectionException tags, and descendant exclusion', function (): void {
    $recordedOptions = [];
    $recordedHeaders = [];
    $recordedBodies = [];
    $callCount = 0;

    $spyHttp = new class($recordedOptions, $recordedHeaders, $recordedBodies, $callCount) extends HttpFactory
    {
        public function __construct(
            private array &$optionsLog,
            private array &$headersLog,
            private array &$bodiesLog,
            private int &$calls,
        ) {
            parent::__construct();
        }

        public function withOptions(array $options): PendingRequest
        {
            $this->optionsLog[] = $options;
            $optionsRef = &$this->optionsLog;
            $headersRef = &$this->headersLog;
            $bodiesRef = &$this->bodiesLog;
            $callsRef = &$this->calls;

            return new class($this, $optionsRef, $headersRef, $bodiesRef, $callsRef) extends PendingRequest
            {
                private array $capturedHeaders = [];

                private string $capturedBody = '';

                public function __construct(
                    HttpFactory $factory,
                    private array &$optionsLog,
                    private array &$headersLog,
                    private array &$bodiesLog,
                    private int &$calls,
                ) {
                    parent::__construct($factory);
                }

                public function withHeaders(array $headers): static
                {
                    $this->capturedHeaders = $headers;

                    return $this;
                }

                public function withBody($content, $contentType = 'application/json'): static
                {
                    $this->capturedBody = (string) $content;

                    return $this;
                }

                public function post(string $url, $data = []): HttpClientResponse
                {
                    $this->calls++;
                    $this->headersLog[] = $this->capturedHeaders;
                    $this->bodiesLog[] = $this->capturedBody;

                    if (str_contains($url, 'conn-fail')) {
                        throw new ConnectionException('Simulated network outage');
                    }

                    if (str_contains($url, 'retry-resign') && $this->calls === 1) {
                        return new HttpClientResponse(new Psr7Response(503, [], 'retry'));
                    }

                    return new HttpClientResponse(new Psr7Response(200, [], '{"ok":true}'));
                }
            };
        }
    };

    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'webhook-hardening-form';
        }

        public function schema(): array
        {
            return [
                TextInput::make('title'),
                TextInput::make('secret_range')->redacted(),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return null;
        }
    };

    $ipv6Guard = new WebhookUrlGuard(static fn (string $host): array => ['2606:2800:220:1:248:1893:25c8:1946']);
    $driver = new WebhookDestinationDriver($ipv6Guard, $spyHttp);

    // 1. Reject signature_header colliding with non-signature protected headers.
    foreach (['Host', 'Accept', 'User-Agent', 'Connection', 'Proxy-Authorization', 'Content-Type', 'Idempotency-Key'] as $badHeader) {
        $rejected = $driver->deliver($form, new DestinationPayload(
            formId: $form->id(),
            formClass: $form::class,
            formVersion: 1,
            data: [],
            changes: [],
            idempotencyKey: 'idem-hdr',
            ownerKey: 'user:1',
        ), ['url' => 'https://hooks.example.com/in', 'signature_header' => $badHeader]);

        expect($rejected->ok)->toBeFalse();
        expect($rejected->message)->toBe('invalid_header');
    }

    // 2. Empty data/changes encode as {} and unencodable payloads fail cleanly.
    $emptyOk = $driver->deliver($form, new DestinationPayload(
        formId: $form->id(),
        formClass: $form::class,
        formVersion: 1,
        data: [],
        changes: ['secret_range.start' => ['old' => '2025-01-01', 'new' => '2025-02-01']],
        idempotencyKey: 'idem-empty',
        ownerKey: 'user:1',
    ), [
        'url' => 'https://hooks.example.com/in',
        'headers' => [
            'Accept' => 'text/plain',
            'User-Agent' => 'Spoofed/1.0',
            'Connection' => 'keep-alive',
            'Proxy-Authorization' => 'Basic abc',
            'X-Custom' => 'allowed',
        ],
    ]);

    expect($emptyOk->ok)->toBeTrue();
    expect($recordedBodies[0])->toContain('"data":{}');
    expect($recordedBodies[0])->toContain('"changes":{}');
    expect($recordedHeaders[0]['Accept'])->toBe('application/json');
    expect($recordedHeaders[0]['User-Agent'])->toBe('Eidos-FormBuilder-Webhook/2.0');
    expect($recordedHeaders[0])->not->toHaveKey('Connection');
    expect($recordedHeaders[0])->not->toHaveKey('Proxy-Authorization');
    expect($recordedHeaders[0]['X-Custom'])->toBe('allowed');
    expect($recordedOptions[0]['proxy'])->toBe('');
    if (defined('CURLOPT_RESOLVE') && defined('CURLOPT_PROXY')) {
        expect($recordedOptions[0]['curl'][CURLOPT_PROXY])->toBe('');
        expect($recordedOptions[0]['curl'][CURLOPT_RESOLVE])->toBe(['hooks.example.com:443:[2606:2800:220:1:248:1893:25c8:1946]']);
    }

    // 3. Raw IP literal sets proxy => '' and omits CURLOPT_RESOLVE.
    $recordedOptions = [];
    $ipOk = $driver->deliver($form, new DestinationPayload(
        formId: $form->id(),
        formClass: $form::class,
        formVersion: 1,
        data: ['title' => 'ip'],
        changes: [],
        idempotencyKey: 'idem-ip',
        ownerKey: 'user:1',
    ), ['url' => 'https://93.184.216.34/in']);

    expect($ipOk->ok)->toBeTrue();
    expect($recordedOptions[0]['proxy'])->toBe('');
    if (defined('CURLOPT_RESOLVE') && defined('CURLOPT_PROXY')) {
        expect($recordedOptions[0]['curl'][CURLOPT_PROXY])->toBe('');
        expect($recordedOptions[0]['curl'])->not->toHaveKey(CURLOPT_RESOLVE);
    }

    // 4. Unencodable float returns payload_encoding_failed.
    $encFail = $driver->deliver($form, new DestinationPayload(
        formId: $form->id(),
        formClass: $form::class,
        formVersion: 1,
        data: ['title' => INF],
        changes: [],
        idempotencyKey: 'idem-inf',
        ownerKey: 'user:1',
    ), ['url' => 'https://hooks.example.com/in']);

    expect($encFail->ok)->toBeFalse();
    expect($encFail->message)->toBe('payload_encoding_failed');

    // 5. Retries recompute timestamp & HMAC signature per attempt.
    $recordedHeaders = [];
    $recordedBodies = [];
    $callCount = 0;
    $retryOk = $driver->deliver($form, new DestinationPayload(
        formId: $form->id(),
        formClass: $form::class,
        formVersion: 1,
        data: ['title' => 'retry-test'],
        changes: [],
        idempotencyKey: 'idem-retry',
        ownerKey: 'user:1',
    ), [
        'url' => 'https://hooks.example.com/retry-resign',
        'secret' => 'retry-secret',
        'retries' => 1,
        'retry_delay_ms' => 1050,
    ]);

    expect($retryOk->ok)->toBeTrue();
    expect($callCount)->toBe(2);
    $ts1 = (int) $recordedHeaders[0]['X-Form-Builder-Timestamp'];
    $ts2 = (int) $recordedHeaders[1]['X-Form-Builder-Timestamp'];
    expect($ts2)->toBeGreaterThan($ts1);
    expect(WebhookDestinationDriver::verifySignature($recordedBodies[1], $recordedHeaders[1]['X-Form-Builder-Signature'], $ts2, 'retry-secret', 300, $ts2))->toBeTrue();

    // 6. ConnectionException tags error_code and exception class.
    $connFail = $driver->deliver($form, new DestinationPayload(
        formId: $form->id(),
        formClass: $form::class,
        formVersion: 1,
        data: ['title' => 'conn-test'],
        changes: [],
        idempotencyKey: 'idem-conn',
        ownerKey: 'user:1',
    ), [
        'url' => 'https://hooks.example.com/conn-fail',
        'retries' => 0,
    ]);

    expect($connFail->ok)->toBeFalse();
    expect($connFail->meta['error_code'] ?? null)->toBe('connection_failed');
    expect($connFail->meta['exception'] ?? null)->toBe(ConnectionException::class);
});

it('redacts and excludes MailDestinationDriver data before reply_to_field, masks composite change paths, and catches transport errors', function (): void {
    Mail::fake();

    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'mail-hardening-form';
        }

        public function schema(): array
        {
            return [
                TextInput::make('title'),
                TextInput::make('secret_email')->redacted(),
                TextInput::make('excluded_email'),
                TextInput::make('secret_range')->redacted(),
                TextInput::make('excluded_range'),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return null;
        }
    };

    $driver = FormBuilder::destinationDriver('mail');

    // reply_to_field referencing a redacted or excluded email MUST NOT leak into Reply-To.
    $redactedReplyResult = $driver->deliver($form, new DestinationPayload(
        formId: $form->id(),
        formClass: $form::class,
        formVersion: 1,
        data: [
            'title' => 'Hello',
            'secret_email' => 'private@example.com',
            'excluded_email' => 'hidden@example.com',
        ],
        changes: [
            'secret_range.start' => ['old' => '2025-01-01', 'new' => '2025-02-01'],
            'excluded_range.end' => ['old' => '2025-03-01', 'new' => '2025-04-01'],
        ],
        idempotencyKey: 'idem-mail-sec',
        ownerKey: 'user:1',
    ), [
        'to' => 'ops@example.com',
        'reply_to_field' => 'secret_email',
        'exclude' => ['excluded_email', 'excluded_range'],
    ]);

    expect($redactedReplyResult->ok)->toBeTrue();
    Mail::assertSent(FormSubmissionSummaryMail::class, static function (FormSubmissionSummaryMail $mail): bool {
        $html = $mail->render();

        return $mail->replyTo === []
            && ! str_contains($html, 'private@example.com')
            && ! str_contains($html, 'hidden@example.com')
            && ! str_contains($html, '2025-02-01')
            && ! str_contains($html, '2025-04-01')
            && str_contains($html, Redactor::MASK);
    });

    // Transport failure is caught and returned as DestinationResult failure with structured meta.
    $failingFactory = new class implements MailFactory
    {
        public function mailer($name = null): MailerContract
        {
            throw new RuntimeException('SMTP auth secret failure');
        }
    };

    $failingDriver = new MailDestinationDriver($failingFactory);
    $transportFail = $failingDriver->deliver($form, new DestinationPayload(
        formId: $form->id(),
        formClass: $form::class,
        formVersion: 1,
        data: ['title' => 'Hello'],
        changes: [],
        idempotencyKey: 'idem-mail-fail',
        ownerKey: 'user:1',
    ), ['to' => 'ops@example.com', 'mailer' => 'smtp_custom']);

    expect($transportFail->ok)->toBeFalse();
    expect($transportFail->message)->toBe('mail_delivery_failed');
    expect($transportFail->meta)->toBe([
        'error_code' => 'mail_transport_failed',
        'mailer' => 'smtp_custom',
        'exception' => RuntimeException::class,
    ]);
});

it('sanitizes receipt statusEndpoint and aligns action URL checks with frontend rules', function (): void {
    $sanitized = FormSubmissionResult::sanitizeReceipt([
        'title' => 'Done',
        'statusEndpoint' => 'https://evil.example.com/poll',
        'actions' => [
            ['label' => 'Trimmed', 'url' => '  /orders/42  '],
            ['label' => 'Userinfo', 'url' => 'https://user:pass@example.com/ok'],
            ['label' => 'AtHost', 'url' => 'https://evil.com@example.com/ok'],
            ['label' => 'TooLong', 'url' => 'https://example.com/'.str_repeat('a', 2050)],
            ['label' => 'Ctrl', 'url' => "/orders/42\n"],
            ['label' => 'Valid', 'url' => 'https://docs.example.com/orders/42'],
        ],
    ]);

    expect($sanitized)->not->toHaveKey('statusEndpoint');
    expect($sanitized['actions'])->toBe([
        ['label' => 'Trimmed', 'url' => '/orders/42'],
        ['label' => 'Valid', 'url' => 'https://docs.example.com/orders/42'],
    ]);

    $validRelative = FormSubmissionResult::sanitizeReceipt([
        'statusEndpoint' => '/_form-builder/f/submissions/1/status',
    ]);
    expect($validRelative['statusEndpoint'])->toBe('/_form-builder/f/submissions/1/status');
    expect(FormSubmissionResult::sanitizeReceipt(['statusEndpoint' => '//evil.example/s']))->not->toHaveKey('statusEndpoint');
});

it('logs structured destination meta and omits raw exception messages in post-commit warnings', function (): void {
    Log::spy();

    FormBuilder::registerDestinationDriver('failing_meta_dest', static fn (): DestinationDriverContract => new class implements DestinationDriverContract
    {
        public function deliver(AbstractForm $form, DestinationPayload $payload, array $config = []): DestinationResult
        {
            return DestinationResult::failure('failing_meta_dest', 'payload_too_large', 413, [
                'error_code' => 'payload_too_large',
                'attempts' => 2,
                'payload_bytes' => 2048,
                'max_payload_bytes' => 1024,
            ]);
        }

        public function isTransactional(): bool
        {
            return false;
        }
    });

    FormBuilder::registerDestinationDriver('throwing_dest', static fn (): DestinationDriverContract => new class implements DestinationDriverContract
    {
        public function deliver(AbstractForm $form, DestinationPayload $payload, array $config = []): DestinationResult
        {
            throw new RuntimeException('TOP_SECRET_SQL_CREDENTIAL');
        }

        public function isTransactional(): bool
        {
            return false;
        }
    });

    $user = TestUser::query()->create(['name' => 'Log User', 'email' => 'log@test.local']);
    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'structured-log-form';
        }

        public function configure(FormConfig $config): void
        {
            $config
                ->destination('failing_meta_dest')
                ->destination('throwing_dest');
        }

        public function schema(): array
        {
            return [TextInput::make('title')->required()];
        }

        public function handle(mixed $data): mixed
        {
            return 'ok';
        }
    };

    $token = $form->toInertiaProps(pipelineRequestFor($user))['contextToken'];
    $form->submit(pipelineRequestFor($user, 'POST', '/submit', [
        'contextToken' => $token,
        'title' => 'Log Check',
    ], json: true));

    Log::shouldHaveReceived('warning')->withArgs(static function (string $message, array $context): bool {
        return $message === 'Outbound form destination delivery failed.'
            && $context['driver'] === 'failing_meta_dest'
            && $context['error_code'] === 'payload_too_large'
            && $context['attempts'] === 2
            && $context['payload_bytes'] === 2048
            && $context['max_payload_bytes'] === 1024;
    });

    Log::shouldHaveReceived('warning')->withArgs(static function (string $message, array $context): bool {
        return $message === 'Outbound destination threw after transaction commit.'
            && $context['driver'] === 'throwing_dest'
            && $context['reason_code'] === 'destination_failed'
            && $context['exception'] === RuntimeException::class
            && ! array_key_exists('error', $context)
            && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'TOP_SECRET_SQL_CREDENTIAL');
    });
});
