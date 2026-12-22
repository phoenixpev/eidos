<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Commands\EngineEvalCommand;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Conditions\ConditionEvaluator;
use Eidos\Forms\Conditions\ConditionScope;
use Eidos\Forms\Conditions\RelativeDate;
use Eidos\Forms\Contracts\TenantResolverContract;
use Eidos\Forms\Engine\ConditionCompiler;
use Eidos\Forms\Engine\Dates;
use Eidos\Forms\Engine\DependencyGraphCompiler;
use Eidos\Forms\Engine\EffectiveStateResolver;
use Eidos\Forms\Engine\EvaluationContext;
use Eidos\Forms\Enums\ClearWhenHidden;
use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Events\ContextVariablesResolved;
use Eidos\Forms\Events\ServerConditionEvaluated;
use Eidos\Forms\Exceptions\ConditionCycleException;
use Eidos\Forms\Exceptions\InvalidConditionException;
use Eidos\Forms\Exceptions\InvalidContextVariableException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\Calculated;
use Eidos\Forms\Fields\DatePicker;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Formulas\FormulaEvaluator;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Logic\ContextVariable;
use Eidos\Forms\Logic\ContextVariableResolver;
use Eidos\Forms\Logic\FunctionRegistry;
use Eidos\Forms\Logic\LogicLinter;
use Eidos\Forms\Logic\ServerConditionContext;
use Eidos\Forms\Logic\ServerConditionDefinition;
use Eidos\Forms\Logic\ServerConditionEvaluator;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormLinter;
use Eidos\Forms\Support\NullTenantResolver;
use Eidos\Forms\Testing\Parity\ParityRunner;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Console\Command;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;

final class E10LogicHiddenAttrUser extends Authenticatable
{
    protected $table = 'test_users';

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['password'];

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }
}

final class E10LogicEffectiveValueForm extends AbstractForm
{
    public static ClearWhenHidden $clearPolicy = ClearWhenHidden::Never;

    public function id(): string
    {
        return 'e10-logic-effective-value';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/e10-logic-effective-value', 'POST')
            ->clearWhenHidden(self::$clearPolicy);
    }

