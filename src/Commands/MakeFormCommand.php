<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Ai\AiCapability;
use Eidos\Forms\Ai\AiManager;
use Eidos\Forms\Ai\FormBlueprintGenerator;
use Eidos\Forms\Ai\FormBlueprintValidator;
use Eidos\Forms\Ai\ScaffoldRequest;
use Eidos\Forms\Contracts\AiDriverContract;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use JsonException;
use Throwable;

final class MakeFormCommand extends Command
{
    /** @var list<string> */
    private const array ALLOWED_BLUEPRINT_COMPONENTS = [
        'text',
        'textarea',
        'password',
        'number',
        'currency',
        'select',
        'multi-select',
        'combobox',
        'radio-group',
        'checkbox',
        'checkbox-group',
        'toggle',
        'segmented-control',
        'tag-input',
        'date',
        'time',
        'datetime',
        'date-range',
        'file',
        'image',
        'hidden',
    ];

    protected $signature = 'make:form
        {name : The name of the form class}
        {--steps : Generate a multi-step wizard form}
        {--modal : Generate a modal form}
        {--model= : Optional Eloquent model class to reference}
        {--dto= : Optional DTO class to wire into FormConfig}
        {--prompt= : Natural-language prompt to scaffold a validated form blueprint via AI}
        {--from-blueprint= : Path to a JSON blueprint file to validate and generate}
        {--blueprint-out= : Optional path to write the validated JSON blueprint}
        {--accept-ai-output : Skip interactive confirmation when writing AI-scaffolded output}
        {--allow-regex : Allow regex validation rules inside a scaffolded or imported blueprint}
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

        $prompt = $this->normalizedStringOption('prompt');
        $fromBlueprint = $this->normalizedStringOption('from-blueprint');

        if ($prompt !== null && $fromBlueprint !== null) {
            $this->error('Options --prompt and --from-blueprint are mutually exclusive.');

            return self::INVALID;
        }

        if ($this->files->exists($targetPath) && ! (bool) $this->option('force')) {
            $this->error("Form [{$namespace}\\{$className}] already exists.");

            return self::FAILURE;
        }

        if ($prompt !== null || $fromBlueprint !== null) {
            return $this->generateFromBlueprint(
                className: $className,
                namespace: $namespace,
                targetPath: $targetPath,
                prompt: $prompt,
                fromBlueprint: $fromBlueprint,
            );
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

    private function generateFromBlueprint(
        string $className,
        string $namespace,
        string $targetPath,
        ?string $prompt,
        ?string $fromBlueprint,
    ): int {
        $rawBlueprint = $prompt !== null
            ? $this->scaffoldBlueprintFromPrompt($prompt)
            : $this->loadBlueprintFromFile((string) $fromBlueprint);

        if ($rawBlueprint === null) {
            return self::FAILURE;
        }

        $validator = $this->laravel->bound(FormBlueprintValidator::class)
            ? $this->laravel->make(FormBlueprintValidator::class)
            : new FormBlueprintValidator;
        if (! $validator instanceof FormBlueprintValidator) {
            $validator = new FormBlueprintValidator;
        }

        $generator = $this->laravel->bound(FormBlueprintGenerator::class)
            ? $this->laravel->make(FormBlueprintGenerator::class)
            : new FormBlueprintGenerator;
        if (! $generator instanceof FormBlueprintGenerator) {
            $generator = new FormBlueprintGenerator;
        }

        $overrideFormName = preg_match(FormBlueprintValidator::FORM_NAME_PATTERN, $className) === 1
            ? $className
            : null;
        $validation = $validator->validate(
            blueprint: $rawBlueprint,
            allowedComponents: self::ALLOWED_BLUEPRINT_COMPONENTS,
            allowedRules: FormBlueprintValidator::DEFAULT_ALLOWED_RULES,
            allowRegex: (bool) $this->option('allow-regex'),
            overrideFormName: $overrideFormName,
        );

        if (! $validation['valid'] || $validation['blueprint'] === null) {
            foreach ($validation['errors'] as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $validatedBlueprint = $validation['blueprint'];
        $blueprintOut = $this->normalizedStringOption('blueprint-out');

        if ($blueprintOut !== null) {
            $encoded = json_encode(
                $validatedBlueprint,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
            $this->files->ensureDirectoryExists(dirname($blueprintOut));
            $this->files->put($blueprintOut, $encoded."\n");
            $this->info("Blueprint [{$blueprintOut}] written successfully.");
        }

        if ($prompt !== null && ! (bool) $this->option('accept-ai-output')) {
            if (! $this->confirm("Write AI-generated form class to [{$targetPath}]?", false)) {
                $this->info('Aborted; form class was not written.');

                return self::SUCCESS;
            }
        }

        $content = $generator->generate($validatedBlueprint, $namespace);
        $this->files->ensureDirectoryExists(dirname($targetPath));
        $this->files->put($targetPath, $content);

        $this->info("Form [{$targetPath}] created successfully.");

        return self::SUCCESS;
    }

    /**
     * @return array<mixed, mixed>|null
     */
    private function scaffoldBlueprintFromPrompt(string $prompt): ?array
    {
        $aiManager = $this->laravel->bound(AiManager::class)
            ? $this->laravel->make(AiManager::class)
            : new AiManager($this->laravel);
        if (! $aiManager instanceof AiManager) {
            $aiManager = new AiManager($this->laravel);
        }

        if (! $aiManager->isConfigured()) {
            $this->error('No AI driver is configured. Configure form-builder.ai.driver before using --prompt.');

            return null;
        }

        $driverName = $aiManager->getDefaultDriver();
        $driver = $aiManager->driver($driverName);
        if (! $driver instanceof AiDriverContract || ! in_array(AiCapability::Scaffold->value, $driver->capabilities(), true)) {
            $this->error("AI driver [{$driverName}] does not support form scaffolding.");

            return null;
        }

        $config = $this->laravel->bound('config') ? $this->laravel->make('config') : null;
        $rawTimeout = $config instanceof ConfigRepository
            ? $config->get('form-builder.ai.timeout_seconds', 20)
            : 20;
        $timeoutSeconds = is_int($rawTimeout) && $rawTimeout > 0
            ? $rawTimeout
            : (is_numeric($rawTimeout) && (int) $rawTimeout > 0 ? (int) $rawTimeout : 20);

        $request = new ScaffoldRequest(
            prompt: $prompt,
            allowedComponents: self::ALLOWED_BLUEPRINT_COMPONENTS,
            allowedRules: FormBlueprintValidator::DEFAULT_ALLOWED_RULES,
            timeoutSeconds: $timeoutSeconds,
        );

        try {
            $result = $driver->scaffold($request->toArray());
        } catch (Throwable $exception) {
            $this->error("AI scaffolding failed: {$exception->getMessage()}");

            return null;
        }

        return $result['blueprint'];
    }

    /**
     * @return array<mixed, mixed>|null
     */
    private function loadBlueprintFromFile(string $path): ?array
    {
        if (! $this->files->exists($path)) {
            $this->error("Blueprint file [{$path}] does not exist.");

            return null;
        }

        try {
            $decoded = json_decode($this->files->get($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $this->error("Blueprint file [{$path}] contains invalid JSON: {$exception->getMessage()}");

            return null;
        }

        if (! is_array($decoded)) {
            $this->error("Blueprint file [{$path}] must contain a JSON object.");

            return null;
        }

        return $decoded;
    }

    private function normalizedStringOption(string $name): ?string
    {
        $raw = $this->option($name);
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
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
