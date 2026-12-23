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
use Eidos\Forms\Destinations\Drivers\SlackBlockKitBuilder;
use Eidos\Forms\Destinations\Drivers\SlackMrkdwnEscaper;
use Eidos\Forms\Destinations\Mapping\Map;
use Eidos\Forms\Exceptions\InvalidDestinationConfigException;
use Eidos\Forms\Exceptions\WebhookSecurityException;
use Eidos\Forms\Notifications\FormSubmissionNotification;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Outbound Slack incoming-webhook notification channel reusing E03's Block Kit builder,
 * mrkdwn escaper, SSRF-guarded HTTP client, and outbound delivery pipeline.
 */
final class SlackWebhookChannel implements OutboundChatChannelContract
{
    /** @var list<string> */
    private const ALLOWED_HOSTS = [
        'hooks.slack.com',
        'slack.com',
    ];

    /** @var list<string> */
    private const DISABLE_ERRORS = [
        'no_service',
        'no_active_hooks',
        'channel_is_archived',
        'team_disabled',
        'action_prohibited',
    ];

    public function __construct(
        private readonly ?DestinationHttpClientFactory $httpFactory = null,
        private readonly ?SlackBlockKitBuilder $blockKitBuilder = null,
        private readonly ?DestinationDispatcher $dispatcher = null,
        private readonly ?ConfigRepository $config = null,
    ) {}

    public function channelName(): string
    {
        return 'slack_webhook';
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
            throw new InvalidDestinationConfigException('Slack notification webhook URL is missing.');
        }

        $host = DestinationHttpClientFactory::extractHost($trimmedUrl);
        if ($host !== 'hooks.slack.com' && $host !== 'slack.com') {
            throw new InvalidDestinationConfigException('Slack notification webhook URL must target hooks.slack.com or slack.com.');
        }

        $httpFactory = $this->resolveHttpFactory();

