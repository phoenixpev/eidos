<?php

declare(strict_types=1);

use Eidos\Forms\Contracts\FeatureFlagResolverContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Export\JsonSchemaExporter;
use Eidos\Forms\Fields\ColorPicker;
use Eidos\Forms\Fields\KeyValue;
use Eidos\Forms\Fields\MarkdownEditor;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Fields\OtpInput;
use Eidos\Forms\Fields\RankingField;
use Eidos\Forms\Fields\Rating;
use Eidos\Forms\Fields\RichText;
use Eidos\Forms\Fields\SignatureField;
use Eidos\Forms\Fields\Slider;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Security\InertiaHistoryEncryptor;
use Eidos\Forms\Support\FeatureFlagGate;
use Eidos\Forms\Support\FormLinter;
use Eidos\Forms\Support\HtmlSanitizer;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Testing\FakeDataGenerator;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Tests\Fixtures\Providers\FakeUserProvider;
use Eidos\Forms\Validation\FormValidator;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

function tier2RequestFor(TestUser $user, string $path = '/tier2-test', string $suffix = 'default'): Request
{
    $request = Request::create($path, 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_tier2_'.$suffix.'_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

/**
 * @param  list<NodeContract>  $nodes
 * @param  array<string, mixed>  $data
 * @return array{
 *     data: array<string, mixed>,
 *     errors: array<string, list<string>>,
 *     valid: bool,
 *     warnings: array<string, list<string>>,
 *     requiredWarnings: list<string>,
 *     warningModes: array<string, string>,
 *     positive: array<string, string>,
 *     info: array<string, string>,
 *     actionableErrors: array<string, list<array{message: string, action: array{label: string, url: string|null, method: string, event: string|null, external: bool}|null}>>,
 * }
 */
function tier2ValidateNodes(array $nodes, array $data, string $formId = 'tier2-validation'): array
{
    return app(FormValidator::class)->validate(
        nodes: $nodes,
        data: $data,
        formId: $formId,
    );
}

function tier2ValidPngDataUrl(?int $totalBytes = null): string
{
    if ($totalBytes === null) {
        return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    }

    $magic = "\x89PNG\r\n\x1a\n";
    $padding = max(0, $totalBytes - strlen($magic));

    return 'data:image/png;base64,'.base64_encode($magic.str_repeat('A', $padding));
}

function tier2SvgDataUrl(string $svg): string
{
    return 'data:image/svg+xml;base64,'.base64_encode($svg);
}

/**
 * @return array{format: string, dataUrl: string, strokesCount: int, signedAt: string, typedName?: string|null, consentText?: string|null}
 */
function tier2SignaturePayload(
    string $format,
    string $dataUrl,
    int $strokesCount = 2,
    string $signedAt = '2026-06-15T12:00:00Z',
    ?string $typedName = null,
    ?string $consentText = null,
): array {
    $payload = [
        'format' => $format,
        'dataUrl' => $dataUrl,
        'strokesCount' => $strokesCount,
        'signedAt' => $signedAt,
    ];

    if ($typedName !== null) {
        $payload['typedName'] = $typedName;
    }

    if ($consentText !== null) {
        $payload['consentText'] = $consentText;
    }

    return $payload;
}

final class Tier2PluginKitchenSinkForm extends AbstractForm
{
    public function id(): string
    {
        return 'tier2-plugin-kitchen-sink';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/tier2-plugin-kitchen-sink', 'POST');
    }

    public function schema(): array
    {
        return [
            Slider::make('slider')
                ->label('Volume')
                ->min(10)
                ->max(50)
                ->step(5)
                ->showTooltip()
                ->marks([10 => 'Low', 30 => 'Mid', 50 => 'High']),
            Slider::make('slider_range')
                ->label('Price Range')
                ->min(10)
                ->max(50)
                ->step(5)
                ->range(),
            Rating::make('rating')
                ->label('Rating')
                ->max(5)
                ->icon('star')
                ->clearable(),
            Rating::make('rating_half')
                ->label('Half Rating')
                ->max(5)
                ->allowHalf()
                ->icon('heart')
                ->clearable(false),
            ColorPicker::make('color_hex')
                ->label('Brand Color')
                ->format('hex')
                ->swatches(['#3b82f6', '#0f172a']),
            ColorPicker::make('color_oklch')
                ->label('Accent Color')
                ->format('oklch')
                ->allowOpacity()
                ->swatches(['oklch(0.62 0.21 260)', 'oklch(0.62 0.21 260 / 0.5)']),
            OtpInput::make('otp')
                ->label('Verification Code')
                ->length(6)
                ->maskInput(),
            KeyValue::make('key_value')
                ->label('Headers')
                ->keyLabel('Header')
                ->valueLabel('Value')
                ->addButtonLabel('Add header')
                ->reorderable()
                ->maxRows(5)
                ->uniqueKeys()
                ->storeAsMap(),
            RankingField::make('ranking')
                ->label('Priorities')
                ->options([
                    'alpha' => 'Alpha',
                    'beta' => 'Beta',
                    'gamma' => 'Gamma',
                ]),
            MatrixField::make('matrix')
                ->label('Evaluation Matrix')
                ->rows([
                    ['key' => 'row_1', 'label' => 'Row 1'],
                ])
                ->columns([
                    ['key' => 'title', 'label' => 'Title', 'type' => 'text', 'required' => true, 'min' => 2, 'max' => 40],
                    ['key' => 'score', 'label' => 'Score', 'type' => 'number', 'required' => true, 'min' => 0, 'max' => 10, 'summary' => 'avg'],
                    ['key' => 'priority', 'label' => 'Priority', 'type' => 'radio', 'options' => ['low' => 'Low', 'high' => 'High'], 'required' => true],
                    ['key' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => ['open' => 'Open', 'done' => 'Done']],
                    ['key' => 'verified', 'label' => 'Verified', 'type' => 'checkbox'],
                    ['key' => 'flags', 'label' => 'Flags', 'type' => 'checkbox', 'options' => ['a' => 'A', 'b' => 'B']],
                ])
                ->allowAddRows()
                ->minRows(1)
                ->maxRows(4)
                ->copyDefaultValueFromLastEntry()
                ->expandableDetailSchema([
                    RichText::make('detail_note')->label('Detail Note'),
                ]),
            MarkdownEditor::make('markdown')
                ->label('Markdown Notes')
                ->previewMode('split')
                ->toolbar(['bold', 'italic', 'code'])
                ->maxLength(120)
                ->rows(10),
            SignatureField::make('signature_png')
                ->label('Signer PNG')
                ->outputFormat('png')
                ->penColor('#1e293b')
                ->backgroundColor('#f8fafc')
                ->width(520)
                ->height(200)
                ->consentText('I agree to sign electronically.')
                ->requireTypedName(),
            SignatureField::make('signature_svg')
                ->label('Signer SVG')
                ->outputFormat('svg'),
            RichText::make('rich_text')
                ->label('Rich Body')
                ->toolbar(['bold', 'italic', 'link'])
                ->allowedTags(['p', 'strong', 'em', 'a', 'img', 'span'])
                ->allowImages()
                ->minImageWidth(100)
                ->maxImageWidth(800)
                ->mentions(FakeUserProvider::class, '@', 1, 150),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class Tier2PluginOtpForm extends AbstractForm
{
    public function id(): string
    {
        return 'tier2-plugin-otp-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/tier2-plugin-otp-form', 'POST')
            ->drafts(enabled: true, driver: 'database', ttlDays: 7, purgeOnSubmit: true)
            ->autosave(enabled: true, driver: 'database', ttlHours: 24, purgeOnSubmit: true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('label')->label('Label')->required(),
            OtpInput::make('otp')->label('OTP Code')->length(6)->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class Tier2PluginKeyValueMapForm extends AbstractForm
{
    public function id(): string
    {
        return 'tier2-plugin-kv-map-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/tier2-plugin-kv-map-form', 'POST');
    }

    public function schema(): array
    {
        return [
            KeyValue::make('metadata')
                ->label('Metadata')
                ->storeAsMap()
                ->uniqueKeys(),
            KeyValue::make('pairs')
                ->label('Pairs')
                ->storeAsMap(false)
                ->uniqueKeys(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class Tier2PluginMentionsForm extends AbstractForm
{
    public function id(): string
    {
        return 'tier2-plugin-mentions-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/tier2-plugin-mentions-form', 'POST');
    }

    public function schema(): array
    {
        return [
            RichText::make('body')
                ->label('Body')
                ->mentions(FakeUserProvider::class, '@', 1, 150),
            RichText::make('locked_body')
                ->label('Locked Body')
                ->mentions(FakeUserProvider::class, '@', 1, 150)
                ->canEdit(false),
            RichText::make('hidden_body')
                ->label('Hidden Body')
                ->mentions(FakeUserProvider::class, '@', 1, 150)
                ->canSee(false),
            MarkdownEditor::make('notes')
                ->label('Notes'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class Tier2PluginMisconfiguredForm extends AbstractForm
{
    public function id(): string
    {
        return 'tier2-plugin-misconfigured-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/tier2-plugin-misconfigured-form', 'POST');
    }

    public function schema(): array
    {
        return [
            Slider::make('slider_bad_range')->min(50)->max(10),
            Slider::make('slider_equal_bounds')->min(10)->max(10),
            Slider::make('slider_bad_step')->min(0)->max(10)->step(0),
            Slider::make('slider_non_finite')->min(-INF)->max(10),
            Rating::make('rating_zero_max')->max(0),
            Rating::make('rating_bad_icon')->icon('banana'),
            ColorPicker::make('color_bad_swatch')->format('hex')->swatches(['#3b82f6', 'not-a-hex']),
            ColorPicker::make('color_bad_format')->format('cmyk'),
            KeyValue::make('kv_map_dup')->storeAsMap()->uniqueKeys(false),
            RankingField::make('ranking_empty'),
            MatrixField::make('matrix_bad')
                ->minRows(5)
                ->maxRows(2)
                ->columns([
                    ['key' => 'score', 'label' => 'Score', 'type' => 'number', 'summary' => 'median'],
                    ['key' => 'score', 'label' => 'Duplicate Score', 'type' => 'sparkline'],
                    ['key' => '', 'label' => 'Blank Key'],
                ])
                ->expandableDetailSchema([
                    RichText::make('nested_bad')->minImageWidth(900)->maxImageWidth(300),
                ]),
            SignatureField::make('sig_bad')
                ->width(80)
                ->height(40)
                ->penColor('not-a-color')
                ->backgroundColor('bad-bg'),
            RichText::make('rt_bad_widths')->minImageWidth(800)->maxImageWidth(200),
            RichText::make('rt_bad_provider')->mentions('App\\NonExistent\\MentionProvider'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

beforeEach(function (): void {
    $registry = app(FormBuilderRegistry::class);
    $registry->register(Tier2PluginKitchenSinkForm::class);
    $registry->register(Tier2PluginOtpForm::class);
    $registry->register(Tier2PluginKeyValueMapForm::class);
    $registry->register(Tier2PluginMentionsForm::class);
});

it('serializes all 10 Tier 2 plugin fields with exact Spec 3.5 component keys and props', function (): void {
    $user = TestUser::query()->create(['name' => 'Schema User', 'email' => 'tier2-schema@test.local']);
    $serialized = Tier2PluginKitchenSinkForm::make()->toInertiaProps(tier2RequestFor($user, '/tier2-plugin-kitchen-sink', 'schema'));
    $fields = collect($serialized['schema'])->keyBy('name');

    expect($fields['slider']['component'])->toBe('slider')
        ->and($fields['slider']['props'])->toBe([
            'min' => 10,
            'max' => 50,
            'step' => 5,
            'range' => false,
            'showTooltip' => true,
            'marks' => [10 => 'Low', 30 => 'Mid', 50 => 'High'],
        ]);

    expect($fields['slider_range']['component'])->toBe('slider')
        ->and($fields['slider_range']['props']['range'])->toBeTrue();

    expect($fields['rating']['component'])->toBe('rating')
        ->and($fields['rating']['props'])->toBe([
            'max' => 5,
            'allowHalf' => false,
            'icon' => 'star',
            'clearable' => true,
        ]);

    expect($fields['rating_half']['props'])->toBe([
        'max' => 5,
        'allowHalf' => true,
        'icon' => 'heart',
        'clearable' => false,
    ]);

    expect($fields['color_hex']['component'])->toBe('color')
        ->and($fields['color_hex']['props'])->toBe([
            'swatches' => ['#3b82f6', '#0f172a'],
            'format' => 'hex',
            'allowOpacity' => false,
        ]);

    expect($fields['color_oklch']['props'])->toBe([
        'swatches' => ['oklch(0.62 0.21 260)', 'oklch(0.62 0.21 260 / 0.5)'],
        'format' => 'oklch',
        'allowOpacity' => true,
    ]);

    expect($fields['otp']['component'])->toBe('otp')
        ->and($fields['otp']['excludeFromAutosave'])->toBeTrue()
        ->and($fields['otp']['excludeFromDrafts'])->toBeTrue()
        ->and($fields['otp']['props'])->toBe([
            'length' => 6,
            'alphanumeric' => false,
            'maskInput' => true,
            'sensitive' => true,
        ]);

    expect($fields['key_value']['component'])->toBe('key-value')
        ->and($fields['key_value']['props'])->toBe([
            'keyLabel' => 'Header',
            'valueLabel' => 'Value',
            'addButtonLabel' => 'Add header',
            'reorderable' => true,
            'maxRows' => 5,
            'uniqueKeys' => true,
            'storeAsMap' => true,
        ]);

    expect($fields['ranking']['component'])->toBe('ranking')
        ->and($fields['ranking']['props'])->toBe([
            'allowTies' => false,
        ])
        ->and(array_column($fields['ranking']['options'], 'value'))->toBe(['alpha', 'beta', 'gamma']);

    expect($fields['matrix']['component'])->toBe('matrix')
        ->and($fields['matrix']['props']['allowAddRows'])->toBeTrue()
        ->and($fields['matrix']['props']['minRows'])->toBe(1)
        ->and($fields['matrix']['props']['maxRows'])->toBe(4)
        ->and($fields['matrix']['props']['copyDefaultValueFromLastEntry'])->toBeTrue()
        ->and($fields['matrix']['props']['rows'])->toBe([['key' => 'row_1', 'label' => 'Row 1']])
        ->and(array_column($fields['matrix']['props']['columns'], 'key'))->toBe(['title', 'score', 'priority', 'status', 'verified', 'flags'])
        ->and($fields['matrix']['props']['expandableDetailSchema'])->toHaveCount(1)
        ->and($fields['matrix']['props']['expandableDetailSchema'][0]['component'])->toBe('rich-text')
        ->and($fields['matrix']['props']['expandableDetailSchema'][0]['name'])->toBe('detail_note');

    expect($fields['markdown']['component'])->toBe('markdown')
        ->and($fields['markdown']['props'])->toBe([
            'previewMode' => 'split',
            'toolbar' => ['bold', 'italic', 'code'],
            'maxLength' => 120,
            'rows' => 10,
            'allowHtml' => false,
        ]);

    expect($fields['signature_png']['component'])->toBe('signature')
        ->and($fields['signature_png']['props'])->toBe([
            'outputFormat' => 'png',
            'penColor' => '#1e293b',
            'backgroundColor' => '#f8fafc',
            'width' => 520,
            'height' => 200,
            'consentText' => 'I agree to sign electronically.',
            'requireTypedName' => true,
        ]);

    expect($fields['rich_text']['component'])->toBe('rich-text')
        ->and($fields['rich_text']['props'])->toBe([
            'toolbar' => ['bold', 'italic', 'link'],
            'allowedTags' => ['p', 'strong', 'em', 'a', 'img', 'span'],
            'allowImages' => true,
            'maxImageWidth' => 800,
            'minImageWidth' => 100,
            'mentions' => [
                'endpoint' => '/_form-builder/tier2-plugin-kitchen-sink/fields/rich_text.__mentions/options',
                'trigger' => '@',
                'minChars' => 1,
                'debounceMs' => 150,
            ],
        ]);
});

it('rejects invalid fluent configuration values on MarkdownEditor, SignatureField, and RichText', function (): void {
    expect(static fn () => MarkdownEditor::make('md')->previewMode('popup'))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => SignatureField::make('sig')->outputFormat('gif'))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => RichText::make('rt')->mentions(FakeUserProvider::class, '   '))
        ->toThrow(InvalidArgumentException::class);
});

it('validates Slider single and range bounds, ordering, and non-finite rejection', function (bool $range, mixed $value, bool $expectedValid): void {
    $field = Slider::make('s')->min(10)->max(50)->step(5)->range($range);
    $result = tier2ValidateNodes([$field], ['s' => $value]);

    expect($result['valid'])->toBe($expectedValid);
})->with([
    'single null optional' => [false, null, true],
    'single min boundary' => [false, 10, true],
    'single midpoint' => [false, 30, true],
    'single max boundary' => [false, 50, true],
    'single below min' => [false, 9.99, false],
    'single above max' => [false, 50.01, false],
    'single non-numeric string' => [false, 'abc', false],
    'single INF' => [false, INF, false],
    'single -INF' => [false, -INF, false],
    'single NAN' => [false, NAN, false],
    'single NaN string' => [false, 'NaN', false],
    'single INF string' => [false, 'INF', false],
    'range null optional' => [true, null, true],
    'range full span' => [true, [10, 50], true],
    'range equal endpoints' => [true, [25, 25], true],
    'range floats within bounds' => [true, [10.5, 49.5], true],
    'range inverted v0 > v1' => [true, [40, 20], false],
    'range too few values' => [true, [20], false],
    'range too many values' => [true, [10, 20, 30], false],
    'range below min' => [true, [9, 30], false],
    'range above max' => [true, [20, 51], false],
    'range associative array' => [true, ['start' => 10, 'end' => 30], false],
    'range non-numeric element' => [true, ['x', 30], false],
    'range INF start' => [true, [INF, 30], false],
    'range -INF end' => [true, [10, -INF], false],
    'range NAN element' => [true, [NAN, 30], false],
    'range INF end' => [true, [10, INF], false],
]);

it('rejects null on required Slider and Rating fields', function (): void {
    $result = tier2ValidateNodes(
        [
            Slider::make('slider')->min(0)->max(10)->required(),
            Rating::make('rating')->max(5)->required(),
        ],
        ['slider' => null, 'rating' => null],
    );

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveKeys(['slider', 'rating']);
});

it('validates Rating allowHalf step 0.5 versus integer step 1 and min/max bounds', function (bool $allowHalf, mixed $value, bool $expectedValid): void {
    $field = Rating::make('r')->max(5)->allowHalf($allowHalf);
    $result = tier2ValidateNodes([$field], ['r' => $value]);

    expect($result['valid'])->toBe($expectedValid);
})->with([
    'int null optional' => [false, null, true],
    'int min 1' => [false, 1, true],
    'int mid 3' => [false, 3, true],
    'int max 5' => [false, 5, true],
    'int below min 0' => [false, 0, false],
    'int above max 6' => [false, 6, false],
    'int rejects half 2.5' => [false, 2.5, false],
    'int rejects 0.5' => [false, 0.5, false],
    'int rejects non-numeric' => [false, 'five', false],
    'int rejects INF' => [false, INF, false],
    'int rejects NAN' => [false, NAN, false],
    'half null optional' => [true, null, true],
    'half min 0.5' => [true, 0.5, true],
    'half int 3' => [true, 3, true],
    'half 4.5' => [true, 4.5, true],
    'half max 5' => [true, 5, true],
    'half below min 0' => [true, 0, false],
    'half rejects quarter 0.25' => [true, 0.25, false],
    'half rejects 2.3' => [true, 2.3, false],
    'half above max 5.5' => [true, 5.5, false],
    'half rejects negative' => [true, -0.5, false],
    'half rejects INF' => [true, INF, false],
]);

it('validates ColorPicker across hex, rgb, hsl, oklch and allowOpacity matrix', function (string $format, bool $allowOpacity, mixed $value, bool $expectedValid): void {
    $field = ColorPicker::make('c')->format($format)->allowOpacity($allowOpacity);
    $result = tier2ValidateNodes([$field], ['c' => $value]);

    expect($result['valid'])->toBe($expectedValid);
})->with([
    'hex opaque short pass' => ['hex', false, '#fff', true],
    'hex opaque 6-digit pass' => ['hex', false, '#3b82f6', true],
    'hex opaque uppercase pass' => ['hex', false, '#AABBCC', true],
    'hex opaque rejects 8-digit' => ['hex', false, '#3b82f680', false],
    'hex opaque rejects 4-digit' => ['hex', false, '#ffff', false],
    'hex opaque rejects missing hash' => ['hex', false, '3b82f6', false],
    'hex opaque rejects 5-digit' => ['hex', false, '#12345', false],
    'hex opaque rejects invalid hex chars' => ['hex', false, '#ggg', false],
    'hex opaque rejects rgb' => ['hex', false, 'rgb(0, 0, 0)', false],
    'hex alpha 4-digit pass' => ['hex', true, '#fffa', true],
    'hex alpha 8-digit pass' => ['hex', true, '#3b82f680', true],
    'hex alpha rejects 2-digit' => ['hex', true, '#12', false],
    'hex alpha rejects 7-digit' => ['hex', true, '#1234567', false],
    'hex alpha rejects 9-digit' => ['hex', true, '#123456789', false],
    'rgb opaque comma pass' => ['rgb', false, 'rgb(59, 130, 246)', true],
    'rgb opaque space pass' => ['rgb', false, 'rgb(59 130 246)', true],
    'rgb opaque rejects rgba' => ['rgb', false, 'rgba(59, 130, 246, 0.5)', false],
    'rgb opaque rejects slash alpha' => ['rgb', false, 'rgb(59 130 246 / 0.5)', false],
    'rgb opaque rejects channel > 255' => ['rgb', false, 'rgb(256, 0, 0)', false],
    'rgb opaque rejects negative channel' => ['rgb', false, 'rgb(-1, 0, 0)', false],
    'rgb alpha rgba pass' => ['rgb', true, 'rgba(59, 130, 246, 0.5)', true],
    'rgb alpha slash pct pass' => ['rgb', true, 'rgb(59 130 246 / 50%)', true],
    'rgb alpha leading dot pass' => ['rgb', true, 'rgb(255 0 128 / .25)', true],
    'rgb alpha rejects alpha > 1' => ['rgb', true, 'rgba(59, 130, 246, 1.5)', false],
    'rgb alpha rejects pct > 100' => ['rgb', true, 'rgb(59 130 246 / 150%)', false],
    'rgb alpha rejects missing channel' => ['rgb', true, 'rgb(59, 130)', false],
    'hsl opaque comma pass' => ['hsl', false, 'hsl(217, 91%, 60%)', true],
    'hsl opaque deg space pass' => ['hsl', false, 'hsl(217deg 91% 60%)', true],
    'hsl opaque boundary 360 pass' => ['hsl', false, 'hsl(360, 100%, 100%)', true],
    'hsl opaque rejects hsla' => ['hsl', false, 'hsla(217, 91%, 60%, 0.5)', false],
    'hsl opaque rejects slash alpha' => ['hsl', false, 'hsl(217 91% 60% / 50%)', false],
    'hsl opaque rejects hue > 360' => ['hsl', false, 'hsl(361, 50%, 50%)', false],
    'hsl opaque rejects saturation > 100' => ['hsl', false, 'hsl(200, 101%, 50%)', false],
    'hsl opaque rejects missing %' => ['hsl', false, 'hsl(200, 50, 50)', false],
    'hsl alpha hsla pass' => ['hsl', true, 'hsla(217, 91%, 60%, 0.5)', true],
    'hsl alpha deg slash pct pass' => ['hsl', true, 'hsl(217deg 91% 60% / 50%)', true],
    'hsl alpha rejects alpha > 1' => ['hsl', true, 'hsla(217, 91%, 60%, 2)', false],
    'hsl alpha rejects hue > 360' => ['hsl', true, 'hsl(400, 50%, 50% / 0.5)', false],
    'oklch opaque decimal pass' => ['oklch', false, 'oklch(0.62 0.21 260)', true],
    'oklch opaque percent deg pass' => ['oklch', false, 'oklch(62% 0.21 260deg)', true],
    'oklch opaque none hue pass' => ['oklch', false, 'oklch(0.5 0 none)', true],
    'oklch opaque rejects alpha' => ['oklch', false, 'oklch(0.62 0.21 260 / 0.5)', false],
    'oklch opaque rejects lightness > 1' => ['oklch', false, 'oklch(1.5 0.2 200)', false],
    'oklch opaque rejects hue > 360' => ['oklch', false, 'oklch(0.62 0.21 361)', false],
    'oklch opaque rejects commas' => ['oklch', false, 'oklch(0.62, 0.21, 260)', false],
    'oklch alpha decimal pass' => ['oklch', true, 'oklch(0.62 0.21 260 / 0.5)', true],
    'oklch alpha none pct pass' => ['oklch', true, 'oklch(75% 0.15 none / 80%)', true],
    'oklch alpha leading dot pass' => ['oklch', true, 'oklch(.5 .1 120deg / .5)', true],
    'oklch alpha rejects alpha > 1' => ['oklch', true, 'oklch(0.62 0.21 260 / 1.2)', false],
    'oklch alpha rejects lightness > 100%' => ['oklch', true, 'oklch(105% 0.1 120 / 0.5)', false],
    'oklch alpha rejects hue > 360' => ['oklch', true, 'oklch(0.5 0.1 400 / 0.5)', false],
    'unsupported format rejects value' => ['cmyk', false, '#3b82f6', false],
]);

it('enforces OtpInput auto-security flags, length clamping, numeric and alphanumeric validation', function (): void {
    $otp = OtpInput::make('otp');

    expect($otp->isExcludedFromAutosave())->toBeTrue()
        ->and($otp->isExcludedFromDrafts())->toBeTrue()
        ->and($otp->isRedacted())->toBeTrue()
        ->and($otp->isSensitive())->toBeTrue()
        ->and($otp->getLength())->toBe(6);

    expect(OtpInput::make('short')->length(2)->getLength())->toBe(4)
        ->and(OtpInput::make('long')->length(20)->getLength())->toBe(12);

    $numeric = OtpInput::make('code')->length(6)->required();
    expect(tier2ValidateNodes([$numeric], ['code' => '123456'])['valid'])->toBeTrue()
        ->and(tier2ValidateNodes([$numeric], ['code' => '000000'])['valid'])->toBeTrue()
        ->and(tier2ValidateNodes([$numeric], ['code' => '12345'])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$numeric], ['code' => '1234567'])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$numeric], ['code' => '12345a'])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$numeric], ['code' => "123456\n"])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$numeric], ['code' => ''])['valid'])->toBeFalse();

    $alpha = OtpInput::make('code')->length(8)->alphanumeric()->required();
    expect(tier2ValidateNodes([$alpha], ['code' => 'Ab12Cd34'])['valid'])->toBeTrue()
        ->and(tier2ValidateNodes([$alpha], ['code' => 'ABCDEFGH'])['valid'])->toBeTrue()
        ->and(tier2ValidateNodes([$alpha], ['code' => 'Ab12Cd3'])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$alpha], ['code' => 'Ab12Cd345'])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$alpha], ['code' => 'Ab12-d34'])['valid'])->toBeFalse();
});

it('automatically strips OtpInput values from persisted drafts and autosaves', function (): void {
    $user = TestUser::query()->create(['name' => 'OTP User', 'email' => 'tier2-otp@test.local']);
    $token = (string) Tier2PluginOtpForm::make()->toInertiaProps(tier2RequestFor($user, '/tier2-plugin-otp-form', 'otp'))['contextToken'];

    $draftResponse = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/tier2-plugin-otp-form/drafts', [
            'label' => 'OTP Draft',
            'values' => [
                'label' => 'Two-Factor Check',
                'otp' => '654321',
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('draft.values.label', 'Two-Factor Check');

    $draftId = (string) $draftResponse->json('draft.id');
    expect($draftResponse->json('draft.values'))->not->toHaveKey('otp');

    $rawDraft = DB::table('form_drafts')->where('id', $draftId)->first();
    expect($rawDraft)->not->toBeNull()
        ->and((string) $rawDraft->payload)->not->toContain('654321');
    $decodedDraft = json_decode((string) $rawDraft->payload, true, 512, JSON_THROW_ON_ERROR);
    expect($decodedDraft)->not->toHaveKey('otp');

    $showDraft = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->getJson("/_form-builder/tier2-plugin-otp-form/drafts/{$draftId}")
        ->assertOk();
    expect($showDraft->json('draft.values'))->not->toHaveKey('otp');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/tier2-plugin-otp-form/autosave', [
            'lastActiveStep' => 'verify',
            'clientTabId' => 'tab-otp',
            'values' => [
                'label' => 'Two-Factor Autosave',
                'otp' => '987654',
            ],
        ])
        ->assertOk();

    $scopeHash = ScopeHash::make(null, 'tier2-plugin-otp-form', 'user:'.$user->id, null);
    $rawAutosave = DB::table('form_autosaves')->where('scope_hash', $scopeHash)->first();
    expect($rawAutosave)->not->toBeNull()
        ->and((string) $rawAutosave->payload)->not->toContain('987654');
    $decodedAutosave = json_decode((string) $rawAutosave->payload, true, 512, JSON_THROW_ON_ERROR);
    expect($decodedAutosave)->not->toHaveKey('otp');
});

it('validates KeyValue uniqueKeys, maxRows, and entry shape rules', function (): void {
    $strict = KeyValue::make('kv')->uniqueKeys()->maxRows(2);

    expect(tier2ValidateNodes([$strict], ['kv' => null])['valid'])->toBeTrue()
        ->and(tier2ValidateNodes([$strict], ['kv' => []])['valid'])->toBeTrue()
        ->and(tier2ValidateNodes([$strict], ['kv' => [['key' => 'host', 'value' => 'localhost'], ['key' => 'port', 'value' => '5432']]])['valid'])->toBeTrue()
        ->and(tier2ValidateNodes([$strict], ['kv' => [['key' => 'env', 'value' => 'a'], ['key' => ' env ', 'value' => 'b']]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$strict], ['kv' => [['key' => '   ', 'value' => 'a']]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$strict], ['kv' => [['key' => 'a', 'value' => '1'], ['key' => 'b', 'value' => '2'], ['key' => 'c', 'value' => '3']]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$strict], ['kv' => ['env' => 'prod']])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$strict], ['kv' => [['key' => 'only_key']]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$strict], ['kv' => [['key' => 123, 'value' => 'val']]])['valid'])->toBeFalse();

    $nonUnique = KeyValue::make('kv')->uniqueKeys(false);
    expect(tier2ValidateNodes([$nonUnique], ['kv' => [['key' => 'tag', 'value' => 'a'], ['key' => 'tag', 'value' => 'b'], ['key' => '', 'value' => 'empty']]])['valid'])->toBeTrue();
});

