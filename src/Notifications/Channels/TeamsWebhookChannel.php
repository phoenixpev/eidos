<?php

declare(strict_types=1);

namespace Eidos\Forms\Notifications\Channels;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\OutboundChatChannelContract;
use Eidos\Forms\Destinations\Destination;
use Eidos\Forms\Destinations\DestinationDispatcher;
use Eidos\Forms\Destinations\DestinationEvent;
use Eidos\Forms\Destinations\DestinationHttpClientFactory;
use Eidos\Forms\Destinations\DestinationPayloadSnapshot;
use Eidos\Forms\Destinations\Drivers\OutboundWebhookDriver;
use Eidos\Forms\Destinations\Drivers\TeamsAdaptiveCardBuilder;
use Eidos\Forms\Destinations\Drivers\TeamsUrlValidator;
use Eidos\Forms\Destinations\Mapping\Map;
use Eidos\Forms\Exceptions\InvalidDestinationConfigException;
use Eidos\Forms\Exceptions\WebhookSecurityException;
use Eidos\Forms\Notifications\FormSubmissionNotification;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Outbound Microsoft Teams Workflows notification channel reusing E03's Adaptive Card v1.4 builder,
 * URL validator (forbidding retired Office 365 incoming connectors), SSRF guard, and delivery pipeline.
 */
final class TeamsWebhookChannel implements OutboundChatChannelContract
{
    public function __construct(
        private readonly ?DestinationHttpClientFactory $httpFactory = null,
        private readonly ?TeamsUrlValidator $urlValidator = null,
        private readonly ?TeamsAdaptiveCardBuilder $cardBuilder = null,
        private readonly ?DestinationDispatcher $dispatcher = null,
        private readonly ?ConfigRepository $config = null,
    ) {}

    public function channelName(): string
    {
        return 'teams';
    }

