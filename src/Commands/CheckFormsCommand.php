<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Support\FormLinter;
use Illuminate\Console\Command;
use stdClass;
use Throwable;

final class CheckFormsCommand extends Command
{
    protected $signature = 'form-builder:check
        {--form=* : Specific registered form key(s) or FQCN(s) to lint (repeatable)}
        {--all : Lint all forms registered in FormBuilderRegistry (default when --form is omitted)}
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

        $targets = $this->resolveTargets($registry, $requestedForms);
        $formResults = [];
        $totalErrors = 0;
        $totalWarnings = 0;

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

            foreach ($result['diagnostics'] as $diag) {
                if ($diag['severity'] === 'error') {
                    $totalErrors++;
                } else {
                    $totalWarnings++;
                }
            }

            $formResults[] = $result;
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
