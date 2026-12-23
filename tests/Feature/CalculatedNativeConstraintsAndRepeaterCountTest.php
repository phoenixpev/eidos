<?php

declare(strict_types=1);

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Conditions\ConditionEvaluator;
use Eidos\Forms\Conditions\ConditionScope;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\ProvidesNativeConstraints;
use Eidos\Forms\Engine\EvaluationContext;
use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\Calculated;
use Eidos\Forms\Fields\DatePicker;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Fields\Toggle;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Formulas\DisplayFormat;
use Eidos\Forms\Formulas\FormulaEvaluator;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Logic\LookupTable;
use Eidos\Forms\Logic\NativeConstraintMode;
use Eidos\Forms\Logic\RepeaterCountValidator;
use Eidos\Forms\Logic\ShrinkBehavior;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\FormLinter;
use Eidos\Forms\Support\NullTenantResolver;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Validation\FormValidator;
use Eidos\Forms\Validation\NativeConstraintCompiler;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Rules\RequiredIf;

final readonly class E10CalcOrderDto
{
    public function __construct(
        public int|float $price,
        public int|float $qty,
        public float $total,
        public ?float $unsaved_double = null,
        public ?float $secret_margin = null,
    ) {}
}

final class E10CalcOrderForm extends AbstractForm
{
    public static ?E10CalcOrderDto $lastDto = null;

    public static function reset(): void
    {
        self::$lastDto = null;
    }

    public function id(): string
    {
        return 'e10-calc-order';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/e10-calc-order', 'POST')
            ->dto(E10CalcOrderDto::class)
            ->lookupTable('tier_rates', LookupTable::map(['pro' => 0.1, 'vip' => 0.2], default: 0.0))
            ->lookupTable('internal_margin', LookupTable::ranges([
                [0, 0.05],
                [100, 0.15],
            ], default: 0.0, serverOnly: true));
    }

    public function schema(): array
    {
        return [
            TextInput::make('tier')->label('Tier'),
            NumberInput::make('price')->label('Price')->required()->min(0),
            NumberInput::make('qty')->label('Qty')->required()->integer()->min(1),
            Calculated::make('total')
                ->label('Total')
                ->formula('price * qty * (1 - lookup("tier_rates", tier))')
                ->format(DisplayFormat::number(2, prefix: '$', locale: 'en-US'))
                ->emptyDisplay('N/A')
                ->announce('off')
                ->saved(true),
            Calculated::make('unsaved_double')
                ->label('Unsaved Double')
                ->formula('price * 2')
                ->saved(false),
            Calculated::make('secret_margin')
                ->label('Secret Margin')
                ->formula('lookup_range("internal_margin", price * qty)')
                ->serverOnly(true)
                ->saved(true),
        ];
    }

    public function handle(mixed $data): mixed
    {
        if ($data instanceof E10CalcOrderDto) {
            self::$lastDto = $data;
        }

        return FormSubmissionResult::stayAndRehydrate(message: 'Order processed.');
    }
}

final class E10CalcCustomNativeRule implements ProvidesNativeConstraints, ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! str_starts_with($value, 'ACME-')) {
            $fail("The {$attribute} must start with ACME-.");
        }
    }

    /**
     * @return array<string, string|int|float|bool>
     */
    public function nativeConstraints(FieldContract $field): array
    {
        return [
            'pattern' => 'ACME-[0-9]{4}',
            'maxlength' => 9,
            'inputmode' => 'text',
        ];
    }
}

final class E10CalcNativeHintsForm extends AbstractForm
{
    public static NativeConstraintMode $mode = NativeConstraintMode::Hints;

    public function id(): string
    {
        return 'e10-calc-native-hints';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/e10-calc-native-hints', 'POST')
            ->nativeConstraints(self::$mode);
    }

