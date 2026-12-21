<?php

declare(strict_types=1);

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Conditions\HiddenStateCleaner;
use Eidos\Forms\Conditions\StepBranchEvaluator;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Validation\RuleCompiler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;

function stepBranchRequestFor(TestUser $user, string $path = '/branch', string $method = 'GET', array $data = [], array $headers = []): Request
{
    $request = Request::create($path, $method, $data);
    $session = new Store('test', new ArraySessionHandler(120), 'sess_branch_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);

    foreach ($headers as $key => $value) {
        $request->headers->set($key, $value);
    }

    app()->instance('request', $request);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

it('validates direct self-loops and prunes jump rules targeting canSee(false) steps during serialization', function (): void {
    expect(fn () => Step::make('intro')->jumpToStep('intro', Condition::equals('a', 1)))
        ->toThrow(InvalidArgumentException::class);

    $user = TestUser::query()->create(['name' => 'Branch User', 'email' => 'branch@test.local']);

    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'branch-prune-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/branch-prune', 'POST')->mode(FormMode::MultiStep);
        }

        public function schema(): array
        {
            return [
                Step::make('start', 'Start')
                    ->jumpToStep('secret_step', Condition::equals('role', 'admin'))
                    ->jumpToStep('enterprise', Condition::gte('seats', 100))
                    ->endFormEarly(Condition::lt('$score', 20), outcome: 'ineligible', message: 'Not eligible.')
                    ->schema([
                        NumberInput::make('seats')->required(),
                    ]),
                Step::make('secret_step', 'Secret')->canSee(false)->schema([
                    TextInput::make('secret_note'),
                ]),
                Step::make('standard', 'Standard')->schema([
                    TextInput::make('std_note')->required(),
                ]),
                Step::make('enterprise', 'Enterprise')->schema([
                    TextInput::make('ent_note')->required(),
                ]),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $props = $form->toInertiaProps(stepBranchRequestFor($user));
    $stepNames = array_column($props['schema'], 'name');
    expect($stepNames)->toBe(['start', 'standard', 'enterprise']);

    $jumpRules = $props['schema'][0]['props']['jumpRules'];
    expect($jumpRules)->toHaveCount(2);
    expect($jumpRules[0])->toMatchArray(['type' => 'jump', 'target' => 'enterprise']);
    expect($jumpRules[1])->toMatchArray(['type' => 'end_early', 'outcome' => 'ineligible']);
});

it('excludes skipped steps from RuleCompiler, cleans stale values in HiddenStateCleaner, and prevents cycles', function (): void {
    $schema = [
        Step::make('a', 'Step A')
            ->jumpToStep('c', Condition::equals('route', 'fast'))
            ->schema([TextInput::make('route')->required()]),
        Step::make('b', 'Step B')->schema([
            TextInput::make('skipped_required')->required(),
        ]),
        Step::make('c', 'Step C')
            ->jumpToStep('a', Condition::equals('route', 'fast')) // cycle A -> C -> A must be ignored
            ->schema([TextInput::make('final_note')->required()]),
    ];

    $state = [
        'route' => 'fast',
        'skipped_required' => 'stale-value',
        'final_note' => 'Done',
    ];

    $evaluator = new StepBranchEvaluator;
    $trace = $evaluator->evaluate($schema, $state);
    expect($trace['reachableSteps'])->toBe(['a', 'c']);
    expect($trace['skippedSteps'])->toBe(['b']);
    expect($trace['earlyEndOutcome'])->toBeNull();

    $cleaned = (new HiddenStateCleaner)->clean($schema, $state, isSubmit: true);
    expect($cleaned)->not->toHaveKey('skipped_required');
    expect($cleaned['final_note'])->toBe('Done');

    $compiled = (new RuleCompiler)->compile($schema, $state, 'cycle-form');
    expect($compiled['rules'])->toHaveKeys(['route', 'final_note']);
    expect($compiled['rules'])->not->toHaveKey('skipped_required');
});

it('evaluates endFormEarly with 2D.1 computed variables server-side and exposes getEarlyEndOutcome()', function (): void {
    $user = TestUser::query()->create(['name' => 'Early User', 'email' => 'early@test.local']);

    $form = new class extends AbstractForm
    {
        public ?string $capturedOutcome = null;

        /** @var array<string, mixed>|null */
        public ?array $capturedData = null;

        public function id(): string
        {
            return 'early-end-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/early-end', 'POST')
                ->mode(FormMode::Conversational)
                ->computedVariable('eligibility_score', 'seats * 2');
        }

        public function schema(): array
        {
            return [
                Step::make('qualify', 'Qualify')
                    ->endFormEarly(Condition::lt('$eligibility_score', 20), outcome: 'ineligible', message: 'Too small.')
                    ->schema([
                        NumberInput::make('seats')->required(),
                    ]),
                Step::make('details', 'Details')->schema([
                    TextInput::make('company_name')->required(),
                ]),
            ];
        }

        public function handle(mixed $data): mixed
        {
            /** @var array<string, mixed> $data */
            $this->capturedOutcome = $this->getEarlyEndOutcome();
            $this->capturedData = $data;

            return FormSubmissionResult::stayAndRehydrate(message: 'Processed');
        }
    };

    $token = $form->toInertiaProps(stepBranchRequestFor($user))['contextToken'];

    $request = stepBranchRequestFor($user, '/early-end', 'POST', [
        'seats' => 5,
        'company_name' => 'Stale Corp',
    ], [
        'Accept' => 'application/json',
        'X-Form-Context-Token' => $token,
    ]);

    $response = $form->submit($request);
    expect($response)->toBeInstanceOf(JsonResponse::class);
    expect($response->getStatusCode())->toBe(200);
    expect($form->capturedOutcome)->toBe('ineligible');
    expect($form->capturedData)->toBe(['seats' => 5]);
});

it('skips canSee(false) steps and containers with endFormEarly or jumpToStep rules in StepBranchEvaluator', function (): void {
    $user = TestUser::query()->create(['name' => 'Authz Branch', 'email' => 'authz-branch@test.local']);

    $unauthorizedWrapper = new class implements ContainerContract
    {
        public function getName(): string
        {
            return 'unauthorized_wrapper';
        }

        public function getChildren(): array
        {
            return [
                Step::make('wrapped_secret', 'Wrapped Secret')
                    ->endFormEarly(Condition::equals('flag', true), outcome: 'wrapped_early')
                    ->jumpToStep('final', Condition::equals('flag', true))
                    ->schema([TextInput::make('wrapped_note')]),
            ];
        }

        public function getPrefix(): ?string
        {
            return null;
        }

        public function getRelationship(): ?string
        {
            return null;
        }

        public function canBeSeen(array $context = []): bool
        {
            return false;
        }

        public function isVisible(array $state, array $context = []): bool
        {
            // Intentionally returns true to prove StepBranchEvaluator enforces canBeSeen() directly.
            return true;
        }

        public function toArray(array $context = []): array
        {
            return [];
        }
    };

    $schema = [
        Step::make('secret_gate', 'Secret Gate')
            ->canSee(false)
            ->endFormEarly(Condition::equals('flag', true), outcome: 'unauthorized_early')
            ->jumpToStep('final', Condition::equals('flag', true))
            ->schema([TextInput::make('flag')]),
        $unauthorizedWrapper,
        Step::make('required_step', 'Required')->schema([
            TextInput::make('must_have')->required(),
        ]),
        Step::make('final', 'Final')->schema([
            TextInput::make('done')->nullable(),
        ]),
    ];

    $trace = (new StepBranchEvaluator)->evaluate($schema, ['flag' => true, 'must_have' => 'present']);
    expect($trace['reachableSteps'])->toBe(['required_step', 'final']);
    expect($trace['skippedSteps'])->toBe([]);
    expect($trace['earlyEndOutcome'])->toBeNull();

    $form = new class extends AbstractForm
    {
        public ?string $capturedOutcome = null;

        public function id(): string
        {
            return 'cansee-branch-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/cansee-branch', 'POST')->mode(FormMode::MultiStep);
        }

        public function schema(): array
        {
            return [
                Step::make('secret_gate', 'Secret Gate')
                    ->canSee(false)
                    ->endFormEarly(Condition::equals('trigger', 'yes'), outcome: 'unauthorized_early')
                    ->jumpToStep('final', Condition::equals('trigger', 'yes'))
                    ->schema([TextInput::make('trigger')->default('yes')]),
                Step::make('required_step', 'Required')->schema([
                    TextInput::make('must_have')->required(),
                ]),
                Step::make('final', 'Final')->schema([
                    TextInput::make('done')->nullable(),
                ]),
            ];
        }

        public function handle(mixed $data): mixed
        {
            $this->capturedOutcome = $this->getEarlyEndOutcome();

            return $data;
        }
    };

    $token = $form->toInertiaProps(stepBranchRequestFor($user))['contextToken'];
    $missingRequired = $form->validateRequest(stepBranchRequestFor($user, '/cansee-branch', 'POST', [
        'trigger' => 'yes',
    ]), isSubmit: true);
    expect($missingRequired['valid'])->toBeFalse();
    expect($missingRequired['errors'])->toHaveKey('must_have');

    $submitReq = stepBranchRequestFor($user, '/cansee-branch', 'POST', [
        'trigger' => 'yes',
        'must_have' => 'kept',
    ], [
        'Accept' => 'application/json',
        'X-Form-Context-Token' => $token,
    ]);

    $form->submit($submitReq);
    expect($form->capturedOutcome)->toBeNull();
});
