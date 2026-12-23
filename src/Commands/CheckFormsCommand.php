<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Headless\HeadlessConfig;
use Eidos\Forms\Headless\HeadlessGuestRequiresBotDetectionException;
use Eidos\Forms\I18n\DatabaseTranslationStore;
use Eidos\Forms\I18n\TranslationExtractor;
use Eidos\Forms\I18n\TranslationOverlayBuilder;
use Eidos\Forms\I18n\TranslationStoreManager;
use Eidos\Forms\I18n\TranslationValidator;
use Eidos\Forms\Support\FormLinter;
use Eidos\Forms\Support\OctaneSafety;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionProperty;
use SplFileInfo;
use stdClass;
use Throwable;

final class CheckFormsCommand extends Command
{
    protected $signature = 'form-builder:check
        {--form=* : Specific registered form key(s) or FQCN(s) to lint (repeatable)}
        {--all : Lint all forms registered in FormBuilderRegistry (default when --form is omitted)}
        {--octane : Check for unallowlisted static properties using OctaneSafety}
        {--i18n : Validate translation coverage and entry parity across available locales}
        {--json : Emit machine-readable JSON diagnostics to stdout}
        {--strict : Treat warnings as failures (exit code 1)}';

    protected $description = 'Statically lint registered Eidos forms without database or HTTP calls';

