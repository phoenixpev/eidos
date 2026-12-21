<?php

declare(strict_types=1);

use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\ResetAction;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Commands\PublishComponentCommand;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Fields\Checkbox;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\Combobox;
use Eidos\Forms\Fields\CurrencyInput;
use Eidos\Forms\Fields\DatePicker;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\DateTimePicker;
use Eidos\Forms\Fields\Display\Heading;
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
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Grid;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

final class DxTestCountingOptionProvider implements OptionProviderContract
{
    public static int $searchCalls = 0;

    public function search(OptionQuery $query): OptionCollection
    {
        self::$searchCalls++;

        return new OptionCollection(items: [], hasMore: false, total: 0);
    }

    public function resolveSelected(array $values, OptionContext $context): array
    {
        return [];
    }

    public function validateValues(array $values, OptionContext $context): bool
    {
        return true;
    }
}

final class DxTestCleanForm extends AbstractForm
{
    public function id(): string
    {
        return 'dx-clean-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/api/dx-clean', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('account_type')->required(),
            TextInput::make('company_name')->visibleWhen(Condition::equals('account_type', 'business')),
            Select::make('country')
                ->remoteOptions(DxTestCountingOptionProvider::class)
                ->dependsOn('account_type'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class DxTestWarningOnlyForm extends AbstractForm
{
    public function id(): string
    {
        return 'dx-warning-form';
    }

    public function schema(): array
    {
        return [
            TextInput::make('phone')->required(),
            TextInput::make('fax')->deprecated('Use phone instead.'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class DxTestAllErrorsForm extends AbstractForm
{
    public function id(): string
    {
        return 'dx-all-errors';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/api/dx-errors', 'POST')
            ->computedVariable('bad_var', 'unknown_fn(1)')
            ->computedVariable('var_a', '$var_b + 1')
            ->computedVariable('var_b', '$var_a + 1');
    }

    public function schema(): array
    {
        $invalidProviderField = Select::make('bad_provider');
        (new ReflectionProperty($invalidProviderField, 'optionProvider'))
            ->setValue($invalidProviderField, 'App\\Missing\\NoSuchProvider');

        return [
            TextInput::make('dup'),
            TextInput::make('dup'),
            TextInput::make('cond_target')
                ->visibleWhen(Condition::equals('nonexistent_source', 'yes')),
            Select::make('dep_target')
                ->options(['a' => 'A'])
                ->dependsOn('missing_dep'),
            TextInput::make('cycle_a')->formula('cycle_b + 1'),
            TextInput::make('cycle_b')->formula('cycle_a + 1'),
            TextInput::make('bad_formula')->formula('1 + ('),
            $invalidProviderField,
            Grid::make(4)->schema([
                TextInput::make('wide')->columnSpan(6),
                TextInput::make('overflow_start')->columnStart(4)->columnSpan(2),
            ]),
            TextInput::make('fax')->deprecated('Legacy field.'),
        ];
    }

    public function actions(): ActionArea
    {
        return ActionArea::make()->actions([
            SubmitAction::make()->shortcut('Mod+Enter'),
            ResetAction::make()->shortcut('Mod+Enter'),
        ]);
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class DxTestAllFieldsForm extends AbstractForm
{
    public function id(): string
    {
        return 'dx-all-fields';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/api/dx-all-fields', 'POST');
    }

    public function schema(): array
    {
        return [
            Heading::make('intro')->text('All Fields'),
            TextInput::make('email')->email()->required(),
            PasswordInput::make('password')->required(),
            Textarea::make('bio'),
            NumberInput::make('age')->integer()->required(),
            CurrencyInput::make('budget')->required(),
            HiddenInput::make('version_num')->rules(['integer'])->required(),
            Select::make('country')->options(['GB' => 'United Kingdom', 'US' => 'United States'])->required(),
            MultiSelect::make('languages')->options(['en' => 'English', 'fr' => 'French'])->required(),
            Combobox::make('city')->options(['lon' => 'London', 'nyc' => 'New York']),
            Combobox::make('cities')->options(['lon' => 'London', 'nyc' => 'New York'])->multiple(),
            Checkbox::make('accepted')->required(),
            Checkbox::make('mode_flag')->checkedValue('yes')->uncheckedValue('no')->required(),
            CheckboxGroup::make('roles')->options(['admin' => 'Admin', 'user' => 'User']),
            RadioGroup::make('tier')->options(['free' => 'Free', 'pro' => 'Pro'])->required(),
            Toggle::make('newsletter')->required(),
            SegmentedControl::make('theme')->options(['light' => 'Light', 'dark' => 'Dark'])->required(),
            TagInput::make('tags')->required(),
            DatePicker::make('start_date')->required(),
            TimePicker::make('start_time')->required(),
            DateTimePicker::make('published_at')->required(),
            DateRangePicker::make('period')->required(),
            FileUpload::make('attachment')->required(),
            ImageUpload::make('avatar')->uploadMode('direct')->multiple(),
            TextInput::make('secret_note')->redacted()->required(),
            TextInput::make('legacy_code')->deprecated('Use modern_code instead.'),
            TextInput::make('hidden_admin')->canSee(false),
            TextInput::make('_token'),
            Group::make('billing_group')->prefix('billing')->schema([
                TextInput::make('city')->required(),
                TextInput::make('postcode'),
            ]),
            Repeater::make('items')->minItems(1)->schema([
                TextInput::make('title')->required(),
                NumberInput::make('qty')->integer()->required(),
            ]),
            BlockBuilder::make('sections')->blocks([
                Block::make('hero')->schema([TextInput::make('headline')]),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class DxTestCollisionAlphaForm extends AbstractForm
{
    public function id(): string
    {
        return 'foo_bar';
    }

    public function schema(): array
    {
        return [TextInput::make('a')];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class DxTestCollisionBetaForm extends AbstractForm
{
    public function id(): string
    {
        return 'foo-bar';
    }

    public function schema(): array
    {
        return [TextInput::make('b')];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class DxTestViewModeEmptyEndpointForm extends AbstractForm
{
    public function id(): string
    {
        return 'dx-view-mode';
    }

    public function configure(FormConfig $config): void
    {
        $config->mode(FormMode::View);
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

final class DxTestBlockBuilderRefsValidForm extends AbstractForm
{
    public function id(): string
    {
        return 'dx-block-refs-valid';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/api/dx-block-refs-valid', 'POST');
    }

    public function schema(): array
    {
        return [
            BlockBuilder::make('blocks')->blocks([
                Block::make('hero')->schema([TextInput::make('heading')]),
            ]),
            BlockBuilder::make('custom_blocks')
                ->typeKey('kind')
                ->dataKey('payload')
                ->blocks([
                    Block::make('callout')->schema([TextInput::make('title')]),
                ]),
            TextInput::make('after_default_type')
                ->visibleWhen(Condition::equals('blocks.*.type', 'hero')),
            TextInput::make('after_default_data_field')
                ->visibleWhen(Condition::equals('blocks.*.data.heading', 'Welcome')),
            TextInput::make('after_custom_type')
                ->visibleWhen(Condition::equals('custom_blocks.*.kind', 'callout')),
            TextInput::make('after_custom_data_field')
                ->visibleWhen(Condition::equals('custom_blocks.*.payload.title', 'Notice')),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class DxTestBlockBuilderRefsInvalidForm extends AbstractForm
{
    public function id(): string
    {
        return 'dx-block-refs-invalid';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/api/dx-block-refs-invalid', 'POST');
    }

    public function schema(): array
    {
        return [
            BlockBuilder::make('blocks')->blocks([
                Block::make('hero')->schema([TextInput::make('heading')]),
            ]),
            BlockBuilder::make('custom_blocks')
                ->typeKey('kind')
                ->dataKey('payload')
                ->blocks([
                    Block::make('callout')->schema([TextInput::make('title')]),
                ]),
            TextInput::make('missing_data_segment')
                ->visibleWhen(Condition::equals('blocks.*.heading', 'Welcome')),
            TextInput::make('invalid_type_child')
                ->visibleWhen(Condition::equals('blocks.*.type.nested', 'hero')),
            TextInput::make('wrong_custom_data_key')
                ->visibleWhen(Condition::equals('custom_blocks.*.data.title', 'Notice')),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

afterEach(function (): void {
    DxTestCountingOptionProvider::$searchCalls = 0;

    foreach ([
        resource_path('js/types'),
        resource_path('js/components/forms'),
        resource_path('js/custom-ejected'),
    ] as $dir) {
        if (File::isDirectory($dir)) {
            File::deleteDirectory($dir);
        }
    }
});

it('exits 0 with valid JSON when form-builder:check runs --all on an empty registry', function (): void {
    $exit = Artisan::call('form-builder:check', ['--all' => true, '--json' => true]);
    $decoded = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($exit)->toBe(0);
    expect($decoded)->toBe([
        'ok' => true,
        'strict' => false,
        'summary' => [
            'formsChecked' => 0,
            'errors' => 0,
            'warnings' => 0,
        ],
        'forms' => [],
    ]);
});

it('exits 2 when mutually exclusive --form and --all are passed to form-builder:check', function (): void {
    $exit = Artisan::call('form-builder:check', [
        '--form' => ['dx-clean-form'],
        '--all' => true,
        '--json' => true,
    ]);
    $raw = Artisan::output();

    expect($exit)->toBe(2);
    expect($raw)->toContain('"meta": {}')->not->toContain('"meta": []');
    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    expect($decoded['ok'])->toBeFalse();

    $missingExit = Artisan::call('form-builder:check', [
        '--form' => ['does-not-exist'],
        '--json' => true,
    ]);
    $missingRaw = Artisan::output();

    expect($missingExit)->toBe(1);
    expect($missingRaw)->toContain('"meta": {}')->not->toContain('"meta": []');
});

it('validates BlockBuilder typeKey and dataKey segments in condition references', function (): void {
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(DxTestBlockBuilderRefsValidForm::class);
    $registry->register(DxTestBlockBuilderRefsInvalidForm::class);

    $validExit = Artisan::call('form-builder:check', [
        '--form' => ['dx-block-refs-valid'],
        '--strict' => true,
        '--json' => true,
    ]);
    $validJson = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($validExit)->toBe(0);
    expect($validJson['ok'])->toBeTrue();
    expect($validJson['summary']['errors'])->toBe(0);
    expect($validJson['summary']['warnings'])->toBe(0);

    $invalidExit = Artisan::call('form-builder:check', [
        '--form' => ['dx-block-refs-invalid'],
        '--json' => true,
    ]);
    $invalidJson = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($invalidExit)->toBe(1);
    expect($invalidJson['ok'])->toBeFalse();

    $brokenPaths = [];
    foreach ($invalidJson['forms'][0]['diagnostics'] as $diag) {
        if ($diag['rule'] === 'broken_condition_ref') {
            $brokenPaths[] = $diag['meta']['referencedPath'];
        }
    }

    expect($brokenPaths)->toContain(
        'blocks.*.heading',
        'blocks.*.type.nested',
        'custom_blocks.*.data.title',
    );
});

it('lints cleanly without invoking OptionProvider::search() and treats warnings strictly only with --strict', function (): void {
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(DxTestCleanForm::class);
    $registry->register(DxTestViewModeEmptyEndpointForm::class);

    $cleanExit = Artisan::call('form-builder:check', ['--all' => true, '--json' => true]);
    $cleanJson = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($cleanExit)->toBe(0);
    expect($cleanJson['ok'])->toBeTrue();
    expect($cleanJson['summary']['errors'])->toBe(0);
    expect($cleanJson['summary']['warnings'])->toBe(0);
    expect(DxTestCountingOptionProvider::$searchCalls)->toBe(0);

    $registry->register(DxTestWarningOnlyForm::class);

    $warnExit = Artisan::call('form-builder:check', ['--form' => ['dx-warning-form'], '--json' => true]);
    $warnJson = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($warnExit)->toBe(0);
    expect($warnJson['ok'])->toBeTrue();
    expect($warnJson['summary']['warnings'])->toBe(2);

    $strictExit = Artisan::call('form-builder:check', [
        '--form' => ['dx-warning-form'],
        '--strict' => true,
        '--json' => true,
    ]);
    $strictJson = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($strictExit)->toBe(1);
    expect($strictJson['ok'])->toBeFalse();
    expect($strictJson['strict'])->toBeTrue();
});

it('detects all 10 canonical static lint rules via form-builder:check --json', function (): void {
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(DxTestAllErrorsForm::class);
    $registry->register(DxTestWarningOnlyForm::class);

    $exit = Artisan::call('form-builder:check', ['--all' => true, '--json' => true]);
    $decoded = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($exit)->toBe(1);
    expect($decoded['ok'])->toBeFalse();

    $rules = [];
    foreach ($decoded['forms'] as $formReport) {
        foreach ($formReport['diagnostics'] as $diag) {
            $rules[$diag['rule']] = true;
        }
    }

    foreach ([
        'duplicate_field_path',
        'broken_condition_ref',
        'broken_depends_on_ref',
        'circular_dependency',
        'invalid_formula',
        'missing_option_provider',
        'invalid_column_span',
        'invalid_shortcut',
        'deprecated_field',
        'empty_endpoint',
    ] as $expectedRule) {
        expect($rules)->toHaveKey($expectedRule);
    }
});

it('generates deterministic TypeScript covering all 21 fields, containers, JSDoc tags, import pruning, and --exclude-sensitive', function (): void {
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(DxTestAllFieldsForm::class);

    $exit = Artisan::call('form-builder:types', [
        '--form' => ['dx-all-fields'],
        '--stdout' => true,
    ]);
    $output = Artisan::output();

    expect($exit)->toBe(0);
    expect($output)->not->toContain("\r\n");
    expect($output)->toContain('DateRangeValue,');
    expect($output)->toContain('FormSchema,');
    expect($output)->toContain('UploadedFilePayload,');
    expect($output)->toContain('export interface DxAllFieldsPayload {');
    expect($output)->toContain('export interface DxAllFieldsProps {');
    expect($output)->toContain("    'dx-all-fields': DxAllFieldsPayload;");
    expect($output)->toContain("/** @sensitive */\n    password: string;");
    expect($output)->toContain("/** @sensitive */\n    secret_note: string;");
    expect($output)->toContain("/** @deprecated Use modern_code instead. */\n    legacy_code?: string | null;");
    expect($output)->toContain("country: 'GB' | 'US';");
    expect($output)->toContain("languages: Array<'en' | 'fr'>;");
    expect($output)->toContain("mode_flag: 'yes' | 'no';");
    expect($output)->toContain('tags: string[];');
    expect($output)->toContain('period: DateRangeValue;');
    expect($output)->toContain('attachment: string | UploadedFilePayload;');
    expect($output)->toContain('avatar?: Array<File | string> | null;');
    expect($output)->toContain('version_num: number;');
    expect($output)->toContain('billing: {');
    expect($output)->toContain('items: Array<{');
    expect($output)->toContain('sections?: Array<{ type: string; data: Record<string, unknown> }> | null;');
    expect($output)->not->toContain('hidden_admin');
    expect($output)->not->toContain('_token');

    $excludedExit = Artisan::call('form-builder:types', [
        '--form' => ['dx-all-fields'],
        '--exclude-sensitive' => true,
        '--stdout' => true,
    ]);
    $excludedOutput = Artisan::output();

    expect($excludedExit)->toBe(0);
    expect($excludedOutput)->not->toContain('password:');
    expect($excludedOutput)->not->toContain('secret_note:');

    // Import pruning on clean form without DateRangePicker or FileUpload.
    $registry->register(DxTestCleanForm::class);
    $prunedExit = Artisan::call('form-builder:types', [
        '--form' => ['dx-clean-form'],
        '--stdout' => true,
    ]);
    $prunedOutput = Artisan::output();

    expect($prunedExit)->toBe(0);
    expect($prunedOutput)->toContain('FormSchema,');
    expect($prunedOutput)->not->toContain('DateRangeValue');
    expect($prunedOutput)->not->toContain('UploadedFilePayload');
});

it('supports --check drift detection, empty registry output, interface collision detection, and flag conflict exit 2 in form-builder:types', function (): void {
    $emptyExit = Artisan::call('form-builder:types', ['--all' => true, '--stdout' => true]);
    $emptyOutput = Artisan::output();
    expect($emptyExit)->toBe(0);
    expect($emptyOutput)->toContain('export interface FormPayloadMap {}');
    expect($emptyOutput)->toContain('export type RegisteredFormId = never;');

    expect(Artisan::call('form-builder:types', ['--stdout' => true, '--check' => true]))->toBe(2);
    expect(Artisan::call('form-builder:types', ['--all' => true, '--form' => ['dx-clean-form']]))->toBe(2);

    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(DxTestCleanForm::class);

    $target = 'resources/js/types/dx-check-forms.d.ts';
    $absTarget = base_path($target);

    expect(Artisan::call('form-builder:types', ['--form' => ['dx-clean-form'], '--output' => $target, '--check' => true]))->toBe(1);
    expect(Artisan::call('form-builder:types', ['--form' => ['dx-clean-form'], '--output' => $target]))->toBe(0);
    expect(File::exists($absTarget))->toBeTrue();
    expect(Artisan::call('form-builder:types', ['--form' => ['dx-clean-form'], '--output' => $target, '--check' => true]))->toBe(0);

    File::put($absTarget, "// drifted\n");
    expect(Artisan::call('form-builder:types', ['--form' => ['dx-clean-form'], '--output' => $target, '--check' => true]))->toBe(1);
    expect(File::get($absTarget))->toBe("// drifted\n");

    $registry->register(DxTestCollisionAlphaForm::class, 'foo_bar');
    $registry->register(DxTestCollisionBetaForm::class, 'foo-bar');
    expect(Artisan::call('form-builder:types', ['--form' => ['foo_bar', 'foo-bar'], '--stdout' => true]))->toBe(1);
});

it('rejects traversal, absolute outside base_path(), and non-TypeScript extensions in form-builder:types', function (string $badPath): void {
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(DxTestCleanForm::class);

    expect(Artisan::call('form-builder:types', [
        '--form' => ['dx-clean-form'],
        '--output' => $badPath,
    ]))->toBe(1);
})->with([
    '../../evil.ts',
    'resources/js/../../escape.d.ts',
    'resources/js/types/forms.php',
    'resources/js/types/forms.js',
    '/tmp/outside-eidos-types.ts',
]);

it('rejects live and dangling intermediate symlinks in form-builder:types', function (): void {
    $registry = $this->app->make(FormBuilderRegistry::class);
    $registry->register(DxTestCleanForm::class);

    $sandbox = resource_path('js/types/symlink-probe');
    $targetDir = resource_path('js/types/symlink-target');
    File::ensureDirectoryExists($sandbox);
    File::ensureDirectoryExists($targetDir);

    $liveLink = $sandbox.DIRECTORY_SEPARATOR.'live-link';
    $danglingLink = $sandbox.DIRECTORY_SEPARATOR.'dangling-link';

    try {
        if (! @symlink($targetDir, $liveLink)) {
            $this->markTestSkipped('Symlink creation requires elevated privileges on this platform.');
        }

        expect(Artisan::call('form-builder:types', [
            '--form' => ['dx-clean-form'],
            '--output' => 'resources/js/types/symlink-probe/live-link/nested/forms.d.ts',
        ]))->toBe(1);

        if (@symlink($sandbox.DIRECTORY_SEPARATOR.'missing-target', $danglingLink)) {
            expect(Artisan::call('form-builder:types', [
                '--form' => ['dx-clean-form'],
                '--output' => 'resources/js/types/symlink-probe/dangling-link/nested/forms.d.ts',
            ]))->toBe(1);
        }
    } finally {
        foreach ([$liveLink, $danglingLink] as $link) {
            if (is_link($link)) {
                if (! @unlink($link)) {
                    @rmdir($link);
                }
            }
        }
    }
});

it('rewrites namespace and side-effect relative imports without altering bare specifiers or strings', function (): void {
    $command = new PublishComponentCommand;
    $method = new ReflectionMethod($command, 'rewriteScriptImports');

    $script = <<<'TS'
import FieldWrapper from './shared/FieldWrapper.vue';
import * as Utils from './utils';
import type * as Types from '../types';
import './styles.css';
import "../setup";
import 'reka-ui';
const literal = "import './not-an-import';";
TS;

    $rewritten = $method->invoke($command, $script);

    expect($rewritten)
        ->toContain("import { FieldWrapper } from '@eidos/laravel-forms';")
        ->toContain("import * as Utils from '@eidos/laravel-forms';")
        ->toContain("import type * as Types from '@eidos/laravel-forms';")
        ->toContain("import '@eidos/laravel-forms';")
        ->toContain("import 'reka-ui';")
        ->toContain("const literal = \"import './not-an-import';\";")
        ->not->toContain("from './utils'")
        ->not->toContain("from '../types'")
        ->not->toContain("import './styles.css';")
        ->not->toContain('import "../setup";');
});

it('lists and ejects allowlisted components with rewritten imports and enforces --force and path safety', function (): void {
    expect(count(PublishComponentCommand::ALLOWLIST))->toBeGreaterThanOrEqual(46);
    expect(PublishComponentCommand::ALLOWLIST)->toHaveKeys([
        'BlockBuilderLayout',
        'FormSkeleton',
        'SelectField',
        'FormClosedView',
        'FormPresenceBanner',
        'FormComparisonView',
        'FieldReviewBadge',
    ]);
    expect(PublishComponentCommand::ALLOWLIST)->not->toHaveKeys([
        'FormDebugInspector',
        'FieldPlayground',
        'FormModal',
        'FormProvider',
        'FormRenderer',
    ]);

    expect(Artisan::call('form-builder:publish-component', ['--list' => true]))->toBe(0);
    expect(Artisan::output())->toContain('SelectField')->toContain('BlockBuilderLayout')->toContain('FormSkeleton');

    $destination = resource_path('js/components/forms/SelectField.vue');
    expect(Artisan::call('form-builder:publish-component', ['component' => 'select']))->toBe(0);
    expect(File::exists($destination))->toBeTrue();

    $ejected = File::get($destination);
    expect($ejected)->toContain("from '@eidos/laravel-forms'");
    expect($ejected)->toContain("import { FieldWrapper } from '@eidos/laravel-forms';");
    expect($ejected)->toContain('FormModal, FORM_MODAL_DEPTH_KEY, MAX_MODAL_NESTING_DEPTH');
    expect($ejected)->toContain("from 'vue'");
    expect($ejected)->toContain("from 'reka-ui'");
    expect($ejected)->not->toMatch("/from\\s+['\"]\\.\\.?\\//");

    // Refuse overwrite without --force.
    File::put($destination, "/* sentinel */\n");
    expect(Artisan::call('form-builder:publish-component', ['component' => 'SelectField']))->toBe(1);
    expect(File::get($destination))->toBe("/* sentinel */\n");

    // Allow overwrite with --force.
    expect(Artisan::call('form-builder:publish-component', ['component' => 'SelectField', '--force' => true]))->toBe(0);
    expect(File::get($destination))->not->toBe("/* sentinel */\n");
});

it('rejects non-allowlisted names and traversal tokens in form-builder:publish-component', function (string $badComponent, string $badPath): void {
    expect(Artisan::call('form-builder:publish-component', [
        'component' => $badComponent,
        '--path' => $badPath,
    ]))->toBe(1);
})->with([
    ['../core/FormRenderer', 'components/forms'],
    ['FormDebugInspector', 'components/forms'],
    ['FieldPlayground', 'components/forms'],
    ['SelectField.vue', 'components/forms'],
    ['SelectField', '../escape'],
    ['SelectField', '/abs/path'],
]);
