<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Commands\PruneDraftsCommand;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Destinations\AttemptOutcome;
use Eidos\Forms\Destinations\Connections\ConnectionCredentials;
use Eidos\Forms\Destinations\Connections\GoogleConnectionProvider;
use Eidos\Forms\Destinations\DeliveryContext;
use Eidos\Forms\Destinations\DeliverySnapshot;
use Eidos\Forms\Destinations\Destination;
use Eidos\Forms\Destinations\DestinationEvent;
use Eidos\Forms\Destinations\DestinationHttpClientFactory;
use Eidos\Forms\Destinations\DestinationPayloadSnapshot;
use Eidos\Forms\Destinations\DestinationRegistry;
use Eidos\Forms\Destinations\Drivers\FakeOutboundDestinationDriver;
use Eidos\Forms\Destinations\Drivers\GoogleSheetsDestinationDriver;
use Eidos\Forms\Destinations\Drivers\OutboundWebhookDriver;
use Eidos\Forms\Destinations\Drivers\SheetsHeaders;
use Eidos\Forms\Destinations\Drivers\SheetsMode;
use Eidos\Forms\Destinations\Drivers\SheetsValueInput;
use Eidos\Forms\Destinations\Drivers\SlackBlockKitBuilder;
use Eidos\Forms\Destinations\Drivers\SlackDestinationDriver;
use Eidos\Forms\Destinations\Drivers\SlackMrkdwnEscaper;
use Eidos\Forms\Destinations\Drivers\TeamsAdaptiveCardBuilder;
use Eidos\Forms\Destinations\Drivers\TeamsDestinationDriver;
use Eidos\Forms\Destinations\Drivers\TeamsUrlValidator;
use Eidos\Forms\Destinations\EndpointHealthStatus;
use Eidos\Forms\Destinations\Mapping\DestinationLinter;
use Eidos\Forms\Destinations\Mapping\Map;
use Eidos\Forms\Destinations\Mapping\MapFormat;
use Eidos\Forms\Destinations\Mapping\MappingCompiler;
use Eidos\Forms\Destinations\Mapping\MappingEvaluator;
use Eidos\Forms\Destinations\Middleware\ThrottlesDestination;
use Eidos\Forms\Destinations\Models\FormDestinationConnection;
use Eidos\Forms\Destinations\Models\FormDestinationEndpoint;
use Eidos\Forms\Destinations\Models\FormIdempotencyRecord;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Eidos\Forms\Destinations\Models\FormWebhookDeliveryAttempt;
use Eidos\Forms\Drivers\Destination\DestinationPayload;
use Eidos\Forms\Drivers\Destination\WebhookDestinationDriver;
use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Enums\ScanStatus;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Events\DestinationConnectionNeedsReauth;
use Eidos\Forms\Events\DestinationConnectionRevoked;
use Eidos\Forms\Events\DestinationEndpointDisabled;
use Eidos\Forms\Events\DestinationEndpointReenabled;
use Eidos\Forms\Exceptions\InvalidDestinationConfigException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Facades\Privacy;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Jobs\DeliverDestinationJob;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Persistence\DatabaseIdempotencyStore;
use Eidos\Forms\Persistence\IdempotencyKey;
use Eidos\Forms\Persistence\StoredResponse;
use Eidos\Forms\Privacy\Dsr\DsrService;
use Eidos\Forms\Privacy\Dsr\DsrStatus;
use Eidos\Forms\Privacy\Dsr\DsrType;
use Eidos\Forms\Privacy\Dsr\DsrVerification;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Dsr\VerificationMethod;
use Eidos\Forms\Privacy\Models\FormFieldAccessLog;
use Eidos\Forms\Privacy\Resources\IdempotencyRecordsPrivacyResource;
use Eidos\Forms\Privacy\Resources\WebhookDeliveriesPrivacyResource;
use Eidos\Forms\Privacy\Resources\WebhookDeliveryAttemptsPrivacyResource;
use Eidos\Forms\Submissions\SubmissionStore;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Support\WebhookUrlGuard;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

afterEach(function (): void {
    FormBuilder::resolveTenantUsing(null);
    FormBuilder::initializeTenantForJobUsing(null);
    app(DestinationRegistry::class)->resetFake();
});

final class E03DmMappingForm extends AbstractForm
{
    public function id(): string
    {
        return 'e03-dm-mapping-form';
    }