it('round-trips KeyValue storeAsMap between model hydration and submit dehydration', function (): void {
    $user = TestUser::query()->create(['name' => 'KV User', 'email' => 'tier2-kv@test.local']);
    $record = (new Project)->forceFill([
        'id' => 42,
        'title' => 'KV Record',
        'metadata' => [
            'env' => 'prod',
            'retries' => 3,
            'flag' => true,
            'empty' => null,
        ],
    ]);

    $props = Tier2PluginKeyValueMapForm::make()
        ->forRecord($record)
        ->toInertiaProps(tier2RequestFor($user, '/tier2-plugin-kv-map-form', 'kv-hydrate'));

    $hydrated = $props['initialValues']['metadata'];
    expect($hydrated)->toBe([
        ['key' => 'env', 'value' => 'prod'],
        ['key' => 'retries', 'value' => '3'],
        ['key' => 'flag', 'value' => 'true'],
        ['key' => 'empty', 'value' => ''],
    ]);

    $alreadyListRecord = (new Project)->forceFill([
        'id' => 43,
        'title' => 'KV List Record',
        'metadata' => [['key' => 'a', 'value' => '1']],
    ]);
    $alreadyListProps = Tier2PluginKeyValueMapForm::make()
        ->forRecord($alreadyListRecord)
        ->toInertiaProps(tier2RequestFor($user, '/tier2-plugin-kv-map-form', 'kv-idempotent'));
    expect($alreadyListProps['initialValues']['metadata'])->toBe([['key' => 'a', 'value' => '1']]);

    $token = (string) Tier2PluginKeyValueMapForm::make()
        ->toInertiaProps(tier2RequestFor($user, '/tier2-plugin-kv-map-form', 'kv-submit'))['contextToken'];

    $submitReq = Request::create('/tier2-plugin-kv-map-form', 'POST', [
        'metadata' => $hydrated,
        'pairs' => [['key' => 'region', 'value' => 'us-east-1']],
    ]);
    $submitReq->headers->set('X-Form-Context-Token', $token);
    $submitReq->setUserResolver(static fn (): TestUser => $user);

    $result = Tier2PluginKeyValueMapForm::make()->submit($submitReq);
    expect($result['metadata'])->toBe([
        'env' => 'prod',
        'retries' => '3',
        'flag' => 'true',
        'empty' => '',
    ])->and($result['pairs'])->toBe([
        ['key' => 'region', 'value' => 'us-east-1'],
    ]);

    $emptyToken = (string) Tier2PluginKeyValueMapForm::make()
        ->toInertiaProps(tier2RequestFor($user, '/tier2-plugin-kv-map-form', 'kv-submit-empty'))['contextToken'];
    $emptyReq = Request::create('/tier2-plugin-kv-map-form', 'POST', [
        'metadata' => [],
    ]);
    $emptyReq->headers->set('X-Form-Context-Token', $emptyToken);
    $emptyReq->setUserResolver(static fn (): TestUser => $user);
    expect(Tier2PluginKeyValueMapForm::make()->submit($emptyReq)['metadata'])->toBe([]);

    $nullToken = (string) Tier2PluginKeyValueMapForm::make()
        ->toInertiaProps(tier2RequestFor($user, '/tier2-plugin-kv-map-form', 'kv-submit-null'))['contextToken'];
    $nullReq = Request::create('/tier2-plugin-kv-map-form', 'POST', [
        'metadata' => null,
    ]);
    $nullReq->headers->set('X-Form-Context-Token', $nullToken);
    $nullReq->setUserResolver(static fn (): TestUser => $user);
    expect(Tier2PluginKeyValueMapForm::make()->submit($nullReq)['metadata'])->toBeNull();
});

