<?php

declare(strict_types=1);

use Eidos\Forms\Enums\SoftValidationMode;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Forms\HandlesFormSubmission;
use Eidos\Forms\Support\PrecognitionResponse;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Validation\ActionableError;
use Eidos\Forms\Validation\SoftValidator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

function transportRequestFor(TestUser $user, string $id = 'sess_precog_transport'): Request
{
    $request = Request::create('/transport-test', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), $id.'_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

/**
 * Strictly validate RFC 4648 Base64 framing, ASCII-only wire safety, valid UTF-8,
 * and JSON decoding for X-Form-Precognition-Feedback.
 *
 * @return array<string, mixed>
 */
function decodeTransportFeedbackHeader(string $rawHeader): array
{
    expect($rawHeader)->not->toBe('');
    expect(strlen($rawHeader))->toBeLessThanOrEqual(PrecognitionResponse::MAX_FEEDBACK_HEADER_BYTES);
    expect(preg_match('/^[A-Za-z0-9+\/]+={0,2}$/', $rawHeader))->toBe(1);
    expect(strlen($rawHeader) % 4)->toBe(0);

    $decoded = base64_decode($rawHeader, true);
    expect($decoded)->toBeString();
    expect(base64_encode((string) $decoded))->toBe($rawHeader);
    expect(mb_check_encoding((string) $decoded, 'UTF-8'))->toBeTrue();

    /** @var array<string, mixed> $json */
    $json = json_decode((string) $decoded, true, 512, JSON_THROW_ON_ERROR);
    expect($json)->toBeArray();

    return $json;
}

function makeZeroArgParityForm(
    SoftValidationMode $softMode = SoftValidationMode::Informational,
    bool $emitFeedback = true,
    bool $triggerExternalError = false,
): AbstractForm {
    if (! $emitFeedback) {
        return new class extends AbstractForm
        {
            public function id(): string
            {
                return 'empty-parity-form';
            }

            public function configure(FormConfig $config): void
            {
                $config->endpoint('/empty-parity-form', 'POST');
            }

            public function schema(): array
            {
                return [
                    NumberInput::make('discount')->label('Discount')->rules(['numeric']),
                    TextInput::make('email')->label('Email')->required()->rules(['email']),
                    TextInput::make('username')->label('Username')->required()->rules(['min:3']),
                ];
            }

            public function handle(mixed $data): mixed
            {
                return FormSubmissionResult::stayAndRehydrate(initialValues: $data);
            }
        };
    }

    if ($triggerExternalError) {
        return new class extends AbstractForm
        {
            public function id(): string
            {
                return 'parity-ext-form';
            }

            public function configure(FormConfig $config): void
            {
                $config->endpoint('/parity-ext-form', 'POST')
                    ->softValidationMode(SoftValidationMode::Informational);
            }

            public function schema(): array
            {
                return [
                    NumberInput::make('discount')
                        ->label('Discount')
                        ->rules(['numeric'])
                        ->softRules(['lte:30'])
                        ->softValidationMessages([
                            'lte' => 'Discount exceeds 30% — manager review noted (é 日本語 🚀).',
                        ])
                        ->infoMessage('Approvals run nightly.'),
                    TextInput::make('email')
                        ->label('Email')
                        ->required()
                        ->rules(['email']),
                    TextInput::make('username')
                        ->label('Username')
                        ->required()
                        ->rules(['min:3'])
                        ->positiveMessage('Username is available (café 🚀).'),
                    TextInput::make('vat_number')
                        ->label('VAT Number'),
                ];
            }

            protected function validationFeedback(array $data, ?array $onlyKeys = null, array $errors = []): array
            {
                return [
                    'info' => [
                        'vat_number' => 'Verified: Acme Corp Ltd — 日本語',
                    ],
                ];
            }

            public function handle(mixed $data): mixed
            {
                $this->addExternalError(
                    field: 'card_number',
                    message: 'Card declined by issuer.',
                    actionLabel: 'Update card',
                    actionUrl: '/billing/cards',
                );
                $this->addExternalError(
                    field: '_form',
                    message: ActionableError::make('Gateway timeout.')
                        ->eventAction('Retry payment', 'retry-payment'),
                );

                return FormSubmissionResult::stayAndRehydrate(initialValues: $data);
            }
        };
    }

    if ($softMode === SoftValidationMode::RequireAcknowledgement) {
        return new class extends AbstractForm
        {
            public function id(): string
            {
                return 'parity-req-form';
            }

            public function configure(FormConfig $config): void
            {
                $config->endpoint('/parity-req-form', 'POST')
                    ->softValidationMode(SoftValidationMode::RequireAcknowledgement);
            }

            public function schema(): array
            {
                return [
                    NumberInput::make('discount')
                        ->label('Discount')
                        ->rules(['numeric'])
                        ->softRules(['lte:30'])
                        ->softValidationMessages([
                            'lte' => 'Discount exceeds 30% — manager review noted (é 日本語 🚀).',
                        ])
                        ->infoMessage('Approvals run nightly.'),
                    TextInput::make('email')
                        ->label('Email')
                        ->required()
                        ->rules(['email'])
                        ->actionableMessages([
                            'email' => ActionableError::make('The :attribute address must be valid.')
                                ->action('Sign in instead', '/login'),
                        ]),
                    TextInput::make('username')
                        ->label('Username')
                        ->required()
                        ->rules(['min:3'])
                        ->positiveMessage('Username is available (café 🚀).'),
                    TextInput::make('vat_number')
                        ->label('VAT Number'),
                ];
            }

            protected function validationFeedback(array $data, ?array $onlyKeys = null, array $errors = []): array
            {
                return [
                    'info' => [
                        'vat_number' => 'Verified: Acme Corp Ltd — 日本語',
                    ],
                ];
            }

            public function handle(mixed $data): mixed
            {
                return FormSubmissionResult::stayAndRehydrate(initialValues: $data);
            }
        };
    }

    return new class extends AbstractForm
    {
        public function id(): string
        {
            return 'parity-inertia-ok';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/parity-inertia-ok', 'POST')
                ->softValidationMode(SoftValidationMode::Informational);
        }

        public function schema(): array
        {
            return [
                NumberInput::make('discount')
                    ->label('Discount')
                    ->rules(['numeric'])
                    ->softRules(['lte:30'])
                    ->softValidationMessages([
                        'lte' => 'Discount exceeds 30% — manager review noted (é 日本語 🚀).',
                    ])
                    ->infoMessage('Approvals run nightly.'),
                TextInput::make('email')
                    ->label('Email')
                    ->required()
                    ->rules(['email']),
                TextInput::make('username')
                    ->label('Username')
                    ->required()
                    ->rules(['min:3'])
                    ->positiveMessage('Username is available (café 🚀).'),
                TextInput::make('vat_number')
                    ->label('VAT Number'),
            ];
        }

        protected function validationFeedback(array $data, ?array $onlyKeys = null, array $errors = []): array
        {
            return [
                'info' => [
                    'vat_number' => 'Verified: Acme Corp Ltd — 日本語',
                ],
            ];
        }

        public function handle(mixed $data): mixed
        {
            return FormSubmissionResult::stayAndRehydrate(initialValues: $data);
        }
    };
}

/**
 * Build a warnings-only payload whose canonical RFC 4648 Base64 JSON encoding is
 * exactly $targetEncodedBytes (must be a multiple of 4).
 *
 * @return array{warnings: array<string, list<string>>}
 */
function buildExactEncodedWarningsPayload(int $targetEncodedBytes): array
{
    $targetJsonBytes = ($targetEncodedBytes / 4) * 3;
    $base = ['warnings' => ['w' => ['']]];
    $baseJsonBytes = strlen(json_encode($base, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $padding = $targetJsonBytes - $baseJsonBytes;

    expect($padding)->toBeGreaterThan(0);

    return ['warnings' => ['w' => [str_repeat('x', $padding)]]];
}

it('passes at exactly 4096 encoded bytes without truncation or warning logs, and truncates once exceeded by 1 byte', function (): void {
    Log::spy();

    $exactPayload = buildExactEncodedWarningsPayload(PrecognitionResponse::MAX_FEEDBACK_HEADER_BYTES);
    $exactResult = PrecognitionResponse::encodeFeedbackHeader($exactPayload);

    expect($exactResult['truncated'])->toBeFalse();
    expect($exactResult['omitted'])->toBeFalse();
    expect($exactResult['originalBytes'])->toBe(4096);
    expect($exactResult['finalBytes'])->toBe(4096);
    expect($exactResult['droppedBuckets'])->toBe([]);
    expect($exactResult['header'])->toBeString();
    expect(strlen((string) $exactResult['header']))->toBe(4096);

    $exactResponse = PrecognitionResponse::make(
        Request::create('/validate', 'POST'),
        [
            'data' => [],
            'errors' => [],
            'valid' => true,
            'warnings' => $exactPayload['warnings'],
        ],
        formId: 'exact-4096-form',
    );

    expect($exactResponse->getStatusCode())->toBe(204);
    expect($exactResponse->headers->get('Precognition'))->toBe('true');
    expect($exactResponse->headers->get('Vary'))->toBe('Precognition');
    expect($exactResponse->headers->get('Precognition-Success'))->toBe('true');
    expect(strlen((string) $exactResponse->headers->get(PrecognitionResponse::FEEDBACK_HEADER)))->toBe(4096);
    expect(decodeTransportFeedbackHeader((string) $exactResponse->headers->get(PrecognitionResponse::FEEDBACK_HEADER)))
        ->toBe($exactPayload);

    Log::shouldNotHaveReceived('warning');

    // Adding a single ASCII byte pushes raw JSON from 3072 -> 3073 bytes (Base64 4096 -> 4100).
    $overflowPayload = ['warnings' => ['w' => [$exactPayload['warnings']['w'][0].'Z']]];
    $overflowResult = PrecognitionResponse::encodeFeedbackHeader($overflowPayload);

    expect($overflowResult['truncated'])->toBeTrue();
    expect($overflowResult['omitted'])->toBeFalse();
    expect($overflowResult['originalBytes'])->toBe(4100);
    expect($overflowResult['finalBytes'])->toBeLessThanOrEqual(4096);
    expect($overflowResult['droppedBuckets'])->toBe(['warnings']);

    $overflowResponse = PrecognitionResponse::make(
        Request::create('/validate', 'POST'),
        [
            'data' => [],
            'errors' => [],
            'valid' => true,
            'warnings' => $overflowPayload['warnings'],
        ],
        formId: 'overflow-4097-form',
    );

    expect($overflowResponse->getStatusCode())->toBe(204);
    expect($overflowResponse->headers->get('Precognition-Success'))->toBe('true');
    $header = (string) $overflowResponse->headers->get(PrecognitionResponse::FEEDBACK_HEADER);
    expect(strlen($header))->toBeLessThanOrEqual(4096);

    $decoded = decodeTransportFeedbackHeader($header);
    expect($decoded['truncated'])->toBeTrue();
    expect(str_ends_with((string) $decoded['warnings']['w'][0], '…'))->toBeTrue();

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(static function (string $message, array $context): bool {
            return str_contains($message, 'Precognition feedback header exceeded byte cap')
                && $context['form_id'] === 'overflow-4097-form'
                && $context['original_bytes'] === 4100
                && $context['final_bytes'] <= 4096
                && $context['max_bytes'] === 4096
                && $context['omitted'] === false
                && $context['dropped_buckets'] === ['warnings'];
        });
});

it('executes deterministic step 1 trimming on info tail-first while preserving positive, warnings, and requiredWarnings', function (): void {
    $warnMsg = 'Discount warning stays intact.';
    $warnToken = SoftValidator::tokenFor('discount', $warnMsg);

    $payload = [
        'warnings' => ['discount' => [$warnMsg]],
        'requiredWarnings' => [$warnToken],
        'positive' => [
            'username' => 'Username is available.',
            'slug' => 'Slug is unique.',
        ],
        'info' => [
            'i_first' => 'Keep first info.',
            'i_second' => 'Keep second info.',
            'i_tail' => 'SECRET_INFO_TAIL_VALUE '.str_repeat('i', 3000),
        ],
    ];

    $encoded = PrecognitionResponse::encodeFeedbackHeader($payload);

    expect($encoded['truncated'])->toBeTrue();
    expect($encoded['omitted'])->toBeFalse();
    expect($encoded['originalBytes'])->toBeGreaterThan(4096);
    expect($encoded['finalBytes'])->toBeLessThanOrEqual(4096);
    expect($encoded['droppedBuckets'])->toBe(['info']);

    $decoded = decodeTransportFeedbackHeader((string) $encoded['header']);
    expect($decoded)->toBe([
        'warnings' => ['discount' => [$warnMsg]],
        'requiredWarnings' => [$warnToken],
        'positive' => [
            'username' => 'Username is available.',
            'slug' => 'Slug is unique.',
        ],
        'info' => [
            'i_first' => 'Keep first info.',
            'i_second' => 'Keep second info.',
        ],
        'truncated' => true,
    ]);
});

it('executes deterministic step 2 trimming exhausting info then trimming positive tail-first while preserving warnings', function (): void {
    $warnMsg = 'Keep all warnings intact — '.str_repeat('w', 1500);
    $warnToken = SoftValidator::tokenFor('discount', $warnMsg);

    $payload = [
        'warnings' => ['discount' => [$warnMsg]],
        'requiredWarnings' => [$warnToken],
        'positive' => [
            'p_first' => 'Keep first positive.',
            'p_tail' => 'SECRET_POSITIVE_TAIL_VALUE '.str_repeat('p', 1800),
        ],
        'info' => [
            'i_only' => 'SECRET_INFO_VALUE '.str_repeat('i', 800),
        ],
    ];

    $encoded = PrecognitionResponse::encodeFeedbackHeader($payload);

    expect($encoded['truncated'])->toBeTrue();
    expect($encoded['omitted'])->toBeFalse();
    expect($encoded['originalBytes'])->toBeGreaterThan(4096);
    expect($encoded['finalBytes'])->toBeLessThanOrEqual(4096);
    expect($encoded['droppedBuckets'])->toBe(['info', 'positive']);

    $decoded = decodeTransportFeedbackHeader((string) $encoded['header']);
    expect($decoded)->toBe([
        'warnings' => ['discount' => [$warnMsg]],
        'requiredWarnings' => [$warnToken],
        'positive' => [
            'p_first' => 'Keep first positive.',
        ],
        'truncated' => true,
    ]);
});

it('executes deterministic step 3a dropping tail warnings with matching requiredWarnings and stripping orphaned tokens', function (): void {
    $firstMsg = 'First warning kept — '.str_repeat('a', 1000);
    $secondMsg = 'Second warning kept — '.str_repeat('b', 1000);
    $thirdMsg = 'Third warning dropped SECRET_TAIL_WARNING '.str_repeat('c', 1500);

    $firstToken = SoftValidator::tokenFor('w_first', $firstMsg);
    $secondToken = SoftValidator::tokenFor('w_second', $secondMsg);
    $thirdToken = SoftValidator::tokenFor('w_third', $thirdMsg);
    $orphanToken = SoftValidator::tokenFor('orphan_field', 'No matching warning message');

    $payload = [
        'warnings' => [
            'w_first' => [$firstMsg],
            'w_second' => [$secondMsg],
            'w_third' => [$thirdMsg],
        ],
        'requiredWarnings' => [$firstToken, $secondToken, $thirdToken, $orphanToken],
        'positive' => ['p_only' => 'SECRET_POSITIVE '.str_repeat('p', 700)],
        'info' => ['i_only' => 'SECRET_INFO '.str_repeat('i', 700)],
    ];

    $encoded = PrecognitionResponse::encodeFeedbackHeader($payload);

    expect($encoded['truncated'])->toBeTrue();
    expect($encoded['omitted'])->toBeFalse();
    expect($encoded['finalBytes'])->toBeLessThanOrEqual(4096);
    expect($encoded['droppedBuckets'])->toBe(['info', 'positive', 'warnings']);

    $decoded = decodeTransportFeedbackHeader((string) $encoded['header']);
    expect($decoded['truncated'])->toBeTrue();
    expect($decoded)->not->toHaveKey('info');
    expect($decoded)->not->toHaveKey('positive');
    expect(array_keys($decoded['warnings']))->toBe(['w_first', 'w_second']);
    expect($decoded['requiredWarnings'])->toBe([$firstToken, $secondToken]);
    expect($decoded['requiredWarnings'])->not->toContain($thirdToken);
    expect($decoded['requiredWarnings'])->not->toContain($orphanToken);
});

it('executes deterministic step 3b keeping only the first message and matching token for a single oversized warning key', function (): void {
    $firstMsg = 'Primary warning fits cleanly.';
    $secondMsg = 'Secondary warning dropped '.str_repeat('z', 3600);

    $firstToken = SoftValidator::tokenFor('discount', $firstMsg);
    $secondToken = SoftValidator::tokenFor('discount', $secondMsg);

    $encoded = PrecognitionResponse::encodeFeedbackHeader([
        'warnings' => [
            'discount' => [$firstMsg, $secondMsg],
        ],
        'requiredWarnings' => [$firstToken, $secondToken],
    ]);

    expect($encoded['truncated'])->toBeTrue();
    expect($encoded['omitted'])->toBeFalse();
    expect($encoded['finalBytes'])->toBeLessThanOrEqual(4096);
    expect($encoded['droppedBuckets'])->toBe(['warnings']);

    $decoded = decodeTransportFeedbackHeader((string) $encoded['header']);
    expect($decoded)->toBe([
        'warnings' => [
            'discount' => [$firstMsg],
        ],
        'requiredWarnings' => [$firstToken],
        'truncated' => true,
    ]);
});

it('executes deterministic step 3c truncating oversized multi-byte UTF-8 warnings on codepoint boundaries without corruption', function (string $unit): void {
    Log::spy();

    $secretSuffix = 'SENSITIVE_TOKEN_NEVER_LOG_98765';
    $message = str_repeat($unit, 1600).' '.$secretSuffix;
    $token = SoftValidator::tokenFor('notes', $message);

    $response = PrecognitionResponse::make(
        Request::create('/validate', 'POST'),
        [
            'data' => [],
            'errors' => [],
            'valid' => true,
            'warnings' => ['notes' => [$message]],
            'requiredWarnings' => [$token],
        ],
        formId: 'utf8-truncate-form',
    );

    expect($response->getStatusCode())->toBe(204);
    expect($response->headers->get('Precognition-Success'))->toBe('true');

    $header = (string) $response->headers->get(PrecognitionResponse::FEEDBACK_HEADER);
    expect(strlen($header))->toBeLessThanOrEqual(4096);

    $decoded = decodeTransportFeedbackHeader($header);
    expect($decoded['truncated'])->toBeTrue();
    expect($decoded)->not->toHaveKey('requiredWarnings');

    $truncatedMessage = (string) $decoded['warnings']['notes'][0];
    expect(str_ends_with($truncatedMessage, '…'))->toBeTrue();
    expect(str_contains($truncatedMessage, "\u{FFFD}"))->toBeFalse();
    expect(str_contains($truncatedMessage, $secretSuffix))->toBeFalse();

    $prefixWithoutEllipsis = mb_substr($truncatedMessage, 0, -1, 'UTF-8');
    expect(mb_strlen($prefixWithoutEllipsis, 'UTF-8'))->toBeGreaterThanOrEqual(16);
    expect(str_starts_with($message, $prefixWithoutEllipsis))->toBeTrue();

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(static function (string $logMessage, array $context) use ($unit, $secretSuffix): bool {
            $serialized = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            return str_contains($logMessage, 'Precognition feedback header exceeded byte cap')
                && $context['form_id'] === 'utf8-truncate-form'
                && $context['omitted'] === false
                && $context['max_bytes'] === 4096
                && $context['final_bytes'] <= 4096
                && ! str_contains($serialized, $secretSuffix)
                && ! str_contains($serialized, $unit);
        });
})->with([
    '4-byte emoji' => ['🚀'],
    '3-byte CJK' => ['日'],
    '2-byte accented Latin' => ['é'],
    'mixed emoji CJK Latin em-dash' => ['é—日🚀'],
]);

it('executes deterministic step 4 complete omission with secret-free warning log and survives logger failures', function (): void {
    Log::spy();

    $secretInfo = 'SECRET_INFO_LEAK_GUARD_111';
    $secretPositive = 'SECRET_POSITIVE_LEAK_GUARD_222';
    $secretWarning = 'SECRET_WARNING_LEAK_GUARD_333';
    $warningKey = 'w_huge_'.str_repeat('k', 40);
    $hugeWarning = $secretWarning.' '.str_repeat('🚀日本語é', 400);

    $direct = PrecognitionResponse::encodeFeedbackHeader([
        'warnings' => [$warningKey => [$hugeWarning]],
        'requiredWarnings' => [SoftValidator::tokenFor($warningKey, $hugeWarning)],
        'positive' => ['p_huge' => $secretPositive.' '.str_repeat('p', 200)],
        'info' => ['i_huge' => $secretInfo.' '.str_repeat('i', 200)],
    ], 128);

    expect($direct['header'])->toBeNull();
    expect($direct['truncated'])->toBeTrue();
    expect($direct['omitted'])->toBeTrue();
    expect($direct['finalBytes'])->toBe(0);
    expect($direct['originalBytes'])->toBeGreaterThan(128);
    expect($direct['droppedBuckets'])->toBe(['info', 'positive', 'warnings']);

    $response = PrecognitionResponse::make(
        Request::create('/validate', 'POST'),
        [
            'data' => [],
            'errors' => [],
            'valid' => true,
            'warnings' => [$warningKey => [$hugeWarning]],
            'requiredWarnings' => [SoftValidator::tokenFor($warningKey, $hugeWarning)],
            'positive' => ['p_huge' => $secretPositive],
            'info' => ['i_huge' => $secretInfo],
        ],
        maxHeaderBytes: 128,
        formId: 'omit-cap-form',
    );

    expect($response->getStatusCode())->toBe(204);
    expect($response->headers->get('Precognition'))->toBe('true');
    expect($response->headers->get('Vary'))->toBe('Precognition');
    expect($response->headers->get('Precognition-Success'))->toBe('true');
    expect($response->headers->has(PrecognitionResponse::FEEDBACK_HEADER))->toBeFalse();

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(static function (string $logMessage, array $context) use ($secretInfo, $secretPositive, $secretWarning): bool {
            $serialized = json_encode($context, JSON_THROW_ON_ERROR);

            return str_contains($logMessage, 'Precognition feedback header exceeded byte cap')
                && array_keys($context) === ['form_id', 'original_bytes', 'final_bytes', 'max_bytes', 'omitted', 'dropped_buckets']
                && $context['form_id'] === 'omit-cap-form'
                && $context['final_bytes'] === 0
                && $context['max_bytes'] === 128
                && $context['omitted'] === true
                && $context['dropped_buckets'] === ['info', 'positive', 'warnings']
                && ! str_contains($serialized, $secretInfo)
                && ! str_contains($serialized, $secretPositive)
                && ! str_contains($serialized, $secretWarning)
                && ! str_contains($serialized, 'w_huge');
        });

    // Config values above 4096 are hard-capped at 4096; values below 256 clamp to 256.
    config()->set('form-builder.validation.precognition_feedback_max_bytes', 99999);
    $clampedHigh = PrecognitionResponse::make(
        Request::create('/validate', 'POST'),
        [
            'data' => [],
            'errors' => [],
            'valid' => true,
            'warnings' => ['w' => [str_repeat('a', 4500)]],
        ],
        formId: 'clamp-high-form',
    );
    expect($clampedHigh->getStatusCode())->toBe(204);
    expect(strlen((string) $clampedHigh->headers->get(PrecognitionResponse::FEEDBACK_HEADER)))->toBeLessThanOrEqual(4096);

    config()->set('form-builder.validation.precognition_feedback_max_bytes', 10);
    $clampedLow = PrecognitionResponse::make(
        Request::create('/validate', 'POST'),
        [
            'data' => [],
            'errors' => [],
            'valid' => true,
            'warnings' => ['w' => [str_repeat('b', 100)]],
        ],
        formId: 'clamp-low-form',
    );
    expect($clampedLow->getStatusCode())->toBe(204);
    expect(strlen((string) $clampedLow->headers->get(PrecognitionResponse::FEEDBACK_HEADER)))->toBeLessThanOrEqual(256);

    // Logging exceptions must never break the 204 Precognition response.
    Log::swap(new class
    {
        public function warning(string $message, array $context = []): never
        {
            throw new RuntimeException('Log backend unavailable.');
        }
    });

    $resilient = PrecognitionResponse::make(
        Request::create('/validate', 'POST'),
        [
            'data' => [],
            'errors' => [],
            'valid' => true,
            'warnings' => ['w' => [str_repeat('c', 500)]],
        ],
        maxHeaderBytes: 64,
        formId: 'log-fail-form',
    );
    expect($resilient->getStatusCode())->toBe(204);
    expect($resilient->headers->get('Precognition-Success'))->toBe('true');
    expect($resilient->headers->has(PrecognitionResponse::FEEDBACK_HEADER))->toBeFalse();
});

it('round-trips multi-byte UTF-8 emoji, CJK, and accented Latin feedback losslessly through RFC 4648 Base64 HTTP 204 header', function (): void {
    $user = TestUser::query()->create(['name' => 'UTF8 User', 'email' => 'utf8-transport@test.local']);

    $warningText = 'Remise élevée — 日本語テスト・中文校验・한국어 🚀🎉👨‍👩‍👧‍👦 café résumé naïve über';
    $positiveText = 'Disponible : été — 承認済み ✅🔥';
    $infoText = 'Vérifié: société « Acme » — تحقق من صحة البيانات ℹ️';

    $form = new class extends AbstractForm
    {
        public const WARNING_TEXT = 'Remise élevée — 日本語テスト・中文校验・한국어 🚀🎉👨‍👩‍👧‍👦 café résumé naïve über';

        public const POSITIVE_TEXT = 'Disponible : été — 承認済み ✅🔥';

        public const INFO_TEXT = 'Vérifié: société « Acme » — تحقق من صحة البيانات ℹ️';

        public function id(): string
        {
            return 'utf8-roundtrip-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/utf8-roundtrip', 'POST')
                ->softValidationMode(SoftValidationMode::RequireAcknowledgement);
        }

        public function schema(): array
        {
            return [
                NumberInput::make('discount')
                    ->label('Discount')
                    ->softRules(['lte:30'])
                    ->softValidationMessages(['lte' => self::WARNING_TEXT]),
                TextInput::make('username')
                    ->label('Username')
                    ->rules(['required'])
                    ->positiveMessage(self::POSITIVE_TEXT),
                TextInput::make('vat_number')
                    ->label('VAT Number'),
            ];
        }

        protected function validationFeedback(array $data, ?array $onlyKeys = null, array $errors = []): array
        {
            return [
                'info' => ['vat_number' => self::INFO_TEXT],
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $expectedToken = SoftValidator::tokenFor('discount', $warningText);
    $token = $form->toInertiaProps(transportRequestFor($user))['contextToken'];

    $response = $this->actingAs($user)
        ->withHeaders([
            'Precognition' => 'true',
            'X-Form-Context-Token' => $token,
        ])
        ->postJson('/_form-builder/utf8-roundtrip-form/validate', [
            'discount' => 45,
            'username' => 'renée_東京',
        ])
        ->assertNoContent()
        ->assertHeader('Precognition', 'true')
        ->assertHeader('Vary', 'Precognition')
        ->assertHeader('Precognition-Success', 'true');

    $rawHeader = (string) $response->headers->get(PrecognitionResponse::FEEDBACK_HEADER);
    $decoded = decodeTransportFeedbackHeader($rawHeader);

    expect($decoded)->toBe([
        'warnings' => ['discount' => [$warningText]],
        'requiredWarnings' => [$expectedToken],
        'positive' => ['username' => $positiveText],
        'info' => ['vat_number' => $infoText],
    ]);
});

it('omits X-Form-Precognition-Feedback entirely when all buckets are empty while preserving Precognition headers', function (array $emptyResult): void {
    Log::spy();

    $request = Request::create('/validate', 'POST');
    $request->headers->set('X-Inertia-Error-Bag', 'bag-clean<script>');

    $response = PrecognitionResponse::make($request, [
        'data' => ['name' => 'ok'],
        'errors' => [],
        'valid' => true,
        ...$emptyResult,
    ]);

    expect($response)->toBeInstanceOf(Response::class);
    expect($response->getStatusCode())->toBe(204);
    expect($response->getContent())->toBe('');
    expect($response->headers->get('Precognition'))->toBe('true');
    expect($response->headers->get('Vary'))->toBe('Precognition');
    expect($response->headers->get('Precognition-Success'))->toBe('true');
    expect($response->headers->get('X-Inertia-Error-Bag'))->toBe('bag-cleanscript');
    expect($response->headers->has(PrecognitionResponse::FEEDBACK_HEADER))->toBeFalse();

    Log::shouldNotHaveReceived('warning');

    // End-to-end via ValidateFormController with a form declaring no soft rules or feedback.
    $user = TestUser::query()->create(['name' => 'Empty FB', 'email' => uniqid('emptyfb', true).'@test.local']);
    $form = makeZeroArgParityForm(emitFeedback: false);
    $token = $form->toInertiaProps(transportRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeaders([
            'Precognition' => 'true',
            'X-Form-Context-Token' => $token,
        ])
        ->postJson('/_form-builder/'.$form->id().'/validate', [
            'discount' => 10,
            'email' => 'valid@example.test',
            'username' => 'alice',
        ])
        ->assertNoContent()
        ->assertHeader('Precognition', 'true')
        ->assertHeader('Vary', 'Precognition')
        ->assertHeader('Precognition-Success', 'true')
        ->assertHeaderMissing(PrecognitionResponse::FEEDBACK_HEADER);
})->with([
    'omitted feedback keys' => [[]],
    'explicit empty arrays' => [[
        'warnings' => [],
        'requiredWarnings' => [],
        'positive' => [],
        'info' => [],
    ]],
    'empty-string-only entries filtered out' => [[
        'warnings' => ['discount' => ['', ''], '' => ['ignored']],
        'requiredWarnings' => [''],
        'positive' => ['username' => '', '' => 'ignored'],
        'info' => ['vat_number' => '', '' => 'ignored'],
    ]],
]);

it('maintains parity across 204 header, 422 Precognition body, non-Precognition JSON 422/200, and Inertia flash with empty maps as {}', function (): void {
    $user = TestUser::query()->create(['name' => 'Parity User', 'email' => 'parity-transport@test.local']);
    $warningMsg = 'Discount exceeds 30% — manager review noted (é 日本語 🚀).';
    $expectedWarningToken = SoftValidator::tokenFor('discount', $warningMsg);
    $expectedPositive = ['username' => 'Username is available (café 🚀).'];
    $expectedInfo = [
        'discount' => 'Approvals run nightly.',
        'vat_number' => 'Verified: Acme Corp Ltd — 日本語',
    ];
    $expectedActionableEmail = [[
        'message' => 'The email address must be valid.',
        'action' => [
            'label' => 'Sign in instead',
            'url' => '/login',
            'method' => 'get',
            'event' => null,
            'external' => false,
        ],
    ]];

    $reqForm = makeZeroArgParityForm(SoftValidationMode::RequireAcknowledgement, emitFeedback: true);
    $token = $reqForm->toInertiaProps(transportRequestFor($user))['contextToken'];

    // 1. Precognition 204 header pass.
    $pass204 = $this->actingAs($user)
        ->withHeaders([
            'Precognition' => 'true',
            'X-Form-Context-Token' => $token,
        ])
        ->postJson('/_form-builder/parity-req-form/validate', [
            'discount' => 45,
            'email' => 'alice@example.test',
            'username' => 'alice',
        ])
        ->assertNoContent()
        ->assertHeader('Precognition', 'true')
        ->assertHeader('Vary', 'Precognition')
        ->assertHeader('Precognition-Success', 'true');

    $headerPayload = decodeTransportFeedbackHeader((string) $pass204->headers->get(PrecognitionResponse::FEEDBACK_HEADER));
    expect($headerPayload)->toBe([
        'warnings' => ['discount' => [$warningMsg]],
        'requiredWarnings' => [$expectedWarningToken],
        'positive' => $expectedPositive,
        'info' => $expectedInfo,
    ]);

    // 2. Precognition 422 JSON body with populated feedback + actionableErrors.
    $fail422 = $this->actingAs($user)
        ->withHeaders([
            'Precognition' => 'true',
            'X-Form-Context-Token' => $token,
        ])
        ->postJson('/_form-builder/parity-req-form/validate', [
            'discount' => 45,
            'email' => 'not-an-email',
            'username' => 'alice',
        ])
        ->assertStatus(422)
        ->assertHeader('Precognition', 'true')
        ->assertHeader('Vary', 'Precognition')
        ->assertHeaderMissing('Precognition-Success');

    expect($fail422->json())->toBe([
        'message' => 'The email address must be valid.',
        'errors' => ['email' => ['The email address must be valid.']],
        'warnings' => ['discount' => [$warningMsg]],
        'requiredWarnings' => [$expectedWarningToken],
        'positive' => $expectedPositive,
        'info' => $expectedInfo,
        'actionableErrors' => ['email' => $expectedActionableEmail],
    ]);

    // 2b. Precognition 422 empty maps MUST serialize literally as JSON objects `{}`.
    $emptyMap422 = PrecognitionResponse::make(Request::create('/validate', 'POST'), [
        'data' => [],
        'errors' => ['email' => ['Invalid email.']],
        'valid' => false,
    ]);
    $rawEmpty422 = (string) $emptyMap422->getContent();
    expect($rawEmpty422)->toContain('"warnings":{}');
    expect($rawEmpty422)->toContain('"requiredWarnings":[]');
    expect($rawEmpty422)->toContain('"positive":{}');
    expect($rawEmpty422)->toContain('"info":{}');
    expect($rawEmpty422)->toContain('"actionableErrors":{}');

    // 3. Non-Precognition JSON 422 (hard error, unacknowledged warning, and empty maps).
    Route::post('/parity-req-form', static fn (Request $request) => $reqForm->submit($request));

    $nonPrecogHard422 = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/parity-req-form', [
            'discount' => 45,
            'email' => 'bad-email',
            'username' => 'alice',
        ])
        ->assertStatus(422);

    $rawHard422 = (string) $nonPrecogHard422->getContent();
    expect($nonPrecogHard422->json())->toBe([
        'message' => 'The email address must be valid.',
        'errors' => ['email' => ['The email address must be valid.']],
        'warnings' => ['discount' => [$warningMsg]],
        'requiredWarnings' => [$expectedWarningToken],
        'warningsRequireAcknowledgement' => false,
        'positive' => $expectedPositive,
        'info' => $expectedInfo,
        'actionableErrors' => ['email' => $expectedActionableEmail],
    ]);

    $nonPrecogAck422 = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/parity-req-form', [
            'discount' => 45,
            'email' => 'alice@example.test',
            'username' => 'alice',
        ])
        ->assertStatus(422);

    $rawAck422 = (string) $nonPrecogAck422->getContent();
    expect($rawAck422)->toContain('"actionableErrors":{}');
    expect($nonPrecogAck422->json())->toBe([
        'message' => 'Please acknowledge the warnings before proceeding.',
        'errors' => ['_warnings' => ['Please acknowledge the warnings before proceeding.']],
        'warnings' => ['discount' => [$warningMsg]],
        'requiredWarnings' => [$expectedWarningToken],
        'warningsRequireAcknowledgement' => true,
        'positive' => $expectedPositive,
        'info' => $expectedInfo,
        'actionableErrors' => [],
    ]);
    expect($rawHard422)->not->toContain('"actionableErrors":[]');

    $emptyException = FormValidationException::fromFeedback(
        errors: ['email' => ['Invalid email.']],
        errorBag: 'parity-req-form',
        asJsonResponse: true,
    );
    $rawEmptyExceptionJson = (string) $emptyException->response?->getContent();
    expect($rawEmptyExceptionJson)->toContain('"warnings":{}');
    expect($rawEmptyExceptionJson)->toContain('"requiredWarnings":[]');
    expect($rawEmptyExceptionJson)->toContain('"positive":{}');
    expect($rawEmptyExceptionJson)->toContain('"info":{}');
    expect($rawEmptyExceptionJson)->toContain('"actionableErrors":{}');

    // 4. Non-Precognition JSON 200 pass (both populated feedback and empty maps as `{}`).
    $nonPrecog200 = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/parity-req-form', [
            'discount' => 45,
            'email' => 'alice@example.test',
            'username' => 'alice',
            'acknowledged_warnings' => [$expectedWarningToken],
        ])
        ->assertOk();

    expect($nonPrecog200->json())->toMatchArray([
        'status' => 'ok',
        'formId' => 'parity-req-form',
        'warnings' => ['discount' => [$warningMsg]],
        'positive' => $expectedPositive,
        'info' => $expectedInfo,
        'warningsRequireAcknowledgement' => false,
    ]);

    $emptyForm = makeZeroArgParityForm(emitFeedback: false);
    Route::post('/empty-parity-form', static fn (Request $request) => $emptyForm->submit($request));
    $emptyToken = $emptyForm->toInertiaProps(transportRequestFor($user))['contextToken'];

    $rawEmpty200 = (string) $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $emptyToken)
        ->postJson('/empty-parity-form', [
            'discount' => 10,
            'email' => 'alice@example.test',
            'username' => 'alice',
        ])
        ->assertOk()
        ->getContent();
    expect($rawEmpty200)->toContain('"warnings":{}');
    expect($rawEmpty200)->toContain('"positive":{}');
    expect($rawEmpty200)->toContain('"info":{}');

    // 5. External error 422 parity with actionableErrors + warnings/positive/info.
    $extForm = makeZeroArgParityForm(SoftValidationMode::Informational, emitFeedback: true, triggerExternalError: true);
    Route::post('/parity-ext-form', static fn (Request $request) => $extForm->submit($request));
    $extToken = $extForm->toInertiaProps(transportRequestFor($user))['contextToken'];

    $ext422 = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $extToken)
        ->postJson('/parity-ext-form', [
            'discount' => 45,
            'email' => 'alice@example.test',
            'username' => 'alice',
        ])
        ->assertStatus(422);

    expect($ext422->json())->toBe([
        'message' => 'Card declined by issuer. (and 1 more error.)',
        'errors' => [
            'card_number' => ['Card declined by issuer.'],
            '_form' => ['Gateway timeout.'],
        ],
        'warnings' => ['discount' => [$warningMsg]],
        'requiredWarnings' => [],
        'warningsRequireAcknowledgement' => false,
        'positive' => $expectedPositive,
        'info' => $expectedInfo,
        'actionableErrors' => [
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
        ],
    ]);

    // 6. Inertia flash parity (both `formBuilder` and `inertia.flash_data.formBuilder`).
    // Use a fresh contextToken because `$token` already succeeded in step 4 (idempotent replay).
    $inertiaSession = new Store('test', new ArraySessionHandler(120), 'sess_inertia_parity_'.$user->id);
    $inertiaSession->start();
    $inertiaToken = $reqForm->toInertiaProps(transportRequestFor($user, 'sess_inertia_parity'))['contextToken'];

    $inertiaReq = Request::create('/parity-req-form', 'POST', [
        'discount' => 45,
        'email' => 'not-an-email',
        'username' => 'alice',
    ]);
    $inertiaReq->headers->set('Accept', 'application/json');
    $inertiaReq->headers->set('X-Inertia', 'true');
    $inertiaReq->headers->set('X-Form-Context-Token', $inertiaToken);
    $inertiaReq->setLaravelSession($inertiaSession);
    $inertiaReq->setUserResolver(static fn (): TestUser => $user);
    app()->instance('request', $inertiaReq);

    $expectedFlash = [
        'warnings' => ['discount' => [$warningMsg]],
        'requiredWarnings' => [$expectedWarningToken],
        'warningsRequireAcknowledgement' => false,
        'positive' => $expectedPositive,
        'info' => $expectedInfo,
        'actionableErrors' => ['email' => $expectedActionableEmail],
        'formId' => 'parity-req-form',
    ];

    try {
        $reqForm->submit($inertiaReq);
        $this->fail('Expected FormValidationException for Inertia hard validation failure.');
    } catch (FormValidationException $e) {
        expect($e->response)->toBeNull();
        expect($e->errorBag)->toBe('parity-req-form');
        expect($inertiaSession->get('formBuilder'))->toBe($expectedFlash);
        expect($inertiaSession->get('inertia.flash_data.formBuilder'))->toBe($expectedFlash);
    }

    // 6b. Inertia 302 success pass also flashes warnings/positive/info with empty maps as objects.
    $inertiaOkResp = makeZeroArgParityForm(SoftValidationMode::Informational, emitFeedback: true);
    $inertiaOkToken = $inertiaOkResp->toInertiaProps(transportRequestFor($user, 'sess_inertia_ok'))['contextToken'];

    $inertiaOkReq = Request::create('/parity-inertia-ok', 'POST', [
        'discount' => 45,
        'email' => 'alice@example.test',
        'username' => 'alice',
    ]);
    $inertiaOkReq->headers->set('Accept', 'application/json');
    $inertiaOkReq->headers->set('X-Inertia', 'true');
    $inertiaOkReq->headers->set('X-Form-Context-Token', $inertiaOkToken);
    $inertiaOkReq->setLaravelSession($inertiaSession);
    $inertiaOkReq->setUserResolver(static fn (): TestUser => $user);
    app()->instance('request', $inertiaOkReq);

    $redirect = $inertiaOkResp->submit($inertiaOkReq);

    expect($redirect->getStatusCode())->toBe(302);
    $flashedOk = session('formBuilder');
    expect($flashedOk['warnings'])->toBe(['discount' => [$warningMsg]]);
    expect($flashedOk['positive'])->toBe($expectedPositive);
    expect($flashedOk['info'])->toBe($expectedInfo);
});

