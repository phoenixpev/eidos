<?php

declare(strict_types=1);

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Conditions\HiddenStateCleaner;
use Eidos\Forms\Enums\ClearWhenHidden;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Section;

it('applies all four clearWhenHidden policies accurately across live and submit passes', function (): void {
    $cleaner = new HiddenStateCleaner;
    $schema = [
        TextInput::make('toggle'),
        TextInput::make('clear_immediate')
            ->visibleWhen(Condition::equals('toggle', 'on'))
            ->clearWhenHidden(ClearWhenHidden::OnHidden),
        TextInput::make('clear_container')
            ->visibleWhen(Condition::equals('toggle', 'on'))
            ->clearWhenHidden(ClearWhenHidden::OnHiddenContainer),
        TextInput::make('clear_submit')
            ->visibleWhen(Condition::equals('toggle', 'on'))
            ->clearWhenHidden(ClearWhenHidden::OnSubmit),
        TextInput::make('keep_never')
            ->visibleWhen(Condition::equals('toggle', 'on'))
            ->clearWhenHidden(ClearWhenHidden::Never),
    ];

    $state = [
        'toggle' => 'off',
        'clear_immediate' => 'a',
        'clear_container' => 'b',
        'clear_submit' => 'c',
        'keep_never' => 'd',
    ];

    $liveCleaned = $cleaner->clean($schema, $state, isSubmit: false);
    expect($liveCleaned)->toBe([
        'toggle' => 'off',
        'clear_container' => 'b',
        'clear_submit' => 'c',
        'keep_never' => 'd',
    ]);

    $submitCleaned = $cleaner->clean($schema, $state, isSubmit: true);
    expect($submitCleaned)->toBe([
        'toggle' => 'off',
        'keep_never' => 'd',
    ]);
});

it('clears on_hidden_container immediately when an enclosing container hides while keeping visible-container fields on live pass', function (): void {
    $cleaner = new HiddenStateCleaner;
    $schema = [
        TextInput::make('show_section'),
        Section::make('Hidden Section', 'hidden_section')
            ->visibleWhen(Condition::equals('show_section', 'yes'))
            ->schema([
                TextInput::make('inside_container')->clearWhenHidden(ClearWhenHidden::OnHiddenContainer),
                TextInput::make('inside_never')->clearWhenHidden(ClearWhenHidden::Never),
            ]),
    ];

    $state = [
        'show_section' => 'no',
        'inside_container' => 'remove-me',
        'inside_never' => 'keep-me',
    ];

    $liveCleaned = $cleaner->clean($schema, $state, isSubmit: false);
    expect($liveCleaned)->toBe([
        'show_section' => 'no',
        'inside_never' => 'keep-me',
    ]);

    expect($cleaner->hiddenPaths($schema, $state, isSubmit: false))->toBe(['inside_container']);
});

it('strips canSee(false) even when clearWhenHidden is never and restores original values for canEdit(false)', function (): void {
    $cleaner = new HiddenStateCleaner;
    $schema = [
        TextInput::make('public_title'),
        TextInput::make('secret_never')
            ->canSee(false)
            ->clearWhenHidden(ClearWhenHidden::Never),
        TextInput::make('locked_code')->canEdit(false),
        TextInput::make('locked_without_original')->canEdit(false),
        Group::make('billing')->prefix('billing')->canEdit(false)->schema([
            TextInput::make('plan'),
        ]),
    ];

    $state = [
        'public_title' => 'Updated',
        'secret_never' => 'tampered-secret',
        'locked_code' => 'HACKED',
        'locked_without_original' => 'INJECTED',
        'billing' => ['plan' => 'enterprise'],
    ];

    $original = [
        'locked_code' => 'ORIG-123',
        'billing' => ['plan' => 'free'],
    ];

    $cleaned = $cleaner->clean($schema, $state, originalState: $original, isSubmit: true);

    expect($cleaned)->toBe([
        'public_title' => 'Updated',
        'locked_code' => 'ORIG-123',
        'billing' => ['plan' => 'free'],
    ]);
});

