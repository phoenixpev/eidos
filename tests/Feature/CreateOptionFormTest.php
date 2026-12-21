<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Conditions\HiddenStateCleaner;
use Eidos\Forms\Contracts\LookupProviderContract;
use Eidos\Forms\DataProviders\LookupContext;
use Eidos\Forms\DataProviders\LookupResult;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Formulas\FormulaAst;
use Eidos\Forms\Formulas\FormulaEvaluator;
use Eidos\Forms\Formulas\FormulaParser;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Testing\TestableForm;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Validation\FormValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

final class CreateOptionDummyLookup implements LookupProviderContract
{
    public function lookup(mixed $value, LookupContext $context): LookupResult
    {
        return LookupResult::found(['notes' => 'found']);
    }
}

final class CreateClientOptionForm extends AbstractForm
{
    public static int $schemaCalls = 0;

    public function id(): string
    {
        return 'create-client-option-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/_test-create-client', 'POST')
            ->modal(size: 'lg');
    }

    public function schema(): array
    {
        self::$schemaCalls++;

        return [
            TextInput::make('name')->label('Client Name')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        $name = is_array($data) && is_string($data['name'] ?? null) ? $data['name'] : 'Client';

        return OptionItem::make(
            value: 42,
            label: $name,
            description: 'Enterprise',
        );
    }
}

final class ParentWithCreateOptionForm extends AbstractForm
{
    public function id(): string
    {
        return 'parent-with-create-option';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/_test-parent-option', 'POST');
    }

