<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Commands\PruneDestinationsCommand;
use Eidos\Forms\Commands\RotateDestinationSecretCommand;
use Eidos\Forms\Commands\SweepDestinationsCommand;
use Eidos\Forms\Contracts\DnsResolverContract;
use Eidos\Forms\Destinations\AttemptOutcome;
use Eidos\Forms\Destinations\DeliveryResponseClassifier;
use Eidos\Forms\Destinations\DeliveryResult;
use Eidos\Forms\Destinations\DeliveryService;
use Eidos\Forms\Destinations\Destination;
use Eidos\Forms\Destinations\DestinationDispatcher;
use Eidos\Forms\Destinations\DestinationEvent;
use Eidos\Forms\Destinations\DestinationHttpClientFactory;
use Eidos\Forms\Destinations\DestinationPayloadSnapshot;
use Eidos\Forms\Destinations\EndpointHealthStatus;
use Eidos\Forms\Destinations\EndpointHealthTracker;
use Eidos\Forms\Destinations\Models\FormDestinationConnection;
use Eidos\Forms\Destinations\Models\FormDestinationEndpoint;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Eidos\Forms\Destinations\Models\FormWebhookDeliveryAttempt;
use Eidos\Forms\Events\DestinationDeliveryFailed;
use Eidos\Forms\Events\DestinationDeliveryReplayed;
use Eidos\Forms\Events\DestinationDeliverySucceeded;
use Eidos\Forms\Events\DestinationEndpointCircuitOpened;
use Eidos\Forms\Events\DestinationEndpointDegraded;
use Eidos\Forms\Events\DestinationEndpointDisabled;
use Eidos\Forms\Events\DestinationSecretRotated;
use Eidos\Forms\Exceptions\InvalidDestinationConfigException;
use Eidos\Forms\Exceptions\WebhookSecurityException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Http\Middleware\VerifyWebhookSignature;
use Eidos\Forms\Jobs\DeliverDestinationJob;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Support\WebhookUrlGuard;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Webhooks\WebhookSignature;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response as IlluminateResponse;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

afterEach(function (): void {
    FormBuilder::resolveTenantUsing(null);
    FormBuilder::initializeTenantForJobUsing(null);
});

function e03dhBindPublicDns(string $ip = '93.184.216.34'): void
{
    app()->instance(
        WebhookUrlGuard::class,
        new WebhookUrlGuard(static fn (): array => [$ip]),
    );
}

/**
 * @param  callable(string): list<string>  $resolver
 */
function e03dhDnsResolver(callable $resolver): DnsResolverContract
{
    return new class($resolver) implements DnsResolverContract
    {
        /** @var callable(string): list<string> */
        private $resolver;

        /**
         * @param  callable(string): list<string>  $resolver
         */
        public function __construct(callable $resolver)
        {
            $this->resolver = $resolver;
        }

        public function resolve(string $host): array
        {
            return ($this->resolver)($host);
        }
    };
}

/**
 * @param  array<string, mixed>  $data
 */
function e03dhSnapshot(
    DestinationEvent $event = DestinationEvent::SubmissionCreated,
    array $data = ['email' => 'alice@example.test', 'name' => 'Alice'],
    ?string $tenantId = null,
    ?string $submissionId = null,
    string $subjectRef = 'sub:01',
    string $subjectRevision = '1',
): DestinationPayloadSnapshot {
    return new DestinationPayloadSnapshot(
        event: $event,
        formKey: 'contact-form',
        formVersion: 1,
        schemaHash: 'hash_abc123',
        data: $data,
        tenantId: $tenantId,
        submissionId: $submissionId ?? (string) Str::ulid(),
        submissionReference: 'FB-0001',
        submissionStatus: 'submitted',
        submittedAt: CarbonImmutable::now('UTC'),
        subjectRef: $subjectRef,
        subjectRevision: $subjectRevision,
        occurredAt: CarbonImmutable::now('UTC'),
        triggeredBy: 'system',
    );
}

/**
 * @param  array<string, mixed>  $overrides
 */
function e03dhCreateEndpoint(array $overrides = []): FormDestinationEndpoint
{
    /** @var FormDestinationEndpoint $endpoint */
    $endpoint = FormDestinationEndpoint::query()->create([
        'key' => 'crm-hook',
        'driver' => 'webhook',
        'source' => 'database',
        'url' => 'https://hooks.example.com/webhooks/secret-token-value',
        'url_host' => 'hooks.example.com',
        'secret' => 'whsec_primary_secret_value',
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
function e03dhCreateDelivery(FormDestinationEndpoint $endpoint, array $overrides = []): FormWebhookDelivery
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
        'form_key' => 'contact-form',
        'form_version' => 1,
        'submission_id' => (string) Str::ulid(),
        'submission_reference' => 'FB-0001',
        'event' => DestinationEvent::SubmissionCreated->value,
        'idempotency_key' => hash('sha256', (string) Str::ulid()),
        'replay_seq' => 0,
        'status' => 'pending',
        'attempt_count' => 0,
        'max_attempts' => 8,
        'next_attempt_at' => CarbonImmutable::now('UTC'),
        'request_method' => 'POST',
        'request_target' => DestinationHttpClientFactory::maskTarget($endpoint->url ?? 'https://hooks.example.com/hook'),
        'request_headers' => ['Content-Type' => 'application/json'],
        'request_body' => $body,
        'request_body_sha256' => hash('sha256', $body),
        'payload_bytes' => strlen($body),
        'triggered_by' => 'system',
        ...$overrides,
    ]);

    return $delivery;
}

