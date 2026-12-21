<?php

declare(strict_types=1);

use Eidos\Forms\Casts\CarbonImmutableCast;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\DatePicker;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\DateTimePicker;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\ImageUpload;
use Eidos\Forms\Fields\RadioGroup;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Tests\Fixtures\Forms\KitchenSinkForm;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;

function collectNodesByComponent(array $nodes): array
{
    $collected = [];
    foreach ($nodes as $node) {
        $collected[] = $node;
        if (isset($node['children']) && is_array($node['children'])) {
            $collected = [...$collected, ...collectNodesByComponent($node['children'])];
        }
    }

    return $collected;
}

function makeSchemaRequest(): Request
{
    $request = Request::create('/kitchen-sink', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_schema');
    $session->start();
    $request->setLaravelSession($session);

    return $request;
}

it('serializes canonical Phase 1 camelCase schema with all 26 Tier 1 field/display classes and all 11 layouts', function (): void {
    $form = KitchenSinkForm::make();
    $props = $form->toInertiaProps(makeSchemaRequest());

    // Canonical top-level Phase 1 keys only (no Phase 2/3 keys).
    expect($props)->toHaveKeys([
        'id',
        'version',
        'contextToken',
        'errorBag',
        'mode',
        'endpoint',
        'ui',
        'validation',
        'autosave',
        'drafts',
        'initialValues',
        'readOnlyValues',
        'deprecatedFields',
        'schema',
        'actions',
    ]);

    expect($props['computedVariables'])->toBe([]);

    foreach (['originalValues', 'reviewComments', 'offlineQueue', 'crossTabSync'] as $forbidden) {
        expect($props)->not->toHaveKey($forbidden);
    }

    $allNodes = collectNodesByComponent($props['schema']);
    $components = array_values(array_unique(array_column($allNodes, 'component')));

    // All 26 Tier 1 fields/display elements.
    foreach ([
        'text', 'password', 'textarea', 'number', 'currency', 'hidden',
        'select', 'multi-select', 'combobox', 'checkbox', 'checkbox-group',
        'radio-group', 'toggle', 'segmented-control', 'tag-input',
        'date', 'time', 'datetime', 'date-range',
        'file', 'image',
        'alert', 'heading', 'paragraph', 'divider', 'summary',
    ] as $expectedComponent) {
        expect($components)->toContain($expectedComponent);
    }

    // All 11 layout containers.
    foreach ([
        'grid', 'columns', 'flex', 'section', 'fieldset',
        'group', 'tabs', 'tab', 'step', 'repeater', 'table_repeater',
    ] as $expectedLayout) {
        expect($components)->toContain($expectedLayout);
    }

    // Empty props encode as JSON object `{}` rather than `[]`.
    $json = json_encode($props, JSON_THROW_ON_ERROR);
    $bareNode = collect($allNodes)->firstWhere('name', 'bare_field');
    expect($bareNode['props'])->toBeInstanceOf(stdClass::class);
    expect($json)->toContain('"name":"bare_field"');
    expect($json)->toContain('"props":{}');
});

it('prefixes Group children only when prefix is set, keeps layout containers unprefixed, emits repeater template paths, and tracks deprecatedFields', function (): void {
    $props = KitchenSinkForm::make()->toInertiaProps(makeSchemaRequest());
    $allNodes = collectNodesByComponent($props['schema']);
    $byName = [];
    foreach ($allNodes as $node) {
        if (($node['name'] ?? '') !== '') {
            $byName[$node['name']] = $node;
        }
    }

    // Layout-only containers do not prefix child paths.
    expect($byName['full_name']['path'])->toBe('full_name');
    expect($byName['status']['path'])->toBe('status');
    expect($byName['launch_date']['path'])->toBe('launch_date');
    expect($byName['document']['path'])->toBe('document');

    // Group with prefix prefixes children; Group without prefix does not.
    expect($byName['line_1']['path'])->toBe('billing.line_1');
    expect($byName['city']['path'])->toBe('billing.city');
    expect($byName['flat_note']['path'])->toBe('flat_note');

    // Repeater emits relative template paths for children.
    expect($byName['items']['path'])->toBe('items');
    expect($byName['discount_reason']['path'])->toBe('discount_reason');
    expect($byName['discount_reason']['conditions']['visible'])->toBe([
        'op' => 'gt',
        'field' => '$.qty',
        'value' => 5,
    ]);

    // Deprecated fields map populated.
    expect($props['deprecatedFields'])->toBe([
        'legacy_code' => 'Use modern_code instead.',
    ]);

    // PasswordInput marks draft/autosave exclusions.
    expect($byName['password']['excludeFromDrafts'])->toBeTrue();
    expect($byName['password']['excludeFromAutosave'])->toBeTrue();

    // Actions area serialized cleanly.
    expect($props['actions']['position'])->toBe('footer_sticky');
    expect($props['actions']['align'])->toBe('between');
    expect(array_column($props['actions']['items'], 'type'))->toBe([
        'save_draft',
        'discard_draft',
        'reset',
        'cancel',
        'submit',
    ]);
});

it('hydrates DateRangePicker::mapTo from sibling model attributes into { start, end }', function (): void {
    $project = Project::query()->create([
        'title' => 'Alpha',
        'start_date' => '2026-12-01',
        'end_date' => '2026-12-15',
    ]);

    $props = KitchenSinkForm::make()
        ->forRecord($project)
        ->toInertiaProps(makeSchemaRequest());

    expect($props['initialValues']['stay'])->toBe([
        'start' => '2026-12-01',
        'end' => '2026-12-15',
    ]);
});

it('issues lazy schema_load tokens through FormBuilder facade', function (): void {
    $request = makeSchemaRequest();
    $token = FormBuilder::schemaToken(KitchenSinkForm::class, request: $request);

    expect($token)->toBeString()->not->toBe('');
});

it('encodes empty top-level maps as JSON objects and emits hardened RadioGroup, Repeater, and optional text contracts', function (): void {
    $emptyForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'minimal-contract-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/minimal-contract', 'POST');
        }

        public function schema(): array
        {
            return [
                TextInput::make('note')->label('Note'),
                Textarea::make('description')->label('Description'),
                RadioGroup::make('plan')
                    ->label('Plan')
                    ->options(['basic' => 'Basic', 'pro' => 'Pro'])
                    ->card(),
                RadioGroup::make('mode')
                    ->label('Mode')
                    ->options(['fast' => 'Fast', 'safe' => 'Safe']),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $props = $emptyForm->toInertiaProps(makeSchemaRequest());

    expect($props['initialValues'])->toBeInstanceOf(stdClass::class);
    expect($props['readOnlyValues'])->toBeInstanceOf(stdClass::class);
    expect($props['deprecatedFields'])->toBeInstanceOf(stdClass::class);

    $json = json_encode($props, JSON_THROW_ON_ERROR);
    expect($json)->toContain('"initialValues":{}');
    expect($json)->toContain('"readOnlyValues":{}');
    expect($json)->toContain('"deprecatedFields":{}');

    $byName = [];
    foreach (collectNodesByComponent($props['schema']) as $node) {
        if (($node['name'] ?? '') !== '') {
            $byName[$node['name']] = $node;
        }
    }

    expect($byName['plan']['props']['layout'])->toBe('cards');
    expect($byName['mode']['props']['layout'])->toBe('list');

    $repeaterForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'repeater-contract-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/repeater-contract', 'POST');
        }

        public function schema(): array
        {
            return [
                Repeater::make('entries')
                    ->label('Entries')
                    ->minItems(2)
                    ->emptyState('No entries yet')
                    ->schema([
                        TextInput::make('value')->label('Value'),
                    ]),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $repeaterProps = $repeaterForm->toInertiaProps(makeSchemaRequest());
    $entriesNode = collect(collectNodesByComponent($repeaterProps['schema']))->firstWhere('name', 'entries');
    expect($entriesNode['props']['emptyMessage'])->toBe('No entries yet');

    $repeater = Repeater::make('entries')->minItems(2)->schema([TextInput::make('value')]);
    expect($repeater->getRules([]))->toContain('required', 'array', 'min:2');
    expect($repeater->getRules([])[0])->toBe('required');

    expect(TextInput::make('note')->getRules([]))->toContain('nullable', 'string');
    expect(Textarea::make('description')->getRules([]))->toContain('nullable', 'string');
    expect(TextInput::make('required_note')->required()->getRules([]))->not->toContain('nullable');
});

it('encodes empty FormSubmissionResult flash initialValues as JSON object', function (): void {
    $payload = FormSubmissionResult::stayAndRehydrate(initialValues: [])->toFlashPayload('test');

    expect($payload['initialValues'])->toBeInstanceOf(stdClass::class);

    $json = json_encode($payload, JSON_THROW_ON_ERROR);
    expect($json)->toContain('"initialValues":{}');
    expect($json)->not->toContain('"initialValues":[]');
});

it('formats uncast Carbon attributes for HTML date inputs while keeping explicit CarbonImmutableCast authoritative', function (): void {
    $record = new class extends Model
    {
        protected $guarded = [];

        protected $dateFormat = 'Y-m-d H:i:s';

        protected $casts = [
            'launch_date' => 'date',
            'meeting_at' => 'datetime',
            'start_date' => 'date',
            'end_date' => 'date',
            'custom_date' => 'date',
        ];
    };

    $record->setRawAttributes([
        'launch_date' => '2026-12-01',
        'meeting_at' => '2026-12-01 14:30:00',
        'start_date' => '2026-12-01',
        'end_date' => '2027-03-31',
        'custom_date' => '2026-12-01',
    ], sync: true);

    expect($record->getAttribute('launch_date'))->toBeInstanceOf(Carbon::class);
    expect($record->getAttribute('meeting_at'))->toBeInstanceOf(Carbon::class);
    expect($record->getAttribute('start_date'))->toBeInstanceOf(Carbon::class);
    expect($record->getAttribute('end_date'))->toBeInstanceOf(Carbon::class);
    expect($record->getAttribute('custom_date'))->toBeInstanceOf(Carbon::class);

    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'carbon-date-hydration-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/carbon-dates', 'POST');
        }

        public function schema(): array
        {
            return [
                DatePicker::make('launch_date')->label('Launch date'),
                DateTimePicker::make('meeting_at')->label('Meeting time'),
                DateRangePicker::make('period')
                    ->label('Period')
                    ->mapTo('start_date', 'end_date'),
                DatePicker::make('custom_date')
                    ->label('Custom date')
                    ->cast(new CarbonImmutableCast('d/m/Y')),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $props = $form->forRecord($record)->toInertiaProps(makeSchemaRequest());

    expect($props['initialValues']['launch_date'])->toBe('2026-12-01');
    expect($props['initialValues']['meeting_at'])->toBe('2026-12-01T14:30');
    expect($props['initialValues']['period'])->toBe([
        'start' => '2026-12-01',
        'end' => '2027-03-31',
    ]);
    expect($props['initialValues']['custom_date'])->toBe('01/12/2026');
});

it('serializes config form-builder.uploads.max_size_kb when FileUpload or ImageUpload omits maxFileSize()', function (): void {
    $makeUploadSchemaForm = static fn (): AbstractForm => new class extends AbstractForm
    {
        public function id(): string
        {
            return 'upload-max-size-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/upload-max-size', 'POST');
        }

        public function schema(): array
        {
            return [
                FileUpload::make('doc')->label('Document'),
                ImageUpload::make('avatar')->label('Avatar'),
                FileUpload::make('small_doc')->label('Small Document')->maxFileSize(512),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    // Default config (10240 KB)
    config()->set('form-builder.uploads.max_size_kb', 10240);
    $defaultNodes = collect(collectNodesByComponent($makeUploadSchemaForm()->toInertiaProps(makeSchemaRequest())['schema']))->keyBy('name');
    expect($defaultNodes['doc']['props']['maxFileSize'])->toBe(10240);
    expect($defaultNodes['avatar']['props']['maxFileSize'])->toBe(10240);
    expect($defaultNodes['small_doc']['props']['maxFileSize'])->toBe(512);

    // Custom configured max_size_kb
    config()->set('form-builder.uploads.max_size_kb', 4096);
    $customNodes = collect(collectNodesByComponent($makeUploadSchemaForm()->toInertiaProps(makeSchemaRequest())['schema']))->keyBy('name');
    expect($customNodes['doc']['props']['maxFileSize'])->toBe(4096);
    expect($customNodes['avatar']['props']['maxFileSize'])->toBe(4096);
    expect($customNodes['small_doc']['props']['maxFileSize'])->toBe(512);

    // Absent config key falls back to 10240
    config()->set('form-builder.uploads', array_diff_key((array) config('form-builder.uploads'), ['max_size_kb' => true]));
    $fallbackNodes = collect(collectNodesByComponent($makeUploadSchemaForm()->toInertiaProps(makeSchemaRequest())['schema']))->keyBy('name');
    expect($fallbackNodes['doc']['props']['maxFileSize'])->toBe(10240);
    expect($fallbackNodes['avatar']['props']['maxFileSize'])->toBe(10240);
});
