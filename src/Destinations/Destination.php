<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Destinations\Drivers\SheetsHeaders;
use Eidos\Forms\Destinations\Drivers\SheetsMode;
use Eidos\Forms\Destinations\Drivers\SheetsValueInput;
use Eidos\Forms\Destinations\Mapping\Map;

final class Destination
{
    private ?string $url = null;

    private ?string $secret = null;

    private ?string $previousSecret = null;

    private ?CarbonImmutable $previousSecretExpiresAt = null;

    private ?string $connectionKey = null;

    /** @var list<DestinationEvent> */
    private array $events = [DestinationEvent::SubmissionCreated];

    /** @var array<string, mixed>|null */
    private ?array $whenAst = null;

    private bool $includeSensitive = false;

    /** @var list<string> */
    private array $exclude = [];

    private int $timeoutSeconds = 10;

    private int $connectTimeoutSeconds = 5;

    private int $maxAttempts = 8;

    /** @var list<int> */
    private array $retrySchedule = [10, 60, 300, 1800, 7200, 21600, 43200];

    /** @var array<string, string> */
    private array $headers = [];

    /** @var array<string, mixed> */
    private array $options = [];

    /** @var array<string, Map|string> */
    private array $mapping = [];

    /** @var (Closure(OutgoingDelivery): OutgoingDelivery)|null */
    private ?Closure $beforeSend = null;

    private ?string $label = null;

    private function __construct(
        private readonly string $key,
        private readonly string $driver,
    ) {}

    public static function webhook(string $key): self
    {
        return new self($key, 'webhook');
    }

    public static function slack(string $key): self
    {
        return new self($key, 'slack');
    }

    public static function teams(string $key): self
    {
        return new self($key, 'teams');
    }

    public static function googleSheets(string $key): self
    {
        return new self($key, 'google_sheets');
    }

    public static function hubspot(string $key): self
    {
        return new self($key, 'hubspot');
    }

    public static function salesforce(string $key): self
    {
        return new self($key, 'salesforce');
    }

    /**
     * Reference a globally configured or database-managed endpoint by key.
     */
    public static function endpoint(string $key, string $driver = 'webhook'): self
    {
        return new self($key, $driver);
    }

    public static function driver(string $driver, string $key): self
    {
        return new self($key, $driver);
    }

    public function url(?string $url): self
    {
        $this->url = $url;

        return $this;
    }

    public function webhookUrl(?string $url): self
    {
        return $this->url($url);
    }

    public function workflowUrl(?string $url): self
    {
        return $this->url($url);
    }

    public function botToken(string $token): self
    {
        $this->secret = $token;

        return $this;
    }

    public function channel(string $channel): self
    {
        $this->options['channel'] = $channel;

        return $this;
    }

    public function secret(?string $secret): self
    {
        $this->secret = $secret;

        return $this;
    }

    public function previousSecret(?string $secret, CarbonImmutable|string|null $until = null): self
    {
        $this->previousSecret = $secret;
        if ($until instanceof CarbonImmutable) {
            $this->previousSecretExpiresAt = $until;
        } elseif (is_string($until) && trim($until) !== '') {
            $this->previousSecretExpiresAt = CarbonImmutable::parse($until);
        } else {
            $this->previousSecretExpiresAt = null;
        }

        return $this;
    }

    public function connection(string $connectionKey): self
    {
        $this->connectionKey = $connectionKey;

        return $this;
    }

    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    /**
     * @param  list<DestinationEvent|string>  $events
     */
    public function events(array $events): self
    {
        $resolved = [];
        foreach ($events as $event) {
            $resolved[] = $event instanceof DestinationEvent ? $event : DestinationEvent::from($event);
        }

        $this->events = $resolved;

        return $this;
    }

    /**
     * @param  Condition|array<string, mixed>  $condition
     */
    public function when(Condition|array $condition): self
    {
        $this->whenAst = $condition instanceof Condition ? $condition->toArray() : $condition;

        return $this;
    }

    public function includeSensitive(bool $include = true): self
    {
        $this->includeSensitive = $include;

        return $this;
    }

    /**
     * @param  list<string>  $paths
     */
    public function exclude(array $paths): self
    {
        $this->exclude = array_values(array_unique([...$this->exclude, ...$paths]));

        return $this;
    }