    public function schema(): array
    {
        return [
            TextInput::make('sku')
                ->label('SKU')
                ->rule(new E10CalcCustomNativeRule)
                ->nativeConstraints(maxlength: 12, enterkeyhint: 'next', except: ['inputmode']),
            TextInput::make('email')->label('Email')->rules('required|email'),
            TextInput::make('no_hints')
                ->label('No Hints')
                ->rules('required|min:5|max:20')
                ->nativeConstraints(mode: NativeConstraintMode::Off, type: 'search', enterkeyhint: 'search', except: ['autocomplete']),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return null;
    }
}

final class E10CalcRedactedRegexForm extends AbstractForm
{
    public function id(): string
    {
        return 'e10-calc-redacted-regex';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/e10-calc-redacted-regex', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('tax_code')
                ->label('Tax Code')
                ->redacted()
                ->rule('regex:/^[A-Z0-9]{9}$/'),
            TextInput::make('public_code')
                ->label('Public Code')
                ->rule('regex:/^[A-Z0-9]{9}$/'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return null;
    }
}

final class E10CalcRepeaterCountForm extends AbstractForm
{
    public function id(): string
    {
        return 'e10-calc-repeater-count';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/e10-calc-repeater-count', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('has_guests')->label('Has Guests'),
            NumberInput::make('guest_count')
                ->label('Guest Count')
                ->integer()
                ->visibleWhen(Condition::equals('has_guests', 'yes')),
            Repeater::make('guests')
                ->minItems(1)
                ->maxItems(4)
                ->countFrom('guest_count', ShrinkBehavior::ConfirmIfFilled, 600)
                ->schema([
                    TextInput::make('name')->label('Name')->required(),
                ]),
            Toggle::make('show_notes')->label('Show Notes'),
            NumberInput::make('note_count')->label('Note Count')->integer(),
            Repeater::make('notes')
                ->minItems(0)
                ->countFrom('note_count', ShrinkBehavior::Silent, 250)
                ->visibleWhen(Condition::isTrue('show_notes'))
                ->schema([
                    TextInput::make('body')->label('Body'),
                ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return FormSubmissionResult::stayAndRehydrate(message: 'Saved.');
    }
}

final class E10CalcDualVersionForm extends AbstractForm
{
    public function id(): string
    {
        return 'e10-calc-dual-version';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/e10-calc-dual-version', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return null;
    }
}

/**
 * @param  array<string, mixed>  $payload
 * @param  array<string, string>  $headers
 */
function e10CalcRequest(
    ?TestUser $user = null,
    string $method = 'GET',
    string $uri = '/e10-calc',
    array $payload = [],
    array $headers = [],
    bool $json = false,
): Request {
    $server = [];
    if ($json) {
        $server['CONTENT_TYPE'] = 'application/json';
        $server['HTTP_ACCEPT'] = 'application/json';
    }
    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    if ($json) {
        $request = Request::create(
            $uri,
            $method,
            [],
            [],
            [],
            $server,
            json_encode($payload, JSON_THROW_ON_ERROR),
        );
    } else {
        $request = Request::create($uri, $method, $payload, [], [], $server);
    }

    $session = new Store('test', new ArraySessionHandler(120), 'sess_e10_calc_'.($user !== null ? (string) $user->id : 'guest'));
    $session->start();
    $request->setLaravelSession($session);

    if ($user !== null) {
        $request->setUserResolver(static fn (): TestUser => $user);
    }

    return $request;
}

/**
 * @param  array<string, mixed>  $schema
 * @return array<string, mixed>|null
 */
function e10CalcFindNode(array $schema, string $name): ?array
{
    foreach ($schema as $node) {
        if (! is_array($node)) {
            continue;
        }
        if (($node['name'] ?? null) === $name) {
            /** @var array<string, mixed> $node */
            return $node;
        }
        if (isset($node['children']) && is_array($node['children'])) {
            $nested = e10CalcFindNode($node['children'], $name);
            if ($nested !== null) {
                return $nested;
            }
        }
    }

    return null;
}

beforeEach(function (): void {
    config()->set('form-builder.tenancy.resolver', NullTenantResolver::class);
    config()->set('form-builder.tenancy.strict', false);
    config()->set('form-builder.logic.engine_version', 2);

    E10CalcOrderForm::reset();
    E10CalcNativeHintsForm::$mode = NativeConstraintMode::Hints;

    FormBuilder::resolveTenantUsing(null);
    FormBuilder::register(E10CalcOrderForm::class);
    FormBuilder::register(E10CalcNativeHintsForm::class);
    FormBuilder::register(E10CalcRedactedRegexForm::class);
    FormBuilder::register(E10CalcRepeaterCountForm::class);
    FormBuilder::register(E10CalcDualVersionForm::class);
});

afterEach(function (): void {
    config()->set('form-builder.logic.engine_version', 2);
    FormBuilder::resolveTenantUsing(null);
});

it('evaluates LookupTable map and ranges accurately, rejects invalid order with E_TABLE_ORDER, and omits serverOnly tables from schema', function (): void {
    $map = LookupTable::map(['us' => 'United States', 'ca' => 'Canada', 42 => 'answer'], default: 'Other');
    expect($map->lookup('us'))->toBe('United States');
    expect($map->lookup(42))->toBe('answer');
    expect($map->lookup('zz'))->toBe('Other');
    expect($map->lookup('zz', 'Fallback', true))->toBe('Fallback');
    expect($map->lookup(null))->toBe('Other');
    expect(LookupTable::fromArray('countries', $map->toSchemaArray())->lookup('ca'))->toBe('Canada');

    $ranges = LookupTable::ranges([[0, 'tier-0'], [100, 'tier-1'], [500, 'tier-2']], default: 'none');
    expect($ranges->lookupRange(-1))->toBe('none');
    expect($ranges->lookupRange(0))->toBe('tier-0');
    expect($ranges->lookupRange(250))->toBe('tier-1');
    expect($ranges->lookupRange(500))->toBe('tier-2');
    expect($ranges->lookupRange(9999))->toBe('tier-2');
    expect($ranges->lookupRange('not-a-number'))->toBe('none');
    expect(LookupTable::fromArray('tiers', $ranges->toSchemaArray())->lookupRange(100))->toBe('tier-1');

    foreach ([
        [[100, 'a'], [50, 'b']],
        [[100, 'a'], [100, 'b']],
        [['bad', 'a']],
        [[INF, 'a']],
    ] as $invalidEntries) {
        try {
            LookupTable::ranges($invalidEntries, name: 'bad_tiers');
            $this->fail('Expected FormulaException with E_TABLE_ORDER.');
        } catch (FormulaException $e) {
            expect($e->parityErrorCode)->toBe('E_TABLE_ORDER');
        }
    }

    $schema = (new SchemaSerializer)->serialize(new E10CalcOrderForm, e10CalcRequest());
    expect($schema['lookupTables'])->toHaveKey('tier_rates');
    expect($schema['lookupTables'])->not->toHaveKey('internal_margin');
});

it('discards client-tampered Calculated values, persists saved(true) into DTO, omits saved(false), and respects serverOnly serialization', function (): void {
    /** @var TestUser $user */
    $user = TestUser::query()->create([
        'name' => 'Buyer',
        'email' => 'buyer-calc@example.com',
        'role' => 'user',
    ]);

    $form = new E10CalcOrderForm;
    $schema = (new SchemaSerializer)->serialize($form, e10CalcRequest(user: $user));

    $totalNode = e10CalcFindNode($schema['schema'], 'total');
    $secretNode = e10CalcFindNode($schema['schema'], 'secret_margin');

    expect($totalNode)->not->toBeNull();
    assert(is_array($totalNode));
    expect($totalNode['component'])->toBe('calculated');
    expect($totalNode['readonly'])->toBeTrue();
    expect($totalNode['emptyDisplay'])->toBe('N/A');
    expect($totalNode['announce'])->toBe('off');
    expect($totalNode['formula'])->toBe('price * qty * (1 - lookup("tier_rates", tier))');

    expect($secretNode)->not->toBeNull();
    assert(is_array($secretNode));
    expect($secretNode['serverOnly'])->toBeTrue();
    expect($secretNode['formula'])->toBeNull();

    // Submit tampered Calculated values: server must discard and recompute them authoritatively.
    /** @var string $token */
    $token = $schema['contextToken'];
    $submitRequest = e10CalcRequest(
        user: $user,
        method: 'POST',
        uri: '/e10-calc-order',
        payload: [
            'tier' => 'vip',
            'price' => 50,
            'qty' => 3,
            'total' => 999999,
            'unsaved_double' => 888888,
            'secret_margin' => 777777,
        ],
        headers: ['X-Form-Context-Token' => $token],
        json: true,
    );

    $response = $form->submit($submitRequest);
    expect($response)->toBeInstanceOf(JsonResponse::class);

    // 50 * 3 * (1 - 0.2) = 120.0; internal_margin range [100 => 0.15] => 0.15; unsaved_double omitted from DTO.
    expect(E10CalcOrderForm::$lastDto)->toBeInstanceOf(E10CalcOrderDto::class);
    expect(E10CalcOrderForm::$lastDto?->total)->toBe(120.0);
    expect(E10CalcOrderForm::$lastDto?->secret_margin)->toBe(0.15);
    expect(E10CalcOrderForm::$lastDto?->unsaved_double)->toBeNull();

    /** @var JsonResponse $response */
    $body = $response->getData(true);
    expect((float) $body['meta']['calculated']['total'])->toBe(120.0);
    expect((float) $body['meta']['calculated']['secret_margin'])->toBe(0.15);
});

it('formats Calculated values via DisplayFormat using LocaleData across number, currency-style prefix/suffix, percent, date, and text', function (): void {
    expect(DisplayFormat::number(2, prefix: '$', locale: 'en-US')->format(1234.565))->toBe('$1,234.57');
    expect(DisplayFormat::number(2, prefix: '€', locale: 'de-DE')->format(1234.56))->toBe('€1.234,56');
    expect(DisplayFormat::number(2, suffix: ' €', locale: 'fr-FR')->format(1234.56))->toBe("1\u{202F}234,56 €");
    expect(DisplayFormat::number(2, locale: 'hi-IN')->format(123456.78))->toBe('1,23,456.78');
    expect(DisplayFormat::percent(1, locale: 'en-US')->format(0.125))->toBe('12.5%');
    expect(DisplayFormat::date('dd MMM yyyy', locale: 'de-DE')->format('2026-03-15'))->toBe('15 Mär 2026');
    expect(DisplayFormat::text()->format(42))->toBe('42');
    expect(DisplayFormat::text()->format(true))->toBe('true');
    expect(DisplayFormat::text()->format(null))->toBeNull();

    FormBuilder::test(E10CalcOrderForm::class)
        ->fill(['tier' => 'pro', 'price' => 100, 'qty' => 2])
        ->assertCalculated('total', 180.0)
        ->assertCalculatedDisplay('total', '$180.00');
});

it('forbids validation rule methods on Calculated fields with LogicException', function (Closure $invoke): void {
    $field = Calculated::make('total')->formula('1 + 1');

    expect(static fn () => $invoke($field))->toThrow(LogicException::class);
    expect($field->getRules([]))->toBe([]);
})->with([
    'rules' => [static fn (Calculated $f): Calculated => $f->rules('required|numeric')],
    'rule' => [static fn (Calculated $f): Calculated => $f->rule('numeric')],
    'required' => [static fn (Calculated $f): Calculated => $f->required()],
    'nullable' => [static fn (Calculated $f): Calculated => $f->nullable()],
]);

it('compiles the full NativeConstraintCompiler mapping table dataset', function (
    Closure $makeField,
    array $expected,
    bool $isMultipleFile = false,
): void {
    $compiler = new NativeConstraintCompiler;
    $nowMs = (int) (strtotime('2026-06-15T12:00:00Z') * 1000);

    $actual = $compiler->compile(
        field: $makeField(),
        mode: NativeConstraintMode::Hints,
        autocompleteHeuristics: true,
        timezone: 'UTC',
        nowMs: $nowMs,
        explicit: $makeField()->getNativeConstraints(),
        except: $makeField()->getNativeConstraintsExcept(),
        isMultipleFile: $isMultipleFile,
    );

    expect($actual)->toBe($expected);
})->with([
    'required + minlength + maxlength' => [
        static fn (): FieldContract => TextInput::make('code')->rules('required|min:3|max:20'),
        ['maxlength' => 20, 'minlength' => 3, 'required' => true],
    ],
    'accepted' => [
        static fn (): FieldContract => TextInput::make('terms')->rule('accepted'),
        ['required' => true],
    ],
    'RequiredIf(true)' => [
        static fn (): FieldContract => TextInput::make('reason')->rule(new RequiredIf(true)),
        ['required' => true],
    ],
    'integer + min + max' => [
        static fn (): FieldContract => NumberInput::make('age')->integer()->min(18)->max(99),
        ['inputmode' => 'numeric', 'max' => 99, 'min' => 18, 'step' => 1],
    ],
    'numeric + between' => [
        static fn (): FieldContract => NumberInput::make('ratio')->rules('numeric|between:1,9.5'),
        ['inputmode' => 'decimal', 'max' => 9.5, 'min' => 1, 'step' => 'any'],
    ],
    'decimal:2' => [
        static fn (): FieldContract => NumberInput::make('amount')->rule('decimal:2'),
        ['inputmode' => 'decimal', 'step' => 0.01],
    ],
    'decimal:0,3' => [
        static fn (): FieldContract => NumberInput::make('weight')->rule('decimal:0,3'),
        ['inputmode' => 'decimal', 'step' => 0.001],
    ],
    'numeric size:7' => [
        static fn (): FieldContract => NumberInput::make('lucky')->rule('size:7'),
        ['inputmode' => 'decimal', 'max' => 7, 'min' => 7, 'step' => 'any'],
    ],
    'string between' => [
        static fn (): FieldContract => TextInput::make('handle')->rules('string|between:2,8'),
        ['maxlength' => 8, 'minlength' => 2],
    ],
    'string size:5' => [
        static fn (): FieldContract => TextInput::make('pin')->rules('string|size:5'),
        ['maxlength' => 5, 'minlength' => 5],
    ],
    'digits:4' => [
        static fn (): FieldContract => TextInput::make('year')->rule('digits:4'),
        ['inputmode' => 'numeric', 'maxlength' => 4, 'minlength' => 4, 'pattern' => '[0-9]{4}'],
    ],
    'digits_between:4,6' => [
        static fn (): FieldContract => TextInput::make('zip_pin')->rule('digits_between:4,6'),
        ['inputmode' => 'numeric', 'maxlength' => 6, 'minlength' => 4, 'pattern' => '[0-9]{4,6}'],
    ],
    'email' => [
        static fn (): FieldContract => TextInput::make('email')->rule('email'),
        ['autocomplete' => 'email', 'inputmode' => 'email', 'spellcheck' => false, 'type' => 'email'],
    ],
    'url' => [
        static fn (): FieldContract => TextInput::make('website')->rule('url'),
        ['inputmode' => 'url', 'type' => 'url'],
    ],
    'alpha:ascii' => [
        static fn (): FieldContract => TextInput::make('letters')->rule('alpha:ascii'),
        ['pattern' => '[a-zA-Z]+'],
    ],
    'alpha_num:ascii' => [
        static fn (): FieldContract => TextInput::make('alnum')->rule('alpha_num:ascii'),
        ['pattern' => '[a-zA-Z0-9]+'],
    ],
    'alpha_dash:ascii' => [
        static fn (): FieldContract => TextInput::make('slug')->rule('alpha_dash:ascii'),
        ['pattern' => '[a-zA-Z0-9_\-]+'],
    ],
    'anchored regex' => [
        static fn (): FieldContract => TextInput::make('plate')->rule('regex:/^[A-Z]{3}$/'),
        ['pattern' => '[A-Z]{3}'],
    ],
    'uuid' => [
        static fn (): FieldContract => TextInput::make('external_id')->rule('uuid'),
        [
            'maxlength' => 36,
            'pattern' => '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$',
            'spellcheck' => false,
        ],
    ],
    'ulid' => [
        static fn (): FieldContract => TextInput::make('record_ulid')->rule('ulid'),
        [
            'maxlength' => 26,
            'pattern' => '^[0-7][0-9A-HJKMNP-TV-Z]{25}$',
            'spellcheck' => false,
        ],
    ],
    'date after + before_or_equal' => [
        static fn (): FieldContract => DatePicker::make('window')->rules('after:2026-06-10|before_or_equal:2026-06-20'),
        ['max' => '2026-06-20', 'min' => '2026-06-11'],
    ],
    'date after_or_equal:today + before:tomorrow' => [
        static fn (): FieldContract => DatePicker::make('due')->rules('after_or_equal:today|before:tomorrow'),
        ['max' => '2026-06-15', 'min' => '2026-06-15'],
    ],
    'file mimes + image + mimetypes' => [
        static fn (): FieldContract => FileUpload::make('doc')->rules('mimes:pdf,png|mimetypes:application/pdf|image'),
        ['accept' => '.pdf,.png,application/pdf,image/*'],
    ],
    'file rule object' => [
        static fn (): FieldContract => FileUpload::make('attachment')->rule(File::types(['pdf'])->max(2048)),
        ['accept' => '.pdf', 'maxFileSizeKb' => 2048],
    ],
    'multiple file array|max:5' => [
        static fn (): FieldContract => FileUpload::make('gallery')->multiple()->rules('array|max:5'),
        ['maxFiles' => 5],
        true,
    ],
    'password + confirmed + Password::min(12)' => [
        static fn (): FieldContract => PasswordInput::make('password')->rules(['confirmed', Password::min(12)]),
        ['autocomplete' => 'new-password', 'minlength' => 12],
    ],
    'enterkeyhint' => [
        static fn (): FieldContract => TextInput::make('q')->enterKeyHint('search'),
        ['enterkeyhint' => 'search'],
    ],
]);

it('applies NativeConstraintCompiler precedence, except, NativeConstraintMode, autocomplete heuristics, and unsafe regex rejection', function (): void {
    $compiler = new NativeConstraintCompiler;

    // Unsafe / non-portable regex rules emit no pattern attribute.
    foreach (['regex:/foo/', 'regex:/^abc$/i', 'regex:/^a|b$/'] as $unsafeRule) {
        $field = TextInput::make('code')->rule($unsafeRule);
        expect($compiler->compile($field))->toBe([]);
    }

    // Dynamic required suppresses static `required`.
    expect($compiler->compile(TextInput::make('note')->required(), hasDynamicRequired: true))->toBe([]);

    // Section-aware autocomplete heuristics & opt-out.
    $billingZip = TextInput::make('postal_code')->path('billing.postal_code');
    expect($compiler->compile($billingZip, autocompleteHeuristics: true))->toBe(['autocomplete' => 'billing postal-code']);
    expect($compiler->compile($billingZip, autocompleteHeuristics: false))->toBe([]);

    // Precedence: explicit > ProvidesNativeConstraints > rule mapping > heuristics; except strips last.
    $sku = TextInput::make('sku')
        ->rule(new E10CalcCustomNativeRule)
        ->nativeConstraints(maxlength: 12, enterkeyhint: 'next', except: ['inputmode']);
    expect($compiler->compile($sku, explicit: $sku->getNativeConstraints(), except: $sku->getNativeConstraintsExcept()))
        ->toBe([
            'enterkeyhint' => 'next',
            'maxlength' => 12,
            'pattern' => 'ACME-[0-9]{4}',
        ]);

    // Mode Off preserves only explicit type, autocomplete, enterkeyhint (minus except).
    $offField = TextInput::make('no_hints')
        ->rules('required|min:5|max:20')
        ->nativeConstraints(mode: NativeConstraintMode::Off, type: 'search', autocomplete: 'off', enterkeyhint: 'search', except: ['autocomplete']);
    expect($compiler->compile($offField, mode: NativeConstraintMode::Off, explicit: $offField->getNativeConstraints(), except: $offField->getNativeConstraintsExcept()))
        ->toBe([
            'type' => 'search',
            'enterkeyhint' => 'search',
        ]);

    // Serialized schema reflects validationMode and TestableForm::assertNativeAttributes.
    E10CalcNativeHintsForm::$mode = NativeConstraintMode::Browser;
    $schema = (new SchemaSerializer)->serialize(new E10CalcNativeHintsForm, e10CalcRequest());
    expect($schema['validation']['validationMode'])->toBe('browser');

    FormBuilder::test(E10CalcNativeHintsForm::class)
        ->assertNativeAttributes('email', [
            'type' => 'email',
            'inputmode' => 'email',
            'required' => true,
            'spellcheck' => false,
        ])
        ->assertNativeAttributes('sku', [
            'pattern' => 'ACME-[0-9]{4}',
            'maxlength' => 12,
            'enterkeyhint' => 'next',
            'inputmode' => null,
        ])
        ->assertNativeAttributes('no_hints', [
            'type' => 'search',
            'enterkeyhint' => 'search',
            'required' => null,
        ]);
});

it('emits W_PATTERN_ON_SENSITIVE warning on redacted fields with regex rules', function (): void {
    $lint = (new FormLinter)->lint(new E10CalcRedactedRegexForm, 'e10-calc-redacted-regex');
    $matches = array_values(array_filter(
        $lint['diagnostics'],
        static fn (array $d): bool => $d['rule'] === 'W_PATTERN_ON_SENSITIVE',
    ));

    expect($matches)->toHaveCount(1);
    expect($matches[0]['severity'])->toBe('warning');
    expect($matches[0]['path'])->toBe('tax_code');
});

it('serializes Repeater::countFrom, enforces server validation, skips hidden repeaters, and passes TestableForm::assertRepeaterCount', function (): void {
    expect(static fn () => Repeater::make('x')->countFrom(''))
        ->toThrow(InvalidArgumentException::class);

    $countValidator = new RepeaterCountValidator;
    expect($countValidator->targetCount(null, 1, 5))->toBe(1);
    expect($countValidator->targetCount('abc', 2, 5))->toBe(2);
    expect($countValidator->targetCount(-3, 1, 5))->toBe(1);
    expect($countValidator->targetCount(2.9, 1, 5))->toBe(2);
    expect($countValidator->targetCount(10, 1, 4))->toBe(4);

    $schema = (new SchemaSerializer)->serialize(new E10CalcRepeaterCountForm, e10CalcRequest());
    $guestsNode = e10CalcFindNode($schema['schema'], 'guests');
    $notesNode = e10CalcFindNode($schema['schema'], 'notes');

    expect($guestsNode)->not->toBeNull();
    expect($notesNode)->not->toBeNull();
    assert(is_array($guestsNode));
    assert(is_array($notesNode));
    expect($guestsNode['countFrom'])->toBe([
        'field' => 'guest_count',
        'shrink' => 'confirm_if_filled',
        'debounceMs' => 600,
    ]);
    expect($notesNode['countFrom'])->toBe([
        'field' => 'note_count',
        'shrink' => 'silent',
        'debounceMs' => 250,
    ]);

    // Mismatch on visible repeater emits composite container error; hidden repeater `notes` is skipped.
    $validator = new FormValidator;
    $nodes = (new E10CalcRepeaterCountForm)->resolvedSchema();
    $mismatch = $validator->validate(
        nodes: $nodes,
        data: [
            'has_guests' => 'yes',
            'guest_count' => 3,
            'guests' => [['name' => 'Ada']],
            'show_notes' => false,
            'note_count' => 5,
            'notes' => [],
        ],
        formId: 'e10-calc-repeater-count',
    );
    expect($mismatch['valid'])->toBeFalse();
    expect($mismatch['errors'])->toHaveKey('guests');
    expect($mismatch['errors']['guests'][0])->toBe('This section must contain exactly 3 item(s); found 1.');
    expect($mismatch['errors'])->not->toHaveKey('notes');

    // Exact match passes validation.
    $valid = $validator->validate(
        nodes: $nodes,
        data: [
            'has_guests' => 'yes',
            'guest_count' => 2,
            'guests' => [['name' => 'Ada'], ['name' => 'Grace']],
            'show_notes' => false,
            'note_count' => 5,
            'notes' => [],
        ],
        formId: 'e10-calc-repeater-count',
    );
    expect($valid['valid'])->toBeTrue();

    // TestableForm::assertRepeaterCount() using canonical countFrom['field'] (normal, clamped, hidden source -> minItems).
    FormBuilder::test(E10CalcRepeaterCountForm::class)
        ->fill(['has_guests' => 'yes', 'guest_count' => 2])
        ->assertRepeaterCount('guests', 2)
        ->fill(['guest_count' => 10])
        ->assertRepeaterCount('guests', 4)
        ->fill(['has_guests' => 'no', 'guest_count' => 3])
        ->assertRepeaterCount('guests', 1);
});

it('preserves dual-version engine defaults (v2 in schema) and legacy v1 ConditionEvaluator and FormulaEvaluator signatures', function (): void {
    expect(config('form-builder.logic.engine_version'))->toBe(2);

    $schemaV2 = (new SchemaSerializer)->serialize(new E10CalcDualVersionForm, e10CalcRequest());
    expect($schemaV2['engine']['version'])->toBe(2);
    expect($schemaV2['engine']['normalizeStrings'])->toBeTrue();
    expect((string) $schemaV2['engine']['serverNow'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/');

    config()->set('form-builder.logic.engine_version', 1);
    $schemaV1 = (new SchemaSerializer)->serialize(new E10CalcDualVersionForm, e10CalcRequest());
    expect($schemaV1['engine']['version'])->toBe(1);

    // Legacy v1 ConditionEvaluator preserves strict v0.3.0 semantics while v2 coerces.
    $condEvaluator = new ConditionEvaluator;
    $eqAst = ['op' => 'equals', 'field' => 'a', 'value' => 1];
    expect($condEvaluator->evaluate($eqAst, ['a' => '1'], []))->toBeFalse();
    expect($condEvaluator->evaluateV2($eqAst, new EvaluationContext(state: ['a' => '1'])))->toBeTrue();

    expect($condEvaluator->evaluate(['op' => 'equals', 'field' => 'a', 'value' => 0], ['a' => false], []))->toBeFalse();
    expect($condEvaluator->evaluate(['op' => 'equals', 'field' => 'a', 'value' => ''], ['a' => null], []))->toBeFalse();

    // Legacy {and/or/not} combinator AST and array-arg Condition::any()/all() overloads remain intact.
    $legacyComb = Condition::all([
        Condition::equals('x', 'yes'),
        Condition::any([Condition::equals('y', 1), Condition::equals('z', 2)]),
    ]);
    expect($legacyComb->toArray())->toBe([
        'and' => [
            ['op' => 'equals', 'field' => 'x', 'value' => 'yes'],
            ['or' => [
                ['op' => 'equals', 'field' => 'y', 'value' => 1],
                ['op' => 'equals', 'field' => 'z', 'value' => 2],
            ]],
        ],
    ]);
    expect($condEvaluator->evaluate($legacyComb->toArray(), ['x' => 'yes', 'y' => 0, 'z' => 2], []))->toBeTrue();

    // String-arg Condition::any()/all() produces E10 repeater quantifier.
    $quant = Condition::any('items', static fn (ConditionScope $s): Condition => $s->where('qty', Operator::Gt, 0));
    expect($quant->toCanonicalArray()['op'])->toBe('any');

    // Legacy v1 FormulaEvaluator preserves v0.3.0 diffDays(a, b) = a - b and rejects 1e5, while v2 returns b - a and parses 1e5.
    $formulaEvaluator = new FormulaEvaluator;
    expect($formulaEvaluator->evaluate("diffDays('2026-01-10', '2026-01-03')", [], []))->toBe(7);
    expect($formulaEvaluator->evaluateV2("diffDays('2026-01-10', '2026-01-03')", new EvaluationContext))->toBe(-7.0);

    expect(static fn () => $formulaEvaluator->evaluate('1e5', [], []))->toThrow(FormulaException::class);
    expect($formulaEvaluator->evaluateV2('1e5', new EvaluationContext))->toBe(100000.0);
});