it('validates RankingField permutations, duplicates, unknown options, and strict types', function (): void {
    $stringRank = RankingField::make('rank')->options([
        'alpha' => 'Alpha',
        'beta' => 'Beta',
        'gamma' => 'Gamma',
    ]);

    expect(tier2ValidateNodes([$stringRank], ['rank' => null])['valid'])->toBeTrue()
        ->and(tier2ValidateNodes([$stringRank], ['rank' => []])['valid'])->toBeTrue()
        ->and(tier2ValidateNodes([$stringRank], ['rank' => ['gamma', 'alpha', 'beta']])['valid'])->toBeTrue()
        ->and(tier2ValidateNodes([$stringRank], ['rank' => ['beta', 'alpha']])['valid'])->toBeTrue()
        ->and(tier2ValidateNodes([$stringRank], ['rank' => ['alpha', 'alpha']])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$stringRank], ['rank' => ['alpha', 'delta']])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$stringRank], ['rank' => ['first' => 'alpha']])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$stringRank], ['rank' => [['alpha']]])['valid'])->toBeFalse();

    $intRank = RankingField::make('rank')->options([1 => 'First', 2 => 'Second', 3 => 'Third'])->required();
    expect(tier2ValidateNodes([$intRank], ['rank' => [3, 1, 2]])['valid'])->toBeTrue()
        ->and(tier2ValidateNodes([$intRank], ['rank' => ['1', 2]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$intRank], ['rank' => [1, 1]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$intRank], ['rank' => [1, 4]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$intRank], ['rank' => null])['valid'])->toBeFalse();
});