    public function schema(): array
    {
        return [
            TextInput::make('country')->label('Country'),
            TextInput::make('state')
                ->label('State')
                ->visibleWhen(Condition::equals('country', 'US'))
                ->clearWhenHidden(self::$clearPolicy),
            TextInput::make('state_note')
                ->label('State Note')
                ->visibleWhen(Condition::equals('state', 'CA')),
            Calculated::make('resolved_state')
                ->label('Resolved State')
                ->formula('coalesce(state, "N/A")'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return FormSubmissionResult::stayAndRehydrate(message: 'Saved.');
    }
}

final class E10LogicVisibilityCycleForm extends AbstractForm
{
    public function id(): string
    {
        return 'e10-logic-visibility-cycle';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/e10-logic-visibility-cycle', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('alpha')->visibleWhen(Condition::equals('beta', 'yes')),
            TextInput::make('beta')->visibleWhen(Condition::equals('alpha', 'yes')),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return null;
    }
}

final class E10LogicCalculatedCycleForm extends AbstractForm
{
    public function id(): string
    {
        return 'e10-logic-calculated-cycle';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/e10-logic-calculated-cycle', 'POST');
    }

    public function schema(): array
    {
        return [
            Calculated::make('calc_x')->formula('calc_y + 1'),
            Calculated::make('calc_y')->formula('calc_x + 1'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return null;
    }
}

final class E10LogicQuantifierLintForm extends AbstractForm
{
    public function id(): string
    {
        return 'e10-logic-quantifier-lint';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/e10-logic-quantifier-lint', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('plain_note')->label('Plain Note'),
            Repeater::make('items')
                ->minItems(0)
                ->schema([
                    TextInput::make('status')->label('Status'),
                ]),
            TextInput::make('signoff')
                ->label('Signoff')
                ->requiredWhen(Condition::all('items', static fn (ConditionScope $s): Condition => $s->where('status', Operator::Equals, 'approved'))),
            TextInput::make('bad_target')
                ->label('Bad Target')
                ->visibleWhen(Condition::any('plain_note', static fn (ConditionScope $s): Condition => $s->where('x', Operator::Filled))),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return null;
    }
}

final class E10LogicQuantifierMinOneForm extends AbstractForm
{
    public function id(): string
    {
        return 'e10-logic-quantifier-min-one';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/e10-logic-quantifier-min-one', 'POST');
    }

    public function schema(): array
    {
        return [
            Repeater::make('items')
                ->minItems(1)
                ->schema([
                    TextInput::make('status')->label('Status'),
                ]),
            TextInput::make('signoff')
                ->label('Signoff')
                ->requiredWhen(Condition::all('items', static fn (ConditionScope $s): Condition => $s->where('status', Operator::Equals, 'approved'))),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return null;
    }
}

final class E10LogicTravelDateForm extends AbstractForm
{
    public function id(): string
    {
        return 'e10-logic-travel-date';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/e10-logic-travel-date', 'POST')
            ->timezone('America/New_York');
    }

    public function schema(): array
    {
        return [
            DatePicker::make('due_date')->label('Due Date'),
            TextInput::make('urgent_note')
                ->label('Urgent Note')
                ->visibleWhen(Condition::where('due_date', Operator::WithinNextDays, 7)),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return null;
    }
}

final class E10LogicContextVarForm extends AbstractForm
{
    public static string $frozenTier = 'pro';

    public static string $requestNonce = 'nonce-1';

    public static int $frozenCalls = 0;

    public static int $perRequestCalls = 0;

    public function id(): string
    {
        return 'e10-logic-context-var';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/e10-logic-context-var', 'POST')
            ->timezone('Europe/London')
            ->contextVariables([
                'tier' => ContextVariable::make(static function (): string {
                    self::$frozenCalls++;

                    return self::$frozenTier;
                }),
                'nonce' => ContextVariable::make(static function (): string {
                    self::$perRequestCalls++;

                    return self::$requestNonce;
                })->perRequest(),
            ])
            ->exposeUser([
                'role',
                'dept' => static fn (TestUser $user): string => $user->role === 'admin' ? 'platform' : 'customer',
            ])
            ->serverCondition(
                key: 'tier_active',
                handler: static fn (ServerConditionContext $ctx): bool => ($ctx->variables()['context']['tier'] ?? null) === 'pro',
                dependsOn: ['$context.tier'],
                cacheFor: 0,
            );
    }

    public function schema(): array
    {
        return [
            TextInput::make('company')->label('Company')->required(),
            TextInput::make('pro_code')
                ->label('Pro Code')
                ->visibleWhen(Condition::equals('$context.tier', 'pro')),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return FormSubmissionResult::stayAndRehydrate(message: 'OK');
    }
}

final class E10LogicSensitiveVarForm extends AbstractForm
{
    public function id(): string
    {
        return 'e10-logic-sensitive-var';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/e10-logic-sensitive-var', 'POST')
            ->contextVariables([
                'api_secret_token' => ContextVariable::make('static-value'),
            ])
            ->exposeUser(['password']);
    }

    public function schema(): array
    {
        return [
            TextInput::make('name')->label('Name'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return null;
    }
}

final class E10LogicServerConditionForm extends AbstractForm
{
    public static bool $vipFlag = true;

    public static bool $adminFlag = true;

    public static int $vipCalls = 0;

    /** @var array<string, mixed>|null */
    public static ?array $lastVipDeclaredValues = null;

    /** @var array<string, mixed>|null */
    public static ?array $lastVipVariables = null;

    public static function reset(): void
    {
        self::$vipFlag = true;
        self::$adminFlag = true;
        self::$vipCalls = 0;
        self::$lastVipDeclaredValues = null;
        self::$lastVipVariables = null;
    }

    public function id(): string
    {
        return 'e10-logic-server-cond';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/e10-logic-server-cond', 'POST')
            ->contextVariables([
                'account_tier' => ContextVariable::make('standard'),
            ])
            ->exposeUser(['role']);
    }

    public function schema(): array
    {
        return [
            TextInput::make('plan')->label('Plan')->required(),
            TextInput::make('code')->label('Code'),
            TextInput::make('vip_note')
                ->label('VIP Note')
                ->visibleWhenServer(
                    key: 'vip_check',
                    handler: static function (ServerConditionContext $ctx): bool {
                        self::$vipCalls++;
                        self::$lastVipDeclaredValues = $ctx->declaredValues();
                        self::$lastVipVariables = $ctx->variables();

                        return self::$vipFlag;
                    },
                    dependsOn: ['plan'],
                    debounceMs: 200,
                    cacheFor: 60,
                ),
            TextInput::make('secret_note')
                ->label('Secret Note')
                ->canSee(static function (array $ctx): bool {
                    $user = $ctx['user'] ?? null;

                    return $user instanceof TestUser && $user->isAdmin();
                })
                ->visibleWhenServer(
                    key: 'admin_gate',
                    handler: static fn (): bool => self::$adminFlag,
                    dependsOn: ['code'],
                    cacheFor: 60,
                ),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return FormSubmissionResult::stayAndRehydrate(message: 'Submitted.');
    }
}

final class E10LogicGuestServerConditionForm extends AbstractForm
{
    public function id(): string
    {
        return 'e10-logic-guest-server-cond';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/e10-logic-guest-server-cond', 'POST')
            ->guestResume(true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('email')->label('Email'),
            TextInput::make('member_note')
                ->label('Member Note')
                ->visibleWhenServer(
                    key: 'member_check',
                    handler: static fn (): bool => true,
                    dependsOn: ['email'],
                ),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return null;
    }
}

final class E10LogicServerChainForm extends AbstractForm
{
    public function id(): string
    {
        return 'e10-logic-server-chain';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/e10-logic-server-chain', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('email')->label('Email'),
            TextInput::make('field_a')
                ->label('Field A')
                ->visibleWhenServer(
                    key: 'sc_a',
                    handler: static fn (): bool => true,
                    dependsOn: ['email'],
                ),
            TextInput::make('field_b')
                ->label('Field B')
                ->visibleWhenServer(
                    key: 'sc_b',
                    handler: static fn (): bool => true,
                    dependsOn: ['field_a'],
                ),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return null;
    }
}

final class E10LogicHeaderTenantResolver implements TenantResolverContract
{
    public function resolve(?Request $request = null): int|string|null
    {
        if ($request === null) {
            return null;
        }

        $header = $request->header('X-Tenant-ID');

        return is_string($header) && $header !== '' ? $header : null;
    }
}

final class E10LogicTenantIsolationForm extends AbstractForm
{
    /** @var list<array{tenantId: string|int|null, tier: mixed, nonce: mixed}> */
    public static array $evaluations = [];

    public static function reset(): void
    {
        self::$evaluations = [];
    }

    public function id(): string
    {
        return 'e10-logic-tenant-isolation';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/e10-logic-tenant-isolation', 'POST')
            ->contextVariables([
                'tenant_tier' => ContextVariable::make(static fn (?Request $r): ?string => $r?->header('X-Tenant-Tier')),
                'tenant_nonce' => ContextVariable::make(static fn (?Request $r): ?string => $r?->header('X-Nonce'))->perRequest(),
            ])
            ->serverCondition(
                key: 'tenant_check',
                handler: static function (ServerConditionContext $ctx): bool {
                    $vars = $ctx->variables();
                    self::$evaluations[] = [
                        'tenantId' => $ctx->tenantId(),
                        'tier' => $vars['context']['tenant_tier'] ?? null,
                        'nonce' => $vars['context']['tenant_nonce'] ?? null,
                    ];

                    return ($vars['context']['tenant_tier'] ?? null) === 'enterprise';
                },
                dependsOn: ['$context.tenant_tier', '$context.tenant_nonce'],
                cacheFor: 60,
            );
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
function e10LogicRequest(
    ?TestUser $user = null,
    string $method = 'GET',
    string $uri = '/e10-logic',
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

    $session = new Store('test', new ArraySessionHandler(120), 'sess_e10_'.($user !== null ? (string) $user->id : 'guest'));
    $session->start();
    $request->setLaravelSession($session);

    if ($user !== null) {
        $request->setUserResolver(static fn (): TestUser => $user);
    }

    return $request;
}

/**
 * @param  class-string<AbstractForm>  $formClass
 */
function e10LogicSchemaLoadToken(string $formClass, string $formId, TestUser $user, int|string|null $tenantId = null): string
{
    $now = Carbon::now()->getTimestamp();

    return ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: 'schema_load',
        formClass: $formClass,
        formId: $formId,
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: $tenantId,
        ownerKey: 'user:'.$user->id,
        idempotencyKey: 'idem-schema-'.$formId.'-'.$user->id,
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: $now,
        expiresAt: $now + 3600,
    ));
}

beforeEach(function (): void {
    Cache::flush();
    Carbon::setTestNow(CarbonImmutable::parse('2026-06-15T12:00:00.000Z'));
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-15T12:00:00.000Z'));

    config()->set('form-builder.tenancy.resolver', NullTenantResolver::class);
    config()->set('form-builder.tenancy.strict', false);
    config()->set('form-builder.logic.server_conditions.dispatch_events', false);
    config()->set('form-builder.logic.server_conditions.max_keys_per_request', 50);

    E10LogicEffectiveValueForm::$clearPolicy = ClearWhenHidden::Never;
    E10LogicContextVarForm::$frozenTier = 'pro';
    E10LogicContextVarForm::$requestNonce = 'nonce-1';
    E10LogicContextVarForm::$frozenCalls = 0;
    E10LogicContextVarForm::$perRequestCalls = 0;
    E10LogicServerConditionForm::reset();
    E10LogicTenantIsolationForm::reset();

    FormBuilder::resolveTenantUsing(null);
    FormBuilder::register(E10LogicEffectiveValueForm::class);
    FormBuilder::register(E10LogicVisibilityCycleForm::class);
    FormBuilder::register(E10LogicCalculatedCycleForm::class);
    FormBuilder::register(E10LogicQuantifierLintForm::class);
    FormBuilder::register(E10LogicQuantifierMinOneForm::class);
    FormBuilder::register(E10LogicTravelDateForm::class);
    FormBuilder::register(E10LogicContextVarForm::class);
    FormBuilder::register(E10LogicSensitiveVarForm::class);
    FormBuilder::register(E10LogicServerConditionForm::class);
    FormBuilder::register(E10LogicGuestServerConditionForm::class);
    FormBuilder::register(E10LogicServerChainForm::class);
    FormBuilder::register(E10LogicTenantIsolationForm::class);
});

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    FormBuilder::resolveTenantUsing(null);
    config()->set('form-builder.tenancy.resolver', NullTenantResolver::class);
    config()->set('form-builder.tenancy.strict', false);
    config()->set('form-builder.logic.server_conditions.dispatch_events', false);
    FunctionRegistry::resetCustom();
    Cache::flush();
});

it('evaluates hidden fields as null regardless of clearWhenHidden policy and masks hidden wildcard rows', function (ClearWhenHidden $policy): void {
    E10LogicEffectiveValueForm::$clearPolicy = $policy;

    $rawState = [
        'country' => 'GB',
        'state' => 'CA',
        'items' => [
            ['amount' => 10],
            ['amount' => 25],
        ],
    ];

    $resolver = new EffectiveStateResolver;
    $resolved = $resolver->resolve(
        visibilityRules: [
            'country' => true,
            'state' => Condition::equals('country', 'US'),
            'state_note' => Condition::equals('state', 'CA'),
            'items.1' => false,
        ],
        baseContext: new EvaluationContext(state: $rawState),
        parentMap: ['state_note' => 'state'],
    );

    expect($resolved['visible']['state'])->toBeFalse();
    expect($resolved['visible']['state_note'])->toBeFalse();
    expect($resolved['hiddenPaths'])->toContain('state', 'items.1');

    $conditionEvaluator = new ConditionEvaluator;
    expect($conditionEvaluator->evaluateV2(Condition::equals('state', 'CA'), $resolved['context']))->toBeFalse();
    expect($conditionEvaluator->evaluateV2(Condition::empty('state'), $resolved['context']))->toBeTrue();

    $formulaEvaluator = new FormulaEvaluator;
    expect($formulaEvaluator->evaluateV2('coalesce(state, "N/A")', $resolved['context']))->toBe('N/A');
    expect($formulaEvaluator->evaluateV2('sum(items.*.amount)', $resolved['context']))->toBe(10.0);

    // Ensure the underlying form schema preserves the configured clearWhenHidden policy without altering effective-null evaluation.
    $form = new E10LogicEffectiveValueForm;
    $serialized = (new SchemaSerializer)->serialize($form, e10LogicRequest());
    expect($serialized['ui']['clearWhenHidden'])->toBe($policy->value);
})->with([
    'never' => [ClearWhenHidden::Never],
    'on_submit' => [ClearWhenHidden::OnSubmit],
    'on_hidden' => [ClearWhenHidden::OnHidden],
    'on_hidden_container' => [ClearWhenHidden::OnHiddenContainer],
]);

it('detects compile-time dependency cycles in DependencyGraphCompiler and ignores meta variables', function (): void {
    $compiler = new DependencyGraphCompiler;

    $validOrder = $compiler->compile([
        'total' => ['subtotal', '$context.tax_rate', '$user.role', '$index'],
        'subtotal' => ['qty', 'price'],
    ]);

    expect(array_search('qty', $validOrder, true))->toBeLessThan(array_search('subtotal', $validOrder, true));
    expect(array_search('subtotal', $validOrder, true))->toBeLessThan(array_search('total', $validOrder, true));

    expect(static fn () => $compiler->compile(['self' => ['self']]))
        ->toThrow(ConditionCycleException::class);

    try {
        $compiler->compile([
            'a' => ['b'],
            'b' => ['c'],
            'c' => ['a'],
        ]);
        $this->fail('Expected ConditionCycleException to be thrown for 3-node cycle.');
    } catch (ConditionCycleException $e) {
        expect($e->errorCode)->toBe(ConditionCycleException::ERROR_CODE);
        expect($e->statusCode)->toBe(422);
        expect($e->cycle)->toBe(['a', 'b', 'c', 'a']);
    }
});

it('throws ConditionCycleException on visibility and calculated cycles during schema serialization and flags E_CONDITION_CYCLE in FormLinter', function (): void {
    $serializer = new SchemaSerializer;
    $linter = new FormLinter;

    expect(static fn () => $serializer->serialize(new E10LogicVisibilityCycleForm, e10LogicRequest()))
        ->toThrow(ConditionCycleException::class);

    expect(static fn () => $serializer->serialize(new E10LogicCalculatedCycleForm, e10LogicRequest()))
        ->toThrow(ConditionCycleException::class);

    $visLint = $linter->lint(new E10LogicVisibilityCycleForm, 'e10-logic-visibility-cycle');
    expect($visLint['ok'])->toBeFalse();
    expect(array_column($visLint['diagnostics'], 'rule'))->toContain('E_CONDITION_CYCLE');

    $calcLint = $linter->lint(new E10LogicCalculatedCycleForm, 'e10-logic-calculated-cycle');
    expect($calcLint['ok'])->toBeFalse();
    expect(array_column($calcLint['diagnostics'], 'rule'))->toContain('E_CONDITION_CYCLE');
});

it('evaluates repeater quantifiers any, all (vacuous true), none, count, countField, and shorthand syntax', function (): void {
    $evaluator = new ConditionEvaluator;

    $populated = new EvaluationContext(state: [
        'expected_active' => 2,
        'items' => [
            ['qty' => 1, 'status' => 'active', 'approved' => true, 'flagged' => false],
            ['qty' => 8, 'status' => 'active', 'approved' => true, 'flagged' => false],
            ['qty' => 3, 'status' => 'draft', 'approved' => false, 'flagged' => false],
        ],
    ]);

    $empty = new EvaluationContext(state: [
        'expected_active' => 0,
        'items' => [],
    ]);

    $anyHighQty = Condition::any('items', static fn (ConditionScope $s): Condition => $s->where('qty', Operator::Gt, 5));
    $anyShorthand = Condition::any('items.*.qty', Operator::Gt, 5);
    $allApproved = Condition::all('items', static fn (ConditionScope $s): Condition => $s->where('approved', Operator::IsTrue));
    $noneFlagged = Condition::none('items', static fn (ConditionScope $s): Condition => $s->where('flagged', Operator::IsTrue));
    $countActive = Condition::count('items', Operator::Equals, 2, static fn (ConditionScope $s): Condition => $s->where('status', Operator::Equals, 'active'));
    $countBetween = Condition::count('items', Operator::Between, [1, 3]);
    $countField = Condition::countField('items', Operator::Equals, 'expected_active', static fn (ConditionScope $s): Condition => $s->where('status', Operator::Equals, 'active'));

    expect($evaluator->evaluateV2($anyHighQty, $populated))->toBeTrue();
    expect($evaluator->evaluateV2($anyShorthand, $populated))->toBeTrue();
    expect($evaluator->evaluateV2($anyHighQty, $empty))->toBeFalse();

    // Vacuous truth on empty repeater (Approved Default #5).
    expect($evaluator->evaluateV2($allApproved, $empty))->toBeTrue();
    expect($evaluator->evaluateV2($allApproved, $populated))->toBeFalse();

    expect($evaluator->evaluateV2($noneFlagged, $populated))->toBeTrue();
    expect($evaluator->evaluateV2($noneFlagged, $empty))->toBeTrue();

    expect($evaluator->evaluateV2($countActive, $populated))->toBeTrue();
    expect($evaluator->evaluateV2($countBetween, $populated))->toBeTrue();
    expect($evaluator->evaluateV2($countBetween, $empty))->toBeFalse();
    expect($evaluator->evaluateV2($countField, $populated))->toBeTrue();
    expect($evaluator->evaluateV2($countField, $empty))->toBeTrue();
});

it('rejects nested wildcard shorthand with InvalidConditionException while supporting explicit nested quantifiers', function (): void {
    expect(static fn () => Condition::any('orders.*.items.*.qty', Operator::Gt, 0))
        ->toThrow(InvalidConditionException::class, 'Nested wildcards');

    $nested = Condition::any(
        'orders',
        static fn (ConditionScope $order): Condition => Condition::any(
            $order->path('items'),
            static fn (ConditionScope $item): Condition => $item->where('qty', Operator::Gt, 10),
        ),
    );

    $ctx = new EvaluationContext(state: [
        'orders' => [
            ['items' => [['qty' => 2], ['qty' => 5]]],
            ['items' => [['qty' => 15]]],
        ],
    ]);

    expect((new ConditionEvaluator)->evaluateV2($nested, $ctx))->toBeTrue();
});

it('reports W_VACUOUS_ALL and E_NOT_REPEATER diagnostics via LogicLinter, FormLinter, and ConditionCompiler', function (): void {
    $linter = new FormLinter;

    $lint = $linter->lint(new E10LogicQuantifierLintForm, 'e10-logic-quantifier-lint');
    $rules = array_column($lint['diagnostics'], 'rule');

    expect($rules)->toContain('W_VACUOUS_ALL', 'E_NOT_REPEATER');
    expect($lint['ok'])->toBeFalse();

    $vacuous = array_values(array_filter(
        $lint['diagnostics'],
        static fn (array $d): bool => $d['rule'] === 'W_VACUOUS_ALL',
    ));
    expect($vacuous[0]['severity'])->toBe('warning');

    // minItems(1) eliminates W_VACUOUS_ALL.
    $minOneLint = $linter->lint(new E10LogicQuantifierMinOneForm, 'e10-logic-quantifier-min-one');
    expect(array_column($minOneLint['diagnostics'], 'rule'))->not->toContain('W_VACUOUS_ALL');

    // LogicLinter directly flags minItems === null as W_VACUOUS_ALL.
    $nullMinDiagnostics = (new LogicLinter)->lint(
        repeaters: ['rows' => ['minItems' => null]],
        requiredConditions: [
            'gate' => Condition::all('rows', static fn (ConditionScope $s): Condition => $s->where('ok', Operator::IsTrue)),
        ],
    );
    expect(array_column($nullMinDiagnostics, 'rule'))->toContain('W_VACUOUS_ALL');

    // ConditionCompiler rejects non-repeater quantifier targets with E_NOT_REPEATER.
    try {
        (new ConditionCompiler)->compile(
            Condition::any('plain_note', static fn (ConditionScope $s): Condition => $s->where('x', Operator::Filled)),
            repeaterPaths: ['items' => true],
        );
        $this->fail('Expected InvalidConditionException with E_NOT_REPEATER.');
    } catch (InvalidConditionException $e) {
        expect($e->errorCode)->toBe('E_NOT_REPEATER');
    }
});

it('evaluates date operators, RelativeDate operands, and between bounds accurately', function (): void {
    $evaluator = new ConditionEvaluator;
    $ctx = new EvaluationContext(
        state: [
            'event_date' => '2026-06-15',
            'past_date' => '2026-06-10',
            'future_date' => '2026-06-20',
            'far_future' => '2026-07-10',
            'score' => 15,
        ],
        timezone: 'UTC',
        now: CarbonImmutable::parse('2026-06-15T12:00:00.000Z'),
    );

    expect(RelativeDate::today(-5)->toArray())->toBe(['relative' => 'today', 'offsetDays' => -5]);
    expect(RelativeDate::now(30)->toArray())->toBe(['relative' => 'now', 'offsetMinutes' => 30]);

    expect($evaluator->evaluateV2(Condition::where('past_date', Operator::Before, RelativeDate::today(0)), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::where('future_date', Operator::After, RelativeDate::today(0)), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::where('event_date', Operator::OnOrBefore, RelativeDate::today(0)), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::where('event_date', Operator::OnOrAfter, RelativeDate::today(0)), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::where('past_date', Operator::Before, '2026-06-10'), $ctx))->toBeFalse();
    expect($evaluator->evaluateV2(Condition::where('past_date', Operator::WithinLastDays, 5), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::where('past_date', Operator::WithinLastDays, 4), $ctx))->toBeFalse();
    expect($evaluator->evaluateV2(Condition::where('future_date', Operator::WithinNextDays, 5), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::where('far_future', Operator::WithinNextDays, 7), $ctx))->toBeFalse();

    // Numeric & date between, open-ended bounds, and inverted bounds.
    expect($evaluator->evaluateV2(Condition::where('score', Operator::Between, [10, 20]), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::where('score', Operator::Between, [15, null]), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::where('score', Operator::Between, [null, 15]), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::where('score', Operator::Between, [20, 10]), $ctx))->toBeFalse();
    expect($evaluator->evaluateV2(Condition::where('event_date', Operator::Between, [RelativeDate::today(-2), RelativeDate::today(2)]), $ctx))->toBeTrue();
});

it('evaluates length operators, whereField comparisons, and ci matching consistently', function (): void {
    $evaluator = new ConditionEvaluator;
    $ctx = new EvaluationContext(state: [
        'emoji_code' => 'A😀B',
        'tags' => ['alpha', 'beta'],
        'email' => 'Ada@Example.COM',
        'confirm_email' => 'ada@example.com',
        'start_date' => '2026-06-01',
        'end_date' => '2026-06-10',
    ]);

    // Values::length uses UTF-8 code points (mb_strlen): 'A😀B' => 3.
    expect($evaluator->evaluateV2(Condition::where('emoji_code', Operator::LengthEq, 3), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::where('emoji_code', Operator::LengthGt, 2), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::where('emoji_code', Operator::LengthGte, 3), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::where('emoji_code', Operator::LengthLt, 4), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::where('emoji_code', Operator::LengthLte, 3), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::where('tags', Operator::LengthEq, 2), $ctx))->toBeTrue();

    expect($evaluator->evaluateV2(Condition::whereField('end_date', Operator::After, 'start_date'), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::whereField('confirm_email', Operator::Equals, 'email', ci: true), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::whereField('confirm_email', Operator::Equals, 'email', ci: false), $ctx))->toBeFalse();

    expect($evaluator->evaluateV2(Condition::contains('email', 'example', ci: true), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::startsWith('email', 'ada@', ci: true), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::endsWith('email', '.com', ci: true), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::in('email', ['ada@example.com'], ci: true), $ctx))->toBeTrue();
    expect($evaluator->evaluateV2(Condition::notEquals('email', 'ADA@EXAMPLE.COM', ci: true), $ctx))->toBeFalse();
});

it('keeps travelTo independent of host timezone and uses UTC +86400s for addDays on datetimes across DST', function (): void {
    $previousTz = date_default_timezone_get();
    date_default_timezone_set('Pacific/Auckland');

    try {
        // 2026-06-15T01:00:00Z is 2026-06-14 21:00 in America/New_York (EDT) and 2026-06-15 13:00 in Pacific/Auckland.
        $form = FormBuilder::test(E10LogicTravelDateForm::class)
            ->travelTo('2026-06-15T01:00:00.000Z', 'America/New_York')
            ->fill(['due_date' => '2026-06-21'])
            ->assertFieldVisible('urgent_note');

        $form->fill(['due_date' => '2026-06-22'])
            ->assertFieldHidden('urgent_note');

        // DST spring-forward in America/New_York (2026-03-08 02:00 jumps to 03:00).
        // Datetime addDays adds exact UTC +86,400 s (NOT 23h).
        expect(Dates::addDays('2026-03-08T01:30:00-05:00', 1, 'America/New_York'))
            ->toBe('2026-03-09T06:30:00.000Z');

        // Plain calendar date addDays uses calendar arithmetic.
        expect(Dates::addDays('2026-03-08', 1, 'America/New_York'))
            ->toBe('2026-03-09');
    } finally {
        date_default_timezone_set($previousTz);
    }
});

it('freezes $context and $user claims in contextToken with varsHash, resists tampering, and re-resolves perRequest variables', function (): void {
    Event::fake([ContextVariablesResolved::class]);

    /** @var TestUser $user */
    $user = TestUser::query()->create([
        'name' => 'Ada',
        'email' => 'ada-ctx@example.com',
        'role' => 'admin',
    ]);

    $form = new E10LogicContextVarForm;
    $schemaRequest = e10LogicRequest(user: $user, method: 'GET', uri: '/e10-logic-context-var');
    $schema = (new SchemaSerializer)->serialize($form, $schemaRequest);

    /** @var string $token */
    $token = $schema['contextToken'];
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);

    expect($decoded['tz'])->toBe('Europe/London');
    expect($decoded['vars'])->toBe([
        'context' => ['tier' => 'pro', 'nonce' => 'nonce-1'],
        'user' => ['authenticated' => true, 'role' => 'admin', 'dept' => 'platform'],
    ]);
    $expectedHash = hash('sha256', json_encode($decoded['vars'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    expect($decoded['varsHash'])->toBe($expectedHash);

    // ContextVariablesResolved emits keys only — zero variable values.
    Event::assertDispatched(ContextVariablesResolved::class, static function (ContextVariablesResolved $event): bool {
        $arr = $event->toArray();
        $json = json_encode($arr, JSON_THROW_ON_ERROR);

        return $event->contextKeys === ['tier', 'nonce']
            && $event->userKeys === ['authenticated', 'role', 'dept']
            && $event->perRequest === false
            && ! str_contains($json, 'pro')
            && ! str_contains($json, 'nonce-1')
            && ! str_contains($json, 'platform');
    });

    // Mutate both backing values after token issuance.
    E10LogicContextVarForm::$frozenTier = 'free';
    E10LogicContextVarForm::$requestNonce = 'nonce-2';
    $frozenCallsBefore = E10LogicContextVarForm::$frozenCalls;

    $evalResponse = $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e10-logic-context-var/conditions/evaluate', [
            'keys' => ['tier_active'],
            'values' => [
                '$context' => ['tier' => 'spoofed'],
                '$user' => ['role' => 'spoofed'],
            ],
        ]);

    $evalResponse->assertOk();
    expect($evalResponse->json('flags.tier_active'))->toBeTrue();
    expect($evalResponse->json('meta.variables.context'))->toBe(['nonce' => 'nonce-2']);
    expect(E10LogicContextVarForm::$frozenCalls)->toBe($frozenCallsBefore);

    // Invalid validate payload returns 422 JSON including fresh meta.variables.context.
    $validateResponse = $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e10-logic-context-var/validate', [
            '$context' => ['tier' => 'spoofed'],
            '$user' => ['role' => 'spoofed'],
        ]);

    $validateResponse->assertStatus(422);
    expect($validateResponse->json('meta.variables.context'))->toBe(['nonce' => 'nonce-2']);
    expect(E10LogicContextVarForm::$frozenCalls)->toBe($frozenCallsBefore);

    // Tampered token ciphertext is rejected with 403.
    $tampered = substr($token, 0, -4).'AAAA';
    $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $tampered])
        ->postJson('/_form-builder/e10-logic-context-var/validate', ['company' => 'Acme'])
        ->assertForbidden();
});

it('enforces E_SENSITIVE_SOURCE on $hidden attributes and warns W_SENSITIVE_VARIABLE in linter', function (): void {
    /** @var E10LogicHiddenAttrUser $hiddenUser */
    $hiddenUser = E10LogicHiddenAttrUser::query()->create([
        'name' => 'Grace',
        'email' => 'grace-hidden@example.com',
        'role' => 'user',
        'password' => 'super-secret-value',
    ]);

    try {
        (new ContextVariableResolver)->resolveAll(
            formKey: 'e10-logic-sensitive-var',
            contextDefinitions: [],
            userExposure: ['password'],
            user: $hiddenUser,
        );
        $this->fail('Expected InvalidContextVariableException with E_SENSITIVE_SOURCE.');
    } catch (InvalidContextVariableException $e) {
        expect($e->errorCode)->toBe('E_SENSITIVE_SOURCE');
    }

    // Invalid key and associative map values are rejected cleanly.
    expect(static fn () => (new ContextVariableResolver)->resolveAll('f', ['BadKey' => 'x'], []))
        ->toThrow(InvalidContextVariableException::class);
    expect(static fn () => (new ContextVariableResolver)->resolveAll('f', ['nested' => ['a' => 1]], []))
        ->toThrow(InvalidContextVariableException::class);

    // FormLinter flags E_SENSITIVE_SOURCE and W_SENSITIVE_VARIABLE.
    $prevUserModel = config('auth.providers.users.model');
    config()->set('auth.providers.users.model', E10LogicHiddenAttrUser::class);
    try {
        $lint = (new FormLinter)->lint(new E10LogicSensitiveVarForm, 'e10-logic-sensitive-var');
        $rules = array_column($lint['diagnostics'], 'rule');

        expect($rules)->toContain('E_SENSITIVE_SOURCE', 'W_SENSITIVE_VARIABLE');
        expect($lint['ok'])->toBeFalse();
    } finally {
        config()->set('auth.providers.users.model', $prevUserModel);
    }
});

it('returns indistinguishable 403 for unknown vs canSee-forbidden keys, ignores undeclared values, and enforces max_keys_per_request', function (): void {
    /** @var TestUser $viewer */
    $viewer = TestUser::query()->create([
        'name' => 'Viewer',
        'email' => 'viewer-sc@example.com',
        'role' => 'user',
    ]);

    $form = new E10LogicServerConditionForm;
    $schema = (new SchemaSerializer)->serialize($form, e10LogicRequest(user: $viewer));
    /** @var string $token */
    $token = $schema['contextToken'];

    $unknownRes = $this->actingAs($viewer)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e10-logic-server-cond/conditions/evaluate', [
            'keys' => ['nonexistent_condition'],
        ]);

    $forbiddenRes = $this->actingAs($viewer)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e10-logic-server-cond/conditions/evaluate', [
            'keys' => ['admin_gate'],
        ]);

    $unknownRes->assertForbidden();
    $forbiddenRes->assertForbidden();
    expect($forbiddenRes->getContent())->toBe($unknownRes->getContent());

    // Undeclared client values & spoofed context/user keys are ignored by ServerConditionContext.
    $evalRes = $this->actingAs($viewer)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e10-logic-server-cond/conditions/evaluate', [
            'keys' => ['vip_check'],
            'values' => [
                'plan' => 'enterprise',
                'undeclared_secret' => 'injected',
                '$context' => ['account_tier' => 'spoofed'],
                '$user' => ['role' => 'admin'],
            ],
        ]);