        try {
            $safe = $httpFactory->validateUrl($trimmedUrl, [
                'allowed_hosts' => self::ALLOWED_HOSTS,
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
        $customBlocks = $this->extractCustomBlocks($payload);
        $title = $this->resolveTitle($payload);
        $linkUrl = $this->nullableString($payload['viewUrl'] ?? null)
            ?? $this->nullableString($payload['inboxUrl'] ?? null);
        $linkLabel = $linkUrl !== null
            ? ($this->nullableString($payload['viewUrl'] ?? null) !== null ? 'View submission' : 'View in inbox')
            : null;
        $fields = $this->buildFields($payload, $shouldUnescape);

        if ($customBlocks === null && $this->shouldRouteThroughIntegrations()) {
            $this->dispatchViaIntegrations($safe['url'], $title, $fields, $linkLabel, $linkUrl, $context);

            return;
        }

        $body = $customBlocks !== null
            ? [
                'text' => SlackMrkdwnEscaper::escapeAndTruncate(
                    $this->stripControlChars($title !== '' ? $title : 'New form notification'),
                    SlackBlockKitBuilder::MAX_FALLBACK_LENGTH,
                ),
                'blocks' => $customBlocks,
            ]
            : $this->resolveBlockKitBuilder()->build(
                title: $title,
                fields: $fields,
                linkLabel: $linkLabel,
                linkUrl: $linkUrl,
                fallbackText: $title !== '' ? $title : 'New form notification',
            );

        $timeoutSeconds = $this->readIntConfig('form-builder.integrations.webhooks.timeout_seconds', 10);
        $connectTimeoutSeconds = $this->readIntConfig('form-builder.integrations.webhooks.connect_timeout_seconds', 5);

        try {
            $bundle = $httpFactory->create(
                url: $safe['url'],
                timeoutSeconds: $timeoutSeconds,
                connectTimeoutSeconds: $connectTimeoutSeconds,
                options: ['allowed_hosts' => self::ALLOWED_HOSTS],
            );
        } catch (WebhookSecurityException $exception) {
            throw new InvalidDestinationConfigException(
                $exception->getMessage(),
                errorCode: $exception->errorCode,
                previous: $exception,
            );
        }

        $encodedBody = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $response = $bundle['client']
            ->withHeaders([
                'Content-Type' => 'application/json',
                'User-Agent' => OutboundWebhookDriver::USER_AGENT,
            ])
            ->withBody($encodedBody, 'application/json')
            ->post($bundle['safe']['url']);

        if (! $response->successful()) {
            $status = $response->status();
            $rawBody = strtolower(trim($response->body()));
            foreach (self::DISABLE_ERRORS as $token) {
                if ($rawBody === $token || str_contains($rawBody, $token)) {
                    throw new RuntimeException("Slack webhook delivery rejected with [{$token}] (HTTP {$status}).");
                }
            }

            throw new RuntimeException("Slack webhook delivery failed with HTTP {$status}.");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function extractPayload(object $notifiable, Notification $notification): array
    {
        if ($notification instanceof FormSubmissionNotification) {
            return $notification->toSlackWebhook($notifiable);
        }

        if (method_exists($notification, 'toSlackWebhook')) {
            $result = $notification->toSlackWebhook($notifiable);
            if (is_array($result)) {
                /** @var array<string, mixed> $result */
                return $result;
            }
        }

        throw new InvalidDestinationConfigException(
            'Notification ['.$notification::class.'] does not support the slack_webhook channel.',
        );
    }

    private function resolveWebhookUrl(object $notifiable, Notification $notification, ?string $routeKey): string
    {
        if ($routeKey !== null) {
            $configured = $this->resolveConfig()?->get('form-builder.notifications.slack_webhooks.'.$routeKey);
            if (! is_string($configured) || trim($configured) === '') {
                throw new InvalidDestinationConfigException(
                    "Slack webhook URL for route key [{$routeKey}] is not configured.",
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

        throw new InvalidDestinationConfigException('No Slack webhook URL was resolved for notification.');
    }

    /**
     * @param  array<string, string>  $fields
     * @param  array<string, mixed>  $context
     */
    private function dispatchViaIntegrations(
        string $validatedUrl,
        string $title,
        array $fields,
        ?string $linkLabel,
        ?string $linkUrl,
        array $context,
    ): void {
        $routeKey = $this->nullableString($context['routeKey'] ?? null);
        $rawEndpointKey = $routeKey !== null
            ? 'notify.slack.'.$routeKey
            : 'notify.slack.'.substr(hash('sha256', $validatedUrl), 0, 12);
        $endpointKey = mb_substr($rawEndpointKey, 0, 100, 'UTF-8');

        $mappedFields = [];
        foreach ($fields as $label => $value) {
            $mappedFields[$label] = Map::constant($value);
        }

        $destination = Destination::slack($endpointKey)
            ->url($validatedUrl)
            ->events([DestinationEvent::SubmissionCreated])
            ->title($title !== '' ? $title : 'New form notification')
            ->fields($mappedFields);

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
     * @return list<array<string, mixed>>|null
     */
    private function extractCustomBlocks(array $payload): ?array
    {
        $raw = $payload['blocks'] ?? null;
        if (! is_array($raw) || $raw === []) {
            return null;
        }

        $blocks = [];
        foreach ($raw as $block) {
            if (is_array($block)) {
                /** @var array<string, mixed> $block */
                $blocks[] = $block;
            }
        }

        return $blocks !== [] ? $blocks : null;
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
    private function buildFields(array $payload, bool $fromNotification): array
    {
        $fields = [];

        $intro = $this->nullableString($payload['intro'] ?? null);
        if ($intro !== null) {
            $fields['Message'] = $this->prepareText($intro, $fromNotification);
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
                $fields['Details'] = implode("\n", $joinedLines);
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
                $fields[(string) $label] = $this->prepareText($stringValue, $fromNotification);
            }
        }

        return $fields;
    }

    /**
     * Reverse `AnswerPipingRenderer::escapeSlackMrkdwn()` before handing off to E03's
     * `SlackBlockKitBuilder` / `SlackMrkdwnEscaper` so values from `NotificationDispatcher`
     * are escaped exactly once while raw untrusted payloads are still strictly escaped.
     */
    private function prepareText(string $value, bool $fromNotification): string
    {
        $cleaned = $this->stripControlChars($value);
        if (! $fromNotification) {
            return $cleaned;
        }

        return strtr($cleaned, [
            '&amp;' => '&',
            '&lt;' => '<',
            '&gt;' => '>',
        ]);
    }

    private function stripControlChars(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);

        return is_string($cleaned) ? $cleaned : $value;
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

    private function resolveBlockKitBuilder(): SlackBlockKitBuilder
    {
        return $this->blockKitBuilder ?? new SlackBlockKitBuilder;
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

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
