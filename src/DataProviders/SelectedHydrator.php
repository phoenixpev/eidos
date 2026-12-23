<?php

declare(strict_types=1);

namespace Eidos\Forms\DataProviders;

use Eidos\Forms\Contracts\BatchResolvesSelected;
use Eidos\Forms\Contracts\CacheableOptionProvider;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Contracts\TracerContract;
use Eidos\Forms\Enums\CacheVisibility;
use Eidos\Forms\Events\Observability\OptionsResolved;
use Eidos\Forms\Observability\NullTracer;
use Eidos\Forms\Observability\SpanAttributeSanitizer;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Request-scoped service batching `resolveSelected` calls by (provider class, dependency hash)
 * to eliminate N+1 provider queries during schema rendering, hydration, and lazy-node loads.
 */
final class SelectedHydrator
{
    private readonly Container $container;

    /** @var array<string, list<OptionItem>> */
    private array $requestCache = [];

    public function __construct(
        ?Container $container = null,
        private readonly ?TracerContract $tracer = null,
        private readonly ?EventDispatcher $events = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    /**
     * Hydrate selected option labels across multiple fields, batching by `(provider, depsHash)`.
     *
     * @param  array<string, array{
     *     provider: OptionProviderContract|class-string<OptionProviderContract>,
     *     values: list<int|string>,
     *     dependencies?: array<string, mixed>,
     *     fieldPath?: string,
     * }>  $requests
     * @return array{data: array<string, list<OptionItem>>, errors: array<string, true>}
     */
    public function hydrate(array $requests, OptionContext $baseContext, ?string $formKey = null): array
    {
        /** @var array<string, list<OptionItem>> $data */
        $data = [];
        /** @var array<string, true> $errors */
        $errors = [];

        if ($requests === []) {
            return ['data' => $data, 'errors' => $errors];
        }

        /** @var array<string, array{
         *     provider: OptionProviderContract,
         *     providerClass: string,
         *     dependencies: array<string, mixed>,
         *     depsHash: string,
         *     entries: array<string, array{values: list<int|string>, fieldPath: string}>,
         * }> $groups
         */
        $groups = [];
        $resolvedFormKey = $formKey ?? $baseContext->formId ?? '';

        foreach ($requests as $key => $entry) {
            $values = array_values($entry['values']);
            if ($values === []) {
                $data[$key] = [];

                continue;
            }

            $dependencies = $entry['dependencies'] ?? [];
            $depsHash = self::dependenciesHash($dependencies);
            $fieldPath = $entry['fieldPath'] ?? $key;

            $provider = $this->instantiateProvider($entry['provider']);
            if ($provider === null) {
                $errors[$key] = true;

                continue;
            }

            $providerClass = $provider::class;
            $cacheKey = self::cacheKey($providerClass, $depsHash, $values, $baseContext->locale, $baseContext->tenantId, $baseContext->user?->getAuthIdentifier());
            if (array_key_exists($cacheKey, $this->requestCache)) {
                $data[$key] = $this->requestCache[$cacheKey];
                $this->dispatchResolved(
                    formKey: $resolvedFormKey,
                    field: $fieldPath,
                    providerClass: $providerClass,
                    operation: 'resolve_selected',
                    durationMs: 0,
                    resultCount: count($data[$key]),
                    cacheOutcome: 'hit',
                    error: false,
                );

                continue;
            }

            $groupKey = $providerClass.'|'.$depsHash;
            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'provider' => $provider,
                    'providerClass' => $providerClass,
                    'dependencies' => $dependencies,
                    'depsHash' => $depsHash,
                    'entries' => [],
                ];
            }

            $groups[$groupKey]['entries'][$key] = [
                'values' => $values,
                'fieldPath' => $fieldPath,
            ];
        }

        $tracer = $this->resolveTracer();