    public function handle(
        FormBuilderRegistry $registry,
        FormLinter $linter,
    ): int {
        $asJson = (bool) $this->option('json');
        $strict = (bool) $this->option('strict');
        $checkAll = (bool) $this->option('all');
        $checkOctane = (bool) $this->option('octane');
        $checkI18n = (bool) $this->option('i18n');
        $requestedForms = $this->normalizedFormOptions();

        if ($checkAll && $requestedForms !== []) {
            $message = 'Options --form and --all are mutually exclusive.';

            if ($asJson) {
                $this->emitJson([
                    'ok' => false,
                    'strict' => $strict,
                    'summary' => [
                        'formsChecked' => 0,
                        'errors' => 1,
                        'warnings' => 0,
                    ],
                    'forms' => [
                        [
                            'key' => '',
                            'class' => '',
                            'ok' => false,
                            'diagnostics' => [
                                [
                                    'rule' => 'invalid_options',
                                    'severity' => 'error',
                                    'path' => null,
                                    'message' => $message,
                                    'meta' => new stdClass,
                                ],
                            ],
                        ],
                    ],
                ]);
            } else {
                $this->error($message);
            }

            return self::INVALID;
        }

        $config = $this->laravel->bound('config') ? $this->laravel->make('config') : null;
        $configRepo = $config instanceof ConfigRepository ? $config : null;
        $targets = $this->resolveTargets($registry, $requestedForms);
        $formResults = [];
        $totalErrors = 0;
        $totalWarnings = 0;
        /** @var array<string, true> $reportedStatics */
        $reportedStatics = [];

        foreach ($targets as $target) {
            if ($target['error'] !== null) {
                $totalErrors++;
                $formResults[] = [
                    'key' => $target['key'],
                    'class' => $target['class'],
                    'ok' => false,
                    'diagnostics' => [
                        [
                            'rule' => 'resolve_error',
                            'severity' => 'error',
                            'path' => null,
                            'message' => $target['error'],
                            'meta' => new stdClass,
                        ],
                    ],
                ];

                continue;
            }

            $form = $target['form'];
            if ($form === null) {
                $totalErrors++;
                $formResults[] = [
                    'key' => $target['key'],
                    'class' => $target['class'],
                    'ok' => false,
                    'diagnostics' => [
                        [
                            'rule' => 'resolve_error',
                            'severity' => 'error',
                            'path' => null,
                            'message' => "Form [{$target['key']}] could not be resolved.",
                            'meta' => new stdClass,
                        ],
                    ],
                ];

                continue;
            }

            try {
                $result = $linter->lint($form, $target['key'], $strict);
            } catch (Throwable $exception) {
                $totalErrors++;
                $formResults[] = [
                    'key' => $target['key'],
                    'class' => $form::class,
                    'ok' => false,
                    'diagnostics' => [
                        [
                            'rule' => 'schema_exception',
                            'severity' => 'error',
                            'path' => null,
                            'message' => "Exception while inspecting form [{$target['key']}]: {$exception->getMessage()}",
                            'meta' => [
                                'exception' => $exception::class,
                            ],
                        ],
                    ],
                ];

                continue;
            }

            $extraDiagnostics = $this->checkGuestHeadlessBotDetection($form, $target['key'], $configRepo);

            if ($checkOctane) {
                foreach ($this->checkClassOctaneSafety($form::class, $reportedStatics) as $diag) {
                    $extraDiagnostics[] = $diag;
                }
            }

            if ($checkI18n) {
                foreach ($this->checkFormI18n($form, $configRepo) as $diag) {
                    $extraDiagnostics[] = $diag;
                }
            }

            if ($extraDiagnostics !== []) {
                $result['diagnostics'] = [...$result['diagnostics'], ...$extraDiagnostics];
            }

            $formErrors = 0;
            $formWarnings = 0;
            foreach ($result['diagnostics'] as $diag) {
                if ($diag['severity'] === 'error') {
                    $formErrors++;
                } else {
                    $formWarnings++;
                }
            }

            $totalErrors += $formErrors;
            $totalWarnings += $formWarnings;
            $result['ok'] = $strict ? ($formErrors === 0 && $formWarnings === 0) : $formErrors === 0;
            $formResults[] = $result;
        }

        if ($checkOctane) {
            $packageOctaneDiagnostics = $this->checkPackageOctaneSafety($reportedStatics);
            if ($packageOctaneDiagnostics !== []) {
                foreach ($packageOctaneDiagnostics as $diag) {
                    if ($diag['severity'] === 'error') {
                        $totalErrors++;
                    } else {
                        $totalWarnings++;
                    }
                }

                $formResults[] = [
                    'key' => '__octane__',
                    'class' => OctaneSafety::class,
                    'ok' => ! $strict,
                    'diagnostics' => $packageOctaneDiagnostics,
                ];
            }
        }

        $overallOk = $strict ? ($totalErrors === 0 && $totalWarnings === 0) : $totalErrors === 0;

        $payload = [
            'ok' => $overallOk,
            'strict' => $strict,
            'summary' => [
                'formsChecked' => count($formResults),
                'errors' => $totalErrors,
                'warnings' => $totalWarnings,
            ],
            'forms' => $formResults,
        ];

        if ($asJson) {
            $this->emitJson($payload);
        } else {
            $this->renderHumanOutput($payload);
        }

        return $overallOk ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>
     */
    private function checkGuestHeadlessBotDetection(
        AbstractForm $form,
        string $formKey,
        ?ConfigRepository $config,
    ): array {
        try {
            HeadlessConfig::fromForm($form, $config)->assertGuestBotDetection($form);
        } catch (HeadlessGuestRequiresBotDetectionException $exception) {
            return [[
                'rule' => 'headless_guest_bot_detection',
                'severity' => 'warning',
                'path' => null,
                'message' => $exception->getMessage(),
                'meta' => [
                    'formKey' => $formKey,
                    'class' => $form::class,
                ],
            ]];
        }

        return [];
    }

    /**
     * @param  class-string<AbstractForm>  $formClass
     * @param  array<string, true>  $reportedStatics
     * @return list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>
     */
    private function checkClassOctaneSafety(string $formClass, array &$reportedStatics): array
    {
        $diagnostics = [];
        $reflection = new ReflectionClass($formClass);

        foreach ($reflection->getProperties(ReflectionProperty::IS_STATIC) as $property) {
            $declaringClass = $property->getDeclaringClass()->getName();
            $propertyName = $property->getName();
            $key = "{$declaringClass}::\${$propertyName}";

            if (isset($reportedStatics[$key]) || OctaneSafety::isAllowed($declaringClass, $propertyName)) {
                continue;
            }

            $reportedStatics[$key] = true;
            $diagnostics[] = [
                'rule' => 'octane_unsafe_static',
                'severity' => 'warning',
                'path' => null,
                'message' => "Static property [{$key}] is not allowlisted in OctaneSafety::ALLOWED_STATICS.",
                'meta' => [
                    'class' => $declaringClass,
                    'property' => $propertyName,
                ],
            ];
        }

        return $diagnostics;
    }

    /**
     * Scan package `src/` files via PHP tokenizer so Octane checks never trigger autoloading side effects.
     *
     * @param  array<string, true>  $reportedStatics
     * @return list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>
     */
    private function checkPackageOctaneSafety(array &$reportedStatics): array
    {
        $srcRoot = dirname(__DIR__);
        if (! is_dir($srcRoot)) {
            return [];
        }

        $diagnostics = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcRoot));

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $contents = file_get_contents($file->getPathname());
            if ($contents === false || ! str_contains($contents, 'static')) {
                continue;
            }