it('rejects every unsafe URL scheme, smuggling vector, control character, credential URL, whitespace, and >2048-byte URL in ActionableError', function (string $unsafeUrl): void {
    expect(ActionableError::isSafeUrl($unsafeUrl))->toBeFalse();
    expect(static fn () => ActionableError::assertSafeUrl($unsafeUrl))
        ->toThrow(InvalidArgumentException::class);
    expect(static fn () => ActionableError::make('Invalid field.')->action('Fix', $unsafeUrl))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'empty string' => [''],
    'whitespace only' => ['   '],
    'javascript lowercase' => ['javascript:alert(1)'],
    'javascript mixed case' => ['JaVaScRiPt:alert(1)'],
    'javascript uppercase' => ['JAVASCRIPT:alert(document.cookie)'],
    'javascript comment newline' => ["javascript://comment%0a\nalert(1)"],
    'javascript embedded tab' => ["java\tscript:alert(1)"],
    'javascript embedded lf' => ["java\nscript:alert(1)"],
    'javascript embedded cr' => ["java\rscript:alert(1)"],
    'javascript leading spaces' => ['  javascript:alert(1)'],
    'data html' => ['data:text/html,<script>alert(1)</script>'],
    'data svg' => ['data:image/svg+xml,<svg onload=alert(1)>'],
    'data base64' => ['data:text/plain;base64,SGVsbG8='],
    'vbscript' => ['vbscript:msgbox(1)'],
    'file scheme' => ['file:///etc/passwd'],
    'blob scheme' => ['blob:https://example.test/550e8400-e29b-41d4-a716-446655440000'],
    'mailto scheme' => ['mailto:admin@example.test'],
    'tel scheme' => ['tel:+15551234567'],
    'ftp scheme' => ['ftp://example.test/archive.zip'],
    'protocol relative bare' => ['//evil.test'],
    'protocol relative with path' => ['//evil.test/login'],
    'triple slash' => ['///evil.test'],
    'slash backslash host' => ['/\\evil.test'],
    'slash backslash with path' => ['/\\evil.test/phish'],
    'backslash in relative path' => ['/foo\\bar'],
    'backslash in nested relative path' => ['/orders/123\\admin'],
    'leading backslash' => ['\\evil.test'],
    'backslash in https authority' => ['https://evil.test\\@good.test'],
    'backslash in host without slash' => ['https://host.test\\path'],
    'control char cr in relative' => ["/orders\r123"],
    'control char lf in relative' => ["/orders\n123"],
    'control char crlf in relative' => ["/orders\r\nX-Injected: 1"],
    'control char nul in relative' => ["/orders\x00123"],
    'control char tab in relative' => ["/orders\t123"],
    'control char crlf in absolute' => ["https://example.test/\r\nX-Injected: 1"],
    'control char nul in absolute' => ["https://example.test/ok\x00"],
    'control char unit sep' => ["/orders\x1F123"],
    'control char del' => ["/orders\x7F"],
    'credentials user and pass' => ['https://user:pass@host.test'],
    'credentials user and pass with path' => ['https://user:pass@host.test/account'],
    'credentials user only' => ['http://user@host.test/account'],
    'credentials pass only' => ['https://:pass@host.test/account'],
    'empty userinfo at sign' => ['https://@host.test/account'],
    'authority confusion at sign' => ['https://good.test@evil.test/login'],
    'leading space on relative' => [' /orders/123'],
    'trailing space on relative' => ['/orders/123 '],
    'leading space on https' => [' https://example.test/orders'],
    'trailing space on https' => ['https://example.test/orders '],
    'leading tab on relative' => ["\t/orders/123"],
    'trailing newline on relative' => ["/orders/123\n"],
    'exceeds 2048 ASCII bytes relative' => ['/'.str_repeat('a', ActionableError::MAX_URL_LENGTH)],
    'exceeds 2048 ASCII bytes https' => ['https://example.test/'.str_repeat('a', ActionableError::MAX_URL_LENGTH - 20)],
    'exceeds 2048 bytes via multi-byte UTF-8 under 2048 chars' => ['/'.str_repeat('é', 1025)],
    'bare relative path' => ['orders/123'],
    'dot relative path' => ['./orders/123'],
    'parent traversal path' => ['../orders/123'],
    'missing host https' => ['https://'],
    'missing host http path' => ['http:///orders/123'],
    'space in authority' => ['https://host with space.test/orders'],
]);