        foreach ($groups as $group) {
            $provider = $group['provider'];
            $providerClass = $group['providerClass'];
            $dependencies = $group['dependencies'];
            $depsHash = $group['depsHash'];
            $entries = $group['entries'];

            if ($provider instanceof BatchResolvesSelected) {
                $batchRequests = [];
                foreach ($entries as $fieldKey => $entry) {
                    $batchRequests[$fieldKey] = [
                        'values' => $entry['values'],
                        'dependencies' => $dependencies,
                    ];
                }

                $groupContext = new OptionContext(
                    formId: $baseContext->formId,
                    fieldPath: null,
                    ownerKey: $baseContext->ownerKey,
                    subjectId: $baseContext->subjectId,
                    dependencies: $dependencies,
                    tenantId: $baseContext->tenantId,
                    user: $baseContext->user,
                    meta: $baseContext->meta,
                    locale: $baseContext->locale,
                );

                $firstPath = reset($entries);
                $primaryField = is_array($firstPath) ? $firstPath['fieldPath'] : '';
                $startedAt = hrtime(true);

                try {
                    /** @var array<string, list<OptionItem>> $batchResult */
                    $batchResult = $tracer->span(
                        'form_builder.option_provider.resolve_selected_batch',
                        static fn (): array => $provider->resolveSelectedBatch($batchRequests, $groupContext),
                        [
                            'form_builder.field' => SpanAttributeSanitizer::normalizeFieldPath($primaryField),
                            'form_builder.provider' => self::providerBasename($providerClass),
                            'form_builder.field_count' => count($entries),
                            'form_builder.cache_outcome' => 'miss',
                        ],
                    );

                    $durationMs = self::elapsedMs($startedAt);
                    $totalResults = 0;

                    foreach ($entries as $fieldKey => $entry) {
                        $items = array_values($batchResult[$fieldKey] ?? []);
                        $data[$fieldKey] = $items;
                        $totalResults += count($items);

                        $cacheKey = self::cacheKey($providerClass, $depsHash, $entry['values'], $baseContext->locale, $baseContext->tenantId, $baseContext->user?->getAuthIdentifier());
                        $this->requestCache[$cacheKey] = $items;
                    }

                    $this->dispatchResolved(
                        formKey: $resolvedFormKey,
                        field: $primaryField,
                        providerClass: $providerClass,
                        operation: 'resolve_selected_batch',
                        durationMs: $durationMs,
                        resultCount: $totalResults,
                        cacheOutcome: 'miss',
                        error: false,
                    );
                } catch (Throwable $exception) {
                    $durationMs = self::elapsedMs($startedAt);
                    foreach ($entries as $fieldKey => $entry) {
                        $errors[$fieldKey] = true;
                    }

                    $this->logProviderFailure($resolvedFormKey, $primaryField, $providerClass, 'resolve_selected_batch', $exception);
                    $this->dispatchResolved(
                        formKey: $resolvedFormKey,
                        field: $primaryField,
                        providerClass: $providerClass,
                        operation: 'resolve_selected_batch',
                        durationMs: $durationMs,
                        resultCount: 0,
                        cacheOutcome: 'miss',
                        error: true,
                    );
                }

                continue;
            }

            foreach ($entries as $fieldKey => $entry) {
                $fieldContext = new OptionContext(
                    formId: $baseContext->formId,
                    fieldPath: $entry['fieldPath'],
                    ownerKey: $baseContext->ownerKey,
                    subjectId: $baseContext->subjectId,
                    dependencies: $dependencies,
                    tenantId: $baseContext->tenantId,
                    user: $baseContext->user,
                    meta: $baseContext->meta,
                    locale: $baseContext->locale,
                );

                $startedAt = hrtime(true);

                try {
                    /** @var list<OptionItem> $items */
                    $items = $tracer->span(
                        'form_builder.option_provider.resolve_selected',
                        static fn (): array => array_values($provider->resolveSelected($entry['values'], $fieldContext)),
                        [
                            'form_builder.field' => SpanAttributeSanitizer::normalizeFieldPath($entry['fieldPath']),
                            'form_builder.provider' => self::providerBasename($providerClass),
                            'form_builder.cache_outcome' => 'miss',
                        ],
                    );

                    $durationMs = self::elapsedMs($startedAt);
                    $data[$fieldKey] = $items;

                    $cacheKey = self::cacheKey($providerClass, $depsHash, $entry['values'], $baseContext->locale, $baseContext->tenantId, $baseContext->user?->getAuthIdentifier());
                    $this->requestCache[$cacheKey] = $items;

                    $this->dispatchResolved(
                        formKey: $resolvedFormKey,
                        field: $entry['fieldPath'],
                        providerClass: $providerClass,
                        operation: 'resolve_selected',
                        durationMs: $durationMs,
                        resultCount: count($items),
                        cacheOutcome: 'miss',
                        error: false,
                    );
                } catch (Throwable $exception) {
                    $durationMs = self::elapsedMs($startedAt);
                    $errors[$fieldKey] = true;

                    $this->logProviderFailure($resolvedFormKey, $entry['fieldPath'], $providerClass, 'resolve_selected', $exception);
                    $this->dispatchResolved(
                        formKey: $resolvedFormKey,
                        field: $entry['fieldPath'],
                        providerClass: $providerClass,
                        operation: 'resolve_selected',
                        durationMs: $durationMs,
                        resultCount: 0,
                        cacheOutcome: 'miss',
                        error: true,
                    );
                }
            }
        }

