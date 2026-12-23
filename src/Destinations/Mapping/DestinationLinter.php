<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Mapping;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Destinations\Destination;
use Eidos\Forms\Destinations\DestinationHttpClientFactory;
use Eidos\Forms\Destinations\Drivers\HubSpotDestinationDriver;
use Eidos\Forms\Destinations\Drivers\SheetsValueInput;
use Eidos\Forms\Destinations\Drivers\TeamsUrlValidator;
use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Exceptions\InvalidDestinationConfigException;
use Eidos\Forms\Exceptions\WebhookSecurityException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Formulas\FormulaParser;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\WebhookUrlGuard;
use stdClass;

final class DestinationLinter
{
    public function __construct(
        private readonly FormulaParser $formulaParser = new FormulaParser,
        private readonly TeamsUrlValidator $teamsUrlValidator = new TeamsUrlValidator,
        private readonly ?DestinationHttpClientFactory $httpFactory = null,
        private readonly MappingCompiler $mappingCompiler = new MappingCompiler,
    ) {}

    /**
     * Run pure static validation against a list of E03 Destination definitions.
     *
     * @param  list<Destination>  $destinations
     * @return list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>
     */
    public function lint(AbstractForm $form, array $destinations): array
    {
        $schemaIndex = $this->indexSchema($form->resolvedSchema());
        $diagnostics = [];

        foreach ($destinations as $destination) {
            $config = $destination->toEndpointConfig();
            $this->lintUrlAndDriver($config->key, $config->driver, $config->url, $config->options, $diagnostics);

            foreach ($config->exclude as $excludePath) {
                if (! $this->pathExists($excludePath, $schemaIndex['fields'])) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'destination_unknown_exclude_path',
                        severity: 'warning',
                        path: $excludePath,
                        message: "Destination [{$config->key}] excludes unknown path [{$excludePath}].",
                        meta: ['endpoint' => $config->key],
                    );
                }
            }