    $evalRes->assertOk();
    expect($evalRes->json('flags.vip_check'))->toBeTrue();
    expect(E10LogicServerConditionForm::$lastVipDeclaredValues)->toBe(['plan' => 'enterprise']);
    $capturedVars = E10LogicServerConditionForm::$lastVipVariables;
    expect($capturedVars)->not->toBeNull();
    assert(is_array($capturedVars));
    expect($capturedVars['context']['account_tier'] ?? null)->toBe('standard');
    expect($capturedVars['user']['role'] ?? null)->toBe('user');

    // max_keys_per_request: 50 passes, 51 returns 422.
    $fifty = $this->actingAs($viewer)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e10-logic-server-cond/conditions/evaluate', [
            'keys' => array_fill(0, 50, 'vip_check'),
        ]);
    $fifty->assertOk();

    $fiftyOne = $this->actingAs($viewer)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e10-logic-server-cond/conditions/evaluate', [
            'keys' => array_fill(0, 51, 'vip_check'),
        ]);
    $fiftyOne->assertStatus(422);
    expect($fiftyOne->json('details.max_keys_per_request'))->toBe(50);
    expect($fiftyOne->json('details.requested'))->toBe(51);
});

it('bypasses server condition cache on submit and returns meta.serverConditions in JSON response', function (): void {
    /** @var TestUser $user */
    $user = TestUser::query()->create([
        'name' => 'Submitter',
        'email' => 'submitter-sc@example.com',
        'role' => 'user',
    ]);

    $form = new E10LogicServerConditionForm;
    $schema = (new SchemaSerializer)->serialize($form, e10LogicRequest(user: $user));
    /** @var string $token */
    $token = $schema['contextToken'];

    $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e10-logic-server-cond/conditions/evaluate', [
            'keys' => ['vip_check'],
            'values' => ['plan' => 'pro'],
        ])
        ->assertOk()
        ->assertJsonPath('flags.vip_check', true);

    expect(E10LogicServerConditionForm::$vipCalls)->toBe(1);

    // Flip backing state; conditions/evaluate still hits cache.
    E10LogicServerConditionForm::$vipFlag = false;
    $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e10-logic-server-cond/conditions/evaluate', [
            'keys' => ['vip_check'],
            'values' => ['plan' => 'pro'],
        ])
        ->assertOk()
        ->assertJsonPath('flags.vip_check', true);

    expect(E10LogicServerConditionForm::$vipCalls)->toBe(1);

    // Submit bypasses cache and emits fresh meta.serverConditions.
    $submitRequest = e10LogicRequest(
        user: $user,
        method: 'POST',
        uri: '/e10-logic-server-cond',
        payload: ['plan' => 'pro'],
        headers: ['X-Form-Context-Token' => $token],
        json: true,
    );
    $response = $form->submit($submitRequest);

    expect($response)->toBeInstanceOf(JsonResponse::class);
    /** @var JsonResponse $response */
    $body = $response->getData(true);
    expect($body['meta']['serverConditions']['vip_check'])->toBeFalse();
    expect(E10LogicServerConditionForm::$vipCalls)->toBe(2);
});

