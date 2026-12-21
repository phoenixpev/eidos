<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Export\JsonSchemaExporter;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Support\IdHelper;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use stdClass;
use Throwable;

final class ExportSchemaCommand extends Command
{
    protected $signature = 'form-builder:export-schema
        {form? : Registered form key or FQCN (omit with --all)}
        {--all : Export all forms registered in FormBuilderRegistry}
        {--format=json-schema : Export format: json-schema | openapi}
        {--output= : Destination file path (or directory for --all with json-schema); defaults to stdout}
        {--include-sensitive : Include redacted/encrypted/sensitive fields as writeOnly: true (defaults stripped)}
        {--exclude-sensitive : Omit redacted/encrypted/sensitive fields from the exported schema}
        {--compact : Emit compact single-line JSON instead of pretty-printed JSON}';

    protected $description = 'Export Eidos form schemas as JSON Schema Draft 2020-12 or OpenAPI 3.1.0';

    public function handle(
        FormBuilderRegistry $registry,
        JsonSchemaExporter $exporter,
        Filesystem $files,
    ): int {
        $includeFlag = (bool) $this->option('include-sensitive');
        $excludeFlag = (bool) $this->option('exclude-sensitive');

        if ($includeFlag && $excludeFlag) {
            $this->error('Options --include-sensitive and --exclude-sensitive are mutually exclusive.');

            return self::FAILURE;
        }

        $formatOption = $this->option('format');
        $format = is_string($formatOption) ? strtolower(trim($formatOption)) : '';
        if (! in_array($format, ['json-schema', 'openapi'], true)) {
            $this->error("Invalid format [{$format}]. Expected 'json-schema' or 'openapi'.");

            return self::FAILURE;
        }

        // OQ #1 locked defaults: json-schema omits sensitive fields; openapi includes them as writeOnly: true.
        $includeSensitive = match (true) {
            $includeFlag => true,
            $excludeFlag => false,
            default => $format === 'openapi',
        };

        $forms = $this->resolveForms($registry);
        if ($forms === null) {
            return self::FAILURE;
        }

        $prettyPrint = ! (bool) $this->option('compact');

        $outputOption = $this->option('output');
        $output = is_string($outputOption) && trim($outputOption) !== '' ? trim($outputOption) : null;
        $exportAll = (bool) $this->option('all');

        if ($format === 'openapi') {
            return $this->exportOpenApi($forms, $exporter, $files, $includeSensitive, $output, $prettyPrint);
        }

        return $this->exportJsonSchemas($forms, $exporter, $files, $includeSensitive, $exportAll, $output, $prettyPrint);
    }

    /**
     * @return list<AbstractForm>|null
     */
    private function resolveForms(FormBuilderRegistry $registry): ?array
    {
        $exportAll = (bool) $this->option('all');
        $formArg = $this->argument('form');
        $rawForm = is_string($formArg) && trim($formArg) !== '' ? trim($formArg) : null;

        if ($exportAll && $rawForm !== null) {
            $this->error('Cannot combine a form argument with --all.');

            return null;
        }

        if ($exportAll) {
            $forms = [];
            foreach (array_keys($registry->all()) as $key) {
                try {
                    $forms[] = $registry->resolve($key);
                } catch (Throwable $exception) {
                    $this->error("Failed to resolve form [{$key}]: {$exception->getMessage()}");

                    return null;
                }
            }

            return $forms;
        }

        if ($rawForm === null) {
            $this->error('Specify a registered form key/FQCN or pass --all.');

            return null;
        }

        if ($registry->hasForm($rawForm)) {
            try {
                return [$registry->resolve($rawForm)];
            } catch (Throwable $exception) {
                $this->error("Failed to resolve form [{$rawForm}]: {$exception->getMessage()}");

                return null;
            }
        }

        if (class_exists($rawForm) && is_subclass_of($rawForm, AbstractForm::class)) {
            try {
                $resolved = $this->laravel->make($rawForm);
                if (! $resolved instanceof AbstractForm) {
                    $this->error("Class [{$rawForm}] did not resolve to an AbstractForm instance.");

                    return null;
                }

                return [$resolved];
            } catch (Throwable $exception) {
                $this->error("Failed to resolve form [{$rawForm}]: {$exception->getMessage()}");

                return null;
            }
        }

        $this->error("Form [{$rawForm}] is not registered and is not a valid AbstractForm class.");

        return null;
    }

