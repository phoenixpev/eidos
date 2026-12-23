<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Address\Address;
use Eidos\Forms\Address\AddressProviderManager;
use Eidos\Forms\Address\AddressQuery;
use Eidos\Forms\Address\AddressSuggestion;
use Eidos\Forms\Address\GooglePlacesAddressProvider;
use Eidos\Forms\Address\LoqateAddressProvider;
use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\DataProviders\AddressLookupProvider;
use Eidos\Forms\DataProviders\LookupContext;
use Eidos\Forms\Enums\AddressPart;
use Eidos\Forms\Enums\AmountMismatch;
use Eidos\Forms\Enums\CodeLanguage;
use Eidos\Forms\Enums\PaymentStatus;
use Eidos\Forms\Enums\PhoneDisplayFormat;
use Eidos\Forms\Enums\PhoneNumberType;
use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Enums\RecurrenceFrequency;
use Eidos\Forms\Enums\RecurrenceStorage;
use Eidos\Forms\Events\AddressRetrieved;
use Eidos\Forms\Events\PaymentAmountMismatched;
use Eidos\Forms\Events\PaymentConsumed;
use Eidos\Forms\Events\PaymentDisputed;
use Eidos\Forms\Events\PaymentIntentCreated;
use Eidos\Forms\Events\PaymentOrphaned;
use Eidos\Forms\Events\PaymentRefunded;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidWebhookSignatureException;
use Eidos\Forms\Exceptions\MissingFieldDependencyException;
use Eidos\Forms\Facades\AddressLookup;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Facades\Geocoder;
use Eidos\Forms\Facades\Payments;
use Eidos\Forms\Facades\Privacy;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AddressSearch;
use Eidos\Forms\Fields\CodeEditor;
use Eidos\Forms\Fields\LocationPicker;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\PaymentField;
use Eidos\Forms\Fields\PhoneInput;
use Eidos\Forms\Fields\RecurrenceField;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Geocode\GeocodeContext;
use Eidos\Forms\Geocode\GeocodeResult;
use Eidos\Forms\Geocode\NominatimGeocoder;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Jobs\ProcessPaymentWebhookJob;
use Eidos\Forms\Payments\AmountCalculator;
use Eidos\Forms\Payments\CurrencyExponent;
use Eidos\Forms\Payments\FakePaymentGateway;
use Eidos\Forms\Payments\GatewayIntent;
use Eidos\Forms\Payments\Models\FormPayment;
use Eidos\Forms\Payments\Models\FormPaymentEvent;
use Eidos\Forms\Payments\PaymentContext;
use Eidos\Forms\Payments\PaymentManager;
use Eidos\Forms\Payments\PaymentService;
use Eidos\Forms\Payments\StripeGateway;
use Eidos\Forms\Phone\PhoneNumberNormalizer;
use Eidos\Forms\Privacy\Dsr\DsrExportWriter;
use Eidos\Forms\Privacy\Dsr\PrivacyRecordRef;
use Eidos\Forms\Privacy\ErasureStrategy;
use Eidos\Forms\Privacy\Resources\PaymentEventsPrivacyResource;
use Eidos\Forms\Privacy\Resources\PaymentsPrivacyResource;
use Eidos\Forms\Privacy\Retention\AnonymisationPlan;
use Eidos\Forms\Privacy\Retention\Anonymiser;
use Eidos\Forms\Privacy\Retention\RetentionAnchor;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Eidos\Forms\Recurrence\RecurrenceEngine;
use Eidos\Forms\Recurrence\RecurrenceSummarizer;
use Eidos\Forms\Schemas\AddressAutocomplete;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\NormalizationContext;
use Eidos\Forms\Support\WireNormalizationFailure;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Validation\Rules\Coordinates;
use Eidos\Forms\Validation\Rules\PaymentSettled;
use Eidos\Forms\Validation\Rules\Phone;
use Eidos\Forms\Validation\Rules\ValidJson;
use Eidos\Forms\Validation\Rules\ValidRecurrence;
use Eidos\Forms\Validation\Rules\ValidXml;
use Eidos\Forms\Validation\Rules\ValidYaml;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class E07T2PhoneForm extends AbstractForm
{
    public function id(): string
    {
        return 'e07-t2-phone-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/_e07-t2-phone/submit', 'POST')
            ->drafts(enabled: true, driver: 'database');
    }

    public function schema(): array
    {
        return [
            PhoneInput::make('mobile')
                ->label('Mobile')
                ->defaultCountry('GB')
                ->countries(['GB', 'IE', 'US', 'CA'])
                ->allowedTypes([PhoneNumberType::Mobile, PhoneNumberType::FixedLineOrMobile]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E07T2AddressForm extends AbstractForm
{
    public function id(): string
    {
        return 'e07-t2-address-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/_e07-t2-address/submit', 'POST');
    }

    public function schema(): array
    {
        return [
            AddressAutocomplete::make('billing')
                ->prefix('billing')
                ->provider('google_places')
                ->countries(['GB', 'US'])
                ->withCoordinates()
                ->withProviderReference()
                ->modifyField('region', static fn (AbstractField $field): AbstractField => $field->canEdit(false))
                ->modifyField('line_2', static fn (AbstractField $field): AbstractField => $field->canSee(false)),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E07T2AddressBotForm extends AbstractForm
{
    public function id(): string
    {
        return 'e07-t2-address-bot-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/_e07-t2-address-bot/submit', 'POST')
            ->botDetection(static function (BotDetectionStack $stack): void {
                $stack->use('fake_verify');
            });
    }

    public function schema(): array
    {
        return [
            AddressAutocomplete::make('billing')
                ->prefix('billing')
                ->provider('fake')
                ->countries(['GB']),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E07T2LocationForm extends AbstractForm
{
    public function id(): string
    {
        return 'e07-t2-location-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/_e07-t2-location/submit', 'POST');
    }

    public function schema(): array
    {
        return [
            LocationPicker::make('incident_location')
                ->label('Incident location')
                ->bounds([[49.8, -8.7], [60.9, 1.8]])
                ->precision(6)
                ->searchable()
                ->reverseGeocode()
                ->geocoder('fake'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E07T2PaymentForm extends AbstractForm
{
    public function id(): string
    {
        return 'e07-t2-payment-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/_e07-t2-payment/submit', 'POST')
            ->drafts(enabled: true, driver: 'database');
    }

    public function schema(): array
    {
        return [
            TextInput::make('item_name')->label('Item')->required(),
            NumberInput::make('quantity')->label('Quantity')->integer()->min(1)->required(),
            PaymentField::make('payment')
                ->label('Payment')
                ->gateway('fake')
                ->amount('quantity * 15')
                ->currency('gbp'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E07T2PaymentRollbackForm extends AbstractForm
{
    public function id(): string
    {
        return 'e07-t2-payment-rollback-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/_e07-t2-payment-rollback/submit', 'POST');
    }

    public function schema(): array
    {
        return [
            NumberInput::make('quantity')->label('Quantity')->integer()->min(1)->required(),
            PaymentField::make('payment')
                ->label('Payment')
                ->gateway('fake')
                ->amount('quantity * 15')
                ->currency('gbp'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        throw new RuntimeException('Simulated failure after payment consumption.');
    }
}

final class E07T2PaymentBotForm extends AbstractForm
{
    public function id(): string
    {
        return 'e07-t2-payment-bot-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/_e07-t2-payment-bot/submit', 'POST')
            ->botDetection(static function (BotDetectionStack $stack): void {
                $stack->use('fake_verify');
            });
    }

    public function schema(): array
    {
        return [
            NumberInput::make('quantity')->label('Quantity')->integer()->min(1)->required(),
            PaymentField::make('payment')
                ->label('Payment')
                ->gateway('fake')
                ->amount('quantity * 15')
                ->currency('gbp'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

/**
 * @param  array<string, mixed>  $payload
 */
function e07t2RequestFor(TestUser $user, ?string $tenantId = null, string $method = 'GET', array $payload = [], ?string $token = null): Request
{
    $server = ['CONTENT_TYPE' => 'application/json'];
    $content = $payload !== [] ? json_encode($payload, JSON_THROW_ON_ERROR) : null;
    $request = Request::create('/e07-t2-test', $method, [], [], [], $server, $content);
    $session = new Store('test', new ArraySessionHandler(120), 'sess_e07t2_'.$user->id.'_'.($tenantId ?? 'global'));
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    if ($tenantId !== null) {
        $request->headers->set('X-Tenant-Id', $tenantId);
    }

    if ($token !== null) {
        $request->headers->set('X-Form-Context-Token', $token);
    }

    return $request;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array{payment: FormPayment, intent: GatewayIntent}
 */
function e07t2SeedPayment(
    FakePaymentGateway $fake,
    string $formKey,
    string $fieldPath,
    string $idempotencyKey,
    array $overrides = [],
): array {
    $paymentId = isset($overrides['id']) && is_string($overrides['id']) ? $overrides['id'] : (string) Str::ulid();
    $intentId = isset($overrides['gateway_intent_id']) && is_string($overrides['gateway_intent_id'])
        ? $overrides['gateway_intent_id']
        : 'pi_fake_'.strtolower(Str::random(16));
    $tenantId = isset($overrides['tenant_id']) && (is_string($overrides['tenant_id']) || is_int($overrides['tenant_id']))
        ? (string) $overrides['tenant_id']
        : null;
    $amount = isset($overrides['amount']) && is_int($overrides['amount']) ? $overrides['amount'] : 3000;
    $currency = isset($overrides['currency']) && is_string($overrides['currency']) ? $overrides['currency'] : 'gbp';
    $status = isset($overrides['status']) && $overrides['status'] instanceof PaymentStatus
        ? $overrides['status']
        : PaymentStatus::Succeeded;
    $formClass = isset($overrides['form_class']) && is_string($overrides['form_class'])
        ? $overrides['form_class']
        : E07T2PaymentForm::class;
    $livemode = isset($overrides['livemode']) && (bool) $overrides['livemode'];
    $draftId = isset($overrides['draft_id']) && is_string($overrides['draft_id']) ? $overrides['draft_id'] : null;
    $contextHash = isset($overrides['context_hash']) && is_string($overrides['context_hash'])
        ? $overrides['context_hash']
        : PaymentService::contextHash($idempotencyKey, $fieldPath);

    $payment = FormPayment::query()->create([
        'id' => $paymentId,
        'tenant_id' => $tenantId,
        'form_key' => $formKey,
        'form_class' => $formClass,
        'field_path' => $fieldPath,
        'gateway' => 'fake',
        'gateway_intent_id' => $intentId,
        'status' => $status,
        'amount' => $amount,
        'currency' => $currency,
        'context_hash' => $contextHash,
        'draft_id' => $draftId,
        'consumed_at' => $overrides['consumed_at'] ?? null,
        'return_to' => isset($overrides['return_to']) && is_string($overrides['return_to']) ? $overrides['return_to'] : null,
        'last_error_code' => isset($overrides['last_error_code']) && is_string($overrides['last_error_code']) ? $overrides['last_error_code'] : null,
        'livemode' => $livemode,
        'metadata' => isset($overrides['metadata']) && is_array($overrides['metadata']) ? $overrides['metadata'] : [],
    ]);

    $metadata = [
        'fb_payment_id' => $paymentId,
        'fb_form_key' => $formKey,
        'fb_tenant_id' => $tenantId ?? '',
        'fb_context_hash' => $contextHash,
    ];
    if (isset($overrides['intent_metadata']) && is_array($overrides['intent_metadata'])) {
        $metadata = array_merge($metadata, $overrides['intent_metadata']);
    }

    $intent = new GatewayIntent(
        id: $intentId,
        status: isset($overrides['intent_status']) && is_string($overrides['intent_status']) ? $overrides['intent_status'] : $status->value,
        amount: isset($overrides['intent_amount']) && is_int($overrides['intent_amount']) ? $overrides['intent_amount'] : $amount,
        currency: isset($overrides['intent_currency']) && is_string($overrides['intent_currency']) ? $overrides['intent_currency'] : $currency,
        metadata: $metadata,
        clientSecret: "{$intentId}_secret_test",
        livemode: isset($overrides['intent_livemode']) ? (bool) $overrides['intent_livemode'] : $livemode,
    );
    $fake->seedIntent($intent);

    return ['payment' => $payment, 'intent' => $intent];
}

afterEach(function (): void {
    Payments::clearFake();
    AddressLookup::clearFake();
    Geocoder::clearFake();
    FormBuilder::resolveTenantUsing(null);
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    Cache::store('array')->flush();
});

// ---------------------------------------------------------------------------
// 1. PhoneInput
// ---------------------------------------------------------------------------

it('normalizes national, international, IDD (00/011), NANP, invalid, and empty phone inputs', function (
    mixed $wire,
    ?string $defaultCountry,
    mixed $expected,
    ?string $expectedRegion,
    ?string $expectedType,
): void {
    $field = PhoneInput::make('mobile')->defaultCountry($defaultCountry ?? 'GB');
    $ctx = new NormalizationContext(fieldPath: 'mobile', state: [], context: []);

    $actual = $field->normalizeWireValueWithContext($wire, $ctx);

    if ($expected === 'FAILURE') {
        expect($actual)->toBeInstanceOf(WireNormalizationFailure::class);

        return;
    }

    expect($actual)->toBe($expected);
    if ($expected !== null) {
        expect($ctx->getMeta('phone_region'))->toBe($expectedRegion);
        expect($ctx->getMeta('phone_type'))->toBe($expectedType);
    }
})->with([
    'UK national mobile' => [['input' => '07911 123456', 'country' => 'GB'], 'GB', '+447911123456', 'GB', PhoneNumberType::Mobile->value],
    'UK international' => [['input' => '+44 7911 123456', 'country' => 'US'], 'US', '+447911123456', 'GB', PhoneNumberType::Mobile->value],
    'FR international plain string' => ['+33 6 12 34 56 78', 'GB', '+33612345678', 'FR', PhoneNumberType::Mobile->value],
    'IDD 00 prefix' => [['input' => '0044 7911 123456', 'country' => 'GB'], 'GB', '+447911123456', 'GB', PhoneNumberType::Mobile->value],
    'IDD 011 NANP prefix' => [['input' => '011 44 7911 123456', 'country' => 'US'], 'US', '+447911123456', 'GB', PhoneNumberType::Mobile->value],
    'NANP US' => [['input' => '+1 415 555 2671', 'country' => 'US'], 'US', '+14155552671', 'US', PhoneNumberType::FixedLineOrMobile->value],
    'NANP CA' => [['input' => '+1 416 555 0199', 'country' => 'CA'], 'CA', '+14165550199', 'CA', PhoneNumberType::FixedLineOrMobile->value],
    'empty string' => ['', 'GB', null, null, null],
    'null input' => [['input' => '', 'country' => 'GB'], 'GB', null, null, null],
    'invalid alpha input' => [['input' => 'not-a-phone', 'country' => 'GB'], 'GB', 'FAILURE', null, null],
    'inline extension rejected without extension()' => [['input' => '07911 123456 ext. 123', 'country' => 'GB'], 'GB', 'FAILURE', null, null],
]);

it('enforces phone country allowlist, number type, extension extraction, default PiiCategory::Phone, and draft wire round-trip', function (): void {
    $phoneField = PhoneInput::make('mobile')->defaultCountry('GB');
    expect($phoneField->getPiiCategories())->toContain(PiiCategory::Phone);

    // Inline extension succeeds and records meta when extension() is configured.
    $extField = PhoneInput::make('mobile')->defaultCountry('GB')->extension('mobile_ext');
    $extCtx = new NormalizationContext(fieldPath: 'mobile');
    expect($extField->normalizeWireValueWithContext(['input' => '07911 123456 ext. 42', 'country' => 'GB'], $extCtx))
        ->toBe('+447911123456');
    expect($extCtx->getMeta('phone_extension'))->toBe('42');

    // toWireValue formats canonical E.164 in international and national display formats.
    $normalizer = new PhoneNumberNormalizer;
    expect($phoneField->toWireValue('+447911123456', new NormalizationContext(fieldPath: 'mobile')))
        ->toBe(['input' => $normalizer->format('+447911123456', PhoneDisplayFormat::International), 'country' => 'GB']);
    expect($phoneField->displayFormat(PhoneDisplayFormat::National)->toWireValue('+447911123456', new NormalizationContext(fieldPath: 'mobile')))
        ->toBe(['input' => $normalizer->format('+447911123456', PhoneDisplayFormat::National), 'country' => 'GB']);

    // Country allowlist rejects French mobile; allowedTypes rejects UK landline.
    expect(Validator::make(['mobile' => '+33612345678'], ['mobile' => [new Phone(countries: ['GB'], strict: true)]])->fails())->toBeTrue();
    expect(Validator::make(['mobile' => '+442079460958'], ['mobile' => [new Phone(countries: ['GB'], types: [PhoneNumberType::Mobile], strict: true)]])->fails())->toBeTrue();

    // Strict rejects short number; lenient accepts possible length.
    expect(Validator::make(['mobile' => '+44123'], ['mobile' => [new Phone(strict: true)]])->fails())->toBeTrue();
    expect(Validator::make(['mobile' => '+44123'], ['mobile' => [new Phone(strict: false)]])->passes())->toBeTrue();

    // Draft round-trip preserves raw wire value while submit handle() receives canonical E.164.
    $user = TestUser::query()->create(['name' => 'Phone User', 'email' => 'phone-e07t2@test.local']);
    $token = (string) E07T2PhoneForm::make()->toInertiaProps(e07t2RequestFor($user))['contextToken'];
    $wire = ['input' => '07911 123456', 'country' => 'GB'];

    $saveResponse = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/e07-t2-phone-form/drafts', [
            'values' => ['mobile' => $wire],
        ])
        ->assertCreated();

    $draftId = (string) $saveResponse->json('draft.id');

    $showResponse = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->getJson("/_form-builder/e07-t2-phone-form/drafts/{$draftId}")
        ->assertOk();

    expect($showResponse->json('draft.values.mobile'))->toBe($wire);

    $submitted = E07T2PhoneForm::make()->submit(
        e07t2RequestFor($user, method: 'POST', payload: ['mobile' => $wire], token: $token),
    );
    expect($submitted)->toBe(['mobile' => '+447911123456']);
});

// ---------------------------------------------------------------------------
// 2. AddressAutocomplete / AddressSearch
// ---------------------------------------------------------------------------

it('rejects invalid Google Places placeId values before sending any HTTP request', function (): void {
    expect(AddressSearch::make('search')->getPiiCategories())->toContain(PiiCategory::PostalAddress);
    expect(AddressAutocomplete::make('billing')->getPiiCategories())->toContain(PiiCategory::PostalAddress);

    $sessionToken = '11111111-1111-4111-8111-111111111111';
    $provider = new GooglePlacesAddressProvider(apiKey: 'secret-google-key', language: 'en');

    Http::fake();
    foreach (['../../etc/passwd', 'abc/def', 'id with spaces', "bad\nid"] as $badId) {
        try {
            $provider->retrieve($badId, new AddressQuery('', $sessionToken));
            $this->fail("Expected invalid placeId [{$badId}] to throw.");
        } catch (FormBuilderException $exception) {
            expect($exception->statusCode)->toBe(404);
            expect($exception->errorCode)->toBe(FormErrorCode::AddressNotFound->value);
        }
    }
    Http::assertNothingSent();
});

it('sends Google Places X-Goog-FieldMask and sessionToken and maps GB, US, and DE components', function (): void {
    $sessionToken = '11111111-1111-4111-8111-111111111111';
    $provider = new GooglePlacesAddressProvider(apiKey: 'secret-google-key', language: 'en');

    Http::fake([
        'https://places.googleapis.com/v1/places:autocomplete' => Http::response([
            'suggestions' => [
                [
                    'placePrediction' => [
                        'placeId' => 'ChIJ_gb_123',
                        'structuredFormat' => [
                            'mainText' => ['text' => '10 Downing Street'],
                            'secondaryText' => ['text' => 'London, UK'],
                        ],
                    ],
                ],
            ],
        ], 200),
        'https://places.googleapis.com/v1/places/ChIJ_gb_123*' => Http::response([
            'id' => 'ChIJ_gb_123',
            'formattedAddress' => '10 Downing Street, London SW1A 2AA, UK',
            'addressComponents' => [
                ['longText' => '10', 'shortText' => '10', 'types' => ['street_number']],
                ['longText' => 'Downing Street', 'shortText' => 'Downing St', 'types' => ['route']],
                ['longText' => 'London', 'shortText' => 'London', 'types' => ['postal_town']],
                ['longText' => 'Greater London', 'shortText' => 'Greater London', 'types' => ['administrative_area_level_1']],
                ['longText' => 'SW1A 2AA', 'shortText' => 'SW1A 2AA', 'types' => ['postal_code']],
                ['longText' => 'United Kingdom', 'shortText' => 'GB', 'types' => ['country']],
            ],
            'location' => ['latitude' => 51.5034, 'longitude' => -0.1276],
        ], 200),
        'https://places.googleapis.com/v1/places/ChIJ_us_456*' => Http::response([
            'id' => 'ChIJ_us_456',
            'formattedAddress' => '1600 Amphitheatre Pkwy, Mountain View, CA 94043-1351, USA',
            'addressComponents' => [
                ['longText' => '1600', 'shortText' => '1600', 'types' => ['street_number']],
                ['longText' => 'Amphitheatre Parkway', 'shortText' => 'Amphitheatre Pkwy', 'types' => ['route']],
                ['longText' => 'Mountain View', 'shortText' => 'Mountain View', 'types' => ['locality']],
                ['longText' => 'California', 'shortText' => 'CA', 'types' => ['administrative_area_level_1']],
                ['longText' => '94043', 'shortText' => '94043', 'types' => ['postal_code']],
                ['longText' => '1351', 'shortText' => '1351', 'types' => ['postal_code_suffix']],
                ['longText' => 'United States', 'shortText' => 'US', 'types' => ['country']],
            ],
            'location' => ['latitude' => 37.422, 'longitude' => -122.084],
        ], 200),
        'https://places.googleapis.com/v1/places/ChIJ_de_789*' => Http::response([
            'id' => 'ChIJ_de_789',
            'addressComponents' => [
                ['longText' => '77', 'shortText' => '77', 'types' => ['street_number']],
                ['longText' => 'Unter den Linden', 'shortText' => 'Unter den Linden', 'types' => ['route']],
                ['longText' => 'Berlin', 'shortText' => 'Berlin', 'types' => ['locality']],
                ['longText' => '10117', 'shortText' => '10117', 'types' => ['postal_code']],
                ['longText' => 'Germany', 'shortText' => 'DE', 'types' => ['country']],
            ],
        ], 200),
    ]);

    $query = new AddressQuery('10 Downing', $sessionToken, ['GB', 'US', 'DE'], locale: 'en');
    $suggestions = $provider->suggest($query);
    expect($suggestions->toArray())->toHaveCount(1);
    expect($suggestions->toArray()[0]['id'])->toBe('ChIJ_gb_123');

    $gb = $provider->retrieve('ChIJ_gb_123', $query);
    expect($gb->line1)->toBe('10 Downing Street');
    expect($gb->locality)->toBe('London');
    expect($gb->postalCode)->toBe('SW1A 2AA');
    expect($gb->countryCode)->toBe('GB');

    $us = $provider->retrieve('ChIJ_us_456', $query);
    expect($us->line1)->toBe('1600 Amphitheatre Parkway');
    expect($us->locality)->toBe('Mountain View');
    expect($us->administrativeArea)->toBe('CA');
    expect($us->postalCode)->toBe('94043-1351');
    expect($us->countryCode)->toBe('US');

    $de = $provider->retrieve('ChIJ_de_789', $query);
    expect($de->line1)->toBe('Unter den Linden 77');
    expect($de->countryCode)->toBe('DE');

    Http::assertSent(static function (ClientRequest $request) use ($sessionToken): bool {
        return $request->method() === 'POST'
            && $request->url() === 'https://places.googleapis.com/v1/places:autocomplete'
            && $request->hasHeader('X-Goog-Api-Key', 'secret-google-key')
            && $request['sessionToken'] === $sessionToken;
    });

    Http::assertSent(static function (ClientRequest $request) use ($sessionToken): bool {
        return $request->method() === 'GET'
            && str_starts_with($request->url(), 'https://places.googleapis.com/v1/places/ChIJ_gb_123')
            && str_contains($request->url(), 'sessionToken='.$sessionToken)
            && $request->hasHeader('X-Goog-FieldMask', 'addressComponents,formattedAddress,location,id');
    });
});

it('rejects invalid Loqate Id and Container values before sending any HTTP request', function (): void {
    $provider = new LoqateAddressProvider(apiKey: 'secret-loqate-key');
    $query = new AddressQuery('Baker Street', countries: ['GB'], locale: 'en');

    Http::fake();
    foreach (['../secret', 'bad/id', 'bad\\id', 'bad id'] as $badId) {
        try {
            $provider->expand($badId, $query);
            $this->fail("Expected invalid Loqate container [{$badId}] to throw.");
        } catch (FormBuilderException $exception) {
            expect($exception->statusCode)->toBe(404);
            expect($exception->errorCode)->toBe(FormErrorCode::AddressNotFound->value);
        }

        try {
            $provider->retrieve($badId, $query);
            $this->fail("Expected invalid Loqate id [{$badId}] to throw.");
        } catch (FormBuilderException $exception) {
            expect($exception->statusCode)->toBe(404);
            expect($exception->errorCode)->toBe(FormErrorCode::AddressNotFound->value);
        }
    }
    Http::assertNothingSent();
});

it('supports Loqate container expand() and retrieve mapping', function (): void {
    $provider = new LoqateAddressProvider(apiKey: 'secret-loqate-key');
    $query = new AddressQuery('Baker Street', countries: ['GB'], locale: 'en');

    Http::fake([
        'https://api.addressy.com/Capture/Interactive/Find/v1.10/json3.ws*' => Http::sequence()
            ->push([
                'Items' => [
                    ['Id' => 'GB|RM|ENG|CONTAINER-1', 'Type' => 'Postcode', 'Text' => 'Baker Street', 'Description' => '12 addresses'],
                ],
            ], 200)
            ->push([
                'Items' => [
                    ['Id' => 'GB|RM|A|221B', 'Type' => 'Address', 'Text' => '221B Baker Street', 'Description' => 'London'],
                ],
            ], 200),
        'https://api.addressy.com/Capture/Interactive/Retrieve/v1.2/json3.ws*' => Http::response([
            'Items' => [
                [
                    'Id' => 'GB|RM|A|221B',
                    'Line1' => '221B Baker Street',
                    'City' => 'London',
                    'Province' => 'Greater London',
                    'PostalCode' => 'NW1 6XE',
                    'CountryIso2' => 'GB',
                ],
            ],
        ], 200),
    ]);

    $first = $provider->suggest($query)->toArray();
    expect($first)->toHaveCount(1);
    expect($first[0]['type'])->toBe('container');

    $expanded = $provider->expand($first[0]['id'], $query)->toArray();
    expect($expanded)->toHaveCount(1);
    expect($expanded[0]['type'])->toBe('address');
    expect($expanded[0]['id'])->toBe('GB|RM|A|221B');

    $address = $provider->retrieve('GB|RM|A|221B', $query);
    expect($address->line1)->toBe('221B Baker Street');
    expect($address->locality)->toBe('London');
    expect($address->postalCode)->toBe('NW1 6XE');
    expect($address->countryCode)->toBe('GB');

    Http::assertSent(static function (ClientRequest $request): bool {
        return str_contains($request->url(), 'Find/v1.10/json3.ws')
            && str_contains($request->url(), 'Container=');
    });
});

it('returns 503 address_provider_unavailable on upstream 500 without leaking the API key', function (): void {
    $user = TestUser::query()->create(['name' => 'Address 500 User', 'email' => 'address500-e07t2@test.local']);
    $token = (string) E07T2AddressForm::make()->toInertiaProps(e07t2RequestFor($user))['contextToken'];

    config()->set('form-builder.address_lookup.drivers.google_places.key', 'SUPER_SECRET_GOOGLE_KEY_XYZ');
    Http::fake([
        'https://places.googleapis.com/v1/places:autocomplete' => Http::response(['error' => 'boom'], 500),
    ]);

    $resp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/e07-t2-address-form/fields/billing.search/address/suggest', [
            'query' => 'Downing',
            'sessionToken' => '22222222-2222-4222-8222-222222222222',
        ])
        ->assertStatus(503)
        ->assertJsonPath('code', FormErrorCode::AddressProviderUnavailable->value);

    expect((string) $resp->getContent())->not->toContain('SUPER_SECRET_GOOGLE_KEY_XYZ');
});

it('returns 503 address_provider_unavailable on upstream ConnectionException', function (): void {
    $user = TestUser::query()->create(['name' => 'Address Timeout User', 'email' => 'addresstimeout-e07t2@test.local']);
    $token = (string) E07T2AddressForm::make()->toInertiaProps(e07t2RequestFor($user))['contextToken'];

    config()->set('form-builder.address_lookup.drivers.google_places.key', 'SUPER_SECRET_GOOGLE_KEY_XYZ');
    Http::fake([
        'https://places.googleapis.com/v1/places:autocomplete' => static function (): never {
            throw new ConnectionException('Timed out');
        },
    ]);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/e07-t2-address-form/fields/billing.search/address/suggest', [
            'query' => 'Downing',
            'sessionToken' => '22222222-2222-4222-8222-222222222222',
        ])
        ->assertStatus(503)
        ->assertJsonPath('code', FormErrorCode::AddressProviderUnavailable->value);
});

it('prunes canEdit/canSee fields on retrieve, returns 404 address_not_found for disallowed countries, supports AddressLookup::fake(), and enforces VerifyBotDetection:address', function (): void {
    Event::fake([AddressRetrieved::class]);

    $user = TestUser::query()->create(['name' => 'Address User', 'email' => 'address-e07t2@test.local']);
    $token = (string) E07T2AddressForm::make()->toInertiaProps(e07t2RequestFor($user))['contextToken'];
    $sessionToken = '22222222-2222-4222-8222-222222222222';

    $fakeAddress = Address::make(
        line1: '10 Downing Street',
        line2: 'Flat A',
        locality: 'London',
        administrativeArea: 'Greater London',
        postalCode: 'SW1A 2AA',
        countryCode: 'GB',
        latitude: 51.5034,
        longitude: -0.1276,
        provider: 'fake',
        providerRef: 'addr_gb_1',
    );
    $fakeAddresses = [
        'addr_gb_1' => $fakeAddress,
        'addr_fr_1' => Address::make(line1: '1 Rue de Rivoli', locality: 'Paris', countryCode: 'FR', provider: 'fake'),
    ];
    $fakeProvider = AddressLookup::fake($fakeAddresses);

    $retrieveResp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/e07-t2-address-form/fields/billing.search/address/retrieve', [
            'id' => 'addr_gb_1',
            'sessionToken' => $sessionToken,
        ])
        ->assertOk();

    $values = $retrieveResp->json('values');
    expect($values)->toHaveKey('billing.line_1', '10 Downing Street');
    expect($values)->toHaveKey('billing.city', 'London');
    expect($values)->toHaveKey('billing.postcode', 'SW1A 2AA');
    expect($values)->toHaveKey('billing.country', 'GB');
    expect($values)->not->toHaveKey('billing.region');
    expect($values)->not->toHaveKey('billing.line_2');

    // Out-of-allowlist country returns 404 address_not_found.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/e07-t2-address-form/fields/billing.search/address/retrieve', [
            'id' => 'addr_fr_1',
            'sessionToken' => $sessionToken,
        ])
        ->assertStatus(404)
        ->assertJsonPath('code', FormErrorCode::AddressNotFound->value);

    Event::assertDispatched(AddressRetrieved::class, static function (AddressRetrieved $event): bool {
        $payload = $event->toArray();

        return $event->formKey === 'e07-t2-address-form'
            && $event->fieldPath === 'billing.search'
            && $event->country === 'GB'
            && ! array_key_exists('line_1', $payload)
            && ! array_key_exists('postal_code', $payload);
    });

    // AddressLookupProvider adapts AddressProviderContract to LookupProviderContract.
    $adapter = new AddressLookupProvider($fakeProvider, ['line_1' => AddressPart::Line1, 'city' => AddressPart::Locality], ['GB']);
    $lookupResult = $adapter->lookup('addr_gb_1', new LookupContext(
        formId: 'e07-t2-address-form',
        fieldPath: 'billing.search',
        ownerKey: "user:{$user->id}",
        mapsTo: ['line_1', 'city'],
    ));
    expect($lookupResult->found)->toBeTrue();
    expect($lookupResult->values)->toBe(['line_1' => '10 Downing Street', 'city' => 'London']);

    // VerifyBotDetection:address enforces clearance token (428 when missing, 200 with valid clearance).
    config()->set('form-builder.bot_detection.detectors.fake_verify', ['driver' => 'fake']);
    $this->app->forgetScopedInstances();
    AddressLookup::clearResolvedInstance(AddressProviderManager::class);
    $fakeProvider = AddressLookup::fake($fakeAddresses);
    FormBuilder::register(E07T2AddressBotForm::class);

    $botToken = (string) E07T2AddressBotForm::make()->toInertiaProps(e07t2RequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $botToken)
        ->postJson('/_form-builder/e07-t2-address-bot-form/fields/billing.search/address/suggest', [
            'query' => 'Downing',
            'sessionToken' => $sessionToken,
        ])
        ->assertStatus(428)
        ->assertJsonPath('code', FormErrorCode::BotClearanceRequired->value);

    $verifyResp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $botToken)
        ->postJson('/_form-builder/e07-t2-address-bot-form/bot/verify', [
            BotDetectionGuard::RESERVED_INPUT_KEY => ['v' => 1, 'detectors' => ['fake_verify' => ['token' => 'fake-pass']]],
        ])
        ->assertOk();

    expect($verifyResp->json('scopes'))->toContain('address');
    $clearance = (string) $verifyResp->json('clearance');

    $this->actingAs($user)
        ->withHeaders([
            'X-Form-Context-Token' => $botToken,
            BotDetectionGuard::CLEARANCE_HEADER => $clearance,
        ])
        ->postJson('/_form-builder/e07-t2-address-bot-form/fields/billing.search/address/suggest', [
            'query' => 'Downing',
            'sessionToken' => $sessionToken,
        ])
        ->assertOk()
        ->assertJsonCount(1, 'data');

    // Container expansion fixture sanity.
    $fakeProvider->withContainer('cnt-1', 'Baker Street', [AddressSuggestion::make('id-1', '221B Baker Street', countryCode: 'GB')]);
    expect($fakeProvider->expand('cnt-1', new AddressQuery('', countries: ['GB']))->toArray())->toHaveCount(1);
});

// ---------------------------------------------------------------------------
// 3. LocationPicker
// ---------------------------------------------------------------------------

it('validates Coordinates bounds, normalizes precision and label length, enforces Nominatim 1 req/s Cache::lock throttle, filters geocode bounds, and defaults PiiCategory::PreciseLocation', function (): void {
    $field = LocationPicker::make('incident_location')->bounds([[49.8, -8.7], [60.9, 1.8]])->precision(6);
    expect($field->getPiiCategories())->toContain(PiiCategory::PreciseLocation);

    $norm = $field->normalizeWireValueWithContext([
        'lat' => 51.50741234,
        'lng' => -0.12781234,
        'label' => str_repeat('a', 350),
        'extra' => 'dropped',
    ], new NormalizationContext(fieldPath: 'incident_location'));
    expect($norm)->toBeArray();
    expect($norm['lat'])->toBe(51.507412);
    expect($norm['lng'])->toBe(-0.127812);
    expect(strlen((string) $norm['label']))->toBe(300);
    expect($norm)->not->toHaveKey('extra');

    // Coordinates rule boundaries.
    $unbounded = new Coordinates;
    expect(Validator::make(['loc' => ['lat' => 90.0, 'lng' => -180.0]], ['loc' => [$unbounded]])->passes())->toBeTrue();
    expect(Validator::make(['loc' => ['lat' => -90.0, 'lng' => 180.0]], ['loc' => [$unbounded]])->passes())->toBeTrue();
    expect(Validator::make(['loc' => ['lat' => 90.01, 'lng' => 0.0]], ['loc' => [$unbounded]])->fails())->toBeTrue();
    expect(Validator::make(['loc' => ['lat' => 0.0, 'lng' => -180.01]], ['loc' => [$unbounded]])->fails())->toBeTrue();

    $bounded = new Coordinates([[49.8, -8.7], [60.9, 1.8]]);
    expect(Validator::make(['loc' => ['lat' => 51.5074, 'lng' => -0.1278]], ['loc' => [$bounded]])->passes())->toBeTrue();
    expect(Validator::make(['loc' => ['lat' => 48.8566, 'lng' => 2.3522]], ['loc' => [$bounded]])->fails())->toBeTrue();

    // Nominatim 1 req/s throttle via fake clock & sleeper + identifying User-Agent.
    $fakeNow = 1000.0;
    /** @var list<int> $sleeps */
    $sleeps = [];
    Http::fake([
        'https://nominatim.openstreetmap.org/search*' => Http::response([
            ['lat' => '51.508039', 'lon' => '-0.128069', 'display_name' => 'Trafalgar Square, London'],
            ['lat' => '48.856614', 'lon' => '2.352222', 'display_name' => 'Paris, France'],
        ], 200),
    ]);

    $nominatim = new NominatimGeocoder(
        baseUrl: 'https://nominatim.openstreetmap.org',
        userAgent: 'TestApp form-builder',
        email: 'ops@test.local',
        clock: static function () use (&$fakeNow): float {
            return $fakeNow;
        },
        sleeper: static function (int $microseconds) use (&$sleeps, &$fakeNow): void {
            $sleeps[] = $microseconds;
            $fakeNow += $microseconds / 1_000_000;
        },
    );

    $geoCtx = new GeocodeContext(bounds: [[49.8, -8.7], [60.9, 1.8]], locale: 'en', limit: 5);
    $first = $nominatim->forward('Trafalgar', $geoCtx);
    expect($first)->toHaveCount(1);
    expect($first[0]->label)->toBe('Trafalgar Square, London');
    expect($sleeps)->toBe([]);

    // Second call 0.25s later must sleep 750ms to enforce <= 1 req/s.
    $fakeNow = 1000.25;
    $nominatim->forward('London', $geoCtx);
    expect($sleeps)->toHaveCount(1);
    expect($sleeps[0])->toBe(750_000);

    Http::assertSent(static function (ClientRequest $request): bool {
        $ua = $request->header('User-Agent')[0] ?? '';

        return str_contains($ua, 'TestApp form-builder') && str_contains($ua, 'ops@test.local');
    });

    // GeocodeController forward (bounds-filtered) & reverse endpoints.
    Geocoder::fake(
        forwardFixtures: [
            'trafalgar square' => [
                GeocodeResult::make(51.508, -0.128, 'Trafalgar Square, London'),
                GeocodeResult::make(48.8566, 2.3522, 'Paris Outside Bounds'),
            ],
        ],
        reverseFixture: GeocodeResult::make(51.508, -0.128, 'Trafalgar Square, London'),
    );

    $user = TestUser::query()->create(['name' => 'Geo User', 'email' => 'geo-e07t2@test.local']);
    $token = (string) E07T2LocationForm::make()->toInertiaProps(e07t2RequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/e07-t2-location-form/fields/incident_location/geocode', [
            'query' => 'Trafalgar Square',
        ])
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.label', 'Trafalgar Square, London');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/e07-t2-location-form/fields/incident_location/reverse-geocode', [
            'lat' => 51.508,
            'lng' => -0.128,
        ])
        ->assertOk()
        ->assertJsonPath('result.label', 'Trafalgar Square, London');
});

// ---------------------------------------------------------------------------
// 4. PaymentField & Webhooks
// ---------------------------------------------------------------------------

it('computes GBP, JPY, and KWD minor amounts via AmountCalculator and handles zero and negative results', function (): void {
    $calc = new AmountCalculator;

    expect(CurrencyExponent::for('gbp'))->toBe(2);
    expect(CurrencyExponent::for('jpy'))->toBe(0);
    expect(CurrencyExponent::for('kwd'))->toBe(3);

    $gbp = $calc->compute(['price' => 12.345], 'gbp', formula: 'price');
    expect($gbp)->toBe(['amount' => 1235, 'currency' => 'gbp', 'formatted' => '£12.35', 'required' => true]);

    $jpy = $calc->compute(['price' => 1500.6], 'jpy', formula: 'price');
    expect($jpy)->toBe(['amount' => 1501, 'currency' => 'jpy', 'formatted' => '¥1,501', 'required' => true]);

    $kwd = $calc->compute(['price' => 4.5675], 'kwd', formula: 'price');
    expect($kwd['amount'])->toBe(4568);
    expect($kwd['currency'])->toBe('kwd');
    expect($kwd['required'])->toBeTrue();

    $zero = $calc->compute(['price' => 0], 'gbp', formula: 'price');
    expect($zero['amount'])->toBe(0);
    expect($zero['required'])->toBeFalse();

    expect(static fn () => $calc->compute(['price' => -1], 'gbp', formula: 'price'))
        ->toThrow(InvalidArgumentException::class, 'payment.amount_invalid');
});

it('serves /quote, rejects invalid /intent with 422 and zero intents created, creates and reuses intents returning intentId, and enforces idempotency keys and lock contention', function (): void {
    Event::fake([PaymentIntentCreated::class]);
    $fake = Payments::fake();

    $user = TestUser::query()->create(['name' => 'Pay User', 'email' => 'pay-e07t2@test.local']);
    $token = (string) E07T2PaymentForm::make()->toInertiaProps(e07t2RequestFor($user))['contextToken'];

    // Quote endpoint computes server-side minor units.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/e07-t2-payment-form/payments/payment/quote', [
            'values' => ['quantity' => 3],
        ])
        ->assertOk()
        ->assertJson([
            'amount' => 4500,
            'currency' => 'gbp',
            'formatted' => '£45.00',
            'required' => true,
        ]);

    // Invalid form data returns 422 and creates ZERO payment intents.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/e07-t2-payment-form/payments/payment/intent', [
            'values' => ['item_name' => '', 'quantity' => 0],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['item_name', 'quantity']);

    $fake->assertNoIntentCreated();

    // First valid /intent creates PaymentIntent with idempotency key fb_pi_{ulid}.
    $createResp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/e07-t2-payment-form/payments/payment/intent', [
            'values' => ['item_name' => 'Widget', 'quantity' => 2],
        ])
        ->assertOk()
        ->assertJsonPath('required', true)
        ->assertJsonPath('amount', 3000)
        ->assertJsonPath('currency', 'gbp');

    $paymentId = (string) $createResp->json('paymentId');
    $intentId = (string) $createResp->json('intentId');
    expect($paymentId)->not->toBe('');
    expect($intentId)->not->toBe('');
    expect($fake->operations[0]['idempotencyKey'])->toBe("fb_pi_{$paymentId}");
    $fake->assertIntentCreatedCount(1);

    // Amount change before confirmation updates existing intent with fb_pi_{id}_u_{amount}_{currency}.
    $updateResp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/e07-t2-payment-form/payments/payment/intent', [
            'values' => ['item_name' => 'Widget', 'quantity' => 3],
        ])
        ->assertOk()
        ->assertJsonPath('paymentId', $paymentId)
        ->assertJsonPath('intentId', $intentId)
        ->assertJsonPath('amount', 4500);

    expect($updateResp->json('intentId'))->toBe($intentId);
    expect($fake->operations[1]['idempotencyKey'])->toBe("fb_pi_{$paymentId}_u_4500_gbp");
    $fake->assertIntentCreatedCount(1);

    // Reuse of an accepted (succeeded) attempt always returns intentId without creating a new intent.
    FormPayment::query()->whereKey($paymentId)->update(['status' => PaymentStatus::Succeeded->value]);
    $fake->intents[$intentId]->status = PaymentStatus::Succeeded->value;

    $reuseResp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/e07-t2-payment-form/payments/payment/intent', [
            'values' => ['item_name' => 'Widget', 'quantity' => 3],
        ])
        ->assertOk()
        ->assertJsonPath('paymentId', $paymentId)
        ->assertJsonPath('intentId', $intentId)
        ->assertJsonPath('status', PaymentStatus::Succeeded->value);

    expect($reuseResp->json('intentId'))->toBe($intentId);
    $fake->assertIntentCreatedCount(1);

    // Lock contention returns 423 payment_in_progress.
    $payload = ContextSigner::verify($token, e07t2RequestFor($user), 'e07-t2-payment-form');
    $contextHash = PaymentService::contextHash($payload->idempotencyKey, 'payment');
    $lock = Cache::lock("fb:pay:_global:{$contextHash}", 10);
    expect($lock->get())->toBeTrue();

    try {
        /** @var PaymentService $paymentService */
        $paymentService = $this->app->make(PaymentService::class);
        $paymentField = PaymentField::make('payment')->gateway('fake')->amount('quantity * 15')->currency('gbp');
        $paymentService->createOrUpdateIntent(
            field: $paymentField,
            formKey: 'e07-t2-payment-form',
            formClass: E07T2PaymentForm::class,
            fieldPath: 'payment',
            validatedData: ['item_name' => 'Widget', 'quantity' => 3],
            contextIdempotencyKey: $payload->idempotencyKey,
            context: new PaymentContext(formKey: 'e07-t2-payment-form', fieldPath: 'payment'),
            lockSeconds: 10,
            blockSeconds: 1,
        );
        $this->fail('Expected lock contention to throw 423 payment_in_progress.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(423);
        expect($exception->errorCode)->toBe(FormErrorCode::PaymentInProgress->value);
    } finally {
        $lock->release();
    }
});

