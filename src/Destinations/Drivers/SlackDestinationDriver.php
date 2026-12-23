<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Drivers;

use Closure;
use Eidos\Forms\Contracts\OutboundDestinationContract;
use Eidos\Forms\Destinations\DeliveryContext;
use Eidos\Forms\Destinations\DeliveryResponseClassifier;
use Eidos\Forms\Destinations\DeliveryResult;
use Eidos\Forms\Destinations\DeliverySnapshot;
use Eidos\Forms\Destinations\DestinationHttpClientFactory;
use Eidos\Forms\Destinations\DestinationPayloadSnapshot;
use Eidos\Forms\Destinations\EndpointConfig;
use Eidos\Forms\Destinations\IdempotencyStrategy;
use Eidos\Forms\Destinations\Mapping\Map;
use Eidos\Forms\Destinations\Mapping\MappingEvaluator;
use Eidos\Forms\Exceptions\InvalidDestinationConfigException;
use Eidos\Forms\Exceptions\WebhookSecurityException;
use Eidos\Forms\Support\AnswerPiper;
use Eidos\Forms\Support\FormErrorCode;
use Throwable;

final class SlackDestinationDriver implements OutboundDestinationContract
{
    public const BOT_POST_MESSAGE_URL = 'https://slack.com/api/chat.postMessage';

    /** @var list<string> */
    private const PERMANENT_ERRORS = [
        'invalid_payload',
        'no_text',
        'too_many_attachments',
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
        private readonly DestinationHttpClientFactory $httpFactory,
        private readonly DeliveryResponseClassifier $classifier,
        private readonly SlackBlockKitBuilder $blockKitBuilder = new SlackBlockKitBuilder,
        private readonly MappingEvaluator $mappingEvaluator = new MappingEvaluator,
    ) {}

    public function driver(): string
    {
        return 'slack';
    }

    public function validateConfig(EndpointConfig $config): void
    {
        $botToken = $this->resolveBotToken($config);
        if ($botToken !== null) {
            $channel = $config->stringOption('channel');
            if ($channel === null) {
                throw new InvalidDestinationConfigException("Slack bot endpoint [{$config->key}] requires a channel.");
            }

            return;
        }

        if ($config->url === null || trim($config->url) === '') {
            throw new InvalidDestinationConfigException("Slack endpoint [{$config->key}] requires a webhook URL or bot token.");
        }

        $host = DestinationHttpClientFactory::extractHost($config->url);
        if ($host !== 'hooks.slack.com' && $host !== 'slack.com') {
            throw new InvalidDestinationConfigException("Slack endpoint [{$config->key}] must target hooks.slack.com or slack.com.");
        }

        try {
            $this->httpFactory->validateUrl($config->url, [
                'allowed_hosts' => ['hooks.slack.com', 'slack.com'],
            ]);
        } catch (WebhookSecurityException $exception) {
            throw new InvalidDestinationConfigException(
                $exception->getMessage(),
                errorCode: $exception->errorCode,
                previous: $exception,
            );
        }
    }

    public function buildSnapshot(DestinationPayloadSnapshot $payload, EndpointConfig $config): DeliverySnapshot
    {
        $rawTitle = $config->stringOption('title') ?? 'New submission: {{ $form }}';
        $title = AnswerPiper::interpolate($rawTitle, $payload->data, [], [
            'form' => $payload->formKey,
            'reference' => $payload->submissionReference ?? '',
        ]);

        $rawFields = $config->option('fields', $config->option('mapping', []));
        $fields = [];
        if (is_array($rawFields)) {
            /** @var array<string, Map|string> $rawFields */
            $evaluated = $this->mappingEvaluator->evaluate($rawFields, $payload, skipEmpty: true);
            foreach ($evaluated as $label => $value) {
                $fields[$label] = $this->toScalar($value);
            }
        }

        $linkLabel = $config->stringOption('link_label');
        $rawLinkUrl = $config->option('link_url');
        $linkUrl = match (true) {
            $rawLinkUrl instanceof Closure => $this->resolveClosureUrl($rawLinkUrl, $payload),
            is_string($rawLinkUrl) => $rawLinkUrl,
            default => null,
        };

        $message = $this->blockKitBuilder->build($title, $fields, $linkLabel, $linkUrl);

        $botToken = $this->resolveBotToken($config);
        if ($botToken !== null) {
            $channel = $config->stringOption('channel');
            if ($channel !== null) {
                $message['channel'] = $channel;
            }
            $target = self::BOT_POST_MESSAGE_URL;
        } else {
            $target = $config->url !== null ? DestinationHttpClientFactory::maskTarget($config->url) : 'https://hooks.slack.com/services/****';
        }

        return new DeliverySnapshot(
            method: 'POST',
            target: $target,
            body: json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            headers: [
                'Content-Type' => 'application/json',
                'User-Agent' => OutboundWebhookDriver::USER_AGENT,
            ],
            meta: ['mode' => $botToken !== null ? 'bot_token' : 'webhook'],
        );
    }

