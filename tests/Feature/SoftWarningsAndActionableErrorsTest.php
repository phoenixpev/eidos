<?php

declare(strict_types=1);

use Eidos\Forms\Enums\SoftValidationMode;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Events\FormSubmitted;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormProfile;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Support\PrecognitionResponse;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Validation\ActionableError;
use Eidos\Forms\Validation\RuleCompiler;
use Eidos\Forms\Validation\SoftValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

function softWarningRequestFor(TestUser $user, string $id = 'sess_soft_warn'): Request
{
    $request = Request::create('/soft-warnings', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), $id.'_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

/**
 * @return array<string, mixed>
 */
function decodeFeedbackHeader(string $encoded): array
{
    $decoded = base64_decode($encoded, true);
    expect($decoded)->toBeString();
    expect(mb_check_encoding((string) $decoded, 'UTF-8'))->toBeTrue();

    /** @var array<string, mixed> $json */
    $json = json_decode((string) $decoded, true, 512, JSON_THROW_ON_ERROR);

    return $json;
}

/**
 * @return array<int, array<string, mixed>>
 */
function flattenSchemaNodes(array $nodes): array
{
    $collected = [];
    foreach ($nodes as $node) {
        $collected[] = $node;
        if (isset($node['children']) && is_array($node['children'])) {
            $collected = [...$collected, ...flattenSchemaNodes($node['children'])];
        }
    }

    return $collected;
}

it('hydrates soft validation defaults from config, FormConfig, FormProfile, and serializes schema metadata', function (): void {
    expect(config('form-builder.validation.soft_mode'))->toBe('informational');
    expect(config('form-builder.validation.precognition_feedback_max_bytes'))->toBe(4096);

    config()->set('form-builder.validation.soft_mode', 'require_acknowledgement');

    $defaultConfig = FormConfig::fromDefaults('soft-defaults');
    expect($defaultConfig->getSoftValidationMode())->toBe(SoftValidationMode::RequireAcknowledgement);

    $profile = FormProfile::make()->softValidationMode('informational');
    expect($profile->getSoftValidationMode())->toBe(SoftValidationMode::Informational);
    $profile->applyTo($defaultConfig);
    expect($defaultConfig->getSoftValidationMode())->toBe(SoftValidationMode::Informational);

    $profileWithValidation = FormProfile::make()->validation(
        mode: ValidationMode::BlurThenLive,
        usePrecognition: true,
        debounceMs: 250,
        bailByDefault: false,
        softMode: SoftValidationMode::RequireAcknowledgement,
    );
    $profileWithValidation->applyTo($defaultConfig);
    expect($defaultConfig->getSoftValidationMode())->toBe(SoftValidationMode::RequireAcknowledgement);

    $user = TestUser::query()->create(['name' => 'Meta User', 'email' => 'meta-soft@test.local']);

    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'soft-meta-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/soft-meta', 'POST')
                ->softValidationMode(SoftValidationMode::RequireAcknowledgement);
        }

        public function schema(): array
        {
            return [
                NumberInput::make('discount')
                    ->label('Discount')
                    ->softRules('lte:30')
                    ->softValidationMode('informational'),
                TextInput::make('memo')
                    ->label('Memo'),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $props = $form->toInertiaProps(softWarningRequestFor($user));
    expect($props['validation']['softMode'])->toBe('require_acknowledgement');

    $byName = collect(flattenSchemaNodes($props['schema']))->keyBy('name');
    expect($byName['discount']['softValidationMode'])->toBe('informational');
    expect($byName['memo'])->not->toHaveKey('softValidationMode');
});

it('emits informational soft warnings and positive/info feedback via 204 header and succeeds on first submit', function (): void {
    $user = TestUser::query()->create(['name' => 'Info User', 'email' => 'info-soft@test.local']);

    $form = new class extends AbstractForm
    {
        public int $handleCount = 0;

        public function id(): string
        {
            return 'informational-warning-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/informational-warning', 'POST')
                ->softValidationMode(SoftValidationMode::Informational);
        }

        public function schema(): array
        {
            return [
                NumberInput::make('discount')
                    ->label('Discount')
                    ->softRules(['numeric', 'lte:30'])
                    ->softValidationMessages([
                        'lte' => 'Discount exceeds 30% — manager review noted (é 日本語 🚀).',
                    ])
                    ->positiveMessage('Standard discount applied.')
                    ->infoMessage('Approvals run nightly.'),
                TextInput::make('username')
                    ->label('Username')
                    ->rules(['required', 'min:3'])
                    ->positiveMessage('Username is available'),
            ];
        }

        protected function validationFeedback(array $data, ?array $onlyKeys = null, array $errors = []): array
        {
            return [
                'info' => [
                    'vat_number' => 'Verified: Acme Corp Ltd',
                ],
            ];
        }

        public function handle(mixed $data): mixed
        {
            $this->handleCount++;

            return FormSubmissionResult::stayAndRehydrate(initialValues: $data);
        }
    };

    $validateReq = Request::create('/_form-builder/informational-warning-form/validate', 'POST', [
        'discount' => 45,
        'username' => 'alice',
    ]);
    $validateReq->headers->set('Precognition', 'true');
    $validateReq->setUserResolver(static fn (): TestUser => $user);

    $result = $form->validateRequest($validateReq, isSubmit: false);
    $precogResp = PrecognitionResponse::make($validateReq, $result, formId: $form->id());

    expect($precogResp->getStatusCode())->toBe(204);
    expect($precogResp->headers->get('Precognition'))->toBe('true');
    expect($precogResp->headers->get('Vary'))->toBe('Precognition');
    expect($precogResp->headers->get('Precognition-Success'))->toBe('true');

    $rawHeader = $precogResp->headers->get(PrecognitionResponse::FEEDBACK_HEADER);
    expect($rawHeader)->toBeString()->not->toBe('');
    expect(strlen((string) $rawHeader))->toBeLessThanOrEqual(PrecognitionResponse::MAX_FEEDBACK_HEADER_BYTES);

    $decoded = decodeFeedbackHeader((string) $rawHeader);
    expect($decoded)->toBe([
        'warnings' => [
            'discount' => ['Discount exceeds 30% — manager review noted (é 日本語 🚀).'],
        ],
        'positive' => [
            'username' => 'Username is available',
        ],
        'info' => [
            'discount' => 'Approvals run nightly.',
            'vat_number' => 'Verified: Acme Corp Ltd',
        ],
    ]);

    // When all feedback buckets are empty, omit X-Form-Precognition-Feedback completely.
    $emptyResp = PrecognitionResponse::make($validateReq, [
        'data' => [],
        'errors' => [],
        'valid' => true,
        'warnings' => [],
        'requiredWarnings' => [],
        'positive' => [],
        'info' => [],
    ]);
    expect($emptyResp->getStatusCode())->toBe(204);
    expect($emptyResp->headers->has(PrecognitionResponse::FEEDBACK_HEADER))->toBeFalse();
    expect($emptyResp->headers->get('Precognition-Success'))->toBe('true');

    // First non-Precognition JSON submit succeeds without acknowledged_warnings and preserves feedback parity.
    $token = $form->toInertiaProps(softWarningRequestFor($user))['contextToken'];
    $submitReq = Request::create('/informational-warning', 'POST', [
        'discount' => 45,
        'username' => 'alice',
    ]);
    $submitReq->headers->set('Accept', 'application/json');
    $submitReq->headers->set('X-Form-Context-Token', $token);
    $submitReq->setUserResolver(static fn (): TestUser => $user);

    $submitResp = $form->submit($submitReq);
    expect($form->handleCount)->toBe(1);
    expect($submitResp)->toBeInstanceOf(JsonResponse::class);
    expect($submitResp->getStatusCode())->toBe(200);
    expect($submitResp->getData(true))->toMatchArray([
        'status' => 'ok',
        'warnings' => [
            'discount' => ['Discount exceeds 30% — manager review noted (é 日本語 🚀).'],
        ],
        'positive' => [
            'username' => 'Username is available',
        ],
        'info' => [
            'discount' => 'Approvals run nightly.',
            'vat_number' => 'Verified: Acme Corp Ltd',
        ],
        'warningsRequireAcknowledgement' => false,
    ]);
});