it('accepts valid relative, http, and https URLs up to 2048 bytes in ActionableError', function (string $safeUrl): void {
    expect(ActionableError::isSafeUrl($safeUrl))->toBeTrue();
    expect(ActionableError::assertSafeUrl($safeUrl))->toBe($safeUrl);

    $error = ActionableError::make('Order needs attention.')->action('View order', $safeUrl);
    expect($error->getAction())->toBe([
        'label' => 'View order',
        'url' => $safeUrl,
        'method' => 'get',
        'event' => null,
        'external' => false,
    ]);
})->with([
    'relative with query and hash' => ['/orders/123?tab=billing#pay'],
    'root path' => ['/'],
    'simple relative path' => ['/orders/123'],
    'relative with backslash in query' => ['/orders/123?ref=a\\b#pay'],
    'http url' => ['http://example.test/orders/123'],
    'https url with query and hash' => ['https://example.test/orders/123?tab=billing#pay'],
    'uppercase scheme and host' => ['HTTPS://EXAMPLE.TEST/orders/123'],
    'http with non-default port' => ['http://127.0.0.1:8080/orders/123'],
    'http ipv6 with port' => ['http://[::1]:8080/orders/123'],
    'exact 2048 bytes relative' => ['/'.str_repeat('a', ActionableError::MAX_URL_LENGTH - 1)],
    'exact 2048 bytes https' => ['https://example.test/'.str_repeat('a', ActionableError::MAX_URL_LENGTH - 21)],
]);

