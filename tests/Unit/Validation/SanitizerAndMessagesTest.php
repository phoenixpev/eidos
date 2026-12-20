<?php

declare(strict_types=1);

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\Combobox;
use Eidos\Forms\Fields\CurrencyInput;
use Eidos\Forms\Fields\DatePicker;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\DateTimePicker;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TagInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Support\Sanitizer;
use Eidos\Forms\Tests\Fixtures\Support\CustomPrefixSanitizer;
use Eidos\Forms\Validation\FormValidator;
use Eidos\Forms\Validation\MessageResolver;
use Eidos\Forms\Validation\RuleCompiler;
use Illuminate\Validation\Rule;

it('applies all eight built-in sanitizers, invokable classes, and closures in declared order', function (): void {
    $sanitizer = new Sanitizer;

    expect($sanitizer->sanitizeValue('  HeLLo   <b>World</b>  ', ['strip_tags', 'squish', 'lowercase']))
        ->toBe('hello world');
    expect($sanitizer->sanitizeValue('  abc  ', ['trim', 'uppercase']))->toBe('ABC');
    expect($sanitizer->sanitizeValue('+1 (555) 123-4567', ['digits_only']))->toBe('15551234567');
    expect($sanitizer->sanitizeValue('   ', ['trim', 'null_if_empty']))->toBeNull();
    expect($sanitizer->sanitizeValue('non-empty', ['null_if_empty']))->toBe('non-empty');
    expect($sanitizer->sanitizeValue('true', ['boolean']))->toBeTrue();
    expect($sanitizer->sanitizeValue('0', ['boolean']))->toBeFalse();
    expect($sanitizer->sanitizeValue(null, ['boolean']))->toBeNull();

    // Non-string inputs must not crash built-in string sanitizers like trim.
    expect($sanitizer->sanitizeValue(42, ['trim', 'lowercase', 'uppercase', 'squish', 'strip_tags', 'digits_only']))
        ->toBe(42);

    // Invokable class and closure order.
    $result = $sanitizer->sanitizeValue('  Code  ', [
        'trim',
        'lowercase',
        CustomPrefixSanitizer::class,
        static fn (mixed $v): string => is_string($v) ? $v.'_end' : '',
    ]);
    expect($result)->toBe('pre_code_end');

    // Wildcard repeater sanitization.
    $payload = $sanitizer->sanitizePayload(
        ['items' => [['code' => '  ab-12  '], ['code' => '  cd-34  ']]],
        ['items.*.code' => ['trim', 'uppercase', 'digits_only']],
    );
    expect($payload)->toBe(['items' => [['code' => '12'], ['code' => '34']]]);
});

it('throws on unknown sanitizer strings or non-invokable classes', function (): void {
    $sanitizer = new Sanitizer;

    expect(static fn () => $sanitizer->sanitizeValue('x', ['definitely_not_a_sanitizer']))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => $sanitizer->sanitizeValue('x', [stdClass::class]))
        ->toThrow(InvalidArgumentException::class);
});

it('enforces 4-level validation message precedence', function (): void {
    $translator = app('translator');
    $translator->addLines([
        'forms.prec-form.fields.alpha.messages.required' => 'Lang alpha required',
        'forms.prec-form.fields.beta.messages.required' => 'Lang beta required',
        'forms.prec-form.fields.gamma.messages.required' => 'Lang gamma required',
    ], app()->getLocale());

    $fields = [
        'alpha' => TextInput::make('alpha')->required()->validationMessages(['required' => 'Field alpha required']),
        'beta' => TextInput::make('beta')->required(),
        'gamma' => TextInput::make('gamma')->required(),
        'delta' => TextInput::make('delta')->required(),
    ];

    $resolver = new MessageResolver($translator);
    $resolved = $resolver->resolveMessages(
        formId: 'prec-form',
        fields: $fields,
        formMessages: [
            'alpha.required' => 'Form alpha required',
            'beta.required' => 'Form beta required',
        ],
    );

    expect($resolved['alpha.required'])->toBe('Field alpha required'); // Level 1 overrides 2 & 3
    expect($resolved['beta.required'])->toBe('Form beta required');   // Level 2 overrides 3
    expect($resolved['gamma.required'])->toBe('Lang gamma required'); // Level 3 overrides 4
    expect($resolved)->not->toHaveKey('delta.required');              // Level 4 falls back to validation.php

    $validator = new FormValidator;
    $result = $validator->validate(
        nodes: array_values($fields),
        data: [],
        formId: 'prec-form',
        formMessages: [
            'alpha.required' => 'Form alpha required',
            'beta.required' => 'Form beta required',
        ],
    );

    expect($result['valid'])->toBeFalse();
    expect($result['errors']['alpha'])->toBe(['Field alpha required']);
    expect($result['errors']['beta'])->toBe(['Form beta required']);
    expect($result['errors']['gamma'])->toBe(['Lang gamma required']);
    expect($result['errors']['delta'][0])->toContain('required');
});