it('dispatches ServerConditionEvaluated only when opted in and emits zero field values', function (): void {
    Event::fake([ServerConditionEvaluated::class]);

    $def = new ServerConditionDefinition(
        key: 'opt_in_check',
        handler: static fn (): bool => true,
        dependsOn: ['ssn'],
        cacheFor: 0,
    );

    // Default (dispatch_events: false) emits zero events.
    $silent = new ServerConditionEvaluator(events: app('events'), dispatchEvents: false);
    expect($silent->evaluate('my-form', $def, ['ssn' => '123-45-6789']))->toBeTrue();
    Event::assertNotDispatched(ServerConditionEvaluated::class);

    // Opt-in (dispatch_events: true) emits event with zero field values.
    $loud = new ServerConditionEvaluator(events: app('events'), dispatchEvents: true);
    expect($loud->evaluate('my-form', $def, ['ssn' => '123-45-6789']))->toBeTrue();

    Event::assertDispatched(ServerConditionEvaluated::class, static function (ServerConditionEvaluated $event): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return $event->formKey === 'my-form'
            && $event->key === 'opt_in_check'
            && $event->result === true
            && ! str_contains($json, '123-45-6789')
            && ! str_contains($json, 'ssn');
    });
});

it('emits W_SERVER_CONDITION_GUEST warning (not hard forbid) on guest-reachable forms and E_SERVER_CHAIN on chained dependencies', function (): void {
    $linter = new FormLinter;

    $guestLint = $linter->lint(new E10LogicGuestServerConditionForm, 'e10-logic-guest-server-cond');
    $guestRules = array_column($guestLint['diagnostics'], 'rule');
    expect($guestRules)->toContain('W_SERVER_CONDITION_GUEST');
    expect($guestLint['ok'])->toBeTrue();

    $warnings = array_values(array_filter(
        $guestLint['diagnostics'],
        static fn (array $d): bool => $d['rule'] === 'W_SERVER_CONDITION_GUEST',
    ));
    expect($warnings[0]['severity'])->toBe('warning');

    $chainLint = $linter->lint(new E10LogicServerChainForm, 'e10-logic-server-chain');
    expect(array_column($chainLint['diagnostics'], 'rule'))->toContain('E_SERVER_CHAIN');
    expect($chainLint['ok'])->toBeFalse();
});