    /**
     * @param  list<AbstractForm>  $forms
     */
    private function exportOpenApi(
        array $forms,
        JsonSchemaExporter $exporter,
        Filesystem $files,
        bool $includeSensitive,
        ?string $output,
        bool $prettyPrint,
    ): int {
        foreach ($forms as $form) {
            if (trim($form->getConfig()->getEndpointUrl()) === '') {
                $this->warn("Form [{$form->id()}] has an empty endpoint URL; exported under components.schemas only and omitted from paths.");
            }
        }

        try {
            $document = $exporter->exportOpenApiDocument(
                forms: $forms,
                request: null,
                includeSensitive: $includeSensitive,
            );
            $json = $this->encodeJson($document, $prettyPrint);
        } catch (Throwable $exception) {
            $this->error("Failed to export OpenAPI document: {$exception->getMessage()}");

            return self::FAILURE;
        }

        if ($output === null) {
            $this->line($json);

            return self::SUCCESS;
        }

        return $this->writeFile($files, $output, $json."\n");
    }

    /**
     * @param  list<AbstractForm>  $forms
     */
    private function exportJsonSchemas(
        array $forms,
        JsonSchemaExporter $exporter,
        Filesystem $files,
        bool $includeSensitive,
        bool $exportAll,
        ?string $output,
        bool $prettyPrint,
    ): int {
        try {
            if (! $exportAll) {
                $firstForm = $forms[0] ?? null;
                if ($firstForm === null) {
                    $this->error('No form could be resolved for export.');

                    return self::FAILURE;
                }

                $schema = $exporter->exportJsonSchema(
                    form: $firstForm,
                    request: null,
                    includeSensitive: $includeSensitive,
                );
                $json = $this->encodeJson($schema, $prettyPrint);

                if ($output === null) {
                    $this->line($json);

                    return self::SUCCESS;
                }

                return $this->writeFile($files, $output, $json."\n");
            }

            if ($output !== null) {
                if ($files->isFile($output)) {
                    $this->error("Output path [{$output}] is a file; expected a directory for --all with --format=json-schema.");

                    return self::FAILURE;
                }

                $directory = rtrim($output, '/\\');
                /** @var array<string, string> $seen */
                $seen = [];
                /** @var list<array{form: AbstractForm, targetPath: string}> $targets */
                $targets = [];

                foreach ($forms as $form) {
                    $fileName = IdHelper::slug($form->id());
                    if ($fileName === '') {
                        $fileName = 'form';
                    }

                    $normalizedKey = strtolower($fileName);
                    if (array_key_exists($normalizedKey, $seen)) {
                        $this->error("Filename collision for [{$fileName}.json]: forms [{$seen[$normalizedKey]}] and [{$form->id()}] resolve to the same output file.");

                        return self::FAILURE;
                    }

                    $seen[$normalizedKey] = $form->id();
                    $targets[] = [
                        'form' => $form,
                        'targetPath' => $directory.DIRECTORY_SEPARATOR."{$fileName}.json",
                    ];
                }

                if (! $files->isDirectory($output) && ! $files->makeDirectory($output, 0755, true, true)) {
                    $this->error("Failed to create output directory [{$output}].");

                    return self::FAILURE;
                }

                foreach ($targets as $target) {
                    $schema = $exporter->exportJsonSchema(
                        form: $target['form'],
                        request: null,
                        includeSensitive: $includeSensitive,
                    );
                    $json = $this->encodeJson($schema, $prettyPrint);

                    if ($this->writeFile($files, $target['targetPath'], $json."\n") !== self::SUCCESS) {
                        return self::FAILURE;
                    }
                }

                $this->info('Exported '.count($targets)." schema(s) to [{$output}].");

                return self::SUCCESS;
            }

            /** @var array<string, string> $seen */
            $seen = [];
            $bundle = [];
            foreach ($forms as $form) {
                $formId = $form->id();
                $normalizedKey = strtolower($formId);
                if (array_key_exists($normalizedKey, $seen)) {
                    $this->error("Duplicate form ID collision: forms [{$seen[$normalizedKey]}] and [{$formId}] conflict in JSON Schema bundle.");

                    return self::FAILURE;
                }

                $seen[$normalizedKey] = $formId;
                $bundle[$formId] = $exporter->exportJsonSchema(
                    form: $form,
                    request: null,
                    includeSensitive: $includeSensitive,
                );
            }

            $this->line($this->encodeJson($bundle === [] ? new stdClass : $bundle, $prettyPrint));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error("Failed to export JSON Schema: {$exception->getMessage()}");

            return self::FAILURE;
        }
    }

    private function encodeJson(mixed $value, bool $prettyPrint): string
    {
        return $prettyPrint
            ? json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)
            : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function writeFile(Filesystem $files, string $path, string $content): int
    {
        try {
            $directory = dirname($path);
            if ($directory !== '' && $directory !== '.' && ! $files->isDirectory($directory) && ! $files->makeDirectory($directory, 0755, true, true)) {
                $this->error("Failed to create output directory [{$directory}].");

                return self::FAILURE;
            }

            if ($files->put($path, $content) === false) {
                $this->error("Failed to write output file [{$path}].");

                return self::FAILURE;
            }
        } catch (Throwable $exception) {
            $this->error("Failed to write output file [{$path}]: {$exception->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Exported schema to [{$path}].");

        return self::SUCCESS;
    }
}
