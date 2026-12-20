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
