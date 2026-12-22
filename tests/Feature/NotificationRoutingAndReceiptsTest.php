<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Contracts\DnsResolverContract;
use Eidos\Forms\Contracts\PdfDriverContract;
use Eidos\Forms\Destinations\DeliveryService;
use Eidos\Forms\Destinations\DestinationDispatcher;
use Eidos\Forms\Destinations\DestinationHttpClientFactory;
use Eidos\Forms\Destinations\DestinationRegistry;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Eidos\Forms\Drivers\Pdf\PdfManager;
use Eidos\Forms\Drivers\Pdf\PdfOptions;
use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Events\GuestResumeConsumed;
use Eidos\Forms\Events\GuestResumeLinkIssued;
use Eidos\Forms\Events\GuestResumeRevoked;
use Eidos\Forms\Events\NotificationFailed;
use Eidos\Forms\Events\NotificationQueued;
use Eidos\Forms\Events\NotificationSent;
use Eidos\Forms\Events\NotificationSkipped;
use Eidos\Forms\Events\ReceiptPdfGenerated;
use Eidos\Forms\Events\RecipientUnsubscribed;
use Eidos\Forms\Events\SubmissionProcessed;
use Eidos\Forms\Exceptions\InvalidDestinationConfigException;
use Eidos\Forms\Exceptions\NotificationConfigurationException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Facades\Privacy;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Jobs\DeliverDestinationJob;
use Eidos\Forms\Jobs\SendFormNotificationJob;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Notifications\AnswerPipingRenderer;
use Eidos\Forms\Notifications\Attachment;
use Eidos\Forms\Notifications\Channels\SlackWebhookChannel;
use Eidos\Forms\Notifications\Channels\TeamsWebhookChannel;
use Eidos\Forms\Notifications\FormSubmissionNotification;
use Eidos\Forms\Notifications\Models\FormNotificationLog;
use Eidos\Forms\Notifications\Models\FormNotificationSuppression;
use Eidos\Forms\Notifications\NotificationDispatcher;
use Eidos\Forms\Notifications\NotificationRule;
use Eidos\Forms\Notifications\NotificationTrigger;
use Eidos\Forms\Notifications\Receipt;
use Eidos\Forms\Notifications\ReceiptPdfRenderer;
use Eidos\Forms\Notifications\Recipient;
use Eidos\Forms\Notifications\SuppressionList;
use Eidos\Forms\Privacy\Dsr\DsrExportWriter;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Dsr\SubjectIndex;
use Eidos\Forms\Privacy\ErasureStrategy;
use Eidos\Forms\Privacy\Resources\NotificationLogsPrivacyResource;
use Eidos\Forms\Privacy\Resources\NotificationSuppressionsPrivacyResource;
use Eidos\Forms\Privacy\Retention\AnonymisationPlan;
use Eidos\Forms\Privacy\Retention\Anonymiser;
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\NullTenantResolver;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Support\WebhookUrlGuard;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;