it('rejects external post actions and cross-origin post actions while allowing same-origin post and external get', function (): void {
    config()->set('app.url', 'https://app.example.test');
    $sameOriginRequest = Request::create('https://app.example.test/orders', 'POST');
    app()->instance('request', $sameOriginRequest);

    // external: true with POST (any casing/whitespace) MUST be rejected.
    foreach ([
        ['/orders/retry', 'post'],
        ['/orders/retry', 'POST'],
        ['/orders/retry', ' post '],
        ['https://app.example.test/orders/retry', 'post'],
        ['https://other.example.test/orders/retry', 'post'],
    ] as [$url, $method]) {
        expect(static fn () => ActionableError::make('Retry failed.')->action('Retry', $url, method: $method, external: true))
            ->toThrow(InvalidArgumentException::class);
    }

    // Cross-origin POST (different host, scheme, port, or subdomain confusion) MUST be rejected.
    foreach ([
        ['https://evil.example.test/pay', 'post'],
        ['https://evil.example.test/pay', 'POST'],
        ['http://app.example.test/pay', 'post'],
        ['https://app.example.test:8443/pay', 'post'],
        ['https://app.example.test.evil.test/pay', 'post'],
    ] as [$url, $method]) {
        expect(static fn () => ActionableError::make('Payment failed.')->action('Retry payment', $url, method: $method))
            ->toThrow(InvalidArgumentException::class);
    }

    // Same-origin POST (relative, absolute, default port, case-insensitive host) MUST be allowed.
    foreach ([
        '/orders/123/retry',
        'https://app.example.test/orders/123/retry',
        'https://app.example.test:443/orders/123/retry',
        'HTTPS://APP.EXAMPLE.TEST/orders/123/retry',
    ] as $allowedPostUrl) {
        $action = ActionableError::make('Payment failed.')
            ->action('Retry payment', $allowedPostUrl, method: 'post')
            ->getAction();
        expect($action['method'] ?? null)->toBe('post');
        expect($action['url'] ?? null)->toBe($allowedPostUrl);
        expect($action['external'] ?? null)->toBeFalse();
    }

    // Default HTTP port 80 normalization for same-origin POST.
    config()->set('app.url', 'http://app.example.test');
    app()->instance('request', Request::create('http://app.example.test/orders', 'POST'));
    expect(
        ActionableError::make('Retry.')
            ->action('Retry', 'http://app.example.test:80/retry', method: 'post')
            ->getAction()['url'] ?? null,
    )->toBe('http://app.example.test:80/retry');

    // External GET stays allowed.
    $externalGet = ActionableError::make('See documentation.')
        ->action('Open docs', 'https://docs.example.test/billing', method: 'get', external: true);
    expect($externalGet->getAction())->toBe([
        'label' => 'Open docs',
        'url' => 'https://docs.example.test/billing',
        'method' => 'get',
        'event' => null,
        'external' => true,
    ]);

    // AbstractForm::addExternalError() enforces the same URL and method guards.
    $form = makeZeroArgParityForm(SoftValidationMode::RequireAcknowledgement);
    expect(static fn () => $form->addExternalError('card', 'Bad', actionLabel: 'Click', actionUrl: '//evil.test'))
        ->toThrow(InvalidArgumentException::class);
    expect(static fn () => $form->addExternalError('card', 'Bad', actionLabel: 'Click', actionUrl: '/retry', actionMethod: 'post', actionExternal: true))
        ->toThrow(InvalidArgumentException::class);
    expect(static fn () => $form->addExternalError('card', 'Bad', actionLabel: 'Click', actionUrl: 'https://evil.example.test/retry', actionMethod: 'post'))
        ->toThrow(InvalidArgumentException::class);
});