function e03dhMountAdminRoutes(Router $router): Closure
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

it('dispatches outbound deliveries strictly after DB commit and skips rows/jobs on rollback', function (): void {
    config()->set('form-builder.integrations.enabled', true);
    Queue::fake();
    e03dhBindPublicDns();

    $dispatcher = app(DestinationDispatcher::class);
    $destination = Destination::webhook('crm-hook')
        ->url('https://hooks.example.com/receive')
        ->secret('whsec_commit_test')
        ->events([DestinationEvent::SubmissionCreated]);

    expect($destination->toEndpointConfig()->events)->toBe([DestinationEvent::SubmissionCreated]);

    // Rollback discards the after-commit callback: zero rows and zero queued jobs.
    DB::beginTransaction();
    $dispatcher->dispatch(
        destinations: [$destination],
        payload: e03dhSnapshot(subjectRef: 'sub:rollback'),
        afterCommit: true,
    );
    DB::rollBack();

    expect(FormWebhookDelivery::query()->count())->toBe(0);
    Queue::assertNothingPushed();

    // Commit creates the delivery row and queues DeliverDestinationJob once.
    DB::transaction(static function () use ($dispatcher, $destination): void {
        $dispatcher->dispatch(
            destinations: [$destination],
            payload: e03dhSnapshot(subjectRef: 'sub:commit'),
            afterCommit: true,
        );
    });

    expect(FormWebhookDelivery::query()->count())->toBe(1);
    Queue::assertPushed(DeliverDestinationJob::class, 1);

    // Unsubscribed events and false when() conditions are skipped without creating rows.
    $dispatcher->dispatch(
        destinations: [$destination],
        payload: e03dhSnapshot(event: DestinationEvent::SubmissionStatusChanged, subjectRef: 'sub:wrong-event'),
        afterCommit: false,
    );
    $conditional = Destination::webhook('vip-hook')
        ->url('https://hooks.example.com/vip')
        ->when(['field' => 'tier', 'op' => 'equals', 'value' => 'vip']);
    $dispatcher->dispatch(
        destinations: [$conditional],
        payload: e03dhSnapshot(data: ['tier' => 'free'], subjectRef: 'sub:cond-false'),
        afterCommit: false,
    );

    expect(FormWebhookDelivery::query()->count())->toBe(1);
});

it('classifies 2xx, 503 retry to 200, 429 Retry-After without incrementing consecutive_failures, 400 permanent, 410 immediate disable, and 3xx no-follow', function (): void {
    config()->set('form-builder.integrations.enabled', true);
    config()->set('form-builder.integrations.retry.jitter', 0.0);
    config()->set('form-builder.integrations.retry.max_retry_after_seconds', 3600);
    config()->set('form-builder.integrations.health.circuit.open_after', 10);
    Event::fake([
        DestinationDeliverySucceeded::class,
        DestinationDeliveryFailed::class,
        DestinationEndpointDisabled::class,
    ]);
    e03dhBindPublicDns();

    $calls = 0;
    Http::fake(static function (HttpClientRequest $request) use (&$calls) {
        $calls++;

        return match ($request->url()) {
            'https://hooks.example.com/ok' => Http::response(['ok' => true], 200, ['X-Request-Id' => 'req-200']),
            'https://hooks.example.com/flaky' => $calls === 2
                ? Http::response('temp down', 503)
                : Http::response(['ok' => true], 200),
            'https://hooks.example.com/rate' => Http::response('slow down', 429, ['Retry-After' => '120']),
            'https://hooks.example.com/bad' => Http::response('bad payload', 400),
            'https://hooks.example.com/gone' => Http::response('gone', 410),
            'https://hooks.example.com/redir' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
            default => Http::response('unexpected', 500),
        };
    });

    $service = app(DeliveryService::class);

    // 1. 2xx succeeds and records external_id.
    $okEp = e03dhCreateEndpoint(['key' => 'ok', 'url' => 'https://hooks.example.com/ok']);
    $okDel = e03dhCreateDelivery($okEp);
    $service->process($okDel->id);
    $okDel->refresh();
    expect($okDel->status->value)->toBe('succeeded')
        ->and($okDel->external_id)->toBe('req-200')
        ->and($okDel->attempt_count)->toBe(1);

    // 2. 503 retries and succeeds on 200 with 2 attempt audit rows.
    $flakyEp = e03dhCreateEndpoint(['key' => 'flaky', 'url' => 'https://hooks.example.com/flaky']);
    $flakyDel = e03dhCreateDelivery($flakyEp, ['max_attempts' => 3]);
    $delay = $service->process($flakyDel->id);
    $flakyDel->refresh();
    expect($delay)->toBeGreaterThan(0)
        ->and($flakyDel->status->value)->toBe('retrying')
        ->and($flakyDel->attempt_count)->toBe(1);

    $delay2 = $service->process($flakyDel->id);
    $flakyDel->refresh();
    expect($delay2)->toBeNull()
        ->and($flakyDel->status->value)->toBe('succeeded')
        ->and($flakyDel->attempt_count)->toBe(2)
        ->and($flakyDel->attempts()->orderBy('attempt_number')->get()->map(static fn (FormWebhookDeliveryAttempt $a): string => $a->outcome->value)->all())
        ->toBe(['retryable', 'success']);

    // 3. 429 honors Retry-After and does NOT increment consecutive_failures.
    $rateEp = e03dhCreateEndpoint(['key' => 'rate', 'url' => 'https://hooks.example.com/rate']);
    $rateDel = e03dhCreateDelivery($rateEp);
    $rateDelay = $service->process($rateDel->id);
    $rateDel->refresh();
    $rateEp->refresh();
    expect($rateDel->status->value)->toBe('retrying')
        ->and($rateDel->last_http_status)->toBe(429)
        ->and($rateDelay)->toBeGreaterThanOrEqual(118)
        ->and($rateEp->consecutive_failures)->toBe(0);

    // Verify Retry-After HTTP-date parsing and clamping to max_retry_after_seconds.
    $classifier = new DeliveryResponseClassifier;
    $futureDate = CarbonImmutable::now('UTC')->addSeconds(500)->toRfc7231String();
    expect($classifier->parseRetryAfter($futureDate))->toBeGreaterThanOrEqual(495)
        ->and($classifier->computeBackoffSeconds(1, [10], 0.0, 43200, 99999))->toBe(3600);

    // 4. 400 fails permanently with no retry.
    $badEp = e03dhCreateEndpoint(['key' => 'bad', 'url' => 'https://hooks.example.com/bad']);
    $badDel = e03dhCreateDelivery($badEp, ['max_attempts' => 5]);
    expect($service->process($badDel->id))->toBeNull();
    $badDel->refresh();
    expect($badDel->status->value)->toBe('failed')
        ->and($badDel->attempt_count)->toBe(1)
        ->and($badDel->last_error_code)->toBe('http_400');

    // 5. 410 disables the endpoint immediately.
    $goneEp = e03dhCreateEndpoint(['key' => 'gone', 'url' => 'https://hooks.example.com/gone']);
    $goneDel = e03dhCreateDelivery($goneEp);
    expect($service->process($goneDel->id))->toBeNull();
    $goneEp->refresh();
    expect($goneEp->enabled)->toBeFalse()
        ->and($goneEp->health)->toBe(EndpointHealthStatus::Disabled)
        ->and($goneEp->disabled_reason)->toBe('http_410');

    // 6. 3xx redirects are never followed and never retried.
    $callsBeforeRedir = $calls;
    $redirEp = e03dhCreateEndpoint(['key' => 'redir', 'url' => 'https://hooks.example.com/redir']);
    $redirDel = e03dhCreateDelivery($redirEp, ['max_attempts' => 5]);
    expect($service->process($redirDel->id))->toBeNull();
    $redirDel->refresh();
    expect($redirDel->status->value)->toBe('failed')
        ->and($redirDel->last_error_code)->toBe('redirect_not_followed')
        ->and($calls - $callsBeforeRedir)->toBe(1);

    // 7. Post-send timeout marks outcome_uncertain = true.
    $timeoutResult = $classifier->classifyException(new ConnectionException('cURL error 28: Operation timed out after 10001 milliseconds'), 10001);
    expect($timeoutResult->outcome)->toBe(AttemptOutcome::Timeout)
        ->and($timeoutResult->outcomeUncertain)->toBeTrue();

    Event::assertDispatched(DestinationDeliverySucceeded::class);
    Event::assertDispatched(DestinationDeliveryFailed::class);
    Event::assertDispatched(DestinationEndpointDisabled::class);
});