it('validates MatrixField row bounds, all column types, forbidden keys, and expandableDetailSchema sanitization', function (): void {
    $matrix = MatrixField::make('matrix')
        ->minRows(1)
        ->maxRows(3)
        ->columns([
            ['key' => 'title', 'label' => 'Title', 'type' => 'text', 'required' => true, 'min' => 2, 'max' => 20],
            ['key' => 'score', 'label' => 'Score', 'type' => 'number', 'required' => true, 'min' => 0, 'max' => 10],
            ['key' => 'priority', 'label' => 'Priority', 'type' => 'radio', 'options' => ['low' => 'Low', 'high' => 'High']],
            ['key' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => ['open' => 'Open', 'done' => 'Done']],
            ['key' => 'verified', 'label' => 'Verified', 'type' => 'checkbox'],
            ['key' => 'flags', 'label' => 'Flags', 'type' => 'checkbox', 'options' => ['a' => 'A', 'b' => 'B']],
        ])
        ->expandableDetailSchema([
            TextInput::make('note')->sanitize(['trim'])->rules(['required', 'min:3']),
            RichText::make('details'),
        ]);

    $validRow = [
        'key' => 'r1',
        '_rowKey' => 'rk_1',
        'label' => 'First Row',
        'title' => 'Alpha',
        'score' => '8.5',
        'priority' => 'high',
        'status' => 'open',
        'verified' => true,
        'flags' => ['a'],
        'note' => '  Trimmed detail  ',
        'details' => '<img src="javascript:alert(1)" onerror="evil()"><p onclick="x()">Safe</p>',
    ];

    $ok = tier2ValidateNodes([$matrix], ['matrix' => [$validRow]]);
    expect($ok['valid'])->toBeTrue()
        ->and($ok['data']['matrix'][0]['note'])->toBe('Trimmed detail')
        ->and($ok['data']['matrix'][0]['details'])->toBe('<p>Safe</p>');

    // Exact maxRows boundary (3) passes; 0 and 4 fail.
    expect(tier2ValidateNodes([$matrix], ['matrix' => [$validRow, $validRow, $validRow]])['valid'])->toBeTrue()
        ->and(tier2ValidateNodes([$matrix], ['matrix' => []])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$matrix], ['matrix' => [$validRow, $validRow, $validRow, $validRow]])['valid'])->toBeFalse();

    // Non-list and non-array rows fail.
    expect(tier2ValidateNodes([$matrix], ['matrix' => ['r1' => $validRow]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$matrix], ['matrix' => ['not-a-row']])['valid'])->toBeFalse();

    // Forbidden and unknown keys fail.
    expect(tier2ValidateNodes([$matrix], ['matrix' => [[...$validRow, '__proto__' => 'bad']]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$matrix], ['matrix' => [[...$validRow, 'constructor' => 'bad']]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$matrix], ['matrix' => [[...$validRow, 'prototype' => 'bad']]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$matrix], ['matrix' => [[...$validRow, 'unknown_col' => 'bad']]])['valid'])->toBeFalse();

    // Per-column validation failures.
    expect(tier2ValidateNodes([$matrix], ['matrix' => [[...$validRow, 'title' => '']]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$matrix], ['matrix' => [[...$validRow, 'title' => 'A']]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$matrix], ['matrix' => [[...$validRow, 'title' => str_repeat('X', 21)]]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$matrix], ['matrix' => [[...$validRow, 'title' => 123]]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$matrix], ['matrix' => [[...$validRow, 'score' => 'abc']]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$matrix], ['matrix' => [[...$validRow, 'score' => -0.1]]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$matrix], ['matrix' => [[...$validRow, 'score' => 10.1]]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$matrix], ['matrix' => [[...$validRow, 'score' => INF]]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$matrix], ['matrix' => [[...$validRow, 'priority' => 'urgent']]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$matrix], ['matrix' => [[...$validRow, 'status' => 'archived']]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$matrix], ['matrix' => [[...$validRow, 'verified' => 'yes']]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$matrix], ['matrix' => [[...$validRow, 'flags' => 'a']]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$matrix], ['matrix' => [[...$validRow, 'flags' => ['z']]]])['valid'])->toBeFalse();

    // Expandable detail schema nested validation runs after detail sanitization.
    $shortNote = tier2ValidateNodes([$matrix], ['matrix' => [[...$validRow, 'note' => '  ab  ']]]);
    expect($shortNote['valid'])->toBeFalse()
        ->and($shortNote['errors']['matrix'][0])->toContain('Row 0:');

    $missingNoteRow = $validRow;
    unset($missingNoteRow['note']);
    $missingNote = tier2ValidateNodes([$matrix], ['matrix' => [$missingNoteRow]]);
    expect($missingNote['valid'])->toBeFalse()
        ->and($missingNote['errors']['matrix'][0])->toContain('Row 0:');
});