it('emits UTC ISO-ms X-Form-Server-Time header on schema, validate, and conditions/evaluate endpoints', function (): void {
    /** @var TestUser $user */
    $user = TestUser::query()->create([
        'name' => 'Timer',
        'email' => 'timer-e10@example.com',
        'role' => 'user',
    ]);

    $pattern = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/';

    $schemaToken = e10LogicSchemaLoadToken(E10LogicServerConditionForm::class, 'e10-logic-server-cond', $user);
    $schemaRes = $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $schemaToken])
        ->getJson('/_form-builder/e10-logic-server-cond/schema');
    $schemaRes->assertOk();
    expect((string) $schemaRes->headers->get('X-Form-Server-Time'))->toMatch($pattern);

    /** @var string $formToken */
    $formToken = $schemaRes->json('contextToken');

    $validateRes = $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $formToken])
        ->postJson('/_form-builder/e10-logic-server-cond/validate', ['plan' => 'pro']);
    $validateRes->assertNoContent();
    expect((string) $validateRes->headers->get('X-Form-Server-Time'))->toMatch($pattern);

    $condRes = $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $formToken])
        ->postJson('/_form-builder/e10-logic-server-cond/conditions/evaluate', ['keys' => ['vip_check'], 'values' => ['plan' => 'pro']]);
    $condRes->assertOk();
    expect((string) $condRes->headers->get('X-Form-Server-Time'))->toMatch($pattern);
});

