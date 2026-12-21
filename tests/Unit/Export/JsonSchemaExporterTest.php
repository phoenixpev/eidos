<?php

declare(strict_types=1);

use Eidos\Forms\Commands\ExportSchemaCommand;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Export\JsonSchemaExporter;
use Eidos\Forms\Fields\Checkbox;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\Combobox;
use Eidos\Forms\Fields\CurrencyInput;
use Eidos\Forms\Fields\DatePicker;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\DateTimePicker;
use Eidos\Forms\Fields\Display\Alert;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\HiddenInput;
use Eidos\Forms\Fields\ImageUpload;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\RadioGroup;
use Eidos\Forms\Fields\SegmentedControl;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TagInput;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Fields\TimePicker;
use Eidos\Forms\Fields\Toggle;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Layouts\TableRepeater;
use Eidos\Forms\Tests\Fixtures\Enums\ProjectStatus;
use Eidos\Forms\Tests\Fixtures\Forms\KitchenSinkForm;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;

final class ThrowingOptionProvider implements OptionProviderContract
{
    public function search(OptionQuery $query): OptionCollection
    {
        throw new RuntimeException('OptionProviderContract::search() must never be called during schema export.');
    }

    public function resolveSelected(array $values, OptionContext $context): array
    {
        throw new RuntimeException('OptionProviderContract::resolveSelected() must never be called during schema export.');
    }

    public function validateValues(array $values, OptionContext $context): bool
    {
        return true;
    }
}

final class ExportContractFixtureForm extends AbstractForm
{
    public function id(): string
    {
        return 'export-contract';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/api/export-contract', 'POST')->optimisticLock(true);
    }

