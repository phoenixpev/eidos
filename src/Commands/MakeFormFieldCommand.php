<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

final class MakeFormFieldCommand extends Command
{
    protected $signature = 'make:form-field
        {name : The name of the custom form field class}
        {--vue : Also generate a companion Vue field component}
        {--options : Extend AbstractOptionField instead of AbstractField}
        {--force : Overwrite existing files}';

    protected $description = 'Create a new custom Eidos form field class';

    public function __construct(
        private readonly Filesystem $files,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $rawName = $this->argument('name');
        if (! is_string($rawName) || trim($rawName) === '') {
            $this->error('A valid field name is required.');

            return self::FAILURE;
        }

        $normalized = trim(str_replace('\\', '/', $rawName), '/');
        $segments = array_values(array_filter(explode('/', $normalized), static fn (string $s): bool => $s !== ''));
        if ($segments === []) {
            $this->error('A valid field name is required.');

            return self::FAILURE;
        }

        $className = Str::studly(array_pop($segments));
        $studlySegments = array_map([Str::class, 'studly'], $segments);
        $subNamespace = $studlySegments !== [] ? '\\'.implode('\\', $studlySegments) : '';
        $subPath = $studlySegments !== [] ? implode('/', $studlySegments).'/' : '';

        $rootNamespace = rtrim($this->laravel->getNamespace(), '\\');
        $namespace = "{$rootNamespace}\\Forms\\Fields{$subNamespace}";
        $targetPath = $this->laravel->path("Forms/Fields/{$subPath}{$className}.php");
        $force = (bool) $this->option('force');

        if ($this->files->exists($targetPath) && ! $force) {
            $this->error("Form field [{$namespace}\\{$className}] already exists.");

            return self::FAILURE;
        }

        $stub = $this->readStub('form-field.stub');
        $content = str_replace(
            ['{{ namespace }}', '{{ class }}', '{{ component }}'],
            [$namespace, $className, Str::kebab($className)],
            $stub,
        );

        if ((bool) $this->option('options')) {
            $content = str_replace(
                ['Eidos\\Forms\\Fields\\AbstractField', 'extends AbstractField'],
                ['Eidos\\Forms\\Fields\\AbstractOptionField', 'extends AbstractOptionField'],
                $content,
            );
        }

        $this->files->ensureDirectoryExists(dirname($targetPath));
        $this->files->put($targetPath, $content);

        $this->info("Form field [{$targetPath}] created successfully.");

        if ((bool) $this->option('vue')) {
            $vuePath = $this->laravel->resourcePath("js/components/forms/{$subPath}{$className}.vue");
            if ($this->files->exists($vuePath) && ! $force) {
                $this->error("Vue field component [{$vuePath}] already exists.");

                return self::FAILURE;
            }

            $vueStub = $this->readStub('form-field-vue.stub');
            $this->files->ensureDirectoryExists(dirname($vuePath));
            $this->files->put($vuePath, $vueStub);

            $this->info("Vue field component [{$vuePath}] created successfully.");
        }

        return self::SUCCESS;
    }

    private function readStub(string $name): string
    {
        $published = $this->laravel->basePath("stubs/form-builder/{$name}");
        if ($this->files->exists($published)) {
            return $this->files->get($published);
        }

        return $this->files->get(__DIR__."/../../stubs/{$name}");
    }
}