it('validates MarkdownEditor maxLength and strips raw HTML outside code fences when allowHtml is false', function (): void {
    $restricted = MarkdownEditor::make('md')->maxLength(120)->allowHtml(false);

    expect(tier2ValidateNodes([$restricted], ['md' => str_repeat('a', 120)])['valid'])->toBeTrue()
        ->and(tier2ValidateNodes([$restricted], ['md' => str_repeat('a', 121)])['valid'])->toBeFalse();

    $input = implode("\n", [
        '> Quoted',
        'Check a < b.',
        'Inline `<script>keep()</script>` stays.',
        '```html',
        '<script>fenced()</script>',
        '```',
        '<script>alert(1)</script><img src="x" onerror="evil()"><iframe src="https://evil.test">bad</iframe><p onclick="x()">Safe</p>',
    ]);

    $sanitized = tier2ValidateNodes([MarkdownEditor::make('md')->allowHtml(false)], ['md' => $input]);
    expect($sanitized['valid'])->toBeTrue()
        ->and($sanitized['data']['md'])->toContain('> Quoted')
        ->and($sanitized['data']['md'])->toContain('Check a < b.')
        ->and($sanitized['data']['md'])->toContain('`<script>keep()</script>`')
        ->and($sanitized['data']['md'])->toContain('<script>fenced()</script>')
        ->and($sanitized['data']['md'])->toContain("\nSafe")
        ->and($sanitized['data']['md'])->not->toContain('<script>alert(1)</script>')
        ->and($sanitized['data']['md'])->not->toContain('onerror=')
        ->and($sanitized['data']['md'])->not->toContain('<iframe')
        ->and($sanitized['data']['md'])->not->toContain('onclick=');

    $permissive = MarkdownEditor::make('md')->allowHtml(true);
    $raw = '<p>Raw HTML</p><script>stay()</script>';
    expect(tier2ValidateNodes([$permissive], ['md' => $raw])['data']['md'])->toBe('<p>Raw HTML</p>');
});

it('validates SignatureField PNG magic bytes, 512 KB cap, forged SVG vectors, valid SVG sanitization, and requireTypedName', function (): void {
    $pngField = SignatureField::make('sig')->outputFormat('png');

    // Real PNG and exact 512 KB boundary pass.
    expect(tier2ValidateNodes([$pngField], ['sig' => tier2SignaturePayload('png', tier2ValidPngDataUrl())])['valid'])->toBeTrue()
        ->and(tier2ValidateNodes([$pngField], ['sig' => tier2SignaturePayload('png', tier2ValidPngDataUrl(524_288))])['valid'])->toBeTrue();

    // Spoofed bytes, truncated magic bytes, wrong MIME, invalid base64, and > 512 KB fail.
    expect(tier2ValidateNodes([$pngField], ['sig' => tier2SignaturePayload('png', 'data:image/png;base64,'.base64_encode('not-a-png'))])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$pngField], ['sig' => tier2SignaturePayload('png', 'data:image/png;base64,'.base64_encode('GIF89a123456'))])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$pngField], ['sig' => tier2SignaturePayload('png', 'data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a"))])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$pngField], ['sig' => tier2SignaturePayload('png', tier2ValidPngDataUrl(524_289))])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$pngField], ['sig' => tier2SignaturePayload('png', tier2ValidPngDataUrl(600_000))])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$pngField], ['sig' => tier2SignaturePayload('png', tier2SvgDataUrl('<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0"/></svg>'))])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$pngField], ['sig' => tier2SignaturePayload('png', 'data:image/png;base64,***bad***')])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$pngField], ['sig' => tier2SignaturePayload('svg', tier2ValidPngDataUrl())])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$pngField], ['sig' => tier2SignaturePayload('png', tier2ValidPngDataUrl(), strokesCount: -1)])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$pngField], ['sig' => tier2SignaturePayload('png', tier2ValidPngDataUrl(), signedAt: 'not-a-date')])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$pngField], ['sig' => tier2SignaturePayload('png', tier2ValidPngDataUrl(), signedAt: '2026-02-30T12:00:00Z')])['valid'])->toBeFalse();

    // Forged SVGs fail validation.
    $svgField = SignatureField::make('sig')->outputFormat('svg');
    $forgedSvgs = [
        '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><path d="M0 0 L10 10"/></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg"><foreignObject><div>bad</div></foreignObject></svg>',
        '<!DOCTYPE svg SYSTEM "http://evil.test/dtd"><svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0"/></svg>',
        '<!DOCTYPE svg [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"><path d="&xxe;"/></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0" onclick="alert(1)"/></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg"><image href="https://evil.test/x.png"/></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0" stroke="url(#x)"/></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><path d="'.str_repeat('M0 0 ', 110_000).'"/></svg>',
    ];

    foreach ($forgedSvgs as $forgedSvg) {
        expect(tier2ValidateNodes([$svgField], ['sig' => tier2SignaturePayload('svg', tier2SvgDataUrl($forgedSvg))])['valid'])->toBeFalse();
    }

    // Valid path-only SVG passes validation and sanitizes during dehydration.
    $validSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 80" width="200" height="80" role="img" aria-label="Sign"><path d="M10 40 L90 20 L180 50" fill="none" stroke="#0f172a" stroke-width="2"/></svg>';
    $validPayload = tier2SignaturePayload('svg', tier2SvgDataUrl($validSvg));
    expect(tier2ValidateNodes([$svgField], ['sig' => $validPayload])['valid'])->toBeTrue();

    $dehydrate = $svgField->getDehydrateCallback();
    expect($dehydrate)->not->toBeNull();
    $dehydrated = $dehydrate($validPayload, []);
    $decodedCleanSvg = base64_decode(substr((string) $dehydrated['dataUrl'], strlen('data:image/svg+xml;base64,')), true);
    expect($decodedCleanSvg)->toBeString()
        ->and($decodedCleanSvg)->toContain('<path d="M10 40 L90 20 L180 50"')
        ->and($decodedCleanSvg)->toContain('role="img"')
        ->and($decodedCleanSvg)->toContain('aria-label="Sign"');

    // requireTypedName enforcement and optional metadata typing.
    $typedSig = SignatureField::make('sig')->outputFormat('png')->requireTypedName();
    expect(tier2ValidateNodes([$typedSig], ['sig' => tier2SignaturePayload('png', tier2ValidPngDataUrl())])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$typedSig], ['sig' => tier2SignaturePayload('png', tier2ValidPngDataUrl(), typedName: '   ')])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$typedSig], ['sig' => tier2SignaturePayload('png', tier2ValidPngDataUrl(), typedName: 'Jane Doe')])['valid'])->toBeTrue();

    $badMetaPayload = tier2SignaturePayload('png', tier2ValidPngDataUrl());
    $badMetaPayload['typedName'] = 123;
    expect(tier2ValidateNodes([$pngField], ['sig' => $badMetaPayload])['valid'])->toBeFalse();

    $badConsentPayload = tier2SignaturePayload('png', tier2ValidPngDataUrl());
    $badConsentPayload['consentText'] = ['nope'];
    expect(tier2ValidateNodes([$pngField], ['sig' => $badConsentPayload])['valid'])->toBeFalse();
});

it('sanitizes RichText XSS vectors, preserves mention chips, and narrows allowedTags without widening', function (): void {
    $richText = RichText::make('body');
    $xssResult = tier2ValidateNodes(
        [$richText],
        ['body' => '<img src="javascript:alert(1)" onerror="evil()"><p onclick="x()">Safe</p>'],
    );
    expect($xssResult['valid'])->toBeTrue()
        ->and($xssResult['data']['body'])->toBe('<p>Safe</p>');

    $mentionResult = tier2ValidateNodes(
        [$richText],
        ['body' => '<p>cc <span class="evil fb-mention extra" data-mention-id="u_1" data-mention-label="Alice Mercer" data-foo="bar" onclick="x()">@Alice Mercer</span></p>'],
    );
    expect($mentionResult['valid'])->toBeTrue()
        ->and($mentionResult['data']['body'])->toBe('<p>cc <span class="fb-mention" data-mention-id="u_1" data-mention-label="Alice Mercer">@Alice Mercer</span></p>');

    $narrowed = RichText::make('body')->allowedTags(['p', 'strong', 'script']);
    $narrowedResult = tier2ValidateNodes(
        [$narrowed],
        ['body' => '<p><strong>Keep</strong> <em>Unwrap</em><script>alert(1)</script></p>'],
    );
    expect($narrowedResult['valid'])->toBeTrue()
        ->and($narrowedResult['data']['body'])->toBe('<p><strong>Keep</strong> Unwrap</p>');
});