            if ($config->driver === 'google_sheets') {
                $allowDuplicates = $config->boolOption('allow_duplicates', false);
                $hasKeyColumn = is_string($config->option('key_column')) && $config->option('key_column') !== '';
                if (! $allowDuplicates && ! $hasKeyColumn) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'sheets_missing_key_column',
                        severity: 'error',
                        path: null,
                        message: "Google Sheets destination [{$config->key}] requires keyColumn() unless allowDuplicates() is enabled.",
                        meta: ['endpoint' => $config->key],
                    );
                }

                $valueInput = $config->option('value_input', SheetsValueInput::Raw->value);
                $valueInputString = $valueInput instanceof SheetsValueInput ? $valueInput->value : (is_string($valueInput) ? $valueInput : SheetsValueInput::Raw->value);
                if (strtoupper($valueInputString) === SheetsValueInput::UserEntered->value) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'sheets_user_entered_warning',
                        severity: 'warning',
                        path: null,
                        message: "Google Sheets destination [{$config->key}] uses USER_ENTERED mode; formula-injection prefixing will be applied.",
                        meta: ['endpoint' => $config->key],
                    );
                }
            }

            if ($config->driver === 'hubspot' && HubSpotDestinationDriver::hasConditionalEmailPartialUpsertWarning($config)) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'hubspot_conditional_email_partial_upsert',
                    severity: 'warning',
                    path: null,
                    message: "HubSpot destination [{$config->key}] uses idProperty=email with conditional mapping; partial upserts may leave existing CRM contact properties unchanged.",
                    meta: ['endpoint' => $config->key],
                );
            }

            $mapping = $destination->getMapping();
            if ($mapping !== []) {
                $this->lintMapping(
                    endpointKey: $config->key,
                    mapping: $mapping,
                    includeSensitive: $config->includeSensitive,
                    schemaFields: $schemaIndex['fields'],
                    sensitiveFields: $schemaIndex['sensitive'],
                    repeaterPaths: $schemaIndex['repeaters'],
                    diagnostics: $diagnostics,
                );
            }
        }

        return $diagnostics;
    }

    /**
     * Validate a JSON-decoded mapping spec (DB-managed endpoints reject closures).
     *
     * @param  array<string, mixed>  $spec
     * @return list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>
     */
    public function lintSpec(string $endpointKey, array $spec): array
    {
        try {
            $this->mappingCompiler->fromSpec($spec);

            return [];
        } catch (InvalidDestinationConfigException $exception) {
            return [$this->diagnostic(
                rule: 'destination_invalid_mapping_spec',
                severity: 'error',
                path: null,
                message: $exception->getMessage(),
                meta: ['endpoint' => $endpointKey, 'errorCode' => $exception->errorCode],
            )];
        }
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintUrlAndDriver(
        string $endpointKey,
        string $driver,
        ?string $url,
        array $options,
        array &$diagnostics,
    ): void {
        if ($url === null || trim($url) === '') {
            return;
        }

        if ($driver === 'teams') {
            try {
                $allowedHosts = [];
                if (is_array($options['allowed_hosts'] ?? null)) {
                    foreach ($options['allowed_hosts'] as $host) {
                        if (is_string($host) && trim($host) !== '') {
                            $allowedHosts[] = trim($host);
                        }
                    }
                }
                $this->teamsUrlValidator->validate($url, $allowedHosts);
            } catch (InvalidDestinationConfigException $exception) {
                $rule = $exception->errorCode === FormErrorCode::TeamsConnectorRetired->value
                    ? 'teams_connector_retired'
                    : 'destination_invalid_url';

                $diagnostics[] = $this->diagnostic(
                    rule: $rule,
                    severity: 'error',
                    path: null,
                    message: $exception->getMessage(),
                    meta: ['endpoint' => $endpointKey, 'errorCode' => $exception->errorCode],
                );
            }

            return;
        }

        if ($driver === 'slack') {
            $host = DestinationHttpClientFactory::extractHost($url);
            if ($host !== 'hooks.slack.com' && $host !== 'slack.com') {
                $diagnostics[] = $this->diagnostic(
                    rule: 'slack_invalid_host',
                    severity: 'error',
                    path: null,
                    message: "Slack destination [{$endpointKey}] must target hooks.slack.com or slack.com.",
                    meta: ['endpoint' => $endpointKey],
                );

                return;
            }

            try {
                $this->resolveHttpFactory($options)->validateUrl($url, ['allowed_hosts' => ['hooks.slack.com', 'slack.com']]);
            } catch (WebhookSecurityException $exception) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'destination_ssrf_blocked',
                    severity: 'error',
                    path: null,
                    message: $exception->getMessage(),
                    meta: ['endpoint' => $endpointKey, 'errorCode' => $exception->errorCode],
                );
            }

            return;
        }

        if ($driver === 'webhook') {
            try {
                $this->resolveHttpFactory($options)->validateUrl($url, $options);
            } catch (WebhookSecurityException $exception) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'destination_ssrf_blocked',
                    severity: 'error',
                    path: null,
                    message: $exception->getMessage(),
                    meta: ['endpoint' => $endpointKey, 'errorCode' => $exception->errorCode],
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function resolveHttpFactory(array $options): DestinationHttpClientFactory
    {
        if ($this->httpFactory !== null) {
            return $this->httpFactory;
        }

        if (($options['dns_resolution'] ?? false) === true) {
            return new DestinationHttpClientFactory;
        }

        // Pure static lint skips live DNS resolution unless explicitly opted in; IP literals and schemes are still validated.
        return new DestinationHttpClientFactory(
            urlGuard: new WebhookUrlGuard(static fn (): array => ['93.184.216.34']),
        );
    }

    /**
     * @param  array<string, Map|string>  $mapping
     * @param  array<string, true>  $schemaFields
     * @param  array<string, true>  $sensitiveFields
     * @param  array<string, true>  $repeaterPaths
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintMapping(
        string $endpointKey,
        array $mapping,
        bool $includeSensitive,
        array $schemaFields,
        array $sensitiveFields,
        array $repeaterPaths,
        array &$diagnostics,
    ): void {
        foreach ($mapping as $target => $rawEntry) {
            $entry = Map::normalize($rawEntry);
            $source = $entry->getSource();
            $path = $entry->getPath() ?? '';

            if ($source === 'meta' && ! in_array($path, Map::ALLOWED_META_KEYS, true)) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'destination_unknown_meta_key',
                    severity: 'error',
                    path: $target,
                    message: "Destination [{$endpointKey}] mapping [{$target}] references unknown meta key [{$path}].",
                    meta: ['endpoint' => $endpointKey, 'metaKey' => $path],
                );

                continue;
            }

            if ($source === 'formula') {
                try {
                    $ast = $this->formulaParser->parse($path);
                    foreach ($ast->getDependencies()['fields'] as $refPath) {
                        if (! $this->pathExists($refPath, $schemaFields)) {
                            $diagnostics[] = $this->diagnostic(
                                rule: 'destination_unknown_path',
                                severity: 'error',
                                path: $target,
                                message: "Destination [{$endpointKey}] formula [{$target}] references unknown path [{$refPath}].",
                                meta: ['endpoint' => $endpointKey, 'referencedPath' => $refPath],
                            );
                        }
                    }
                } catch (FormulaException $exception) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'destination_invalid_formula',
                        severity: 'error',
                        path: $target,
                        message: "Destination [{$endpointKey}] mapping [{$target}] has an invalid formula: {$exception->getMessage()}",
                        meta: ['endpoint' => $endpointKey, 'errorCode' => $exception->errorCode],
                    );
                }

                continue;
            }

            if ($source === 'template') {
                if (preg_match_all('/\{\{\s*([A-Za-z0-9_.\-]+)(?:\s*\|[^}]*)?\s*\}\}/', $path, $matches) > 0) {
                    foreach ($matches[1] as $refPath) {
                        if (! str_starts_with($refPath, '$') && ! $this->pathExists($refPath, $schemaFields)) {
                            $diagnostics[] = $this->diagnostic(
                                rule: 'destination_unknown_path',
                                severity: 'error',
                                path: $target,
                                message: "Destination [{$endpointKey}] template [{$target}] references unknown path [{$refPath}].",
                                meta: ['endpoint' => $endpointKey, 'referencedPath' => $refPath],
                            );
                        }
                    }
                }

                continue;
            }

            if ($source !== 'field') {
                continue;
            }

            if (! $this->pathExists($path, $schemaFields)) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'destination_unknown_path',
                    severity: 'error',
                    path: $target,
                    message: "Destination [{$endpointKey}] mapping [{$target}] references unknown path [{$path}].",
                    meta: ['endpoint' => $endpointKey, 'referencedPath' => $path],
                );
            }

            if (str_contains($path, '*') && ! $entry->hasWildcardReducer()) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'destination_wildcard_missing_reducer',
                    severity: 'error',
                    path: $target,
                    message: "Destination [{$endpointKey}] mapping [{$target}] uses wildcard path [{$path}] without join(), first(), or count().",
                    meta: ['endpoint' => $endpointKey, 'referencedPath' => $path],
                );
            }

            if (isset($repeaterPaths[$path]) && ! $entry->hasWildcardReducer()) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'destination_repeater_missing_reducer',
                    severity: 'error',
                    path: $target,
                    message: "Destination [{$endpointKey}] mapping [{$target}] maps repeater [{$path}] without join(), first(), or count().",
                    meta: ['endpoint' => $endpointKey, 'referencedPath' => $path],
                );
            }

            if (! $includeSensitive && $this->pathExists($path, $sensitiveFields)) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'destination_sensitive_field_mapped',
                    severity: 'error',
                    path: $target,
                    message: "Destination [{$endpointKey}] maps sensitive field [{$path}] without includeSensitive(true).",
                    meta: ['endpoint' => $endpointKey, 'referencedPath' => $path],
                );
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return array{fields: array<string, true>, sensitive: array<string, true>, repeaters: array<string, true>}
     */
    private function indexSchema(array $nodes): array
    {
        $fields = [];
        $sensitive = [];
        $repeaters = [];
        $this->collectSchemaPaths($nodes, '', $fields, $sensitive, $repeaters);

        return [
            'fields' => $fields,
            'sensitive' => $sensitive,
            'repeaters' => $repeaters,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, true>  $fields
     * @param  array<string, true>  $sensitive
     * @param  array<string, true>  $repeaters
     */
    private function collectSchemaPaths(
        array $nodes,
        string $prefix,
        array &$fields,
        array &$sensitive,
        array &$repeaters,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $nodePrefix = $node->getPrefix();
                if ($node instanceof Repeater) {
                    $repeaterSegment = ($nodePrefix !== null && $nodePrefix !== '') ? $nodePrefix : $node->getName();
                    $nextPrefix = $repeaterSegment !== ''
                        ? ($prefix === '' ? $repeaterSegment : "{$prefix}.{$repeaterSegment}")
                        : $prefix;

                    if ($nextPrefix !== '') {
                        $repeaters[$nextPrefix] = true;
                        $fields[$nextPrefix] = true;
                    }
                } else {
                    $nextPrefix = ($nodePrefix !== null && $nodePrefix !== '')
                        ? ($prefix === '' ? $nodePrefix : "{$prefix}.{$nodePrefix}")
                        : $prefix;
                }

                $this->collectSchemaPaths($node->getChildren(), $nextPrefix, $fields, $sensitive, $repeaters);

                continue;
            }

            if ($node instanceof FieldContract) {
                $path = $node->getPath();
                if ($path === '') {
                    $path = $node->getName();
                }

                $fullPath = ($prefix !== '' && ! str_starts_with($path, $prefix.'.'))
                    ? "{$prefix}.{$path}"
                    : $path;

                if ($fullPath !== '') {
                    $fields[$fullPath] = true;
                    if ($node->isSensitive() || $node->isEncrypted()) {
                        $sensitive[$fullPath] = true;
                    }
                }
            }
        }
    }

    /**
     * @param  array<string, true>  $knownPaths
     */
    private function pathExists(string $candidate, array $knownPaths): bool
    {
        if (isset($knownPaths[$candidate])) {
            return true;
        }

        if (! str_contains($candidate, '*')) {
            return false;
        }

        $regex = '/^'.str_replace('\*', '[^.]+', preg_quote($candidate, '/')).'$/';
        foreach (array_keys($knownPaths) as $known) {
            if (preg_match($regex, $known) === 1) {
                return true;
            }
        }

        // Also match repeater child paths written as `items.*.sku` when schema records `items.sku`.
        $collapsed = (string) preg_replace('/\.\*(?=\.|$)/', '', $candidate);

        return isset($knownPaths[$collapsed]);
    }

    /**
     * @param  'error'|'warning'  $severity
     * @param  array<string, mixed>  $meta
     * @return array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}
     */
    private function diagnostic(
        string $rule,
        string $severity,
        ?string $path,
        string $message,
        array $meta = [],
    ): array {
        return [
            'rule' => $rule,
            'severity' => $severity,
            'path' => $path,
            'message' => $message,
            'meta' => $meta === [] ? new stdClass : $meta,
        ];
    }
}