    public function schema(): array
    {
        return [
            Alert::make('banner')->title('Ignored Display Element'),
            HiddenInput::make('_token')->default('csrf'),
            HiddenInput::make('contextToken')->default('ctx'),
            HiddenInput::make('_contextToken')->default('ctx2'),
            HiddenInput::make('_action')->default('submit'),
            HiddenInput::make('_method')->default('POST'),
            TextInput::make('email')->label('Email')->hint('Work email')->email()->required(),
            TextInput::make('website')->url(),
            TextInput::make('code')->pattern('^[A-Z]{2}-[0-9]{3}$')->minLength(6)->maxLength(6),
            TextInput::make('unsafe_regex')->pattern('/(?<=foo)bar/'),
            TextInput::make('custom_rule')->rules(['string', static fn (string $a, mixed $v, Closure $fail): null => null]),
            PasswordInput::make('password')->required()->minLength(12)->default('never-export'),
            TextInput::make('api_secret')->encrypted()->required()->default('secret-default'),
            TextInput::make('ssn')->redacted()->default('000-00-0000'),
            TextInput::make('pin')->sensitive()->default('1234'),
            TextInput::make('readonly_code')->canEdit(false)->required(),
            TextInput::make('conditional_visible')->required()->visibleWhen(Condition::equals('email', 'a@b.com')),
            TextInput::make('conditional_required')->requiredWhen(Condition::equals('email', 'a@b.com')),
            TextInput::make('conditional_closure')->required()->visibleWhen(static fn (array $state): bool => true),
            Textarea::make('notes')->minLength(10)->maxLength(500),
            NumberInput::make('qty')->integer()->min(1)->max(99)->step(1)->required(),
            CurrencyInput::make('price')->currency('EUR')->precision(3)->max(10000),
            HiddenInput::make('tracking')->default('trk'),
            Select::make('status')->options(ProjectStatus::class)->default(ProjectStatus::Draft),
            Select::make('priority')->options([1 => 'Low', 2 => 'High'])->required(),
            Select::make('mixed_key')->options(['a' => 'Alpha', 2 => 'Two']),
            Select::make('remote_select')->remoteOptions(ThrowingOptionProvider::class),
            RadioGroup::make('radio')->options(['x' => 'X', 'y' => 'Y']),
            SegmentedControl::make('segment')->options(['day' => 'Day', 'week' => 'Week']),
            Combobox::make('combo_single')->options(['a' => 'A', 'b' => 'B']),
            Combobox::make('combo_custom')->options(['a' => 'A', 'b' => 'B'])->allowCustom(),
            Combobox::make('combo_multi')->options(['a' => 'A', 'b' => 'B'])->multiple(),
            MultiSelect::make('multi')->options(['a' => 'A', 'b' => 'B'])->minItems(1)->maxItems(2),
            CheckboxGroup::make('checks')->options([1 => 'One', 2 => 'Two'])->minItems(1),
            TagInput::make('tags')->minTags(1)->maxTags(5),
            Checkbox::make('agree')->default(false),
            Checkbox::make('consent')->checkedValue('yes')->uncheckedValue('no'),
            Toggle::make('enabled'),
            DatePicker::make('start_date')->minDate('2026-01-01')->maxDate('2026-12-31'),
            DatePicker::make('custom_date')->format('d/m/Y'),
            TimePicker::make('alarm')->format('H:i'),
            TimePicker::make('precise_time')->format('H:i:s')->required(),
            DateTimePicker::make('published_at'),
            DateRangePicker::make('stay')->mapTo('check_in', 'check_out'),
            FileUpload::make('attachment'),
            FileUpload::make('direct_upload')->uploadMode('direct')->required(),
            ImageUpload::make('gallery')->multiple()->maxFiles(4),
            Section::make('Hidden Section')->canSee(false)->schema([
                TextInput::make('secret_admin_field')->required(),
            ]),
            Group::make('secret_only_group')->prefix('secrets')->schema([
                PasswordInput::make('vault_key'),
            ]),
            Group::make('billing_group')->prefix('billing')->schema([
                TextInput::make('country')->required(),
                TextInput::make('postal_code'),
            ]),
            Group::make('conditional_group')->prefix('company')->visibleWhen(Condition::equals('status', 'active'))->schema([
                TextInput::make('vat_number')->required(),
            ]),
            TableRepeater::make('line_items')
                ->minItems(1)
                ->maxItems(10)
                ->schema([
                    TextInput::make('sku')->required(),
                    NumberInput::make('count')->integer()->min(1)->required(),
                ])
                ->pivotSchema([
                    TextInput::make('role')->required(),
                    TextInput::make('pivot_note'),
                ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class NoEndpointExportForm extends AbstractForm
{
    public function id(): string
    {
        return 'no-endpoint';
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

it('exports all 21 Phase 1 fields, Draft 2020-12 union nullability, enums, groups, repeaters, pivotSchema, uploads, and omits hidden/internal/sensitive nodes', function (): void {
    $exporter = new JsonSchemaExporter;
    $schema = $exporter->exportJsonSchema(ExportContractFixtureForm::make());

    expect($schema['$schema'])->toBe('https://json-schema.org/draft/2020-12/schema');
    expect($schema['$id'])->toBe('urn:eidos:forms:export-contract:v1');
    expect($schema['title'])->toBe('ExportContractFixtureForm');
    expect($schema['type'])->toBe('object');
    expect($schema['additionalProperties'])->toBeFalse();

    $props = $schema['properties'];

    // Display elements, internal keys, canSee(false), and sensitive fields (default false) are omitted.
    foreach ([
        'banner', '_token', 'contextToken', '_contextToken', '_action', '_method',
        'password', 'api_secret', 'ssn', 'pin', 'secret_admin_field', 'secrets',
    ] as $omitted) {
        expect($props)->not->toHaveKey($omitted);
    }

    // Required list excludes optional, readOnly (canEdit false), conditional visibleWhen/requiredWhen, and omitted fields.
    expect($schema['required'])->toBe(['email', 'qty', 'priority', 'precise_time', 'direct_upload', 'billing', 'line_items']);

    // String formats, regex, and custom rules
    expect($props['email']['type'])->toBe('string');
    expect($props['email']['format'])->toBe('email');
    expect($props['email']['title'])->toBe('Email');
    expect($props['email']['description'])->toBe('Work email');
    expect($props['website']['type'])->toBe(['string', 'null']);
    expect($props['website']['format'])->toBe('uri');
    expect($props['code']['pattern'])->toBe('^[A-Z]{2}-[0-9]{3}$');
    expect($props['code']['minLength'])->toBe(6);
    expect($props['code']['maxLength'])->toBe(6);
    expect($props['unsafe_regex'])->not->toHaveKey('pattern');
    expect($props['unsafe_regex']['x-custom-rules'])->toBeTrue();
    expect($props['custom_rule']['x-custom-rules'])->toBeTrue();
    expect($props['readonly_code']['readOnly'])->toBeTrue();
    expect($props['conditional_visible']['type'])->toBe('string');
    expect($props['conditional_required']['type'])->toBe(['string', 'null']);
    expect($props['notes']['minLength'])->toBe(10);
    expect($props['notes']['maxLength'])->toBe(500);

    // Numbers & currency
    expect($props['qty']['type'])->toBe('integer');
    expect($props['qty']['minimum'])->toBe(1);
    expect($props['qty']['maximum'])->toBe(99);
    expect($props['qty']['multipleOf'])->toBe(1);
    expect($props['price']['type'])->toBe(['number', 'null']);
    expect($props['price']['minimum'])->toBe(0);
    expect($props['price']['maximum'])->toBe(10000);
    expect($props['price']['x-currency'])->toBe('EUR');
    expect($props['price']['x-precision'])->toBe(3);
    expect($props['tracking']['type'])->toBe(['string', 'null']);

    // Options, enums, mixed types, remote (never calls search), combobox, multiselect, tag input
    expect($props['status']['type'])->toBe(['string', 'null']);
    expect($props['status']['enum'])->toBe(['draft', 'active', 'archived', null]);
    expect($props['status']['default'])->toBe('draft');
    expect($props['priority']['type'])->toBe('integer');
    expect($props['priority']['enum'])->toBe([1, 2]);
    expect($props['mixed_key']['type'])->toBe(['string', 'integer', 'null']);
    expect($props['remote_select']['type'])->toBe(['string', 'integer', 'null']);
    expect($props['remote_select']['x-remote-options'])->toBeTrue();
    expect($props['radio']['enum'])->toBe(['x', 'y', null]);
    expect($props['segment']['enum'])->toBe(['day', 'week', null]);
    expect($props['combo_single']['enum'])->toBe(['a', 'b', null]);
    expect($props['combo_custom'])->not->toHaveKey('enum');
    expect($props['combo_multi']['type'])->toBe(['array', 'null']);
    expect($props['combo_multi']['items']['enum'])->toBe(['a', 'b']);
    expect($props['multi']['uniqueItems'])->toBeTrue();
    expect($props['multi']['minItems'])->toBe(1);
    expect($props['multi']['maxItems'])->toBe(2);
    expect($props['checks']['items'])->toBe(['type' => 'integer', 'enum' => [1, 2]]);
    expect($props['tags']['items'])->toBe(['type' => 'string']);
    expect($props['tags']['minItems'])->toBe(1);
    expect($props['tags']['maxItems'])->toBe(5);

    // Checkbox & Toggle
    expect($props['agree']['type'])->toBe('boolean');
    expect($props['agree']['default'])->toBeFalse();
    expect($props['consent']['enum'])->toBe(['yes', 'no']);
    expect($props['enabled']['type'])->toBe('boolean');

    // Dates & times
    expect($props['start_date']['format'])->toBe('date');
    expect($props['start_date']['x-min-date'])->toBe('2026-01-01');
    expect($props['start_date']['x-max-date'])->toBe('2026-12-31');
    expect($props['start_date'])->not->toHaveKey('x-custom-rules');
    expect($props['custom_date'])->not->toHaveKey('format');
    expect($props['alarm']['pattern'])->toBe('^\d{2}:\d{2}$');
    expect($props['precise_time']['format'])->toBe('time');
    expect($props['published_at']['format'])->toBe('date-time');
    expect($props['stay']['type'])->toBe(['object', 'null']);
    expect($props['stay']['required'])->toBe(['start', 'end']);
    expect($props['stay']['x-mapped-keys'])->toBe(['start' => 'check_in', 'end' => 'check_out']);

    // Uploads
    expect($props['attachment']['oneOf'])->toHaveCount(3);
    expect($props['attachment']['oneOf'][0]['pattern'])->toBe('^tmp_[0-9a-fA-F-]{36}$');
    expect($props['attachment']['oneOf'][2])->toBe(['type' => 'null']);
    expect($props['direct_upload'])->toBe(['type' => 'string', 'contentEncoding' => 'binary', 'title' => 'Direct Upload']);
    expect($props['gallery']['type'])->toBe(['array', 'null']);
    expect($props['gallery']['maxItems'])->toBe(4);
    expect($props['gallery']['items']['oneOf'])->toHaveCount(2);

    // Prefixed groups & conditional groups
    expect($props['billing']['type'])->toBe('object');
    expect($props['billing']['required'])->toBe(['country']);
    expect($props['billing']['properties']['country']['type'])->toBe('string');
    expect($props['billing']['properties']['postal_code']['type'])->toBe(['string', 'null']);
    expect($props['company']['type'])->toBe('object');
    expect($props['company'])->not->toHaveKey('required');
    expect($schema['required'])->not->toContain('company');

    // TableRepeater including pivotSchema
    expect($props['line_items']['type'])->toBe('array');
    expect($props['line_items']['minItems'])->toBe(1);
    expect($props['line_items']['maxItems'])->toBe(10);
    expect($props['line_items']['items']['required'])->toBe(['sku', 'count', 'role']);
    expect($props['line_items']['items']['properties'])->toHaveKeys(['sku', 'count', 'role', 'pivot_note']);
});

it('exports sensitive fields as writeOnly with defaults stripped by default in OpenAPI 3.1 (OQ #1) and builds valid documents', function (): void {
    $exporter = new JsonSchemaExporter;

    $openApiSchema = $exporter->exportOpenApiSchema(ExportContractFixtureForm::make());
    expect($openApiSchema)->not->toHaveKey('$schema');
    expect($openApiSchema['properties'])->toHaveKeys(['password', 'api_secret', 'ssn', 'pin', 'secrets']);
    expect($openApiSchema['required'])->toContain('password', 'api_secret');

    foreach (['password', 'api_secret', 'ssn', 'pin'] as $sensitiveKey) {
        expect($openApiSchema['properties'][$sensitiveKey]['writeOnly'])->toBeTrue();
        expect($openApiSchema['properties'][$sensitiveKey])->not->toHaveKey('default');
        expect($openApiSchema['properties'][$sensitiveKey])->not->toHaveKey('examples');
    }

    expect($openApiSchema['properties']['password']['format'])->toBe('password');
    expect($openApiSchema['properties']['password']['minLength'])->toBe(12);
    expect($openApiSchema['properties']['secrets']['properties']['vault_key']['writeOnly'])->toBeTrue();

    $excluded = $exporter->exportOpenApiSchema(ExportContractFixtureForm::make(), includeSensitive: false);
    expect($excluded['properties'])->not->toHaveKey('password');

    $doc = $exporter->exportOpenApiDocument([
        ExportContractFixtureForm::make(),
        NoEndpointExportForm::make(),
        KitchenSinkForm::make(),
    ]);

    expect($doc['openapi'])->toBe('3.1.0');
    expect($doc['jsonSchemaDialect'])->toBe('https://json-schema.org/draft/2020-12/schema');
    expect($doc['paths'])->toHaveKeys(['/api/export-contract', '/kitchen-sink']);
    expect($doc['paths'])->not->toHaveKey('/no-endpoint');
    expect($doc['paths']['/api/export-contract']['post']['operationId'])->toBe('submitExportContract');
    expect($doc['paths']['/api/export-contract']['post']['responses'])->toHaveKeys(['200', '403', '422', '409']);
    expect($doc['components']['parameters']['FormContextTokenHeader'])->toBe([
        'name' => 'X-Form-Context-Token',
        'in' => 'header',
        'required' => true,
        'schema' => ['type' => 'string'],
    ]);
    expect($doc['components']['schemas'])->toHaveKeys([
        'ExportContractPayload',
        'NoEndpointPayload',
        'KitchenSinkPayload',
        'ValidationError',
        'ApiError',
    ]);
});

it('runs form-builder:export-schema command respecting format sensitivity defaults, flags, output paths, and errors', function (): void {
    $kernel = $this->app->make(Kernel::class);
    $kernel->registerCommand($this->app->make(ExportSchemaCommand::class));

    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(ExportContractFixtureForm::class, 'export-contract');
    $registry->register(NoEndpointExportForm::class, 'no-endpoint');

    $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'eidos-export-test-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($tempDir);

    try {
        // Default json-schema omits sensitive fields.
        $jsonPath = $tempDir.DIRECTORY_SEPARATOR.'single.json';
        $this->artisan('form-builder:export-schema', [
            'form' => 'export-contract',
            '--output' => $jsonPath,
            '--compact' => true,
        ])->assertExitCode(0);

        $jsonContent = File::get($jsonPath);
        expect($jsonContent)->not->toContain("\n    ");
        $decoded = json_decode($jsonContent, true, 512, JSON_THROW_ON_ERROR);
        expect($decoded['properties'])->not->toHaveKey('password');

        // Default openapi includes sensitive fields as writeOnly: true with defaults stripped.
        $openApiPath = $tempDir.DIRECTORY_SEPARATOR.'openapi.json';
        $this->artisan('form-builder:export-schema', [
            '--all' => true,
            '--format' => 'openapi',
            '--output' => $openApiPath,
        ])->expectsOutputToContain('empty endpoint URL')->assertExitCode(0);

        $doc = json_decode(File::get($openApiPath), true, 512, JSON_THROW_ON_ERROR);
        expect($doc['components']['schemas']['ExportContractPayload']['properties']['password']['writeOnly'])->toBeTrue();
        expect($doc['components']['schemas']['ExportContractPayload']['properties']['password'])->not->toHaveKey('default');
        expect($doc['components']['schemas'])->toHaveKey('NoEndpointPayload');

        // Explicit --exclude-sensitive overrides openapi default.
        $openApiCleanPath = $tempDir.DIRECTORY_SEPARATOR.'openapi-clean.json';
        $this->artisan('form-builder:export-schema', [
            'form' => ExportContractFixtureForm::class,
            '--format' => 'openapi',
            '--exclude-sensitive' => true,
            '--output' => $openApiCleanPath,
        ])->assertExitCode(0);

        $cleanDoc = json_decode(File::get($openApiCleanPath), true, 512, JSON_THROW_ON_ERROR);
        expect($cleanDoc['components']['schemas']['ExportContractPayload']['properties'])->not->toHaveKey('password');

        // Explicit --include-sensitive overrides json-schema default.
        $this->artisan('form-builder:export-schema', [
            'form' => 'export-contract',
            '--include-sensitive' => true,
        ])->expectsOutputToContain('"writeOnly": true')->assertExitCode(0);

        // --all with --format=json-schema writes one file per form into directory.
        $outDir = $tempDir.DIRECTORY_SEPARATOR.'schemas';
        $this->artisan('form-builder:export-schema', [
            '--all' => true,
            '--format' => 'json-schema',
            '--output' => $outDir,
        ])->assertExitCode(0);
        expect(File::exists($outDir.DIRECTORY_SEPARATOR.'export-contract.json'))->toBeTrue();
        expect(File::exists($outDir.DIRECTORY_SEPARATOR.'no-endpoint.json'))->toBeTrue();

        // Error paths exit 1.
        $this->artisan('form-builder:export-schema')->assertExitCode(1);
        $this->artisan('form-builder:export-schema', ['form' => 'missing-form'])->assertExitCode(1);
        $this->artisan('form-builder:export-schema', ['form' => 'export-contract', '--format' => 'yaml'])->assertExitCode(1);
        $this->artisan('form-builder:export-schema', [
            'form' => 'export-contract',
            '--include-sensitive' => true,
            '--exclude-sensitive' => true,
        ])->assertExitCode(1);
    } finally {
        File::deleteDirectory($tempDir);
    }
});

final class ExportRegressionFieldsForm extends AbstractForm
{
    public function id(): string
    {
        return 'export-regression-fields';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/api/shared-endpoint', 'POST');
    }

    public function schema(): array
    {
        return [
            Combobox::make('combo_int_custom')->options([1 => 'One', 2 => 'Two'])->allowCustom()->required(),
            Combobox::make('combo_int_custom_nullable')->options([1 => 'One', 2 => 'Two'])->allowCustom(),
            Combobox::make('combo_int_custom_multi')->options([1 => 'One', 2 => 'Two'])->allowCustom()->multiple(),
            Combobox::make('combo_str_custom')->options(['a' => 'Alpha'])->allowCustom()->required(),
            Combobox::make('combo_mixed_custom_multi')->options(['a' => 'Alpha', 2 => 'Two'])->allowCustom()->multiple(),
            Combobox::make('combo_multi_filled')->options(['a' => 'A', 'b' => 'B'])->multiple()->rules(['array', 'filled']),
            TextInput::make('ro_required')->readonly()->required(),
            TableRepeater::make('ro_items')->readonly()->minItems(1)->schema([
                TextInput::make('sku')->required(),
            ]),
            Group::make('profile_uncond')->prefix('profile')->schema([
                TextInput::make('name')->required(),
            ]),
            Group::make('profile_cond')->prefix('profile')->visibleWhen(Condition::equals('toggle', true))->schema([
                TextInput::make('tax_id')->required(),
            ]),
            Group::make('nested_cond_first')->prefix('meta.billing')->visibleWhen(Condition::equals('toggle', true))->schema([
                TextInput::make('vat')->required(),
            ]),
            Group::make('nested_opt_second')->prefix('meta.billing')->schema([
                TextInput::make('note'),
            ]),
            Group::make('ro_first_a')->prefix('ro_first')->canEdit(false)->schema([
                TextInput::make('a')->required(),
            ]),
            Group::make('ro_first_b')->prefix('ro_first')->canEdit(true)->schema([
                TextInput::make('b')->required(),
            ]),
            Group::make('ed_first_a')->prefix('ed_first')->canEdit(true)->schema([
                TextInput::make('a'),
            ]),
            Group::make('ed_first_b')->prefix('ed_first')->canEdit(false)->schema([
                TextInput::make('b'),
            ]),
            Group::make('parent_ro_a')->prefix('parent_ro')->canEdit(false)->schema([
                TextInput::make('a'),
            ]),
            Group::make('parent_ro_child')->prefix('parent_ro.child')->canEdit(true)->schema([
                TextInput::make('b'),
            ]),
            Group::make('all_ro_group')->prefix('all_ro')->canEdit(false)->schema([
                TextInput::make('a'),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class ExportRegressionCollisionForm extends AbstractForm
{
    public function id(): string
    {
        return 'export-regression-collision';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('https://example.com/api/shared-endpoint', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('name'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class ExportRegressionGetForm extends AbstractForm
{
    public function id(): string
    {
        return 'export-regression-get';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/api/shared-endpoint', 'GET');
    }

    public function schema(): array
    {
        return [
            TextInput::make('q'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

it('handles combobox custom/multiple types, conditional/readOnly merged groups, and readonly required fields', function (): void {
    $exporter = new JsonSchemaExporter;
    $schema = $exporter->exportJsonSchema(ExportRegressionFieldsForm::make());
    $props = $schema['properties'];

    // HIGH-3: allowCustom() always includes 'string' in inferred scalar type.
    expect($props['combo_int_custom']['type'])->toBe(['string', 'integer']);
    expect($props['combo_int_custom'])->not->toHaveKey('enum');
    expect($props['combo_int_custom_nullable']['type'])->toBe(['string', 'integer', 'null']);
    expect($props['combo_int_custom_nullable'])->not->toHaveKey('enum');
    expect($props['combo_int_custom_multi']['items']['type'])->toBe(['string', 'integer']);
    expect($props['combo_str_custom']['type'])->toBe('string');
    expect($props['combo_str_custom'])->not->toHaveKey('enum');
    expect($props['combo_mixed_custom_multi']['items']['type'])->toBe(['string', 'integer']);

    // LOW-2: multiple Combobox is not forced nullable when rules omit nullable (e.g. filled).
    expect($props['combo_multi_filled']['type'])->toBe('array');

    // MEDIUM-3: readonly fields and repeaters are excluded from unconditional required[].
    expect($props['ro_required']['readOnly'])->toBeTrue();
    expect($props['ro_required']['type'])->toBe('string');
    expect($props['ro_items']['readOnly'])->toBeTrue();
    expect($schema['required'])->not->toContain('ro_required', 'ro_items');

    // MEDIUM-5: conditional prefixed group required fields never leak into shared or parent required[].
    expect($props['profile']['required'])->toBe(['name']);
    expect($props['meta'])->not->toHaveKey('required');
    expect($props['meta']['properties']['billing'])->not->toHaveKey('required');
    expect($schema['required'])->toContain('profile');
    expect($schema['required'])->not->toContain('meta');

    // MEDIUM-8: readOnly on merged groups only persists when every merged group is non-editable.
    expect($props['ro_first'])->not->toHaveKey('readOnly');
    expect($props['ro_first']['properties']['a']['readOnly'])->toBeTrue();
    expect($props['ro_first']['properties']['b'])->not->toHaveKey('readOnly');
    expect($props['ro_first']['required'])->toBe(['b']);
    expect($schema['required'])->toContain('ro_first');

    expect($props['ed_first'])->not->toHaveKey('readOnly');
    expect($props['ed_first']['properties']['a'])->not->toHaveKey('readOnly');
    expect($props['ed_first']['properties']['b']['readOnly'])->toBeTrue();

    expect($props['parent_ro'])->not->toHaveKey('readOnly');
    expect($props['parent_ro']['properties']['a']['readOnly'])->toBeTrue();
    expect($props['parent_ro']['properties']['child'])->not->toHaveKey('readOnly');
    expect($props['parent_ro']['properties']['child']['properties']['b'])->not->toHaveKey('readOnly');

    expect($props['all_ro']['readOnly'])->toBeTrue();
    expect($props['all_ro']['properties']['a']['readOnly'])->toBeTrue();
});

it('rejects duplicate OpenAPI path+method collisions, omits requestBody on GET, and exposes optional ApiError.currentUpdatedAt', function (): void {
    $exporter = new JsonSchemaExporter;

    expect(fn (): array => $exporter->exportOpenApiDocument([
        ExportRegressionFieldsForm::make(),
        ExportRegressionCollisionForm::make(),
    ]))->toThrow(InvalidArgumentException::class, 'POST /api/shared-endpoint');

    $doc = $exporter->exportOpenApiDocument([
        ExportRegressionFieldsForm::make(),
        ExportRegressionGetForm::make(),
    ]);

    expect($doc['paths']['/api/shared-endpoint']['post'])->toHaveKey('requestBody');
    expect($doc['paths']['/api/shared-endpoint']['get'])->not->toHaveKey('requestBody');
    expect($doc['components']['schemas']['ApiError']['required'])->toBe(['error', 'message']);
    expect($doc['components']['schemas']['ApiError']['properties']['currentUpdatedAt'])->toBe(['type' => 'string']);
});