it('strictly refuses production environment in EngineEvalCommand and scripts/engine-eval.php', function (): void {
    $prevEnv = $_ENV['APP_ENV'] ?? null;
    $prevServer = $_SERVER['APP_ENV'] ?? null;
    $prevGetenv = getenv('APP_ENV');

    try {
        $_ENV['APP_ENV'] = 'production';
        $_SERVER['APP_ENV'] = 'production';
        putenv('APP_ENV=production');

        $command = new EngineEvalCommand;
        $command->setLaravel(app());
        $exitCode = $command->handle(new ParityRunner);

        expect($exitCode)->toBe(Command::FAILURE);

        // Standalone CLI script must also refuse APP_ENV=production with non-zero exit code.
        $scriptPath = dirname(__DIR__, 2).'/scripts/engine-eval.php';
        $baseEnv = getenv();
        $childEnv = is_array($baseEnv) ? $baseEnv : [];
        $childEnv['APP_ENV'] = 'production';

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = proc_open([PHP_BINARY, $scriptPath], $descriptors, $pipes, null, $childEnv);
        expect(is_resource($process))->toBeTrue();

        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $scriptExit = proc_close($process);

        expect($scriptExit)->not->toBe(0);
        expect(strtolower($stderr))->toContain('refuses to run');
    } finally {
        if ($prevEnv === null) {
            unset($_ENV['APP_ENV']);
        } else {
            $_ENV['APP_ENV'] = $prevEnv;
        }
        if ($prevServer === null) {
            unset($_SERVER['APP_ENV']);
        } else {
            $_SERVER['APP_ENV'] = $prevServer;
        }
        putenv($prevGetenv === false ? 'APP_ENV' : 'APP_ENV='.$prevGetenv);
    }

    // Verify EngineEvalCommand is registered in testing environment.
    expect(array_key_exists('form-builder:engine-eval', Artisan::all()))->toBeTrue();
});

