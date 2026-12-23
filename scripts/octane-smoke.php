<?php

declare(strict_types=1);

use Eidos\Forms\Exceptions\RegistryFrozenException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\FormBuilderServiceProvider;
use Eidos\Forms\Headless\HeadlessFormRegistry;
use Eidos\Forms\Plugins\PluginRegistry;
use Eidos\Forms\Support\FormBuilderContext;
use Eidos\Forms\Support\OctaneSafety;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\RoutingServiceProvider;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\TranslationServiceProvider;

$repoRoot = dirname(__DIR__);
$autoloadPath = $repoRoot.'/vendor/autoload.php';

if (! is_file($autoloadPath)) {
    fwrite(STDERR, "FAIL: Composer autoloader not found at [{$autoloadPath}]. Run composer install first.\n");
    exit(1);
}

require $autoloadPath;

/**
 * @param  list<array{0: int, 1: string, 2: int}|string>  $tokens
 * @return array{0: int, 1: string, 2: int}|string|null
 */
function octaneSmokePrevMeaningful(array $tokens, int $index): array|string|null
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
function octaneSmokeNextMeaningful(array $tokens, int $index): array|string|null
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
 * Extract static class/trait property declarations via PHP tokenizer without triggering autoloading.
 *
 * @return list<array{class: string, property: string, line: int}>
 */
function octaneSmokeExtractStatics(string $source): array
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

        if ($id === T_CURLY_OPEN || (defined('T_DOLLAR_OPEN_CURLY_BRACES') && $id === T_DOLLAR_OPEN_CURLY_BRACES)) {
            $braceDepth++;

            continue;
        }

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

        if (($id === T_CLASS || $id === T_TRAIT) && $currentClass === null) {
            $prev = octaneSmokePrevMeaningful($tokens, $i);
            if (is_array($prev) && ($prev[0] === T_DOUBLE_COLON || $prev[0] === T_NEW)) {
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
            $prevMeaningful = octaneSmokePrevMeaningful($tokens, $i);
            if (is_string($prevMeaningful) && in_array($prevMeaningful, [':', '(', ',', '|', '&', '?'], true)) {
                continue;
            }
            if (is_array($prevMeaningful) && in_array($prevMeaningful[0], [T_RETURN, T_NEW, T_INSTANCEOF], true)) {
                continue;
            }

            $nextMeaningful = octaneSmokeNextMeaningful($tokens, $i);
            if (is_array($nextMeaningful) && in_array($nextMeaningful[0], [T_FUNCTION, T_FN, T_DOUBLE_COLON], true)) {
                continue;
            }

            $exprDepth = 0;
            $afterEquals = false;
            for ($j = $i + 1; $j < $count; $j++) {
                $candidate = $tokens[$j];
                if (is_string($candidate)) {
                    if ($candidate === ';') {
                        break;
                    }
                    if (in_array($candidate, ['(', '[', '{'], true)) {
                        $exprDepth++;
                    } elseif (in_array($candidate, [')', ']', '}'], true)) {
                        $exprDepth = max(0, $exprDepth - 1);
                    } elseif ($candidate === '=' && $exprDepth === 0) {
                        $afterEquals = true;
                    } elseif ($candidate === ',' && $exprDepth === 0) {
                        $afterEquals = false;
                    }

                    continue;
                }

                if ($exprDepth === 0 && ! $afterEquals && in_array($candidate[0], [T_FUNCTION, T_FN, T_DOUBLE_COLON], true)) {
                    break;
                }

                if ($exprDepth === 0 && ! $afterEquals && $candidate[0] === T_VARIABLE) {
                    $results[] = [
                        'class' => $currentClass,
                        'property' => ltrim($candidate[1], '$'),
                        'line' => $candidate[2],
                    ];
                }
            }
        }
    }

    return $results;
}

/**
 * @return array{scannedFiles: int, allowlistedStatics: int, violations: list<string>}
 */