        return ['data' => $data, 'errors' => $errors];
    }

    public function flush(): void
    {
        $this->requestCache = [];
    }

    /**
     * Return a stable opaque identifier for an option provider class.
     */
    public static function providerId(OptionProviderContract|string $provider): string
    {
        $class = $provider instanceof OptionProviderContract ? $provider::class : $provider;

        return substr(hash('sha256', $class), 0, 16);
    }

    /**
     * Resolve effective HTTP cache policy; field-level overrides may ONLY narrow visibility (Public -> Private).
     *
     * @return array{visibility: CacheVisibility, maxAge: int}
     */
    public function resolveEffectiveCache(
        OptionProviderContract $provider,
        ?CacheVisibility $fieldVisibility = null,
        ?int $fieldMaxAge = null,
    ): array {
        $config = $this->resolveConfig();
        $defaultMaxAge = $this->readIntConfig($config, 'form-builder.http_cache.options.default_max_age', 0);
        $publicCap = max(0, $this->readIntConfig($config, 'form-builder.http_cache.options.public_max_age_cap', 86400));

        $providerVisibility = $provider instanceof CacheableOptionProvider
            ? $provider->cacheVisibility()
            : CacheVisibility::Private;
        $providerMaxAge = $provider instanceof CacheableOptionProvider
            ? max(0, $provider->maxAge())
            : max(0, $defaultMaxAge);

        // Field override can only narrow Public -> Private, never widen Private -> Public.
        $effectiveVisibility = $providerVisibility === CacheVisibility::Private
            ? CacheVisibility::Private
            : ($fieldVisibility ?? CacheVisibility::Public);

        $effectiveMaxAge = $fieldMaxAge !== null ? max(0, $fieldMaxAge) : $providerMaxAge;
        if ($effectiveVisibility === CacheVisibility::Public) {
            $effectiveMaxAge = min($effectiveMaxAge, $publicCap);
        }

        return [
            'visibility' => $effectiveVisibility,
            'maxAge' => $effectiveMaxAge,
        ];
    }

    /**
     * Compute a weak ETag matching E12 §3:
     * W/"base64url(sha256(provider || versionOrBodyHash || locale || tenant || (Private ? user : '') || query))"
     */
    public static function computeEtag(
        OptionProviderContract|string $provider,
        OptionQuery $query,
        string $versionOrBodyHash,
        ?string $locale,
        int|string|null $tenantId,
        CacheVisibility $visibility,
        int|string|null $userId,
    ): string {
        $providerClass = $provider instanceof OptionProviderContract ? $provider::class : $provider;
        $normalizedQuery = self::canonicalJson([
            'search' => $query->search,
            'page' => $query->page,
            'perPage' => $query->perPage,
            'dependencies' => $query->dependencies,
            'selected' => $query->selected,
            'mode' => $query->mode,
            'parent' => $query->parent,
            'type' => $query->type,
        ]);

        $material = implode('|', [
            $providerClass,
            $versionOrBodyHash,
            $locale ?? '',
            $visibility === CacheVisibility::Public ? '' : (string) ($tenantId ?? ''),
            $visibility === CacheVisibility::Public ? '' : (string) ($userId ?? ''),
            $normalizedQuery,
        ]);

        $digest = base64_encode(hash('sha256', $material, true));

        return 'W/"'.rtrim(strtr($digest, '+/', '-_'), '=').'"';
    }

    public static function etagMatches(?string $candidate, string $current): bool
    {
        if ($candidate === null || trim($candidate) === '') {
            return false;
        }

        $normalize = static function (string $tag): string {
            $trimmed = trim($tag);
            if (str_starts_with($trimmed, 'W/')) {
                $trimmed = substr($trimmed, 2);
            }

            return trim($trimmed);
        };

        $normalizedCurrent = $normalize($current);

        foreach (explode(',', $candidate) as $part) {
            $trimmed = trim($part);
            if ($trimmed === '*') {
                return true;
            }

            if (hash_equals($normalizedCurrent, $normalize($trimmed))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $dependencies
     */
    public static function dependenciesHash(array $dependencies): string
    {
        return hash('sha256', self::canonicalJson($dependencies));
    }

    public static function canonicalJson(mixed $value): string
    {
        $sorted = self::sortKeysRecursive($value);

        return json_encode($sorted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function sortKeysRecursive(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(self::sortKeysRecursive(...), $value);
        }

        ksort($value);
        foreach ($value as $key => $item) {
            $value[$key] = self::sortKeysRecursive($item);
        }

        return $value;
    }

    /**
     * @param  list<int|string>  $values
     */
    private static function cacheKey(
        string $providerClass,
        string $depsHash,
        array $values,
        ?string $locale,
        int|string|null $tenantId,
        mixed $userId,
    ): string {
        $sortedValues = array_map(static fn (int|string $v): string => gettype($v).':'.(string) $v, $values);
        sort($sortedValues);

        return hash('sha256', implode('|', [
            $providerClass,
            $depsHash,
            implode(',', $sortedValues),
            $locale ?? '',
            (string) ($tenantId ?? ''),
            is_scalar($userId) ? (string) $userId : '',
        ]));
    }

    /**
     * @param  OptionProviderContract|class-string<OptionProviderContract>  $provider
     */
    private function instantiateProvider(OptionProviderContract|string $provider): ?OptionProviderContract
    {
        if ($provider instanceof OptionProviderContract) {
            return $provider;
        }

        if (! class_exists($provider) || ! is_a($provider, OptionProviderContract::class, true)) {
            return null;
        }

        $resolved = $this->container->make($provider);

        return $resolved instanceof OptionProviderContract ? $resolved : null;
    }

    /**
     * @param  'search'|'resolve_selected'|'resolve_selected_batch'  $operation
     * @param  'hit'|'miss'|'not_modified'  $cacheOutcome
     */
    private function dispatchResolved(
        string $formKey,
        string $field,
        string $providerClass,
        string $operation,
        int $durationMs,
        int $resultCount,
        string $cacheOutcome,
        bool $error,
    ): void {
        $config = $this->resolveConfig();
        if ($config !== null && $config->get('form-builder.observability.events', true) !== true) {
            return;
        }

        $dispatcher = $this->resolveEvents();
        if ($dispatcher === null) {
            return;
        }

        $dispatcher->dispatch(new OptionsResolved(
            formKey: $formKey,
            field: SpanAttributeSanitizer::normalizeFieldPath($field),
            providerId: self::providerId($providerClass),
            providerClass: $providerClass,
            operation: $operation,
            durationMs: $durationMs,
            resultCount: $resultCount,
            cacheOutcome: $cacheOutcome,
            error: $error,
        ));
    }

    private function logProviderFailure(
        string $formKey,
        string $field,
        string $providerClass,
        string $operation,
        Throwable $exception,
    ): void {
        try {
            if (! $this->container->bound('log')) {
                return;
            }

            Log::warning('Option provider hydration failed.', [
                'form_key' => $formKey,
                'field' => SpanAttributeSanitizer::normalizeFieldPath($field),
                'provider' => self::providerBasename($providerClass),
                'operation' => $operation,
                'exception' => $exception::class,
            ]);
        } catch (Throwable) {
            // Hydration errors are returned per-field as skipped: 'error'.
        }
    }

    private function resolveTracer(): TracerContract
    {
        if ($this->tracer !== null) {
            return $this->tracer;
        }

        if ($this->container->bound(TracerContract::class)) {
            $tracer = $this->container->make(TracerContract::class);
            if ($tracer instanceof TracerContract) {
                return $tracer;
            }
        }

        return new NullTracer;
    }

    private function resolveEvents(): ?EventDispatcher
    {
        if ($this->events !== null) {
            return $this->events;
        }

        if ($this->container->bound('events')) {
            $events = $this->container->make('events');
            if ($events instanceof EventDispatcher) {
                return $events;
            }
        }

        return null;
    }

    private function resolveConfig(): ?ConfigRepository
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        $config = $this->container->make('config');

        return $config instanceof ConfigRepository ? $config : null;
    }

    private function readIntConfig(?ConfigRepository $config, string $key, int $default): int
    {
        $raw = $config?->get($key, $default);

        return is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : $default);
    }

    private static function providerBasename(string $providerClass): string
    {
        $pos = strrpos($providerClass, '\\');

        return $pos === false ? $providerClass : substr($providerClass, $pos + 1);
    }

    private static function elapsedMs(int $startedAtNs): int
    {
        return max(0, intdiv(hrtime(true) - $startedAtNs, 1_000_000));
    }
}