it('enforces require_acknowledgement tokens, rejects stale tokens after edit, strips acknowledged_warnings, and does not cache 422 in IdempotencyStore', function (): void {
    $user = TestUser::query()->create(['name' => 'Ack User', 'email' => 'ack-soft@test.local']);
    $handledPayloads = [];

    $makeForm = static function () use (&$handledPayloads): AbstractForm {
        return new class($handledPayloads) extends AbstractForm
        {
            /** @param array<int, mixed> $handled */
            public function __construct(private array &$handled) {}

            public function id(): string
            {
                return 'ack-warning-form';
            }

            public function configure(FormConfig $config): void
            {
                $config->endpoint('/ack-warning', 'POST')
                    ->softValidationMode(SoftValidationMode::RequireAcknowledgement);
            }

            public function schema(): array
            {
                return [
                    NumberInput::make('discount')
                        ->label('Discount')
                        ->required()
                        ->rules(['numeric'])
                        ->softRules(['lte:30'])
                        ->softValidationMessages([
                            'lte' => 'Discount :input% exceeds 30%.',
                        ]),
                    TextInput::make('acknowledged_warnings')
                        ->label('Should Be Excluded From Export'),
                ];
            }

            public function handle(mixed $data): mixed
            {
                $this->handled[] = $data;

                return FormSubmissionResult::stayAndRehydrate(initialValues: $data);
            }
        };
    };

    $form = $makeForm();
    $jsonSchema = $form->toJsonSchema();
    $openApiSchema = $form->toOpenApiSchema();
    $openApiDoc = $form->toOpenApiDocument();
    expect((array) $jsonSchema['properties'])->not->toHaveKey('acknowledged_warnings');
    expect((array) $openApiSchema['properties'])->not->toHaveKey('acknowledged_warnings');
    expect((array) $openApiDoc['components']['schemas']['AckWarningFormPayload']['properties'])->not->toHaveKey('acknowledged_warnings');

    $session = new Store('test', new ArraySessionHandler(120), 'sess_ack_'.$user->id);
    $session->start();
    $token = $form->toInertiaProps(softWarningRequestFor($user))['contextToken'];

    // 1. First submit (JSON) with unacknowledged warning -> throws FormValidationException (422), handle() NOT called.
    $firstReq = Request::create('/ack-warning', 'POST', [
        'discount' => 45,
    ]);
    $firstReq->headers->set('Accept', 'application/json');
    $firstReq->headers->set('X-Form-Context-Token', $token);
    $firstReq->setUserResolver(static fn (): TestUser => $user);

    $expectedToken45 = SoftValidator::tokenFor('discount', 'Discount 45% exceeds 30%.');

    try {
        $makeForm()->submit($firstReq);
        $this->fail('Expected FormValidationException for unacknowledged required warning.');
    } catch (FormValidationException $e) {
        expect($e->errorBag)->toBe('ack-warning-form');
        expect($e->warningsRequireAcknowledgement)->toBeTrue();
        expect($e->requiredWarnings)->toBe([$expectedToken45]);
        expect($e->response)->toBeInstanceOf(JsonResponse::class);
        expect($e->response->getStatusCode())->toBe(422);
        expect($e->response->getData(true))->toBe([
            'message' => 'Please acknowledge the warnings before proceeding.',
            'errors' => [
                '_warnings' => ['Please acknowledge the warnings before proceeding.'],
            ],
            'warnings' => [
                'discount' => ['Discount 45% exceeds 30%.'],
            ],
            'requiredWarnings' => [$expectedToken45],
            'warningsRequireAcknowledgement' => true,
            'positive' => [],
            'info' => [],
            'actionableErrors' => [],
        ]);
    }

    expect($handledPayloads)->toBe([]);

    // 2. Inertia submit with unacknowledged warning flashes formBuilder & inertia.flash_data.formBuilder.
    $inertiaReq = Request::create('/ack-warning', 'POST', [
        'discount' => 45,
    ]);
    $inertiaReq->headers->set('Accept', 'application/json');
    $inertiaReq->headers->set('X-Inertia', 'true');
    $inertiaReq->headers->set('X-Form-Context-Token', $token);
    $inertiaReq->setLaravelSession($session);
    $inertiaReq->setUserResolver(static fn (): TestUser => $user);
    app()->instance('request', $inertiaReq);

    try {
        $makeForm()->submit($inertiaReq);
        $this->fail('Expected FormValidationException for Inertia unacknowledged warning.');
    } catch (FormValidationException $e) {
        expect($e->response)->toBeNull();
        expect($e->warningsRequireAcknowledgement)->toBeTrue();
        expect($session->get('formBuilder.requiredWarnings'))->toBe([$expectedToken45]);
        expect($session->get('inertia.flash_data.formBuilder.warningsRequireAcknowledgement'))->toBeTrue();
        expect($session->get('inertia.flash_data.formBuilder.formId'))->toBe('ack-warning-form');
    }

    // 3. Edit discount from 45 -> 60 while keeping old token -> MUST still be rejected!
    $editedReq = Request::create('/ack-warning', 'POST', [
        'discount' => 60,
        'acknowledged_warnings' => [$expectedToken45],
    ]);
    $editedReq->headers->set('Accept', 'application/json');
    $editedReq->headers->set('X-Form-Context-Token', $token);
    $editedReq->setUserResolver(static fn (): TestUser => $user);

    $expectedToken60 = SoftValidator::tokenFor('discount', 'Discount 60% exceeds 30%.');

    try {
        $makeForm()->submit($editedReq);
        $this->fail('Expected stale acknowledgement token to be rejected.');
    } catch (FormValidationException $e) {
        expect($e->warningsRequireAcknowledgement)->toBeTrue();
        expect($e->requiredWarnings)->toBe([$expectedToken60]);
    }

    expect($handledPayloads)->toBe([]);

    // 4. Retry with the EXACT SAME contextToken and matching token for 60 -> succeeds and strips acknowledged_warnings!
    $ackReq = Request::create('/ack-warning', 'POST', [
        'discount' => 60,
        'acknowledged_warnings' => [$expectedToken60],
    ]);
    $ackReq->headers->set('Accept', 'application/json');
    $ackReq->headers->set('X-Form-Context-Token', $token);
    $ackReq->setUserResolver(static fn (): TestUser => $user);

    $okResp = $makeForm()->submit($ackReq);
    expect($okResp)->toBeInstanceOf(JsonResponse::class);
    expect($okResp->getStatusCode())->toBe(200);
    expect($handledPayloads)->toHaveCount(1);
    expect($handledPayloads[0])->toBe(['discount' => 60]);
    expect($handledPayloads[0])->not->toHaveKey('acknowledged_warnings');

    // 5. Replaying same token now returns cached success without invoking handle() again.
    $replayResp = $makeForm()->submit($ackReq);
    expect($replayResp)->toBeInstanceOf(JsonResponse::class);
    expect($handledPayloads)->toHaveCount(1);
});