final class E02NotifRoutingForm extends AbstractForm
{
    public function id(): string
    {
        return 'e02-notif-routing';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/e02-notif-routing', 'POST')
            ->storeSubmissions(true, guestEmailField: 'email')
            ->notifications([
                NotificationRule::make('high_value')
                    ->when('amount', Operator::Gte, 1000)
                    ->to(Recipient::email('vip@example.com'))
                    ->via(['mail'])
                    ->subject('High value {{ $submission.reference }}'),
                NotificationRule::make('low_value')
                    ->whenAst([
                        'op' => 'and',
                        'rules' => [
                            ['op' => 'lt', 'field' => 'amount', 'value' => 1000],
                        ],
                    ])
                    ->to(Recipient::email('ops@example.com'))
                    ->via(['mail'])
                    ->subject('Standard {{ $submission.reference }}'),
            ]);
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full name'),
            TextInput::make('email')->email()->label('Email'),
            TextInput::make('amount')->label('Amount'),
            TextInput::make('ssn')->redacted()->label('SSN'),
            TextInput::make('tax_id')->encrypted()->label('Tax ID'),
            TextInput::make('medical_note')->sensitive()->label('Medical Note'),
            PasswordInput::make('account_password')->label('Password'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E02NotifReceiptForm extends AbstractForm
{
    public function id(): string
    {
        return 'e02-notif-receipt';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/e02-notif-receipt', 'POST')
            ->storeSubmissions(true, guestEmailField: 'email')
            ->receipt(
                Receipt::make()
                    ->subject('Receipt for {{ $submission.reference }}')
                    ->intro('Thank you, {{ full_name }}.')
                    ->includeSummary()
                    ->attachPdf(true, 'receipt-{reference}.pdf')
                    ->resendOnEdit(true),
            );
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full name'),
            TextInput::make('email')->email()->label('Email'),
            TextInput::make('secret_note')->redacted()->label('Secret note'),
            TextInput::make('ssn')->encrypted()->label('SSN'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E02NotifAnswerRecipientForm extends AbstractForm
{
    public function id(): string
    {
        return 'e02-notif-answer-recipient';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/e02-notif-answer-recipient', 'POST')
            ->storeSubmissions(true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('contact_email')->email()->label('Contact email'),
            TextInput::make('note')->label('Note'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E02NotifNoStorageForm extends AbstractForm
{
    public function id(): string
    {
        return 'e02-notif-no-storage';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/test/e02-notif-no-storage', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('email')->email()->label('Email'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E02NotifAdminForm extends AbstractForm
{
    public function id(): string
    {
        return 'e02-notif-admin';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/e02-notif-admin', 'POST')
            ->storeSubmissions(true, guestEmailField: 'email')
            ->notification(
                NotificationRule::make('ops_alert')
                    ->label('Ops Alert')
                    ->to(Recipient::email('ops@example.com'))
                    ->via(['mail'])
                    ->subject('Ops alert {{ $submission.reference }}'),
            );
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full name'),
            TextInput::make('email')->email()->label('Email'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

/**
 * @param  array<string, mixed>  $payload
 * @param  array<string, mixed>  $overrides
 */
function e02NotifCreateSubmission(
    AbstractForm $form,
    array $payload,
    array $overrides = [],
): FormSubmission {
    $attributes = [
        'tenant_id' => null,
        'reference' => 'FB-'.strtoupper(Str::random(8)),
        'form_key' => $form->id(),
        'form_class' => $form::class,
        'form_version' => 1,
        'schema_hash' => hash('sha256', $form->id()),
        'status' => 'submitted',
        'processing_status' => 'processed',
        'guest_email' => 'alice@example.com',
        'guest_email_hash' => GuestResumeService::hashEmail('alice@example.com'),
        'payload' => $payload,
        'display_snapshot' => [],
        'meta' => [],
        'submitted_at' => CarbonImmutable::now('UTC'),
        'transient' => false,
        ...$overrides,
    ];

    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create($attributes);

    return $submission;
}

/**
 * @param  list<string>  $ips
 */
function e02NotifBindFakeDns(array $ips): void
{
    $resolver = new class($ips) implements DnsResolverContract
    {
        /**
         * @param  list<string>  $ips
         */
        public function __construct(private readonly array $ips) {}

        public function resolve(string $host): array
        {
            return $this->ips;
        }
    };

    app()->instance(DnsResolverContract::class, $resolver);
    app()->singleton(
        DestinationHttpClientFactory::class,
        static fn (): DestinationHttpClientFactory => new DestinationHttpClientFactory(
            dnsResolver: $resolver,
            urlGuard: new WebhookUrlGuard(static fn (string $host): array => $resolver->resolve($host)),
        ),
    );
    app()->forgetInstance(SlackWebhookChannel::class);
    app()->forgetInstance(TeamsWebhookChannel::class);
    app()->forgetInstance(DestinationRegistry::class);
    app()->forgetInstance(DeliveryService::class);
    app()->forgetInstance(DestinationDispatcher::class);
}

function e02NotifConfigureHeaderTenant(): void
{
    FormBuilder::resolveTenantUsing(static function (?Request $request): ?string {
        $tenant = $request?->header('X-Tenant-Id');

        return is_string($tenant) && trim($tenant) !== '' ? trim($tenant) : null;
    });
}

function e02NotifMountAdminRoutes(Router $router): Closure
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

/**
 * @return array<string, mixed>
 */
function e02NotifReadZipJson(string $zipPath, string $entryName): array
{
    $zip = new ZipArchive;
    $opened = $zip->open($zipPath);
    expect($opened)->toBeTrue();

    try {
        $raw = $zip->getFromName($entryName);
        expect($raw)->toBeString();
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    } finally {
        $zip->close();
    }
}

beforeEach(function (): void {
    config()->set('form-builder.notifications.enabled', true);
    config()->set('form-builder.integrations.enabled', false);
    config()->set('form-builder.admin.enabled', false);
    config()->set('form-builder.notifications.unsubscribe_inertia_component', null);
    config()->set('form-builder.receipts.pdf.include_encrypted', false);
    config()->set('form-builder.tenancy.resolver', NullTenantResolver::class);
    config()->set('form-builder.tenancy.strict', false);
    FormBuilder::resolveTenantUsing(null);
    app(TenantContext::class)->flush();
    FormBuilder::register(E02NotifRoutingForm::class);
    FormBuilder::register(E02NotifReceiptForm::class);
    FormBuilder::register(E02NotifAnswerRecipientForm::class);
    FormBuilder::register(E02NotifNoStorageForm::class);
    FormBuilder::register(E02NotifAdminForm::class);
});

afterEach(function (): void {
    FormBuilder::resolveTenantUsing(null);
    app(TenantContext::class)->flush();
    CarbonImmutable::setTestNow();
});

it('routes conditional NotificationRule AST rules and deduplicates via dedupe_key on double SubmissionProcessed dispatch', function (): void {
    Queue::fake();
    Event::fake([NotificationQueued::class]);

    $form = E02NotifRoutingForm::make();
    $highSubmission = e02NotifCreateSubmission($form, ['full_name' => 'Big Buyer', 'email' => 'alice@example.com', 'amount' => 1500]);

    // Dispatch twice to verify dedupe_key idempotency.
    event(new SubmissionProcessed($highSubmission));
    event(new SubmissionProcessed($highSubmission));

    Queue::assertPushed(SendFormNotificationJob::class, 1);
    $logs = FormNotificationLog::query()->where('submission_id', $highSubmission->id)->get();
    expect($logs)->toHaveCount(1);
    expect($logs[0]->rule_key)->toBe('high_value');
    expect($logs[0]->status)->toBe(FormNotificationLog::STATUS_QUEUED);
    expect($logs[0]->recipient_display)->toBe('v•••@e•••.com');
    expect($logs[0]->dedupe_key)->toBe(NotificationDispatcher::computeDedupeKey(
        ruleKey: 'high_value',
        triggerKey: 'processed',
        submissionId: $highSubmission->id,
        roundPart: $highSubmission->workflow_round,
        channel: 'mail',
        recipientHash: SuppressionList::hashEmail('vip@example.com'),
    ));

    Event::assertDispatchedTimes(NotificationQueued::class, 1);

    // Lower value matches only low_value AST rule.
    $lowSubmission = e02NotifCreateSubmission($form, ['full_name' => 'Small Buyer', 'email' => 'alice@example.com', 'amount' => 250]);
    event(new SubmissionProcessed($lowSubmission));

    Queue::assertPushed(SendFormNotificationJob::class, 2);
    $lowLogs = FormNotificationLog::query()->where('submission_id', $lowSubmission->id)->get();
    expect($lowLogs)->toHaveCount(1);
    expect($lowLogs[0]->rule_key)->toBe('low_value');
    expect($lowLogs[0]->recipient_display)->toBe('o•••@e•••.com');
});

it('redacts sensitive fields unless revealed, enforces server-only submission vars, escapes per sink, and renders single-pass', function (): void {
    $form = E02NotifRoutingForm::make();
    $metadata = AnswerPipingRenderer::collectFieldMetadata($form, recipient: null);

    expect($metadata['redacted'])->toContain('ssn', 'tax_id', 'medical_note', 'account_password');
    expect($metadata['encrypted'])->toContain('tax_id');

    $values = [
        'full_name' => '{{ ssn }}',
        'ssn' => '123-45-6789',
        'tax_id' => 'TAX-SECRET',
        'medical_note' => 'CONFIDENTIAL',
        'account_password' => 'hunter2',
        'wrapped' => FieldEncryption::encryptValue('MARKER-SECRET', 'scope'),
    ];

    $redacted = AnswerPipingRenderer::render(
        template: '{{ ssn | default:"leak" }}|{{ tax_id }}|{{ medical_note }}|{{ account_password }}|{{ wrapped }}|{{ full_name }}',
        values: $values,
        sink: AnswerPipingRenderer::SINK_PLAIN,
        redactedPaths: $metadata['redacted'],
    );
    expect($redacted)->toBe('[REDACTED]|[REDACTED]|[REDACTED]|[REDACTED]|[REDACTED]|{{ ssn }}');

    // revealFields un-redacts only explicitly allowed paths.
    $revealed = AnswerPipingRenderer::render(
        template: '{{ ssn }}|{{ tax_id }}|{{ medical_note }}|{{ account_password }}',
        values: $values,
        sink: AnswerPipingRenderer::SINK_PLAIN,
        redactedPaths: $metadata['redacted'],
        revealFields: ['ssn'],
    );
    expect($revealed)->toBe('123-45-6789|[REDACTED]|[REDACTED]|[REDACTED]');

    // Server-only $submission.* variables: inbox_url restricted strictly to staff recipients.
    $submission = e02NotifCreateSubmission($form, $values);
    $nonStaffVars = AnswerPipingRenderer::buildSubmissionVariables(
        submission: $submission,
        formLabel: 'Routing Form',
        viewUrl: 'https://app.test/view',
        editUrl: 'https://app.test/edit',
        inboxUrl: 'https://app.test/inbox/secret',
        isStaffRecipient: false,
    );
    $nonStaffOut = AnswerPipingRenderer::render(
        template: '{{ $submission.reference }}|{{ $submission.view_url }}|{{ $submission.inbox_url }}',
        values: [],
        submissionVars: $nonStaffVars,
        isStaffRecipient: false,
    );
    expect($nonStaffOut)->toBe("{$submission->reference}|https://app.test/view|");

    $staffVars = AnswerPipingRenderer::buildSubmissionVariables(
        submission: $submission,
        formLabel: 'Routing Form',
        inboxUrl: 'https://app.test/inbox/secret',
        isStaffRecipient: true,
    );
    $staffOut = AnswerPipingRenderer::render(
        template: '{{ $submission.inbox_url }}',
        values: [],
        submissionVars: $staffVars,
        isStaffRecipient: true,
    );
    expect($staffOut)->toBe('https://app.test/inbox/secret');

    // Sink-specific escaping.
    $rawInput = '<tag attr="x">&\'y\' *b* _i_ [l](u) ~s~ `c` |p|';
    expect(AnswerPipingRenderer::render('{{ v }}', ['v' => $rawInput], AnswerPipingRenderer::SINK_HTML))
        ->toContain('&lt;tag attr=&quot;x&quot;&gt;&amp;&#039;y&#039;');
    expect(AnswerPipingRenderer::render('{{ v }}', ['v' => $rawInput], AnswerPipingRenderer::SINK_XML))
        ->toContain('&lt;tag attr=&quot;x&quot;&gt;&amp;&apos;y&apos;');
    expect(AnswerPipingRenderer::render('{{ v }}', ['v' => 'A & B <@U123> > C'], AnswerPipingRenderer::SINK_SLACK))
        ->toBe('A &amp; B &lt;@U123&gt; &gt; C');
    expect(AnswerPipingRenderer::render('{{ v }}', ['v' => '*b* _i_ <t> [l](u) ~s~ `c` |p|'], AnswerPipingRenderer::SINK_TEAMS))
        ->toBe('\\*b\\* \\_i\\_ \\<t\\> \\[l\\]\\(u\\) \\~s\\~ \\`c\\` \\|p\\|');
    expect(AnswerPipingRenderer::sanitizeSingleLine("Hi\r\nBcc: evil@example.com\0"))
        ->toBe('HiBcc: evil@example.com');
});

it('enforces Recipient::fromField(), unique keys, and Attachment::submissionPdf() compile guards', function (): void {
    $form = E02NotifAnswerRecipientForm::make();

    $missingAllow = NotificationRule::make('r1')->to(Recipient::fromField('contact_email'));
    expect(static fn () => $missingAllow->compileCheck($form))
        ->toThrow(NotificationConfigurationException::class);

    $unknownField = NotificationRule::make('r2')
        ->allowAnswerRecipients()
        ->to(Recipient::fromField('missing_email'));
    expect(static fn () => $unknownField->compileCheck($form))
        ->toThrow(NotificationConfigurationException::class);

    $nonEmailField = NotificationRule::make('r3')
        ->allowAnswerRecipients()
        ->to(Recipient::fromField('note'));
    expect(static fn () => $nonEmailField->compileCheck($form))
        ->toThrow(NotificationConfigurationException::class);

    $valid = NotificationRule::make('r4')
        ->allowAnswerRecipients()
        ->to(Recipient::fromField('contact_email'));
    $valid->compileCheck($form);

    expect(static fn () => NotificationRule::assertUniqueRuleKeys([
        NotificationRule::make('dup'),
        NotificationRule::make('dup'),
    ]))->toThrow(NotificationConfigurationException::class);

    $pdfWithoutStorage = NotificationRule::make('pdf_rule')->attach(Attachment::submissionPdf());
    expect(static fn () => $pdfWithoutStorage->compileCheck(E02NotifNoStorageForm::make()))
        ->toThrow(NotificationConfigurationException::class);
});

it('sends Slack and Teams notifications directly via E03 builders with SSRF guard, retired connector rejection, and zero double-escaping', function (): void {
    Http::fake(['*' => Http::response('ok', 200)]);

    e02NotifBindFakeDns(['93.184.216.34']);

    $slackUrl = 'https://hooks.slack.com/services/T000111/B000222/SECRETTOKENXYZ987654';
    $teamsUrl = 'https://prod-01.westus.logic.azure.com/workflows/wf123/triggers/manual/paths/invoke';
    config()->set('form-builder.notifications.slack_webhooks.alerts', $slackUrl);
    config()->set('form-builder.notifications.teams_webhooks.ops', $teamsUrl);
    config()->set('form-builder.integrations.enabled', false);

    // Retired Office 365 Connector URLs are rejected with teams_connector_retired.
    $teamsChannel = app(TeamsWebhookChannel::class);
    foreach ([
        'https://contoso.webhook.office.com/webhookb2/abc/IncomingWebhook/def',
        'https://outlook.office.com/webhook/abc@def/IncomingWebhook/123',
    ] as $retiredUrl) {
        try {
            $teamsChannel->sendPayload($retiredUrl, ['subject' => 'Hi']);
            $this->fail('Expected retired O365 connector URL to throw.');
        } catch (InvalidDestinationConfigException $exception) {
            expect($exception->errorCode)->toBe(FormErrorCode::TeamsConnectorRetired->value);
        }
    }

    // Disallowed hosts rejected.
    expect(static fn () => app(SlackWebhookChannel::class)->sendPayload(
        'https://evil.example.com/services/T1/B1/secret',
        ['subject' => 'Hi'],
    ))->toThrow(InvalidDestinationConfigException::class);

    expect(static fn () => $teamsChannel->sendPayload(
        'https://evil-logic.azure.com/workflows/abc',
        ['subject' => 'Hi'],
    ))->toThrow(InvalidDestinationConfigException::class);

    $slackPiped = AnswerPipingRenderer::render('{{ msg }}', ['msg' => 'A & B <@U123> > C'], AnswerPipingRenderer::SINK_SLACK);
    $teamsPiped = AnswerPipingRenderer::render('{{ msg }}', ['msg' => '*bold* _it_ <tag>'], AnswerPipingRenderer::SINK_TEAMS);

    $slackNotification = new FormSubmissionNotification(
        ruleKey: 'slack_rule',
        formKey: 'e02-notif-routing',
        submissionId: '01JTESTSUBMISSION000000001',
        submissionReference: 'FB-SLACK1',
        trigger: 'processed',
        channel: 'slack_webhook',
        category: FormNotificationLog::CATEGORY_TRANSACTIONAL,
        subject: 'New submission',
        summary: ['Message' => $slackPiped],
        routeKey: 'alerts',
    );
    $teamsNotification = new FormSubmissionNotification(
        ruleKey: 'teams_rule',
        formKey: 'e02-notif-routing',
        submissionId: '01JTESTSUBMISSION000000001',
        submissionReference: 'FB-TEAMS1',
        trigger: 'processed',
        channel: 'teams',
        category: FormNotificationLog::CATEGORY_TRANSACTIONAL,
        subject: 'New submission',
        summary: ['Message' => $teamsPiped],
        routeKey: 'ops',
    );

    // Direct mode (integrations.enabled = false): SSRF-guarded HTTP client, zero delivery rows, zero double-escaping.
    app(SlackWebhookChannel::class)->send(new AnonymousNotifiable, $slackNotification);
    $teamsChannel->send(new AnonymousNotifiable, $teamsNotification);

    expect(FormWebhookDelivery::query()->count())->toBe(0);
    Http::assertSent(static function (HttpClientRequest $request) use ($slackUrl): bool {
        if ($request->url() !== $slackUrl) {
            return false;
        }
        $body = $request->body();

        return str_contains($body, '"blocks"')
            && str_contains($body, 'A &amp; B &lt;@U123&gt; &gt; C')
            && ! str_contains($body, '&amp;amp;')
            && ! str_contains($body, '&amp;lt;');
    });
    Http::assertSent(static function (HttpClientRequest $request) use ($teamsUrl): bool {
        if ($request->url() !== $teamsUrl) {
            return false;
        }
        $decoded = json_decode($request->body(), true);
        if (! is_array($decoded)) {
            return false;
        }
        $card = $decoded['attachments'][0]['content'] ?? null;
        $factValue = $card['body'][1]['facts'][0]['value'] ?? '';

        return is_array($card)
            && ($card['type'] ?? null) === 'AdaptiveCard'
            && ($card['version'] ?? null) === '1.4'
            && $factValue === '\\*bold\\* \\_it\\_ \\<tag\\>'
            && ! str_contains($factValue, '\\\\\\*');
    });

    // SSRF guard blocks private IPs.
    e02NotifBindFakeDns(['127.0.0.1']);
    try {
        app(SlackWebhookChannel::class)->sendPayload($slackUrl, ['subject' => 'SSRF']);
        $this->fail('Expected private IP resolution to be blocked.');
    } catch (InvalidDestinationConfigException $exception) {
        expect($exception->errorCode)->toBe(FormErrorCode::WebhookSecurityError->value);
    }
});

it('routes Slack and Teams notifications through E03 DestinationDispatcher when integrations.enabled is true', function (): void {
    Http::fake(['*' => Http::response('ok', 200)]);
    Queue::fake();

    e02NotifBindFakeDns(['93.184.216.34']);

    $slackUrl = 'https://hooks.slack.com/services/T000111/B000222/SECRETTOKENXYZ987654';
    $teamsUrl = 'https://prod-01.westus.logic.azure.com/workflows/wf123/triggers/manual/paths/invoke';
    config()->set('form-builder.notifications.slack_webhooks.alerts', $slackUrl);
    config()->set('form-builder.notifications.teams_webhooks.ops', $teamsUrl);
    config()->set('form-builder.integrations.enabled', true);

    $slackPiped = AnswerPipingRenderer::render('{{ msg }}', ['msg' => 'A & B <@U123> > C'], AnswerPipingRenderer::SINK_SLACK);
    $teamsPiped = AnswerPipingRenderer::render('{{ msg }}', ['msg' => '*bold* _it_ <tag>'], AnswerPipingRenderer::SINK_TEAMS);

    $slackNotification = new FormSubmissionNotification(
        ruleKey: 'slack_rule',
        formKey: 'e02-notif-routing',
        submissionId: '01JTESTSUBMISSION000000001',
        submissionReference: 'FB-SLACK1',
        trigger: 'processed',
        channel: 'slack_webhook',
        category: FormNotificationLog::CATEGORY_TRANSACTIONAL,
        subject: 'New submission',
        summary: ['Message' => $slackPiped],
        routeKey: 'alerts',
    );
    $teamsNotification = new FormSubmissionNotification(
        ruleKey: 'teams_rule',
        formKey: 'e02-notif-routing',
        submissionId: '01JTESTSUBMISSION000000001',
        submissionReference: 'FB-TEAMS1',
        trigger: 'processed',
        channel: 'teams',
        category: FormNotificationLog::CATEGORY_TRANSACTIONAL,
        subject: 'New submission',
        summary: ['Message' => $teamsPiped],
        routeKey: 'ops',
    );

    app(SlackWebhookChannel::class)->send(new AnonymousNotifiable, $slackNotification);
    app(TeamsWebhookChannel::class)->send(new AnonymousNotifiable, $teamsNotification);

    Http::assertNothingSent();
    Queue::assertPushed(DeliverDestinationJob::class, 2);

    $deliveries = FormWebhookDelivery::query()->orderBy('driver')->get();
    expect($deliveries)->toHaveCount(2);

    $slackDelivery = $deliveries->firstWhere('driver', 'slack');
    expect($slackDelivery)->toBeInstanceOf(FormWebhookDelivery::class);
    assert($slackDelivery instanceof FormWebhookDelivery);
    expect($slackDelivery->endpoint_key)->toBe('notify.slack.alerts');
    expect($slackDelivery->triggered_by)->toBe('notification');
    expect($slackDelivery->request_target)->toContain('****');
    expect($slackDelivery->request_target)->not->toContain('SECRETTOKENXYZ987654');
    expect((string) $slackDelivery->request_body)->toContain('A &amp; B &lt;@U123&gt; &gt; C');
    expect((string) $slackDelivery->request_body)->not->toContain('&amp;amp;');

    $teamsDelivery = $deliveries->firstWhere('driver', 'teams');
    expect($teamsDelivery)->toBeInstanceOf(FormWebhookDelivery::class);
    assert($teamsDelivery instanceof FormWebhookDelivery);
    expect($teamsDelivery->endpoint_key)->toBe('notify.teams.ops');
    expect($teamsDelivery->triggered_by)->toBe('notification');
    $teamsDecoded = json_decode((string) $teamsDelivery->request_body, true, 512, JSON_THROW_ON_ERROR);
    expect($teamsDecoded['attachments'][0]['content']['version'] ?? null)->toBe('1.4');
    expect($teamsDecoded['attachments'][0]['content']['body'][1]['facts'][0]['value'] ?? null)
        ->toBe('\\*bold\\* \\_it\\_ \\<tag\\>');
});

it('enforces SuppressionList category rules, tenant isolation, and non-downgrade precedence', function (): void {
    Event::fake([RecipientUnsubscribed::class]);
    $suppressions = app(SuppressionList::class);

    // Unsubscribe suppresses reminders only (still allows transactional).
    $suppressions->suppress('reminder-only@example.com', FormNotificationSuppression::REASON_UNSUBSCRIBE, 'form:intake', 'tenant-a');
    expect($suppressions->isSuppressed('reminder-only@example.com', FormNotificationLog::CATEGORY_REMINDER, 'intake', 'tenant-a'))->toBeTrue();
    expect($suppressions->isSuppressed('reminder-only@example.com', FormNotificationLog::CATEGORY_REMINDER, 'other', 'tenant-a'))->toBeFalse();
    expect($suppressions->isSuppressed('reminder-only@example.com', FormNotificationLog::CATEGORY_TRANSACTIONAL, 'intake', 'tenant-a'))->toBeFalse();
    expect($suppressions->isSuppressed('reminder-only@example.com', FormNotificationLog::CATEGORY_REMINDER, 'intake', 'tenant-b'))->toBeFalse();

    // Bounce, complaint, and manual suppress both reminder and transactional and never downgrade to unsubscribe.
    foreach ([
        FormNotificationSuppression::REASON_BOUNCE,
        FormNotificationSuppression::REASON_COMPLAINT,
        FormNotificationSuppression::REASON_MANUAL,
    ] as $hardReason) {
        $email = $hardReason.'@example.com';
        $hash = SuppressionList::hashEmail($email);
        $suppressions->suppressHash($hash, $hardReason);

        expect($suppressions->isHashSuppressed($hash, FormNotificationLog::CATEGORY_REMINDER))->toBeTrue();
        expect($suppressions->isHashSuppressed($hash, FormNotificationLog::CATEGORY_TRANSACTIONAL))->toBeTrue();

        $afterDowngradeAttempt = $suppressions->suppressHash($hash, FormNotificationSuppression::REASON_UNSUBSCRIBE);
        expect($afterDowngradeAttempt->reason)->toBe($hardReason);
    }

    // Upgrading unsubscribe to bounce is permitted.
    $upgradeHash = SuppressionList::hashEmail('upgrade@example.com');
    $suppressions->suppressHash($upgradeHash, FormNotificationSuppression::REASON_UNSUBSCRIBE);
    expect($suppressions->suppressHash($upgradeHash, FormNotificationSuppression::REASON_BOUNCE)->reason)
        ->toBe(FormNotificationSuppression::REASON_BOUNCE);

    Event::assertDispatched(RecipientUnsubscribed::class, static function (RecipientUnsubscribed $event): bool {
        return ! str_contains(json_encode($event->toArray(), JSON_THROW_ON_ERROR), '@example.com');
    });
});

it('serves signed unsubscribe endpoints with HTML, JSON, optional Inertia, and CSRF-exempt RFC 8058 one-click POST', function (): void {
    $emailHash = SuppressionList::hashEmail('unsub@example.com');
    $params = ['email_hash' => $emailHash, 'scope' => 'all'];

    $showUrl = URL::signedRoute('form-builder.notifications.unsubscribe.show', $params);
    $storeUrl = URL::signedRoute('form-builder.notifications.unsubscribe.store', $params);
    $oneClickUrl = URL::signedRoute('form-builder.notifications.unsubscribe.one-click', $params);

    // Unsigned / tampered URLs return 403.
    $this->get('/_form-builder/notifications/unsubscribe?email_hash='.$emailHash.'&scope=all')
        ->assertStatus(403)
        ->assertJsonPath('code', FormErrorCode::Forbidden->value);
    $this->post($storeUrl.'&tampered=1')
        ->assertStatus(403)
        ->assertJsonPath('code', FormErrorCode::Forbidden->value);
    $this->post($oneClickUrl.'&tampered=1')
        ->assertStatus(403)
        ->assertJsonPath('code', FormErrorCode::Forbidden->value);

    // Signed GET is side-effect-free across HTML, JSON, and optional Inertia modes.
    $html = $this->get($showUrl);
    $html->assertOk();
    expect((string) $html->headers->get('Cache-Control'))->toContain('no-store');
    expect((string) $html->headers->get('Referrer-Policy'))->toBe('no-referrer');
    expect((string) $html->getContent())->toContain('<form method="POST"');
    expect((string) $html->getContent())->toContain('name="_token"');

    $this->getJson($showUrl)
        ->assertOk()
        ->assertJsonPath('scope', 'all');

    config()->set('form-builder.notifications.unsubscribe_inertia_component', 'FormBuilder/Unsubscribe');
    $this->withHeader('X-Inertia', 'true')
        ->get($showUrl)
        ->assertOk()
        ->assertJsonPath('component', 'FormBuilder/Unsubscribe')
        ->assertJsonPath('props.scope', 'all');

    expect(FormNotificationSuppression::query()->count())->toBe(0);

    // RFC 8058 one-click route excludes ValidateCsrfToken middleware.
    $oneClickRoute = app('router')->getRoutes()->getByName('form-builder.notifications.unsubscribe.one-click');
    expect($oneClickRoute)->not->toBeNull();
    assert($oneClickRoute !== null);
    expect($oneClickRoute->excludedMiddleware())->toContain(ValidateCsrfToken::class);

    // Missing, invalid, or query-only body returns 422 without suppressing.
    $this->call('POST', $oneClickUrl, [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], '')
        ->assertStatus(422)
        ->assertJsonPath('code', FormErrorCode::ValidationFailed->value);
    $this->call('POST', $oneClickUrl, [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], 'List-Unsubscribe=Wrong')
        ->assertStatus(422)
        ->assertJsonPath('code', FormErrorCode::ValidationFailed->value);

    $queryOnlyUrl = URL::signedRoute('form-builder.notifications.unsubscribe.one-click', [
        ...$params,
        'List-Unsubscribe' => 'One-Click',
    ]);
    $this->call('POST', $queryOnlyUrl, [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], '')
        ->assertStatus(422)
        ->assertJsonPath('code', FormErrorCode::ValidationFailed->value);
    expect(FormNotificationSuppression::query()->count())->toBe(0);

    // Valid RFC 8058 POST body suppresses with reason unsubscribe.
    $this->call('POST', $oneClickUrl, [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], 'List-Unsubscribe=One-Click')
        ->assertOk();

    $row = FormNotificationSuppression::query()->where('email_hash', $emailHash)->first();
    expect($row)->toBeInstanceOf(FormNotificationSuppression::class);
    assert($row instanceof FormNotificationSuppression);
    expect($row->reason)->toBe(FormNotificationSuppression::REASON_UNSUBSCRIBE);

    // Standard signed POST also succeeds with JSON confirmation.
    $this->postJson($storeUrl)
        ->assertOk()
        ->assertJsonPath('unsubscribed', true)
        ->assertJsonPath('scope', 'all');
});

it('renders Receipt emails with redacted fake PDF attachment, supports resendOnEdit(), RFC 8058 headers, and graceful PDF failure fallback', function (): void {
    $capturedHtml = '';
    $shouldFailPdf = false;

    app(PdfManager::class)->extend('fake', static function () use (&$capturedHtml, &$shouldFailPdf): PdfDriverContract {
        return new class($capturedHtml, $shouldFailPdf) implements PdfDriverContract
        {
            public function __construct(
                private string &$capturedHtml,
                private bool &$shouldFailPdf,
            ) {}

            public function render(string $html, PdfOptions $options): string
            {
                if ($this->shouldFailPdf) {
                    throw new RuntimeException('PDF renderer exploded');
                }

                $this->capturedHtml = $html;

                return '%PDF-1.4 FAKE RECEIPT';
            }
        };
    });
    config()->set('form-builder.receipts.pdf.driver', 'fake');

    $form = E02NotifReceiptForm::make();
    $receipt = $form->getConfig()->getReceipt();
    expect($receipt)->not->toBeNull();
    assert($receipt instanceof Receipt);

    $compiledRule = $receipt->toNotificationRule($form);
    expect($compiledRule->matchesTrigger(NotificationTrigger::processed()))->toBeTrue();
    expect($compiledRule->matchesTrigger(NotificationTrigger::edited()))->toBeTrue();
    expect(Receipt::make()->resendOnEdit(false)->toNotificationRule($form)->matchesTrigger(NotificationTrigger::edited()))->toBeFalse();
    expect(static fn () => Receipt::make()->toNotificationRule(E02NotifNoStorageForm::make()))
        ->toThrow(NotificationConfigurationException::class);

    $submission = e02NotifCreateSubmission($form, [
        'full_name' => 'Jane Doe',
        'email' => 'alice@example.com',
        'secret_note' => 'TOP-SECRET-NOTE',
        'ssn' => '999-88-7777',
    ]);

    // Verify ReceiptPdfRenderer redacts redacted() and omits encrypted() by default.
    Event::fake([ReceiptPdfGenerated::class]);
    $pdf = app(ReceiptPdfRenderer::class)->render($form, $submission, 'receipt-{reference}.pdf');
    expect($pdf['bytes'])->toBe('%PDF-1.4 FAKE RECEIPT');
    expect($pdf['filename'])->toBe("receipt-{$submission->reference}.pdf");
    expect($capturedHtml)->toContain('Jane Doe');
    expect($capturedHtml)->toContain(Redactor::MASK);
    expect($capturedHtml)->not->toContain('TOP-SECRET-NOTE');
    expect($capturedHtml)->not->toContain('999-88-7777');

    Event::assertDispatched(ReceiptPdfGenerated::class, static function (ReceiptPdfGenerated $event): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return $event->bytesLength === strlen('%PDF-1.4 FAKE RECEIPT')
            && ! str_contains($json, 'FAKE RECEIPT')
            && ! str_contains($json, '999-88-7777');
    });

    // Execute full job delivery with PDF attachment.
    Queue::fake();
    Notification::fake();
    $logs = app(NotificationDispatcher::class)->dispatch($form, $submission, NotificationTrigger::processed(), rules: [$compiledRule]);
    expect($logs)->toHaveCount(1);

    $sentJob = null;
    Queue::assertPushed(SendFormNotificationJob::class, static function (SendFormNotificationJob $job) use (&$sentJob): bool {
        $sentJob = $job;

        return true;
    });
    expect($sentJob)->toBeInstanceOf(SendFormNotificationJob::class);
    assert($sentJob instanceof SendFormNotificationJob);
    app()->call([$sentJob, 'handle']);

    Notification::assertSentOnDemand(FormSubmissionNotification::class, static function (FormSubmissionNotification $notification): bool {
        return $notification->ruleKey === Receipt::RULE_KEY
            && count($notification->mailAttachments) === 1
            && $notification->pdfFallbackNotice === null;
    });
    expect($logs[0]->fresh()?->status)->toBe(FormNotificationLog::STATUS_SENT);

    // resendOnEdit() dispatches on edited trigger.
    $editedLogs = app(NotificationDispatcher::class)->dispatch($form, $submission, NotificationTrigger::edited(), rules: [$compiledRule]);
    expect($editedLogs)->toHaveCount(1);
    expect($editedLogs[0]->trigger)->toBe('edited');

    // Graceful fallback: on final attempt, sends receipt without PDF attachment and records notice.
    Notification::fake();
    $shouldFailPdf = true;
    $editedLogs[0]->attempts = 4;
    $editedLogs[0]->save();

    $fallbackJob = null;
    Queue::assertPushed(SendFormNotificationJob::class, static function (SendFormNotificationJob $job) use ($editedLogs, &$fallbackJob): bool {
        if ($job->logId === $editedLogs[0]->id) {
            $fallbackJob = $job;

            return true;
        }

        return false;
    });
    expect($fallbackJob)->toBeInstanceOf(SendFormNotificationJob::class);
    assert($fallbackJob instanceof SendFormNotificationJob);
    app()->call([$fallbackJob, 'handle']);

    Notification::assertSentOnDemand(FormSubmissionNotification::class, static function (FormSubmissionNotification $notification): bool {
        return $notification->mailAttachments === []
            && $notification->pdfFallbackNotice !== null
            && $notification->pdfFallbackNotice !== '';
    });
    $freshFallbackLog = $editedLogs[0]->fresh();
    expect($freshFallbackLog?->status)->toBe(FormNotificationLog::STATUS_SENT);
    expect((string) $freshFallbackLog?->error)->toContain('pdf_generation_failed:');

    // RFC 8058 headers appear only on reminder notifications, never transactional.
    $reminderNotification = new FormSubmissionNotification(
        ruleKey: 'rem',
        formKey: 'e02-notif-receipt',
        submissionId: $submission->id,
        submissionReference: $submission->reference,
        trigger: 'processed',
        channel: 'mail',
        category: FormNotificationLog::CATEGORY_REMINDER,
        subject: 'Reminder',
        unsubscribeUrl: 'https://app.test/unsubscribe?sig=abc',
    );
    $reminderMail = $reminderNotification->toMail(new AnonymousNotifiable);
    $symfonyReminder = new Email;
    foreach ($reminderMail->callbacks as $cb) {
        $cb($symfonyReminder);
    }
    expect($symfonyReminder->getHeaders()->getHeaderBody('List-Unsubscribe'))->toBe('<https://app.test/unsubscribe?sig=abc>');
    expect($symfonyReminder->getHeaders()->getHeaderBody('List-Unsubscribe-Post'))->toBe('List-Unsubscribe=One-Click');

    $txNotification = new FormSubmissionNotification(
        ruleKey: 'tx',
        formKey: 'e02-notif-receipt',
        submissionId: $submission->id,
        submissionReference: $submission->reference,
        trigger: 'processed',
        channel: 'mail',
        category: FormNotificationLog::CATEGORY_TRANSACTIONAL,
        subject: 'Receipt',
        unsubscribeUrl: 'https://app.test/unsubscribe?sig=abc',
    );
    $txMail = $txNotification->toMail(new AnonymousNotifiable);
    $symfonyTx = new Email;
    foreach ($txMail->callbacks as $cb) {
        $cb($symfonyTx);
    }
    expect($symfonyTx->getHeaders()->has('List-Unsubscribe'))->toBeFalse();
});

it('guards SendFormNotificationJob post-erasure and post-deletion and implements ShouldBeEncrypted', function (): void {
    Notification::fake();
    Event::fake([NotificationSkipped::class]);

    $form = E02NotifAdminForm::make();
    $deletedSubmission = e02NotifCreateSubmission($form, ['full_name' => 'Deleted', 'email' => 'alice@example.com']);
    $erasedSubmission = e02NotifCreateSubmission($form, ['full_name' => 'Erased', 'email' => 'alice@example.com']);

    $deletedLog = FormNotificationLog::query()->create([
        'submission_id' => $deletedSubmission->id,
        'form_key' => $form->id(),
        'rule_key' => 'ops_alert',
        'trigger' => 'processed',
        'channel' => 'mail',
        'recipient_hash' => SuppressionList::hashEmail('ops@example.com'),
        'recipient_display' => 'o•••@e•••.com',
        'category' => FormNotificationLog::CATEGORY_TRANSACTIONAL,
        'status' => FormNotificationLog::STATUS_QUEUED,
        'dedupe_key' => hash('sha256', 'deleted-'.$deletedSubmission->id),
    ]);
    $erasedLog = FormNotificationLog::query()->create([
        'submission_id' => $erasedSubmission->id,
        'form_key' => $form->id(),
        'rule_key' => 'ops_alert',
        'trigger' => 'processed',
        'channel' => 'mail',
        'recipient_hash' => SuppressionList::hashEmail('ops@example.com'),
        'recipient_display' => 'o•••@e•••.com',
        'category' => FormNotificationLog::CATEGORY_TRANSACTIONAL,
        'status' => FormNotificationLog::STATUS_QUEUED,
        'dedupe_key' => hash('sha256', 'erased-'.$erasedSubmission->id),
    ]);

    $deletedSubmission->delete();
    $erasedSubmission->anonymised_at = CarbonImmutable::now('UTC');
    $erasedSubmission->save();

    $deletedJob = new SendFormNotificationJob(
        logId: $deletedLog->id,
        formKey: $form->id(),
        submissionId: $deletedSubmission->id,
        draftId: null,
        tenantId: null,
        channel: 'mail',
        category: FormNotificationLog::CATEGORY_TRANSACTIONAL,
        ruleKey: 'ops_alert',
        trigger: 'processed',
        recipientKind: 'anonymous',
        recipientHash: SuppressionList::hashEmail('ops@example.com'),
        recipientRef: ['route' => 'ops@example.com'],
        rendered: ['subject' => 'Should skip'],
    );
    expect($deletedJob)->toBeInstanceOf(ShouldQueue::class);
    expect($deletedJob)->toBeInstanceOf(ShouldBeEncrypted::class);

    $erasedJob = new SendFormNotificationJob(
        logId: $erasedLog->id,
        formKey: $form->id(),
        submissionId: $erasedSubmission->id,
        draftId: null,
        tenantId: null,
        channel: 'mail',
        category: FormNotificationLog::CATEGORY_TRANSACTIONAL,
        ruleKey: 'ops_alert',
        trigger: 'processed',
        recipientKind: 'anonymous',
        recipientHash: SuppressionList::hashEmail('ops@example.com'),
        recipientRef: ['route' => 'ops@example.com'],
        rendered: ['subject' => 'Should skip'],
    );

    app()->call([$deletedJob, 'handle']);
    app()->call([$erasedJob, 'handle']);

    Notification::assertNothingSent();
    expect($deletedLog->fresh()?->status)->toBe(FormNotificationLog::STATUS_SKIPPED);
    expect($deletedLog->fresh()?->skip_reason)->toBe(FormNotificationLog::SKIP_SUBMISSION_DELETED);
    expect($erasedLog->fresh()?->status)->toBe(FormNotificationLog::STATUS_SKIPPED);
    expect($erasedLog->fresh()?->skip_reason)->toBe(FormNotificationLog::SKIP_SUBMISSION_ERASED);
    Event::assertDispatchedTimes(NotificationSkipped::class, 2);
});

it('gates admin inbox notification endpoints behind admin.enabled, Gate abilities, tenant 404 isolation, 409 suppressed, and 422 not_resendable', function (): void {
    Queue::fake();

    // Default admin.enabled = false -> 404.
    expect(config('form-builder.admin.enabled'))->toBeFalse();
    $this->getJson('/form-builder/admin/inbox/e02-notif-admin/submissions/abc/notifications')->assertNotFound();

    e02NotifConfigureHeaderTenant();
    config()->set('form-builder.admin.enabled', true);

    /** @var TestUser $viewer */
    $viewer = TestUser::query()->create(['name' => 'Viewer', 'email' => 'viewer@example.test', 'role' => 'viewer', 'password' => 'secret']);
    /** @var TestUser $manager */
    $manager = TestUser::query()->create(['name' => 'Manager', 'email' => 'manager@example.test', 'role' => 'admin', 'password' => 'secret']);
    Gate::define('form-builder.inbox.view', static fn (TestUser $user): bool => in_array($user->role, ['viewer', 'admin'], true));
    Gate::define('form-builder.inbox.manage', static fn (TestUser $user): bool => $user->role === 'admin');

    $restoreRoutes = e02NotifMountAdminRoutes(app('router'));
    try {
        $form = E02NotifAdminForm::make();
        $submission = e02NotifCreateSubmission($form, ['full_name' => 'Tenant A', 'email' => 'alice@example.com'], ['tenant_id' => 'tenant-a']);
        $mailLog = FormNotificationLog::query()->create([
            'tenant_id' => 'tenant-a',
            'submission_id' => $submission->id,
            'form_key' => $form->id(),
            'rule_key' => 'ops_alert',
            'trigger' => 'processed',
            'channel' => 'mail',
            'recipient_hash' => SuppressionList::hashEmail('ops@example.com'),
            'recipient_display' => 'o•••@e•••.com',
            'category' => FormNotificationLog::CATEGORY_TRANSACTIONAL,
            'status' => FormNotificationLog::STATUS_FAILED,
            'dedupe_key' => hash('sha256', 'admin-mail-'.$submission->id),
        ]);
        $dbLog = FormNotificationLog::query()->create([
            'tenant_id' => 'tenant-a',
            'submission_id' => $submission->id,
            'form_key' => $form->id(),
            'rule_key' => 'ops_alert',
            'trigger' => 'processed',
            'channel' => 'database',
            'recipient_hash' => NotificationDispatcher::hashRecipient('database', 'user:1'),
            'recipient_display' => 'User #1',
            'category' => FormNotificationLog::CATEGORY_TRANSACTIONAL,
            'status' => FormNotificationLog::STATUS_SENT,
            'dedupe_key' => hash('sha256', 'admin-db-'.$submission->id),
        ]);

        $indexUrl = "/form-builder/admin/inbox/{$form->id()}/submissions/{$submission->id}/notifications";
        $resendMailUrl = "{$indexUrl}/{$mailLog->id}/resend";
        $resendDbUrl = "{$indexUrl}/{$dbLog->id}/resend";

        // Unauthenticated -> 401.
        $this->withHeader('X-Tenant-Id', 'tenant-a')->getJson($indexUrl)->assertUnauthorized();

        // Missing manage ability -> 403 missing_ability.
        $this->actingAs($viewer)
            ->withHeader('X-Tenant-Id', 'tenant-a')
            ->postJson($resendMailUrl)
            ->assertForbidden()
            ->assertJsonPath('code', FormErrorCode::MissingAbility->value);

        // Viewer can list notifications for tenant-a.
        $this->actingAs($viewer)
            ->withHeader('X-Tenant-Id', 'tenant-a')
            ->getJson($indexUrl)
            ->assertOk()
            ->assertJsonCount(2, 'data');

        // Cross-tenant isolation -> 404 on both GET and POST resend.
        $this->actingAs($manager)
            ->withHeader('X-Tenant-Id', 'tenant-b')
            ->getJson($indexUrl)
            ->assertNotFound();
        $this->actingAs($manager)
            ->withHeader('X-Tenant-Id', 'tenant-b')
            ->postJson($resendMailUrl)
            ->assertNotFound();

        // Database channel -> 422 not_resendable.
        $this->actingAs($manager)
            ->withHeader('X-Tenant-Id', 'tenant-a')
            ->postJson($resendDbUrl)
            ->assertStatus(422)
            ->assertJsonPath('code', FormErrorCode::NotResendable->value);

        // Valid failed mail log -> 202 and queues resend job.
        $this->actingAs($manager)
            ->withHeader('X-Tenant-Id', 'tenant-a')
            ->postJson($resendMailUrl)
            ->assertStatus(202)
            ->assertJsonPath('data.ruleKey', 'ops_alert');
        Queue::assertPushed(SendFormNotificationJob::class, 1);

        // Suppressed recipient -> 409 suppressed.
        app(SuppressionList::class)->suppress('ops@example.com', FormNotificationSuppression::REASON_BOUNCE, 'all', 'tenant-a');
        $this->actingAs($manager)
            ->withHeader('X-Tenant-Id', 'tenant-a')
            ->postJson($resendMailUrl)
            ->assertStatus(409)
            ->assertJsonPath('code', FormErrorCode::Suppressed->value);

        // Erased submission -> 422 not_resendable.
        $submission->anonymised_at = CarbonImmutable::now('UTC');
        $submission->save();
        $this->actingAs($manager)
            ->withHeader('X-Tenant-Id', 'tenant-a')
            ->postJson($resendMailUrl)
            ->assertStatus(422)
            ->assertJsonPath('code', FormErrorCode::NotResendable->value);
    } finally {
        $restoreRoutes();
    }
});

it('prunes expired notification logs via form-builder:prune-notification-logs with --days and --dry-run', function (): void {
    $old = FormNotificationLog::query()->create([
        'form_key' => 'e02-notif-admin',
        'rule_key' => 'ops_alert',
        'trigger' => 'processed',
        'channel' => 'mail',
        'recipient_hash' => hash('sha256', 'old'),
        'recipient_display' => 'o•••@e•••.com',
        'category' => FormNotificationLog::CATEGORY_TRANSACTIONAL,
        'status' => FormNotificationLog::STATUS_SENT,
        'dedupe_key' => hash('sha256', 'prune-old'),
    ]);
    DB::table('form_notification_logs')
        ->where('id', $old->id)
        ->update(['created_at' => CarbonImmutable::now('UTC')->subDays(45)->toDateTimeString()]);

    $recent = FormNotificationLog::query()->create([
        'form_key' => 'e02-notif-admin',
        'rule_key' => 'ops_alert',
        'trigger' => 'processed',
        'channel' => 'mail',
        'recipient_hash' => hash('sha256', 'recent'),
        'recipient_display' => 'r•••@e•••.com',
        'category' => FormNotificationLog::CATEGORY_TRANSACTIONAL,
        'status' => FormNotificationLog::STATUS_SENT,
        'dedupe_key' => hash('sha256', 'prune-recent'),
    ]);

    $this->artisan('form-builder:prune-notification-logs', ['--days' => 30, '--dry-run' => true])
        ->expectsOutputToContain('Would prune 1 notification log row(s)')
        ->assertSuccessful();
    expect(FormNotificationLog::query()->count())->toBe(2);

    $this->artisan('form-builder:prune-notification-logs', ['--days' => 30])
        ->expectsOutputToContain('Pruned 1 notification log row(s)')
        ->assertSuccessful();

    expect(FormNotificationLog::query()->find($old->id))->toBeNull();
    expect(FormNotificationLog::query()->find($recent->id))->not->toBeNull();

    $this->artisan('form-builder:prune-notification-logs', ['--days' => 0])
        ->assertFailed();
});

it('supports NotificationLogsPrivacyResource and NotificationSuppressionsPrivacyResource match, export, anonymise, and delete', function (): void {
    Storage::fake('local');
    e02NotifConfigureHeaderTenant();

    $logsResource = Privacy::subjectResource(NotificationLogsPrivacyResource::RESOURCE_NAME);
    $suppressionsResource = Privacy::subjectResource(NotificationSuppressionsPrivacyResource::RESOURCE_NAME);
    expect($logsResource)->toBeInstanceOf(NotificationLogsPrivacyResource::class);
    expect($suppressionsResource)->toBeInstanceOf(NotificationSuppressionsPrivacyResource::class);
    assert($logsResource instanceof NotificationLogsPrivacyResource);
    assert($suppressionsResource instanceof NotificationSuppressionsPrivacyResource);

    expect($suppressionsResource->defaultPolicy())->toBeNull();
    expect($suppressionsResource->supportsAnonymise())->toBeFalse();

    $aliceHash = SuppressionList::hashEmail('alice@example.com');
    $otherHash = SuppressionList::hashEmail('other@example.com');

    $logA = FormNotificationLog::query()->withoutTenantScope()->create([
        'tenant_id' => 'tenant-a',
        'form_key' => 'e02-notif-admin',
        'rule_key' => 'ops_alert',
        'trigger' => 'processed',
        'channel' => 'mail',
        'recipient_hash' => $aliceHash,
        'recipient_display' => 'a•••@e•••.com',
        'category' => FormNotificationLog::CATEGORY_TRANSACTIONAL,
        'status' => FormNotificationLog::STATUS_FAILED,
        'error' => 'SMTP rejected alice@example.com',
        'dedupe_key' => hash('sha256', 'priv-log-a'),
    ]);
    $logB = FormNotificationLog::query()->withoutTenantScope()->create([
        'tenant_id' => 'tenant-b',
        'form_key' => 'e02-notif-admin',
        'rule_key' => 'ops_alert',
        'trigger' => 'processed',
        'channel' => 'mail',
        'recipient_hash' => $aliceHash,
        'recipient_display' => 'a•••@e•••.com',
        'category' => FormNotificationLog::CATEGORY_TRANSACTIONAL,
        'status' => FormNotificationLog::STATUS_SENT,
        'dedupe_key' => hash('sha256', 'priv-log-b'),
    ]);
    $logOther = FormNotificationLog::query()->withoutTenantScope()->create([
        'tenant_id' => 'tenant-a',
        'form_key' => 'e02-notif-admin',
        'rule_key' => 'ops_alert',
        'trigger' => 'processed',
        'channel' => 'mail',
        'recipient_hash' => $otherHash,
        'recipient_display' => 'o•••@e•••.com',
        'category' => FormNotificationLog::CATEGORY_TRANSACTIONAL,
        'status' => FormNotificationLog::STATUS_SENT,
        'dedupe_key' => hash('sha256', 'priv-log-other'),
    ]);

    $identity = SubjectIdentity::make('tenant-a')->email('ALICE@Example.com');
    $logMatches = $logsResource->locate($identity, app(SubjectIndex::class))->all();
    expect($logMatches)->toHaveCount(1);
    expect($logMatches[0]->recordId)->toBe($logA->id);

    $logWriter = new DsrExportWriter(encrypt: false);
    $logsResource->export($logMatches[0], $logWriter);
    $logZip = $logWriter->finish('local', 'dsr/notif-logs.zip');
    $exportedLog = e02NotifReadZipJson(Storage::disk('local')->path($logZip['path']), "notification_logs/{$logA->id}.json");
    expect($exportedLog['id'])->toBe($logA->id);
    expect($exportedLog)->not->toHaveKey('recipient_hash');
    expect($exportedLog)->not->toHaveKey('dedupe_key');
    expect($exportedLog)->not->toHaveKey('error');

    $logPlan = $logsResource->plan($logMatches[0], ErasureStrategy::Anonymise);
    expect($logPlan->action)->toBe('anonymise');
    $logsResource->erase($logPlan);

    $anonymisedLog = FormNotificationLog::query()->withoutTenantScope()->find($logA->id);
    expect($anonymisedLog)->toBeInstanceOf(FormNotificationLog::class);
    assert($anonymisedLog instanceof FormNotificationLog);
    expect($anonymisedLog->recipient_display)->toBe(Redactor::MASK);
    expect($anonymisedLog->recipient_hash)->toBe(str_repeat('0', 64));
    expect($anonymisedLog->error)->toBeNull();

    $logsResource->delete($anonymisedLog);
    expect(FormNotificationLog::query()->withoutTenantScope()->find($logA->id))->toBeNull();
    expect(FormNotificationLog::query()->withoutTenantScope()->find($logB->id))->not->toBeNull();
    expect(FormNotificationLog::query()->withoutTenantScope()->find($logOther->id))->not->toBeNull();

    // NotificationSuppressionsPrivacyResource.
    $suppA = app(SuppressionList::class)->suppress('alice@example.com', FormNotificationSuppression::REASON_UNSUBSCRIBE, 'all', 'tenant-a');
    $suppB = app(SuppressionList::class)->suppress('alice@example.com', FormNotificationSuppression::REASON_UNSUBSCRIBE, 'all', 'tenant-b');
    $suppOther = app(SuppressionList::class)->suppress('other@example.com', FormNotificationSuppression::REASON_BOUNCE, 'all', 'tenant-a');

    expect(static fn () => $suppressionsResource->anonymise($suppA, AnonymisationPlan::make(Anonymiser::null())))
        ->toThrow(LogicException::class);

    $suppMatches = $suppressionsResource->locate($identity, app(SubjectIndex::class))->all();
    expect($suppMatches)->toHaveCount(1);
    expect($suppMatches[0]->recordId)->toBe((string) $suppA->id);

    $suppWriter = new DsrExportWriter(encrypt: false);
    $suppressionsResource->export($suppMatches[0], $suppWriter);
    $suppZip = $suppWriter->finish('local', 'dsr/notif-supps.zip');
    $exportedSupp = e02NotifReadZipJson(Storage::disk('local')->path($suppZip['path']), "notification_suppressions/{$suppA->id}.json");
    expect($exportedSupp['scope'])->toBe('all');
    expect($exportedSupp['reason'])->toBe(FormNotificationSuppression::REASON_UNSUBSCRIBE);
    expect($exportedSupp)->not->toHaveKey('scope_hash');
    expect($exportedSupp)->not->toHaveKey('email_hash');

    $suppPlan = $suppressionsResource->plan($suppMatches[0], ErasureStrategy::Delete);
    expect($suppPlan->action)->toBe('delete');
    expect($suppressionsResource->erase($suppPlan)->outcome)->toBe('deleted');

    expect(FormNotificationSuppression::query()->withoutTenantScope()->find($suppA->id))->toBeNull();
    expect(FormNotificationSuppression::query()->withoutTenantScope()->find($suppB->id))->not->toBeNull();
    expect(FormNotificationSuppression::query()->withoutTenantScope()->find($suppOther->id))->not->toBeNull();
});

it('emits zero PII, tokens, or secrets in all nine E02 event toArray() payloads and implements ShouldDispatchAfterCommit', function (): void {
    $events = [
        new GuestResumeLinkIssued('01JRES1', 'intake', 1, '2026-12-31T00:00:00Z', 'tenant-a'),
        new GuestResumeConsumed('01JRES1', 'intake', 1, 'tenant-a'),
        new GuestResumeRevoked('01JRES1', 'intake', 'submitted', 'tenant-a'),
        new NotificationQueued('01JLOG1', 'intake', '01JSUB1', 'ops_alert', 'processed', 'mail', 'transactional', 'tenant-a'),
        new NotificationSent('01JLOG1', 'intake', '01JSUB1', 'ops_alert', 'processed', 'mail', 'transactional', 1, '2026-12-22T12:00:00Z', 'tenant-a'),
        new NotificationFailed('01JLOG1', 'intake', '01JSUB1', 'ops_alert', 'processed', 'mail', 'transactional', 3, RuntimeException::class, 'delivery_failed', 'tenant-a'),
        new NotificationSkipped('01JLOG1', 'intake', '01JSUB1', 'ops_alert', 'processed', 'mail', 'transactional', 'suppressed', 'tenant-a'),
        new RecipientUnsubscribed(SuppressionList::hashEmail('alice@example.com'), 'all', 'unsubscribe', 'tenant-a'),
        new ReceiptPdfGenerated('01JSUB1', 'FB-REF123', 'intake', 2048, 'tenant-a'),
    ];

    foreach ($events as $event) {
        expect($event)->toBeInstanceOf(ShouldDispatchAfterCommit::class);
        $encoded = json_encode($event->toArray(), JSON_THROW_ON_ERROR);
        expect($encoded)->not->toContain('alice@example.com');
        expect($encoded)->not->toContain('http://');
        expect($encoded)->not->toContain('https://');
        expect($encoded)->not->toContain('selector');
        expect($encoded)->not->toContain('verifier');
        expect($encoded)->not->toContain('plainUrl');
    }
});