it('omits header instead of emitting empty {"truncated":true} when steps 1 or 2 exhaust all feedback buckets', function (): void {
    $infoOnly = PrecognitionResponse::encodeFeedbackHeader([
        'info' => ['i_only' => str_repeat('x', 4000)],
    ]);
    expect($infoOnly['header'])->toBeNull();
    expect($infoOnly['truncated'])->toBeTrue();
    expect($infoOnly['omitted'])->toBeTrue();
    expect($infoOnly['finalBytes'])->toBe(0);
    expect($infoOnly['droppedBuckets'])->toBe(['info']);

    $infoAndPositive = PrecognitionResponse::encodeFeedbackHeader([
        'positive' => ['p_only' => str_repeat('p', 3200)],
        'info' => ['i_only' => str_repeat('i', 2000)],
    ]);
    expect($infoAndPositive['header'])->toBeNull();
    expect($infoAndPositive['truncated'])->toBeTrue();
    expect($infoAndPositive['omitted'])->toBeTrue();
    expect($infoAndPositive['finalBytes'])->toBe(0);
    expect($infoAndPositive['droppedBuckets'])->toBe(['info', 'positive']);

    $infoAndOrphanToken = PrecognitionResponse::encodeFeedbackHeader([
        'requiredWarnings' => [SoftValidator::tokenFor('ghost', 'Missing warning message')],
        'info' => ['i_only' => str_repeat('z', 4000)],
    ]);
    expect($infoAndOrphanToken['header'])->toBeNull();
    expect($infoAndOrphanToken['truncated'])->toBeTrue();
    expect($infoAndOrphanToken['omitted'])->toBeTrue();
    expect($infoAndOrphanToken['finalBytes'])->toBe(0);
});