it('authorizes RichText @Mentions HTTP POST via ContextTokenPayload allowedProviders and denies canEdit(false), canSee(false), and wrong fields', function (): void {
    $user = TestUser::query()->create(['name' => 'Regular User', 'email' => 'tier2-mentions@test.local', 'role' => 'user']);
    $admin = TestUser::query()->create(['name' => 'Admin User', 'email' => 'tier2-mentions-admin@test.local', 'role' => 'admin']);

    $userSerialized = Tier2PluginMentionsForm::make()->toInertiaProps(tier2RequestFor($user, '/tier2-plugin-mentions-form', 'mentions-user'));
    $userToken = (string) $userSerialized['contextToken'];
    $userSchema = collect($userSerialized['schema'])->keyBy('name');

    expect($userSchema['body']['props']['mentions']['endpoint'])
        ->toBe('/_form-builder/tier2-plugin-mentions-form/fields/body.__mentions/options');

    // Editable RichText mention provider responds 200 with filtered results.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $userToken)
        ->postJson('/_form-builder/tier2-plugin-mentions-form/fields/body.__mentions/options', ['search' => 'Alice'])
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.value', 'u_1')
        ->assertJsonPath('data.0.label', 'Alice Mercer');

    // Non-admin cannot see admin-only mention option; admin can.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $userToken)
        ->postJson('/_form-builder/tier2-plugin-mentions-form/fields/body.__mentions/options', ['search' => 'Root Admin'])
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $adminToken = (string) Tier2PluginMentionsForm::make()->toInertiaProps(tier2RequestFor($admin, '/tier2-plugin-mentions-form', 'mentions-admin'))['contextToken'];
    $this->actingAs($admin)
        ->withHeader('X-Form-Context-Token', $adminToken)
        ->postJson('/_form-builder/tier2-plugin-mentions-form/fields/body.__mentions/options', ['search' => 'Root Admin'])
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.value', 'u_admin');

    // canEdit(false), canSee(false), and wrong field all return 403 forbidden_provider.
    foreach (['locked_body.__mentions', 'hidden_body.__mentions', 'notes.__mentions'] as $forbiddenField) {
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $userToken)
            ->postJson("/_form-builder/tier2-plugin-mentions-form/fields/{$forbiddenField}/options", ['search' => 'Alice'])
            ->assertForbidden()
            ->assertJsonPath('error', 'forbidden_provider');
    }

    // Missing context token returns 403.
    $this->actingAs($user)
        ->withoutHeader('X-Form-Context-Token')
        ->postJson('/_form-builder/tier2-plugin-mentions-form/fields/body.__mentions/options', ['search' => 'Alice'])
        ->assertForbidden();
});