it('verifies PaymentSettled security checks, Reject vs RefundAndRetry mismatch policy, happy-path consume, and rollback restoring consumed_at', function (): void {
    Event::fake([PaymentAmountMismatched::class, PaymentRefunded::class, PaymentConsumed::class]);
    $fake = Payments::fake();
    /** @var PaymentManager $manager */
    $manager = $this->app->make(PaymentManager::class);
    /** @var PaymentService $service */
    $service = $this->app->make(PaymentService::class);

    $fieldReject = PaymentField::make('payment')->gateway('fake')->amount('quantity * 15')->currency('gbp');
    $fieldRefund = PaymentField::make('payment')->gateway('fake')->amount('quantity * 15')->currency('gbp')->onAmountMismatch(AmountMismatch::RefundAndRetry);

    // not_required rejected when recomputed amount > 0.
    $notReqRule = new PaymentSettled($fieldReject, 'e07-t2-payment-form', 'payment', 'idem-nr', null, null, ['quantity' => 2], 1, null, $manager, $service);
    expect(Validator::make(['payment' => ['status' => 'not_required']], ['payment' => [$notReqRule]])->fails())->toBeTrue();

    // Tampered context_hash rejected.
    ['payment' => $wrongCtxPay, 'intent' => $wrongCtxIntent] = e07t2SeedPayment($fake, 'e07-t2-payment-form', 'payment', 'idem-other');
    $wrongCtxRule = new PaymentSettled($fieldReject, 'e07-t2-payment-form', 'payment', 'idem-expected', null, null, ['quantity' => 2], 1, null, $manager, $service);
    expect(Validator::make(['payment' => ['paymentId' => $wrongCtxPay->id, 'intentId' => $wrongCtxIntent->id]], ['payment' => [$wrongCtxRule]])->fails())->toBeTrue();

    // Already consumed rejected.
    ['payment' => $usedPay, 'intent' => $usedIntent] = e07t2SeedPayment($fake, 'e07-t2-payment-form', 'payment', 'idem-used', ['consumed_at' => CarbonImmutable::now('UTC')]);
    $usedRule = new PaymentSettled($fieldReject, 'e07-t2-payment-form', 'payment', 'idem-used', null, null, ['quantity' => 2], 1, null, $manager, $service);
    expect(Validator::make(['payment' => ['paymentId' => $usedPay->id, 'intentId' => $usedIntent->id]], ['payment' => [$usedRule]])->fails())->toBeTrue();

    // Cross-tenant lookup and metadata mismatches rejected.
    ['payment' => $tenantPay, 'intent' => $tenantIntent] = e07t2SeedPayment($fake, 'e07-t2-payment-form', 'payment', 'idem-tenant', ['tenant_id' => 'tenant-a']);
    $tenantRule = new PaymentSettled($fieldReject, 'e07-t2-payment-form', 'payment', 'idem-tenant', 'tenant-b', null, ['quantity' => 2], 1, null, $manager, $service);
    expect(Validator::make(['payment' => ['paymentId' => $tenantPay->id, 'intentId' => $tenantIntent->id]], ['payment' => [$tenantRule]])->fails())->toBeTrue();

    ['payment' => $metaTenantPay, 'intent' => $metaTenantIntent] = e07t2SeedPayment($fake, 'e07-t2-payment-form', 'payment', 'idem-mt', [
        'tenant_id' => 'tenant-a',
        'intent_metadata' => ['fb_tenant_id' => 'tenant-b'],
    ]);
    $metaTenantRule = new PaymentSettled($fieldReject, 'e07-t2-payment-form', 'payment', 'idem-mt', 'tenant-a', null, ['quantity' => 2], 1, null, $manager, $service);
    expect(Validator::make(['payment' => ['paymentId' => $metaTenantPay->id, 'intentId' => $metaTenantIntent->id]], ['payment' => [$metaTenantRule]])->fails())->toBeTrue();

    ['payment' => $metaFormPay, 'intent' => $metaFormIntent] = e07t2SeedPayment($fake, 'e07-t2-payment-form', 'payment', 'idem-mf', [
        'intent_metadata' => ['fb_form_key' => 'other-form'],
    ]);
    $metaFormRule = new PaymentSettled($fieldReject, 'e07-t2-payment-form', 'payment', 'idem-mf', null, null, ['quantity' => 2], 1, null, $manager, $service);
    expect(Validator::make(['payment' => ['paymentId' => $metaFormPay->id, 'intentId' => $metaFormIntent->id]], ['payment' => [$metaFormRule]])->fails())->toBeTrue();

    // Uncompleted intent status rejected.
    ['payment' => $incPay, 'intent' => $incIntent] = e07t2SeedPayment($fake, 'e07-t2-payment-form', 'payment', 'idem-inc', ['status' => PaymentStatus::RequiresPaymentMethod]);
    $incRule = new PaymentSettled($fieldReject, 'e07-t2-payment-form', 'payment', 'idem-inc', null, null, ['quantity' => 2], 1, null, $manager, $service);
    expect(Validator::make(['payment' => ['paymentId' => $incPay->id, 'intentId' => $incIntent->id]], ['payment' => [$incRule]])->fails())->toBeTrue();

    // Livemode mismatch rejected.
    ['payment' => $livePay, 'intent' => $liveIntent] = e07t2SeedPayment($fake, 'e07-t2-payment-form', 'payment', 'idem-live', ['livemode' => true, 'intent_livemode' => true]);
    $liveRule = new PaymentSettled($fieldReject, 'e07-t2-payment-form', 'payment', 'idem-live', null, null, ['quantity' => 2], 1, null, $manager, $service);
    expect(Validator::make(['payment' => ['paymentId' => $livePay->id, 'intentId' => $liveIntent->id]], ['payment' => [$liveRule]])->fails())->toBeTrue();

    // Amount mismatch under default Reject policy produces ZERO automatic refunds.
    ['payment' => $rejectPay, 'intent' => $rejectIntent] = e07t2SeedPayment($fake, 'e07-t2-payment-form', 'payment', 'idem-reject', ['amount' => 3000]);
    $rejectRule = new PaymentSettled($fieldReject, 'e07-t2-payment-form', 'payment', 'idem-reject', null, null, ['quantity' => 4], 1, null, $manager, $service);
    expect(Validator::make(['payment' => ['paymentId' => $rejectPay->id, 'intentId' => $rejectIntent->id]], ['payment' => [$rejectRule]])->fails())->toBeTrue();
    expect($fake->refunds)->toBe([]);
    Event::assertDispatched(PaymentAmountMismatched::class, static fn (PaymentAmountMismatched $e): bool => $e->paymentId === $rejectPay->id && $e->policy === AmountMismatch::Reject->value);
    Event::assertNotDispatched(PaymentRefunded::class);

    // Amount mismatch under explicit RefundAndRetry issues row-locked refund fb_refund_{id} once.
    ['payment' => $refundPay, 'intent' => $refundIntent] = e07t2SeedPayment($fake, 'e07-t2-payment-form', 'payment', 'idem-refund', ['amount' => 3000]);
    $refundRule = new PaymentSettled($fieldRefund, 'e07-t2-payment-form', 'payment', 'idem-refund', null, null, ['quantity' => 4], 1, null, $manager, $service);
    expect(Validator::make(['payment' => ['paymentId' => $refundPay->id, 'intentId' => $refundIntent->id]], ['payment' => [$refundRule]])->fails())->toBeTrue();
    $fake->assertRefunded("fb_refund_{$refundPay->id}");
    expect($fake->refunds)->toHaveCount(1);
    $refundPay->refresh();
    expect($refundPay->status)->toBe(PaymentStatus::Refunded);
    expect($refundPay->amount_refunded)->toBe(3000);
    Event::assertDispatched(PaymentRefunded::class);

    // Re-running mismatch handler must NOT double-refund.
    $service->handleAmountMismatch($refundPay, $refundIntent, 6000, 'gbp', AmountMismatch::RefundAndRetry, $fake);
    expect($fake->refunds)->toHaveCount(1);

    // RequiresCapture under RefundAndRetry cancels with fb_cancel_{id}.
    ['payment' => $capPay, 'intent' => $capIntent] = e07t2SeedPayment($fake, 'e07-t2-payment-form', 'payment', 'idem-cap', ['status' => PaymentStatus::RequiresCapture, 'amount' => 3000]);
    $service->handleAmountMismatch($capPay, $capIntent, 6000, 'gbp', AmountMismatch::RefundAndRetry, $fake);
    expect($fake->cancellations)->toContain("fb_cancel_{$capPay->id}");
    expect($capPay->fresh()?->status)->toBe(PaymentStatus::Canceled);

    // Happy-path submit atomically consumes the payment and dispatches PaymentConsumed.
    $user = TestUser::query()->create(['name' => 'Pay Submit User', 'email' => 'paysubmit-e07t2@test.local']);
    $okToken = (string) E07T2PaymentForm::make()->toInertiaProps(e07t2RequestFor($user))['contextToken'];
    $okCtx = ContextSigner::verify($okToken, e07t2RequestFor($user), 'e07-t2-payment-form');
    ['payment' => $okPay, 'intent' => $okIntent] = e07t2SeedPayment($fake, 'e07-t2-payment-form', 'payment', $okCtx->idempotencyKey, ['amount' => 3000]);

    E07T2PaymentForm::make()->submit(
        e07t2RequestFor($user, method: 'POST', payload: [
            'item_name' => 'Widget',
            'quantity' => 2,
            'payment' => ['paymentId' => $okPay->id, 'intentId' => $okIntent->id],
        ], token: $okToken),
    );
    expect($okPay->fresh()?->consumed_at)->not->toBeNull();
    Event::assertDispatched(PaymentConsumed::class, static fn (PaymentConsumed $e): bool => $e->paymentId === $okPay->id);

    // handle() exception inside submission transaction rolls back consumed_at.
    $rbToken = (string) E07T2PaymentRollbackForm::make()->toInertiaProps(e07t2RequestFor($user))['contextToken'];
    $rbCtx = ContextSigner::verify($rbToken, e07t2RequestFor($user), 'e07-t2-payment-rollback-form');
    ['payment' => $rbPay, 'intent' => $rbIntent] = e07t2SeedPayment($fake, 'e07-t2-payment-rollback-form', 'payment', $rbCtx->idempotencyKey, [
        'form_class' => E07T2PaymentRollbackForm::class,
        'amount' => 3000,
    ]);

    try {
        E07T2PaymentRollbackForm::make()->submit(
            e07t2RequestFor($user, method: 'POST', payload: [
                'quantity' => 2,
                'payment' => ['paymentId' => $rbPay->id, 'intentId' => $rbIntent->id],
            ], token: $rbToken),
        );
        $this->fail('Expected handle() exception.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Simulated failure after payment consumption.');
    }

    $rbPay->refresh();
    expect($rbPay->consumed_at)->toBeNull();
    expect($rbPay->submission_id)->toBeNull();
});