it('evaluates repeater row frames with relative $. and ../ paths during hidden state cleaning', function (): void {
    $cleaner = new HiddenStateCleaner;
    $schema = [
        TextInput::make('currency'),
        Repeater::make('items')->schema([
            NumberInput::make('qty'),
            TextInput::make('bulk_note')
                ->visibleWhen(Condition::gt('$.qty', 5))
                ->clearWhenHidden(ClearWhenHidden::OnHidden),
            TextInput::make('fx_note')
                ->visibleWhen(Condition::notEquals('../currency', 'USD'))
                ->clearWhenHidden(ClearWhenHidden::OnHidden),
        ]),
    ];

    $state = [
        'currency' => 'USD',
        'items' => [
            ['qty' => 2, 'bulk_note' => 'drop-row-0', 'fx_note' => 'drop-fx-0'],
            ['qty' => 10, 'bulk_note' => 'keep-row-1', 'fx_note' => 'drop-fx-1'],
        ],
    ];

    $cleaned = $cleaner->clean($schema, $state, isSubmit: false);

    expect($cleaned['items'][0])->toBe(['qty' => 2]);
    expect($cleaned['items'][1])->toBe(['qty' => 10, 'bulk_note' => 'keep-row-1']);
});

it('propagates canSee(false) and canEdit(false) from parent containers to descendants', function (): void {
    $cleaner = new HiddenStateCleaner;
    $schema = [
        Section::make('Secret')->canSee(false)->schema([
            TextInput::make('hidden_child'),
        ]),
        Group::make('audit')->prefix('audit')->canSee(false)->schema([
            TextInput::make('audit_note'),
        ]),
    ];

    $state = [
        'hidden_child' => 'injected',
        'audit' => ['audit_note' => 'injected'],
    ];

    expect($cleaner->clean($schema, $state, isSubmit: true))->toBe([]);
});

it('cascades reverse-ordered cross-group prefixed conditions across clean() and hiddenPaths()', function (): void {
    $cleaner = new HiddenStateCleaner;
    $liveSchema = [
        Group::make('group_c')->prefix('c')->schema([
            TextInput::make('vat')
                ->visibleWhen(Condition::equals('b.tier', 'enterprise'))
                ->clearWhenHidden(ClearWhenHidden::OnHidden),
            TextInput::make('country')->clearWhenHidden(ClearWhenHidden::OnHidden),
        ]),
        Group::make('group_b')
            ->prefix('b')
            ->visibleWhen(Condition::equals('a.mode', 'business'))
            ->clearWhenHidden(ClearWhenHidden::OnHidden)
            ->schema([
                TextInput::make('tier')->clearWhenHidden(ClearWhenHidden::OnHidden),
            ]),
        Group::make('group_a')->prefix('a')->schema([
            TextInput::make('mode'),
        ]),
    ];

    $hiddenState = [
        'a' => ['mode' => 'personal'],
        'b' => ['tier' => 'enterprise'],
        'c' => ['vat' => 'GB123', 'country' => 'GB'],
    ];

    $expectedCleaned = [
        'a' => ['mode' => 'personal'],
        'c' => ['country' => 'GB'],
    ];

    expect($cleaner->clean($liveSchema, $hiddenState, isSubmit: false))->toBe($expectedCleaned);
    expect($cleaner->clean($liveSchema, $hiddenState, isSubmit: true))->toBe($expectedCleaned);
    expect($cleaner->hiddenPaths($liveSchema, $hiddenState, isSubmit: false))->toBe(['b', 'b.tier', 'c.vat']);
    expect($cleaner->hiddenPaths($liveSchema, $hiddenState, isSubmit: true))->toBe(['b', 'b.tier', 'c.vat']);

    // Visible upstream keeps every downstream value intact
    $visibleState = [
        'a' => ['mode' => 'business'],
        'b' => ['tier' => 'enterprise'],
        'c' => ['vat' => 'GB123', 'country' => 'GB'],
    ];
    expect($cleaner->clean($liveSchema, $visibleState, isSubmit: false))->toBe($visibleState);
    expect($cleaner->clean($liveSchema, $visibleState, isSubmit: true))->toBe($visibleState);
    expect($cleaner->hiddenPaths($liveSchema, $visibleState, isSubmit: true))->toBe([]);

    // Default OnSubmit policies wait until submit before cascading
    $submitSchema = [
        Group::make('group_c')->prefix('c')->schema([
            TextInput::make('vat')
                ->visibleWhen(Condition::equals('b.tier', 'enterprise'))
                ->clearWhenHidden(ClearWhenHidden::OnSubmit),
            TextInput::make('country'),
        ]),
        Group::make('group_b')
            ->prefix('b')
            ->visibleWhen(Condition::equals('a.mode', 'business'))
            ->schema([
                TextInput::make('tier')->clearWhenHidden(ClearWhenHidden::OnSubmit),
            ]),
        Group::make('group_a')->prefix('a')->schema([
            TextInput::make('mode'),
        ]),
    ];

    expect($cleaner->clean($submitSchema, $hiddenState, isSubmit: false))->toBe($hiddenState);
    expect($cleaner->hiddenPaths($submitSchema, $hiddenState, isSubmit: false))->toBe([]);
    expect($cleaner->clean($submitSchema, $hiddenState, isSubmit: true))->toBe($expectedCleaned);
    expect($cleaner->hiddenPaths($submitSchema, $hiddenState, isSubmit: true))->toBe(['b', 'b.tier', 'c.vat']);
});