            foreach ($this->extractStaticPropertiesFromSource($contents) as $entry) {
                $class = $entry['class'];
                $property = $entry['property'];
                $key = "{$class}::\${$property}";

                if (isset($reportedStatics[$key]) || OctaneSafety::isAllowed($class, $property)) {
                    continue;
                }

                $reportedStatics[$key] = true;
                $diagnostics[] = [
                    'rule' => 'octane_unsafe_static',
                    'severity' => 'warning',
                    'path' => null,
                    'message' => "Static property [{$key}] is not allowlisted in OctaneSafety::ALLOWED_STATICS.",
                    'meta' => [
                        'class' => $class,
                        'property' => $property,
                    ],
                ];
            }
        }

        return $diagnostics;
    }

    /**
     * @return list<array{class: string, property: string}>
     */
    private function extractStaticPropertiesFromSource(string $source): array
    {
        $tokens = token_get_all($source);
        $count = count($tokens);
        $namespace = '';
        $currentClass = null;
        $classBraceDepth = 0;
        $braceDepth = 0;
        $results = [];

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (is_string($token)) {
                if ($token === '{') {
                    $braceDepth++;
                } elseif ($token === '}') {
                    $braceDepth--;
                    if ($currentClass !== null && $braceDepth < $classBraceDepth) {
                        $currentClass = null;
                        $classBraceDepth = 0;
                    }
                }

                continue;
            }

            $id = $token[0];

            if ($id === T_NAMESPACE) {
                $nsParts = [];
                for ($j = $i + 1; $j < $count; $j++) {
                    $next = $tokens[$j];
                    if (is_string($next)) {
                        if ($next === ';' || $next === '{') {
                            break;
                        }

                        continue;
                    }
                    if ($next[0] === T_NAME_QUALIFIED || $next[0] === T_STRING) {
                        $nsParts[] = $next[1];
                    }
                }
                $namespace = implode('\\', $nsParts);

                continue;
            }

            if ($id === T_CLASS && $currentClass === null) {
                $prev = $this->previousMeaningfulToken($tokens, $i);
                if (is_array($prev) && $prev[0] === T_DOUBLE_COLON) {
                    continue;
                }
                if (is_array($prev) && $prev[0] === T_NEW) {
                    continue;
                }

                $className = null;
                for ($j = $i + 1; $j < $count; $j++) {
                    $next = $tokens[$j];
                    if (is_string($next) && $next === '{') {
                        $braceDepth++;
                        $i = $j;
                        break;
                    }
                    if (is_array($next) && $next[0] === T_STRING && $className === null) {
                        $className = $next[1];
                    }
                }

                if ($className !== null) {
                    $currentClass = $namespace !== '' ? "{$namespace}\\{$className}" : $className;
                    $classBraceDepth = $braceDepth;
                }

                continue;
            }

            if ($currentClass !== null && $braceDepth === $classBraceDepth && $id === T_STATIC) {
                $prevMeaningful = $this->previousMeaningfulToken($tokens, $i);
                if (
                    is_string($prevMeaningful)
                    && in_array($prevMeaningful, [':', '(', ',', '|', '&', '?'], true)
                ) {
                    continue;
                }
                if (
                    is_array($prevMeaningful)
                    && in_array($prevMeaningful[0], [T_RETURN, T_NEW, T_INSTANCEOF], true)
                ) {
                    continue;
                }

                $nextMeaningful = $this->nextMeaningfulToken($tokens, $i);
                if (is_array($nextMeaningful) && in_array($nextMeaningful[0], [T_FUNCTION, T_FN, T_DOUBLE_COLON], true)) {
                    continue;
                }

                for ($j = $i + 1; $j < $count; $j++) {
                    $candidate = $tokens[$j];
                    if (is_string($candidate)) {
                        if (in_array($candidate, [';', '=', '{', '(', ')', ','], true)) {
                            break;
                        }

                        continue;
                    }
                    if (in_array($candidate[0], [T_FUNCTION, T_FN, T_DOUBLE_COLON], true)) {
                        break;
                    }
                    if ($candidate[0] === T_VARIABLE) {
                        $results[] = [
                            'class' => $currentClass,
                            'property' => ltrim($candidate[1], '$'),
                        ];
                        break;
                    }
                }
            }
        }

        return $results;
    }

    /**
     * @param  list<array{0: int, 1: string, 2: int}|string>  $tokens
     * @return array{0: int, 1: string, 2: int}|string|null
     */
    private function previousMeaningfulToken(array $tokens, int $index): array|string|null
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $token;
        }

        return null;
    }

    /**
     * @param  list<array{0: int, 1: string, 2: int}|string>  $tokens
     * @return array{0: int, 1: string, 2: int}|string|null
     */
    private function nextMeaningfulToken(array $tokens, int $index): array|string|null
    {
        $count = count($tokens);
        for ($i = $index + 1; $i < $count; $i++) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $token;
        }

        return null;
    }

    /**
     * @return list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>
     */
    private function checkFormI18n(AbstractForm $form, ?ConfigRepository $config): array
    {
        $extractor = $this->laravel->bound(TranslationExtractor::class)
            ? $this->laravel->make(TranslationExtractor::class)
            : new TranslationExtractor;
        if (! $extractor instanceof TranslationExtractor) {
            $extractor = new TranslationExtractor;
        }
        $overlayBuilder = $this->laravel->bound(TranslationOverlayBuilder::class)
            ? $this->laravel->make(TranslationOverlayBuilder::class)
            : new TranslationOverlayBuilder(container: $this->laravel);
        if (! $overlayBuilder instanceof TranslationOverlayBuilder) {
            $overlayBuilder = new TranslationOverlayBuilder(container: $this->laravel);
        }
        $storeManager = $this->laravel->bound(TranslationStoreManager::class)
            ? $this->laravel->make(TranslationStoreManager::class)
            : new TranslationStoreManager($this->laravel);
        if (! $storeManager instanceof TranslationStoreManager) {
            $storeManager = new TranslationStoreManager($this->laravel);
        }
        $validator = $this->laravel->bound(TranslationValidator::class)
            ? $this->laravel->make(TranslationValidator::class)
            : new TranslationValidator;
        if (! $validator instanceof TranslationValidator) {
            $validator = new TranslationValidator;
        }

        $knownEntries = $extractor->extract($form);
        $locales = $overlayBuilder->availableLocales($form);
        $rawSource = $config?->get('app.fallback_locale', $config->get('app.locale', 'en'));
        $sourceLocale = is_string($rawSource) && trim($rawSource) !== '' ? trim($rawSource) : 'en';
        $store = $storeManager->driver();
        $formKey = $form->id();
        $diagnostics = [];

        foreach ($locales as $locale) {
            if ($locale === $sourceLocale) {
                continue;
            }

            try {
                if ($store instanceof DatabaseTranslationStore) {
                    $entries = $store->loadWithMetadata($formKey, $locale, null);
                    foreach ($entries as $key => $row) {
                        $validation = $validator->validateEntry($key, $row['value'], $knownEntries, $row['source_hash']);
                        foreach ($validation['errors'] as $error) {
                            $diagnostics[] = [
                                'rule' => 'i18n_invalid_translation',
                                'severity' => 'error',
                                'path' => $key,
                                'message' => "[{$locale}] {$error}",
                                'meta' => ['locale' => $locale, 'key' => $key],
                            ];
                        }
                        foreach ($validation['warnings'] as $warning) {
                            $diagnostics[] = [
                                'rule' => 'i18n_stale_translation',
                                'severity' => 'warning',
                                'path' => $key,
                                'message' => "[{$locale}] {$warning}",
                                'meta' => ['locale' => $locale, 'key' => $key],
                            ];
                        }
                    }

                    foreach (array_keys($knownEntries) as $key) {
                        if (! isset($entries[$key]) || $entries[$key]['value'] === '') {
                            $diagnostics[] = [
                                'rule' => 'i18n_missing_translation',
                                'severity' => 'warning',
                                'path' => $key,
                                'message' => "[{$locale}] Missing translation for key [{$key}].",
                                'meta' => ['locale' => $locale, 'key' => $key],
                            ];
                        }
                    }
                } else {
                    $entries = $store->load($formKey, $locale, null);
                    foreach ($entries as $key => $value) {
                        $validation = $validator->validateEntry($key, $value, $knownEntries);
                        foreach ($validation['errors'] as $error) {
                            $diagnostics[] = [
                                'rule' => 'i18n_invalid_translation',
                                'severity' => 'error',
                                'path' => $key,
                                'message' => "[{$locale}] {$error}",
                                'meta' => ['locale' => $locale, 'key' => $key],
                            ];
                        }
                    }

                    foreach (array_keys($knownEntries) as $key) {
                        if (! isset($entries[$key]) || $entries[$key] === '') {
                            $diagnostics[] = [
                                'rule' => 'i18n_missing_translation',
                                'severity' => 'warning',
                                'path' => $key,
                                'message' => "[{$locale}] Missing translation for key [{$key}].",
                                'meta' => ['locale' => $locale, 'key' => $key],
                            ];
                        }
                    }
                }
            } catch (Throwable $exception) {
                $diagnostics[] = [
                    'rule' => 'i18n_store_unavailable',
                    'severity' => 'warning',
                    'path' => null,
                    'message' => "[{$locale}] Unable to inspect translations for form [{$formKey}]: {$exception->getMessage()}",
                    'meta' => ['locale' => $locale, 'exception' => $exception::class],
                ];
            }
        }

        return $diagnostics;
    }

    /**
     * @return list<string>
     */
    private function normalizedFormOptions(): array
    {
        $raw = $this->option('form');
        if (! is_array($raw)) {
            return [];
        }

        $forms = [];
        foreach ($raw as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $trimmed = trim($entry);
            if ($trimmed !== '') {
                $forms[] = $trimmed;
            }
        }

        return $forms;
    }

    /**
     * @param  list<string>  $requestedForms
     * @return list<array{key: string, class: string, form: AbstractForm|null, error: string|null}>
     */
    private function resolveTargets(FormBuilderRegistry $registry, array $requestedForms): array
    {
        $targets = [];

        if ($requestedForms === []) {
            $all = $registry->all();
            ksort($all);

            foreach ($all as $key => $formClass) {
                try {
                    $form = $registry->resolve($key);
                    $targets[] = [
                        'key' => $key,
                        'class' => $form::class,
                        'form' => $form,
                        'error' => null,
                    ];
                } catch (Throwable $exception) {
                    $targets[] = [
                        'key' => $key,
                        'class' => $formClass,
                        'form' => null,
                        'error' => "Failed to resolve form [{$key}]: {$exception->getMessage()}",
                    ];
                }
            }

            return $targets;
        }

        foreach ($requestedForms as $target) {
            if ($registry->hasForm($target)) {
                try {
                    $form = $registry->resolve($target);
                    $targets[] = [
                        'key' => $target,
                        'class' => $form::class,
                        'form' => $form,
                        'error' => null,
                    ];
                } catch (Throwable $exception) {
                    $targets[] = [
                        'key' => $target,
                        'class' => '',
                        'form' => null,
                        'error' => "Failed to resolve form [{$target}]: {$exception->getMessage()}",
                    ];
                }

                continue;
            }

            if (class_exists($target) && is_subclass_of($target, AbstractForm::class)) {
                try {
                    $resolved = $this->laravel->make($target);
                    if (! $resolved instanceof AbstractForm) {
                        $targets[] = [
                            'key' => $target,
                            'class' => $target,
                            'form' => null,
                            'error' => "Class [{$target}] did not resolve to an AbstractForm instance.",
                        ];

                        continue;
                    }

                    $targets[] = [
                        'key' => $resolved->id(),
                        'class' => $resolved::class,
                        'form' => $resolved,
                        'error' => null,
                    ];
                } catch (Throwable $exception) {
                    $targets[] = [
                        'key' => $target,
                        'class' => $target,
                        'form' => null,
                        'error' => "Failed to resolve form [{$target}]: {$exception->getMessage()}",
                    ];
                }

                continue;
            }

            $targets[] = [
                'key' => $target,
                'class' => '',
                'form' => null,
                'error' => "Form [{$target}] is not registered and is not a valid AbstractForm class.",
            ];
        }

        return $targets;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function emitJson(array $payload): void
    {
        $this->line(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array{
     *     ok: bool,
     *     strict: bool,
     *     summary: array{formsChecked: int, errors: int, warnings: int},
     *     forms: list<array{
     *         key: string,
     *         class: string,
     *         ok: bool,
     *         diagnostics: list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>,
     *     }>,
     * }  $payload
     */
    private function renderHumanOutput(array $payload): void
    {
        if ($payload['summary']['formsChecked'] === 0) {
            $this->info('No registered forms found to check.');

            return;
        }

        foreach ($payload['forms'] as $formResult) {
            if ($formResult['diagnostics'] === []) {
                $this->info("PASS {$formResult['key']} ({$formResult['class']})");

                continue;
            }

            $status = $formResult['ok'] ? 'WARN' : 'FAIL';
            $this->line("{$status} {$formResult['key']} ({$formResult['class']})");

            foreach ($formResult['diagnostics'] as $diag) {
                $location = $diag['path'] !== null ? " [{$diag['path']}]" : '';
                $line = "  - [{$diag['severity']}] {$diag['rule']}{$location}: {$diag['message']}";
                if ($diag['severity'] === 'error') {
                    $this->error($line);
                } else {
                    $this->warn($line);
                }
            }
        }

        $summary = $payload['summary'];
        $summaryLine = sprintf(
            'Checked %d form(s): %d error(s), %d warning(s)%s.',
            $summary['formsChecked'],
            $summary['errors'],
            $summary['warnings'],
            $payload['strict'] ? ' (strict)' : '',
        );

        if ($payload['ok']) {
            $this->info($summaryLine);
        } else {
            $this->error($summaryLine);
        }
    }
}