    public function attempt(DeliveryContext $context): DeliveryResult
    {
        $botToken = $this->resolveBotToken($context->endpoint);
        $url = $botToken !== null ? self::BOT_POST_MESSAGE_URL : $context->endpoint->url;

        if ($url === null || trim($url) === '') {
            return DeliveryResult::permanent('missing_url', 'Slack destination URL is missing.');
        }

        $allowedHosts = $botToken !== null ? ['slack.com'] : ['hooks.slack.com', 'slack.com'];
        $startNs = hrtime(true);

        try {
            $bundle = $this->httpFactory->create(
                url: $url,
                timeoutSeconds: $context->endpoint->timeoutSeconds,
                connectTimeoutSeconds: $context->endpoint->connectTimeoutSeconds,
                options: ['allowed_hosts' => $allowedHosts],
            );
        } catch (WebhookSecurityException $exception) {
            $isBlocked = $exception->errorCode === FormErrorCode::WebhookSecurityError->value;

            return DeliveryResult::permanent(
                errorCode: $exception->errorCode,
                errorMessage: $exception->getMessage(),
                disableEndpoint: $isBlocked,
                disableReason: $isBlocked ? 'ssrf_blocked' : null,
            );
        }

        $headers = [
            'Content-Type' => 'application/json',
            'User-Agent' => OutboundWebhookDriver::USER_AGENT,
        ];
        if ($botToken !== null) {
            $headers['Authorization'] = "Bearer {$botToken}";
        }

        try {
            $response = $bundle['client']
                ->withHeaders($headers)
                ->withBody($context->snapshot->body, 'application/json')
                ->post($bundle['safe']['url']);

            $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);
            $rawBody = strtolower(trim($response->body()));

            // Check Slack webhook error tokens on non-2xx responses.
            if (! $response->successful()) {
                foreach (self::DISABLE_ERRORS as $token) {
                    if ($rawBody === $token || str_contains($rawBody, $token)) {
                        return DeliveryResult::permanent(
                            errorCode: $token,
                            errorMessage: "Slack rejected delivery with [{$token}]; endpoint disabled.",
                            httpStatus: $response->status(),
                            latencyMs: $latencyMs,
                            disableEndpoint: true,
                            disableReason: 'provider_revoked',
                            responseHeaders: $this->classifier->filterHeaders($response),
                            responseExcerpt: $this->classifier->truncateExcerpt($response->body()),
                        );
                    }
                }

                foreach (self::PERMANENT_ERRORS as $token) {
                    if ($rawBody === $token || str_contains($rawBody, $token)) {
                        return DeliveryResult::permanent(
                            errorCode: $token,
                            errorMessage: "Slack rejected payload with [{$token}].",
                            httpStatus: $response->status(),
                            latencyMs: $latencyMs,
                            responseHeaders: $this->classifier->filterHeaders($response),
                            responseExcerpt: $this->classifier->truncateExcerpt($response->body()),
                        );
                    }
                }

                return $this->classifier->classifyResponse($response, $latencyMs, $context->scrubStrings);
            }

            // Slack Web API returns HTTP 200 with `{ ok: false, error: '...' }`.
            if ($botToken !== null) {
                $decoded = $response->json();
                if (is_array($decoded) && ($decoded['ok'] ?? true) === false) {
                    $error = is_string($decoded['error'] ?? null) ? strtolower($decoded['error']) : 'slack_api_error';
                    $disable = in_array($error, self::DISABLE_ERRORS, true);

                    return DeliveryResult::permanent(
                        errorCode: $error,
                        errorMessage: "Slack API rejected delivery with [{$error}].",
                        httpStatus: $response->status(),
                        latencyMs: $latencyMs,
                        disableEndpoint: $disable,
                        disableReason: $disable ? 'provider_revoked' : null,
                        responseHeaders: $this->classifier->filterHeaders($response),
                    );
                }

                $ts = is_array($decoded) && is_string($decoded['ts'] ?? null) ? $decoded['ts'] : null;

                return $this->classifier->classifyResponse($response, $latencyMs, $context->scrubStrings, $ts);
            }

            return $this->classifier->classifyResponse($response, $latencyMs, $context->scrubStrings);
        } catch (Throwable $exception) {
            $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

            return $this->classifier->classifyException($exception, $latencyMs);
        }
    }

    public function idempotency(): IdempotencyStrategy
    {
        return IdempotencyStrategy::None;
    }

    private function resolveBotToken(EndpointConfig $config): ?string
    {
        if ($config->secret !== null && $config->secret !== '') {
            return $config->secret;
        }

        return $config->stringOption('bot_token');
    }

    private function resolveClosureUrl(Closure $closure, DestinationPayloadSnapshot $payload): ?string
    {
        $value = $closure($payload);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function toScalar(mixed $value): string|int|float|bool|null
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