it('cascades sibling prefixed groups and parent frame paths inside repeaters', function (): void {
    $cleaner = new HiddenStateCleaner;
    $schema = [
        Group::make('outer_a')->prefix('group_a')->schema([
            TextInput::make('flag'),
        ]),
        Repeater::make('items')->schema([
            Group::make('row_b')->prefix('group_b')->schema([
                TextInput::make('note')
                    ->visibleWhen(Condition::equals('$.group_a.toggle', 'yes'))
                    ->clearWhenHidden(ClearWhenHidden::OnHidden),
                TextInput::make('parent_note')
                    ->visibleWhen(Condition::equals('../group_a.flag', 'enabled'))
                    ->clearWhenHidden(ClearWhenHidden::OnHidden),
                TextInput::make('cascade_note')
                    ->visibleWhen(Condition::filled('$.group_b.note'))
                    ->clearWhenHidden(ClearWhenHidden::OnHidden),
            ]),
            Group::make('row_a')
                ->prefix('group_a')
                ->visibleWhen(Condition::equals('../group_a.flag', 'enabled'))
                ->clearWhenHidden(ClearWhenHidden::OnHidden)
                ->schema([
                    TextInput::make('toggle')->clearWhenHidden(ClearWhenHidden::OnHidden),
                ]),
        ]),
    ];

    // Row-level sibling cascade when parent flag is enabled
    $enabledState = [
        'group_a' => ['flag' => 'enabled'],
        'items' => [
            [
                'group_a' => ['toggle' => 'no'],
                'group_b' => [
                    'note' => 'drop-note-0',
                    'parent_note' => 'keep-parent-0',
                    'cascade_note' => 'drop-cascade-0',
                ],
            ],
            [
                'group_a' => ['toggle' => 'yes'],
                'group_b' => [
                    'note' => 'keep-note-1',
                    'parent_note' => 'keep-parent-1',
                    'cascade_note' => 'keep-cascade-1',
                ],
            ],
        ],
    ];

    $enabledCleaned = $cleaner->clean($schema, $enabledState, isSubmit: false);
    expect($enabledCleaned['items'][0])->toBe([
        'group_a' => ['toggle' => 'no'],
        'group_b' => ['parent_note' => 'keep-parent-0'],
    ]);
    expect($enabledCleaned['items'][1])->toBe([
        'group_a' => ['toggle' => 'yes'],
        'group_b' => [
            'note' => 'keep-note-1',
            'parent_note' => 'keep-parent-1',
            'cascade_note' => 'keep-cascade-1',
        ],
    ]);
    expect($cleaner->hiddenPaths($schema, $enabledState, isSubmit: false))->toBe([
        'items.0.group_b.note',
        'items.0.group_b.cascade_note',
    ]);

    // Parent ../group_a.flag hides row group_a, cascading to $.group_b.note and $.group_b.cascade_note
    $disabledState = [
        'group_a' => ['flag' => 'disabled'],
        'items' => [
            [
                'group_a' => ['toggle' => 'yes'],
                'group_b' => [
                    'note' => 'drop-note',
                    'parent_note' => 'drop-parent',
                    'cascade_note' => 'drop-cascade',
                ],
            ],
        ],
    ];

    expect($cleaner->clean($schema, $disabledState, isSubmit: false))->toBe([
        'group_a' => ['flag' => 'disabled'],
        'items' => [
            ['group_b' => []],
        ],
    ]);
    expect($cleaner->hiddenPaths($schema, $disabledState, isSubmit: false))->toBe([
        'items.0.group_b.parent_note',
        'items.0.group_a',
        'items.0.group_a.toggle',
        'items.0.group_b.note',
        'items.0.group_b.cascade_note',
    ]);
});

