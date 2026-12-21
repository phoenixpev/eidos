<?php

declare(strict_types=1);

use Eidos\Forms\Export\JsonSchemaExporter;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

final class ExportWiringSensitiveForm extends AbstractForm
{
    public function id(): string
    {
        return 'export-wiring-sensitive';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/api/export-wiring-sensitive', 'POST')
            ->optimisticLock();
    }

    public function schema(): array
    {
        $isAdmin = static fn (array $context): bool => isset($context['user'])
            && method_exists($context['user'], 'isAdmin')
            && $context['user']->isAdmin();

        return [
            TextInput::make('email')->label('Email')->email()->required(),
            TextInput::make('admin_note')->label('Admin Note')->canSee($isAdmin),
            PasswordInput::make('password')->label('Password')->minLength(12)->required()->default('secret-default'),
            TextInput::make('api_secret')->label('API Secret')->sensitive()->default('token-default')->required(),
            TextInput::make('ssn')->label('SSN')->encrypted()->default('000-00-0000'),
            TextInput::make('pin')->label('PIN')->redacted()->default('1234'),
            TextInput::make('_token')->label('Spoofed Internal Token'),
            TextInput::make('_action')->label('Spoofed Internal Action'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class ExportWiringNoEndpointForm extends AbstractForm
{
    public function id(): string
    {
        return 'export-wiring-no-endpoint';
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

it('exposes public INTERNAL_KEYS and binds JsonSchemaExporter as a singleton', function (): void {
    expect(AbstractForm::INTERNAL_KEYS)->toBe([
        'contextToken',
        '_contextToken',
        '_action',
        '_method',
        '_token',
    ]);
    expect(AbstractForm::INTERNAL_KEYS)->toBe(JsonSchemaExporter::DEFAULT_INTERNAL_KEYS);

    $first = $this->app->make(JsonSchemaExporter::class);
    $second = $this->app->make(JsonSchemaExporter::class);

    expect($first)->toBeInstanceOf(JsonSchemaExporter::class);
    expect($first)->toBe($second);
});

it('delegates AbstractForm::toJsonSchema(), toOpenApiSchema(), and toOpenApiDocument() with OQ #1 defaults and request scoping', function (): void {
    $form = ExportWiringSensitiveForm::make();

    $jsonSchema = $form->toJsonSchema();
    expect($jsonSchema['$schema'])->toBe(JsonSchemaExporter::JSON_SCHEMA_DRAFT);
    expect($jsonSchema['$id'])->toBe('urn:eidos:forms:export-wiring-sensitive:v1');
    expect($jsonSchema['type'])->toBe('object');
    expect($jsonSchema['additionalProperties'])->toBeFalse();
    expect($jsonSchema['properties'])->toHaveKey('email');
    expect($jsonSchema['properties'])->not->toHaveKeys([
        'password',
        'api_secret',
        'ssn',
        'pin',
        '_token',
        '_action',
    ]);

    $jsonSchemaWithSensitive = $form->toJsonSchema(includeSensitive: true);
    foreach (['password', 'api_secret', 'ssn', 'pin'] as $sensitiveKey) {
        expect($jsonSchemaWithSensitive['properties'])->toHaveKey($sensitiveKey);
        expect($jsonSchemaWithSensitive['properties'][$sensitiveKey]['writeOnly'])->toBeTrue();
        expect($jsonSchemaWithSensitive['properties'][$sensitiveKey])->not->toHaveKey('default');
        expect($jsonSchemaWithSensitive['properties'][$sensitiveKey])->not->toHaveKey('examples');
    }

    $admin = new TestUser(['role' => 'admin']);
    $guest = new TestUser(['role' => 'member']);

    $adminRequest = Request::create('/api/export-wiring-sensitive', 'GET');
    $adminRequest->setUserResolver(static fn (): TestUser => $admin);
    $guestRequest = Request::create('/api/export-wiring-sensitive', 'GET');
    $guestRequest->setUserResolver(static fn (): TestUser => $guest);

    expect($form->toJsonSchema(request: $adminRequest)['properties'])->toHaveKey('admin_note');
    expect($form->toJsonSchema(request: $guestRequest)['properties'])->not->toHaveKey('admin_note');

    $openApiSchema = $form->toOpenApiSchema();
    expect($openApiSchema)->not->toHaveKey('$schema');
    expect($openApiSchema['properties'])->toHaveKeys(['email', 'password', 'api_secret', 'ssn', 'pin']);
    expect($openApiSchema['properties'])->not->toHaveKeys(['_token', '_action']);
    expect($openApiSchema['properties']['password']['writeOnly'])->toBeTrue();
    expect($openApiSchema['properties']['password'])->not->toHaveKey('default');

    $openApiSchemaExcluded = $form->toOpenApiSchema(includeSensitive: false);
    expect($openApiSchemaExcluded['properties'])->not->toHaveKeys(['password', 'api_secret', 'ssn', 'pin']);

    $document = $form->toOpenApiDocument(
        request: $guestRequest,
        title: 'Custom Export API',
        apiVersion: '2.4.0',
    );
    expect($document['openapi'])->toBe(JsonSchemaExporter::OPENAPI_VERSION);
    expect($document['jsonSchemaDialect'])->toBe(JsonSchemaExporter::JSON_SCHEMA_DRAFT);
    expect($document['info'])->toBe([
        'title' => 'Custom Export API',
        'version' => '2.4.0',
    ]);
    expect($document['paths'])->toHaveKey('/api/export-wiring-sensitive');
    expect($document['paths']['/api/export-wiring-sensitive']['post']['operationId'])->toBe('submitExportWiringSensitive');
    expect($document['paths']['/api/export-wiring-sensitive']['post']['responses'])->toHaveKeys(['200', '403', '422', '409']);
    expect($document['components']['schemas'])->toHaveKeys([
        'ExportWiringSensitivePayload',
        'ValidationError',
        'ApiError',
    ]);
    expect($document['components']['schemas']['ExportWiringSensitivePayload']['properties'])->toHaveKey('password');
    expect($document['components']['schemas']['ExportWiringSensitivePayload']['properties'])->not->toHaveKey('admin_note');
    expect($document['components']['schemas']['ExportWiringSensitivePayload']['properties']['password']['writeOnly'])->toBeTrue();
    expect($document['components']['schemas']['ExportWiringSensitivePayload']['properties']['password'])->not->toHaveKey('default');

    $excludedDocument = $form->toOpenApiDocument(includeSensitive: false);
    expect($excludedDocument['info'])->toBe([
        'title' => 'Eidos Forms API',
        'version' => '1.0.0',
    ]);
    expect($excludedDocument['components']['schemas']['ExportWiringSensitivePayload']['properties'])->not->toHaveKeys([
        'password',
        'api_secret',
        'ssn',
        'pin',
    ]);
});

it('runs service-provider-registered form-builder:export-schema command across all flags and error paths', function (): void {
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(ExportWiringSensitiveForm::class, 'export-wiring-sensitive');
    $registry->register(ExportWiringNoEndpointForm::class, 'export-wiring-no-endpoint');

    $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'eidos-export-cmd-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($tempDir);

    try {
        // Single form by registered key to stdout (pretty-printed, json-schema omits sensitive by default).
        $exitCode = Artisan::call('form-builder:export-schema', [
            'form' => 'export-wiring-sensitive',
        ]);
        $prettyOutput = trim(Artisan::output());
        expect($exitCode)->toBe(0);
        expect($prettyOutput)->toContain("\n    ");
        $single = json_decode($prettyOutput, true, 512, JSON_THROW_ON_ERROR);
        expect($single['$schema'])->toBe(JsonSchemaExporter::JSON_SCHEMA_DRAFT);
        expect($single['properties'])->toHaveKey('email');
        expect($single['properties'])->not->toHaveKeys(['password', 'api_secret', 'ssn', 'pin']);

        // Single form by FQCN with --compact emits single-line JSON.
        $exitCode = Artisan::call('form-builder:export-schema', [
            'form' => ExportWiringSensitiveForm::class,
            '--compact' => true,
        ]);
        $compactOutput = trim(Artisan::output());
        expect($exitCode)->toBe(0);
        expect($compactOutput)->not->toContain("\n");
        $compact = json_decode($compactOutput, true, 512, JSON_THROW_ON_ERROR);
        expect($compact['$id'])->toBe('urn:eidos:forms:export-wiring-sensitive:v1');

        // --include-sensitive overrides json-schema default and strips defaults.
        $exitCode = Artisan::call('form-builder:export-schema', [
            'form' => 'export-wiring-sensitive',
            '--include-sensitive' => true,
        ]);
        expect($exitCode)->toBe(0);
        $included = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        expect($included['properties']['password']['writeOnly'])->toBeTrue();
        expect($included['properties']['password'])->not->toHaveKey('default');

        // --format=openapi defaults to includeSensitive: true.
        $exitCode = Artisan::call('form-builder:export-schema', [
            'form' => 'export-wiring-sensitive',
            '--format' => 'openapi',
        ]);
        expect($exitCode)->toBe(0);
        $openApiStdout = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        expect($openApiStdout['openapi'])->toBe('3.1.0');
        expect($openApiStdout['components']['schemas']['ExportWiringSensitivePayload']['properties']['api_secret']['writeOnly'])->toBeTrue();
        expect($openApiStdout['components']['schemas']['ExportWiringSensitivePayload']['properties']['api_secret'])->not->toHaveKey('default');

        // --format=openapi --exclude-sensitive omits sensitive fields.
        $exitCode = Artisan::call('form-builder:export-schema', [
            'form' => 'export-wiring-sensitive',
            '--format' => 'openapi',
            '--exclude-sensitive' => true,
        ]);
        expect($exitCode)->toBe(0);
        $openApiExcluded = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        expect($openApiExcluded['components']['schemas']['ExportWiringSensitivePayload']['properties'])->not->toHaveKeys([
            'password',
            'api_secret',
            'ssn',
            'pin',
        ]);

        // --output writes single json-schema file with --compact.
        $singleFile = $tempDir.DIRECTORY_SEPARATOR.'single.json';
        $this->artisan('form-builder:export-schema', [
            'form' => 'export-wiring-sensitive',
            '--output' => $singleFile,
            '--compact' => true,
        ])->assertExitCode(0);
        $singleContent = trim(File::get($singleFile));
        expect($singleContent)->not->toContain("\n");
        expect(json_decode($singleContent, true, 512, JSON_THROW_ON_ERROR)['properties'])->not->toHaveKey('password');

        // --all --format=json-schema to stdout returns keyed bundle.
        $exitCode = Artisan::call('form-builder:export-schema', [
            '--all' => true,
            '--format' => 'json-schema',
        ]);
        expect($exitCode)->toBe(0);
        $bundle = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        expect($bundle)->toHaveKeys(['export-wiring-sensitive', 'export-wiring-no-endpoint']);

        // --all --format=json-schema --output=<dir> writes one file per form.
        $outDir = $tempDir.DIRECTORY_SEPARATOR.'schemas';
        $this->artisan('form-builder:export-schema', [
            '--all' => true,
            '--format' => 'json-schema',
            '--output' => $outDir,
        ])->assertExitCode(0);
        expect(File::exists($outDir.DIRECTORY_SEPARATOR.'export-wiring-sensitive.json'))->toBeTrue();
        expect(File::exists($outDir.DIRECTORY_SEPARATOR.'export-wiring-no-endpoint.json'))->toBeTrue();

        // --all --format=openapi --output=<file> warns on empty endpoint URL and omits it from paths.
        $openApiFile = $tempDir.DIRECTORY_SEPARATOR.'openapi.json';
        $this->artisan('form-builder:export-schema', [
            '--all' => true,
            '--format' => 'openapi',
            '--output' => $openApiFile,
        ])->expectsOutputToContain('empty endpoint URL')->assertExitCode(0);
        $doc = json_decode(File::get($openApiFile), true, 512, JSON_THROW_ON_ERROR);
        expect($doc['paths'])->toHaveKey('/api/export-wiring-sensitive');
        expect($doc['paths'])->not->toHaveKey('/export-wiring-no-endpoint');
        expect($doc['components']['schemas'])->toHaveKeys([
            'ExportWiringSensitivePayload',
            'ExportWiringNoEndpointPayload',
        ]);

        // Error paths return exit code 1.
        $this->artisan('form-builder:export-schema', [
            'form' => 'export-wiring-sensitive',
            '--include-sensitive' => true,
            '--exclude-sensitive' => true,
        ])->expectsOutputToContain('mutually exclusive')->assertExitCode(1);

        $this->artisan('form-builder:export-schema')->assertExitCode(1);

        $this->artisan('form-builder:export-schema', [
            'form' => 'export-wiring-sensitive',
            '--all' => true,
        ])->assertExitCode(1);

        $this->artisan('form-builder:export-schema', [
            'form' => 'unknown-form-key',
        ])->assertExitCode(1);

        $this->artisan('form-builder:export-schema', [
            'form' => 'export-wiring-sensitive',
            '--format' => 'yaml',
        ])->assertExitCode(1);

        $this->artisan('form-builder:export-schema', [
            '--all' => true,
            '--format' => 'json-schema',
            '--output' => $singleFile,
        ])->assertExitCode(1);
    } finally {
        File::deleteDirectory($tempDir);
    }
});

final class ExportAlphaNoCollisionForm extends AbstractForm
{
    public function id(): string
    {
        return 'alpha-form';
    }

    public function schema(): array
    {
        return [TextInput::make('title')];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class ExportDotCollisionForm extends AbstractForm
{
    public function id(): string
    {
        return 'order.form';
    }

    public function schema(): array
    {
        return [TextInput::make('title')];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class ExportDashCollisionForm extends AbstractForm
{
    public function id(): string
    {
        return 'order-form';
    }

    public function schema(): array
    {
        return [TextInput::make('title')];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class ExportUpperCaseCollisionForm extends AbstractForm
{
    public function id(): string
    {
        return 'Order-Form';
    }

    public function schema(): array
    {
        return [TextInput::make('title')];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

it('fails before writing any files on --all json-schema filename collisions and rejects duplicate stdout bundle IDs', function (): void {
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(ExportAlphaNoCollisionForm::class, 'alpha-key');
    $registry->register(ExportDotCollisionForm::class, 'order-dot-key');
    $registry->register(ExportDashCollisionForm::class, 'order-dash-key');

    $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'eidos-export-collision-'.bin2hex(random_bytes(6));

    try {
        $outDir = $tempDir.DIRECTORY_SEPARATOR.'schemas';
        $this->artisan('form-builder:export-schema', [
            '--all' => true,
            '--format' => 'json-schema',
            '--output' => $outDir,
        ])
            ->expectsOutputToContain('order.form')
            ->expectsOutputToContain('order-form')
            ->assertExitCode(1);

        expect(File::exists($outDir))->toBeFalse();
        expect(File::exists($outDir.DIRECTORY_SEPARATOR.'alpha-form.json'))->toBeFalse();

        $registry->register(ExportUpperCaseCollisionForm::class, 'order-upper-key');
        $this->artisan('form-builder:export-schema', [
            '--all' => true,
            '--format' => 'json-schema',
        ])
            ->expectsOutputToContain('order-form')
            ->expectsOutputToContain('Order-Form')
            ->assertExitCode(1);
    } finally {
        File::deleteDirectory($tempDir);
    }
});