    public function schema(): array
    {
        return [
            Select::make('client_id')
                ->label('Client')
                ->options([1 => 'Existing'])
                ->createOptionForm(
                    formClass: CreateClientOptionForm::class,
                    buttonLabel: '+ Add Client',
                    modalTitle: 'New Client',
                    prefillField: 'name',
                    modalSize: 'md',
                    modalMode: 'slide_over',
                ),
            Select::make('locked_client_id')
                ->label('Locked Client')
                ->options([1 => 'Existing'])
                ->canEdit(static fn (array $ctx): bool => false)
                ->createOptionForm(
                    formClass: CreateClientOptionForm::class,
                    buttonLabel: '+ Should Hide',
                ),
            TextInput::make('postcode')
                ->label('Postcode')
                ->lookup(
                    provider: CreateOptionDummyLookup::class,
                    mapsTo: ['notes'],
                ),
            TextInput::make('notes')->label('Notes'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return FormSubmissionResult::stayAndRehydrate(
            initialValues: is_array($data) ? $data : [],
            message: 'Saved.',
        );
    }
}

final class FormulaInvoiceForm extends AbstractForm
{
    /** @var array<string, mixed>|null */
    public static ?array $lastHandled = null;

    public function id(): string
    {
        return 'formula-invoice-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/_test-formula-invoice', 'POST')
            ->timezone('UTC')
            ->computedVariable('grand_total', '$subtotal + $tax')
            ->computedVariable('tax', 'round($subtotal * 0.1, 2)')
            ->computedVariable('subtotal', 'sum(items.*.line_total)');
    }

    public function schema(): array
    {
        return [
            Repeater::make('items')->schema([
                NumberInput::make('qty')->label('Qty')->required()->rules(['numeric', 'min:1']),
                NumberInput::make('unit_price')->label('Unit Price')->required()->rules(['numeric', 'min:0']),
                NumberInput::make('line_total')
                    ->label('Line Total')
                    ->formula('$.qty * $.unit_price')
                    ->rules(['numeric', 'min:0']),
            ]),
            NumberInput::make('subtotal_display')
                ->label('Subtotal')
                ->formula('$subtotal')
                ->rules(['numeric', 'min:0']),
            NumberInput::make('total_display')
                ->label('Grand Total')
                ->formula('$grand_total')
                ->rules(['numeric', 'min:0']),
            TextInput::make('due_date')
                ->label('Due Date')
                ->defaultFromFormula('addDays(today(), 7)', showResetAction: true),
            TextInput::make('currency')
                ->label('Currency')
                ->defaultFrom('country', ['GB' => 'GBP', 'US' => 'USD'], 'EUR', showResetAction: true),
            TextInput::make('country')->label('Country'),
            TextInput::make('issue_date')
                ->label('Issue Date')
                ->formula('today()'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        self::$lastHandled = is_array($data) ? $data : null;

        return $data;
    }
}

final class CircularVariablesForm extends AbstractForm
{
    public function id(): string
    {
        return 'circular-vars-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/_test-circular', 'POST')
            ->computedVariable('a', '$b + 1')
            ->computedVariable('b', '$a + 1');
    }

    public function schema(): array
    {
        return [
            TextInput::make('x')->label('X'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class SelfReferencingVariableForm extends AbstractForm
{
    public function id(): string
    {
        return 'self-ref-var-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/_test-self-ref', 'POST')
            ->computedVariable('loop', '$loop + 1');
    }

    public function schema(): array
    {
        return [
            TextInput::make('x')->label('X'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class RiskGateForm extends AbstractForm
{
    public function id(): string
    {
        return 'risk-gate-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/_test-risk-gate', 'POST')
            ->computedVariable('risk_score', 'score * 2');
    }

    public function schema(): array
    {
        return [
            NumberInput::make('score')->label('Score')->required()->rules(['numeric', 'min:0']),
            TextInput::make('escalation_reason')
                ->label('Escalation Reason')
                ->visibleWhen(Condition::gte('$risk_score', 80))
                ->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class TimezoneComputedVarForm extends AbstractForm
{
    public function id(): string
    {
        return 'tz-computed-var-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/_test-tz-computed-var', 'POST')
            ->timezone('Pacific/Kiritimati')
            ->computedVariable('current_day', 'today()');
    }

    public function schema(): array
    {
        return [
            TextInput::make('next_day_notice')
                ->label('Next Day Notice')
                ->visibleWhen(Condition::equals('$current_day', '2026-12-22')),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function createOptionRequestFor(TestUser $user, ?string $tenantId = null): Request
{
    $request = Request::create('/parent-option', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_create_opt_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    if ($tenantId !== null) {
        $request->headers->set('X-Tenant-ID', $tenantId);
    }

    return $request;
}

/**
 * @param  list<array<string, mixed>>  $nodes
 * @return array<string, array<string, mixed>>
 */
function indexCreateOptionNodes(array $nodes): array
{
    $indexed = [];
    foreach ($nodes as $node) {
        if (isset($node['name']) && is_string($node['name']) && $node['name'] !== '') {
            $indexed[$node['name']] = $node;
        }
        if (isset($node['children']) && is_array($node['children'])) {
            $indexed = [...$indexed, ...indexCreateOptionNodes($node['children'])];
        }
    }

    return $indexed;
}

beforeEach(function (): void {
    CreateClientOptionForm::$schemaCalls = 0;
    FormulaInvoiceForm::$lastHandled = null;
    FormBuilder::resolveTenantUsing(null);
});

afterEach(function (): void {
    FormBuilder::resolveTenantUsing(null);
});

it('registers FormulaParser and FormulaEvaluator singletons in the service container', function (): void {
    $parserA = app(FormulaParser::class);
    $parserB = app(FormulaParser::class);
    $evaluatorA = app(FormulaEvaluator::class);
    $evaluatorB = app(FormulaEvaluator::class);

    expect($parserA)->toBeInstanceOf(FormulaParser::class);
    expect($parserA)->toBe($parserB);
    expect($evaluatorA)->toBeInstanceOf(FormulaEvaluator::class);
    expect($evaluatorA)->toBe($evaluatorB);
});

it('mints schemaToken and populates allowedCreateForms only for editable fields without calling child schema()', function (): void {
    FormBuilder::resolveTenantUsing(static fn (?Request $request): ?string => $request?->header('X-Tenant-ID'));

    $user = TestUser::query()->create(['name' => 'Modal User', 'email' => 'modal-opt@test.local']);
    $props = ParentWithCreateOptionForm::make()->toInertiaProps(createOptionRequestFor($user, 'tenant-1'));
    $byName = indexCreateOptionNodes($props['schema']);

    // Child form schema() must NOT be eagerly evaluated during parent serialization.
    expect(CreateClientOptionForm::$schemaCalls)->toBe(0);

    // Editable field has full createOptionForm contract.
    $createConfig = $byName['client_id']['createOptionForm'];
    expect($createConfig)->toBeArray();
    expect($createConfig['formId'])->toBe('create-client-option-form');
    expect($createConfig['endpoint'])->toBe('/_form-builder/create-client-option-form/schema');
    expect($createConfig['schemaToken'])->toBeString()->not->toBe('');
    expect($createConfig['buttonLabel'])->toBe('+ Add Client');
    expect($createConfig['modalTitle'])->toBe('New Client');
    expect($createConfig['prefillField'])->toBe('name');
    expect($createConfig['modalSize'])->toBe('md');
    expect($createConfig['modalMode'])->toBe('slide_over');

    // Non-editable field omits createOptionForm.
    expect($byName['locked_client_id']['createOptionForm'])->toBeNull();

    // Parent context token records only editable createOptionForm field.
    $parentPayload = ContextTokenPayload::fromArray(json_decode(Crypt::decryptString($props['contextToken']), true, 512, JSON_THROW_ON_ERROR));
    expect($parentPayload->allowedCreateForms)->toBe([
        'client_id' => CreateClientOptionForm::class,
    ]);

    // Child schemaToken carries schema_load purpose, tenantId, ownerKey, and meta.
    $childPayload = ContextTokenPayload::fromArray(json_decode(Crypt::decryptString($createConfig['schemaToken']), true, 512, JSON_THROW_ON_ERROR));
    expect($childPayload->purpose)->toBe('schema_load');
    expect($childPayload->formClass)->toBe(CreateClientOptionForm::class);
    expect($childPayload->formId)->toBe('create-client-option-form');
    expect($childPayload->tenantId)->toBe('tenant-1');
    expect($childPayload->ownerKey)->toBe("user:{$user->id}");
    expect($childPayload->meta)->toBe([
        'createOptionForm' => true,
        'parentFormId' => 'parent-with-create-option',
        'parentFieldPath' => 'client_id',
    ]);
});

it('loads child form schema via GET /_form-builder/{child}/schema and rejects cross-tenant requests', function (): void {
    FormBuilder::resolveTenantUsing(static fn (?Request $request): ?string => $request?->header('X-Tenant-ID'));

    $user = TestUser::query()->create(['name' => 'Schema Load User', 'email' => 'modal-load@test.local']);
    $props = ParentWithCreateOptionForm::make()->toInertiaProps(createOptionRequestFor($user, 'tenant-alpha'));
    $byName = indexCreateOptionNodes($props['schema']);
    $schemaToken = $byName['client_id']['createOptionForm']['schemaToken'];
    $endpoint = $byName['client_id']['createOptionForm']['endpoint'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $schemaToken)
        ->withHeader('X-Tenant-ID', 'tenant-alpha')
        ->getJson($endpoint)
        ->assertOk()
        ->assertJsonPath('id', 'create-client-option-form')
        ->assertJsonPath('schema.0.name', 'name');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $schemaToken)
        ->withHeader('X-Tenant-ID', 'tenant-beta')
        ->getJson($endpoint)
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');
});

it('auto-wraps returned OptionItem in AbstractForm::submit() for JSON and Inertia flash payloads', function (): void {
    $user = TestUser::query()->create(['name' => 'Submit Option User', 'email' => 'modal-sub@test.local']);

    // JSON modal submit mode (`Accept: application/json`, no `X-Inertia`).
    $childTokenJson = CreateClientOptionForm::make()->toInertiaProps(createOptionRequestFor($user))['contextToken'];
    $jsonReq = Request::create('/_test-create-client', 'POST', ['name' => 'Acme Corp']);
    $jsonReq->headers->set('Accept', 'application/json');
    $jsonReq->headers->set('X-Form-Context-Token', $childTokenJson);
    $jsonReq->setUserResolver(static fn (): TestUser => $user);

    $jsonResponse = CreateClientOptionForm::make()->submit($jsonReq);
    expect($jsonResponse)->toBeInstanceOf(JsonResponse::class);
    expect($jsonResponse->getStatusCode())->toBe(200);
    $data = $jsonResponse->getData(true);
    expect($data['status'])->toBe('ok');
    expect($data['formId'])->toBe('create-client-option-form');
    expect($data['postSubmit'])->toBe('close_and_refresh_parent');
    expect($data['createdOption'])->toBe([
        'value' => 42,
        'label' => 'Acme Corp',
        'description' => 'Enterprise',
    ]);

    // Inertia / redirect flash submit mode (`X-Inertia` header present).
    $childTokenInertia = CreateClientOptionForm::make()->toInertiaProps(createOptionRequestFor($user))['contextToken'];
    $inertiaReq = Request::create('/_test-create-client', 'POST', ['name' => 'Globex Inc']);
    $inertiaReq->headers->set('Accept', 'application/json');
    $inertiaReq->headers->set('X-Inertia', 'true');
    $inertiaReq->headers->set('X-Form-Context-Token', $childTokenInertia);
    $inertiaSession = new Store('test', new ArraySessionHandler(120), 'sess_inertia_opt_'.$user->id);
    $inertiaSession->start();
    $inertiaReq->setLaravelSession($inertiaSession);
    $previousRequest = app()->bound('request') ? app('request') : null;
    app()->instance('request', $inertiaReq);
    // Rebinding 'request' triggers AuthServiceProvider to overwrite the user resolver.
    $inertiaReq->setUserResolver(static fn (): TestUser => $user);

    try {
        $redirectResponse = CreateClientOptionForm::make()->submit($inertiaReq);
    } finally {
        if ($previousRequest !== null) {
            app()->instance('request', $previousRequest);
        }
    }

    expect($redirectResponse)->toBeInstanceOf(RedirectResponse::class);
    $flash = $redirectResponse->getSession()?->get('formBuilder');
    expect($flash)->toBeArray();
    expect($flash['postSubmit'])->toBe('close_and_refresh_parent');
    expect($flash['createdOption'])->toBe([
        'value' => 42,
        'label' => 'Globex Inc',
        'description' => 'Enterprise',
    ]);
});

it('preserves allowedLookups and allowedCreateForms across rotateContextToken()', function (): void {
    $user = TestUser::query()->create(['name' => 'Rotate User', 'email' => 'modal-rotate@test.local']);
    $initialProps = ParentWithCreateOptionForm::make()->toInertiaProps(createOptionRequestFor($user));
    $initialToken = $initialProps['contextToken'];

    $submitReq = Request::create('/_test-parent-option', 'POST', [
        'client_id' => 1,
        'postcode' => 'SW1A',
        'notes' => 'hi',
    ]);
    $submitReq->headers->set('Accept', 'application/json');
    $submitReq->headers->set('X-Form-Context-Token', $initialToken);
    $submitReq->setUserResolver(static fn (): TestUser => $user);

    $response = ParentWithCreateOptionForm::make()->submit($submitReq);
    expect($response)->toBeInstanceOf(JsonResponse::class);
    $rotatedToken = $response->getData(true)['contextToken'];
    expect($rotatedToken)->toBeString()->not->toBe($initialToken);

    $rotatedPayload = ContextTokenPayload::fromArray(json_decode(Crypt::decryptString($rotatedToken), true, 512, JSON_THROW_ON_ERROR));
    expect($rotatedPayload->allowedLookups)->toBe([
        'postcode' => [
            'provider' => CreateOptionDummyLookup::class,
            'mapsTo' => ['notes'],
        ],
    ]);
    expect($rotatedPayload->allowedCreateForms)->toBe([
        'client_id' => CreateClientOptionForm::class,
    ]);
});

it('topologically sorts computedVariables, serializes formula/defaultFrom, and authoritatively overrides tampered formula values server-side', function (): void {
    $user = TestUser::query()->create(['name' => 'Formula User', 'email' => 'formula-tamper@test.local']);
    $props = FormulaInvoiceForm::make()->toInertiaProps(createOptionRequestFor($user));

    // Topologically sorted: subtotal -> tax -> grand_total.
    expect(array_column($props['computedVariables'], 'name'))->toBe(['subtotal', 'tax', 'grand_total']);
    expect($props['computedVariables'][0]['dependencies'])->toBe([
        'fields' => ['items.*.line_total'],
        'variables' => [],
    ]);
    expect($props['computedVariables'][2]['dependencies'])->toBe([
        'fields' => [],
        'variables' => ['subtotal', 'tax'],
    ]);

    $byName = indexCreateOptionNodes($props['schema']);
    expect($byName['line_total']['readonly'])->toBeTrue();
    expect($byName['line_total']['formula']['expression'])->toBe('$.qty * $.unit_price');
    expect($byName['due_date']['defaultFrom']['kind'])->toBe('formula');
    expect($byName['due_date']['defaultFrom']['showResetAction'])->toBeTrue();
    expect($byName['currency']['defaultFrom'])->toBe([
        'kind' => 'field',
        'source' => 'country',
        'map' => ['GB' => 'GBP', 'US' => 'USD'],
        'fallback' => 'EUR',
        'showResetAction' => true,
    ]);

    // Tampered client payload must be authoritatively overwritten on submit.
    $submitReq = Request::create('/_test-formula-invoice', 'POST', [
        'items' => [
            ['qty' => 2, 'unit_price' => 50, 'line_total' => 1],
            ['qty' => 1, 'unit_price' => 100, 'line_total' => 2],
        ],
        'subtotal_display' => 3,
        'total_display' => 3,
        'issue_date' => '1999-01-01',
        'country' => 'GB',
        'currency' => 'USD',
    ]);
    $submitReq->headers->set('X-Form-Context-Token', $props['contextToken']);
    $submitReq->setUserResolver(static fn (): TestUser => $user);

    $result = FormulaInvoiceForm::make()->submit($submitReq);
    expect($result['items'][0]['line_total'])->toBe(100.0);
    expect($result['items'][1]['line_total'])->toBe(100.0);
    expect($result['subtotal_display'])->toBe(200.0);
    expect($result['total_display'])->toBe(220.0);
    expect($result['issue_date'])->toBe(now('UTC')->toDateString());
    // defaultFrom field is NOT overwritten server-side.
    expect($result['currency'])->toBe('USD');

    // Validation runs AFTER formula recomputation (negative qty yields negative line_total violating min:0).
    $invalidProps = FormulaInvoiceForm::make()->toInertiaProps(createOptionRequestFor($user));
    $invalidReq = Request::create('/_test-formula-invoice', 'POST', [
        'items' => [
            ['qty' => -2, 'unit_price' => 50, 'line_total' => 999],
        ],
        'subtotal_display' => 999,
        'total_display' => 999,
    ]);
    $invalidReq->headers->set('X-Form-Context-Token', $invalidProps['contextToken']);
    $invalidReq->setUserResolver(static fn (): TestUser => $user);

    $validation = FormulaInvoiceForm::make()->validateRequest($invalidReq, isSubmit: true);
    expect($validation['valid'])->toBeFalse();
    expect($validation['errors'])->toHaveKeys(['items.0.qty', 'items.0.line_total', 'subtotal_display', 'total_display']);

    try {
        FormulaInvoiceForm::make()->submit($invalidReq);
        $this->fail('Expected ValidationException for tampered negative formula inputs.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('items.0.line_total');
    }
});

it('throws FormulaException circular_variable for cyclic and self-referencing computedVariables', function (): void {
    $user = TestUser::query()->create(['name' => 'Cycle User', 'email' => 'formula-cycle@test.local']);

    try {
        CircularVariablesForm::make()->toInertiaProps(createOptionRequestFor($user));
        $this->fail('Expected circular_variable FormulaException for mutual cycle.');
    } catch (FormulaException $e) {
        expect($e->errorCode)->toBe('circular_variable');
    }

    try {
        SelfReferencingVariableForm::make()->toInertiaProps(createOptionRequestFor($user));
        $this->fail('Expected circular_variable FormulaException for self-reference.');
    } catch (FormulaException $e) {
        expect($e->errorCode)->toBe('circular_variable');
    }
});

it('threads evaluated computed variables into HiddenStateCleaner and RuleCompiler for $var conditions', function (): void {
    $user = TestUser::query()->create(['name' => 'Risk User', 'email' => 'risk-gate@test.local']);

    // Low risk (score=20 => $risk_score=40 < 80): hidden field is stripped and its required rule is skipped.
    $lowToken = RiskGateForm::make()->toInertiaProps(createOptionRequestFor($user))['contextToken'];
    $lowReq = Request::create('/_test-risk-gate', 'POST', [
        'score' => 20,
        'escalation_reason' => 'Should be stripped',
    ]);
    $lowReq->headers->set('X-Form-Context-Token', $lowToken);
    $lowReq->setUserResolver(static fn (): TestUser => $user);

    $lowResult = RiskGateForm::make()->submit($lowReq);
    expect($lowResult)->toBe(['score' => 20]);
    expect($lowResult)->not->toHaveKey('escalation_reason');

    // High risk (score=45 => $risk_score=90 >= 80) missing escalation_reason: fails required validation.
    $highInvalidToken = RiskGateForm::make()->toInertiaProps(createOptionRequestFor($user))['contextToken'];
    $highInvalidReq = Request::create('/_test-risk-gate', 'POST', [
        'score' => 45,
    ]);
    $highInvalidReq->headers->set('X-Form-Context-Token', $highInvalidToken);
    $highInvalidReq->setUserResolver(static fn (): TestUser => $user);

    try {
        RiskGateForm::make()->submit($highInvalidReq);
        $this->fail('Expected ValidationException when $risk_score >= 80 and escalation_reason is missing.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('escalation_reason');
    }

    // High risk (score=45 => $risk_score=90 >= 80) with escalation_reason: kept and passes validation.
    $highValidToken = RiskGateForm::make()->toInertiaProps(createOptionRequestFor($user))['contextToken'];
    $highValidReq = Request::create('/_test-risk-gate', 'POST', [
        'score' => 45,
        'escalation_reason' => 'Dual approval required',
    ]);
    $highValidReq->headers->set('X-Form-Context-Token', $highValidToken);
    $highValidReq->setUserResolver(static fn (): TestUser => $user);

    $highResult = RiskGateForm::make()->submit($highValidReq);
    expect($highResult)->toBe([
        'score' => 45,
        'escalation_reason' => 'Dual approval required',
    ]);

    // Authorization tamper guard: canEdit(false) source field uses originalState before $var evaluation.
    $validator = app(FormValidator::class);
    $authValidation = $validator->validate(
        nodes: [
            NumberInput::make('score')->label('Score')->canEdit(false)->rules(['numeric']),
            TextInput::make('escalation_reason')
                ->label('Escalation Reason')
                ->visibleWhen(Condition::gte('$risk_score', 80))
                ->required(),
        ],
        data: ['score' => 0],
        formId: 'risk-gate-auth-check',
        originalState: ['score' => 45],
        computedVariables: ['risk_score' => 'score * 2'],
    );
    expect($authValidation['valid'])->toBeFalse();
    expect($authValidation['errors'])->toHaveKey('escalation_reason');

    // Container visibility with computed $var conditions.
    $sectionNodes = [
        NumberInput::make('score')->label('Score')->rules(['numeric']),
        Section::make('risk_section')
            ->visibleWhen(Condition::gte('$risk_score', 80))
            ->schema([TextInput::make('section_note')->label('Note')->required()]),
    ];
    $lowSection = $validator->validate(nodes: $sectionNodes, data: ['score' => 20, 'section_note' => 'strip'], formId: 'risk-section-low', computedVariables: ['risk_score' => 'score * 2']);
    expect($lowSection['valid'])->toBeTrue();
    expect($lowSection['data'])->not->toHaveKey('section_note');
    $highSection = $validator->validate(nodes: $sectionNodes, data: ['score' => 45, 'section_note' => 'keep'], formId: 'risk-section-high', computedVariables: ['risk_score' => 'score * 2']);
    expect($highSection['valid'])->toBeTrue();
    expect($highSection['data'])->toHaveKey('section_note', 'keep');
});

it('emits props.sensitive true for sensitive, redacted, and encrypted fields', function (): void {
    $sensitive = TextInput::make('api_key')->label('API Key')->sensitive()->toArray();
    $redacted = TextInput::make('ssn')->label('SSN')->redacted()->toArray();
    $encrypted = TextInput::make('secret_note')->label('Secret Note')->encrypted()->toArray();
    $plain = TextInput::make('title')->label('Title')->toArray();

    expect($sensitive['props']['sensitive'] ?? null)->toBeTrue();
    expect($redacted['props']['sensitive'] ?? null)->toBeTrue();
    expect($encrypted['props']['sensitive'] ?? null)->toBeTrue();
    expect($plain['props'])->not->toHaveKey('sensitive');
});

it('validates prefillField in createOptionForm and rejects relative or forbidden segments', function (): void {
    $valid = Select::make('client_id')
        ->options([1 => 'One'])
        ->createOptionForm(CreateClientOptionForm::class, prefillField: ' meta.name ');
    expect($valid->getCreateOptionForm()['prefillField'])->toBe('meta.name');

    $invalidPrefills = [
        '',
        '   ',
        '$.name',
        '../name',
        '__proto__',
        'constructor',
        'prototype',
        'user.__proto__',
        'bad path',
        "name\n",
    ];

    foreach ($invalidPrefills as $invalidPrefill) {
        expect(static function () use ($invalidPrefill): void {
            Select::make('client_id')
                ->options([1 => 'One'])
                ->createOptionForm(CreateClientOptionForm::class, prefillField: $invalidPrefill);
        })->toThrow(InvalidArgumentException::class);
    }
});

it('re-cleans from raw data, sanitizes newly visible fields, and re-evaluates formulas when variables change', function (): void {
    $validator = app(FormValidator::class);
    $result = $validator->validate(
        nodes: [
            TextInput::make('code')->label('Code')->sanitize('uppercase'),
            TextInput::make('details')
                ->label('Details')
                ->visibleWhen(Condition::equals('$unlocked', true))
                ->sanitize(['trim', 'strip_tags']),
            TextInput::make('badge')
                ->label('Badge')
                ->visibleWhen(Condition::equals('$unlocked', true))
                ->formula('concat("UNLOCKED:", code, ":", details)'),
        ],
        data: [
            'code' => 'vip',
            'details' => '  <b>hello</b>  ',
            'badge' => 'TAMPERED',
        ],
        formId: 'sanitize-var-flip',
        computedVariables: ['unlocked' => 'code == "VIP"'],
    );

    expect($result['valid'])->toBeTrue();
    expect($result['data'])->toBe([
        'code' => 'VIP',
        'details' => 'hello',
        'badge' => 'UNLOCKED:VIP:hello',
    ]);
});

it('evaluates computed $var conditions in AbstractAction::isVisible and TestableForm', function (): void {
    $visibleAction = SubmitAction::make('Escalate')
        ->visibleWhen(Condition::gte('$risk_score', 80));
    $hiddenAction = SubmitAction::make('Archive')
        ->hiddenWhen(Condition::gte('$risk_score', 80));

    expect($visibleAction->isVisible([], [HiddenStateCleaner::CONTEXT_VARIABLES_KEY => ['risk_score' => 90]]))->toBeTrue();
    expect($visibleAction->isVisible([], [HiddenStateCleaner::CONTEXT_VARIABLES_KEY => ['risk_score' => 40]]))->toBeFalse();
    expect($hiddenAction->isVisible([], [HiddenStateCleaner::CONTEXT_VARIABLES_KEY => ['risk_score' => 90]]))->toBeFalse();
    expect($hiddenAction->isVisible([], [HiddenStateCleaner::CONTEXT_VARIABLES_KEY => ['risk_score' => 40]]))->toBeTrue();

    (new TestableForm(RiskGateForm::class))
        ->fill(['score' => 20])
        ->assertFieldHidden('escalation_reason')
        ->fill(['score' => 45])
        ->assertFieldVisible('escalation_reason');

    CarbonImmutable::setTestNow('2026-12-21T23:30:00Z');
    try {
        (new TestableForm(TimezoneComputedVarForm::class))
            ->assertFieldVisible('next_day_notice');
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('rejects forbidden prototype-pollution variable names in FormulaAst and FormConfig', function (): void {
    foreach (FormulaAst::FORBIDDEN_PATH_SEGMENTS as $forbidden) {
        expect(static fn () => FormulaAst::validateVariableName($forbidden))
            ->toThrow(FormulaException::class);
        expect(static fn () => FormulaAst::variable($forbidden))
            ->toThrow(FormulaException::class);
        expect(static fn () => FormConfig::fromDefaults('forbidden-var-form')->computedVariable($forbidden, '1'))
            ->toThrow(InvalidArgumentException::class);
        expect(static fn () => FormConfig::fromDefaults('forbidden-var-form')->computedVariable('$'.$forbidden, '1'))
            ->toThrow(InvalidArgumentException::class);
    }

    expect(static fn () => FormConfig::fromDefaults('newline-var-form')->computedVariable("valid_name\n", '1'))
        ->toThrow(InvalidArgumentException::class);
});