it('enforces CSRF-exempt Stripe webhook HMAC verification, rotation, empty webhook_secrets fail-closed 500, dedupe, and out-of-order monotonic status precedence', function (): void {
    Queue::fake();
    Event::fake([PaymentRefunded::class, PaymentDisputed::class]);

    $route = Route::getRoutes()->getByName('form-builder.payments.webhook');
    if (! $route instanceof RoutingRoute) {
        $this->fail('Expected form-builder.payments.webhook route to be registered.');
    }
    $middleware = $route->gatherMiddleware();
    expect($middleware)->not->toContain('web');
    expect($middleware)->not->toContain(ValidateCsrfToken::class);
    expect($middleware)->not->toContain(VerifyFormContextToken::class);

    $nowTs = time();
    $payload = json_encode([
        'id' => 'evt_test_1',
        'type' => 'payment_intent.succeeded',
        'created' => $nowTs,
        'data' => [
            'object' => [
                'id' => 'pi_test_webhook',
                'metadata' => ['fb_payment_id' => '01JTESTPAY0000000000000001'],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    // Empty webhook_secrets MUST fail closed with HTTP 500 (never skip verification).
    config()->set('form-builder.payments.drivers.stripe.webhook_secrets', []);
    Payments::forgetDrivers();
    $this->call(
        'POST',
        '/_form-builder/webhooks/payments/stripe',
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json'],
        $payload,
    )
        ->assertStatus(500)
        ->assertJsonPath('code', InvalidWebhookSignatureException::ERROR_CODE);
    expect(FormPaymentEvent::query()->count())->toBe(0);
    Queue::assertNothingPushed();

    // Configure rotated secrets: old secret still verifies, bad signature & expired timestamp return 400.
    config()->set('form-builder.payments.drivers.stripe.webhook_secrets', ['whsec_new_secret', 'whsec_old_secret']);
    config()->set('form-builder.payments.drivers.stripe.webhook_tolerance', 300);
    Payments::forgetDrivers();

    $this->call(
        'POST',
        '/_form-builder/webhooks/payments/stripe',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't='.$nowTs.',v1='.str_repeat('0', 64),
        ],
        $payload,
    )->assertStatus(400);

    $expiredSig = StripeGateway::signPayload($payload, 'whsec_new_secret', $nowTs - 600);
    $this->call(
        'POST',
        '/_form-builder/webhooks/payments/stripe',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $expiredSig,
        ],
        $payload,
    )->assertStatus(400);

    $this->call('POST', '/_form-builder/webhooks/payments/unknown_gw', [], [], [], ['CONTENT_TYPE' => 'application/json'], $payload)
        ->assertStatus(404);

    // Valid rotated (old) secret -> 200 + event row inserted + job dispatched.
    $rotatedSig = StripeGateway::signPayload($payload, 'whsec_old_secret', $nowTs);
    $this->call(
        'POST',
        '/_form-builder/webhooks/payments/stripe',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $rotatedSig,
        ],
        $payload,
    )->assertOk();

    expect(FormPaymentEvent::query()->count())->toBe(1);
    Queue::assertPushed(ProcessPaymentWebhookJob::class, 1);

    // Duplicate event_id dedupes via insertOrIgnore and does not re-dispatch once processed.
    /** @var FormPaymentEvent $evRow */
    $evRow = FormPaymentEvent::query()->firstOrFail();
    $evRow->processed_at = CarbonImmutable::now('UTC');
    $evRow->save();

    $this->call(
        'POST',
        '/_form-builder/webhooks/payments/stripe',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $rotatedSig,
        ],
        $payload,
    )->assertOk();

    expect(FormPaymentEvent::query()->count())->toBe(1);
    Queue::assertPushed(ProcessPaymentWebhookJob::class, 1);

    // ProcessPaymentWebhookJob enforces monotonic status precedence (never regresses succeeded).
    $fake = Payments::fake();
    ['payment' => $payment] = e07t2SeedPayment($fake, 'e07-t2-payment-form', 'payment', 'idem-wh', ['amount' => 3000, 'status' => PaymentStatus::Succeeded]);
    $payment->last_event_at = CarbonImmutable::createFromTimestampUTC(1000);
    $payment->save();

    /** @var PaymentService $service */
    $service = $this->app->make(PaymentService::class);
    $runEvent = static function (string $id, string $type, int $created, array $extra = []) use ($payment, $service): void {
        $row = FormPaymentEvent::query()->create([
            'id' => (string) Str::ulid(),
            'gateway' => 'fake',
            'event_id' => $id,
            'type' => $type,
            'payload' => [
                'id' => $id,
                'type' => $type,
                'created' => $created,
                'data' => [
                    'object' => array_merge([
                        'id' => $payment->gateway_intent_id,
                        'metadata' => ['fb_payment_id' => $payment->id],
                    ], $extra),
                ],
            ],
        ]);
        (new ProcessPaymentWebhookJob($row->id))->handle($service);
    };

    $runEvent('evt_oo_processing', 'payment_intent.processing', 1005);
    expect($payment->fresh()?->status)->toBe(PaymentStatus::Succeeded);

    $runEvent('evt_oo_failed', 'payment_intent.payment_failed', 1010, ['last_payment_error' => ['code' => 'card_declined']]);
    expect($payment->fresh()?->status)->toBe(PaymentStatus::Succeeded);

    $runEvent('evt_oo_old', 'charge.refunded', 900, ['amount_refunded' => 3000]);
    expect($payment->fresh()?->status)->toBe(PaymentStatus::Succeeded);

    $runEvent('evt_partial_refund', 'charge.refunded', 1020, ['amount_refunded' => 1000]);
    expect($payment->fresh()?->status)->toBe(PaymentStatus::PartiallyRefunded);
    expect($payment->fresh()?->amount_refunded)->toBe(1000);

    $runEvent('evt_full_refund', 'charge.refunded', 1030, ['amount_refunded' => 3000]);
    expect($payment->fresh()?->status)->toBe(PaymentStatus::Refunded);
    expect($payment->fresh()?->amount_refunded)->toBe(3000);

    ['payment' => $disputedPay] = e07t2SeedPayment($fake, 'e07-t2-payment-form', 'payment', 'idem-disp', ['amount' => 2000, 'status' => PaymentStatus::Succeeded]);
    $dispRow = FormPaymentEvent::query()->create([
        'id' => (string) Str::ulid(),
        'gateway' => 'fake',
        'event_id' => 'evt_dispute_1',
        'type' => 'charge.dispute.created',
        'payload' => [
            'id' => 'evt_dispute_1',
            'type' => 'charge.dispute.created',
            'created' => 2000,
            'data' => [
                'object' => [
                    'payment_intent' => $disputedPay->gateway_intent_id,
                    'metadata' => ['fb_payment_id' => $disputedPay->id],
                ],
            ],
        ],
    ]);
    (new ProcessPaymentWebhookJob($dispRow->id))->handle($service);
    expect($disputedPay->fresh()?->status)->toBe(PaymentStatus::Disputed);
    Event::assertDispatched(PaymentDisputed::class);
    Event::assertDispatched(PaymentRefunded::class);
});