it('compiles repeater, container, form-level, and formula soft rules while skipping hidden/unauthorized fields and enforcing message precedence', function (): void {
    $translator = app('translator');
    $translator->addLines([
        'forms.soft-precedence.fields.lang_only.soft_messages.min' => 'Lang soft warning',
        'forms.soft-precedence.fields.form_soft.soft_messages.min' => 'Lang overridden',
    ], app()->getLocale());

    $nodes = [
        Section::make('pricing')
            ->softValidationMode(SoftValidationMode::RequireAcknowledgement)
            ->schema([
                NumberInput::make('unit_price')->required(),
                NumberInput::make('qty')->required(),
                NumberInput::make('total')
                    ->formula('unit_price * qty')
                    ->softRules(['lte:100'])
                    ->softValidationMessages(['lte' => 'Formula total exceeds 100.']),
            ]),
        TextInput::make('lang_only')->softRules(['min:5']),
        TextInput::make('form_soft')->softRules(['min:5']),
        TextInput::make('field_soft')
            ->softRules(['min:5'])
            ->validationMessages(['min' => 'Hard validation msg'])
            ->softValidationMessages(['min' => 'Field soft msg wins']),
        TextInput::make('secret_hidden')->canSee(false),
        Repeater::make('items')->schema([
            NumberInput::make('discount')
                ->softRules(['lte:20'])
                ->softValidationMessages(['lte' => 'Row discount high.']),
            TextInput::make('hidden_row_note')->canSee(false),
        ]),
    ];

    $compiled = (new RuleCompiler)->compile(
        nodes: $nodes,
        state: [
            'unit_price' => 40,
            'qty' => 3,
            'items' => [['discount' => 25]],
        ],
        formId: 'soft-precedence',
        formMessages: ['form_soft.min' => 'Form hard msg'],
        formSoftRules: [
            'secret_hidden' => ['min:10'],
            'items.*.hidden_row_note' => ['min:10'],
            'items.*.discount' => ['numeric'],
            '_form' => ['nullable'],
        ],
        formSoftMessages: [
            'form_soft.min' => 'Form soft msg wins over hard/lang',
            'field_soft.min' => 'Form soft overridden by field soft',
        ],
    );

    expect($compiled['softRules'])->toHaveKeys(['total', 'items.0.discount', '_form']);
    expect($compiled['softRules'])->not->toHaveKey('secret_hidden');
    expect($compiled['softRules'])->not->toHaveKey('items.0.hidden_row_note');
    expect($compiled['softModes']['total'])->toBe(SoftValidationMode::RequireAcknowledgement);
    expect($compiled['softMessages']['lang_only.min'])->toBe('Lang soft warning');
    expect($compiled['softMessages']['form_soft.min'])->toBe('Form soft msg wins over hard/lang');
    expect($compiled['softMessages']['field_soft.min'])->toBe('Field soft msg wins');

    $user = TestUser::query()->create(['name' => 'Formula Soft', 'email' => 'formula-soft@test.local']);
    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'formula-soft-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/formula-soft', 'POST');
        }

        public function schema(): array
        {
            return [
                NumberInput::make('unit_price')->required(),
                NumberInput::make('qty')->required(),
                NumberInput::make('total')
                    ->formula('unit_price * qty')
                    ->softRules(['lte:100'])
                    ->softValidationMessages(['lte' => 'Computed total exceeds 100.']),
                Repeater::make('items')->schema([
                    NumberInput::make('discount')
                        ->softRules(['lte:20'])
                        ->softValidationMessages(['lte' => 'Row discount high.']),
                ]),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $req = Request::create('/_form-builder/formula-soft-form/validate', 'POST', [
        'unit_price' => 40,
        'qty' => 3,
        'total' => 1, // spoofed client value — FormulaEvaluator must overwrite with 120
        'items' => [['discount' => 25]],
    ]);
    $req->headers->set('Precognition', 'true');
    $req->setUserResolver(static fn (): TestUser => $user);

    $result = $form->validateRequest($req);
    expect($result['valid'])->toBeTrue();
    expect($result['data']['total'])->toBe(120);
    expect($result['warnings'])->toBe([
        'total' => ['Computed total exceeds 100.'],
        'items.0.discount' => ['Row discount high.'],
    ]);
});