    public function send(object $notifiable, Notification $notification): void
    {
        $payload = $this->extractPayload($notifiable, $notification);
        $routeKey = $this->nullableString($payload['routeKey'] ?? null);
        $webhookUrl = $this->resolveWebhookUrl($notifiable, $notification, $routeKey);

        $context = [
            'fromNotification' => true,
            'preEscaped' => ($payload['preEscaped'] ?? true) === true,
            'ruleKey' => $this->nullableString($payload['ruleKey'] ?? null),
            'formKey' => $this->nullableString($payload['formKey'] ?? null),
            'submissionId' => $this->nullableString($payload['submissionId'] ?? null),
            'submissionReference' => $this->nullableString($payload['submissionReference'] ?? null),
            'trigger' => $this->nullableString($payload['trigger'] ?? null),
            'routeKey' => $routeKey,
            'tenantId' => $this->nullableString($payload['tenantId'] ?? null),
            'notificationLogId' => $this->nullableString($payload['notificationLogId'] ?? null),
        ];

        $this->sendPayload($webhookUrl, $payload, $context);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $context
     *
     * @throws InvalidDestinationConfigException
     * @throws RuntimeException
     */
    public function sendPayload(string $webhookUrl, array $payload, array $context = []): void
    {
        $trimmedUrl = trim($webhookUrl);
        if ($trimmedUrl === '') {
            throw new InvalidDestinationConfigException('Microsoft Teams Workflows webhook URL is missing.');
        }

        $allowedHosts = $this->resolveAllowedHosts();
        $allowHttp = $this->resolveConfig()?->get('form-builder.integrations.ssrf.allow_http', false) === true;
        $normalizedUrl = $this->resolveUrlValidator()->validate($trimmedUrl, $allowedHosts, $allowHttp);

        $httpFactory = $this->resolveHttpFactory();

        try {
            $safe = $httpFactory->validateUrl($normalizedUrl, [
                'allowed_hosts' => $allowedHosts,
                'allow_http' => $allowHttp,
            ]);
        } catch (WebhookSecurityException $exception) {
            throw new InvalidDestinationConfigException(
                $exception->getMessage(),
                errorCode: $exception->errorCode,
                previous: $exception,
            );
        }

        $fromNotification = ($context['fromNotification'] ?? false) === true;
        $shouldUnescape = $fromNotification && (($context['preEscaped'] ?? true) === true);
        $customCard = is_array($payload['card'] ?? null) && $payload['card'] !== [] ? $payload['card'] : null;
        $title = $this->resolveTitle($payload);
        $linkUrl = $this->nullableString($payload['viewUrl'] ?? null)
            ?? $this->nullableString($payload['inboxUrl'] ?? null);
        $linkLabel = $linkUrl !== null
            ? ($this->nullableString($payload['viewUrl'] ?? null) !== null ? 'View submission' : 'View in inbox')
            : null;
        $facts = $this->buildFacts($payload, $shouldUnescape);

        if ($customCard === null && $this->shouldRouteThroughIntegrations()) {
            $this->dispatchViaIntegrations($safe['url'], $title, $facts, $linkLabel, $linkUrl, $context);

            return;
        }

        $maxBytes = $this->readIntConfig(
            'form-builder.integrations.drivers.teams.max_body_bytes',
            TeamsAdaptiveCardBuilder::DEFAULT_MAX_BODY_BYTES,
        );
        $cardVersion = $this->readStringConfig(
            'form-builder.integrations.drivers.teams.card_version',
            TeamsAdaptiveCardBuilder::DEFAULT_CARD_VERSION,
        );

        if ($customCard !== null) {
            $encodedBody = json_encode($customCard, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (strlen($encodedBody) > $maxBytes) {
                throw new InvalidDestinationConfigException(
                    "Teams Adaptive Card payload exceeds the maximum allowed size of {$maxBytes} bytes.",
                    errorCode: FormErrorCode::TeamsPayloadTooLarge->value,
                );
            }
        } else {
            $encodedBody = $this->resolveCardBuilder()->buildEncoded(
                title: $title,
                facts: $facts,
                linkLabel: $linkLabel,
                linkUrl: $linkUrl,
                maxBodyBytes: $maxBytes,
                cardVersion: $cardVersion,
            );
        }

        $timeoutSeconds = $this->readIntConfig('form-builder.integrations.webhooks.timeout_seconds', 10);
        $connectTimeoutSeconds = $this->readIntConfig('form-builder.integrations.webhooks.connect_timeout_seconds', 5);

        try {
            $bundle = $httpFactory->create(
                url: $safe['url'],
                timeoutSeconds: $timeoutSeconds,
                connectTimeoutSeconds: $connectTimeoutSeconds,
                options: [
                    'allowed_hosts' => $allowedHosts,
                    'allow_http' => $allowHttp,
                ],
            );
        } catch (WebhookSecurityException $exception) {
            throw new InvalidDestinationConfigException(
                $exception->getMessage(),
                errorCode: $exception->errorCode,
                previous: $exception,
            );
        }

        $response = $bundle['client']
            ->withHeaders([
                'Content-Type' => 'application/json',
                'User-Agent' => OutboundWebhookDriver::USER_AGENT,
            ])
            ->withBody($encodedBody, 'application/json')
            ->post($bundle['safe']['url']);

        if (! $response->successful()) {
            throw new RuntimeException("Microsoft Teams webhook delivery failed with HTTP {$response->status()}.");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function extractPayload(object $notifiable, Notification $notification): array
    {
        if ($notification instanceof FormSubmissionNotification) {
            return $notification->toTeams($notifiable);
        }

        if (method_exists($notification, 'toTeams')) {
            $result = $notification->toTeams($notifiable);
            if (is_array($result)) {
                /** @var array<string, mixed> $result */
                return $result;
            }
        }

        throw new InvalidDestinationConfigException(
            'Notification ['.$notification::class.'] does not support the teams channel.',
        );
    }

    private function resolveWebhookUrl(object $notifiable, Notification $notification, ?string $routeKey): string
    {
        if ($routeKey !== null) {
            $configured = $this->resolveConfig()?->get('form-builder.notifications.teams_webhooks.'.$routeKey);
            if (! is_string($configured) || trim($configured) === '') {
                throw new InvalidDestinationConfigException(
                    "Microsoft Teams webhook URL for route key [{$routeKey}] is not configured.",
                );
            }

            return trim($configured);
        }

        if (method_exists($notifiable, 'routeNotificationFor')) {
            $routed = $notifiable->routeNotificationFor($this->channelName(), $notification);
            if (is_string($routed) && trim($routed) !== '') {
                return trim($routed);
            }
        }

        throw new InvalidDestinationConfigException('No Microsoft Teams Workflows webhook URL was resolved for notification.');
    }

    /**
     * @param  array<string, string>  $facts
     * @param  array<string, mixed>  $context
     */
    private function dispatchViaIntegrations(
        string $validatedUrl,
        string $title,
        array $facts,
        ?string $linkLabel,
        ?string $linkUrl,
        array $context,
    ): void {
        $routeKey = $this->nullableString($context['routeKey'] ?? null);
        $rawEndpointKey = $routeKey !== null
            ? 'notify.teams.'.$routeKey
            : 'notify.teams.'.substr(hash('sha256', $validatedUrl), 0, 12);
        $endpointKey = mb_substr($rawEndpointKey, 0, 100, 'UTF-8');

        $mappedFacts = [];
        foreach ($facts as $label => $value) {
            $mappedFacts[$label] = Map::constant($value);
        }

        $destination = Destination::teams($endpointKey)
            ->url($validatedUrl)
            ->events([DestinationEvent::SubmissionCreated])
            ->title($title !== '' ? $title : 'New form notification')
            ->facts($mappedFacts);

        if ($linkLabel !== null && $linkUrl !== null) {
            $destination->link($linkLabel, $linkUrl);
        }

        $formKey = $this->nullableString($context['formKey'] ?? null) ?? 'notification';
        $submissionId = $this->nullableString($context['submissionId'] ?? null);
        $submissionReference = $this->nullableString($context['submissionReference'] ?? null);
        $ruleKey = $this->nullableString($context['ruleKey'] ?? null) ?? 'notification';
        $tenantId = $this->nullableString($context['tenantId'] ?? null) ?? $this->resolveTenantId();
        $notificationLogId = $this->nullableString($context['notificationLogId'] ?? null);
        $subjectRef = 'notification:'.$ruleKey.':'.($submissionId ?? 'none').':'.($notificationLogId ?? Str::ulid()->toBase32());
        $meta = $notificationLogId !== null ? ['notificationLogId' => $notificationLogId] : [];

        $snapshot = new DestinationPayloadSnapshot(
            event: DestinationEvent::SubmissionCreated,
            formKey: $formKey,
            formVersion: null,
            schemaHash: null,
            data: [],
            tenantId: $tenantId,
            submissionId: $submissionId,
            submissionReference: $submissionReference,
            subjectRef: $subjectRef,
            subjectRevision: '1',
            meta: $meta,
            occurredAt: CarbonImmutable::now('UTC'),
            triggeredBy: 'notification',
        );

        $this->resolveDispatcher()->dispatchSingle(
            destination: $destination,
            payload: $snapshot,
            afterCommit: false,
            triggeredBy: 'notification',
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveTitle(array $payload): string
    {
        $subject = $this->nullableString($payload['subject'] ?? null);
        if ($subject !== null) {
            return $this->stripControlChars($subject);
        }

        $formKey = $this->nullableString($payload['formKey'] ?? null);

        return $formKey !== null ? "New submission: {$formKey}" : 'New form notification';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    private function buildFacts(array $payload, bool $fromNotification): array
    {
        $facts = [];

        $intro = $this->nullableString($payload['intro'] ?? null);
        if ($intro !== null) {
            $facts['Message'] = $this->prepareText($intro, $fromNotification);
        }

        $lines = $payload['lines'] ?? null;
        if (is_array($lines)) {
            $joinedLines = [];
            foreach ($lines as $line) {
                if (is_string($line) && trim($line) !== '') {
                    $joinedLines[] = $this->prepareText($line, $fromNotification);
                }
            }
            if ($joinedLines !== []) {
                $facts['Details'] = implode("\n", $joinedLines);
            }
        }

        $summary = $payload['summary'] ?? null;
        if (is_array($summary)) {
            foreach ($summary as $label => $value) {
                if ($value === null) {
                    continue;
                }
                $stringValue = is_scalar($value)
                    ? (string) $value
                    : (json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');
                $facts[(string) $label] = $this->prepareText($stringValue, $fromNotification);
            }
        }

        return $facts;
    }

    /**
     * Reverse `AnswerPipingRenderer::escapeTeamsText()` before handing off to E03's
     * `TeamsAdaptiveCardBuilder::escapeMarkdown()` so values from `NotificationDispatcher`
     * are escaped once while raw untrusted payloads remain strictly escaped.
     */
    private function prepareText(string $value, bool $fromNotification): string
    {
        $cleaned = $this->stripControlChars($value);
        if (! $fromNotification) {
            return $cleaned;
        }

        return strtr($cleaned, [
            '\\\\' => '\\',
            '\\*' => '*',
            '\\_' => '_',
            '\\[' => '[',
            '\\]' => ']',
            '\\(' => '(',
            '\\)' => ')',
            '\\<' => '<',
            '\\>' => '>',
            '\\~' => '~',
            '\\`' => '`',
            '\\#' => '#',
            '\\|' => '|',
        ]);
    }

    private function stripControlChars(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);

        return is_string($cleaned) ? $cleaned : $value;
    }

    /**
     * @return list<string>
     */
    private function resolveAllowedHosts(): array
    {
        $configured = $this->resolveConfig()?->get(
            'form-builder.integrations.drivers.teams.allowed_hosts',
            TeamsUrlValidator::DEFAULT_ALLOWED_HOSTS,
        );

        if (! is_array($configured)) {
            return TeamsUrlValidator::DEFAULT_ALLOWED_HOSTS;
        }

        $hosts = [];
        foreach ($configured as $host) {
            if (is_string($host) && trim($host) !== '') {
                $hosts[] = trim($host);
            }
        }

        return $hosts !== [] ? $hosts : TeamsUrlValidator::DEFAULT_ALLOWED_HOSTS;
    }

    private function shouldRouteThroughIntegrations(): bool
    {
        return $this->resolveConfig()?->get('form-builder.integrations.enabled', false) === true;
    }

    private function resolveHttpFactory(): DestinationHttpClientFactory
    {
        if ($this->httpFactory !== null) {
            return $this->httpFactory;
        }

        $container = IlluminateContainer::getInstance();

        return $container->bound(DestinationHttpClientFactory::class)
            ? $container->make(DestinationHttpClientFactory::class)
            : new DestinationHttpClientFactory;
    }

    private function resolveUrlValidator(): TeamsUrlValidator
    {
        return $this->urlValidator ?? new TeamsUrlValidator;
    }

    private function resolveCardBuilder(): TeamsAdaptiveCardBuilder
    {
        return $this->cardBuilder ?? new TeamsAdaptiveCardBuilder;
    }

    private function resolveDispatcher(): DestinationDispatcher
    {
        if ($this->dispatcher !== null) {
            return $this->dispatcher;
        }

        return IlluminateContainer::getInstance()->make(DestinationDispatcher::class);
    }

    private function resolveConfig(): ?ConfigRepository
    {
        if ($this->config !== null) {
            return $this->config;
        }

        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return null;
        }

        return $container->make('config');
    }

    private function resolveTenantId(): ?string
    {
        $container = IlluminateContainer::getInstance();
        $tenantContext = $container->bound(TenantContext::class)
            ? $container->make(TenantContext::class)
            : new TenantContext($container);

        return $tenantContext->resolveNormalized(enforceStrict: false);
    }

    private function readIntConfig(string $key, int $default): int
    {
        $value = $this->resolveConfig()?->get($key, $default);

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }

    private function readStringConfig(string $key, string $default): string
    {
        $value = $this->resolveConfig()?->get($key, $default);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
