<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Destinations\AttemptOutcome;
use Eidos\Forms\Destinations\Connections\ConnectionCredentials;
use Eidos\Forms\Destinations\Connections\ConnectionManager;
use Eidos\Forms\Destinations\DeliveryContext;
use Eidos\Forms\Destinations\DeliveryResponseClassifier;
use Eidos\Forms\Destinations\Destination;
use Eidos\Forms\Destinations\DestinationEvent;
use Eidos\Forms\Destinations\DestinationHttpClientFactory;
use Eidos\Forms\Destinations\DestinationPayloadSnapshot;
use Eidos\Forms\Destinations\Drivers\HubSpotDestinationDriver;
use Eidos\Forms\Destinations\Drivers\SalesforceDestinationDriver;
use Eidos\Forms\Destinations\EndpointHealthTracker;
use Eidos\Forms\Destinations\Mapping\DestinationLinter;
use Eidos\Forms\Destinations\Mapping\Map;
use Eidos\Forms\Destinations\Models\FormDestinationConnection;
use Eidos\Forms\Destinations\Models\FormDestinationEndpoint;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Eidos\Forms\Exceptions\InvalidDestinationConfigException;
use Eidos\Forms\Exceptions\WebhookSecurityException;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Support\WebhookUrlGuard;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class W4FCrmLintForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-crm-lint';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/__w4f-crm-lint', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('email')->label('Email'),
            TextInput::make('company')->label('Company'),
            TextInput::make('segment')->label('Segment'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function w4fCrmHttpFactory(string $ip = '93.184.216.34'): DestinationHttpClientFactory
{
    return new DestinationHttpClientFactory(
        urlGuard: new WebhookUrlGuard(static fn (): array => [$ip]),
    );
}

/**
 * @param  array<string, mixed>  $connectionOverrides
 */
function w4fCreateCrmDelivery(string $driver, string $key, array $connectionOverrides = []): array
{
    /** @var FormDestinationConnection $connection */
    $connection = FormDestinationConnection::query()->create([
        'tenant_id' => null,
        'key' => $key.'-conn',
        'driver' => $driver,
        'source' => 'database',
        'auth_type' => 'oauth',
        'access_token' => 'secret-bearer-token-9999',
        'meta' => $driver === 'salesforce' ? ['instance_url' => 'https://acme.my.salesforce.com'] : [],
        'status' => 'active',
        ...$connectionOverrides,
    ]);

    /** @var FormDestinationEndpoint $endpoint */
    $endpoint = FormDestinationEndpoint::query()->create([
        'tenant_id' => null,
        'key' => $key,
        'driver' => $driver,
        'source' => 'database',
        'connection_id' => $connection->id,
        'enabled' => true,
    ]);

    /** @var FormWebhookDelivery $delivery */
    $delivery = FormWebhookDelivery::query()->create([
        'tenant_id' => null,
        'endpoint_id' => $endpoint->id,
        'endpoint_key' => $endpoint->key,
        'driver' => $driver,
        'form_key' => 'w4f-crm-lint',
        'form_version' => 1,
        'submission_id' => (string) Str::ulid(),
        'submission_reference' => 'W4CR-0001',
        'event' => DestinationEvent::SubmissionCreated->value,
        'idempotency_key' => hash('sha256', (string) Str::ulid()),
        'status' => 'pending',
        'attempt_count' => 0,
        'max_attempts' => 5,
        'next_attempt_at' => CarbonImmutable::now('UTC'),
        'request_method' => 'POST',
        'request_target' => '/crm',
        'request_body' => '{}',
        'request_body_sha256' => hash('sha256', '{}'),
        'payload_bytes' => 2,
        'triggered_by' => 'system',
    ]);

    return [$connection, $endpoint, $delivery];
}

it('builds HubSpot batch upsert snapshots, handles DAILY 429 deferral, and scrubs errors', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 20:00:00 UTC'));
    config()->set('form-builder.integrations.retry.max_window_hours', 72);

    try {
        [$connection, , $delivery] = w4fCreateCrmDelivery('hubspot', 'hs-contacts');
        $driver = new HubSpotDestinationDriver(
            httpFactory: w4fCrmHttpFactory(),
            classifier: new DeliveryResponseClassifier,
            connectionManager: app(ConnectionManager::class),
        );

        $endpointConfig = Destination::hubspot('hs-contacts')
            ->connection($connection->key)
            ->option('object', 'contacts')
            ->option('id_property', 'email')
            ->map([
                'email' => Map::field('email')->lower()->trim(),
                'company' => Map::field('company'),
            ])
            ->toEndpointConfig();

        $driver->validateConfig($endpointConfig);

        $payloadSnapshot = new DestinationPayloadSnapshot(
            event: DestinationEvent::SubmissionCreated,
            formKey: 'w4f-crm-lint',
            formVersion: 1,
            schemaHash: str_repeat('a', 64),
            data: ['email' => '  Alice@Example.test ', 'company' => 'Acme Ltd'],
        );

        $snapshot = $driver->buildSnapshot($payloadSnapshot, $endpointConfig);
        $decoded = $snapshot->decodedBody();

        expect($snapshot->method)->toBe('POST')
            ->and($snapshot->target)->toContain('/crm/objects/2026-09/contacts/batch/upsert')
            ->and($decoded['inputs'][0]['idProperty'] ?? null)->toBe('email')
            ->and($decoded['inputs'][0]['id'] ?? null)->toBe('alice@example.test')
            ->and($decoded['inputs'][0]['properties']['company'] ?? null)->toBe('Acme Ltd');

        $credentials = new ConnectionCredentials(
            connectionId: $connection->id,
            driver: 'hubspot',
            authType: 'api_key',
            accessToken: 'secret-bearer-token-9999',
        );

        // Success extracts results.0.id.
        Http::fake([
            'https://api.hubapi.com/*' => Http::sequence()
                ->push(['results' => [['id' => 'hs-contact-42']]], 200)
                ->push(['policyName' => 'DAILY', 'message' => 'Daily limit reached'], 429)
                ->push(['category' => 'VALIDATION_ERROR', 'message' => 'Bad token secret-bearer-token-9999 for alice@example.test'], 400),
        ]);

        $context = new DeliveryContext(
            delivery: $delivery,
            endpoint: $endpointConfig,
            snapshot: $snapshot,
            attemptNumber: 1,
            previousOutcomeUncertain: false,
            connection: $credentials,
            scrubStrings: ['alice@example.test'],
        );

        $ok = $driver->attempt($context);
        expect($ok->outcome)->toBe(AttemptOutcome::Success)
            ->and($ok->externalId)->toBe('hs-contact-42');

        // DAILY 429 defers until UTC midnight (4 hours = 14400s from 20:00 UTC).
        $daily = $driver->attempt($context);
        expect($daily->outcome)->toBe(AttemptOutcome::RateLimited)
            ->and($daily->httpStatus)->toBe(429)
            ->and($daily->errorCode)->toBe('hubspot_daily_limit')
            ->and($daily->retryAfterSeconds)->toBe(14_400);

        // 400 validation error scrubs bearer token and PII.
        $bad = $driver->attempt($context);
        expect($bad->outcome)->toBe(AttemptOutcome::Permanent)
            ->and($bad->errorCode)->toBe('hubspot_validation_error')
            ->and((string) $bad->errorMessage)->not->toContain('secret-bearer-token-9999')
            ->and((string) $bad->errorMessage)->not->toContain('alice@example.test')
            ->and((string) $bad->errorMessage)->toContain(Redactor::MASK);

        // Missing idProperty rejected unless createOnly()->allowDuplicates().
        $invalidConfig = Destination::hubspot('hs-no-id')
            ->connection($connection->key)
            ->option('object', 'contacts')
            ->toEndpointConfig();
        expect(static fn () => $driver->validateConfig($invalidConfig))
            ->toThrow(InvalidDestinationConfigException::class);

        Http::assertSent(static fn (HttpClientRequest $req): bool => str_contains($req->url(), '/crm/objects/2026-09/contacts/batch/upsert'));
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('warns in DestinationLinter on HubSpot idProperty=email combined with conditional mapping', function (): void {
    $linter = new DestinationLinter(httpFactory: w4fCrmHttpFactory());
    $form = W4FCrmLintForm::make();

    $conditional = Destination::hubspot('hs-warn')
        ->connection('hs-conn')
        ->option('object', 'contacts')
        ->option('id_property', 'email')
        ->map([
            'email' => Map::field('email'),
            'company' => Map::field('company')->when(Condition::equals('segment', 'enterprise')),
        ]);

    $warnings = $linter->lint($form, [$conditional]);
    $rules = array_column($warnings, 'rule');
    expect($rules)->toContain('hubspot_conditional_email_partial_upsert');

    $matched = array_values(array_filter($warnings, static fn (array $d): bool => $d['rule'] === 'hubspot_conditional_email_partial_upsert'));
    expect($matched[0]['severity'])->toBe('warning');

    // Custom id_property does NOT trigger the email partial-upsert warning.
    $safe = Destination::hubspot('hs-safe')
        ->connection('hs-conn')
        ->option('object', 'contacts')
        ->option('id_property', 'external_id')
        ->map([
            'email' => Map::field('email'),
            'company' => Map::field('company')->when(Condition::equals('segment', 'enterprise')),
        ]);

    $safeRules = array_column($linter->lint($form, [$safe]), 'rule');
    expect($safeRules)->not->toContain('hubspot_conditional_email_partial_upsert');
});

it('enforces the Salesforce instance_url allowlist against SSRF, bad ports, userinfo, and spoofed domains', function (string $url, bool $allowed): void {
    $factory = w4fCrmHttpFactory();

    if ($allowed) {
        $safe = SalesforceDestinationDriver::validateInstanceUrl($url, $factory);
        expect($safe['scheme'])->toBe('https')
            ->and($safe['port'])->toBe(443);

        return;
    }

    expect(static fn () => SalesforceDestinationDriver::validateInstanceUrl($url, $factory))
        ->toThrow(WebhookSecurityException::class);
})->with([
    ['https://acme.my.salesforce.com', true],
    ['https://acme--dev.sandbox.my.salesforce.com', true],
    ['https://na1.salesforce.com', true],
    ['http://acme.my.salesforce.com', false],
    ['https://127.0.0.1', false],
    ['https://10.0.0.1', false],
    ['https://169.254.169.254', false],
    ['https://acme.my.salesforce.com:8443', false],
    ['https://user:pass@acme.my.salesforce.com', false],
    ['https://evil.example', false],
    ['https://salesforce.com.evil.example', false],
    ['https://acme.my.salesforce.com/services/data', false],
    ['https://acme.my.salesforce.com?foo=bar', false],
]);

it('handles Salesforce Sforce-Limit-Info >= 0.9 pause and HTTP 300 ambiguous external IDs', function (): void {
    config()->set('form-builder.integrations.drivers.salesforce.pause_at_usage_ratio', 0.9);

    [$connection, , $delivery] = w4fCreateCrmDelivery('salesforce', 'sf-leads');
    $driver = new SalesforceDestinationDriver(
        httpFactory: w4fCrmHttpFactory(),
        classifier: new DeliveryResponseClassifier,
        connectionManager: app(ConnectionManager::class),
    );

    $endpointConfig = Destination::salesforce('sf-leads')
        ->connection($connection->key)
        ->option('object', 'Lead')
        ->option('external_id_field', 'External_Id__c')
        ->map([
            'External_Id__c' => Map::field('email'),
            'Company' => Map::field('company'),
        ])
        ->toEndpointConfig();

    $snapshot = $driver->buildSnapshot(
        new DestinationPayloadSnapshot(
            event: DestinationEvent::SubmissionCreated,
            formKey: 'w4f-crm-lint',
            formVersion: 1,
            schemaHash: str_repeat('b', 64),
            data: ['email' => 'lead@example.test', 'company' => 'Acme'],
        ),
        $endpointConfig,
    );

    $credentials = new ConnectionCredentials(
        connectionId: $connection->id,
        driver: 'salesforce',
        authType: 'oauth',
        accessToken: 'sf-token-1234',
        meta: ['instance_url' => 'https://acme.my.salesforce.com'],
    );

    $context = new DeliveryContext(
        delivery: $delivery,
        endpoint: $endpointConfig,
        snapshot: $snapshot,
        attemptNumber: 1,
        previousOutcomeUncertain: false,
        connection: $credentials,
    );

    Http::fake([
        'https://acme.my.salesforce.com/*' => Http::sequence()
            ->push([['errorCode' => 'MULTIPLE_CHOICES', 'message' => 'Ambiguous']], 300, [
                'Sforce-Limit-Info' => 'api-usage=100/1000',
            ])
            ->push(['id' => '00Q123456'], 200, [
                'Sforce-Limit-Info' => 'api-usage=900/1000',
            ]),
    ]);

    // HTTP 300 -> permanent salesforce_ambiguous_external_id.
    $ambiguous = $driver->attempt($context);
    expect($ambiguous->outcome)->toBe(AttemptOutcome::Permanent)
        ->and($ambiguous->httpStatus)->toBe(300)
        ->and($ambiguous->errorCode)->toBe(FormErrorCode::SalesforceAmbiguousExternalId->value);

    // 200 with api-usage=900/1000 persists usage ratio 0.9 onto connection meta.
    $ok = $driver->attempt($context);
    expect($ok->outcome)->toBe(AttemptOutcome::Success)
        ->and($ok->externalId)->toBe('00Q123456');

    $freshConnection = $connection->fresh();
    expect($freshConnection->meta['api_usage']['used'] ?? null)->toBe(900)
        ->and($freshConnection->meta['api_usage']['limit'] ?? null)->toBe(1000);

    // Subsequent attempt using persisted usage >= 0.9 pauses without calling HTTP.
    $pausedContext = new DeliveryContext(
        delivery: $delivery,
        endpoint: $endpointConfig,
        snapshot: $snapshot,
        attemptNumber: 2,
        previousOutcomeUncertain: false,
        connection: new ConnectionCredentials(
            connectionId: $freshConnection->id,
            driver: 'salesforce',
            authType: 'oauth',
            accessToken: 'sf-token-1234',
            meta: $freshConnection->meta ?? [],
        ),
    );
    $paused = $driver->attempt($pausedContext);
    expect($paused->outcome)->toBe(AttemptOutcome::RateLimited)
        ->and($paused->errorCode)->toBe('salesforce_api_limit_paused')
        ->and($paused->retryAfterSeconds)->toBe(SalesforceDestinationDriver::USAGE_PAUSE_SECONDS);

    expect(SalesforceDestinationDriver::parseLimitInfo('api-usage=42/10000'))->toBe(['used' => 42, 'limit' => 10000])
        ->and(SalesforceDestinationDriver::parseLimitInfo('invalid'))->toBeNull()
        ->and(SalesforceDestinationDriver::parseLimitInfo('api-usage=10/0'))->toBeNull();
});

it('expires Salesforce Sforce-Limit-Info >= 0.9 pause after USAGE_PAUSE_SECONDS and admits a single half-open probe (PERF-2)', function (): void {
    $start = CarbonImmutable::parse('2026-12-21 10:00:00 UTC');
    CarbonImmutable::setTestNow($start);
    Cache::flush();
    config()->set('form-builder.integrations.drivers.salesforce.pause_at_usage_ratio', 0.9);

    try {
        [$connection, $endpoint, $delivery] = w4fCreateCrmDelivery('salesforce', 'sf-probe', [
            'meta' => [
                'instance_url' => 'https://acme.my.salesforce.com',
                'api_usage' => [
                    'used' => 950,
                    'limit' => 1000,
                    'updated_at' => $start->toIso8601ZuluString(),
                ],
            ],
        ]);

        $driver = new SalesforceDestinationDriver(
            httpFactory: w4fCrmHttpFactory(),
            classifier: new DeliveryResponseClassifier,
            connectionManager: app(ConnectionManager::class),
        );
        $tracker = new EndpointHealthTracker;

        $endpointConfig = Destination::salesforce('sf-probe')
            ->connection($connection->key)
            ->option('object', 'Lead')
            ->option('external_id_field', 'External_Id__c')
            ->map([
                'External_Id__c' => Map::field('email'),
                'Company' => Map::field('company'),
            ])
            ->toEndpointConfig();

        $snapshot = $driver->buildSnapshot(
            new DestinationPayloadSnapshot(
                event: DestinationEvent::SubmissionCreated,
                formKey: 'w4f-crm-lint',
                formVersion: 1,
                schemaHash: str_repeat('c', 64),
                data: ['email' => 'probe@example.test', 'company' => 'Acme'],
            ),
            $endpointConfig,
        );

        $context = new DeliveryContext(
            delivery: $delivery,
            endpoint: $endpointConfig,
            snapshot: $snapshot,
            attemptNumber: 2,
            previousOutcomeUncertain: false,
            connection: new ConnectionCredentials(
                connectionId: $connection->id,
                driver: 'salesforce',
                authType: 'oauth',
                accessToken: 'sf-token-probe',
                meta: $connection->meta ?? [],
            ),
        );

        Http::fake([
            'https://acme.my.salesforce.com/*' => Http::sequence()
                ->push(['id' => '00QPROBE1'], 200, [
                    'Sforce-Limit-Info' => 'api-usage=100/1000',
                ])
                ->push(['id' => '00QPROBE2'], 200, [
                    'Sforce-Limit-Info' => 'api-usage=101/1000',
                ]),
        ]);

        // Before USAGE_PAUSE_SECONDS elapses, both admit() and attempt() stay paused with zero HTTP calls.
        CarbonImmutable::setTestNow($start->addSeconds(SalesforceDestinationDriver::USAGE_PAUSE_SECONDS - 1));
        $beforeExpiry = $tracker->admit($endpoint->fresh('connection'));
        expect($beforeExpiry->isAllowed())->toBeFalse()
            ->and($beforeExpiry->reason)->toBe('api_usage_limit');

        $stillPaused = $driver->attempt($context);
        expect($stillPaused->outcome)->toBe(AttemptOutcome::RateLimited)
            ->and($stillPaused->errorCode)->toBe('salesforce_api_limit_paused');
        Http::assertNothingSent();

        // After USAGE_PAUSE_SECONDS elapses, exactly one half-open probe is admitted.
        CarbonImmutable::setTestNow($start->addSeconds(SalesforceDestinationDriver::USAGE_PAUSE_SECONDS));
        $probeAdmission = $tracker->admit($endpoint->fresh('connection'));
        expect($probeAdmission->isAllowed())->toBeTrue();

        $concurrentAdmission = $tracker->admit($endpoint->fresh('connection'));
        expect($concurrentAdmission->isAllowed())->toBeFalse()
            ->and($concurrentAdmission->reason)->toBe('api_usage_limit');

        // Admitted probe executes against Salesforce, resets usage telemetry, and clears probe keys.
        $probeResult = $driver->attempt($context);
        expect($probeResult->outcome)->toBe(AttemptOutcome::Success)
            ->and($probeResult->externalId)->toBe('00QPROBE1');

        $freshConnection = $connection->fresh();
        expect($freshConnection?->meta['api_usage']['used'] ?? null)->toBe(100)
            ->and($freshConnection?->meta['api_usage']['limit'] ?? null)->toBe(1000)
            ->and(Cache::has(EndpointHealthTracker::salesforceUsageProbeCacheKey($connection->id)))->toBeFalse()
            ->and(Cache::has(EndpointHealthTracker::salesforceUsageProbePendingKey($connection->id)))->toBeFalse();

        // After fresh usage below threshold is persisted, normal traffic resumes immediately.
        expect($tracker->admit($endpoint->fresh('connection'))->isAllowed())->toBeTrue();
        Http::assertSentCount(1);

        // Direct attempt() after pause expiry (without admit()) also gates concurrently via atomic probe lock.
        $directExpiredMeta = [
            'instance_url' => 'https://acme.my.salesforce.com',
            'api_usage' => [
                'used' => 950,
                'limit' => 1000,
                'updated_at' => $start->toIso8601ZuluString(),
            ],
        ];
        $connection->meta = $directExpiredMeta;
        $connection->save();

        $directCtx = new DeliveryContext(
            delivery: $delivery,
            endpoint: $endpointConfig,
            snapshot: $snapshot,
            attemptNumber: 3,
            previousOutcomeUncertain: false,
            connection: new ConnectionCredentials(
                connectionId: $connection->id,
                driver: 'salesforce',
                authType: 'oauth',
                accessToken: 'sf-token-probe',
                meta: $directExpiredMeta,
            ),
        );
        Cache::put(EndpointHealthTracker::salesforceUsageProbeCacheKey($connection->id), '1', SalesforceDestinationDriver::USAGE_PAUSE_SECONDS);
        $blockedDirect = $driver->attempt($directCtx);
        expect($blockedDirect->outcome)->toBe(AttemptOutcome::RateLimited)
            ->and($blockedDirect->errorCode)->toBe('salesforce_api_limit_paused');

        Cache::forget(EndpointHealthTracker::salesforceUsageProbeCacheKey($connection->id));
        $allowedDirect = $driver->attempt($directCtx);
        expect($allowedDirect->outcome)->toBe(AttemptOutcome::Success)
            ->and($allowedDirect->externalId)->toBe('00QPROBE2');
    } finally {
        CarbonImmutable::setTestNow();
    }
});