    public function schema(): array
    {
        return [
            TextInput::make('email'),
            TextInput::make('secret_ssn')->sensitive(),
            Repeater::make('items')->schema([
                TextInput::make('sku'),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E03DmPrivacyForm extends AbstractForm
{
    public function id(): string
    {
        return 'e03-dm-privacy-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/e03-dm-privacy', 'POST')
            ->storeSubmissions(true, guestEmailField: 'email')
            ->destinations([
                Destination::webhook('erasure-hook')
                    ->url('https://hooks.example.com/erased')
                    ->secret('whsec_erasure_secret')
                    ->events([DestinationEvent::SubmissionCreated, DestinationEvent::SubmissionErased]),
            ]);
    }

    public function schema(): array
    {
        return [
            TextInput::make('email')
                ->pii(PiiCategory::Email)
                ->subjectIdentifier(true),
            TextInput::make('name')->notPii(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function e03dmBindPublicDns(string $ip = '93.184.216.34'): void
{
    app()->instance(
        WebhookUrlGuard::class,
        new WebhookUrlGuard(static fn (): array => [$ip]),
    );
}

/**
 * @param  array<string, mixed>  $data
 */
function e03dmSnapshot(array $data = [], ?string $deliveryId = 'del_01'): DestinationPayloadSnapshot
{
    return new DestinationPayloadSnapshot(
        event: DestinationEvent::SubmissionCreated,
        formKey: 'e03-dm-form',
        formVersion: 2,
        schemaHash: 'hash_v2',
        data: $data,
        tenantId: 'tenant-a',
        submissionId: '01SUBMISSION00000000000000',
        submissionReference: 'FB-2026-01',
        submissionStatus: 'submitted',
        submittedAt: CarbonImmutable::parse('2026-12-20T10:15:30Z'),
        locale: 'en-US',
        subjectRef: 'sub:01',
        subjectRevision: '1',
        occurredAt: CarbonImmutable::parse('2026-12-20T10:15:30Z'),
        deliveryId: $deliveryId,
    );
}

function e03dmMountAdminRoutes(Router $router): Closure
{
    $originalRoutes = $router->getRoutes();
    $router->setRoutes(new RouteCollection);
    require __DIR__.'/../../routes/form-builder.php';
    $router->getRoutes()->refreshNameLookups();
    $router->getRoutes()->refreshActionLookups();

    return static function () use ($router, $originalRoutes): void {
        $router->setRoutes($originalRoutes);
        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();
    };
}

function e03dmConfigureHeaderTenantResolver(): void
{
    FormBuilder::resolveTenantUsing(static function (Request $request): ?string {
        $header = $request->headers->get('X-Tenant-ID');

        return is_string($header) && trim($header) !== '' ? trim($header) : null;
    });
}

function e03dmFileToken(string $disk, string $path): string
{
    return rtrim(strtr(base64_encode($disk.'|'.$path), '+/', '-_'), '=');
}

/**
 * @param  array<string, mixed>  $overrides
 */
function e03dmCreateEndpoint(array $overrides = []): FormDestinationEndpoint
{
    /** @var FormDestinationEndpoint $endpoint */
    $endpoint = FormDestinationEndpoint::query()->create([
        'tenant_id' => 'tenant-a',
        'key' => 'ep-main',
        'driver' => 'webhook',
        'source' => 'database',
        'url' => 'https://hooks.example.com/webhooks/secret',
        'url_host' => 'hooks.example.com',
        'secret' => 'whsec_initial_secret',
        'enabled' => true,
        'health' => EndpointHealthStatus::Healthy,
        'consecutive_failures' => 0,
        ...$overrides,
    ]);

    return $endpoint;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function e03dmCreateDelivery(FormDestinationEndpoint $endpoint, array $overrides = []): FormWebhookDelivery
{
    $body = is_string($overrides['request_body'] ?? null)
        ? $overrides['request_body']
        : json_encode(['event' => 'submission.created', 'data' => ['email' => 'alice@example.test']], JSON_THROW_ON_ERROR);

    /** @var FormWebhookDelivery $delivery */
    $delivery = FormWebhookDelivery::query()->create([
        'tenant_id' => $endpoint->tenant_id,
        'endpoint_id' => $endpoint->id,
        'endpoint_key' => $endpoint->key,
        'driver' => $endpoint->driver,
        'form_key' => 'e03-dm-privacy-form',
        'form_version' => 1,
        'submission_id' => (string) Str::ulid(),
        'submission_reference' => 'FB-0001',
        'event' => DestinationEvent::SubmissionCreated->value,
        'idempotency_key' => hash('sha256', (string) Str::ulid()),
        'replay_seq' => 0,
        'status' => 'succeeded',
        'attempt_count' => 1,
        'max_attempts' => 8,
        'completed_at' => CarbonImmutable::now('UTC'),
        'request_method' => 'POST',
        'request_target' => 'https://hooks.example.com/webhooks/****',
        'request_headers' => ['Content-Type' => 'application/json', 'Authorization' => 'Bearer raw-secret'],
        'request_body' => $body,
        'request_body_sha256' => hash('sha256', $body),
        'payload_bytes' => strlen($body),
        'triggered_by' => 'system',
        ...$overrides,
    ]);

    return $delivery;
}

it('compiles, round-trips JSON specs, evaluates Mapping DSL transforms/formats, rejects closures, and lints invalid mappings', function (): void {
    e03dmBindPublicDns();

    $mapping = [
        'Email' => Map::field('email')->trim()->lower(),
        'Plan' => Map::field('tier')->using(['pro' => 'Professional', 'free' => 'Starter'])->default('Unknown'),
        'Amount' => Map::field('total')->format(MapFormat::currency('USD', 2)),
        'Date' => Map::field('submitted_on')->format(MapFormat::date('Y/m/d')),
        'Precision' => Map::field('ratio')->format(MapFormat::number(3)),
        'RawJson' => Map::field('meta')->format(MapFormat::json()),
        'Skus' => Map::field('items.*.sku')->join(' | '),
        'FirstSku' => Map::field('items.*.sku')->first(),
        'SkuCount' => Map::field('items.*.sku')->count(),
        'Reference' => Map::meta('submission.reference'),
        'Constant' => Map::constant('web-form'),
        'DoubleQty' => Map::formula('qty * 2'),
        'Summary' => Map::template('{{ name }} ({{ email }})'),
        'Short' => Map::field('note')->truncate(8, '…'),
        'Active' => Map::field('active')->cast('bool'),
        'VipOnly' => Map::constant('priority')->when(Condition::equals('tier', 'pro')),
    ];

    $compiler = new MappingCompiler;
    $compiled = $compiler->compile($mapping);
    $roundTripped = json_encode($compiled, JSON_THROW_ON_ERROR);
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode($roundTripped, true, 512, JSON_THROW_ON_ERROR);
    $rebuilt = $compiler->fromSpec($decoded);

    $snapshot = e03dmSnapshot([
        'email' => '  Alice@Example.TEST  ',
        'name' => 'Alice',
        'tier' => 'pro',
        'total' => 49.5,
        'submitted_on' => '2026-12-20',
        'ratio' => 1.23456,
        'meta' => ['a' => 1],
        'items' => [['sku' => 'SKU-1'], ['sku' => 'SKU-2']],
        'qty' => 4,
        'note' => 'Very long note string',
        'active' => 'true',
    ]);

    $evaluator = new MappingEvaluator;
    $direct = $evaluator->evaluate($mapping, $snapshot);
    $fromSpec = $evaluator->evaluate($rebuilt, $snapshot);

    expect($fromSpec)->toBe($direct)
        ->and($direct['Email'])->toBe('alice@example.test')
        ->and($direct['Plan'])->toBe('Professional')
        ->and($direct['Amount'])->toBe('USD 49.50')
        ->and($direct['Date'])->toBe('2026/12/20')
        ->and($direct['Precision'])->toBe('1.235')
        ->and($direct['RawJson'])->toBe('{"a":1}')
        ->and($direct['Skus'])->toBe('SKU-1 | SKU-2')
        ->and($direct['FirstSku'])->toBe('SKU-1')
        ->and($direct['SkuCount'])->toBe(2)
        ->and($direct['Reference'])->toBe('FB-2026-01')
        ->and($direct['Constant'])->toBe('web-form')
        ->and($direct['DoubleQty'])->toBe(8.0)
        ->and($direct['Summary'])->toBe('Alice (  Alice@Example.TEST  )')
        ->and($direct['Short'])->toBe('Very lo…')
        ->and($direct['Active'])->toBeTrue()
        ->and($direct['VipOnly'])->toBe('priority');

    // Closure sources and callable transforms are rejected by compiler & linter.
    expect(static fn () => $compiler->compile(['cb' => Map::callback(static fn (): string => 'x')]))
        ->toThrow(InvalidDestinationConfigException::class);
    expect(static fn () => $compiler->compile(['fn' => Map::field('email')->using(static fn (mixed $v): mixed => $v)]))
        ->toThrow(InvalidDestinationConfigException::class);
    expect(static fn () => $compiler->fromSpec(['cb' => ['source' => 'callback']]))
        ->toThrow(InvalidDestinationConfigException::class);

    // DestinationLinter catches invalid mappings, missing reducers, sensitive fields, retired Teams URL, missing keyColumn, and SSRF.
    $linter = new DestinationLinter;
    $diagnostics = $linter->lint(new E03DmMappingForm, [
        Destination::webhook('bad-hook')
            ->url('http://hooks.example.com/insecure')
            ->exclude(['nonexistent_path'])
            ->map([
                'BadMeta' => Map::meta('not.allowed'),
                'BadPath' => Map::field('missing_field'),
                'WildNoReducer' => Map::field('items.*.sku'),
                'RepeaterNoReducer' => Map::field('items'),
                'Sensitive' => Map::field('secret_ssn'),
                'BadFormula' => Map::formula('1 + ('),
            ]),
        Destination::googleSheets('bad-sheet')
            ->spreadsheet('sheet-1')
            ->sheet('Responses')
            ->valueInput(SheetsValueInput::UserEntered),
        Destination::teams('bad-teams')
            ->workflowUrl('https://contoso.webhook.office.com/webhookb2/abc/IncomingWebhook/def/ghi'),
        Destination::slack('bad-slack')
            ->webhookUrl('https://not-slack.example.com/services/T1/B1/S1'),
    ]);

    $rules = array_column($diagnostics, 'rule');
    expect($rules)->toContain(
        'destination_ssrf_blocked',
        'destination_unknown_exclude_path',
        'destination_unknown_meta_key',
        'destination_unknown_path',
        'destination_wildcard_missing_reducer',
        'destination_repeater_missing_reducer',
        'destination_sensitive_field_mapped',
        'destination_invalid_formula',
        'sheets_missing_key_column',
        'sheets_user_entered_warning',
        'teams_connector_retired',
        'slack_invalid_host',
    );

    expect($linter->lintSpec('ep', ['cb' => ['source' => 'closure']]))->toHaveCount(1);
    expect(MapFormat::fromArray(MapFormat::currency('EUR', 2)->toArray())->apply(12.3))->toBe('EUR 12.30');
});

it('defaults Google Sheets to RAW, sanitizes USER_ENTERED formulas, attaches WithoutOverlapping tab middleware, and supports LookupBeforeWrite and Upsert', function (): void {
    e03dmBindPublicDns();

    // Formula neutralization: RAW preserves verbatim, USER_ENTERED prefixes leading apostrophe on =,+,-,@,\t,\r.
    expect(GoogleSheetsDestinationDriver::sanitizeCellValue('=SUM(A1:A2)', SheetsValueInput::Raw))->toBe('=SUM(A1:A2)');
    foreach (['=1+1', '+123', '-5', '@SUM(A1)', "\tcmd", "\rcmd"] as $dangerous) {
        expect(GoogleSheetsDestinationDriver::sanitizeCellValue($dangerous, SheetsValueInput::UserEntered))
            ->toBe("'".$dangerous);
    }
    expect(GoogleSheetsDestinationDriver::sanitizeCellValue('Normal text', SheetsValueInput::UserEntered))->toBe('Normal text')
        ->and(GoogleSheetsDestinationDriver::sanitizeCellValue(true, SheetsValueInput::Raw))->toBe('TRUE')
        ->and(GoogleSheetsDestinationDriver::sanitizeCellValue(['a', 'b'], SheetsValueInput::Raw))->toBe('a, b');

    // DeliverDestinationJob middleware includes WithoutOverlapping keyed per spreadsheet+sheet tab.
    $endpoint = e03dmCreateEndpoint(['key' => 'sheets-ep', 'driver' => 'google_sheets']);
    $sheetsBody = json_encode([
        'spreadsheet_id' => 'spr_abc',
        'sheet' => 'Leads',
        'headers' => ['Ref', 'Formula'],
        'row' => ['FB-1', '=1+1'],
        'key_column' => 'A',
        'key_value' => 'FB-1',
        'value_input' => 'RAW',
    ], JSON_THROW_ON_ERROR);
    $delivery = e03dmCreateDelivery($endpoint, ['request_body' => $sheetsBody]);
    $job = new DeliverDestinationJob($delivery->id);
    $overlapKeys = [];
    foreach ($job->middleware() as $mw) {
        if ($mw instanceof WithoutOverlapping) {
            $overlapKeys[] = $mw->key;
        }
    }
    expect($overlapKeys)->toContain('fb-sheets:spr_abc:Leads');

    // HTTP fakes for LookupBeforeWrite (append retry when uncertain) & Upsert.
    $requests = [];
    Http::fake(static function (HttpClientRequest $request) use (&$requests) {
        $requests[] = ['method' => $request->method(), 'url' => $request->url(), 'body' => $request->body()];

        if ($request->method() === 'GET' && str_contains($request->url(), rawurlencode('Leads!1:1'))) {
            return Http::response(['values' => [['Ref', 'Formula']]], 200);
        }

        if ($request->method() === 'GET' && str_contains($request->url(), rawurlencode('Leads!A:A'))) {
            return Http::response(['values' => [['Ref'], ['FB-0'], ['FB-1']]], 200);
        }

        if ($request->method() === 'PUT') {
            return Http::response(['updatedRange' => 'Leads!A3:B3'], 200);
        }

        return Http::response(['updates' => ['updatedRange' => 'Leads!A4:B4']], 200);
    });

    $driver = app(GoogleSheetsDestinationDriver::class);
    $credentials = new ConnectionCredentials(
        connectionId: 'conn_1',
        driver: 'google',
        authType: 'service_account',
        accessToken: 'tok_valid',
        expiresAt: CarbonImmutable::now('UTC')->addHour(),
        meta: ['service_account_email' => 'sa@project.iam.gserviceaccount.com'],
    );
    $snapshot = new DeliverySnapshot('POST', 'https://sheets.googleapis.com/v4/spreadsheets/spr_abc/values/Leads', $sheetsBody);

    // 1. LookupBeforeWrite on uncertain append retry detects existing row FB-1 at row 3 and does NOT append.
    $appendConfig = Destination::googleSheets('sheets-ep')
        ->spreadsheet('spr_abc')
        ->sheet('Leads')
        ->connection('google-sa')
        ->mode(SheetsMode::Append)
        ->headersMode(SheetsHeaders::WriteIfEmpty)
        ->keyColumn('A', Map::meta('submission.reference'))
        ->toEndpointConfig();

    $lookupResult = $driver->attempt(new DeliveryContext(
        delivery: $delivery,
        endpoint: $appendConfig,
        snapshot: $snapshot,
        attemptNumber: 2,
        previousOutcomeUncertain: true,
        connection: $credentials,
    ));
    expect($lookupResult->isSuccess())->toBeTrue()
        ->and($lookupResult->externalId)->toBe('Leads!A3')
        ->and(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], ':append')))->toBeEmpty();

    // 2. Upsert updates row 3 via PUT with RAW valueInputOption.
    $requests = [];
    $upsertConfig = Destination::googleSheets('sheets-ep')
        ->spreadsheet('spr_abc')
        ->sheet('Leads')
        ->connection('google-sa')
        ->mode(SheetsMode::Upsert)
        ->headersMode(SheetsHeaders::WriteIfEmpty)
        ->keyColumn('A', Map::meta('submission.reference'))
        ->toEndpointConfig();

    $upsertResult = $driver->attempt(new DeliveryContext(
        delivery: $delivery,
        endpoint: $upsertConfig,
        snapshot: $snapshot,
        attemptNumber: 1,
        previousOutcomeUncertain: false,
        connection: $credentials,
    ));
    $putRequests = array_values(array_filter($requests, static fn (array $r): bool => $r['method'] === 'PUT'));
    expect($upsertResult->isSuccess())->toBeTrue()
        ->and($upsertResult->externalId)->toBe('Leads!A3:B3')
        ->and($putRequests)->toHaveCount(1)
        ->and($putRequests[0]['url'])->toContain('valueInputOption=RAW');
});

it('escapes Slack mrkdwn, splits sections > 10 fields, disables on no_service, and enforces ThrottlesDestination', function (): void {
    e03dmBindPublicDns();

    expect(SlackMrkdwnEscaper::escape('<b>Tom & Jerry</b>'))->toBe('&lt;b&gt;Tom &amp; Jerry&lt;/b&gt;');
    expect(SlackMrkdwnEscaper::escapeAndTruncate('hello&world', 7))->not->toMatch('/&(?:a|am|amp)?$/');

    $fields = [];
    for ($i = 1; $i <= 12; $i++) {
        $fields["Field {$i}"] = "Val {$i} <tag> & more";
    }
    $builder = new SlackBlockKitBuilder;
    $payload = $builder->build('Lead Alert', $fields, 'Evil', 'javascript:alert(1)');
    $sections = array_values(array_filter($payload['blocks'], static fn (array $b): bool => ($b['type'] ?? null) === 'section'));

    expect($sections)->toHaveCount(2)
        ->and($sections[0]['fields'])->toHaveCount(10)
        ->and($sections[1]['fields'])->toHaveCount(2)
        ->and((string) $sections[0]['fields'][0]['text'])->toContain('&lt;tag&gt; &amp; more')
        ->and(array_filter($payload['blocks'], static fn (array $b): bool => ($b['type'] ?? null) === 'context'))->toBeEmpty();

    Http::fake([
        'https://hooks.slack.com/*' => Http::response('no_service', 404),
    ]);

    $endpoint = e03dmCreateEndpoint([
        'key' => 'slack-ep',
        'driver' => 'slack',
        'url' => 'https://hooks.slack.com/services/T123/B456/SECRET',
    ]);
    $delivery = e03dmCreateDelivery($endpoint, ['request_body' => json_encode($payload, JSON_THROW_ON_ERROR)]);
    $slackDriver = app(SlackDestinationDriver::class);
    $result = $slackDriver->attempt(new DeliveryContext(
        delivery: $delivery,
        endpoint: Destination::slack('slack-ep')->webhookUrl('https://hooks.slack.com/services/T123/B456/SECRET')->toEndpointConfig(),
        snapshot: new DeliverySnapshot('POST', 'https://hooks.slack.com/services/T1…/B4…/****', json_encode($payload, JSON_THROW_ON_ERROR)),
        attemptNumber: 1,
        previousOutcomeUncertain: false,
    ));

    expect($result->outcome)->toBe(AttemptOutcome::Permanent)
        ->and($result->errorCode)->toBe('no_service')
        ->and($result->disableEndpoint)->toBeTrue()
        ->and($result->disableReason)->toBe('provider_revoked');

    // ThrottlesDestination allows 1 Slack delivery per second and releases the second job.
    $throttle = new ThrottlesDestination($delivery->id);
    $job1 = new class
    {
        public ?int $releasedFor = null;

        public function release(int $delay = 0): void
        {
            $this->releasedFor = $delay;
        }
    };
    $job2 = new class
    {
        public ?int $releasedFor = null;

        public function release(int $delay = 0): void
        {
            $this->releasedFor = $delay;
        }
    };

    $ran = 0;
    $throttle->handle($job1, static function () use (&$ran): void {
        $ran++;
    });
    $throttle->handle($job2, static function () use (&$ran): void {
        $ran++;
    });

    expect($ran)->toBe(1)
        ->and($job1->releasedFor)->toBeNull()
        ->and($job2->releasedFor)->toBeGreaterThanOrEqual(1);
});

it('builds Teams Workflows Adaptive Card v1.4, trims payloads > 27 KB, and rejects retired O365 connector URLs with teams_connector_retired', function (): void {
    e03dmBindPublicDns();

    $cardBuilder = new TeamsAdaptiveCardBuilder;
    $card = $cardBuilder->build('New Submission', ['Name' => 'Alice *Admin*'], 'Open', 'https://app.example.com/1');
    expect($card['type'])->toBe('message')
        ->and($card['attachments'][0]['content']['type'])->toBe('AdaptiveCard')
        ->and($card['attachments'][0]['content']['version'])->toBe('1.4')
        ->and($card['attachments'][0]['content']['body'][1]['facts'][0]['value'])->toBe('Alice \\*Admin\\*');

    // Trims oversized facts to stay <= 27,648 bytes with a "+N more fields" notice.
    $largeFacts = [];
    for ($i = 1; $i <= 40; $i++) {
        $largeFacts["Field {$i}"] = str_repeat('x', 1000);
    }
    $trimmedEncoded = $cardBuilder->buildEncoded('Huge Form', $largeFacts);
    expect(strlen($trimmedEncoded))->toBeLessThanOrEqual(TeamsAdaptiveCardBuilder::DEFAULT_MAX_BODY_BYTES)
        ->and($trimmedEncoded)->toContain('more fields, open the submission to view');

    // Retired Office 365 Connector URLs fail with teams_connector_retired.
    $validator = new TeamsUrlValidator;
    $retiredUrls = [
        'https://contoso.webhook.office.com/webhookb2/abc/IncomingWebhook/def/ghi',
        'https://outlook.office.com/webhook/abc/IncomingWebhook/def/ghi',
        'https://outlook.office365.com/webhook/abc',
    ];
    foreach ($retiredUrls as $retired) {
        try {
            $validator->validate($retired);
            $this->fail("Expected TeamsConnectorRetired exception for [{$retired}].");
        } catch (InvalidDestinationConfigException $exception) {
            expect($exception->errorCode)->toBe(FormErrorCode::TeamsConnectorRetired->value);
        }
    }

    // Valid Workflows URL passes; spoofed suffix host fails.
    $validUrl = 'https://prod-01.westus.logic.azure.com:443/workflows/abc/triggers/manual/paths/invoke?api-version=2016-06-01&sig=xyz';
    expect($validator->validate($validUrl))->toStartWith('https://prod-01.westus.logic.azure.com:443/workflows/');
    expect(static fn () => $validator->validate('https://evil-logic.azure.com/workflows/abc'))
        ->toThrow(InvalidDestinationConfigException::class);

    // Driver attempt disables endpoint if a retired connector URL is present at runtime.
    $endpoint = e03dmCreateEndpoint(['key' => 'teams-old', 'driver' => 'teams']);
    $delivery = e03dmCreateDelivery($endpoint, ['request_body' => $trimmedEncoded]);
    $teamsDriver = app(TeamsDestinationDriver::class);
    $result = $teamsDriver->attempt(new DeliveryContext(
        delivery: $delivery,
        endpoint: Destination::teams('teams-old')->workflowUrl($retiredUrls[0])->toEndpointConfig(),
        snapshot: new DeliverySnapshot('POST', 'https://contoso.webhook.office.com/****', $trimmedEncoded),
        attemptNumber: 1,
        previousOutcomeUncertain: false,
    ));
    expect($result->errorCode)->toBe(FormErrorCode::TeamsConnectorRetired->value)
        ->and($result->disableEndpoint)->toBeTrue()
        ->and($result->disableReason)->toBe('teams_connector_retired');
});

it('signs RS256 service-account JWTs and performs double-checked lock refresh with a single HTTP call via GoogleConnectionProvider', function (): void {
    e03dmBindPublicDns();
    Event::fake([DestinationConnectionNeedsReauth::class]);

    $opensslOptions = [
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ];
    $bundledOpensslConf = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
    if (is_file($bundledOpensslConf)) {
        $opensslOptions['config'] = $bundledOpensslConf;
    }

    $keyPair = openssl_pkey_new($opensslOptions);
    if (! $keyPair instanceof OpenSSLAsymmetricKey) {
        $this->fail('Failed to generate test RSA key pair via openssl_pkey_new().');
    }

    $privateKey = '';
    openssl_pkey_export($keyPair, $privateKey, null, $opensslOptions);
    $details = openssl_pkey_get_details($keyPair);
    $publicKey = is_array($details) && is_string($details['key'] ?? null) ? $details['key'] : '';

    $issuedAt = 1_760_000_000;
    $provider = new GoogleConnectionProvider(app(DestinationHttpClientFactory::class), new CacheRepository(new ArrayStore));
    $jwt = $provider->buildServiceAccountJwt(
        clientEmail: 'forms@test-project.iam.gserviceaccount.com',
        privateKey: $privateKey,
        scopes: [GoogleConnectionProvider::SHEETS_SCOPE],
        issuedAt: $issuedAt,
    );

    $parts = explode('.', $jwt);
    expect($parts)->toHaveCount(3);

    $headerJson = base64_decode(strtr($parts[0], '-_', '+/'), true);
    $claimsJson = base64_decode(strtr($parts[1], '-_', '+/'), true);
    $signature = base64_decode(strtr($parts[2], '-_', '+/'), true);
    $header = is_string($headerJson) ? json_decode($headerJson, true) : null;
    $claims = is_string($claimsJson) ? json_decode($claimsJson, true) : null;

    expect($header)->toBe(['alg' => 'RS256', 'typ' => 'JWT'])
        ->and($claims['iss'] ?? null)->toBe('forms@test-project.iam.gserviceaccount.com')
        ->and($claims['aud'] ?? null)->toBe(GoogleConnectionProvider::TOKEN_URL)
        ->and($claims['exp'] ?? null)->toBe($issuedAt + 3600)
        ->and(is_string($signature) && openssl_verify("{$parts[0]}.{$parts[1]}", $signature, $publicKey, OPENSSL_ALGO_SHA256) === 1)->toBeTrue();

    // Concurrent lock refresh: simulate worker A winning the race right before worker B enters the lock body.
    Http::fake([
        GoogleConnectionProvider::TOKEN_URL => Http::response([
            'access_token' => 'tok_fresh_from_worker_a',
            'expires_in' => 3600,
        ], 200),
    ]);

    $connection = FormDestinationConnection::query()->create([
        'tenant_id' => 'tenant-a',
        'key' => 'google-sa',
        'driver' => 'google',
        'auth_type' => 'service_account',
        'credentials' => [
            'client_email' => 'forms@test-project.iam.gserviceaccount.com',
            'private_key' => $privateKey,
        ],
        'access_token' => 'tok_expired',
        'token_expires_at' => CarbonImmutable::now('UTC')->subMinutes(10),
        'status' => 'active',
    ]);

    $staleWorkerA = FormDestinationConnection::query()->findOrFail($connection->id);
    $staleWorkerB = FormDestinationConnection::query()->findOrFail($connection->id);
    $lockNames = [];
    $didRace = false;

    $raceStore = new class($lockNames, $didRace, $provider, $staleWorkerA) extends ArrayStore
    {
        /**
         * @param  list<string>  $names
         */
        public function __construct(
            private array &$names,
            private bool &$didRace,
            private readonly GoogleConnectionProvider $workerAProvider,
            private readonly FormDestinationConnection $workerAConnection,
        ) {
            parent::__construct();
        }

        public function lock($name, $seconds = 0, $owner = null)
        {
            $this->names[] = (string) $name;
            if (! $this->didRace) {
                $this->didRace = true;
                $this->workerAProvider->refresh($this->workerAConnection);
            }

            return parent::lock($name, $seconds, $owner);
        }
    };

    $workerBProvider = new GoogleConnectionProvider(app(DestinationHttpClientFactory::class), new CacheRepository($raceStore));
    $resultB = $workerBProvider->refresh($staleWorkerB);

    expect($lockNames)->toBe(["fb-conn:{$connection->id}:refresh"])
        ->and($resultB->access_token)->toBe('tok_fresh_from_worker_a');
    Http::assertSentCount(1);
});

it('handles claim, in-progress, encrypted complete, fingerprint mismatch, release, stale recovery, and prune via DatabaseIdempotencyStore', function (): void {
    config()->set('form-builder.security.idempotency_store', 'database');

    $store = new DatabaseIdempotencyStore(retentionHours: 24, lockSeconds: 60);
    $key = new IdempotencyKey(tenantId: 'tenant-a', formKey: 'contact', key: 'idem-001', ownerKey: 'user:42');
    $fpA = hash('sha256', 'payload-a');
    $fpB = hash('sha256', 'payload-b');

    // Initial claim succeeds; duplicate while processing returns in_progress; different fingerprint returns mismatch.
    expect($store->claim($key, $fpA)->isClaimed())->toBeTrue()
        ->and($store->claim($key, $fpA)->isInProgress())->toBeTrue()
        ->and($store->claim($key, $fpB)->isMismatch())->toBeTrue();

    // Release clears non-completed record so re-claim succeeds.
    $store->release($key);
    expect($store->claim($key, $fpA)->isClaimed())->toBeTrue();

    // Complete persists encrypted response_body; subsequent claim returns completed StoredResponse; release won't delete completed.
    $response = new StoredResponse(status: 201, body: ['reference' => 'FB-99', 'secret' => 'alice@example.test'], submissionId: '01SUB99');
    $store->complete($key, $response, '01SUB99');

    $rawRow = DB::table('form_idempotency_records')->where('scope_hash', $key->scopeHash)->first();
    $rawBody = is_object($rawRow) && property_exists($rawRow, 'response_body') ? (string) $rawRow->response_body : '';
    expect($rawBody)->not->toContain('alice@example.test')
        ->and(json_decode(Crypt::decryptString($rawBody), true))->toBe($response->body);

    $completedClaim = $store->claim($key, $fpA);
    expect($completedClaim->isCompleted())->toBeTrue()
        ->and($completedClaim->response?->status)->toBe(201)
        ->and($completedClaim->response?->body)->toBe($response->body)
        ->and($completedClaim->submissionId)->toBe('01SUB99');

    $store->release($key);
    expect(FormIdempotencyRecord::query()->where('scope_hash', $key->scopeHash)->exists())->toBeTrue();

    // Stale processing lock is reclaimed atomically for crash recovery.
    $staleKey = new IdempotencyKey(tenantId: 'tenant-a', formKey: 'contact', key: 'idem-stale', ownerKey: 'user:42');
    expect($store->claim($staleKey, $fpA)->isClaimed())->toBeTrue();
    DB::table('form_idempotency_records')->where('scope_hash', $staleKey->scopeHash)->update([
        'locked_until' => CarbonImmutable::now('UTC')->subSeconds(10)->toDateTimeString(),
    ]);
    expect($store->claim($staleKey, $fpA)->isClaimed())->toBeTrue();

    // PruneDraftsCommand deletes expired idempotency records while preserving active ones.
    $expiredKey = new IdempotencyKey(tenantId: 'tenant-a', formKey: 'contact', key: 'idem-expired', ownerKey: 'user:42');
    $store->claim($expiredKey, $fpA);
    DB::table('form_idempotency_records')->where('scope_hash', $expiredKey->scopeHash)->update([
        'expires_at' => CarbonImmutable::now('UTC')->subMinute()->toDateTimeString(),
    ]);

    expect(Artisan::call(PruneDraftsCommand::class))->toBe(Command::SUCCESS);
    expect(FormIdempotencyRecord::query()->where('scope_hash', $expiredKey->scopeHash)->exists())->toBeFalse()
        ->and(FormIdempotencyRecord::query()->where('scope_hash', $key->scopeHash)->exists())->toBeTrue();
});

it('serves signed GET /files/{token} with security headers and enforces invalid/traversal, E06 erasure 404, and E08 non-clean 403', function (): void {
    Storage::fake('local');
    Storage::disk('local')->put('uploads/report.txt', 'hello-secure-file');

    $token = e03dmFileToken('local', 'uploads/report.txt');
    $expires = CarbonImmutable::now('UTC')->addMinutes(30);

    $activeSub = FormSubmission::query()->create([
        'reference' => 'FB-FILE-1',
        'form_key' => 'e03-dm-privacy-form',
        'form_version' => 1,
        'schema_hash' => 'hash_1',
        'status' => 'submitted',
        'processing_status' => 'processed',
        'payload' => ['name' => 'Active'],
        'submitted_at' => CarbonImmutable::now('UTC'),
    ]);

    $validUrl = URL::temporarySignedRoute('form-builder.files.download', $expires, [
        'token' => $token,
        'submission_id' => $activeSub->id,
    ]);

    $ok = $this->get($validUrl);
    $ok->assertOk()
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect((string) $ok->headers->get('Cache-Control'))->toContain('no-store')
        ->and((string) $ok->headers->get('Content-Disposition'))->toContain('attachment;')
        ->and((string) $ok->headers->get('Content-Disposition'))->toContain('report.txt');

    // Unsigned URL and traversal/invalid tokens are rejected with 403.
    $this->get('/_form-builder/files/'.$token)->assertForbidden();
    foreach ([e03dmFileToken('local', '../secret.env'), e03dmFileToken('local', '/etc/passwd'), 'not!valid!token'] as $badToken) {
        $badUrl = URL::temporarySignedRoute('form-builder.files.download', $expires, ['token' => $badToken]);
        $this->get($badUrl)->assertForbidden();
    }

    // E06 erasure: anonymised submission returns 404.
    $anonymisedSub = FormSubmission::query()->create([
        'reference' => 'FB-FILE-ANON',
        'form_key' => 'e03-dm-privacy-form',
        'form_version' => 1,
        'schema_hash' => 'hash_1',
        'status' => 'submitted',
        'processing_status' => 'processed',
        'payload' => [],
        'submitted_at' => CarbonImmutable::now('UTC'),
        'anonymised_at' => CarbonImmutable::now('UTC'),
    ]);
    $anonUrl = URL::temporarySignedRoute('form-builder.files.download', $expires, [
        'token' => $token,
        'submission_id' => $anonymisedSub->id,
    ]);
    $this->get($anonUrl)->assertNotFound();

    // E06 erasure: soft-deleted submission returns 404.
    $deletedSub = FormSubmission::query()->create([
        'reference' => 'FB-FILE-DEL',
        'form_key' => 'e03-dm-privacy-form',
        'form_version' => 1,
        'schema_hash' => 'hash_1',
        'status' => 'submitted',
        'processing_status' => 'processed',
        'payload' => [],
        'submitted_at' => CarbonImmutable::now('UTC'),
    ]);
    $deletedSub->delete();
    $delUrl = URL::temporarySignedRoute('form-builder.files.download', $expires, [
        'token' => $token,
        'submission_id' => $deletedSub->id,
    ]);
    $this->get($delUrl)->assertNotFound();

    // E08 non-clean scan blocks with 403; clean scan allows 200.
    $upload = TempUpload::query()->create([
        'token_hash' => hash('sha256', 'tok-file-scan'),
        'form_key' => 'e03-dm-privacy-form',
        'field_path' => 'attachment',
        'owner_key_hash' => hash('sha256', 'user:1'),
        'status' => TempUploadStatus::Infected,
        'disk' => 'local',
        'path' => 'uploads/report.txt',
        'original_name' => 'report.txt',
        'size' => 17,
        'scan_status' => ScanStatus::Infected->value,
        'expires_at' => $expires,
    ]);
    $this->get($validUrl)->assertForbidden();

    $upload->status = TempUploadStatus::Clean;
    $upload->scan_status = ScanStatus::Clean->value;
    $upload->save();
    $this->get($validUrl)->assertOk();
});

it('gates admin /integrations/* routes behind admin.enabled, Gate abilities, tenant isolation, audited ?unmasked=1, and 409 endpoint_config_managed', function (): void {
    // Default config has admin.enabled = false -> 404.
    expect(config('form-builder.admin.enabled'))->toBeFalse();
    $this->getJson('/form-builder/admin/integrations/deliveries')->assertNotFound();
    $this->getJson('/form-builder/admin/integrations/endpoints')->assertNotFound();
    $this->getJson('/form-builder/admin/integrations/connections')->assertNotFound();

    e03dmConfigureHeaderTenantResolver();
    config()->set('form-builder.admin.enabled', true);
    config()->set('form-builder.integrations.enabled', true);
    Event::fake([
        DestinationEndpointDisabled::class,
        DestinationEndpointReenabled::class,
        DestinationConnectionRevoked::class,
    ]);

    $viewer = TestUser::query()->create(['name' => 'Viewer', 'email' => 'viewer-int@test.local']);
    $admin = TestUser::query()->create(['name' => 'Admin', 'email' => 'admin-int@test.local']);

    $connection = FormDestinationConnection::query()->create([
        'tenant_id' => 'tenant-a',
        'key' => 'google-main',
        'driver' => 'google',
        'auth_type' => 'service_account',
        'access_token' => 'secret-access-token',
        'status' => 'active',
    ]);
    $dbEndpoint = e03dmCreateEndpoint(['key' => 'db-hook', 'source' => 'database', 'connection_id' => $connection->id]);
    $configEndpoint = e03dmCreateEndpoint(['key' => 'cfg-hook', 'source' => 'config']);
    $delivery = e03dmCreateDelivery($dbEndpoint, [
        'request_body' => json_encode(['event' => 'submission.created', 'data' => ['email' => 'secret-user@example.test']], JSON_THROW_ON_ERROR),
    ]);
    FormWebhookDeliveryAttempt::query()->create([
        'tenant_id' => 'tenant-a',
        'delivery_id' => $delivery->id,
        'attempt_number' => 1,
        'started_at' => CarbonImmutable::now('UTC'),
        'duration_ms' => 42,
        'outcome' => AttemptOutcome::Success,
        'http_status' => 200,
        'response_excerpt' => '{"upstream":"raw-response-body"}',
    ]);

    $restoreRoutes = e03dmMountAdminRoutes(app('router'));
    try {
        // Unauthenticated -> 401.
        $this->withHeader('X-Tenant-ID', 'tenant-a')
            ->getJson('/form-builder/admin/integrations/deliveries')
            ->assertUnauthorized();

        // Missing abilities -> 403 missing_ability.
        $this->actingAs($viewer)->withHeader('X-Tenant-ID', 'tenant-a')
            ->getJson('/form-builder/admin/integrations/deliveries')
            ->assertForbidden()
            ->assertJsonPath('code', FormErrorCode::MissingAbility->value);

        Gate::define('form-builder.integrations.view', static fn (): bool => true);
        Gate::define('form-builder.integrations.replay', static fn (TestUser $u): bool => $u->id === $admin->id);
        Gate::define('form-builder.integrations.manage', static fn (TestUser $u): bool => $u->id === $admin->id);

        // Cross-tenant isolation -> 404.
        $this->actingAs($admin)->withHeader('X-Tenant-ID', 'tenant-b')
            ->getJson("/form-builder/admin/integrations/deliveries/{$delivery->id}")
            ->assertNotFound();
        $this->actingAs($admin)->withHeader('X-Tenant-ID', 'tenant-b')
            ->postJson("/form-builder/admin/integrations/endpoints/{$dbEndpoint->id}/rotate-secret")
            ->assertNotFound();
        $this->actingAs($admin)->withHeader('X-Tenant-ID', 'tenant-b')
            ->postJson("/form-builder/admin/integrations/connections/{$connection->id}/revoke")
            ->assertNotFound();

        // Masked view works for viewer without X-Form-Context-Token; ?unmasked=1 requires manage ability.
        $this->actingAs($viewer)->withHeader('X-Tenant-ID', 'tenant-a')
            ->getJson("/form-builder/admin/integrations/deliveries/{$delivery->id}")
            ->assertOk()
            ->assertJsonPath('unmasked', false)
            ->assertJsonPath('data.requestBody.data.email', Redactor::MASK)
            ->assertJsonPath('attempts.0.responseExcerpt', null);

        $this->actingAs($viewer)->withHeader('X-Tenant-ID', 'tenant-a')
            ->getJson("/form-builder/admin/integrations/deliveries/{$delivery->id}?unmasked=1")
            ->assertForbidden()
            ->assertJsonPath('code', FormErrorCode::MissingAbility->value);

        // ?unmasked=1 for manage user returns raw payload + writes E06 FormFieldAccessLog (delivery_unmasked).
        $this->actingAs($admin)->withHeader('X-Tenant-ID', 'tenant-a')
            ->getJson("/form-builder/admin/integrations/deliveries/{$delivery->id}?unmasked=1&reason=Investigating%20webhook")
            ->assertOk()
            ->assertJsonPath('unmasked', true)
            ->assertJsonPath('data.requestBody.data.email', 'secret-user@example.test')
            ->assertJsonPath('attempts.0.responseExcerpt', '{"upstream":"raw-response-body"}');

        expect(FormFieldAccessLog::query()
            ->where('action', 'delivery_unmasked')
            ->where('submission_id', $delivery->submission_id)
            ->where('viewer_id', (string) $admin->id)
            ->count())->toBe(1);

        // Config-managed endpoint rotation returns 409 endpoint_config_managed; DB endpoint rotates and masks secret.
        $this->actingAs($admin)->withHeader('X-Tenant-ID', 'tenant-a')
            ->postJson("/form-builder/admin/integrations/endpoints/{$configEndpoint->id}/rotate-secret")
            ->assertStatus(409)
            ->assertJsonPath('code', FormErrorCode::EndpointConfigManaged->value);

        $rotatedResp = $this->actingAs($admin)->withHeader('X-Tenant-ID', 'tenant-a')
            ->postJson("/form-builder/admin/integrations/endpoints/{$dbEndpoint->id}/rotate-secret", ['overlap_hours' => 12]);
        $rotatedResp->assertOk()
            ->assertJsonPath('data.rotated', true);
        $dbEndpoint->refresh();
        expect($rotatedResp->getContent())->not->toContain((string) $dbEndpoint->secret)
            ->and($dbEndpoint->previous_secret)->toBe('whsec_initial_secret');

        // Disable, enable, preview, and revoke connection.
        $this->actingAs($admin)->withHeader('X-Tenant-ID', 'tenant-a')
            ->postJson("/form-builder/admin/integrations/endpoints/{$dbEndpoint->id}/disable", ['reason' => 'maintenance'])
            ->assertOk()
            ->assertJsonPath('data.health', 'disabled');
        $this->actingAs($admin)->withHeader('X-Tenant-ID', 'tenant-a')
            ->postJson("/form-builder/admin/integrations/endpoints/{$dbEndpoint->id}/enable")
            ->assertOk()
            ->assertJsonPath('data.health', 'healthy');
        $this->actingAs($admin)->withHeader('X-Tenant-ID', 'tenant-a')
            ->postJson("/form-builder/admin/integrations/endpoints/{$dbEndpoint->id}/preview", [
                'mapping' => ['Name' => ['source' => 'field', 'path' => 'name', 'transforms' => [['upper']]]],
                'data' => ['name' => 'alice'],
            ])
            ->assertOk()
            ->assertJsonPath('mapped.Name', 'ALICE');

        $this->actingAs($admin)->withHeader('X-Tenant-ID', 'tenant-a')
            ->postJson("/form-builder/admin/integrations/connections/{$connection->id}/revoke")
            ->assertOk()
            ->assertJsonPath('data.status', 'revoked');
        expect($connection->fresh()?->access_token)->toBeNull()
            ->and($dbEndpoint->fresh()?->enabled)->toBeFalse();
    } finally {
        $restoreRoutes();
    }
});

it('integrates E03 privacy resources, DsrService recipients.json, and zero-PII SubjectDataErased submission.erased webhooks', function (): void {
    Queue::fake();
    Storage::fake('local');
    config()->set('form-builder.integrations.enabled', true);
    config()->set('form-builder.privacy.dsr.zip_encryption', false);
    e03dmBindPublicDns();

    FormBuilder::register(E03DmPrivacyForm::class);

    // All 3 E03 privacy resources are registered for DSR and retention.
    $subjectResources = Privacy::subjectResources();
    $retainableResources = Privacy::retainableResources();
    foreach ([
        WebhookDeliveriesPrivacyResource::RESOURCE_NAME,
        WebhookDeliveryAttemptsPrivacyResource::RESOURCE_NAME,
        IdempotencyRecordsPrivacyResource::RESOURCE_NAME,
    ] as $resourceName) {
        expect($subjectResources)->toHaveKey($resourceName)
            ->and($retainableResources)->toHaveKey($resourceName);
    }

    $email = 'dsr-e03@example.test';
    $user = TestUser::query()->create(['name' => 'DSR Subject', 'email' => $email]);
    $submission = app(SubmissionStore::class)->record(
        form: new E03DmPrivacyForm,
        values: ['email' => $email, 'name' => 'DSR Subject'],
        submitter: $user,
        tenantId: 'tenant-a',
    );

    $crmEp = e03dmCreateEndpoint(['key' => 'crm', 'driver' => 'webhook', 'tenant_id' => 'tenant-a']);
    $slackEp = e03dmCreateEndpoint(['key' => 'ops', 'driver' => 'slack', 'tenant_id' => 'tenant-a']);
    $otherTenantEp = e03dmCreateEndpoint(['key' => 'crm', 'driver' => 'webhook', 'tenant_id' => 'tenant-b']);

    $t1 = CarbonImmutable::parse('2026-12-19T08:00:00Z');
    $t2 = CarbonImmutable::parse('2026-12-20T09:30:00Z');
    $del1 = e03dmCreateDelivery($crmEp, ['submission_id' => $submission->id, 'status' => 'succeeded', 'completed_at' => $t1]);
    e03dmCreateDelivery($crmEp, ['submission_id' => $submission->id, 'status' => 'succeeded', 'completed_at' => $t2]);
    e03dmCreateDelivery($slackEp, ['submission_id' => $submission->id, 'status' => 'succeeded', 'completed_at' => $t1]);
    e03dmCreateDelivery($crmEp, ['submission_id' => $submission->id, 'status' => 'failed', 'completed_at' => $t2]);
    e03dmCreateDelivery($otherTenantEp, ['submission_id' => $submission->id, 'tenant_id' => 'tenant-b', 'status' => 'succeeded', 'completed_at' => $t2]);

    $attempt = FormWebhookDeliveryAttempt::query()->create([
        'tenant_id' => 'tenant-a',
        'delivery_id' => $del1->id,
        'attempt_number' => 1,
        'started_at' => $t1,
        'duration_ms' => 15,
        'outcome' => AttemptOutcome::Success,
        'http_status' => 200,
        'response_headers' => ['content-type' => 'application/json'],
        'response_excerpt' => "echo {$email}",
    ]);

    $idemKey = new IdempotencyKey(tenantId: 'tenant-a', formKey: 'e03-dm-privacy-form', key: 'idem-dsr-1', ownerKey: 'user:'.$user->id);
    $idemStore = new DatabaseIdempotencyStore;
    $idemStore->claim($idemKey, hash('sha256', 'req'));
    $idemStore->complete($idemKey, new StoredResponse(201, ['email' => $email], $submission->id), $submission->id);

    $identity = SubjectIdentity::make('tenant-a')->email($email)->user($user);
    $dsr = app(DsrService::class);

    // 1. Export includes recipients.json and sanitized E03 resource JSONs without bodies/secrets.
    $exportReq = $dsr->create(DsrType::Access, $identity, new DsrVerification(VerificationMethod::AuthenticatedAccount), tenantId: 'tenant-a');
    $exported = $dsr->export($exportReq);
    expect($exported->status)->toBe(DsrStatus::Completed)
        ->and($exported->export_path)->not->toBeNull();

    $zip = new ZipArchive;
    expect($zip->open(Storage::disk('local')->path((string) $exported->export_path)))->toBeTrue();
    $recipientsRaw = $zip->getFromName('recipients.json');
    $deliveryExport = $zip->getFromName("webhook_deliveries/{$del1->id}.json");
    $attemptExport = $zip->getFromName("webhook_delivery_attempts/{$attempt->id}.json");
    $idemRecord = FormIdempotencyRecord::query()->where('scope_hash', $idemKey->scopeHash)->firstOrFail();
    $idemExport = $zip->getFromName("idempotency_records/{$idemRecord->id}.json");
    $zip->close();

    $recipients = is_string($recipientsRaw) ? json_decode($recipientsRaw, true, 512, JSON_THROW_ON_ERROR) : [];
    expect($recipients)->toHaveCount(2)
        ->and($recipients[0]['endpointKey'])->toBe('crm')
        ->and($recipients[0]['driver'])->toBe('webhook')
        ->and($recipients[0]['deliveries'])->toBe(2)
        ->and($recipients[0]['lastDeliveredAt'])->toBe($t2->toIso8601String())
        ->and($recipients[1]['endpointKey'])->toBe('ops')
        ->and($recipients[1]['driver'])->toBe('slack')
        ->and($recipients[1]['deliveries'])->toBe(1);

    expect((string) $deliveryExport)->not->toContain($email)->not->toContain('request_body')->not->toContain('scope_hash')
        ->and((string) $attemptExport)->not->toContain($email)->not->toContain('response_excerpt')
        ->and((string) $idemExport)->not->toContain($email)->not->toContain('response_body')->not->toContain('idempotency_key');

    // 2. Dry-run & execute populate recipients, anonymise all 3 E03 resources, and emit zero-PII submission.erased webhook.
    $eraseReq = $dsr->create(DsrType::Erasure, $identity, new DsrVerification(VerificationMethod::AuthenticatedAccount), tenantId: 'tenant-a');
    $report = $dsr->dryRun($eraseReq);
    expect($report->recipients)->toBe($recipients);

    $completed = $dsr->execute($eraseReq->fresh() ?? $eraseReq, $report->hash);
    expect($completed->status)->toBe(DsrStatus::Completed)
        ->and($completed->result['recipients'] ?? null)->toBe($recipients);

    $del1->refresh();
    $attempt->refresh();
    $idemRecord->refresh();
    expect($del1->request_body)->toBeNull()
        ->and($del1->request_headers)->toBeNull()
        ->and($del1->payload_bytes)->toBe(0)
        ->and($attempt->response_excerpt)->toBeNull()
        ->and($attempt->response_headers)->toBeNull()
        ->and($idemRecord->response_body)->toBeNull()
        ->and($idemRecord->owner_key)->toBe('anonymised');

    $erasedDelivery = FormWebhookDelivery::query()
        ->where('event', DestinationEvent::SubmissionErased->value)
        ->where('submission_id', $submission->id)
        ->where('tenant_id', 'tenant-a')
        ->first();
    expect($erasedDelivery)->toBeInstanceOf(FormWebhookDelivery::class);
    $erasedBody = (string) $erasedDelivery?->request_body;
    $erasedPayload = json_decode($erasedBody, true, 512, JSON_THROW_ON_ERROR);
    expect($erasedBody)->not->toContain($email)
        ->and($erasedPayload['event'] ?? null)->toBe(DestinationEvent::SubmissionErased->value)
        ->and($erasedPayload)->not->toHaveKey('data')
        ->and($erasedPayload)->not->toHaveKey('files')
        ->and($erasedPayload)->not->toHaveKey('excluded_fields');
});

it('keeps legacy WebhookDestinationDriver sha256= signatures intact alongside E03 OutboundWebhookDriver', function (): void {
    e03dmBindPublicDns();

    $capturedLegacyHeader = null;
    $capturedLegacyTs = null;
    $capturedLegacyBody = '';

    Http::fake(static function (HttpClientRequest $request) use (&$capturedLegacyHeader, &$capturedLegacyTs, &$capturedLegacyBody) {
        $capturedLegacyHeader = $request->header('X-Form-Builder-Signature')[0] ?? null;
        $capturedLegacyTs = $request->header('X-Form-Builder-Timestamp')[0] ?? null;
        $capturedLegacyBody = $request->body();

        return Http::response(['ok' => true], 200);
    });

    $legacyDriver = FormBuilder::destinationDriver('webhook');
    expect($legacyDriver)->toBeInstanceOf(WebhookDestinationDriver::class);
    expect(app(DestinationRegistry::class)->driver('webhook'))->toBeInstanceOf(OutboundWebhookDriver::class);

    $form = new E03DmMappingForm;
    $result = $legacyDriver->deliver($form, new DestinationPayload(
        formId: $form->id(),
        formClass: $form::class,
        formVersion: 1,
        data: ['email' => 'legacy@example.test'],
        changes: [],
        idempotencyKey: 'idem-legacy-1',
        ownerKey: 'user:1',
    ), [
        'url' => 'https://hooks.example.com/legacy',
        'secret' => 'whsec_legacy',
        'retries' => 0,
        'retry_delay_ms' => 0,
    ]);

    expect($result->ok)->toBeTrue()
        ->and($capturedLegacyHeader)->toBeString()->toStartWith('sha256=')
        ->and(WebhookDestinationDriver::verifySignature(
            $capturedLegacyBody,
            $capturedLegacyHeader,
            $capturedLegacyTs,
            'whsec_legacy',
            300,
            (int) $capturedLegacyTs,
        ))->toBeTrue();

    // FakeOutboundDestinationDriver works on DestinationRegistry without disturbing legacy DestinationManager.
    $fake = app(DestinationRegistry::class)->fake();
    expect($fake)->toBeInstanceOf(FakeOutboundDestinationDriver::class)
        ->and(FormBuilder::destinationDriver('webhook'))->toBeInstanceOf(WebhookDestinationDriver::class);
});