it('runs sanitizers strictly before validation rules and supports bail and forceAllRules', function (): void {
    $compiler = new RuleCompiler;
    $schema = [
        TextInput::make('email')
            ->sanitize(['trim', 'lowercase', 'null_if_empty'])
            ->email()
            ->required(),
        TextInput::make('code')
            ->rules(['min:5', 'alpha'])
            ->bail(),
        TextInput::make('strict_code')
            ->rules(['min:5', 'alpha'])
            ->forceAllRules(),
        TextInput::make('toggle'),
        TextInput::make('conditional_req')
            ->requiredWhen(Condition::equals('toggle', 'yes')),
        TextInput::make('hidden_req')
            ->required()
            ->visibleWhen(Condition::equals('toggle', 'never_shown')),
    ];

    $compiled = $compiler->compile(
        nodes: $schema,
        state: ['toggle' => 'yes'],
        formId: 'compiler-test',
        bailByDefault: true,
    );

    expect($compiled['rules']['code'][0])->toBe('bail');
    expect($compiled['rules']['strict_code'])->not->toContain('bail');
    expect($compiled['rules']['conditional_req'])->toContain('required');
    expect($compiled['rules'])->not->toHaveKey('hidden_req');

    $validator = new FormValidator;
    $valid = $validator->validate($schema, [
        'email' => '  USER@EXAMPLE.COM  ',
        'code' => '12',
        'strict_code' => '12',
        'toggle' => 'yes',
        'conditional_req' => 'filled',
    ], 'compiler-test');

    expect($valid['data']['email'])->toBe('user@example.com');
    expect($valid['errors']['code'])->toHaveCount(1); // bailed on first failure (min:5)
    expect($valid['errors']['strict_code'])->toHaveCount(2); // both min:5 and alpha reported

    $emptyAfterSanitize = $validator->validate($schema, [
        'email' => '   ',
        'code' => 'abcde',
        'strict_code' => 'abcde',
        'toggle' => 'yes',
        'conditional_req' => 'ok',
    ], 'compiler-test');

    expect($emptyAfterSanitize['data']['email'])->toBeNull();
    expect($emptyAfterSanitize['errors'])->toHaveKey('email');
});

it('compiles repeater rules and retains composite container + child errors when scoped via onlyKeys', function (): void {
    $validator = new FormValidator;
    $schema = [
        TextInput::make('other')->required(),
        Repeater::make('items')->minItems(2)->schema([
            TextInput::make('qty')->rules(['integer', 'min:1'])->required(),
        ]),
    ];

    $result = $validator->validate(
        nodes: $schema,
        data: ['items' => [['qty' => 0]]],
        formId: 'rep-val',
        onlyKeys: ['items'],
    );

    expect($result['valid'])->toBeFalse();
    expect($result['errors'])->toHaveKey('items');
    expect($result['errors'])->toHaveKey('items.0.qty');
    expect($result['errors'])->not->toHaveKey('other');
});

it('prepends nullable to optional non-text fields and skips nullable when required or conditionally required', function (Closure $factory, string $expectedRule): void {
    $optionalField = $factory();
    $optionalRules = $optionalField->getRules(['flag' => '0']);
    expect($optionalRules[0])->toBe('nullable');
    if ($expectedRule !== '') {
        expect($optionalRules)->toContain($expectedRule);
    }

    $validator = new FormValidator;
    $nullResult = $validator->validate(
        nodes: [$optionalField],
        data: [$optionalField->getName() => null],
        formId: 'nullable-parity',
    );
    expect($nullResult['valid'])->toBeTrue();

    // Negative modifiers must NOT prepend 'nullable'.
    $requiredField = $factory()->required();
    expect($requiredField->getRules(['flag' => '0']))->not->toContain('nullable');

    $rulesRequiredField = $factory()->rules(['required']);
    expect($rulesRequiredField->getRules(['flag' => '0']))->not->toContain('nullable');

    $rulesRequiredIfField = $factory()->rules(['required_if:flag,1']);
    expect($rulesRequiredIfField->getRules(['flag' => '0']))->not->toContain('nullable');
    $requiredIfFail = $validator->validate(
        nodes: [TextInput::make('flag'), $rulesRequiredIfField],
        data: ['flag' => '1', $rulesRequiredIfField->getName() => null],
        formId: 'nullable-parity',
    );
    expect($requiredIfFail['valid'])->toBeFalse();
    expect($requiredIfFail['errors'])->toHaveKey($rulesRequiredIfField->getName());

    $ruleObjectRequiredIfField = $factory()->rules([Rule::requiredIf(true)]);
    expect($ruleObjectRequiredIfField->getRules(['flag' => '0']))->not->toContain('nullable');
    $ruleObjectFail = $validator->validate(
        nodes: [$ruleObjectRequiredIfField],
        data: [$ruleObjectRequiredIfField->getName() => null],
        formId: 'nullable-parity',
    );
    expect($ruleObjectFail['valid'])->toBeFalse();
    expect($ruleObjectFail['errors'])->toHaveKey($ruleObjectRequiredIfField->getName());
})->with([
    'NumberInput' => [static fn () => NumberInput::make('amount'), 'numeric'],
    'NumberInput integer' => [static fn () => NumberInput::make('count')->integer(), 'integer'],
    'CurrencyInput' => [static fn () => CurrencyInput::make('price'), 'numeric'],
    'DatePicker' => [static fn () => DatePicker::make('due_date'), 'date'],
    'DateTimePicker' => [static fn () => DateTimePicker::make('meeting_at'), 'date'],
    'DateRangePicker' => [static fn () => DateRangePicker::make('period'), 'array'],
    'MultiSelect' => [static fn () => MultiSelect::make('roles')->options(['a' => 'A', 'b' => 'B']), 'array'],
    'CheckboxGroup' => [static fn () => CheckboxGroup::make('scopes')->options(['a' => 'A', 'b' => 'B']), 'array'],
    'TagInput' => [static fn () => TagInput::make('tags'), 'array'],
    'FileUpload multiple' => [static fn () => FileUpload::make('files')->multiple(), 'array'],
    'Combobox multiple' => [static fn () => Combobox::make('assignees')->multiple(), 'array'],
    'Select static options' => [static fn () => Select::make('status')->options(['open' => 'Open', 'closed' => 'Closed']), ''],
]);