it('keeps canEdit(false) restoration authoritative from originalState across cascade passes', function (): void {
    $cleaner = new HiddenStateCleaner;
    $hiddenGroupSchema = [
        Group::make('group_c')->prefix('c')->schema([
            TextInput::make('vat')
                ->visibleWhen(Condition::equals('b.tier', 'enterprise'))
                ->clearWhenHidden(ClearWhenHidden::OnHidden),
            TextInput::make('locked_ref')
                ->canEdit(false)
                ->visibleWhen(Condition::equals('b.tier', 'enterprise'))
                ->clearWhenHidden(ClearWhenHidden::OnHidden),
        ]),
        Group::make('group_b')
            ->prefix('b')
            ->visibleWhen(Condition::equals('a.mode', 'business'))
            ->clearWhenHidden(ClearWhenHidden::OnHidden)
            ->schema([
                TextInput::make('tier')->clearWhenHidden(ClearWhenHidden::OnHidden),
                TextInput::make('locked_code')->canEdit(false),
            ]),
        Group::make('group_a')->prefix('a')->schema([
            TextInput::make('mode'),
        ]),
    ];

    $state = [
        'a' => ['mode' => 'personal'],
        'b' => ['tier' => 'enterprise', 'locked_code' => 'TAMPERED'],
        'c' => ['vat' => 'GB123', 'locked_ref' => 'HACKED'],
    ];

    $original = [
        'b' => ['locked_code' => 'ORIG-LOCKED'],
        'c' => ['locked_ref' => 'REF-99'],
    ];

    $expected = [
        'a' => ['mode' => 'personal'],
        'b' => ['locked_code' => 'ORIG-LOCKED'],
        'c' => ['locked_ref' => 'REF-99'],
    ];

    $liveCleaned = $cleaner->clean($hiddenGroupSchema, $state, originalState: $original, isSubmit: false);
    ksort($liveCleaned);
    expect($liveCleaned)->toBe($expected);

    $submitCleaned = $cleaner->clean($hiddenGroupSchema, $state, originalState: $original, isSubmit: true);
    ksort($submitCleaned);
    expect($submitCleaned)->toBe($expected);

    // Restoring a non-editable upstream group also cascades into downstream visibility
    $lockedGroupSchema = [
        Group::make('group_c')->prefix('c')->schema([
            TextInput::make('vat')
                ->visibleWhen(Condition::equals('b.tier', 'enterprise'))
                ->clearWhenHidden(ClearWhenHidden::OnHidden),
        ]),
        Group::make('group_b')->prefix('b')->canEdit(false)->schema([
            TextInput::make('tier'),
        ]),
        Group::make('group_a')->prefix('a')->schema([
            TextInput::make('mode'),
        ]),
    ];

    $tamperedUpstream = [
        'a' => ['mode' => 'business'],
        'b' => ['tier' => 'enterprise'],
        'c' => ['vat' => 'GB123'],
    ];
    $originalUpstream = [
        'b' => ['tier' => 'free'],
    ];

    $expectedUpstream = [
        'a' => ['mode' => 'business'],
        'b' => ['tier' => 'free'],
        'c' => [],
    ];

    expect($cleaner->clean($lockedGroupSchema, $tamperedUpstream, originalState: $originalUpstream, isSubmit: false))->toBe($expectedUpstream);
    expect($cleaner->clean($lockedGroupSchema, $tamperedUpstream, originalState: $originalUpstream, isSubmit: true))->toBe($expectedUpstream);
});