it('suppresses warnings and positive/info feedback on hard-errored fields, emits actionableErrors sidecar with plain errors, and scopes Precognition-Validate-Only', function (): void {
    $user = TestUser::query()->create(['name' => 'Sidecar User', 'email' => 'sidecar@test.local']);

    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'actionable-sidecar-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/actionable-sidecar', 'POST');
        }

        public function schema(): array
        {
            return [
                TextInput::make('email')
                    ->label('Email')
                    ->required()
                    ->rules(['email'])
                    ->softRules(['ends_with:@company.test'])
                    ->softValidationMessages(['ends_with' => 'Personal email used.'])
                    ->positiveMessage('Work email verified.')
                    ->infoMessage('Used for SSO.')
                    ->actionableMessages([
                        'email' => ActionableError::make('The :attribute address must be valid.')
                            ->action('Sign in instead', '/login'),
                    ]),
                TextInput::make('coupon')
                    ->label('Coupon')
                    ->rules(['min:4'])
                    ->actionableMessages([
                        'min' => static fn (mixed $value): ActionableError => ActionableError::make("Coupon [{$value}] is too short.")
                            ->eventAction('Open coupon help', 'open-coupon-help'),
                    ])
                    ->positiveMessage('Coupon looks good.'),
                NumberInput::make('zero_count')
                    ->label('Zero Count')
                    ->positiveMessage('Zero is allowed.')
                    ->infoMessage('Explicit zero kept.'),
                TextInput::make('blank_optional')
                    ->label('Blank Optional')
                    ->positiveMessage('Should stay hidden when blank.'),
                TextInput::make('secret_field')
                    ->label('Secret')
                    ->canSee(false),
            ];
        }

        protected function validationFeedback(array $data, ?array $onlyKeys = null, array $errors = []): array
        {
            return [
                'positive' => [
                    'email' => 'Hook must be suppressed on error.',
                    'secret_field' => 'Must never leak unauthorized field.',
                ],
                'info' => [
                    'email' => 'Hook info must be suppressed on error.',
                ],
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $req = Request::create('/_form-builder/actionable-sidecar-form/validate', 'POST', [
        'email' => 'not-an-email',
        'coupon' => 'AB',
        'zero_count' => 0,
        'blank_optional' => '',
    ]);
    $req->headers->set('Precognition', 'true');
    $req->setUserResolver(static fn (): TestUser => $user);

    $result = $form->validateRequest($req);
    $resp = PrecognitionResponse::make($req, $result);

    expect($resp->getStatusCode())->toBe(422);
    $payload = $resp->getData(true);

    // `errors` stays strictly Record<string, string[]>.
    expect($payload['errors'])->toBe([
        'email' => ['The Email address must be valid.'],
        'coupon' => ['Coupon [AB] is too short.'],
    ]);

    // Hard errors suppress warnings, positive, and info on errored paths and unauthorized secret_field.
    expect($payload['warnings'])->toBe([]);
    expect($payload['requiredWarnings'])->toBe([]);
    expect($payload['positive'])->toBe(['zero_count' => 'Zero is allowed.']);
    expect($payload['info'])->toBe(['zero_count' => 'Explicit zero kept.']);

    // Sidecar carries structured ActionableError payloads synced with plain `errors`.
    expect($payload['actionableErrors'])->toBe([
        'email' => [[
            'message' => 'The Email address must be valid.',
            'action' => [
                'label' => 'Sign in instead',
                'url' => '/login',
                'method' => 'get',
                'event' => null,
                'external' => false,
            ],
        ]],
        'coupon' => [[
            'message' => 'Coupon [AB] is too short.',
            'action' => [
                'label' => 'Open coupon help',
                'url' => null,
                'method' => 'get',
                'event' => 'open-coupon-help',
                'external' => false,
            ],
        ]],
    ]);

    // Partial Precognition-Validate-Only scopes actionableErrors and feedback strictly to requested key.
    $partialReq = Request::create('/_form-builder/actionable-sidecar-form/validate', 'POST', [
        'email' => 'not-an-email',
        'coupon' => 'AB',
        'zero_count' => 0,
    ]);
    $partialReq->headers->set('Precognition', 'true');
    $partialReq->headers->set('Precognition-Validate-Only', 'coupon');
    $partialReq->setUserResolver(static fn (): TestUser => $user);

    $partialPayload = PrecognitionResponse::make($partialReq, $form->validateRequest($partialReq))->getData(true);
    expect($partialPayload['errors'])->toHaveKey('coupon');
    expect($partialPayload['errors'])->not->toHaveKey('email');
    expect($partialPayload['actionableErrors'])->toHaveKey('coupon');
    expect($partialPayload['actionableErrors'])->not->toHaveKey('email');
    expect($partialPayload['positive'])->toBe([]);
});

