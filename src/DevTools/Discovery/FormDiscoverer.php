<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Discovery;

use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Illuminate\Contracts\Container\Container;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use RuntimeException;
use SplFileInfo;
use Throwable;

final class FormDiscoverer
{
    public function __construct(
        private readonly Container $container,
        private readonly FormBuilderRegistry $registry,
    ) {}

    /**
     * Discover all form classes from FormBuilderRegistry and configured discovery paths.
     *
     * @param  list<string>|null  $requested  Optional form keys or FQCNs to filter to.
     * @return array{
     *     forms: array<string, class-string<AbstractForm>>,
     *     errors: list<array{target: string, code: string, message: string}>,
     * }
     */
    public function discover(?array $requested = null): array
    {
        /** @var array<string, class-string<AbstractForm>> $forms */
        $forms = [];
        /** @var list<array{target: string, code: string, message: string}> $errors */
        $errors = [];

        if ($requested !== null && $requested !== []) {
            foreach ($requested as $target) {
                $trimmed = trim($target);
                if ($trimmed === '') {
                    continue;
                }

                if ($this->registry->hasForm($trimmed)) {
                    $registered = $this->registry->all()[$trimmed];
                    $this->registerDiscovered($forms, $errors, $trimmed, $registered);

                    continue;
                }

                if (class_exists($trimmed) && is_subclass_of($trimmed, AbstractForm::class)) {
                    try {
                        $instance = $this->container->make($trimmed);
                        if (! $instance instanceof AbstractForm) {
                            $errors[] = [
                                'target' => $trimmed,
                                'code' => 'form.unresolvable',
                                'message' => "Class [{$trimmed}] did not resolve to an AbstractForm instance.",
                            ];

                            continue;
                        }
                        $this->registerDiscovered($forms, $errors, $instance->id(), $instance::class);
                    } catch (Throwable $exception) {
                        $errors[] = [
                            'target' => $trimmed,
                            'code' => 'form.unresolvable',
                            'message' => "Unable to resolve form [{$trimmed}]: {$exception->getMessage()}",
                        ];
                    }

                    continue;
                }

                $errors[] = [
                    'target' => $trimmed,
                    'code' => 'form.unresolvable',
                    'message' => "Form [{$trimmed}] is not registered and is not a valid AbstractForm class.",
                ];
            }

            ksort($forms, SORT_STRING);

            return ['forms' => $forms, 'errors' => $errors];
        }

        // 1. Registered forms.
        foreach ($this->registry->all() as $key => $formClass) {
            $this->registerDiscovered($forms, $errors, $key, $formClass);
        }

        // 2. Scan configured discovery paths.
        foreach ($this->configuredPaths() as $path) {
            if (! is_dir($path)) {
                continue;
            }

            foreach ($this->scanDirectoryForForms($path) as $formClass) {
                if (in_array($formClass, $forms, true)) {
                    continue;
                }

                try {
                    $instance = $this->container->make($formClass);
                    if (! $instance instanceof AbstractForm) {
                        continue;
                    }

                    $this->registerDiscovered($forms, $errors, $instance->id(), $instance::class);
                } catch (Throwable $exception) {
                    $errors[] = [
                        'target' => $formClass,
                        'code' => 'form.unresolvable',
                        'message' => "Unable to resolve discovered form [{$formClass}]: {$exception->getMessage()}",
                    ];
                }
            }
        }

        ksort($forms, SORT_STRING);

        return ['forms' => $forms, 'errors' => $errors];
    }

    /**
     * @param  array<string, class-string<AbstractForm>>  $forms
     * @param  list<array{target: string, code: string, message: string}>  $errors
     * @param  class-string<AbstractForm>  $formClass
     */
    private function registerDiscovered(array &$forms, array &$errors, string $key, string $formClass): void
    {
        if (isset($forms[$key]) && $forms[$key] !== $formClass) {
            $errors[] = [
                'target' => $formClass,
                'code' => 'snapshot.duplicate_key',
                'message' => "Duplicate form key [{$key}] claimed by both [{$forms[$key]}] and [{$formClass}].",
            ];

            return;
        }

        $forms[$key] = $formClass;
    }

    /**
     * @return list<string>
     */
    private function configuredPaths(): array
    {
        if (! $this->container->bound('config')) {
            return [];
        }

        $paths = $this->container->make('config')->get('form-builder.dev_tooling.discovery.paths', []);
        if (! is_array($paths)) {
            return [];
        }

        $normalized = [];
        foreach ($paths as $path) {
            if (is_string($path) && trim($path) !== '') {
                $normalized[] = trim($path);
            }
        }

        return $normalized;
    }

    /**
     * Safely scan PHP files under `$directory` using tokens (never requiring arbitrary files).
     *
     * @return list<class-string<AbstractForm>>
     */
    private function scanDirectoryForForms(string $directory): array
    {
        $classes = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        foreach ($iterator as $fileInfo) {
            if (! $fileInfo instanceof SplFileInfo || ! $fileInfo->isFile()) {
                continue;
            }

            if (strtolower($fileInfo->getExtension()) !== 'php') {
                continue;
            }

            $fqcn = $this->extractClassName($fileInfo->getPathname());
            if ($fqcn === null || ! class_exists($fqcn)) {
                continue;
            }

            $reflection = new ReflectionClass($fqcn);
            if ($reflection->isAbstract() || $reflection->isInterface() || ! $reflection->isSubclassOf(AbstractForm::class)) {
                continue;
            }

            $classes[] = $fqcn;
        }

        sort($classes);

        return $classes;
    }

    private function extractClassName(string $filePath): ?string
    {
        $source = file_get_contents($filePath);
        if ($source === false) {
            throw new RuntimeException("Unable to read PHP file [{$filePath}].");
        }

        $tokens = token_get_all($source);
        $count = count($tokens);
        $namespace = '';

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (! is_array($token)) {
                continue;
            }

            if ($token[0] === T_NAMESPACE) {
                $parts = [];
                for ($j = $i + 1; $j < $count; $j++) {
                    $next = $tokens[$j];
                    if (is_string($next) && ($next === ';' || $next === '{')) {
                        break;
                    }
                    if (is_array($next) && ($next[0] === T_STRING || $next[0] === T_NAME_QUALIFIED || $next[0] === T_NS_SEPARATOR)) {
                        $parts[] = $next[1];
                    }
                }
                $namespace = trim(implode('', $parts), '\\');
            }

            if ($token[0] === T_CLASS) {
                $prevIndex = $i - 1;
                while ($prevIndex >= 0 && is_array($tokens[$prevIndex]) && $tokens[$prevIndex][0] === T_WHITESPACE) {
                    $prevIndex--;
                }
                $prev = $prevIndex >= 0 ? $tokens[$prevIndex] : null;
                if (is_array($prev) && ($prev[0] === T_DOUBLE_COLON || $prev[0] === T_NEW)) {
                    continue;
                }

                for ($j = $i + 1; $j < $count; $j++) {
                    $next = $tokens[$j];
                    if (is_array($next) && $next[0] === T_WHITESPACE) {
                        continue;
                    }
                    if (is_array($next) && $next[0] === T_STRING) {
                        return $namespace !== '' ? $namespace.'\\'.$next[1] : $next[1];
                    }

                    break;
                }
            }
        }

        return null;
    }
}