it('terminates cleanly on cyclic cross-group visibility conditions', function (): void {
    $cleaner = new HiddenStateCleaner;
    $schema = [
        Group::make('group_a')->prefix('a')->schema([
            TextInput::make('x')
                ->visibleWhen(Condition::empty('b.y'))
                ->clearWhenHidden(ClearWhenHidden::OnHidden),
        ]),
        Group::make('group_b')->prefix('b')->schema([
            TextInput::make('y')
                ->visibleWhen(Condition::empty('a.x'))
                ->clearWhenHidden(ClearWhenHidden::OnHidden),
        ]),
    ];

    $bothFilled = [
        'a' => ['x' => 'foo'],
        'b' => ['y' => 'bar'],
    ];
    expect($cleaner->clean($schema, $bothFilled, isSubmit: false))->toBe(['a' => [], 'b' => []]);
    expect($cleaner->clean($schema, $bothFilled, isSubmit: true))->toBe(['a' => [], 'b' => []]);
    expect($cleaner->hiddenPaths($schema, $bothFilled, isSubmit: false))->toBe(['a.x', 'b.y']);
    expect($cleaner->hiddenPaths($schema, $bothFilled, isSubmit: true))->toBe(['a.x', 'b.y']);

    $oneEmpty = [
        'a' => ['x' => 'foo'],
        'b' => ['y' => ''],
    ];
    expect($cleaner->clean($schema, $oneEmpty, isSubmit: false))->toBe(['a' => ['x' => 'foo'], 'b' => []]);
    expect($cleaner->clean($schema, $oneEmpty, isSubmit: true))->toBe(['a' => ['x' => 'foo'], 'b' => []]);
    expect($cleaner->hiddenPaths($schema, $oneEmpty, isSubmit: false))->toBe(['b.y']);
    expect($cleaner->hiddenPaths($schema, $oneEmpty, isSubmit: true))->toBe(['b.y']);
});

it('preserves downstream values when clearWhenHidden is never', function (): void {
    $cleaner = new HiddenStateCleaner;
    $upstreamNeverSchema = [
        Group::make('group_c')->prefix('c')->schema([
            TextInput::make('vat')
                ->visibleWhen(Condition::equals('b.tier', 'enterprise'))
                ->clearWhenHidden(ClearWhenHidden::OnHidden),
        ]),
        Group::make('group_b')
            ->prefix('b')
            ->visibleWhen(Condition::equals('a.mode', 'business'))
            ->clearWhenHidden(ClearWhenHidden::Never)
            ->schema([
                TextInput::make('tier')->clearWhenHidden(ClearWhenHidden::Never),
            ]),
        Group::make('group_a')->prefix('a')->schema([
            TextInput::make('mode'),
        ]),
    ];

    $state = [
        'a' => ['mode' => 'personal'],
        'b' => ['tier' => 'enterprise'],
        'c' => ['vat' => 'GB123'],
    ];

    expect($cleaner->clean($upstreamNeverSchema, $state, isSubmit: false))->toBe($state);
    expect($cleaner->clean($upstreamNeverSchema, $state, isSubmit: true))->toBe($state);
    expect($cleaner->hiddenPaths($upstreamNeverSchema, $state, isSubmit: false))->toBe([]);
    expect($cleaner->hiddenPaths($upstreamNeverSchema, $state, isSubmit: true))->toBe([]);

    // Downstream Never is also preserved even when upstream clears
    $downstreamNeverSchema = [
        Group::make('group_c')->prefix('c')->schema([
            TextInput::make('vat')
                ->visibleWhen(Condition::equals('b.tier', 'enterprise'))
                ->clearWhenHidden(ClearWhenHidden::Never),
        ]),
        Group::make('group_b')
            ->prefix('b')
            ->visibleWhen(Condition::equals('a.mode', 'business'))
            ->clearWhenHidden(ClearWhenHidden::OnHidden)
            ->schema([
                TextInput::make('tier')->clearWhenHidden(ClearWhenHidden::OnHidden),
            ]),
        Group::make('group_a')->prefix('a')->schema([
            TextInput::make('mode'),
        ]),
    ];

    $expected = [
        'a' => ['mode' => 'personal'],
        'c' => ['vat' => 'GB123'],
    ];
    expect($cleaner->clean($downstreamNeverSchema, $state, isSubmit: false))->toBe($expected);
    expect($cleaner->clean($downstreamNeverSchema, $state, isSubmit: true))->toBe($expected);
    expect($cleaner->hiddenPaths($downstreamNeverSchema, $state, isSubmit: false))->toBe(['b', 'b.tier']);
    expect($cleaner->hiddenPaths($downstreamNeverSchema, $state, isSubmit: true))->toBe(['b', 'b.tier']);
});