it('serves signed GET /payments/return with no-referrer/no-store headers and same-origin return_to validation', function (): void {
    $fake = Payments::fake();
    ['payment' => $payment] = e07t2SeedPayment($fake, 'e07-t2-payment-form', 'payment', 'idem-ret', [
        'return_to' => '/checkout/complete',
    ]);

    $validUrl = URL::temporarySignedRoute('form-builder.payments.return', now()->addMinutes(30), [
        'formKey' => 'e07-t2-payment-form',
        'payment' => $payment->id,
        'payment_intent' => $payment->gateway_intent_id,
    ]);
    $resp = $this->get($validUrl)->assertStatus(302);
    expect((string) $resp->headers->get('Location'))->toBe('/checkout/complete?fb_payment='.$payment->id);
    expect((string) $resp->headers->get('Referrer-Policy'))->toBe('no-referrer');
    expect((string) $resp->headers->get('Cache-Control'))->toContain('no-store');

    $stripeBaseUrl = URL::temporarySignedRoute('form-builder.payments.return', now()->addMinutes(30), [
        'formKey' => 'e07-t2-payment-form',
        'payment' => $payment->id,
    ]);
    $stripeRedirectUrl = $stripeBaseUrl.'&payment_intent='.rawurlencode((string) $payment->gateway_intent_id).'&payment_intent_client_secret=pi_test_secret&redirect_status=succeeded';
    $stripeResp = $this->get($stripeRedirectUrl)->assertStatus(302);
    expect((string) $stripeResp->headers->get('Location'))->toBe('/checkout/complete?fb_payment='.$payment->id);

    $mismatchUrl = URL::temporarySignedRoute('form-builder.payments.return', now()->addMinutes(30), [
        'formKey' => 'e07-t2-payment-form',
        'payment' => $payment->id,
        'payment_intent' => 'pi_wrong_intent',
    ]);
    $mismatchResp = $this->get($mismatchUrl)->assertStatus(302);
    expect((string) $mismatchResp->headers->get('Location'))->toBe('/checkout/complete?fb_payment_error=mismatch');
    expect((string) $mismatchResp->headers->get('Referrer-Policy'))->toBe('no-referrer');
    expect((string) $mismatchResp->headers->get('Cache-Control'))->toContain('no-store');

    $payment->return_to = 'https://evil.example/phish';
    $payment->save();
    $evilResp = $this->get($validUrl)->assertStatus(302);
    expect((string) $evilResp->headers->get('Location'))->toBe('/?fb_payment='.$payment->id);

    $payment->return_to = '//evil.example/phish';
    $payment->save();
    $protoResp = $this->get($validUrl)->assertStatus(302);
    expect((string) $protoResp->headers->get('Location'))->toBe('/?fb_payment='.$payment->id);

    $unsignedResp = $this->get('/_form-builder/e07-t2-payment-form/payments/return?payment='.$payment->id)->assertStatus(403);
    expect((string) $unsignedResp->headers->get('Referrer-Policy'))->toBe('no-referrer');
    expect((string) $unsignedResp->headers->get('Cache-Control'))->toContain('no-store');
});