it('exports valid Draft 2020-12 JSON Schema properties for all 10 Tier 2 fields via ProvidesJsonSchema', function (): void {
    $form = Tier2PluginKitchenSinkForm::make();
    $exporter = app(JsonSchemaExporter::class);

    $defaultSchema = $exporter->exportJsonSchema($form);
    expect($defaultSchema['$schema'])->toBe('https://json-schema.org/draft/2020-12/schema')
        ->and($defaultSchema['properties'])->not->toHaveKey('otp');

    $schema = $exporter->exportJsonSchema($form, includeSensitive: true);
    $props = $schema['properties'];

    expect($schema['$schema'])->toBe('https://json-schema.org/draft/2020-12/schema')
        ->and($props)->toHaveKeys([
            'slider',
            'slider_range',
            'rating',
            'rating_half',
            'color_hex',
            'color_oklch',
            'otp',
            'key_value',
            'ranking',
            'matrix',
            'markdown',
            'signature_png',
            'signature_svg',
            'rich_text',
        ]);

    expect($props['slider'])->toMatchArray(['type' => ['number', 'null'], 'minimum' => 10, 'maximum' => 50])
        ->and($props['slider_range'])->toMatchArray([
            'type' => ['array', 'null'],
            'minItems' => 2,
            'maxItems' => 2,
            'items' => ['type' => 'number', 'minimum' => 10, 'maximum' => 50],
        ])
        ->and($props['rating'])->toMatchArray(['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 5, 'multipleOf' => 1])
        ->and($props['rating_half'])->toMatchArray(['type' => ['number', 'null'], 'minimum' => 0.5, 'maximum' => 5, 'multipleOf' => 0.5])
        ->and($props['color_hex']['type'])->toBe(['string', 'null'])
        ->and($props['color_hex']['maxLength'])->toBe(64)
        ->and($props['color_hex'])->toHaveKey('pattern')
        ->and($props['color_oklch']['type'])->toBe(['string', 'null'])
        ->and($props['color_oklch'])->toHaveKey('pattern')
        ->and($props['otp'])->toMatchArray([
            'type' => ['string', 'null'],
            'minLength' => 6,
            'maxLength' => 6,
            'pattern' => '^[0-9]{6}$',
            'writeOnly' => true,
        ])
        ->and($props['otp'])->not->toHaveKeys(['default', 'examples'])
        ->and($props['key_value'])->toMatchArray(['type' => ['array', 'null'], 'maxItems' => 5])
        ->and($props['key_value']['items'])->toMatchArray([
            'type' => 'object',
            'required' => ['key', 'value'],
            'additionalProperties' => false,
        ])
        ->and($props['ranking'])->toMatchArray([
            'type' => ['array', 'null'],
            'uniqueItems' => true,
            'items' => ['type' => 'string', 'enum' => ['alpha', 'beta', 'gamma']],
        ])
        ->and($props['matrix'])->toMatchArray(['type' => ['array', 'null'], 'minItems' => 1, 'maxItems' => 4])
        ->and($props['matrix']['items']['required'])->toBe(['title', 'score', 'priority'])
        ->and($props['matrix']['items']['properties']['detail_note'])->toBe(['type' => 'string', 'contentMediaType' => 'text/html'])
        ->and($props['markdown'])->toMatchArray(['type' => ['string', 'null'], 'contentMediaType' => 'text/markdown', 'maxLength' => 120])
        ->and($props['signature_png']['type'])->toBe(['object', 'null'])
        ->and($props['signature_png']['additionalProperties'])->toBeFalse()
        ->and($props['signature_png']['properties']['format'])->toBe(['const' => 'png'])
        ->and($props['signature_png']['required'])->toContain('typedName')
        ->and($props['signature_svg']['properties']['format'])->toBe(['const' => 'svg'])
        ->and($props['signature_svg']['required'])->not->toContain('typedName')
        ->and($props['rich_text'])->toMatchArray(['type' => ['string', 'null'], 'contentMediaType' => 'text/html']);
});

it('generates deterministic fake data for all 10 Tier 2 fields that passes FormValidator and submit()', function (): void {
    $form = Tier2PluginKitchenSinkForm::make();
    $generator = app(FakeDataGenerator::class);

    $first = $generator->generate($form, seed: 42);
    $second = $generator->generate($form, seed: 42);

    expect($first)->toBe($second)
        ->and($first)->toHaveKeys([
            'slider',
            'slider_range',
            'rating',
            'rating_half',
            'color_hex',
            'color_oklch',
            'otp',
            'key_value',
            'ranking',
            'matrix',
            'markdown',
            'signature_png',
            'signature_svg',
            'rich_text',
        ]);

    $validation = app(FormValidator::class)->validate(
        nodes: $form->resolvedSchema(),
        data: $first,
        formId: $form->id(),
    );

    expect($validation['valid'])->toBeTrue()
        ->and($validation['errors'])->toBe([]);

    $user = TestUser::query()->create(['name' => 'Fake Submit User', 'email' => 'tier2-fake@test.local']);
    $token = (string) Tier2PluginKitchenSinkForm::make()->toInertiaProps(tier2RequestFor($user, '/tier2-plugin-kitchen-sink', 'fake'))['contextToken'];

    $submitReq = Request::create('/tier2-plugin-kitchen-sink', 'POST', $first);
    $submitReq->headers->set('X-Form-Context-Token', $token);
    $submitReq->setUserResolver(static fn (): TestUser => $user);

    $submitted = Tier2PluginKitchenSinkForm::make()->submit($submitReq);
    expect($submitted['key_value'])->toBe(['sample_key' => 'sample_value'])
        ->and($submitted['signature_png']['typedName'])->toBe('Sample Signer')
        ->and($submitted['signature_svg']['format'])->toBe('svg');
});

it('reports ProvidesLintChecks errors and warnings on misconfigured Tier 2 fields and passes clean forms', function (): void {
    $linter = app(FormLinter::class);

    $clean = $linter->lint(Tier2PluginKitchenSinkForm::make(), 'tier2-plugin-kitchen-sink');
    expect($clean['ok'])->toBeTrue()
        ->and($clean['diagnostics'])->toBe([]);

    $bad = $linter->lint(Tier2PluginMisconfiguredForm::make(), 'tier2-plugin-misconfigured-form');
    expect($bad['ok'])->toBeFalse();

    $byRule = collect($bad['diagnostics'])->groupBy('rule');

    expect($byRule->has('invalid_slider_range'))->toBeTrue()
        ->and($byRule['invalid_slider_range']->first()['severity'])->toBe('error')
        ->and($byRule['invalid_slider_range']->pluck('path')->all())->toContain('slider_bad_range', 'slider_equal_bounds')
        ->and($byRule->has('invalid_slider_step'))->toBeTrue()
        ->and($byRule['invalid_slider_step']->first()['severity'])->toBe('error')
        ->and($byRule->has('invalid_slider_bounds'))->toBeTrue()
        ->and($byRule['invalid_slider_bounds']->first()['severity'])->toBe('error')
        ->and($byRule->has('invalid_rating_max'))->toBeTrue()
        ->and($byRule['invalid_rating_max']->first()['severity'])->toBe('error')
        ->and($byRule->has('invalid_rating_icon'))->toBeTrue()
        ->and($byRule['invalid_rating_icon']->first()['severity'])->toBe('error')
        ->and($byRule->has('invalid_color_swatch'))->toBeTrue()
        ->and($byRule['invalid_color_swatch']->first()['severity'])->toBe('error')
        ->and($byRule->has('invalid_color_format'))->toBeTrue()
        ->and($byRule['invalid_color_format']->first()['severity'])->toBe('error')
        ->and($byRule->has('key_value_map_non_unique_keys'))->toBeTrue()
        ->and($byRule['key_value_map_non_unique_keys']->first()['severity'])->toBe('warning')
        ->and($byRule->has('ranking_empty_options'))->toBeTrue()
        ->and($byRule['ranking_empty_options']->first()['severity'])->toBe('warning')
        ->and($byRule->has('matrix_invalid_row_bounds'))->toBeTrue()
        ->and($byRule['matrix_invalid_row_bounds']->first()['severity'])->toBe('error')
        ->and($byRule->has('matrix_duplicate_column_key'))->toBeTrue()
        ->and($byRule['matrix_duplicate_column_key']->first()['severity'])->toBe('error')
        ->and($byRule->has('matrix_invalid_summary'))->toBeTrue()
        ->and($byRule['matrix_invalid_summary']->first()['severity'])->toBe('error')
        ->and($byRule->has('matrix_invalid_column_type'))->toBeTrue()
        ->and($byRule['matrix_invalid_column_type']->first()['severity'])->toBe('warning')
        ->and($byRule->has('matrix_invalid_column_key'))->toBeTrue()
        ->and($byRule['matrix_invalid_column_key']->first()['severity'])->toBe('error')
        ->and($byRule->has('signature_small_dimensions'))->toBeTrue()
        ->and($byRule['signature_small_dimensions']->first()['severity'])->toBe('warning')
        ->and($byRule->has('signature_invalid_pen_color'))->toBeTrue()
        ->and($byRule['signature_invalid_pen_color']->first()['severity'])->toBe('warning')
        ->and($byRule->has('signature_invalid_background_color'))->toBeTrue()
        ->and($byRule['signature_invalid_background_color']->first()['severity'])->toBe('warning')
        ->and($byRule->has('richtext_invalid_image_width_bounds'))->toBeTrue()
        ->and($byRule['richtext_invalid_image_width_bounds']->pluck('path')->all())->toContain('rt_bad_widths', 'matrix_bad.*.nested_bad')
        ->and($byRule->has('richtext_unknown_mention_provider'))->toBeTrue()
        ->and($byRule['richtext_unknown_mention_provider']->first()['severity'])->toBe('warning');
});

it('throws ValidationException on submit when forged SignatureField SVG is supplied', function (): void {
    $user = TestUser::query()->create(['name' => 'Sig Submit User', 'email' => 'tier2-sig-submit@test.local']);
    $token = (string) Tier2PluginKitchenSinkForm::make()->toInertiaProps(tier2RequestFor($user, '/tier2-plugin-kitchen-sink', 'sig-submit'))['contextToken'];

    $req = Request::create('/tier2-plugin-kitchen-sink', 'POST', [
        'signature_svg' => tier2SignaturePayload(
            'svg',
            tier2SvgDataUrl('<svg xmlns="http://www.w3.org/2000/svg"><foreignObject><div>xss</div></foreignObject></svg>'),
        ),
    ]);
    $req->headers->set('X-Form-Context-Token', $token);
    $req->setUserResolver(static fn (): TestUser => $user);

    expect(static fn () => Tier2PluginKitchenSinkForm::make()->submit($req))
        ->toThrow(ValidationException::class);
});

it('enforces MatrixField expandableDetailSchema authorization, security, feature flags, JSON Schema, and shouldSave rules', function (): void {
    $sharedMatrix = MatrixField::make('matrix')
        ->label('Matrix')
        ->columns([
            ['key' => 'title', 'label' => 'Title', 'type' => 'text', 'required' => true],
        ])
        ->expandableDetailSchema([
            TextInput::make('public_note')->label('Public Note'),
            TextInput::make('hidden_secret')->label('Hidden Secret')->canSee(false),
            TextInput::make('readonly_note')->label('Readonly Note')->canEdit(false),
            TextInput::make('sensitive_pin')->label('Sensitive PIN')->sensitive(),
            TextInput::make('redacted_token')->label('Redacted Token')->redacted(),
            TextInput::make('encrypted_ssn')->label('Encrypted SSN')->encrypted(),
            TextInput::make('pro_note')->label('Pro Note')->whenFeature('pro'),
            TextInput::make('ephemeral_note')->label('Ephemeral Note')->dehydrated(false),
        ]);

    $form = new class($sharedMatrix) extends AbstractForm
    {
        public function __construct(private readonly MatrixField $matrix) {}

        public function id(): string
        {
            return 'matrix-detail-security-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/matrix-detail-security-form', 'POST');
        }

        public function schema(): array
        {
            return [$this->matrix];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    // JSON Schema omits hidden and sensitive/redacted/encrypted detail fields, includes row meta keys, and closes additionalProperties when columns are declared.
    $jsonSchema = $sharedMatrix->toJsonSchemaProperty();
    $itemProps = $jsonSchema['items']['properties'];
    expect($jsonSchema['items']['additionalProperties'])->toBeFalse()
        ->and($itemProps)->toHaveKeys(['title', 'public_note', 'key', '_rowKey', 'label'])
        ->and($itemProps)->not->toHaveKeys(['hidden_secret', 'sensitive_pin', 'redacted_token', 'encrypted_ssn']);

    // Column-less matrix keeps additionalProperties open.
    $openMatrix = MatrixField::make('open_matrix');
    expect($openMatrix->toJsonSchemaProperty()['items']['additionalProperties'])->toBeTrue();

    // JsonSchemaExporter honors authContext-dependent canSee closures on detail fields.
    $closureMatrix = MatrixField::make('closure_matrix')
        ->columns([['key' => 'title', 'label' => 'Title', 'type' => 'text']])
        ->expandableDetailSchema([
            TextInput::make('admin_only')->canSee(static fn (array $ctx): bool => ($ctx['role'] ?? null) === 'admin'),
        ]);
    $exporter = app(JsonSchemaExporter::class);
    $closureForm = new class($closureMatrix) extends AbstractForm
    {
        public function __construct(private readonly MatrixField $matrix) {}

        public function id(): string
        {
            return 'matrix-closure-form';
        }

        public function schema(): array
        {
            return [$this->matrix];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };
    $exportedDefault = $exporter->exportJsonSchema($closureForm, request: null, includeSensitive: false);
    expect($exportedDefault['properties']['closure_matrix']['items']['properties'])->not->toHaveKey('admin_only');

    // Serialized props omit canSee(false) detail fields.
    $matrixUser = TestUser::query()->create(['name' => 'Matrix User', 'email' => 'matrix-sec@test.local']);
    $props = $form->toInertiaProps(tier2RequestFor($matrixUser, '/matrix-detail-security-form', 'matrix-sec'));
    $serializedMatrix = $props['schema'][0];
    $detailNames = array_column($serializedMatrix['props']['expandableDetailSchema'], 'name');
    expect($detailNames)->toContain('public_note', 'readonly_note')
        ->and($detailNames)->not->toContain('hidden_secret');

    // Security paths include detail fields for sensitive, redacted, and encrypted checks.
    expect($form->getSensitivePaths())->toBe(['matrix.*.sensitive_pin'])
        ->and($form->getEncryptedPaths())->toBe(['matrix.*.encrypted_ssn'])
        ->and($form->getRedactedPaths())->toBe(['matrix.*.sensitive_pin', 'matrix.*.redacted_token', 'matrix.*.encrypted_ssn']);

    // InertiaHistoryEncryptor detects sensitive detail fields inside MatrixField.
    expect((new InertiaHistoryEncryptor)->hasSensitiveNodes([$sharedMatrix]))->toBeTrue();

    // Feature-flag pruning clones MatrixField immutably without mutating the original instance.
    $serializer = app(SchemaSerializer::class);
    $pruned = $serializer->resolveEffectiveSchema($form);
    expect($sharedMatrix->getExpandableDetailSchema())->toHaveCount(8)
        ->and($pruned)->toBeArray();

    $mockGate = new FeatureFlagGate(new class implements FeatureFlagResolverContract
    {
        public function active(string $feature, mixed $scope = null): bool
        {
            return false;
        }
    });
    $originalDetailCount = count($sharedMatrix->getExpandableDetailSchema());
    $pruner = new ReflectionMethod($serializer, 'pruneFeatureGatedNodes');
    $prunedPaths = [];
    $prunedNodes = $pruner->invokeArgs($serializer, [[$sharedMatrix], $mockGate, null, null, &$prunedPaths, true]);
    expect($prunedNodes[0])->toBeInstanceOf(MatrixField::class)
        ->and($prunedNodes[0])->not->toBe($sharedMatrix)
        ->and($sharedMatrix->getExpandableDetailSchema())->toHaveCount($originalDetailCount)
        ->and(array_map(static fn ($f): string => $f->getName(), $prunedNodes[0]->getExpandableDetailSchema()))->not->toContain('pro_note')
        ->and($prunedPaths)->toContain('matrix.*.pro_note');

    // Strip feature-gated detail values inside matrix rows.
    $stripper = new ReflectionMethod($serializer, 'stripPrunedFeatureValues');
    $matrixValues = ['matrix' => [['title' => 'Row A', 'public_note' => 'keep', 'pro_note' => 'drop']]];
    $stripper->invokeArgs($serializer, [[$sharedMatrix], $mockGate, null, &$matrixValues, null]);
    expect($matrixValues['matrix'][0])->toHaveKey('public_note', 'keep')
        ->and($matrixValues['matrix'][0])->not->toHaveKey('pro_note');

    // Strip unauthorized/readonly detail fields on submit and omit shouldSave(false) from extractPersistableData().
    $validation = app(FormValidator::class)->validate(
        nodes: [$sharedMatrix],
        data: [
            'matrix' => [[
                'title' => 'Row A',
                'public_note' => 'Visible',
                'hidden_secret' => 'forged-hidden',
                'readonly_note' => 'forged-readonly',
                'ephemeral_note' => 'drop-me',
            ]],
        ],
        originalState: [
            'matrix' => [[
                'title' => 'Row A',
                'readonly_note' => 'original-readonly',
            ]],
        ],
        formId: 'matrix-detail-security-form',
    );
    expect($validation['valid'])->toBeTrue()
        ->and($validation['data']['matrix'][0])->not->toHaveKey('hidden_secret')
        ->and($validation['data']['matrix'][0]['readonly_note'])->toBe('original-readonly');

    $persistable = $form->extractPersistableData($validation['data'], $validation['data'], [$sharedMatrix]);
    expect($persistable['matrix'][0])->not->toHaveKey('ephemeral_note')
        ->and($persistable['matrix'][0]['public_note'])->toBe('Visible');
});

it('rejects extra keys and forbidden keys in KeyValue rows and blank or zero-stroke SVGs in SignatureField', function (): void {
    $kv = KeyValue::make('headers');
    expect(tier2ValidateNodes([$kv], ['headers' => [['key' => 'X-Test', 'value' => 'ok', 'extra' => 'bad']]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$kv], ['headers' => [['key' => '__proto__', 'value' => 'pollute']]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$kv], ['headers' => [['key' => 'constructor', 'value' => 'pollute']]])['valid'])->toBeFalse()
        ->and(tier2ValidateNodes([$kv], ['headers' => [['key' => 'prototype', 'value' => 'pollute']]])['valid'])->toBeFalse();

    $svgField = SignatureField::make('sig')->outputFormat('svg');
    foreach ([
        '<svg xmlns="http://www.w3.org/2000/svg"></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg"><path d="   "/></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg"><circle cx="10" cy="10" r="0"/></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg"><rect x="0" y="0" width="0" height="5"/></svg>',
    ] as $blankSvg) {
        expect(tier2ValidateNodes([$svgField], ['sig' => tier2SignaturePayload('svg', tier2SvgDataUrl($blankSvg))])['valid'])->toBeFalse();
    }
});

it('omits RichText mentionsEndpoint when non-editable, avoids protocol-relative URLs for empty routePrefix, and keeps RankingField allowTies wire-safe', function (): void {
    $user = TestUser::query()->create(['name' => 'RO Mentions User', 'email' => 'ro-mentions@test.local', 'role' => 'user']);
    $props = Tier2PluginMentionsForm::make()->toInertiaProps(tier2RequestFor($user, '/tier2-plugin-mentions-form', 'ro-mentions'));
    $schema = collect($props['schema'])->keyBy('name');

    expect($schema['locked_body']['props']['mentions']['endpoint'])->toBe('')
        ->and($schema['body']['props']['mentions']['endpoint'])->toBe('/_form-builder/tier2-plugin-mentions-form/fields/body.__mentions/options');

    // Empty routePrefix produces single-slash URLs (never protocol-relative "//...").
    $emptyPrefixForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'empty-prefix-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/empty-prefix-form', 'POST')
                ->templates(true)
                ->revisions(true);
        }

        public function schema(): array
        {
            return [
                RichText::make('body')->mentions(FakeUserProvider::class),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $serializer = app(SchemaSerializer::class);
    $serialized = $serializer->serialize($emptyPrefixForm);
    $routeUrl = new ReflectionMethod($serializer, 'routeUrl');
    expect($routeUrl->invoke($serializer, '', 'empty-prefix-form/autosave'))->toBe('/empty-prefix-form/autosave')
        ->and($routeUrl->invoke($serializer, '/', 'empty-prefix-form/drafts'))->toBe('/empty-prefix-form/drafts')
        ->and($serialized['autosave']['endpoint'])->not->toStartWith('//');

    // RankingField::allowTies() stays consistent with duplicate-free validation and wire contract.
    $ranking = RankingField::make('rank')->options(['a' => 'A', 'b' => 'B'])->allowTies(true);
    expect($ranking->allowsTies())->toBeTrue()
        ->and($ranking->toArray()['props']['allowTies'])->toBeFalse()
        ->and(tier2ValidateNodes([$ranking], ['rank' => ['a', 'a']])['valid'])->toBeFalse();
});

it('strips RichText img tags when allowImages(false) is set', function (): void {
    $field = RichText::make('body')->allowImages(false);
    $result = tier2ValidateNodes([$field], ['body' => '<p>Hello<img src="https://example.com/pic.png" alt="pic"></p>']);

    expect($result['valid'])->toBeTrue()
        ->and($result['data']['body'])->toBe('<p>Hello</p>');
});

it('returns 422 validation errors instead of 500 for oversized RichText and MarkdownEditor payloads', function (): void {
    $oversized = str_repeat('a', HtmlSanitizer::MAX_INPUT_BYTES + 1);

    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'oversized-rich-md-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/oversized-rich-md-form', 'POST');
        }

        public function schema(): array
        {
            return [
                RichText::make('body')->required(),
                MarkdownEditor::make('md')->maxLength(500),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $user = TestUser::query()->create(['name' => 'Big Payload User', 'email' => 'big-payload@test.local']);
    $token = (string) $form->toInertiaProps(tier2RequestFor($user, '/oversized-rich-md-form', 'big'))['contextToken'];

    $req = Request::create('/oversized-rich-md-form', 'POST', [
        'body' => $oversized,
        'md' => $oversized,
    ]);
    $req->headers->set('X-Form-Context-Token', $token);
    $req->setUserResolver(static fn (): TestUser => $user);

    try {
        $form->submit($req);
        $this->fail('Expected ValidationException for oversized RichText/MarkdownEditor payloads.');
    } catch (ValidationException $exception) {
        expect($exception->status)->toBe(422)
            ->and($exception->errors())->toHaveKeys(['body', 'md']);
    }
});

it('returns 422 validation errors instead of 500 for deeply nested RichText HTML', function (): void {
    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'deep-rich-text-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/deep-rich-text-form', 'POST');
        }

        public function schema(): array
        {
            return [
                RichText::make('body')->required(),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $user = TestUser::query()->create(['name' => 'Deep HTML User', 'email' => 'deep-html@test.local']);
    $token = (string) $form->toInertiaProps(tier2RequestFor($user, '/deep-rich-text-form', 'deep'))['contextToken'];

    $req = Request::create('/deep-rich-text-form', 'POST', [
        'body' => str_repeat('<div>', 500).'x'.str_repeat('</div>', 500),
    ]);
    $req->headers->set('X-Form-Context-Token', $token);
    $req->setUserResolver(static fn (): TestUser => $user);

    try {
        $form->submit($req);
        $this->fail('Expected ValidationException for deeply nested RichText payload.');
    } catch (ValidationException $exception) {
        expect($exception->status)->toBe(422)
            ->and($exception->errors())->toHaveKey('body');
    }
});

it('exports authorized and writeOnly sensitive MatrixField detail fields in JSON Schema and skips hidden required detail validation', function (): void {
    $matrix = MatrixField::make('matrix')
        ->columns([
            ['key' => 'title', 'label' => 'Title', 'type' => 'text', 'required' => true],
        ])
        ->expandableDetailSchema([
            TextInput::make('admin_note')->canSee(static fn (array $ctx): bool => ($ctx['role'] ?? null) === 'admin' || (($ctx['user']->role ?? null) === 'admin'))->required(),
            TextInput::make('hidden_req')->canSee(false)->required(),
            TextInput::make('sensitive_pin')->sensitive(),
            TextInput::make('redacted_token')->redacted(),
            TextInput::make('encrypted_ssn')->encrypted(),
        ]);

    $form = new class($matrix) extends AbstractForm
    {
        public function __construct(private readonly MatrixField $matrix) {}

        public function id(): string
        {
            return 'matrix-auth-sensitive-schema-form';
        }

        public function schema(): array
        {
            return [$this->matrix];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $authorizedSchema = $matrix->toJsonSchemaPropertyForContext(['role' => 'admin'], false);
    expect($authorizedSchema['items']['properties'])->toHaveKey('admin_note')
        ->and($authorizedSchema['items']['properties'])->not->toHaveKeys(['hidden_req', 'sensitive_pin', 'redacted_token', 'encrypted_ssn']);

    $adminUser = TestUser::query()->create(['name' => 'Matrix Admin', 'email' => 'matrix-admin@test.local', 'role' => 'admin']);
    $exporter = app(JsonSchemaExporter::class);
    $exportedSensitive = $exporter->exportJsonSchema(
        $form,
        request: tier2RequestFor($adminUser, '/matrix-auth-sensitive-schema-form', 'matrix-admin'),
        includeSensitive: true,
    );
    $exportedProps = $exportedSensitive['properties']['matrix']['items']['properties'];

    expect($exportedProps)->toHaveKeys(['admin_note', 'sensitive_pin', 'redacted_token', 'encrypted_ssn'])
        ->and($exportedProps)->not->toHaveKey('hidden_req')
        ->and($exportedProps['sensitive_pin']['writeOnly'] ?? null)->toBeTrue()
        ->and($exportedProps['redacted_token']['writeOnly'] ?? null)->toBeTrue()
        ->and($exportedProps['encrypted_ssn']['writeOnly'] ?? null)->toBeTrue();

    // Hidden required detail fields never trigger required errors for unauthorized users or direct calls.
    $regularUser = TestUser::query()->create(['name' => 'Matrix Regular', 'email' => 'matrix-regular@test.local', 'role' => 'user']);
    $nonAdminValidation = app(FormValidator::class)->validate(
        nodes: [$matrix],
        data: ['matrix' => [['title' => 'Row A']]],
        context: ['user' => $regularUser, 'role' => 'user'],
        formId: 'matrix-auth-sensitive-schema-form',
    );
    expect($nonAdminValidation['valid'])->toBeTrue();

    // Authorized users still have closure-gated required detail fields validated.
    $adminValidation = app(FormValidator::class)->validate(
        nodes: [$matrix],
        data: ['matrix' => [['title' => 'Row A']]],
        context: ['user' => $adminUser, 'role' => 'admin'],
        formId: 'matrix-auth-sensitive-schema-form',
    );
    expect($adminValidation['valid'])->toBeFalse();
    expect(implode(' ', $adminValidation['errors']['matrix'] ?? []))->toContain('admin note')->not->toContain('hidden req');
});

it('rejects unexpected extra keys in SignatureField payloads', function (): void {
    $sigField = SignatureField::make('sig')->outputFormat('png');
    $pngData = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    $payload = tier2SignaturePayload('png', $pngData);
    $payload['extra'] = 'unexpected';

    $result = tier2ValidateNodes([$sigField], ['sig' => $payload]);

    expect($result['valid'])->toBeFalse();
});
