<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

final class MakeFormCommand extends Command
{
    protected $signature = 'make:form
        {name : The name of the form class}
        {--steps : Generate a multi-step wizard form}
        {--modal : Generate a modal form}
        {--model= : Optional Eloquent model class to reference}
        {--dto= : Optional DTO class to wire into FormConfig}
        {--force : Overwrite an existing form class}';

    protected $description = 'Create a new Eidos form class';

    public function __construct(
        private readonly Filesystem $files,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $rawName = $this->argument('name');
        if (! is_string($rawName) || trim($rawName) === '') {
            $this->error('A valid form name is required.');

            return self::FAILURE;
        }

        $normalized = trim(str_replace('\\', '/', $rawName), '/');
        $segments = array_values(array_filter(explode('/', $normalized), static fn (string $s): bool => $s !== ''));
        if ($segments === []) {
            $this->error('A valid form name is required.');

            return self::FAILURE;
        }

        $className = Str::studly(array_pop($segments));
        $subNamespace = $segments !== [] ? '\\'.implode('\\', array_map([Str::class, 'studly'], $segments)) : '';
        $subPath = $segments !== [] ? implode('/', array_map([Str::class, 'studly'], $segments)).'/' : '';

        $rootNamespace = rtrim($this->laravel->getNamespace(), '\\');
        $namespace = "{$rootNamespace}\\Forms{$subNamespace}";
        $targetPath = $this->laravel->path("Forms/{$subPath}{$className}.php");

        if ($this->files->exists($targetPath) && ! (bool) $this->option('force')) {
            $this->error("Form [{$namespace}\\{$className}] already exists.");

            return self::FAILURE;
        }

        $stubName = $this->resolveStubName();
        $stub = $this->readStub($stubName);

        $content = str_replace(
            ['{{ namespace }}', '{{ class }}', '{{ formId }}'],
            [$namespace, $className, Str::kebab($className)],
            $stub,
        );

        $dto = $this->option('dto');
        if (is_string($dto) && trim($dto) !== '') {
            $dtoClass = '\\'.ltrim(trim($dto), '\\');
            $content = str_replace(
                "->endpoint('/".Str::kebab($className)."');",
                "->endpoint('/".Str::kebab($className)."')\n            ->dto({$dtoClass}::class);",
                $content,
            );
        }

        $model = $this->option('model');
        if (is_string($model) && trim($model) !== '') {
            $modelClass = '\\'.ltrim(trim($model), '\\');
            $content = str_replace(
                "public function configure(FormConfig \$config): void\n    {",
                "public function configure(FormConfig \$config): void\n    {\n        // Bound model: {$modelClass}",
                $content,
            );
        }

        $this->files->ensureDirectoryExists(dirname($targetPath));
        $this->files->put($targetPath, $content);

        $this->info("Form [{$targetPath}] created successfully.");

        return self::SUCCESS;
    }

    private function resolveStubName(): string
    {
        if ((bool) $this->option('steps')) {
            return 'form-steps.stub';
        }

        if ((bool) $this->option('modal')) {
            return 'form-modal.stub';
        }

        return 'form.stub';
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
