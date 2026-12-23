<?php

declare(strict_types=1);

namespace Eidos\Forms\Engine;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use Eidos\Forms\Conditions\HiddenStateCleaner;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Formulas\FormulaAst;
use Eidos\Forms\Logic\FunctionRegistry;
use Eidos\Forms\Logic\LookupTable;
use Illuminate\Container\Container;
use Psr\Log\LoggerInterface;
use stdClass;

/**
 * Immutable evaluation environment for Engine v2 conditions and formulas (E10 §0.8–§0.9, §8–§9).
 */
final readonly class EvaluationContext
{
    public CarbonImmutable $now;

    public int $nowMs;

    /**
     * @param  array<string, mixed>  $state
     * @param  array{rowPath: string, index: int, parent: array<string, mixed>|null}|null  $scope
     * @param  array<string, mixed>  $computed
     * @param  array{context: array<string, mixed>, user: array<string, mixed>}  $variables
     * @param  array<string, LookupTable>  $lookupTables
     * @param  array<string, bool>  $serverFlags
     * @param  (Closure(string): bool)|null  $isHidden
     * @param  array<string, Closure(string): mixed>  $namespaceResolvers
     * @param  array<string, true>|null  $knownReferences
     */
    public function __construct(
        public array $state = [],
        public ?array $scope = null,
        public array $computed = [],
        public array $variables = ['context' => [], 'user' => ['authenticated' => false]],
        public array $lookupTables = [],
        public array $serverFlags = [],
        public ?Closure $isHidden = null,
        public string $timezone = 'UTC',
        public string $locale = 'en',
        ?CarbonImmutable $now = null,
        public ?LocaleData $localeData = null,
        public ?FunctionRegistry $functions = null,
        public bool $allowServerOnly = false,
        public array $namespaceResolvers = [],
        public ?LoggerInterface $logger = null,
        public int $maxRegexPatternLength = Engine::MAX_REGEX_PATTERN_LENGTH,
        public int $maxRegexSubjectLength = Engine::MAX_REGEX_SUBJECT_LENGTH,
        public ?array $knownReferences = null,
    ) {
        $resolvedNow = ($now ?? CarbonImmutable::now('UTC'))->setTimezone('UTC');
        $this->now = $resolvedNow;
        $this->nowMs = ((int) $resolvedNow->getTimestamp()) * 1000 + intdiv((int) $resolvedNow->microsecond, 1000);
    }

    /**
     * Determine whether a runtime `$context` array enables Engine v2 condition evaluation.
     *
     * @param  array<string, mixed>  $context
     */
    public static function hasEngineV2Context(array $context): bool
    {
        if (array_key_exists('engine_version', $context)) {
            $version = $context['engine_version'];

            return (is_int($version) || is_float($version) || (is_string($version) && is_numeric($version)))
                && (int) $version >= 2;
        }

        foreach (array_keys($context) as $key) {
            if (str_starts_with($key, 'engine_')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build an Engine v2 EvaluationContext from a runtime `$context` array.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, mixed>  $variables
     * @param  (callable(string): bool)|null  $isHidden
     */
    public static function fromRuntimeContext(
        array $state,
        array $context = [],
        array $frames = [],
        array $variables = [],
        ?string $locale = null,
        ?string $defaultTimezone = null,
        ?callable $isHidden = null,
    ): self {
        $rawTimezone = $context['engine_timezone'] ?? null;
        $timezone = is_string($rawTimezone) && $rawTimezone !== ''
            ? $rawTimezone
            : ($defaultTimezone !== null && $defaultTimezone !== '' ? $defaultTimezone : 'UTC');

        $rawLocale = $context['engine_locale'] ?? null;
        $resolvedLocale = is_string($rawLocale) && $rawLocale !== ''
            ? $rawLocale
            : ($locale !== null && $locale !== '' ? $locale : 'en');

        $now = null;
        $rawNow = $context['engine_now'] ?? null;
        if ($rawNow instanceof DateTimeInterface) {
            $now = CarbonImmutable::instance($rawNow)->setTimezone('UTC');
        } elseif (is_string($rawNow) && $rawNow !== '') {
            $nowParsed = Dates::parse($rawNow, $timezone, 0);
            if ($nowParsed !== null && $nowParsed['kind'] === 'datetime') {
                $now = CarbonImmutable::createFromTimestampMsUTC($nowParsed['epochMs']);
            } else {
                $now = CarbonImmutable::parse($rawNow, 'UTC')->setTimezone('UTC');
            }
        }

        /** @var array<string, LookupTable> $lookupTables */
        $lookupTables = [];
        $rawTables = $context['engine_lookup_tables'] ?? null;
        if (is_array($rawTables)) {
            foreach ($rawTables as $name => $spec) {
                if (! is_string($name)) {
                    continue;
                }
                if ($spec instanceof LookupTable) {
                    $lookupTables[$name] = $spec;
                } elseif (is_array($spec)) {
                    /** @var array<string, mixed> $spec */
                    $lookupTables[$name] = LookupTable::fromArray($name, $spec);
                }
            }
        }

        /** @var array<string, mixed> $contextVars */
        $contextVars = [];
        $rawContextVars = $context['engine_context_vars'] ?? null;
        if (is_array($rawContextVars)) {
            foreach ($rawContextVars as $key => $val) {
                if (is_string($key)) {
                    $contextVars[$key] = $val;
                }
            }
        }

        /** @var array<string, mixed> $userVars */
        $userVars = [];
        $rawUserVars = $context['engine_user_vars'] ?? null;
        if (is_array($rawUserVars)) {
            foreach ($rawUserVars as $key => $val) {
                if (is_string($key)) {
                    $userVars[$key] = $val;
                }
            }
        }
        if (! array_key_exists('authenticated', $userVars)) {
            $userVars['authenticated'] = false;
        }

        /** @var array<string, bool> $serverFlags */
        $serverFlags = [];
        $rawFlags = $context['engine_server_flags'] ?? null;
        if (is_array($rawFlags)) {
            foreach ($rawFlags as $key => $val) {
                if (is_string($key) && is_bool($val)) {
                    $serverFlags[$key] = $val;
                }
            }
        }

        $computed = $variables;
        if ($computed === []) {
            $rawComputed = $context[HiddenStateCleaner::CONTEXT_VARIABLES_KEY] ?? null;
            if (is_array($rawComputed)) {
                /** @var array<string, mixed> $rawComputed */
                $computed = $rawComputed;
            }
        }

        $scope = null;
        $rawScope = $context['engine_scope'] ?? null;
        if (
            is_array($rawScope)
            && isset($rawScope['rowPath'], $rawScope['index'])
            && is_string($rawScope['rowPath'])
            && $rawScope['rowPath'] !== ''
            && is_int($rawScope['index'])
        ) {
            /** @var array<string, mixed>|null $parent */
            $parent = isset($rawScope['parent']) && is_array($rawScope['parent']) ? $rawScope['parent'] : null;
            $scope = [
                'rowPath' => $rawScope['rowPath'],
                'index' => $rawScope['index'],
                'parent' => $parent,
            ];
        } else {
            $rawRowPath = $context['engine_row_path'] ?? null;
            if (is_string($rawRowPath) && $rawRowPath !== '') {
                $scope = self::buildScopeChain($rawRowPath);
            }
        }

        $hiddenClosure = $isHidden !== null
            ? ($isHidden instanceof Closure ? $isHidden : Closure::fromCallable($isHidden))
            : null;

        return new self(
            state: $state,
            scope: $scope,
            computed: $computed,
            variables: ['context' => $contextVars, 'user' => $userVars],
            lookupTables: $lookupTables,
            serverFlags: $serverFlags,
            isHidden: $hiddenClosure,
            timezone: $timezone,
            locale: $resolvedLocale,
            now: $now,
        );
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public static function forForm(AbstractForm $form, array $state, ?string $rowPath = null): self
    {
        $config = $form->getConfig();
        $timezone = $config->getTimezone();
        $locale = 'en';
        $container = Container::getInstance();
        if ($container->bound('translator')) {
            $translator = $container->make('translator');
            $resolved = $translator->getLocale();
            if ($resolved !== '') {
                $locale = $resolved;
            }
        }

        $scope = null;
        if ($rowPath !== null && $rowPath !== '') {
            $scope = self::buildScopeChain($rowPath);
        }

        return new self(
            state: $state,
            scope: $scope,
            timezone: $timezone !== '' ? $timezone : 'UTC',
            locale: $locale,
            now: CarbonImmutable::now('UTC'),
            localeData: LocaleData::default(),
            functions: new FunctionRegistry,
            allowServerOnly: true,
        );
    }

    /**
     * Build an EvaluationContext from a parity fixture `env` block (E10 §8).
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $env
     */
    public static function fromParityEnv(
        array $state,
        array $env = [],
        ?FunctionRegistry $functions = null,
        ?LocaleData $localeData = null,
    ): self {
        $timezone = isset($env['timezone']) && is_string($env['timezone']) && $env['timezone'] !== ''
            ? $env['timezone']
            : 'UTC';

        $locale = isset($env['locale']) && is_string($env['locale']) && $env['locale'] !== ''
            ? $env['locale']
            : 'en';

        $nowRaw = isset($env['now']) && is_string($env['now']) && $env['now'] !== ''
            ? $env['now']
            : '2026-01-15T12:00:00.000Z';
        $nowParsed = Dates::parse($nowRaw, $timezone, 0);
        if ($nowParsed !== null && $nowParsed['kind'] === 'datetime') {
            $now = CarbonImmutable::createFromTimestampMsUTC($nowParsed['epochMs']);
        } else {
            $now = CarbonImmutable::parse($nowRaw, 'UTC')->setTimezone('UTC');
        }

        $rawVars = isset($env['variables']) && is_array($env['variables']) ? $env['variables'] : [];
        /** @var array<string, mixed> $contextVars */
        $contextVars = isset($rawVars['context']) && is_array($rawVars['context']) ? $rawVars['context'] : [];
        /** @var array<string, mixed> $userVars */
        $userVars = isset($rawVars['user']) && is_array($rawVars['user']) ? $rawVars['user'] : [];
        if (! array_key_exists('authenticated', $userVars)) {
            $userVars['authenticated'] = false;
        }

        /** @var array<string, mixed> $computed */
        $computed = isset($env['computed']) && is_array($env['computed']) ? $env['computed'] : [];

        /** @var array<string, LookupTable> $lookupTables */
        $lookupTables = [];
        if (isset($env['lookupTables']) && is_array($env['lookupTables'])) {
            foreach ($env['lookupTables'] as $name => $spec) {
                if (! is_string($name) || ! is_array($spec)) {
                    continue;
                }
                /** @var array<string, mixed> $spec */
                $lookupTables[$name] = LookupTable::fromArray($name, $spec);
            }
        }

        /** @var array<string, bool> $serverFlags */
        $serverFlags = [];
        if (isset($env['serverFlags']) && is_array($env['serverFlags'])) {
            foreach ($env['serverFlags'] as $key => $val) {
                if (is_string($key) && is_bool($val)) {
                    $serverFlags[$key] = $val;
                }
            }
        }

        $hiddenClosure = null;
        if (isset($env['hidden']) && is_array($env['hidden'])) {
            $hiddenSet = [];
            foreach ($env['hidden'] as $path) {
                if (is_string($path) && $path !== '') {
                    $hiddenSet[$path] = true;
                }
            }
            $hiddenClosure = static fn (string $concretePath): bool => isset($hiddenSet[$concretePath]);
        }

        $scope = null;
        if (isset($env['scope']) && is_array($env['scope']) && isset($env['scope']['row']) && is_string($env['scope']['row'])) {
            $scope = self::buildScopeChain($env['scope']['row']);
        }

        $knownReferences = null;
        if (array_key_exists('knownReferences', $env) && is_array($env['knownReferences'])) {
            $knownReferences = [];
            foreach ($env['knownReferences'] as $ref) {
                if (is_string($ref) && $ref !== '') {
                    $knownReferences[$ref] = true;
                }
            }
        }

        return new self(
            state: $state,
            scope: $scope,
            computed: $computed,
            variables: ['context' => $contextVars, 'user' => $userVars],
            lookupTables: $lookupTables,
            serverFlags: $serverFlags,
            isHidden: $hiddenClosure,
            timezone: $timezone,
            locale: $locale,
            now: $now,
            localeData: $localeData ?? LocaleData::default(),
            functions: $functions ?? new FunctionRegistry,
            allowServerOnly: (bool) ($env['allowServerOnly'] ?? false),
            knownReferences: $knownReferences,
        );
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function withState(array $state): self
    {
        return new self(
            state: $state,
            scope: $this->scope,
            computed: $this->computed,
            variables: $this->variables,
            lookupTables: $this->lookupTables,
            serverFlags: $this->serverFlags,
            isHidden: $this->isHidden,
            timezone: $this->timezone,
            locale: $this->locale,
            now: $this->now,
            localeData: $this->localeData,
            functions: $this->functions,
            allowServerOnly: $this->allowServerOnly,
            namespaceResolvers: $this->namespaceResolvers,
            logger: $this->logger,
            maxRegexPatternLength: $this->maxRegexPatternLength,
            maxRegexSubjectLength: $this->maxRegexSubjectLength,
            knownReferences: $this->knownReferences,
        );
    }

    /**
     * Merge this EvaluationContext's runtime settings into a `$context` array so
     * field/container `isVisible()` and `isRequired()` evaluate under Engine v2.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function mergeIntoContext(array $context = []): array
    {
        $context['engine_version'] = 2;
        $context['engine_timezone'] = $this->timezone;
        $context['engine_locale'] = $this->locale;
        $context['engine_now'] = $this->now;
        $context['engine_lookup_tables'] = $this->lookupTables;
        $context['engine_context_vars'] = $this->variables['context'];
        $context['engine_user_vars'] = $this->variables['user'];
        $context['engine_server_flags'] = $this->serverFlags;

        if ($this->scope !== null) {
            $context['engine_scope'] = $this->scope;
        }

        return $context;
    }

    public function withNow(CarbonInterface $now): self
    {
        return new self(
            state: $this->state,
            scope: $this->scope,
            computed: $this->computed,
            variables: $this->variables,
            lookupTables: $this->lookupTables,
            serverFlags: $this->serverFlags,
            isHidden: $this->isHidden,
            timezone: $this->timezone,
            locale: $this->locale,
            now: CarbonImmutable::instance($now)->setTimezone('UTC'),
            localeData: $this->localeData,
            functions: $this->functions,
            allowServerOnly: $this->allowServerOnly,
            namespaceResolvers: $this->namespaceResolvers,
            logger: $this->logger,
            maxRegexPatternLength: $this->maxRegexPatternLength,
            maxRegexSubjectLength: $this->maxRegexSubjectLength,
            knownReferences: $this->knownReferences,
        );
    }

    /**
     * @param  array<string, bool>  $flags
     */
    public function withServerFlags(array $flags): self
    {
        return new self(
            state: $this->state,
            scope: $this->scope,
            computed: $this->computed,
            variables: $this->variables,
            lookupTables: $this->lookupTables,
            serverFlags: $flags,
            isHidden: $this->isHidden,
            timezone: $this->timezone,
            locale: $this->locale,
            now: $this->now,
            localeData: $this->localeData,
            functions: $this->functions,
            allowServerOnly: $this->allowServerOnly,
            namespaceResolvers: $this->namespaceResolvers,
            logger: $this->logger,
            maxRegexPatternLength: $this->maxRegexPatternLength,
            maxRegexSubjectLength: $this->maxRegexSubjectLength,
            knownReferences: $this->knownReferences,
        );
    }

    public function withScope(string $rowPath, int $index): self
    {
        return new self(
            state: $this->state,
            scope: [
                'rowPath' => $rowPath,
                'index' => $index,
                'parent' => $this->scope,
            ],
            computed: $this->computed,
            variables: $this->variables,
            lookupTables: $this->lookupTables,
            serverFlags: $this->serverFlags,
            isHidden: $this->isHidden,
            timezone: $this->timezone,
            locale: $this->locale,
            now: $this->now,
            localeData: $this->localeData,
            functions: $this->functions,
            allowServerOnly: $this->allowServerOnly,
            namespaceResolvers: $this->namespaceResolvers,
            logger: $this->logger,
            maxRegexPatternLength: $this->maxRegexPatternLength,
            maxRegexSubjectLength: $this->maxRegexSubjectLength,
            knownReferences: $this->knownReferences,
        );
    }

    /**
     * @param  list<string>|Closure(string): bool  $hidden
     */
    public function withHidden(array|Closure $hidden): self
    {
        if (is_array($hidden)) {
            $hiddenSet = [];
            foreach ($hidden as $path) {
                $hiddenSet[$path] = true;
            }
            $closure = static fn (string $concretePath): bool => isset($hiddenSet[$concretePath]);
        } else {
            $closure = $hidden;
        }

        return new self(
            state: $this->state,
            scope: $this->scope,
            computed: $this->computed,
            variables: $this->variables,
            lookupTables: $this->lookupTables,
            serverFlags: $this->serverFlags,
            isHidden: $closure,
            timezone: $this->timezone,
            locale: $this->locale,
            now: $this->now,
            localeData: $this->localeData,
            functions: $this->functions,
            allowServerOnly: $this->allowServerOnly,
            namespaceResolvers: $this->namespaceResolvers,
            logger: $this->logger,
            maxRegexPatternLength: $this->maxRegexPatternLength,
            maxRegexSubjectLength: $this->maxRegexSubjectLength,
            knownReferences: $this->knownReferences,
        );
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $user
     */
    public function withVariables(array $context, array $user = []): self
    {
        if (! array_key_exists('authenticated', $user)) {
            $user['authenticated'] = false;
        }

        return new self(
            state: $this->state,
            scope: $this->scope,
            computed: $this->computed,
            variables: ['context' => $context, 'user' => $user],
            lookupTables: $this->lookupTables,
            serverFlags: $this->serverFlags,
            isHidden: $this->isHidden,
            timezone: $this->timezone,
            locale: $this->locale,
            now: $this->now,
            localeData: $this->localeData,
            functions: $this->functions,
            allowServerOnly: $this->allowServerOnly,
            namespaceResolvers: $this->namespaceResolvers,
            logger: $this->logger,
            maxRegexPatternLength: $this->maxRegexPatternLength,
            maxRegexSubjectLength: $this->maxRegexSubjectLength,
            knownReferences: $this->knownReferences,
        );
    }

    /**
     * @param  array<string, mixed>  $computed
     */
    public function withComputed(array $computed): self
    {
        return new self(
            state: $this->state,
            scope: $this->scope,
            computed: $computed,
            variables: $this->variables,
            lookupTables: $this->lookupTables,
            serverFlags: $this->serverFlags,
            isHidden: $this->isHidden,
            timezone: $this->timezone,
            locale: $this->locale,
            now: $this->now,
            localeData: $this->localeData,
            functions: $this->functions,
            allowServerOnly: $this->allowServerOnly,
            namespaceResolvers: $this->namespaceResolvers,
            logger: $this->logger,
            maxRegexPatternLength: $this->maxRegexPatternLength,
            maxRegexSubjectLength: $this->maxRegexSubjectLength,
            knownReferences: $this->knownReferences,
        );
    }

    /**
     * @param  array<string, LookupTable>  $lookupTables
     */
    public function withLookupTables(array $lookupTables): self
    {
        return new self(
            state: $this->state,
            scope: $this->scope,
            computed: $this->computed,
            variables: $this->variables,
            lookupTables: $lookupTables,
            serverFlags: $this->serverFlags,
            isHidden: $this->isHidden,
            timezone: $this->timezone,
            locale: $this->locale,
            now: $this->now,
            localeData: $this->localeData,
            functions: $this->functions,
            allowServerOnly: $this->allowServerOnly,
            namespaceResolvers: $this->namespaceResolvers,
            logger: $this->logger,
            maxRegexPatternLength: $this->maxRegexPatternLength,
            maxRegexSubjectLength: $this->maxRegexSubjectLength,
            knownReferences: $this->knownReferences,
        );
    }

    public function withTimezone(string $timezone): self
    {
        return new self(
            state: $this->state,
            scope: $this->scope,
            computed: $this->computed,
            variables: $this->variables,
            lookupTables: $this->lookupTables,
            serverFlags: $this->serverFlags,
            isHidden: $this->isHidden,
            timezone: $timezone !== '' ? $timezone : 'UTC',
            locale: $this->locale,
            now: $this->now,
            localeData: $this->localeData,
            functions: $this->functions,
            allowServerOnly: $this->allowServerOnly,
            namespaceResolvers: $this->namespaceResolvers,
            logger: $this->logger,
            maxRegexPatternLength: $this->maxRegexPatternLength,
            maxRegexSubjectLength: $this->maxRegexSubjectLength,
            knownReferences: $this->knownReferences,
        );
    }

    public function withLocale(string $locale): self
    {
        return new self(
            state: $this->state,
            scope: $this->scope,
            computed: $this->computed,
            variables: $this->variables,
            lookupTables: $this->lookupTables,
            serverFlags: $this->serverFlags,
            isHidden: $this->isHidden,
            timezone: $this->timezone,
            locale: $locale !== '' ? $locale : 'en',
            now: $this->now,
            localeData: $this->localeData,
            functions: $this->functions,
            allowServerOnly: $this->allowServerOnly,
            namespaceResolvers: $this->namespaceResolvers,
            logger: $this->logger,
            maxRegexPatternLength: $this->maxRegexPatternLength,
            maxRegexSubjectLength: $this->maxRegexSubjectLength,
            knownReferences: $this->knownReferences,
        );
    }

    public function withAllowServerOnly(bool $allow): self
    {
        return new self(
            state: $this->state,
            scope: $this->scope,
            computed: $this->computed,
            variables: $this->variables,
            lookupTables: $this->lookupTables,
            serverFlags: $this->serverFlags,
            isHidden: $this->isHidden,
            timezone: $this->timezone,
            locale: $this->locale,
            now: $this->now,
            localeData: $this->localeData,
            functions: $this->functions,
            allowServerOnly: $allow,
            namespaceResolvers: $this->namespaceResolvers,
            logger: $this->logger,
            maxRegexPatternLength: $this->maxRegexPatternLength,
            maxRegexSubjectLength: $this->maxRegexSubjectLength,
            knownReferences: $this->knownReferences,
        );
    }

    public function resolvedLocaleData(): LocaleData
    {
        return $this->localeData ?? LocaleData::default();
    }

    public function resolvedFunctions(): FunctionRegistry
    {
        return $this->functions ?? new FunctionRegistry;
    }

    public function isPathHidden(string $concretePath): bool
    {
        if ($this->isHidden === null || $concretePath === '') {
            return false;
        }

        if (($this->isHidden)($concretePath)) {
            return true;
        }

        // Ancestor container/row hidden implies descendants are hidden.
        $parts = explode('.', $concretePath);
        while (count($parts) > 1) {
            array_pop($parts);
            if (($this->isHidden)(implode('.', $parts))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve a condition or formula path under E10 §0.8 & §0.9 (normalisation + effective-value rule).
     */
    public function resolveEffectiveValue(string $path): mixed
    {
        if ($path === '') {
            return null;
        }

        if ($path === '$index') {
            return $this->scope !== null ? (float) $this->scope['index'] : null;
        }

        if (str_starts_with($path, '$context.')) {
            $key = substr($path, 9);

            return Values::normalize($this->readNested($this->variables['context'], $key));
        }

        if (str_starts_with($path, '$user.')) {
            $key = substr($path, 6);

            return Values::normalize($this->readNested($this->variables['user'], $key));
        }

        if (str_starts_with($path, '$') && ! str_starts_with($path, '$.')) {
            $withoutDollar = substr($path, 1);
            $dotPos = strpos($withoutDollar, '.');
            if ($dotPos !== false) {
                $ns = substr($withoutDollar, 0, $dotPos);
                $key = substr($withoutDollar, $dotPos + 1);
                if (isset($this->namespaceResolvers[$ns])) {
                    return Values::normalize(($this->namespaceResolvers[$ns])($key));
                }
                $nsValue = $this->readNested($this->computed, $withoutDollar);

                return Values::normalize($nsValue);
            }

            return Values::normalize($this->computed[$withoutDollar] ?? null);
        }

        $concretePath = $this->toConcretePath($path);
        if ($concretePath === null) {
            return null;
        }

        if ($this->isPathHidden($concretePath)) {
            return null;
        }

        $raw = $this->readNested($this->state, $concretePath);

        return Values::normalize($raw);
    }

    /**
     * Resolve a concrete path string for a relative (`$.` / `../`) or absolute path.
     * Per E10 §0.8, `../` from top-level scope resolves to the root.
     */
    public function toConcretePath(string $path): ?string
    {
        if ($path === '') {
            return null;
        }

        if (str_starts_with($path, '$.')) {
            if ($this->scope === null) {
                return null;
            }
            $rest = substr($path, 2);

            return $rest === '' ? $this->scope['rowPath'] : $this->scope['rowPath'].'.'.$rest;
        }

        if ($path === '$') {
            return $this->scope['rowPath'] ?? null;
        }

        if (str_starts_with($path, '../')) {
            if ($this->scope === null) {
                return null;
            }

            $remainder = $path;
            $targetScope = $this->scope;
            $atRoot = false;
            while (str_starts_with($remainder, '../')) {
                $remainder = substr($remainder, 3);
                if ($atRoot || $targetScope === null) {
                    return null;
                }
                $parent = $targetScope['parent'] ?? null;
                if (is_array($parent)) {
                    $targetScope = $parent;
                } else {
                    $targetScope = null;
                    $atRoot = true;
                }
            }

            if ($remainder === '') {
                if ($atRoot) {
                    return null;
                }

                $base = $targetScope['rowPath'];

                return is_string($base) && $base !== '' ? $base : null;
            }

            if ($atRoot) {
                return $remainder;
            }

            $base = $targetScope['rowPath'];

            return is_string($base) && $base !== '' ? $base.'.'.$remainder : $remainder;
        }

        return $path;
    }

    /**
     * Resolve a wildcard path (`items.*.amount`, `$.lines.*.qty`) applying effective-value masking per item.
     *
     * @return list<mixed>
     */
    public function resolveEffectiveWildcard(string $path, int $maxItems = FormulaAst::MAX_WILDCARD_ITEMS): array
    {
        if ($path === '') {
            return [];
        }

        $concreteTemplate = $this->toConcretePath($path);
        if ($concreteTemplate === null) {
            return [];
        }

        $segments = explode('.', $concreteTemplate);
        $results = [];
        $this->collectWildcard($this->state, $segments, 0, '', $results, $maxItems);

        return $results;
    }

    public function resolveServerFlag(string $key): bool
    {
        if ($this->scope !== null) {
            $scopedKey = $key.'@'.$this->scope['rowPath'];
            if (array_key_exists($scopedKey, $this->serverFlags)) {
                return $this->serverFlags[$scopedKey];
            }
        }

        return $this->serverFlags[$key] ?? false;
    }

    /**
     * @param  array<int|string, mixed>|stdClass  $data
     */
    private function readNested(array|stdClass $data, string $path): mixed
    {
        if ($path === '') {
            return null;
        }

        $cursor = $data;
        foreach (explode('.', $path) as $segment) {
            if ($cursor instanceof stdClass) {
                $props = get_object_vars($cursor);
                if (array_key_exists($segment, $props)) {
                    $cursor = $props[$segment];
                } elseif (ctype_digit($segment) && array_key_exists((int) $segment, $props)) {
                    $cursor = $props[(int) $segment];
                } else {
                    return null;
                }

                continue;
            }

            if (! is_array($cursor)) {
                return null;
            }

            if (array_key_exists($segment, $cursor)) {
                $cursor = $cursor[$segment];
            } elseif (ctype_digit($segment) && array_key_exists((int) $segment, $cursor)) {
                $cursor = $cursor[(int) $segment];
            } else {
                return null;
            }
        }

        return $cursor;
    }

    /**
     * @param  list<string>  $segments
     * @param  list<mixed>  $results
     */
    private function collectWildcard(
        mixed $current,
        array $segments,
        int $index,
        string $concretePrefix,
        array &$results,
        int $maxItems,
    ): void {
        if (count($results) >= $maxItems) {
            return;
        }

        if ($index >= count($segments)) {
            $results[] = $this->isPathHidden($concretePrefix) ? null : Values::normalize($current);

            return;
        }

        if ($concretePrefix !== '' && $this->isPathHidden($concretePrefix)) {
            if (! in_array('*', array_slice($segments, $index), true)) {
                $results[] = null;
            }

            return;
        }

        $segment = $segments[$index];
        if ($segment === '*') {
            if (! is_array($current) || ! array_is_list($current)) {
                return;
            }

            foreach ($current as $i => $item) {
                $nextPrefix = $concretePrefix === '' ? (string) $i : "{$concretePrefix}.{$i}";
                $this->collectWildcard($item, $segments, $index + 1, $nextPrefix, $results, $maxItems);
            }

            return;
        }

        $nextPrefix = $concretePrefix === '' ? $segment : "{$concretePrefix}.{$segment}";
        $next = null;
        if ($current instanceof stdClass) {
            $props = get_object_vars($current);
            if (array_key_exists($segment, $props)) {
                $next = $props[$segment];
            } elseif (ctype_digit($segment) && array_key_exists((int) $segment, $props)) {
                $next = $props[(int) $segment];
            }
        } elseif (is_array($current)) {
            if (array_key_exists($segment, $current)) {
                $next = $current[$segment];
            } elseif (ctype_digit($segment) && array_key_exists((int) $segment, $current)) {
                $next = $current[(int) $segment];
            }
        }

        $this->collectWildcard($next, $segments, $index + 1, $nextPrefix, $results, $maxItems);
    }

    /**
     * Build a nested scope chain from a concrete row path like `orders.1.lines.2`.
     *
     * @return array{rowPath: string, index: int, parent: array<string, mixed>|null}
     */
    private static function buildScopeChain(string $rowPath): array
    {
        $segments = explode('.', $rowPath);
        $scope = null;
        $built = '';

        foreach ($segments as $segment) {
            $built = $built === '' ? $segment : $built.'.'.$segment;
            if (ctype_digit($segment)) {
                $scope = [
                    'rowPath' => $built,
                    'index' => (int) $segment,
                    'parent' => $scope,
                ];
            }
        }

        if ($scope !== null) {
            return $scope;
        }

        return [
            'rowPath' => $rowPath,
            'index' => 0,
            'parent' => null,
        ];
    }
}
