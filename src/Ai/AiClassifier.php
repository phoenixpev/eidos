<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai;

use Eidos\Forms\Ai\Exceptions\AiCapabilityUnsupportedException;
use Eidos\Forms\Ai\Exceptions\AiRequestException;
use Eidos\Forms\Ai\Exceptions\AiUnavailableException;
use Eidos\Forms\Contracts\AiClassifiableOptionsContract;
use Eidos\Forms\Contracts\AiDriverContract;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Contracts\PiiRedactorContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Events\DevTools\AiRequestBlocked;
use Eidos\Forms\Events\DevTools\AiSuggestionGenerated;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\Sanitizer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AiClassifier
{
    public function __construct(
        private readonly Container $container,
        private readonly AiManager $aiManager,
        private readonly AiAccessGate $accessGate,
        private readonly AiSourcePolicy $sourcePolicy,
        private readonly AiRunRecorder $runRecorder,
        private readonly PiiRedactorContract $redactor,
        private readonly ?ConfigRepository $config = null,
        private readonly ?CacheRepository $cache = null,
        private readonly ?EventDispatcher $events = null,
    ) {}

    /**
     * Execute the full F10a classification server pipeline.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $dependencies
     * @return array{
     *     runId: string,
     *     suggestions: list<array{value: int|string, label: string, confidence: float}>,
     *     truncated: bool,
     * }
     *
     * @throws AiRequestException
     */
    public function classify(
        AbstractForm $form,
        string $fieldPath,
        array $values,
        array $dependencies = [],
        ?Authenticatable $user = null,
        ?string $tenantId = null,
        ?string $ownerKey = null,
        ?string $locale = null,
    ): array {
        $startNs = hrtime(true);
        $formKey = $form->id();

        if (! $this->accessGate->isAllowed($tenantId, $form)) {
            $this->dispatchBlocked($formKey, $fieldPath, FormErrorCode::AiNotPermitted, $tenantId);

            throw AiRequestException::make(
                FormErrorCode::AiNotPermitted,
                'AI assistance is not enabled for this form or tenant.',
                403,
            );
        }

        if (! $this->aiManager->isConfigured()) {
            throw AiRequestException::make(
                FormErrorCode::AiNotConfigured,
                'No AI driver is configured.',
                404,
            );
        }

        $fieldMap = $this->indexFields($form->resolvedSchema(), '');
        $targetField = $fieldMap[$fieldPath] ?? null;
        if (! $targetField instanceof AbstractOptionField) {
            throw AiRequestException::make(
                FormErrorCode::AiNotPermitted,
                'Target field does not exist or does not support AI classification.',
                403,
            );
        }

        $authContext = [
            'user' => $user,
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => null,
        ];

        if (! $targetField->canBeSeen($authContext) || ! $targetField->canBeEdited($authContext)) {
            $this->dispatchBlocked($formKey, $fieldPath, FormErrorCode::AiNotPermitted, $tenantId);

            throw AiRequestException::make(
                FormErrorCode::AiNotPermitted,
                'You do not have permission to edit this field.',
                403,
            );
        }

        $spec = $this->readSuggestSpec($targetField);
        $sourcePaths = $spec['sourcePaths'];
        if ($sourcePaths === []) {
            throw AiRequestException::make(
                FormErrorCode::AiNotPermitted,
                'Target field has no configured AI suggestion sources.',
                403,
            );
        }

        $formAllowCategories = $this->accessGate->allowedCategoriesForForm($form);
        $textParts = [];
        $redactedCategories = [];

        foreach ($sourcePaths as $sourcePath) {
            $sourceField = $fieldMap[$sourcePath] ?? null;
            if (! $sourceField instanceof FieldContract) {
                throw AiRequestException::make(
                    FormErrorCode::AiNotPermitted,
                    "Source field [{$sourcePath}] is not available.",
                    403,
                );
            }

            if ($sourceField instanceof AbstractField && ! $sourceField->canBeSeen($authContext)) {
                $this->dispatchBlocked($formKey, $fieldPath, FormErrorCode::AiNotPermitted, $tenantId);

                throw AiRequestException::make(
                    FormErrorCode::AiNotPermitted,
                    'You do not have permission to read one or more source fields.',
                    403,
                );
            }

            $decision = $this->sourcePolicy->evaluate($sourceField, $formAllowCategories);
            if ($decision['action'] === AiSourcePolicy::ACTION_BLOCK) {
                $this->runRecorder->record(
                    formKey: $formKey,
                    fieldPath: $fieldPath,
                    capability: AiCapability::Classify,
                    driver: $this->aiManager->getDefaultDriver(),
                    model: null,
                    status: 'blocked',
                    inputHash: hash('sha256', "blocked|{$formKey}|{$fieldPath}|{$sourcePath}"),
                    latencyMs: $this->elapsedMs($startNs),
                    tenantId: $tenantId,
                    errorCode: FormErrorCode::AiSourceBlocked->value,
                    actor: $user,
                );
                $this->dispatchBlocked($formKey, $fieldPath, FormErrorCode::AiSourceBlocked, $tenantId);

                throw AiRequestException::make(
                    FormErrorCode::AiSourceBlocked,
                    "Source field [{$sourcePath}] cannot be sent to an AI provider due to security/PII policy.",
                    422,
                    ['source' => $sourcePath, 'reason' => $decision['reason']],
                );
            }

            $rawValue = $values[$sourcePath] ?? '';
            $stringValue = is_scalar($rawValue) ? (string) $rawValue : '';
            if ($stringValue === '') {
                continue;
            }

            $sanitizers = $sourceField->getSanitizers();
            if ($sanitizers !== []) {
                $stringValue = (string) Sanitizer::apply($stringValue, $sanitizers);
            }

            if ($decision['action'] === AiSourcePolicy::ACTION_REDACT) {
                $stringValue = $this->redactor->redact($stringValue, $decision['categories']);
                $redactedCategories = array_values(array_unique([...$redactedCategories, ...$decision['categories']]));
            }

            if (trim($stringValue) !== '') {
                $textParts[] = trim($stringValue);
            }
        }

        $combinedText = implode("\n\n", $textParts);
        if ($combinedText === '') {
            throw AiRequestException::make(
                FormErrorCode::AiSourceEmpty,
                'Source text is empty; nothing to classify.',
                422,
            );
        }

        $maxInputChars = $this->readIntConfig('form-builder.ai.max_input_chars', 4000);
        $truncated = false;
        if (mb_strlen($combinedText, 'UTF-8') > $maxInputChars) {
            $combinedText = mb_substr($combinedText, 0, $maxInputChars, 'UTF-8');
            $truncated = true;
        }

        $maxCandidates = $this->readIntConfig('form-builder.ai.classification.max_candidates', 200);
        $resolvedLocale = $locale ?? $this->defaultLocale();

        $optionContext = new OptionContext(
            formId: $formKey,
            fieldPath: $fieldPath,
            ownerKey: $ownerKey,
            subjectId: $form->getRecord()?->getKey(),
            dependencies: $dependencies,
            tenantId: $tenantId,
            user: $user,
            locale: $resolvedLocale,
        );

        [$candidates, $candidateLookup, $provider] = $this->resolveCandidates(
            $targetField,
            $optionContext,
            $maxCandidates,
            $resolvedLocale,
        );

        $candidateHash = hash('sha256', json_encode($candidates, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $inputHash = hash('sha256', "{$formKey}|{$fieldPath}|{$combinedText}|{$candidateHash}");
        $cacheKey = 'form_builder:ai:classify:'.$inputHash;
        $cacheTtl = $this->readIntConfig('form-builder.ai.classification.cache_ttl', 600);

        $driverName = $this->aiManager->getDefaultDriver();
        $model = null;
        $rawSuggestions = null;

        if ($this->cache !== null && $cacheTtl > 0) {
            $cached = $this->cache->get($cacheKey);
            if (is_array($cached) && isset($cached['suggestions']) && is_array($cached['suggestions'])) {
                $driverName = 'cache';
                $model = is_string($cached['model'] ?? null) ? $cached['model'] : null;
                $rawSuggestions = $cached['suggestions'];
            }
        }

        if ($rawSuggestions === null) {
            $driver = $this->aiManager->driver($driverName);
            if (! $driver instanceof AiDriverContract || ! in_array(AiCapability::Classify->value, $driver->capabilities(), true)) {
                throw AiRequestException::make(
                    FormErrorCode::AiCapabilityUnsupported,
                    "AI driver [{$driverName}] does not support classification.",
                    501,
                );
            }

            $timeoutSeconds = $this->readIntConfig('form-builder.ai.timeout_seconds', 10);

            try {
                $result = $driver->classify([
                    'text' => $combinedText,
                    'candidates' => $candidates,
                    'maxSuggestions' => $spec['maxSuggestions'],
                    'instructions' => $spec['instructions'],
                    'locale' => $resolvedLocale,
                    'timeoutSeconds' => $timeoutSeconds,
                ]);
            } catch (AiCapabilityUnsupportedException $exception) {
                throw AiRequestException::make(
                    FormErrorCode::AiCapabilityUnsupported,
                    $exception->getMessage(),
                    501,
                );
            } catch (AiUnavailableException $exception) {
                $this->runRecorder->record(
                    formKey: $formKey,
                    fieldPath: $fieldPath,
                    capability: AiCapability::Classify,
                    driver: $driverName,
                    model: null,
                    status: $exception->timedOut ? 'timeout' : 'failed',
                    inputHash: $inputHash,
                    latencyMs: $this->elapsedMs($startNs),
                    tenantId: $tenantId,
                    errorCode: FormErrorCode::AiUnavailable->value,
                    inputChars: mb_strlen($combinedText, 'UTF-8'),
                    actor: $user,
                );

                throw AiRequestException::make(
                    FormErrorCode::AiUnavailable,
                    $exception->getMessage(),
                    503,
                );
            } catch (Throwable $exception) {
                $wrapped = AiUnavailableException::fromProviderThrowable($exception, [$combinedText]);
                $this->runRecorder->record(
                    formKey: $formKey,
                    fieldPath: $fieldPath,
                    capability: AiCapability::Classify,
                    driver: $driverName,
                    model: null,
                    status: 'failed',
                    inputHash: $inputHash,
                    latencyMs: $this->elapsedMs($startNs),
                    tenantId: $tenantId,
                    errorCode: FormErrorCode::AiUnavailable->value,
                    inputChars: mb_strlen($combinedText, 'UTF-8'),
                    actor: $user,
                );

                throw AiRequestException::make(
                    FormErrorCode::AiUnavailable,
                    $wrapped->getMessage(),
                    503,
                );
            }

            $rawSuggestions = $result['suggestions'];
            $model = $result['model'];

            if ($this->cache !== null && $cacheTtl > 0) {
                $this->cache->put($cacheKey, [
                    'suggestions' => $rawSuggestions,
                    'model' => $model,
                ], $cacheTtl);
            }
        }

        // Filter suggestions strictly against candidate allowlist, confidence threshold, and validateValues().
        $suggestions = [];
        $seenValues = [];
        $confidenceSum = 0.0;

        foreach ($rawSuggestions as $item) {
            if (! is_array($item) || ! array_key_exists('value', $item) || ! isset($item['confidence'])) {
                continue;
            }

            $val = $item['value'];
            $conf = is_numeric($item['confidence']) ? (float) $item['confidence'] : -1.0;
            if ((! is_string($val) && ! is_int($val)) || $conf < $spec['minConfidence']) {
                continue;
            }

            $lookupKey = (string) $val;
            if (! isset($candidateLookup[$lookupKey]) || isset($seenValues[$lookupKey])) {
                continue;
            }

            if ($provider !== null && ! $provider->validateValues([$val], $optionContext)) {
                continue;
            }

            $seenValues[$lookupKey] = true;
            $confidenceSum += $conf;
            $suggestions[] = [
                'value' => $candidateLookup[$lookupKey]['value'],
                'label' => $candidateLookup[$lookupKey]['label'],
                'confidence' => $conf,
            ];

            if (count($suggestions) >= $spec['maxSuggestions']) {
                break;
            }
        }

        $latencyMs = $this->elapsedMs($startNs);
        $confidenceAvg = $suggestions !== [] ? $confidenceSum / count($suggestions) : null;

        $runId = $this->runRecorder->record(
            formKey: $formKey,
            fieldPath: $fieldPath,
            capability: AiCapability::Classify,
            driver: $driverName,
            model: $model,
            status: 'succeeded',
            inputHash: $inputHash,
            latencyMs: $latencyMs,
            tenantId: $tenantId,
            inputChars: mb_strlen($combinedText, 'UTF-8'),
            proposedPaths: $suggestions !== [] ? [$fieldPath] : [],
            confidenceAvg: $confidenceAvg,
            actor: $user,
            encryptedPayload: [
                'text' => $combinedText,
                'redactedCategories' => $redactedCategories,
                'suggestions' => $suggestions,
            ],
        );

        $this->events?->dispatch(new AiSuggestionGenerated(
            runId: $runId,
            formKey: $formKey,
            fieldPath: $fieldPath,
            suggestionCount: count($suggestions),
            latencyMs: $latencyMs,
            tenantId: $tenantId,
        ));

        return [
            'runId' => $runId,
            'suggestions' => $suggestions,
            'truncated' => $truncated,
        ];
    }

    /**
     * @return array{
     *     0: list<array{value: int|string, label: string, description?: string}>,
     *     1: array<string, array{value: int|string, label: string}>,
     *     2: OptionProviderContract|null,
     * }
     */
    private function resolveCandidates(
        AbstractOptionField $field,
        OptionContext $context,
        int $maxCandidates,
        string $locale,
    ): array {
        $providerRef = $field->getOptionProvider();
        $provider = null;
        $items = [];

        if ($providerRef !== null) {
            $resolved = $providerRef instanceof OptionProviderContract
                ? $providerRef
                : $this->container->make($providerRef);

            if ($resolved instanceof OptionProviderContract) {
                $provider = $resolved;
                $collection = $resolved instanceof AiClassifiableOptionsContract
                    ? $resolved->aiCandidates($context)
                    : $resolved->search(new OptionQuery(
                        search: '',
                        page: 1,
                        perPage: max(1, $maxCandidates),
                        dependencies: $context->dependencies,
                        context: $context,
                        locale: $locale,
                    ));

                if ($collection->hasMore) {
                    Log::warning('AI classification candidate pool was truncated.', [
                        'form_key' => $context->formId,
                        'field_path' => $context->fieldPath,
                        'max_candidates' => $maxCandidates,
                    ]);
                }

                $items = array_slice($collection->items, 0, max(1, $maxCandidates));
            }
        } else {
            $items = array_slice($field->getOptions(), 0, max(1, $maxCandidates));
        }

        $candidates = [];
        $lookup = [];
        foreach ($items as $item) {
            if (! $item instanceof OptionItem) {
                continue;
            }
            $candidate = [
                'value' => $item->value,
                'label' => $item->label,
            ];
            if ($item->description !== null && $item->description !== '') {
                $candidate['description'] = $item->description;
            }
            $candidates[] = $candidate;
            $lookup[(string) $item->value] = [
                'value' => $item->value,
                'label' => $item->label,
            ];
        }

        return [$candidates, $lookup, $provider];
    }

    /**
     * Read optional HasAi metadata from target field without hard coupling to W3A trait edits.
     *
     * @return array{sourcePaths: list<string>, minConfidence: float, maxSuggestions: int, instructions: string|null}
     */
    private function readSuggestSpec(AbstractOptionField $field): array
    {
        $defaultMin = (float) ($this->config?->get('form-builder.ai.classification.min_confidence', 0.5) ?? 0.5);
        $defaultMax = $this->readIntConfig('form-builder.ai.classification.max_suggestions', 3);

        if (! method_exists($field, 'getAiSuggestConfig')) {
            return [
                'sourcePaths' => [],
                'minConfidence' => $defaultMin,
                'maxSuggestions' => $defaultMax,
                'instructions' => null,
            ];
        }

        $raw = $field->getAiSuggestConfig();
        if (! is_array($raw)) {
            return [
                'sourcePaths' => [],
                'minConfidence' => $defaultMin,
                'maxSuggestions' => $defaultMax,
                'instructions' => null,
            ];
        }

        $rawSources = $raw['sourcePaths'] ?? $raw['source'] ?? [];
        $sources = is_string($rawSources)
            ? [$rawSources]
            : (is_array($rawSources) ? array_values(array_filter($rawSources, 'is_string')) : []);

        return [
            'sourcePaths' => $sources,
            'minConfidence' => isset($raw['minConfidence']) && is_numeric($raw['minConfidence'])
                ? (float) $raw['minConfidence']
                : $defaultMin,
            'maxSuggestions' => isset($raw['maxSuggestions']) && is_int($raw['maxSuggestions'])
                ? max(1, $raw['maxSuggestions'])
                : $defaultMax,
            'instructions' => is_string($raw['instructions'] ?? null) ? $raw['instructions'] : null,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return array<string, FieldContract>
     */
    private function indexFields(array $nodes, string $prefix): array
    {
        $map = [];
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $childPrefix = match (true) {
                    $node instanceof Repeater => $this->joinPath($prefix, $node->getName()).'.*',
                    $node instanceof Group && $node->getPrefix() !== null && $node->getPrefix() !== '' => $this->joinPath($prefix, $node->getPrefix()),
                    default => $prefix,
                };
                foreach ($this->indexFields($node->getChildren(), $childPrefix) as $path => $field) {
                    $map[$path] = $field;
                }

                continue;
            }

            if ($node instanceof FieldContract) {
                $segment = $node->getPath() !== '' ? $node->getPath() : $node->getName();
                $map[$this->joinPath($prefix, $segment)] = $node;
            }
        }

        return $map;
    }

    private function dispatchBlocked(string $formKey, string $fieldPath, FormErrorCode $code, ?string $tenantId): void
    {
        $this->events?->dispatch(new AiRequestBlocked(
            formKey: $formKey,
            fieldPath: $fieldPath,
            reasonCode: $code->value,
            tenantId: $tenantId,
        ));
    }

    private function elapsedMs(int $startNs): int
    {
        return max(0, (int) round((hrtime(true) - $startNs) / 1_000_000));
    }

    private function readIntConfig(string $key, int $default): int
    {
        $raw = $this->config?->get($key, $default);

        return is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : $default);
    }

    private function defaultLocale(): string
    {
        $locale = $this->config?->get('app.locale', 'en');

        return is_string($locale) && $locale !== '' ? $locale : 'en';
    }

    private function joinPath(string $prefix, string $segment): string
    {
        if ($prefix === '') {
            return $segment;
        }

        if ($segment === '') {
            return $prefix;
        }

        return $prefix.'.'.$segment;
    }
}