it('rolls back DB writes and promoted temp uploads when handle() calls addExternalError(), keeps idempotency unpoisoned, and supports _form external errors', function (): void {
    Storage::fake('local');
    Storage::fake('public');
    Event::fake([FormSubmitted::class]);

    $user = TestUser::query()->create(['name' => 'Ext Err User', 'email' => 'ext-err@test.local']);
    $project = Project::query()->create(['title' => 'Original Title']);

    $shouldFailExternal = true;
    $afterSaveCalled = false;

    $makeForm = static function () use ($project, &$shouldFailExternal, &$afterSaveCalled): AbstractForm {
        return new class($project, $shouldFailExternal, $afterSaveCalled) extends AbstractForm
        {
            public function __construct(
                Project $project,
                private bool &$shouldFail,
                private bool &$afterSaveFlag,
            ) {
                $this->record = $project;
            }

            public function id(): string
            {
                return 'external-error-form';
            }

            public function configure(FormConfig $config): void
            {
                $config->endpoint('/external-error', 'PUT')
                    ->optimisticLock(false);
            }

            public function schema(): array
            {
                return [
                    TextInput::make('title')->label('Title')->required(),
                    FileUpload::make('attachment_path')
                        ->label('Attachment')
                        ->accept(['text/plain'])
                        ->disk('public')
                        ->directory('permanent/ext'),
                ];
            }

            public function afterSave(mixed $result, array $changes): void
            {
                $this->afterSaveFlag = true;
            }

            public function handle(mixed $data): mixed
            {
                if ($this->shouldFail) {
                    $this->addExternalError(
                        field: 'card_number',
                        message: 'Card declined by issuer.',
                        actionLabel: 'Update card',
                        actionUrl: '/billing/cards',
                    );
                    $this->addExternalError(
                        '_form',
                        ActionableError::make('Gateway timeout.')
                            ->eventAction('Retry payment', 'retry-payment'),
                    );
                }

                return FormSubmissionResult::stayAndRehydrate(initialValues: $data);
            }
        };
    };

    $form = $makeForm();
    $token = $form->toInertiaProps(softWarningRequestFor($user))['contextToken'];

    $uploaded = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/external-error-form/uploads/temp', [
            'field' => 'attachment_path',
            'file' => UploadedFile::fake()->createWithContent('receipt.txt', 'Receipt body'),
        ])
        ->assertCreated();
    $tempToken = (string) $uploaded->json('token');

    // First submit triggers addExternalError() -> rolls back DB title update + promoted file, skips afterSave & event!
    $failReq = Request::create('/external-error', 'PUT', [
        'title' => 'Should Roll Back',
        'attachment_path' => $tempToken,
    ]);
    $failReq->headers->set('Accept', 'application/json');
    $failReq->headers->set('X-Form-Context-Token', $token);
    $failReq->setUserResolver(static fn (): TestUser => $user);

    try {
        $makeForm()->submit($failReq);
        $this->fail('Expected FormValidationException from addExternalError().');
    } catch (FormValidationException $e) {
        expect($e->errorBag)->toBe('external-error-form');
        expect($e->errors())->toBe([
            'card_number' => ['Card declined by issuer.'],
            '_form' => ['Gateway timeout.'],
        ]);
        expect($e->response)->toBeInstanceOf(JsonResponse::class);
        expect($e->response->getStatusCode())->toBe(422);
        expect($e->response->getData(true)['actionableErrors'])->toBe([
            'card_number' => [[
                'message' => 'Card declined by issuer.',
                'action' => [
                    'label' => 'Update card',
                    'url' => '/billing/cards',
                    'method' => 'get',
                    'event' => null,
                    'external' => false,
                ],
            ]],
            '_form' => [[
                'message' => 'Gateway timeout.',
                'action' => [
                    'label' => 'Retry payment',
                    'url' => null,
                    'method' => 'get',
                    'event' => 'retry-payment',
                    'external' => false,
                ],
            ]],
        ]);
    }

    expect($project->fresh()?->title)->toBe('Original Title');
    expect(Storage::disk('public')->files('permanent/ext'))->toBe([]);
    expect(Storage::disk('local')->files('form-builder/tmp'))->toHaveCount(2);
    expect($afterSaveCalled)->toBeFalse();
    Event::assertNotDispatched(FormSubmitted::class);

    // Retry with the exact same contextToken and preserved temp upload succeeds (idempotency NOT poisoned).
    $shouldFailExternal = false;
    $retryReq = Request::create('/external-error', 'PUT', [
        'title' => 'Committed Title',
        'attachment_path' => $tempToken,
    ]);
    $retryReq->headers->set('Accept', 'application/json');
    $retryReq->headers->set('X-Form-Context-Token', $token);
    $retryReq->setUserResolver(static fn (): TestUser => $user);

    $okResp = $makeForm()->submit($retryReq);
    expect($okResp)->toBeInstanceOf(JsonResponse::class);
    expect($okResp->getStatusCode())->toBe(200);
    expect($project->fresh()?->title)->toBe('Committed Title');
    expect(Storage::disk('public')->files('permanent/ext'))->toHaveCount(1);
    expect(Storage::disk('local')->files('form-builder/tmp'))->toBe([]);
    expect($afterSaveCalled)->toBeTrue();
    Event::assertDispatched(FormSubmitted::class);
});