it('detects orphaned payments and syncs stale creating rows via form-builder:reconcile-payments', function (): void {
    Event::fake([PaymentOrphaned::class, PaymentRefunded::class]);
    $fake = Payments::fake();
    $now = CarbonImmutable::parse('2026-12-23 12:00:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    ['payment' => $orphan] = e07t2SeedPayment($fake, 'e07-t2-payment-form', 'payment', 'idem-orphan', ['status' => PaymentStatus::Succeeded]);
    DB::table('form_payments')->where('id', $orphan->id)->update(['updated_at' => $now->subMinutes(45)]);

    ['payment' => $consumed] = e07t2SeedPayment($fake, 'e07-t2-payment-form', 'payment', 'idem-consumed', ['status' => PaymentStatus::Succeeded, 'consumed_at' => $now->subMinutes(40)]);
    DB::table('form_payments')->where('id', $consumed->id)->update(['updated_at' => $now->subMinutes(45)]);

    ['payment' => $staleCreating] = e07t2SeedPayment($fake, 'e07-t2-payment-form', 'payment', 'idem-stale', [
        'status' => PaymentStatus::Creating,
        'intent_status' => PaymentStatus::Succeeded->value,
    ]);
    DB::table('form_payments')->where('id', $staleCreating->id)->update(['updated_at' => $now->subMinutes(15)]);

    $exit = Artisan::call('form-builder:reconcile-payments', ['--minutes' => 30, '--action' => 'event']);
    expect($exit)->toBe(0);

    Event::assertDispatched(PaymentOrphaned::class, static fn (PaymentOrphaned $e): bool => $e->paymentId === $orphan->id && $e->action === 'event');
    Event::assertNotDispatched(PaymentOrphaned::class, static fn (PaymentOrphaned $e): bool => $e->paymentId === $consumed->id);
    expect($staleCreating->fresh()?->status)->toBe(PaymentStatus::Succeeded);

    $refundExit = Artisan::call('form-builder:reconcile-payments', ['--minutes' => 30, '--action' => 'refund']);
    expect($refundExit)->toBe(0);
    $fake->assertRefunded("fb_orphan_refund_{$orphan->id}");
    expect($orphan->fresh()?->status)->toBe(PaymentStatus::Refunded);
    Event::assertDispatched(PaymentRefunded::class);

    expect(Artisan::call('form-builder:reconcile-payments', ['--minutes' => 0]))->toBe(1);
    expect(Artisan::call('form-builder:reconcile-payments', ['--action' => 'drop']))->toBe(1);
});

it('registers PaymentsPrivacyResource (financial hold) and PaymentEventsPrivacyResource (90d payload nulling)', function (): void {
    $paymentsResource = Privacy::retainableResource(PaymentsPrivacyResource::RESOURCE_NAME);
    $eventsResource = Privacy::retainableResource(PaymentEventsPrivacyResource::RESOURCE_NAME);

    expect($paymentsResource)->toBeInstanceOf(PaymentsPrivacyResource::class);
    expect($eventsResource)->toBeInstanceOf(PaymentEventsPrivacyResource::class);
    expect($paymentsResource?->defaultPolicy()->getDays())->toBe(2555);
    expect($eventsResource?->defaultPolicy()->getDays())->toBe(90);
    expect($eventsResource?->defaultPolicy()->getAction())->toBe(RetentionPolicy::ACTION_ANONYMISE);
    expect($eventsResource?->defaultPolicy()->getAnchor(RetentionAnchor::createdAt())->value())->toBe(RetentionAnchor::CREATED_AT);

    $fake = Payments::fake();
    ['payment' => $payment] = e07t2SeedPayment($fake, 'e07-t2-payment-form', 'payment', 'idem-priv', [
        'return_to' => '/checkout',
        'last_error_code' => 'card_declined',
        'metadata' => ['attempt_number' => 2],
    ]);

    /** @var PaymentsPrivacyResource $payRes */
    $payRes = $paymentsResource;
    $ref = new PrivacyRecordRef(
        resource: PaymentsPrivacyResource::RESOURCE_NAME,
        recordId: $payment->id,
        role: 'subject',
        matchedFieldPaths: ['metadata'],
        formKey: $payment->form_key,
    );

    config()->set('form-builder.payments.financial_hold', true);
    $heldPlan = $payRes->plan($ref, ErasureStrategy::Anonymise);
    expect($heldPlan->action)->toBe('withheld');
    expect($payRes->erase($heldPlan)->status)->toBe('withheld');
    expect($payment->fresh()?->return_to)->toBe('/checkout');

    config()->set('form-builder.payments.financial_hold', false);
    $erasePlan = $payRes->plan($ref, ErasureStrategy::Anonymise);
    expect($erasePlan->action)->toBe('anonymise');
    expect($payRes->erase($erasePlan)->status)->toBe('anonymised');
    $scrubbed = $payment->fresh();
    expect($scrubbed?->return_to)->toBeNull();
    expect($scrubbed?->last_error_code)->toBeNull();
    expect($scrubbed?->metadata)->toBeNull();
    expect($scrubbed?->amount)->toBe(3000);
    expect($scrubbed?->currency)->toBe('gbp');

    $writer = new DsrExportWriter(encrypt: false);
    $payRes->export($ref, $writer);
    expect($writer->entryCount())->toBe(1);
    $writer->abort();

    $now = CarbonImmutable::parse('2026-12-23 12:00:00 UTC');
    $oldEvent = FormPaymentEvent::query()->create([
        'id' => (string) Str::ulid(),
        'gateway' => 'stripe',
        'event_id' => 'evt_old_95d',
        'type' => 'payment_intent.succeeded',
        'payment_id' => $payment->id,
        'payload' => ['secret_billing' => 'alice@example.com'],
        'processed_at' => $now->subDays(95),
    ]);
    DB::table('form_payment_events')->where('id', $oldEvent->id)->update(['created_at' => $now->subDays(95)]);

    $recentEvent = FormPaymentEvent::query()->create([
        'id' => (string) Str::ulid(),
        'gateway' => 'stripe',
        'event_id' => 'evt_recent_10d',
        'type' => 'payment_intent.succeeded',
        'payment_id' => $payment->id,
        'payload' => ['secret_billing' => 'bob@example.com'],
        'processed_at' => $now->subDays(10),
    ]);
    DB::table('form_payment_events')->where('id', $recentEvent->id)->update(['created_at' => $now->subDays(10)]);

    /** @var PaymentEventsPrivacyResource $evRes */
    $evRes = $eventsResource;
    $policy = $evRes->defaultPolicy();
    $cutoff = $policy->cutoff($now);
    expect($cutoff)->not->toBeNull();
    $candidateIds = $evRes->candidates($policy, $cutoff, null)->pluck('id')->all();
    expect($candidateIds)->toBe([$oldEvent->id]);

    $evRes->anonymise($oldEvent, AnonymisationPlan::make(Anonymiser::null()));
    $after = FormPaymentEvent::query()->find($oldEvent->id);
    expect($after)->not->toBeNull();
    expect($after?->payload)->toBeNull();
    expect($after?->event_id)->toBe('evt_old_95d');
});

it('enforces VerifyBotDetection:payments on quote and intent routes', function (): void {
    config()->set('form-builder.bot_detection.detectors.fake_verify', ['driver' => 'fake']);
    $this->app->forgetScopedInstances();
    $fake = Payments::fake();
    FormBuilder::register(E07T2PaymentBotForm::class);

    $user = TestUser::query()->create(['name' => 'Pay Bot User', 'email' => 'paybot-e07t2@test.local']);
    $token = (string) E07T2PaymentBotForm::make()->toInertiaProps(e07t2RequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/e07-t2-payment-bot-form/payments/payment/quote', [
            'values' => ['quantity' => 2],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', FormErrorCode::BotCheckFailed->value);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/e07-t2-payment-bot-form/payments/payment/intent', [
            'values' => ['quantity' => 2],
            BotDetectionGuard::RESERVED_INPUT_KEY => ['v' => 1, 'detectors' => ['fake_verify' => ['token' => 'fake-fail']]],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', FormErrorCode::BotCheckFailed->value);

    $fake->assertNoIntentCreated();

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/e07-t2-payment-bot-form/payments/payment/intent', [
            'values' => ['quantity' => 2],
            BotDetectionGuard::RESERVED_INPUT_KEY => ['v' => 1, 'detectors' => ['fake_verify' => ['token' => 'fake-pass']]],
        ])
        ->assertOk()
        ->assertJsonPath('amount', 3000);

    $fake->assertIntentCreatedCount(1);
});

// ---------------------------------------------------------------------------
// 5. CodeEditor
// ---------------------------------------------------------------------------

it('validates ValidJson depth, maxBytes, jsonStructure, storeDecoded round-trip, and rejects XXE DOCTYPE/ENTITY in ValidXml', function (): void {
    expect(Validator::make(['json' => '{"a":{"b":{"c":1}}}'], ['json' => [new ValidJson(maxDepth: 2)]])->fails())->toBeTrue();
    expect(Validator::make(['json' => '{"a":{"b":1}}'], ['json' => [new ValidJson(maxDepth: 3)]])->passes())->toBeTrue();
    expect(Validator::make(['json' => '{"k":"'.str_repeat('x', 50).'"}'], ['json' => [new ValidJson(maxBytes: 20)]])->fails())->toBeTrue();

    $structRule = new ValidJson(maxDepth: 32, structure: [
        'event' => ['required', 'string'],
        'data' => ['required', 'array'],
        'data.*.id' => ['required', 'integer'],
    ]);
    $badStruct = Validator::make(['json' => '{"event":123,"data":[{"id":"not-int"}]}'], ['json' => [$structRule]]);
    expect($badStruct->fails())->toBeTrue();
    $joined = implode(' ', $badStruct->errors()->get('json'));
    expect($joined)->toContain('event');
    expect($joined)->toContain('data.0.id');

    expect(Validator::make(['json' => '{"event":"order.paid","data":[{"id":42}]}'], ['json' => [$structRule]])->passes())->toBeTrue();

    $editor = CodeEditor::make('tpl')->language(CodeLanguage::Json)->storeDecoded();
    $decoded = $editor->normalizeWireValueWithContext('{"a":1,"b":"ok"}', new NormalizationContext(fieldPath: 'tpl'));
    expect($decoded)->toBe(['a' => 1, 'b' => 'ok']);
    $wireBack = $editor->toWireValue($decoded, new NormalizationContext(fieldPath: 'tpl'));
    expect($wireBack)->toBeString()->toContain('"a": 1');

    $xmlRule = new ValidXml(maxBytes: 256);
    expect(Validator::make(['xml' => '<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><root>&xxe;</root>'], ['xml' => [$xmlRule]])->fails())->toBeTrue();
    expect(Validator::make(['xml' => '<?xml version="1.0"?><!DOCTYPE root><root/>'], ['xml' => [$xmlRule]])->fails())->toBeTrue();
    expect(Validator::make(['xml' => '<!entity x "y"><root/>'], ['xml' => [$xmlRule]])->fails())->toBeTrue();
    expect(Validator::make(['xml' => '<root><unclosed>'], ['xml' => [$xmlRule]])->fails())->toBeTrue();
    expect(Validator::make(['xml' => '<root>'.str_repeat('a', 300).'</root>'], ['xml' => [$xmlRule]])->fails())->toBeTrue();
    expect(Validator::make(['xml' => '<root><item id="1">ok</item></root>'], ['xml' => [$xmlRule]])->passes())->toBeTrue();
});

it('rejects unsafe !php/object YAML tags in ValidYaml when symfony/yaml is installed', function (): void {
    if (! class_exists('Symfony\\Component\\Yaml\\Yaml')) {
        expect(static fn () => ValidYaml::assertDependencyAvailable())
            ->toThrow(MissingFieldDependencyException::class);

        $this->markTestSkipped('symfony/yaml is not installed.');
    }

    $validator = Validator::make(
        ['yaml' => "obj: !php/object 'O:8:\"stdClass\":0:{}'"],
        ['yaml' => [new ValidYaml]],
    );

    expect($validator->fails())->toBeTrue();
});

// ---------------------------------------------------------------------------
// 6. RecurrenceField
// ---------------------------------------------------------------------------

it('canonicalizes RRULE order, converts UNTIL to UTC, rejects COUNT+UNTIL, enforces <50ms DoS cap, and matches RecurrenceSummarizer key cases', function (): void {
    $engine = new RecurrenceEngine;
    $summarizer = new RecurrenceSummarizer($engine);

    expect($engine->canonicalize('COUNT=10;BYDAY=WE,MO;FREQ=WEEKLY'))
        ->toBe('FREQ=WEEKLY;INTERVAL=1;BYDAY=MO,WE;COUNT=10');

    // UNTIL local end-of-day -> UTC for TZID start (Europe/London BST = UTC+1 on 2027-06-30).
    expect($engine->canonicalize('FREQ=DAILY;UNTIL=20270630', allDay: false, tzid: 'Europe/London'))
        ->toBe('FREQ=DAILY;INTERVAL=1;UNTIL=20270630T225959Z');

    expect($engine->canonicalize('FREQ=DAILY;UNTIL=20270630T120000Z', allDay: true))
        ->toBe('FREQ=DAILY;INTERVAL=1;UNTIL=20270630');

    expect(static fn () => $engine->parse('FREQ=DAILY;COUNT=5;UNTIL=20270630T225959Z'))
        ->toThrow(InvalidArgumentException::class);

    $rule = new ValidRecurrence(
        allowedFrequencies: [RecurrenceFrequency::Daily, RecurrenceFrequency::Weekly, RecurrenceFrequency::Monthly, RecurrenceFrequency::Yearly],
        allowInfinite: false,
        maxOccurrences: 500,
        maxSpan: 'P2Y',
    );

    expect(Validator::make(['s' => ['dtstart' => '2027-01-01T09:00:00', 'tzid' => 'Europe/London', 'allDay' => false, 'rrule' => 'FREQ=DAILY;COUNT=5;UNTIL=20270110T090000Z']], ['s' => [$rule]])->fails())->toBeTrue();
    expect(Validator::make(['s' => ['dtstart' => '2027-01-01T09:00:00', 'tzid' => 'Europe/London', 'allDay' => false, 'rrule' => 'FREQ=HOURLY;COUNT=3']], ['s' => [$rule]])->fails())->toBeTrue();

    // Unbounded daily rule rejected within < 50 ms DoS cap.
    $startNs = hrtime(true);
    $unboundedValidator = Validator::make(
        ['s' => ['dtstart' => '2027-01-01T09:00:00', 'tzid' => 'UTC', 'allDay' => false, 'rrule' => 'FREQ=DAILY;INTERVAL=1']],
        ['s' => [$rule]],
    );
    $elapsedMs = (hrtime(true) - $startNs) / 1_000_000;
    expect($unboundedValidator->fails())->toBeTrue();
    expect($elapsedMs)->toBeLessThan(50.0);

    // RecurrenceField Object -> ICalendar wire round-trip.
    $recField = RecurrenceField::make('schedule')->timezone('Europe/London')->storeAs(RecurrenceStorage::ICalendar);
    $ical = $recField->normalizeWireValueWithContext([
        'dtstart' => '2027-01-04T09:00:00',
        'tzid' => 'Europe/London',
        'allDay' => false,
        'rrule' => 'COUNT=10;BYDAY=WE,MO;FREQ=WEEKLY',
    ], new NormalizationContext(fieldPath: 'schedule'));
    expect($ical)->toBe("DTSTART;TZID=Europe/London:20270104T090000\r\nRRULE:FREQ=WEEKLY;INTERVAL=1;BYDAY=MO,WE;COUNT=10");

    // RecurrenceSummarizer key cases.
    expect($summarizer->summarize('FREQ=DAILY;INTERVAL=1'))->toBe('Every day');
    expect($summarizer->summarize('FREQ=WEEKLY;INTERVAL=2;BYDAY=WE,MO;COUNT=10'))->toBe('Every 2 weeks on Monday and Wednesday, 10 times');
    expect($summarizer->summarize('FREQ=MONTHLY;BYMONTHDAY=-1'))->toBe('Every month on the last day');
    expect($summarizer->summarize('FREQ=MONTHLY;BYMONTHDAY=31'))->toBe('Every month on day 31 (months without day 31 are skipped)');
    expect($summarizer->summarize('FREQ=MONTHLY;BYDAY=2TU'))->toBe('Every month on the second Tuesday');
    expect($summarizer->summarize('FREQ=YEARLY;BYMONTH=6;BYMONTHDAY=30;UNTIL=20270630T225959Z', allDay: false, tzid: 'Europe/London'))
        ->toBe('Every year on 30 June, until 30 June 2027');
    expect($summarizer->summarize('FREQ=WEEKLY;INTERVAL=1;BYDAY=FR;COUNT=1', exdatesCount: 1))
        ->toBe('Every week on Friday, 1 time, excluding 1 date');
});

// ---------------------------------------------------------------------------
// 7. SQLite migration reversibility (up / down / re-up)
// ---------------------------------------------------------------------------

it('supports reversible up(), down(), and re-up() SQLite migrations for form_payments and form_payment_events', function (): void {
    $paymentsMigration = require dirname(__DIR__, 2).'/database/migrations/create_form_payments_table.php.stub';
    $eventsMigration = require dirname(__DIR__, 2).'/database/migrations/create_form_payment_events_table.php.stub';

    expect(Schema::hasTable('form_payments'))->toBeTrue();
    expect(Schema::hasTable('form_payment_events'))->toBeTrue();

    $eventsMigration->down();
    $paymentsMigration->down();

    expect(Schema::hasTable('form_payment_events'))->toBeFalse();
    expect(Schema::hasTable('form_payments'))->toBeFalse();

    $paymentsMigration->up();
    $eventsMigration->up();

    expect(Schema::hasTable('form_payments'))->toBeTrue();
    expect(Schema::hasTable('form_payment_events'))->toBeTrue();
    expect(Schema::hasColumns('form_payments', ['id', 'gateway_intent_id', 'status', 'amount', 'currency', 'context_hash', 'consumed_at', 'livemode']))->toBeTrue();
    expect(Schema::hasColumns('form_payment_events', ['id', 'gateway', 'event_id', 'type', 'payment_id', 'payload', 'processed_at']))->toBeTrue();
});
