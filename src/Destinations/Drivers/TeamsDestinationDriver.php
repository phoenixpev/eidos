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
use Illuminate\Container\Container as IlluminateContainer;
use Throwable;

final class TeamsDestinationDriver implements OutboundDestinationContract
{
    public function __construct(
        private readonly DestinationHttpClientFactory $httpFactory,
        private readonly DeliveryResponseClassifier $classifier,
        private readonly TeamsUrlValidator $urlValidator = new TeamsUrlValidator,
        private readonly TeamsAdaptiveCardBuilder $cardBuilder = new TeamsAdaptiveCardBuilder,
        private readonly MappingEvaluator $mappingEvaluator = new MappingEvaluator,
    ) {}

    public function driver(): string
    {
        return 'teams';
    }

    public function validateConfig(EndpointConfig $config): void
    {
        if ($config->url === null || trim($config->url) === '') {
            throw new InvalidDestinationConfigException("Microsoft Teams endpoint [{$config->key}] requires a Workflows webhook URL.");
        }

        $allowedHosts = $this->resolveAllowedHosts($config);
        $allowHttp = $config->boolOption('allow_http', false);

        $normalized = $this->urlValidator->validate($config->url, $allowedHosts, $allowHttp);

        try {
            $this->httpFactory->validateUrl($normalized, [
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
    }

    public function buildSnapshot(DestinationPayloadSnapshot $payload, EndpointConfig $config): DeliverySnapshot
    {
        $rawTitle = $config->stringOption('title') ?? 'New submission: {{ form.key }}';
        $title = AnswerPiper::interpolate($rawTitle, $payload->data, [], [
            'form' => $payload->formKey,
            'reference' => $payload->submissionReference ?? '',
        ]);

        $rawFacts = $config->option('facts', $config->option('mapping', []));
        $facts = [];
        if (is_array($rawFacts)) {
            /** @var array<string, Map|string> $rawFacts */
            $evaluated = $this->mappingEvaluator->evaluate($rawFacts, $payload, skipEmpty: true);
            foreach ($evaluated as $label => $value) {
                $facts[$label] = $this->toScalar($value);
            }
        }

        $linkLabel = $config->stringOption('link_label');
        $rawLinkUrl = $config->option('link_url');
        $linkUrl = match (true) {
            $rawLinkUrl instanceof Closure => $this->resolveClosureUrl($rawLinkUrl, $payload),
            is_string($rawLinkUrl) => $rawLinkUrl,
            default => null,
        };

        $maxBytes = $this->readIntConfig('form-builder.integrations.drivers.teams.max_body_bytes', TeamsAdaptiveCardBuilder::DEFAULT_MAX_BODY_BYTES);
        $cardVersion = $this->readStringConfig('form-builder.integrations.drivers.teams.card_version', TeamsAdaptiveCardBuilder::DEFAULT_CARD_VERSION);

        $body = $this->cardBuilder->buildEncoded($title, $facts, $linkLabel, $linkUrl, $maxBytes, $cardVersion);
        $target = $config->url !== null ? DestinationHttpClientFactory::maskTarget($config->url) : '****';

        return new DeliverySnapshot(
            method: 'POST',
            target: $target,
            body: $body,
            headers: [
                'Content-Type' => 'application/json',
                'User-Agent' => OutboundWebhookDriver::USER_AGENT,
            ],
            meta: ['card_version' => $cardVersion],
        );
    }

    public function attempt(DeliveryContext $context): DeliveryResult
    {
        $url = $context->endpoint->url;
        if ($url === null || trim($url) === '') {
            return DeliveryResult::permanent('missing_url', 'Microsoft Teams Workflows webhook URL is missing.');
        }

        $allowedHosts = $this->resolveAllowedHosts($context->endpoint);
        $allowHttp = $context->endpoint->boolOption('allow_http', false);

        try {
            $normalized = $this->urlValidator->validate($url, $allowedHosts, $allowHttp);
        } catch (InvalidDestinationConfigException $exception) {
            $disable = $exception->errorCode === FormErrorCode::TeamsConnectorRetired->value;

            return DeliveryResult::permanent(
                errorCode: $exception->errorCode,
                errorMessage: $exception->getMessage(),
                disableEndpoint: $disable,
                disableReason: $disable ? 'teams_connector_retired' : null,
            );
        }

        $maxBytes = $this->readIntConfig('form-builder.integrations.drivers.teams.max_body_bytes', TeamsAdaptiveCardBuilder::DEFAULT_MAX_BODY_BYTES);
        if (strlen($context->snapshot->body) > $maxBytes) {
            return DeliveryResult::permanent(
                errorCode: FormErrorCode::TeamsPayloadTooLarge->value,
                errorMessage: "Teams Adaptive Card payload exceeds {$maxBytes} bytes.",
            );
        }

        $startNs = hrtime(true);

        try {
            $bundle = $this->httpFactory->create(
                url: $normalized,
                timeoutSeconds: $context->endpoint->timeoutSeconds,
                connectTimeoutSeconds: $context->endpoint->connectTimeoutSeconds,
                options: [
                    'allowed_hosts' => $allowedHosts,
                    'allow_http' => $allowHttp,
                ],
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

        try {
            $response = $bundle['client']
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'User-Agent' => OutboundWebhookDriver::USER_AGENT,
                ])
                ->withBody($context->snapshot->body, 'application/json')
                ->post($bundle['safe']['url']);

            $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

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

    /**
     * @return list<string>
     */
    private function resolveAllowedHosts(EndpointConfig $config): array
    {
        $configured = $config->option('allowed_hosts');
        if (! is_array($configured) || $configured === []) {
            $container = IlluminateContainer::getInstance();
            $configured = $container->bound('config')
                ? $container->make('config')->get('form-builder.integrations.drivers.teams.allowed_hosts', TeamsUrlValidator::DEFAULT_ALLOWED_HOSTS)
                : TeamsUrlValidator::DEFAULT_ALLOWED_HOSTS;
        }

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

    private function readIntConfig(string $key, int $default): int
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }

    private function readStringConfig(string $key, string $default): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