it('isolates scoped services, tenant context, and variables across sequential Octane-style requests', function (): void {
    config()->set('form-builder.tenancy.resolver', E10LogicHeaderTenantResolver::class);

    /** @var TestUser $user */
    $user = TestUser::query()->create([
        'name' => 'Octane',
        'email' => 'octane-e10@example.com',
        'role' => 'user',
    ]);

    $evaluatorA = app()->make(ServerConditionEvaluator::class);
    $evaluatorA->fake('tenant_check', true);
    $resolverA = app()->make(ContextVariableResolver::class);
    $registryA = app()->make(FunctionRegistry::class);

    $formA = new E10LogicTenantIsolationForm;
    $reqA = e10LogicRequest(
        user: $user,
        method: 'GET',
        uri: '/e10-logic-tenant-isolation',
        headers: [
            'X-Tenant-ID' => 'tenant-a',
            'X-Tenant-Tier' => 'enterprise',
            'X-Nonce' => 'nonce-a',
        ],
    );
    $schemaA = (new SchemaSerializer)->serialize($formA, $reqA);
    /** @var string $tokenA */
    $tokenA = $schemaA['contextToken'];

    $resA = $this->actingAs($user)
        ->withHeaders([
            'X-Tenant-ID' => 'tenant-a',
            'X-Tenant-Tier' => 'enterprise',
            'X-Nonce' => 'nonce-a',
            'X-Form-Context-Token' => $tokenA,
        ])
        ->postJson('/_form-builder/e10-logic-tenant-isolation/conditions/evaluate', [
            'keys' => ['tenant_check'],
        ]);
    $resA->assertOk();
    expect($resA->json('flags.tenant_check'))->toBeTrue();
    expect($resA->json('meta.variables.context.tenant_nonce'))->toBe('nonce-a');

    // Simulate Octane clearing scoped instances and cached route controllers between requests.
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        $route->flushController();
    }

    $evaluatorB = app()->make(ServerConditionEvaluator::class);
    $resolverB = app()->make(ContextVariableResolver::class);
    $registryB = app()->make(FunctionRegistry::class);

    expect($evaluatorB)->not->toBe($evaluatorA);
    expect($resolverB)->not->toBe($resolverA);
    expect($registryB)->not->toBe($registryA);
    expect($evaluatorB->recordedEvaluations())->toBe([]);

    $formB = new E10LogicTenantIsolationForm;
    $reqB = e10LogicRequest(
        user: $user,
        method: 'GET',
        uri: '/e10-logic-tenant-isolation',
        headers: [
            'X-Tenant-ID' => 'tenant-b',
            'X-Tenant-Tier' => 'free',
            'X-Nonce' => 'nonce-b',
        ],
    );
    $schemaB = (new SchemaSerializer)->serialize($formB, $reqB);
    /** @var string $tokenB */
    $tokenB = $schemaB['contextToken'];

    $resB = $this->actingAs($user)
        ->withHeaders([
            'X-Tenant-ID' => 'tenant-b',
            'X-Tenant-Tier' => 'free',
            'X-Nonce' => 'nonce-b',
            'X-Form-Context-Token' => $tokenB,
        ])
        ->postJson('/_form-builder/e10-logic-tenant-isolation/conditions/evaluate', [
            'keys' => ['tenant_check'],
        ]);
    $resB->assertOk();
    expect($resB->json('flags.tenant_check'))->toBeFalse();
    expect($resB->json('meta.variables.context.tenant_nonce'))->toBe('nonce-b');
    expect(E10LogicTenantIsolationForm::$evaluations)->toHaveCount(1);
    expect(E10LogicTenantIsolationForm::$evaluations[0])->toBe([
        'tenantId' => 'tenant-b',
        'tier' => 'free',
        'nonce' => 'nonce-b',
    ]);
});
