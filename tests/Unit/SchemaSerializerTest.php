<?php

declare(strict_types=1);

use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Tests\Fixtures\Forms\KitchenSinkForm;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;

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

    foreach (['computedVariables', 'originalValues', 'reviewComments', 'offlineQueue', 'crossTabSync'] as $forbidden) {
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