it('enforces 4096-byte cap on X-Form-Precognition-Feedback with deterministic trimming, omission, and secret-free warning logs', function (): void {
    Log::spy();

    $warnings = [
        'w_first' => ['First warning — 日本語 🚀 '.str_repeat('a', 1500)],
        'w_second' => ['Second warning '.str_repeat('b', 1500)],
    ];
    $requiredTokens = [
        SoftValidator::tokenFor('w_first', $warnings['w_first'][0]),
        SoftValidator::tokenFor('w_second', $warnings['w_second'][0]),
    ];

    $encoded = PrecognitionResponse::encodeFeedbackHeader([
        'warnings' => $warnings,
        'requiredWarnings' => $requiredTokens,
        'positive' => [
            'p_one' => 'SUPER_SECRET_USER_VALUE_POSITIVE '.str_repeat('p', 900),
        ],
        'info' => [
            'i_one' => 'SUPER_SECRET_USER_VALUE_INFO '.str_repeat('i', 900),
        ],
    ], 4096);

    expect($encoded['truncated'])->toBeTrue();
    expect($encoded['omitted'])->toBeFalse();
    expect($encoded['header'])->toBeString();
    expect(strlen((string) $encoded['header']))->toBeLessThanOrEqual(4096);
    expect($encoded['droppedBuckets'])->toBe(['info', 'positive', 'warnings']);

    $decoded = decodeFeedbackHeader((string) $encoded['header']);
    expect($decoded['truncated'])->toBeTrue();
    expect($decoded)->not->toHaveKey('info');
    expect($decoded)->not->toHaveKey('positive');
    expect(array_keys($decoded['warnings']))->toBe(['w_first']);
    expect($decoded['requiredWarnings'])->toBe([$requiredTokens[0]]);

    // Omission fallback when even minimum payload cannot fit.
    $omitted = PrecognitionResponse::make(
        Request::create('/validate', 'POST'),
        [
            'data' => [],
            'errors' => [],
            'valid' => true,
            'warnings' => ['w_huge' => ['SUPER_SECRET_WARNING_TEXT '.str_repeat('é', 400)]],
            'requiredWarnings' => [SoftValidator::tokenFor('w_huge', 'SUPER_SECRET_WARNING_TEXT '.str_repeat('é', 400))],
        ],
        maxHeaderBytes: 64,
        formId: 'cap-test-form',
    );

    expect($omitted->getStatusCode())->toBe(204);
    expect($omitted->headers->get('Precognition-Success'))->toBe('true');
    expect($omitted->headers->has(PrecognitionResponse::FEEDBACK_HEADER))->toBeFalse();

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(static function (string $message, array $context): bool {
            $serialized = json_encode($context, JSON_THROW_ON_ERROR);

            return str_contains($message, 'Precognition feedback header exceeded byte cap')
                && $context['form_id'] === 'cap-test-form'
                && $context['omitted'] === true
                && $context['max_bytes'] === 64
                && ! str_contains($serialized, 'SUPER_SECRET_WARNING_TEXT');
        });
});