function octaneSmokeScanSrc(string $srcRoot): array
{
    $violations = [];
    $scannedFiles = 0;
    $allowlistedStatics = 0;
    $seen = [];

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcRoot));

    foreach ($iterator as $file) {
        if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $scannedFiles++;
        $contents = file_get_contents($file->getPathname());
        if ($contents === false || ! str_contains($contents, 'static')) {
            continue;
        }

        foreach (octaneSmokeExtractStatics($contents) as $entry) {
            $class = $entry['class'];
            $property = $entry['property'];
            $key = "{$class}::\${$property}";
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            if (OctaneSafety::isAllowed($class, $property)) {
                $allowlistedStatics++;

                continue;
            }

            $rel = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($srcRoot) - 3)), '/');
            $violations[] = "{$rel}:{$entry['line']}: unallowlisted static property [{$key}]";
        }
    }

    sort($violations);

    return [
        'scannedFiles' => $scannedFiles,
        'allowlistedStatics' => $allowlistedStatics,
        'violations' => $violations,
    ];
}

function octaneSmokeAssert(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

try {
    // 1. Static-property scan across src/ against OctaneSafety::ALLOWED_STATICS
    $scan = octaneSmokeScanSrc($repoRoot.'/src');
    if ($scan['violations'] !== []) {
        foreach ($scan['violations'] as $violation) {
            fwrite(STDERR, "FAIL: {$violation}\n");
        }
        fwrite(STDERR, sprintf("Octane smoke FAILED (%d unallowlisted static properties).\n", count($scan['violations'])));
        exit(1);
    }

    // 2. Boot FormBuilderServiceProvider in production mode (auto-freeze enabled)
    $app = new Application($repoRoot);
    Container::setInstance($app);
    Facade::setFacadeApplication($app);

    $app->instance('env', 'production');
    $app->instance('config', new Repository([
        'app' => [
            'name' => 'OctaneSmoke',
            'env' => 'production',
            'debug' => false,
            'key' => 'base64:'.base64_encode(random_bytes(32)),
            'url' => 'http://localhost',
            'timezone' => 'UTC',
            'locale' => 'en',
            'fallback_locale' => 'en',
        ],
        'cache' => [
            'default' => 'array',
            'stores' => [
                'array' => ['driver' => 'array'],
            ],
        ],
        'database' => [
            'default' => 'sqlite',
            'connections' => [
                'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            ],
        ],
        'form-builder' => [
            'octane' => [
                'freeze_registries' => true,
            ],
        ],
    ]));

    $app->register(EventServiceProvider::class);
    $app->register(FilesystemServiceProvider::class);
    $app->register(RoutingServiceProvider::class);
    $app->register(TranslationServiceProvider::class);
    $app->register(CacheServiceProvider::class);
    $app->register(FormBuilderServiceProvider::class);
    $app->boot();

    // 3. Verify registries are frozen post-boot and reject mutations with RegistryFrozenException
    $registry = $app->make(FormBuilderRegistry::class);
    $pluginRegistry = $app->make(PluginRegistry::class);
    $headlessRegistry = $app->make(HeadlessFormRegistry::class);

    octaneSmokeAssert($pluginRegistry->isFrozen(), 'PluginRegistry must be frozen after boot.');
    octaneSmokeAssert($headlessRegistry->isFrozen(), 'HeadlessFormRegistry must be frozen after boot.');
    octaneSmokeAssert($registry->isFrozen(), 'FormBuilderRegistry must be frozen after boot.');

    $rejected = false;
    try {
        $registry->registerField('__octane_smoke_field__', stdClass::class);
    } catch (RegistryFrozenException) {
        $rejected = true;
    }
    octaneSmokeAssert(
        $rejected,
        'FormBuilderRegistry::registerField() must throw RegistryFrozenException after freeze().',
    );

    $rejectedDriver = false;
    try {
        $registry->registerDraftDriver('__octane_smoke_driver__', static fn (): null => null);
    } catch (RegistryFrozenException) {
        $rejectedDriver = true;
    }
    octaneSmokeAssert(
        $rejectedDriver,
        'FormBuilderRegistry::registerDraftDriver() must throw RegistryFrozenException after freeze().',
    );

    // 4. Simulate sequential Octane requests (Tenant A -> Tenant B -> null) and assert FormBuilderContext resets cleanly
    $contextBoundByProvider = $app->bound(FormBuilderContext::class);
    if (! $contextBoundByProvider) {
        $app->scoped(FormBuilderContext::class, static fn (): FormBuilderContext => new FormBuilderContext('en', 'UTC'));
    }

    $requests = [
        ['tenant' => 'tenant-a', 'locale' => 'fr', 'timezone' => 'Europe/Paris', 'transport' => FormBuilderContext::TRANSPORT_HEADLESS, 'marker' => 'marker-a'],
        ['tenant' => 'tenant-b', 'locale' => 'de', 'timezone' => 'Europe/Berlin', 'transport' => FormBuilderContext::TRANSPORT_EMBED, 'marker' => 'marker-b'],
        ['tenant' => null, 'locale' => 'en', 'timezone' => 'UTC', 'transport' => FormBuilderContext::TRANSPORT_INERTIA, 'marker' => 'marker-null'],
    ];

    $previousContext = null;
    foreach ($requests as $step) {
        $app->forgetScopedInstances();

        $request = Request::create('/octane-smoke', 'GET');
        if ($step['tenant'] !== null) {
            $request->headers->set('X-Tenant-Id', $step['tenant']);
        }
        $app->instance('request', $request);

        $context = $app->make(FormBuilderContext::class);
        octaneSmokeAssert($context instanceof FormBuilderContext, 'Resolved FormBuilderContext must be an instance of FormBuilderContext.');
        octaneSmokeAssert($context !== $previousContext, 'FormBuilderContext must be a fresh instance after forgetScopedInstances().');
        octaneSmokeAssert($context->tenantId() === null, 'FormBuilderContext tenantId leaked across request boundary.');
        octaneSmokeAssert($context->form() === null, 'FormBuilderContext form leaked across request boundary.');
        octaneSmokeAssert($context->user() === null, 'FormBuilderContext user leaked across request boundary.');
        octaneSmokeAssert($context->locale() === 'en', 'FormBuilderContext locale leaked across request boundary.');
        octaneSmokeAssert($context->timezone() === 'UTC', 'FormBuilderContext timezone leaked across request boundary.');
        octaneSmokeAssert($context->transport() === FormBuilderContext::TRANSPORT_INERTIA, 'FormBuilderContext transport leaked across request boundary.');
        octaneSmokeAssert(! $context->has('smoke_marker'), 'FormBuilderContext attributes leaked across request boundary.');

        $context->setTenantId($step['tenant']);
        $context->setLocale($step['locale']);
        $context->setTimezone($step['timezone']);
        $context->setTransport($step['transport']);
        $context->set('smoke_marker', $step['marker']);

        octaneSmokeAssert($context->tenantId() === $step['tenant'], 'FormBuilderContext failed to store current tenantId.');
        octaneSmokeAssert($context->get('smoke_marker') === $step['marker'], 'FormBuilderContext failed to store current marker.');

        $previousContext = $context;
    }

    // Also verify explicit flush() resets all fields on the active instance
    $previousContext->flush();
    octaneSmokeAssert($previousContext->tenantId() === null, 'FormBuilderContext::flush() did not clear tenantId.');
    octaneSmokeAssert($previousContext->form() === null, 'FormBuilderContext::flush() did not clear form.');
    octaneSmokeAssert($previousContext->user() === null, 'FormBuilderContext::flush() did not clear user.');
    octaneSmokeAssert($previousContext->locale() === 'en', 'FormBuilderContext::flush() did not reset locale.');
    octaneSmokeAssert($previousContext->timezone() === 'UTC', 'FormBuilderContext::flush() did not reset timezone.');
    octaneSmokeAssert($previousContext->transport() === FormBuilderContext::TRANSPORT_INERTIA, 'FormBuilderContext::flush() did not reset transport.');
    octaneSmokeAssert(! $previousContext->has('smoke_marker'), 'FormBuilderContext::flush() did not clear attributes.');

    $bindingNote = $contextBoundByProvider ? 'provider-scoped' : 'smoke-scoped (not yet bound in provider)';
    fwrite(
        STDOUT,
        sprintf(
            "Octane smoke OK: scanned=%d PHP files (%d allowlisted statics), registries frozen (RegistryFrozenException verified), context=%s (Tenant A -> Tenant B -> null + flush).\n",
            $scan['scannedFiles'],
            $scan['allowlistedStatics'],
            $bindingNote,
        ),
    );
    exit(0);
} catch (Throwable $e) {
    fwrite(
        STDERR,
        sprintf("FAIL: %s: %s (%s:%d)\n", $e::class, $e->getMessage(), $e->getFile(), $e->getLine()),
    );
    exit(1);
}