it('prunes same-path orphaned tokens by exact (path, message) match and re-checks fit before truncating warnings', function (): void {
    $validMsg = str_repeat('w', 200);
    $validToken = SoftValidator::tokenFor('discount', $validMsg);
    $samePathOrphanToken = SoftValidator::tokenFor('discount', 'Old message no longer emitted');

    $withoutOrphan = PrecognitionResponse::encodeFeedbackHeader([
        'warnings' => ['discount' => [$validMsg]],
        'requiredWarnings' => [$validToken],
    ]);
    $maxBytesFittingWithoutOrphan = strlen(base64_encode(json_encode([
        'warnings' => ['discount' => [$validMsg]],
        'requiredWarnings' => [$validToken],
        'truncated' => true,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));

    expect($withoutOrphan['header'])->toBeString();
    expect($maxBytesFittingWithoutOrphan)->toBeLessThan(PrecognitionResponse::MAX_FEEDBACK_HEADER_BYTES);

    $pruned = PrecognitionResponse::encodeFeedbackHeader([
        'warnings' => ['discount' => [$validMsg]],
        'requiredWarnings' => [$validToken, $samePathOrphanToken],
    ], $maxBytesFittingWithoutOrphan);

    expect($pruned['omitted'])->toBeFalse();
    expect($pruned['truncated'])->toBeTrue();
    expect($pruned['droppedBuckets'])->toBe([]);

    $decoded = decodeTransportFeedbackHeader((string) $pruned['header']);
    expect($decoded)->toBe([
        'warnings' => ['discount' => [$validMsg]],
        'requiredWarnings' => [$validToken],
        'truncated' => true,
    ]);

    // Empty warnings with orphaned tokens alongside positive feedback prunes the orphans and preserves positive.
    $orphanTokens = [];
    for ($i = 0; $i < 12; $i++) {
        $orphanTokens[] = SoftValidator::tokenFor("ghost_{$i}", "Orphan {$i}");
    }
    $prunedEmptyWarnings = PrecognitionResponse::encodeFeedbackHeader([
        'warnings' => [],
        'requiredWarnings' => $orphanTokens,
        'positive' => ['username' => 'Looks good'],
    ], 128);

    expect($prunedEmptyWarnings['omitted'])->toBeFalse();
    expect($prunedEmptyWarnings['truncated'])->toBeTrue();
    $decodedEmptyWarnings = decodeTransportFeedbackHeader((string) $prunedEmptyWarnings['header']);
    expect($decodedEmptyWarnings)->toBe([
        'positive' => ['username' => 'Looks good'],
        'truncated' => true,
    ]);
});

it('populates form_id in truncation warning logs on both ValidateFormController and HandlesFormSubmission routes', function (): void {
    Log::spy();

    $user = TestUser::query()->create(['name' => 'Log FormId', 'email' => 'log-formid@test.local']);

    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'route-log-form-id';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/route-log-trait', 'POST');
        }

        public function schema(): array
        {
            return [
                NumberInput::make('discount')
                    ->label('Discount')
                    ->softRules(['lte:30'])
                    ->softValidationMessages(['lte' => str_repeat('a', 4500)]),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $controller = new class
    {
        use HandlesFormSubmission;

        public function __invoke(AbstractForm $form, Request $request): mixed
        {
            return $this->handleFormSubmission($form, $request);
        }
    };

    Route::post('/route-log-trait', static fn (Request $request) => $controller($form, $request));

    $token = $form->toInertiaProps(transportRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeaders([
            'Precognition' => 'true',
            'X-Form-Context-Token' => $token,
        ])
        ->postJson('/_form-builder/route-log-form-id/validate', ['discount' => 99])
        ->assertNoContent()
        ->assertHeader('Precognition-Success', 'true');

    $this->actingAs($user)
        ->withHeaders([
            'Precognition' => 'true',
            'X-Form-Context-Token' => $token,
        ])
        ->postJson('/route-log-trait', ['discount' => 99])
        ->assertNoContent()
        ->assertHeader('Precognition-Success', 'true');

    Log::shouldHaveReceived('warning')
        ->twice()
        ->withArgs(static fn (string $message, array $context): bool => str_contains($message, 'Precognition feedback header exceeded byte cap')
            && $context['form_id'] === 'route-log-form-id');
});