it('returns FormValidationException 422 JSON through Laravel HTTP routing on non-Inertia submit', function (): void {
    $user = TestUser::query()->create(['name' => 'Route User', 'email' => 'route-soft@test.local']);

    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'http-soft-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/http-soft', 'POST')
                ->softValidationMode(SoftValidationMode::RequireAcknowledgement);
        }

        public function schema(): array
        {
            return [
                NumberInput::make('discount')
                    ->label('Discount')
                    ->softRules(['lte:30'])
                    ->softValidationMessages(['lte' => 'High discount warning.']),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return FormSubmissionResult::stayAndRehydrate(initialValues: $data);
        }
    };

    Route::post('/http-soft', static fn (Request $request) => $form->submit($request));

    $token = $form->toInertiaProps(softWarningRequestFor($user))['contextToken'];
    $expectedToken = SoftValidator::tokenFor('discount', 'High discount warning.');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/http-soft', ['discount' => 50])
        ->assertStatus(422)
        ->assertJsonPath('warningsRequireAcknowledgement', true)
        ->assertJsonPath('requiredWarnings', [$expectedToken])
        ->assertJsonPath('warnings.discount.0', 'High discount warning.')
        ->assertJsonPath('errors._warnings.0', 'Please acknowledge the warnings before proceeding.');
});

it('validates addExternalError() arguments and resets stale errors between pipeline runs', function (): void {
    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'ext-validation-form';
        }

        public function schema(): array
        {
            return [TextInput::make('name')];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    expect(static fn () => $form->addExternalError('   ', 'Oops'))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => $form->addExternalError('name', '   '))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => $form->addExternalError(
        'name',
        ActionableError::make('Oops')->action('Fix', '/fix'),
        actionLabel: 'Duplicate',
    ))->toThrow(InvalidArgumentException::class);

    expect(static fn () => $form->addExternalError(
        'name',
        'Oops',
        actionLabel: 'Evil',
        actionUrl: 'javascript:alert(1)',
    ))->toThrow(InvalidArgumentException::class);

    $form->addExternalError('name', 'Stale');
    expect($form->hasExternalErrors())->toBeTrue();
    $form->clearExternalErrors();
    expect($form->hasExternalErrors())->toBeFalse();
    expect($form->getExternalErrors())->toBe([
        'errors' => [],
        'actionableErrors' => [],
    ]);
});