it('blocks SSRF vectors, detects DNS rebind via DnsResolverContract, rejects HTTP/userinfo, disables redirects, and sets CURLOPT_PROXY and CURLOPT_RESOLVE', function (): void {
    $recordedOptions = [];
    $spyHttp = new class($recordedOptions) extends HttpFactory
    {
        /**
         * @param  list<array<string, mixed>>  $optionsLog
         */
        public function __construct(private array &$optionsLog)
        {
            parent::__construct();
        }

        public function withOptions(array $options): PendingRequest
        {
            $this->optionsLog[] = $options;

            return parent::withOptions($options);
        }
    };

    $callCount = 0;
    $factory = new DestinationHttpClientFactory(
        dnsResolver: e03dhDnsResolver(static function (string $host) use (&$callCount): array {
            $callCount++;

            return match ($host) {
                'rebind.example.com' => $callCount === 1 ? ['93.184.216.34'] : ['127.0.0.1'],
                'ipv6.example.com' => ['2001:4860:4860::8888'],
                default => ['93.184.216.34'],
            };
        }),
        http: $spyHttp,
    );

    // Blocked literals and schemes.
    $blockedUrls = [
        'https://127.0.0.1/hook',
        'https://[::ffff:10.0.0.1]/hook',
        'https://169.254.169.254/latest/meta-data/',
        'http://hooks.example.com/insecure',
        'https://user:pass@hooks.example.com/hook',
    ];

    foreach ($blockedUrls as $url) {
        expect(static fn () => $factory->validateUrl($url))
            ->toThrow(WebhookSecurityException::class);
    }

    // DNS rebind: first lookup returns public IP, second lookup returns loopback and is blocked.
    $first = $factory->validateUrl('https://rebind.example.com/hook');
    expect($first['pinnedIp'])->toBe('93.184.216.34');
    expect(static fn () => $factory->validateUrl('https://rebind.example.com/hook'))
        ->toThrow(WebhookSecurityException::class);

    // Safe IPv4 client pins IP, disables redirects, and sets CURLOPT_PROXY => ''.
    $factory->create('https://hooks.example.com/hook');
    $factory->create('https://ipv6.example.com/hook');

    expect($recordedOptions)->toHaveCount(2);
    expect($recordedOptions[0]['allow_redirects'] ?? null)->toBeFalse()
        ->and($recordedOptions[0]['proxy'] ?? null)->toBe('')
        ->and($recordedOptions[0]['curl'][CURLOPT_PROXY] ?? null)->toBe('')
        ->and($recordedOptions[0]['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['hooks.example.com:443:93.184.216.34']);

    expect($recordedOptions[1]['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['ipv6.example.com:443:[2001:4860:4860::8888]']);
});

it('opens circuit breaker at threshold, grants a single atomic probe via Cache::add, recovers on success, and auto-disables only after failure count and hours', function (): void {
    config()->set('form-builder.integrations.health.circuit.open_after', 3);
    config()->set('form-builder.integrations.health.circuit.cooldown_seconds', 300);
    config()->set('form-builder.integrations.health.auto_disable.enabled', true);
    config()->set('form-builder.integrations.health.auto_disable.after_consecutive_failures', 5);
    config()->set('form-builder.integrations.health.auto_disable.min_failing_hours', 24);
    Event::fake([
        DestinationEndpointDegraded::class,
        DestinationEndpointCircuitOpened::class,
        DestinationEndpointDisabled::class,
    ]);

    $cache = new CacheRepository(new ArrayStore);
    $tracker = new EndpointHealthTracker($cache);
    $endpoint = e03dhCreateEndpoint(['key' => 'circuit-ep']);
    $failure = new DeliveryResult(outcome: AttemptOutcome::Retryable, httpStatus: 503, errorCode: 'http_503');

    // Failure 1 -> Degraded.
    $tracker->onFailure($endpoint, $failure);
    $endpoint->refresh();
    expect($endpoint->health)->toBe(EndpointHealthStatus::Degraded)
        ->and($endpoint->consecutive_failures)->toBe(1);
    Event::assertDispatched(DestinationEndpointDegraded::class, 1);

    // Rate-limited 429 does NOT increment consecutive_failures.
    $tracker->onFailure($endpoint, new DeliveryResult(outcome: AttemptOutcome::RateLimited, httpStatus: 429, errorCode: 'http_429'));
    $endpoint->refresh();
    expect($endpoint->consecutive_failures)->toBe(1);

    // Failure 2 -> still Degraded; Failure 3 -> CircuitOpen.
    $tracker->onFailure($endpoint, $failure);
    $tracker->onFailure($endpoint, $failure);
    $endpoint->refresh();
    expect($endpoint->health)->toBe(EndpointHealthStatus::CircuitOpen)
        ->and($endpoint->consecutive_failures)->toBe(3);
    Event::assertDispatched(DestinationEndpointCircuitOpened::class, 1);

    // During cooldown, probe key blocks admission.
    expect($tracker->admit($endpoint)->isDeferred())->toBeTrue();

    // After cooldown expires, Cache::add grants exactly ONE atomic probe.
    $cache->forget($tracker->probeCacheKey($endpoint->id));
    expect($tracker->admit($endpoint)->isAllowed())->toBeTrue()
        ->and($tracker->admit($endpoint)->isDeferred())->toBeTrue();

    // Probe success recovers endpoint to Healthy and clears counters.
    $tracker->onSuccess($endpoint);
    $endpoint->refresh();
    expect($endpoint->health)->toBe(EndpointHealthStatus::Healthy)
        ->and($endpoint->consecutive_failures)->toBe(0)
        ->and($endpoint->failing_since)->toBeNull()
        ->and($endpoint->circuit_opened_at)->toBeNull();

    // Auto-disable requires BOTH threshold count AND min_failing_hours.
    for ($i = 0; $i < 5; $i++) {
        $tracker->onFailure($endpoint, $failure);
    }
    $endpoint->refresh();
    expect($endpoint->health)->toBe(EndpointHealthStatus::CircuitOpen)
        ->and($endpoint->enabled)->toBeTrue();

    // Age failing_since past 24 hours; next failure auto-disables.
    DB::table('form_destination_endpoints')->where('id', $endpoint->id)->update([
        'failing_since' => CarbonImmutable::now('UTC')->subHours(25)->toDateTimeString(),
    ]);
    $tracker->onFailure($endpoint->fresh() ?? $endpoint, $failure);
    $endpoint->refresh();
    expect($endpoint->enabled)->toBeFalse()
        ->and($endpoint->health)->toBe(EndpointHealthStatus::Disabled)
        ->and($endpoint->disabled_reason)->toBe('auto_failures');
    Event::assertDispatched(DestinationEndpointDisabled::class, 1);
});

it('signs and verifies dual-secret v1= HMAC signatures, enforces timestamp skew, fails closed, and rotates via artisan command', function (): void {
    Event::fake([DestinationSecretRotated::class]);

    $payload = '{"event":"submission.created","data":{"ok":true}}';
    $now = CarbonImmutable::createFromTimestampUTC(1_760_000_000);
    $ts = $now->getTimestamp();
    $expiresAt = $now->addHours(24);

    // Dual signature during overlap window validates against both new and previous secrets.
    $dualHeader = WebhookSignature::sign(
        payload: $payload,
        timestamp: $ts,
        secret: 'whsec_new',
        previousSecret: 'whsec_old',
        previousExpiresAt: $expiresAt,
        now: $now,
    );

    expect(substr_count($dualHeader, 'v1='))->toBe(2)
        ->and(WebhookSignature::verify($payload, $dualHeader, (string) $ts, ['whsec_new'], 300, $ts))->toBeTrue()
        ->and(WebhookSignature::verify($payload, $dualHeader, (string) $ts, ['whsec_old'], 300, $ts))->toBeTrue()
        ->and(WebhookSignature::verify($payload, $dualHeader, (string) $ts, ['whsec_wrong'], 300, $ts))->toBeFalse();

    // After overlap expiry, only the new secret is signed and previous secret is rejected.
    $afterExpiry = $expiresAt->addSecond();
    $afterTs = $afterExpiry->getTimestamp();
    $singleHeader = WebhookSignature::sign(
        payload: $payload,
        timestamp: $afterTs,
        secret: 'whsec_new',
        previousSecret: 'whsec_old',
        previousExpiresAt: $expiresAt,
        now: $afterExpiry,
    );

    expect(substr_count($singleHeader, 'v1='))->toBe(1)
        ->and(WebhookSignature::verify($payload, $singleHeader, $afterTs, ['whsec_new'], 300, $afterTs))->toBeTrue()
        ->and(WebhookSignature::verify($payload, $singleHeader, $afterTs, ['whsec_old'], 300, $afterTs))->toBeFalse();

    // Fail closed on empty secrets, non-digit timestamps, and timestamp skew.
    expect(WebhookSignature::verify($payload, $singleHeader, $afterTs, [], 300, $afterTs))->toBeFalse()
        ->and(WebhookSignature::verify($payload, $singleHeader, $afterTs, ['', null, 123], 300, $afterTs))->toBeFalse()
        ->and(WebhookSignature::verify($payload, $singleHeader, $afterTs.'abc', ['whsec_new'], 300, $afterTs))->toBeFalse()
        ->and(WebhookSignature::verify($payload, $singleHeader, '-1', ['whsec_new'], 300, $afterTs))->toBeFalse()
        ->and(WebhookSignature::verify($payload, $singleHeader, '12.5', ['whsec_new'], 300, $afterTs))->toBeFalse()
        ->and(WebhookSignature::verify($payload, $singleHeader, $afterTs, ['whsec_new'], 300, $afterTs + 301))->toBeFalse()
        ->and(static fn () => WebhookSignature::sign($payload, $ts, ''))->toThrow(InvalidArgumentException::class);

    // VerifyWebhookSignature middleware passes valid signature and rejects invalid/missing secret.
    config()->set('services.forms_webhook.secret', 'whsec_mw_secret');
    $middleware = new VerifyWebhookSignature(config());
    $mwTs = time();
    $mwSig = WebhookSignature::sign($payload, $mwTs, 'whsec_mw_secret');

    $validReq = Request::create('/hook', 'POST', [], [], [], [
        'HTTP_X_FORM_BUILDER_SIGNATURE' => $mwSig,
        'HTTP_X_FORM_BUILDER_TIMESTAMP' => (string) $mwTs,
    ], $payload);
    $okResp = $middleware->handle($validReq, static fn (): IlluminateResponse => new IlluminateResponse('ok', 200), 'services.forms_webhook.secret');
    expect($okResp->getStatusCode())->toBe(200);

    $badReq = Request::create('/hook', 'POST', [], [], [], [
        'HTTP_X_FORM_BUILDER_SIGNATURE' => 'v1='.str_repeat('0', 64),
        'HTTP_X_FORM_BUILDER_TIMESTAMP' => (string) $mwTs,
    ], $payload);
    $badResp = $middleware->handle($badReq, static fn (): IlluminateResponse => new IlluminateResponse('ok', 200), 'services.forms_webhook.secret');
    expect($badResp->getStatusCode())->toBe(403);

    $missingSecretResp = $middleware->handle($validReq, static fn (): IlluminateResponse => new IlluminateResponse('ok', 200), 'services.forms_webhook.unset');
    expect($missingSecretResp->getStatusCode())->toBe(403);

    // RotateDestinationSecretCommand rotates DB endpoints and refuses config-managed endpoints.
    $configEp = e03dhCreateEndpoint(['key' => 'cfg-ep', 'source' => 'config', 'secret' => 'whsec_cfg']);
    $dbEp = e03dhCreateEndpoint(['key' => 'db-ep', 'source' => 'database', 'secret' => 'whsec_db_initial']);

    expect(Artisan::call(RotateDestinationSecretCommand::class, ['key' => 'cfg-ep']))->toBe(Command::FAILURE);
    expect(Artisan::call(RotateDestinationSecretCommand::class, ['key' => 'db-ep', '--overlap' => '0']))->toBe(Command::FAILURE);
    expect(Artisan::call(RotateDestinationSecretCommand::class, ['key' => 'missing-ep']))->toBe(Command::FAILURE);

    expect(Artisan::call(RotateDestinationSecretCommand::class, ['key' => 'db-ep', '--overlap' => '12']))->toBe(Command::SUCCESS);
    $dbEp->refresh();
    expect($dbEp->previous_secret)->toBe('whsec_db_initial')
        ->and($dbEp->secret)->not->toBe('whsec_db_initial')
        ->and(str_starts_with((string) $dbEp->secret, 'whsec_'))->toBeTrue()
        ->and($dbEp->previous_secret_expires_at)->not->toBeNull()
        ->and($configEp->fresh()?->secret)->toBe('whsec_cfg');
    Event::assertDispatched(DestinationSecretRotated::class, 1);
});

it('recovers stale in_flight and lost jobs via SweepDestinationsCommand and prunes terminal rows and tenants via PruneDestinationsCommand', function (): void {
    Queue::fake();
    config()->set('form-builder.integrations.webhooks.timeout_seconds', 10);

    $now = CarbonImmutable::now('UTC');
    $expiredSecretEp = e03dhCreateEndpoint([
        'key' => 'sweep-ep',
        'tenant_id' => 'tenant-a',
        'previous_secret' => 'whsec_expired_old',
        'previous_secret_expires_at' => $now->subMinute(),
    ]);

    $staleInFlight = e03dhCreateDelivery($expiredSecretEp, [
        'status' => 'in_flight',
        'last_attempt_at' => $now->subSeconds(200),
    ]);
    $freshInFlight = e03dhCreateDelivery($expiredSecretEp, [
        'status' => 'in_flight',
        'last_attempt_at' => $now->subSeconds(10),
    ]);
    $lostPending = e03dhCreateDelivery($expiredSecretEp, [
        'status' => 'pending',
        'next_attempt_at' => $now->subMinutes(10),
    ]);
    $freshPending = e03dhCreateDelivery($expiredSecretEp, [
        'status' => 'pending',
        'next_attempt_at' => $now->subSeconds(30),
    ]);

    expect(Artisan::call(SweepDestinationsCommand::class))->toBe(Command::SUCCESS);

    $expiredSecretEp->refresh();
    $staleInFlight->refresh();
    $freshInFlight->refresh();

    expect($expiredSecretEp->previous_secret)->toBeNull()
        ->and($expiredSecretEp->previous_secret_expires_at)->toBeNull()
        ->and($staleInFlight->status->value)->toBe('retrying')
        ->and($staleInFlight->outcome_uncertain)->toBeTrue()
        ->and($freshInFlight->status->value)->toBe('in_flight');

    Queue::assertPushed(DeliverDestinationJob::class, static fn (DeliverDestinationJob $job): bool => $job->deliveryId === $staleInFlight->id);
    Queue::assertPushed(DeliverDestinationJob::class, static fn (DeliverDestinationJob $job): bool => $job->deliveryId === $lostPending->id);
    Queue::assertNotPushed(DeliverDestinationJob::class, static fn (DeliverDestinationJob $job): bool => $job->deliveryId === $freshInFlight->id);
    Queue::assertNotPushed(DeliverDestinationJob::class, static fn (DeliverDestinationJob $job): bool => $job->deliveryId === $freshPending->id);

    // PruneDestinationsCommand: old terminal deleted with child attempt; recent terminal and old non-terminal kept.
    $oldTerminal = e03dhCreateDelivery($expiredSecretEp, ['status' => 'succeeded']);
    DB::table('form_webhook_deliveries')->where('id', $oldTerminal->id)->update([
        'created_at' => $now->subDays(45)->toDateTimeString(),
    ]);
    $oldAttempt = FormWebhookDeliveryAttempt::query()->create([
        'tenant_id' => 'tenant-a',
        'delivery_id' => $oldTerminal->id,
        'attempt_number' => 1,
        'started_at' => $now->subDays(45),
        'duration_ms' => 25,
        'outcome' => AttemptOutcome::Success,
        'http_status' => 200,
    ]);
    $recentTerminal = e03dhCreateDelivery($expiredSecretEp, ['status' => 'failed']);
    $oldPending = e03dhCreateDelivery($expiredSecretEp, ['status' => 'pending']);
    DB::table('form_webhook_deliveries')->where('id', $oldPending->id)->update([
        'created_at' => $now->subDays(45)->toDateTimeString(),
    ]);

    expect(Artisan::call(PruneDestinationsCommand::class, ['--days' => '0']))->toBe(Command::FAILURE);

    // Dry-run does not delete.
    expect(Artisan::call(PruneDestinationsCommand::class, ['--days' => '30', '--dry-run' => true]))->toBe(Command::SUCCESS);
    expect(FormWebhookDelivery::query()->whereKey($oldTerminal->id)->exists())->toBeTrue();

    expect(Artisan::call(PruneDestinationsCommand::class, ['--days' => '30']))->toBe(Command::SUCCESS);
    expect(FormWebhookDelivery::query()->whereKey($oldTerminal->id)->exists())->toBeFalse()
        ->and(FormWebhookDeliveryAttempt::query()->whereKey($oldAttempt->id)->exists())->toBeFalse()
        ->and(FormWebhookDelivery::query()->whereKey($recentTerminal->id)->exists())->toBeTrue()
        ->and(FormWebhookDelivery::query()->whereKey($oldPending->id)->exists())->toBeTrue();

    // Tenant teardown mode removes only tenant-a rows while preserving tenant-b.
    $tenantBEp = e03dhCreateEndpoint(['key' => 'tenant-b-ep', 'tenant_id' => 'tenant-b']);
    $tenantBDel = e03dhCreateDelivery($tenantBEp, ['tenant_id' => 'tenant-b']);

    expect(Artisan::call(PruneDestinationsCommand::class, ['--tenant' => 'tenant-a']))->toBe(Command::SUCCESS);
    expect(FormDestinationEndpoint::query()->where('tenant_id', 'tenant-a')->count())->toBe(0)
        ->and(FormWebhookDelivery::query()->where('tenant_id', 'tenant-a')->count())->toBe(0)
        ->and(FormDestinationEndpoint::query()->whereKey($tenantBEp->id)->exists())->toBeTrue()
        ->and(FormWebhookDelivery::query()->whereKey($tenantBDel->id)->exists())->toBeTrue();
});

it('supports same_key/new_key replay, rejects bulk replay > max_bulk with 422 too_many, and rejects non-cancellable cancels with 422 not_cancellable', function (): void {
    Queue::fake();
    Event::fake([DestinationDeliveryReplayed::class]);
    config()->set('form-builder.integrations.enabled', true);
    config()->set('form-builder.admin.enabled', true);
    config()->set('form-builder.integrations.replay.max_bulk', 2);

    $admin = TestUser::query()->create(['name' => 'Ops Admin', 'email' => 'ops-replay@test.local']);
    Gate::define('form-builder.integrations.view', static fn (): bool => true);
    Gate::define('form-builder.integrations.replay', static fn (): bool => true);
    Gate::define('form-builder.integrations.manage', static fn (): bool => true);

    $endpoint = e03dhCreateEndpoint(['key' => 'replay-ep']);
    $failed1 = e03dhCreateDelivery($endpoint, ['status' => 'failed']);
    $failed2 = e03dhCreateDelivery($endpoint, ['status' => 'failed']);
    $failed3 = e03dhCreateDelivery($endpoint, ['status' => 'failed']);
    $succeeded = e03dhCreateDelivery($endpoint, ['status' => 'succeeded']);

    $dispatcher = app(DestinationDispatcher::class);

    // same_key preserves idempotency_key and increments replay_seq.
    $sameKeyReplay = $dispatcher->replay($failed1, 'same_key', true, $admin);
    expect($sameKeyReplay->idempotency_key)->toBe($failed1->idempotency_key)
        ->and($sameKeyReplay->replay_of_id)->toBe($failed1->id)
        ->and($sameKeyReplay->replay_seq)->toBe(1);

    // new_key generates a distinct idempotency_key and keeps replay_of_id pointing to root.
    $newKeyReplay = $dispatcher->replay($sameKeyReplay, 'new_key', true, $admin);
    expect($newKeyReplay->idempotency_key)->not->toBe($failed1->idempotency_key)
        ->and($newKeyReplay->replay_of_id)->toBe($failed1->id)
        ->and($newKeyReplay->replay_seq)->toBe(2);
    Event::assertDispatched(DestinationDeliveryReplayed::class, 2);

    // Missing body cannot be replayed.
    $noBody = e03dhCreateDelivery($endpoint, ['status' => 'failed', 'request_body' => null]);
    expect(static fn () => $dispatcher->replay($noBody))
        ->toThrow(InvalidDestinationConfigException::class);

    $restoreRoutes = e03dhMountAdminRoutes(app('router'));
    try {
        // Bulk replay > max_bulk via explicit delivery_ids returns 422 too_many.
        $this->actingAs($admin)
            ->postJson("/form-builder/admin/integrations/endpoints/{$endpoint->id}/replay", [
                'delivery_ids' => [$failed1->id, $failed2->id, $failed3->id],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', FormErrorCode::TooMany->value);

        // Bulk replay > max_bulk via filter match also returns 422 too_many.
        $this->actingAs($admin)
            ->postJson("/form-builder/admin/integrations/endpoints/{$endpoint->id}/replay", [
                'status' => 'failed',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', FormErrorCode::TooMany->value);

        // Bulk replay within max_bulk returns 202 Accepted.
        $this->actingAs($admin)
            ->postJson("/form-builder/admin/integrations/endpoints/{$endpoint->id}/replay", [
                'delivery_ids' => [$failed1->id, $failed2->id],
                'mode' => 'new_key',
            ])
            ->assertStatus(202)
            ->assertJsonPath('data.count', 2);

        // Cancel succeeds on pending, then fails with 422 not_cancellable on cancelled and succeeded.
        $pending = e03dhCreateDelivery($endpoint, ['status' => 'pending']);
        $this->actingAs($admin)
            ->postJson("/form-builder/admin/integrations/deliveries/{$pending->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->actingAs($admin)
            ->postJson("/form-builder/admin/integrations/deliveries/{$pending->id}/cancel")
            ->assertStatus(422)
            ->assertJsonPath('code', FormErrorCode::NotCancellable->value);

        $this->actingAs($admin)
            ->postJson("/form-builder/admin/integrations/deliveries/{$succeeded->id}/cancel")
            ->assertStatus(422)
            ->assertJsonPath('code', FormErrorCode::NotCancellable->value);
    } finally {
        $restoreRoutes();
    }
});

it('encrypts request_body and response_excerpt at rest, redacts headers and secret target segments, and scrubs submitted strings >= 4 chars from provider errors', function (): void {
    config()->set('form-builder.integrations.enabled', true);
    e03dhBindPublicDns();

    $plaintextEmail = 'sensitive-person@example.test';
    $shortToken = 'XY9';
    $providerBody = "Rejecting {$plaintextEmail} with short code {$shortToken}";

    Http::fake([
        'https://hooks.example.com/*' => Http::response($providerBody, 400),
    ]);

    $destination = Destination::webhook('redact-hook')
        ->url('https://hooks.example.com/webhooks/SUPER_SECRET_PATH_TOKEN?api_key=leakme#frag')
        ->headers([
            'Authorization' => 'Bearer top-secret-bearer',
            'X-Api-Key' => 'api-key-secret',
            'Cookie' => 'session=secret-cookie',
            'X-Custom-Safe' => 'keep-me',
        ]);

    $dispatcher = app(DestinationDispatcher::class);
    $delivery = $dispatcher->dispatchSingle(
        destination: $destination,
        payload: e03dhSnapshot(data: ['email' => $plaintextEmail, 'code' => $shortToken]),
        afterCommit: false,
    );
    expect($delivery)->toBeInstanceOf(FormWebhookDelivery::class);

    // Execute attempt so response_excerpt and scrubbed last_error_message are persisted.
    app(DeliveryService::class)->process($delivery->id);
    $delivery->refresh();

    $rawDelivery = DB::table('form_webhook_deliveries')->where('id', $delivery->id)->first();
    $rawAttempt = DB::table('form_webhook_delivery_attempts')->where('delivery_id', $delivery->id)->first();

    expect($rawDelivery)->not->toBeNull()
        ->and($rawAttempt)->not->toBeNull();

    // request_body and response_excerpt are encrypted ciphertext in raw DB rows.
    $rawBody = is_object($rawDelivery) && property_exists($rawDelivery, 'request_body') ? (string) $rawDelivery->request_body : '';
    $rawExcerpt = is_object($rawAttempt) && property_exists($rawAttempt, 'response_excerpt') ? (string) $rawAttempt->response_excerpt : '';
    expect($rawBody)->not->toContain($plaintextEmail)
        ->and($rawBody)->not->toBe($delivery->request_body)
        ->and(Crypt::decryptString($rawBody))->toBe($delivery->request_body)
        ->and($rawExcerpt)->not->toContain($plaintextEmail)
        ->and(Crypt::decryptString($rawExcerpt))->toBe($providerBody);

    // Sensitive request headers are redacted while non-sensitive headers remain.
    expect($delivery->request_headers['Authorization'] ?? null)->toBe(Redactor::MASK)
        ->and($delivery->request_headers['X-Api-Key'] ?? null)->toBe(Redactor::MASK)
        ->and($delivery->request_headers['Cookie'] ?? null)->toBe(Redactor::MASK)
        ->and($delivery->request_headers['X-Custom-Safe'] ?? null)->toBe('keep-me');

    // request_target masks secret path segments, query strings, and fragments.
    expect($delivery->request_target)->toBe('https://hooks.example.com/webhooks/****')
        ->and(DestinationHttpClientFactory::maskTarget('https://hooks.slack.com/services/T123456/B789012/SUPERSECRET'))
        ->toBe('https://hooks.slack.com/services/T1…/B7…/****')
        ->and(DestinationHttpClientFactory::maskTarget('https://prod.westus.logic.azure.com/workflows/abc123secret/triggers/manual/paths/invoke?sig=xyz'))
        ->toBe('https://prod.westus.logic.azure.com/workflows/****/triggers/manual/paths/invoke')
        ->and(DestinationHttpClientFactory::maskTarget('https://example.com/hook/ABCDEFGHIJKLMNOPQRSTUVWXYZ0123'))
        ->toBe('https://example.com/hook/****');

    // Provider error scrubs >= 4 char submitted strings while preserving < 4 char tokens.
    expect($delivery->last_error_message)->not->toContain($plaintextEmail)
        ->and($delivery->last_error_message)->toContain(Redactor::MASK)
        ->and($delivery->last_error_message)->toContain($shortToken);

    expect(DeliveryResponseClassifier::scrubMessage('Duplicate Alice Smith (ID 42)', ['Alice Smith', '42']))
        ->toBe('Duplicate [REDACTED] (ID 42)');
});

it('reverses down() in reverse FK order and recreates all 5 E03 migration stubs cleanly on SQLite', function (): void {
    $connections = require __DIR__.'/../../database/migrations/create_form_destination_connections_table.php.stub';
    $endpoints = require __DIR__.'/../../database/migrations/create_form_destination_endpoints_table.php.stub';
    $deliveries = require __DIR__.'/../../database/migrations/create_form_webhook_deliveries_table.php.stub';
    $attempts = require __DIR__.'/../../database/migrations/create_form_webhook_delivery_attempts_table.php.stub';
    $idempotency = require __DIR__.'/../../database/migrations/create_form_idempotency_records_table.php.stub';

    // Reverse FK order tear-down.
    $attempts->down();
    $deliveries->down();
    $endpoints->down();
    $connections->down();
    $idempotency->down();

    expect(Schema::hasTable('form_webhook_delivery_attempts'))->toBeFalse()
        ->and(Schema::hasTable('form_webhook_deliveries'))->toBeFalse()
        ->and(Schema::hasTable('form_destination_endpoints'))->toBeFalse()
        ->and(Schema::hasTable('form_destination_connections'))->toBeFalse()
        ->and(Schema::hasTable('form_idempotency_records'))->toBeFalse();

    // Forward FK order recreate.
    $connections->up();
    $endpoints->up();
    $deliveries->up();
    $attempts->up();
    $idempotency->up();

    expect(Schema::hasTable('form_destination_connections'))->toBeTrue()
        ->and(Schema::hasTable('form_destination_endpoints'))->toBeTrue()
        ->and(Schema::hasTable('form_webhook_deliveries'))->toBeTrue()
        ->and(Schema::hasTable('form_webhook_delivery_attempts'))->toBeTrue()
        ->and(Schema::hasTable('form_idempotency_records'))->toBeTrue();

    // Foreign key constraint enforces endpoint existence, and deleting a connection nulls endpoint.connection_id.
    expect(static function (): void {
        FormWebhookDelivery::query()->create([
            'endpoint_id' => (string) Str::ulid(),
            'endpoint_key' => 'missing',
            'driver' => 'webhook',
            'form_key' => 'f',
            'event' => 'submission.created',
            'idempotency_key' => hash('sha256', 'fk-fail'),
            'request_target' => 'https://hooks.example.com/hook',
            'request_body_sha256' => hash('sha256', '{}'),
        ]);
    })->toThrow(QueryException::class);

    $connection = FormDestinationConnection::query()->create([
        'key' => 'google-main',
        'driver' => 'google',
        'auth_type' => 'service_account',
    ]);
    $endpoint = e03dhCreateEndpoint(['connection_id' => $connection->id]);
    $connection->delete();
    expect($endpoint->fresh()?->connection_id)->toBeNull();
});