    public function timeout(int $seconds = 10, int $connect = 5): self
    {
        $this->timeoutSeconds = max(1, min(60, $seconds));
        $this->connectTimeoutSeconds = max(1, min(30, $connect));

        return $this;
    }

    /**
     * @param  list<int>|null  $schedule
     */
    public function retry(int $maxAttempts = 8, ?array $schedule = null): self
    {
        $this->maxAttempts = max(1, min(20, $maxAttempts));
        if ($schedule !== null && $schedule !== []) {
            $this->retrySchedule = array_map(static fn (int $s): int => max(1, $s), $schedule);
        }

        return $this;
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function headers(array $headers): self
    {
        $this->headers = [...$this->headers, ...$headers];

        return $this;
    }

    /**
     * @param  Closure(OutgoingDelivery): OutgoingDelivery  $callback
     */
    public function beforeSend(Closure $callback): self
    {
        $this->beforeSend = $callback;

        return $this;
    }

    public function title(string $title): self
    {
        $this->options['title'] = $title;

        return $this;
    }

    /**
     * @param  array<string, Map|string>  $fields
     */
    public function fields(array $fields): self
    {
        $this->mapping = $fields;
        $this->options['fields'] = $fields;

        return $this;
    }

    /**
     * @param  array<string, Map|string>  $facts
     */
    public function facts(array $facts): self
    {
        $this->mapping = $facts;
        $this->options['facts'] = $facts;

        return $this;
    }

    /**
     * @param  string|(Closure(DestinationPayloadSnapshot): string)  $url
     */
    public function link(string $label, string|Closure $url): self
    {
        $this->options['link_label'] = $label;
        $this->options['link_url'] = $url;

        return $this;
    }

    public function spreadsheet(string $spreadsheetId): self
    {
        $this->options['spreadsheet_id'] = trim($spreadsheetId);

        return $this;
    }

    public function sheet(string $sheetName): self
    {
        $this->options['sheet'] = trim($sheetName);

        return $this;
    }

    public function mode(SheetsMode $mode): self
    {
        $this->options['mode'] = $mode->value;

        return $this;
    }

    public function keyColumn(string $column, Map|string $mapping): self
    {
        $this->options['key_column'] = strtoupper(trim($column));
        $this->options['key_mapping'] = Map::normalize($mapping);

        return $this;
    }

    public function allowDuplicates(bool $allow = true): self
    {
        $this->options['allow_duplicates'] = $allow;

        return $this;
    }

    /**
     * @param  array<string, Map|string>  $columns
     */
    public function columns(array $columns): self
    {
        $this->mapping = $columns;
        $this->options['columns'] = $columns;

        return $this;
    }

    public function headersMode(SheetsHeaders $headers): self
    {
        $this->options['headers_mode'] = $headers->value;

        return $this;
    }

    public function valueInput(SheetsValueInput $valueInput): self
    {
        $this->options['value_input'] = $valueInput->value;

        return $this;
    }

    /**
     * @param  array<string, Map|string>  $mapping
     */
    public function map(array $mapping): self
    {
        $this->mapping = $mapping;
        $this->options['mapping'] = $mapping;

        return $this;
    }

    public function skipEmpty(bool $skip = true): self
    {
        $this->options['skip_empty'] = $skip;

        return $this;
    }

    public function option(string $key, mixed $value): self
    {
        $this->options[$key] = $value;

        return $this;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getDriver(): string
    {
        return $this->driver;
    }

    /**
     * @return array<string, Map|string>
     */
    public function getMapping(): array
    {
        return $this->mapping;
    }

    public function toEndpointConfig(): EndpointConfig
    {
        return new EndpointConfig(
            key: $this->key,
            driver: $this->driver,
            url: $this->url,
            secret: $this->secret,
            previousSecret: $this->previousSecret,
            previousSecretExpiresAt: $this->previousSecretExpiresAt,
            connectionKey: $this->connectionKey,
            events: $this->events,
            includeSensitive: $this->includeSensitive,
            exclude: $this->exclude,
            timeoutSeconds: $this->timeoutSeconds,
            connectTimeoutSeconds: $this->connectTimeoutSeconds,
            maxAttempts: $this->maxAttempts,
            retrySchedule: $this->retrySchedule,
            headers: $this->headers,
            options: $this->options,
            whenAst: $this->whenAst,
            beforeSend: $this->beforeSend,
            source: 'config',
            label: $this->label,
        );
    }
}
