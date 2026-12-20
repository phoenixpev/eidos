<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

final class MakeOptionProviderCommand extends Command
{
    protected $signature = 'make:option-provider
        {name : The name of the option provider class}
        {--model= : Optional Eloquent model class to reference}
        {--force : Overwrite an existing option provider class}';

    protected $description = 'Create a new Eidos remote option provider class';

    public function __construct(
        private readonly Filesystem $files,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $rawName = $this->argument('name');
        if (! is_string($rawName) || trim($rawName) === '') {
            $this->error('A valid option provider name is required.');

            return self::FAILURE;
        }

        $normalized = trim(str_replace('\\', '/', $rawName), '/');
        $segments = array_values(array_filter(explode('/', $normalized), static fn (string $s): bool => $s !== ''));
        if ($segments === []) {
            $this->error('A valid option provider name is required.');

            return self::FAILURE;
        }

        $className = Str::studly(array_pop($segments));
        $studlySegments = array_map([Str::class, 'studly'], $segments);
        $subNamespace = $studlySegments !== [] ? '\\'.implode('\\', $studlySegments) : '';
        $subPath = $studlySegments !== [] ? implode('/', $studlySegments).'/' : '';

        $rootNamespace = rtrim($this->laravel->getNamespace(), '\\');
        $namespace = "{$rootNamespace}\\Forms\\OptionProviders{$subNamespace}";
        $targetPath = $this->laravel->path("Forms/OptionProviders/{$subPath}{$className}.php");

        if ($this->files->exists($targetPath) && ! (bool) $this->option('force')) {
            $this->error("Option provider [{$namespace}\\{$className}] already exists.");

            return self::FAILURE;
        }

        $stub = $this->readStub('option-provider.stub');
        $content = str_replace(
            ['{{ namespace }}', '{{ class }}'],
            [$namespace, $className],
            $stub,
        );

        $model = $this->option('model');
        if (is_string($model) && trim($model) !== '') {
            $modelClass = '\\'.ltrim(trim($model), '\\');
            $content = str_replace(
                "public function search(OptionQuery \$query): OptionCollection\n    {",
                "public function search(OptionQuery \$query): OptionCollection\n    {\n        // Query model: {$modelClass}",
                $content,
            );
        }

        $this->files->ensureDirectoryExists(dirname($targetPath));
        $this->files->put($targetPath, $content);

        $this->info("Option provider [{$targetPath}] created successfully.");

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
