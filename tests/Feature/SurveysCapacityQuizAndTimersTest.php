<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Feature\E09Suite {
    use Eidos\Forms\Models\FormSubmission;

    final readonly class SubmissionRejected
    {
        public function __construct(
            public FormSubmission $submission,
        ) {}
    }

    final readonly class SubmissionWithdrawn
    {
        public function __construct(
            public FormSubmission $submission,
        ) {}
    }
}

namespace {
    use Carbon\CarbonImmutable;
    use Carbon\CarbonInterval;
    use Eidos\Forms\BotDetection\BotDetectionStack;
    use Eidos\Forms\Capacity\CapacityManager;
    use Eidos\Forms\Capacity\CapacityService;
    use Eidos\Forms\Capacity\CapacityState;
    use Eidos\Forms\Capacity\ClaimantRef;
    use Eidos\Forms\Capacity\DatabaseCapacityStore;
    use Eidos\Forms\Capacity\FakeCapacityStore;
    use Eidos\Forms\Capacity\FullBehavior;
    use Eidos\Forms\Capacity\Listeners\ReleaseCapacityOnSubmissionStatus;
    use Eidos\Forms\Capacity\Models\FormCapacityClaim;
    use Eidos\Forms\Capacity\Models\FormCapacityPool;
    use Eidos\Forms\Capacity\PoolKey;
    use Eidos\Forms\Choice\ChoiceMigration;
    use Eidos\Forms\Contracts\HasColor;
    use Eidos\Forms\Contracts\HasDescription;
    use Eidos\Forms\Contracts\HasIcon;
    use Eidos\Forms\Contracts\HasLabel;
    use Eidos\Forms\Contracts\OptionProviderContract;
    use Eidos\Forms\Contracts\QuestionGraderContract;
    use Eidos\Forms\DataProviders\OptionCollection;
    use Eidos\Forms\DataProviders\OptionContext;
    use Eidos\Forms\DataProviders\OptionItem;
    use Eidos\Forms\DataProviders\OptionQuery;
    use Eidos\Forms\Engine\Engine;
    use Eidos\Forms\Engine\EvaluationContext;
    use Eidos\Forms\Enums\PiiCategory;
    use Eidos\Forms\Enums\PostSubmitBehavior;
    use Eidos\Forms\Events\CapacityWaitlistPromoted;
    use Eidos\Forms\Events\QuizAttemptRegraded;
    use Eidos\Forms\Events\SubjectDataErased;
    use Eidos\Forms\Events\SubmissionDeleted;
    use Eidos\Forms\Events\TimerExpired;
    use Eidos\Forms\Exceptions\CapacityExhaustedException;
    use Eidos\Forms\Exceptions\FormBuilderException;
    use Eidos\Forms\Exceptions\FormulaException;
    use Eidos\Forms\Exceptions\InvalidSchemaDefinitionException;
    use Eidos\Forms\Exceptions\TimerAccessibilityException;
    use Eidos\Forms\Facades\FormBuilder;
    use Eidos\Forms\Facades\Privacy;
    use Eidos\Forms\Fields\CheckboxGroup;
    use Eidos\Forms\Fields\Combobox;
    use Eidos\Forms\Fields\FieldPreset;
    use Eidos\Forms\Fields\MatrixField;
    use Eidos\Forms\Fields\MultiSelect;
    use Eidos\Forms\Fields\NumberInput;
    use Eidos\Forms\Fields\Options\Option;
    use Eidos\Forms\Fields\RadioGroup;
    use Eidos\Forms\Fields\TextInput;
    use Eidos\Forms\Forms\AbstractForm;
    use Eidos\Forms\Forms\FormConfig;
    use Eidos\Forms\Forms\FormSubmissionResult;
    use Eidos\Forms\Formulas\FormulaEvaluator;
    use Eidos\Forms\Http\Middleware\EnforceFormTimers;
    use Eidos\Forms\Jobs\SendFormNotificationJob;
    use Eidos\Forms\Layouts\QuestionPool;
    use Eidos\Forms\Layouts\Section;
    use Eidos\Forms\Layouts\Step;
    use Eidos\Forms\Models\FormSubmission;
    use Eidos\Forms\Notifications\FormSubmissionNotification;
    use Eidos\Forms\Notifications\Models\FormNotificationLog;
    use Eidos\Forms\Privacy\Dsr\DsrExportWriter;
    use Eidos\Forms\Privacy\Dsr\PrivacyRecordRef;
    use Eidos\Forms\Privacy\Resources\CapacityClaimsPrivacyResource;
    use Eidos\Forms\Privacy\Resources\QuizAttemptsPrivacyResource;
    use Eidos\Forms\Privacy\Resources\TimedSessionsPrivacyResource;
    use Eidos\Forms\Privacy\Retention\AnonymisationPlan;
    use Eidos\Forms\Privacy\Retention\Anonymiser;
    use Eidos\Forms\Privacy\Retention\RetentionPolicy;
    use Eidos\Forms\Quiz\AnswerMatch;
    use Eidos\Forms\Quiz\AnswerReveal;
    use Eidos\Forms\Quiz\AttemptScope;
    use Eidos\Forms\Quiz\Grade;
    use Eidos\Forms\Quiz\Models\FormQuizAttempt;
    use Eidos\Forms\Quiz\MultiChoiceScoring;
    use Eidos\Forms\Quiz\QuestionContext;
    use Eidos\Forms\Quiz\QuestionKey;
    use Eidos\Forms\Quiz\QuestionPoolDrawer;
    use Eidos\Forms\Quiz\QuizConfig;
    use Eidos\Forms\Quiz\QuizFeedback;
    use Eidos\Forms\Quiz\QuizGrader;
    use Eidos\Forms\Quiz\QuizOutcome;
    use Eidos\Forms\Quiz\QuizResultView;
    use Eidos\Forms\Quiz\QuizService;
    use Eidos\Forms\Quiz\RankingScoring;
    use Eidos\Forms\Randomization\RandomizationConfig;
    use Eidos\Forms\Randomization\RandomizerService;
    use Eidos\Forms\Randomization\SeedSource;
    use Eidos\Forms\Reporting\Ces;
    use Eidos\Forms\Reporting\Csat;
    use Eidos\Forms\Reporting\Likert;
    use Eidos\Forms\Reporting\LikertScale;
    use Eidos\Forms\Reporting\Nps;
    use Eidos\Forms\Reporting\ReportingMeta;
    use Eidos\Forms\Schema\History\SchemaArchive;
    use Eidos\Forms\Support\ContextSigner;
    use Eidos\Forms\Support\ContextTokenPayload;
    use Eidos\Forms\Support\FormErrorCode;
    use Eidos\Forms\Support\FormLinter;
    use Eidos\Forms\Support\ScopeHash;
    use Eidos\Forms\Tests\Feature\E09Suite\SubmissionRejected;
    use Eidos\Forms\Tests\Feature\E09Suite\SubmissionWithdrawn;
    use Eidos\Forms\Tests\Fixtures\Models\TestUser;
    use Eidos\Forms\Timers\Models\FormTimedSession;
    use Eidos\Forms\Timers\TimerAdjust;
    use Eidos\Forms\Timers\TimerConfig;
    use Eidos\Forms\Timers\TimerExpiry;
    use Eidos\Forms\Timers\TimerExtension;
    use Eidos\Forms\Timers\TimerPause;
    use Eidos\Forms\Timers\TimerService;
    use Eidos\Forms\Timers\TimerStart;
    use Eidos\Forms\Timers\TimerStatus;
    use Eidos\Forms\Units\UnitConverter;
    use Eidos\Forms\Validation\FormValidator;
    use Eidos\Forms\Validation\Rules\UnitBounds;
    use Illuminate\Console\Command;
    use Illuminate\Http\JsonResponse;
    use Illuminate\Http\Request;
    use Illuminate\Notifications\AnonymousNotifiable;
    use Illuminate\Session\ArraySessionHandler;
    use Illuminate\Session\Store;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Facades\Artisan;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Event;
    use Illuminate\Support\Facades\Gate;
    use Illuminate\Support\Facades\Notification;
    use Illuminate\Support\Facades\Schema;
    use Illuminate\Support\Facades\Storage;
    use Illuminate\Support\Facades\URL;
    use Illuminate\Support\Str;

    enum E09SuiteChannel: string implements HasColor, HasDescription, HasIcon, HasLabel
    {
        case Podcast = 'podcast';
        case Search = 'search';

        public function getLabel(): string
        {
            return match ($this) {
                self::Podcast => 'Podcast Episode',
                self::Search => 'Search Engine',
            };
        }

        public function getDescription(): ?string
        {
            return match ($this) {
                self::Podcast => 'Heard via podcast',
                self::Search => 'Organic search',
            };
        }

        public function getIcon(): ?string
        {
            return match ($this) {
                self::Podcast => 'headphones',
                self::Search => 'search',
            };
        }

        public function getColor(): ?string
        {
            return match ($this) {
                self::Podcast => 'purple',
                self::Search => 'blue',
            };
        }
    }

    final class E09SuiteRemoteProvider implements OptionProviderContract
    {
        /** @var list<array<int, int|string>> */
        public static array $validatedBatches = [];

        public function search(OptionQuery $query): OptionCollection
        {
            return new OptionCollection([
                OptionItem::make('alpha', 'Alpha'),
                OptionItem::make('beta', 'Beta'),
            ]);
        }

        public function resolveSelected(array $values, OptionContext $context): array
        {
            return array_map(
                static fn (int|string $value): OptionItem => OptionItem::make($value, ucfirst((string) $value)),
                array_values($values),
            );
        }

        public function validateValues(array $values, OptionContext $context): bool
        {
            self::$validatedBatches[] = array_values($values);

            foreach ($values as $value) {
                if (! in_array((string) $value, ['alpha', 'beta'], true)) {
                    return false;
                }
            }

            return true;
        }
    }

    final class E09SuiteCustomGrader implements QuestionGraderContract
    {
        public function grade(mixed $answer, QuestionContext $context): Grade
        {
            if (is_string($answer) && str_contains(strtolower($answer), 'mitochondria')) {
                return Grade::of(3.0, 4.0, QuizOutcome::Partial);
            }

            return Grade::of(0.0, 4.0, QuizOutcome::Incorrect);
        }
    }

    final class E09SuiteCapacityForm extends AbstractForm
    {
        public static bool $throwInHandle = false;

        public function id(): string
        {
            return 'e09-suite-capacity';
        }

        public function configure(FormConfig $config): void
        {
            $config
                ->endpoint('/test/e09-suite-capacity', 'POST')
                ->storeSubmissions(true, referencePrefix: 'CAP');
        }

        public function schema(): array
        {
            return [
                RadioGroup::make('session')
                    ->label('Session')
                    ->options([
                        Option::make('am', 'Morning')->capacity(2),
                        Option::make('pm', 'Afternoon')->capacity(10),
                    ])
                    ->capacityPool('e09-suite-pool')
                    ->showRemaining(below: 5)
                    ->whenFull(FullBehavior::Waitlist, maxWaitlist: 2)
                    ->holdOnSelect(minutes: 10)
                    ->required(),
            ];
        }

        public function handle(mixed $data): mixed
        {
            if (self::$throwInHandle) {
                throw new RuntimeException('Simulated downstream failure after capacity claim.');
            }

            return FormSubmissionResult::stayAndRehydrate(message: 'Booked.');
        }
    }

    final class E09SuiteBotCapacityForm extends AbstractForm
    {
        public function id(): string
        {
            return 'e09-suite-bot-capacity';
        }

        public function configure(FormConfig $config): void
        {
            $config
                ->endpoint('/test/e09-suite-bot-capacity', 'POST')
                ->botDetection(static function (BotDetectionStack $stack): void {
                    $stack->use('fake_verify');
                });
        }

        public function schema(): array
        {
            return [
                RadioGroup::make('slot')
                    ->label('Slot')
                    ->options([
                        Option::make('one', 'Slot One')->capacity(5),
                    ])
                    ->holdOnSelect(minutes: 10)
                    ->required(),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    }

    final class E09SuiteQuizForm extends AbstractForm
    {
        public static string $capitalKey = 'paris';

        public function id(): string
        {
            return 'e09-suite-quiz';
        }

        public function configure(FormConfig $config): void
        {
            $config
                ->endpoint('/test/e09-suite-quiz', 'POST')
                ->storeSubmissions(true, referencePrefix: 'QZ')
                ->quiz(
                    passMark: 70.0,
                    feedback: QuizFeedback::Immediate,
                    reveal: AnswerReveal::AfterPass,
                    attempts: 2,
                    attemptScope: AttemptScope::User,
                    retryAfter: CarbonInterval::minutes(30),
                    resultView: QuizResultView::Detailed,
                    showPoints: true,
                );
        }

        public function schema(): array
        {
            return [
                Section::make('Geography', 'geography')->schema([
                    RadioGroup::make('capital_fr')
                        ->label('Capital of France?')
                        ->options([
                            Option::make('paris', 'Paris')->correct(),
                            Option::make('lyon', 'Lyon'),
                            Option::make('nice', 'Nice'),
                        ])
                        ->correct(self::$capitalKey)
                        ->points(2.0)
                        ->penalty(0.5)
                        ->feedback(correct: 'SECRET_FEEDBACK_PARIS_OK', incorrect: 'SECRET_FEEDBACK_PARIS_BAD')
                        ->explanation('SECRET_EXPLANATION_987'),
                    CheckboxGroup::make('eu_members')
                        ->label('EU Members')
                        ->options([
                            Option::make('fr', 'France'),
                            Option::make('de', 'Germany'),
                            Option::make('no', 'Norway'),
                        ])
                        ->correct(['fr', 'de'])
                        ->points(4.0)
                        ->scoring(MultiChoiceScoring::PartialCredit),
                ]),
                QuestionPool::make('bonus')->heading('Bonus')->draw(1)->schema([
                    RadioGroup::make('b1')
                        ->label('Bonus 1')
                        ->options(['a' => 'A', 'b' => 'B'])
                        ->correct('a')
                        ->points(2.0),
                    RadioGroup::make('b2')
                        ->label('Bonus 2')
                        ->options(['a' => 'A', 'b' => 'B'])
                        ->correct('b')
                        ->points(2.0),
                ]),
            ];
        }

        public function handle(mixed $data): mixed
        {
            $result = $this->quizResult();

            return FormSubmissionResult::showQuizResult(
                quizResult: $result !== null ? $result->toArray() : [],
                message: 'Quiz graded.',
            );
        }
    }

    final class E09SuiteBotQuizForm extends AbstractForm
    {
        public function id(): string
        {
            return 'e09-suite-bot-quiz';
        }

        public function configure(FormConfig $config): void
        {
            $config
                ->endpoint('/test/e09-suite-bot-quiz', 'POST')
                ->quiz(
                    passMark: 50.0,
                    feedback: QuizFeedback::AfterSubmit,
                    attempts: 3,
                    attemptScope: AttemptScope::Session,
                )
                ->botDetection(static function (BotDetectionStack $stack): void {
                    $stack->use('fake_verify');
                });
        }

        public function schema(): array
        {
            return [
                RadioGroup::make('q1')
                    ->label('Question 1')
                    ->options(['a' => 'A', 'b' => 'B'])
                    ->correct('a')
                    ->points(1.0),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    }

    final class E09SuiteTimedForm extends AbstractForm
    {
        public static TimerExpiry $expiryMode = TimerExpiry::AutoSubmit;

        public function id(): string
        {
            return 'e09-suite-timed';
        }

        public function configure(FormConfig $config): void
        {
            $config
                ->endpoint('/test/e09-suite-timed', 'POST')
                ->storeSubmissions(true, referencePrefix: 'TM')
                ->timeLimit(
                    minutes: 10,
                    startOn: TimerStart::StartButton,
                    onExpire: self::$expiryMode,
                    grace: 30,
                    warnAt: [300, 60],
                    essential: false,
                    extendable: TimerExtension::by(minutes: 5, times: 10, promptSeconds: 25),
                    pausable: TimerPause::manual(maxPauses: 1, maxTotalMinutes: 5),
                );
        }

        public function schema(): array
        {
            return [
                Step::make('part1', 'Part 1')
                    ->timeLimit(minutes: 5, onExpire: TimerExpiry::LockAndAdvance, warnAt: [60])
                    ->schema([
                        TextInput::make('reading')->label('Reading')->required(),
                    ]),
                Step::make('part2', 'Part 2')
                    ->schema([
                        TextInput::make('essay')->label('Essay')->required(),
                        NumberInput::make('score_guess')->label('Guess')->min(1)->max(10),
                    ]),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return FormSubmissionResult::stayAndRehydrate(message: 'Submitted.');
        }
    }

    final class E09SuiteLintForm extends AbstractForm
    {
        public function id(): string
        {
            return 'e09-suite-lint';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/test/e09-suite-lint', 'POST');
        }

        public function schema(): array
        {
            return [
                Step::make('step_a', 'Step A')
                    ->jumpToStep('step_b', ['op' => 'equals', 'field' => 'flag', 'value' => 'yes'])
                    ->schema([
                        TextInput::make('flag')->label('Flag'),
                    ]),
                Step::make('step_b', 'Step B')->schema([
                    Section::make('Shuffled', 'shuffled_sec')->shuffleChildren()->schema([
                        RadioGroup::make('single_excl')
                            ->label('Single exclusive')
                            ->options(['a' => 'A', 'none' => 'None'])
                            ->exclusiveOptions(['none']),
                        RadioGroup::make('collision')
                            ->label('Collision')
                            ->options(['__other__' => 'Already taken', 'a' => 'A'])
                            ->allowOther(value: '__other__', path: 'collision_other'),
                        Combobox::make('combo_other')
                            ->label('Combo other')
                            ->options(['x' => 'X'])
                            ->allowCustom()
                            ->allowOther(),
                        CheckboxGroup::make('remote_shuffle')
                            ->label('Remote shuffle')
                            ->remoteOptions(E09SuiteRemoteProvider::class)
                            ->shuffleOptions(),
                        CheckboxGroup::make('bad_pin')
                            ->label('Bad pin')
                            ->options(['a' => 'A', 'b' => 'B'])
                            ->shuffleOptions(pin: ['missing_value']),
                        QuestionPool::make('tiny_pool')->draw(3)->schema([
                            TextInput::make('only_one')->label('Only one'),
                        ]),
                    ]),
                ]),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    function e09IssueToken(
        string $formClass,
        string $formKey,
        string $ownerKey,
        array $overrides = [],
    ): string {
        $now = CarbonImmutable::now('UTC')->getTimestamp();

        $payload = new ContextTokenPayload(
            v: 1,
            purpose: is_string($overrides['purpose'] ?? null) ? $overrides['purpose'] : 'form',
            formClass: $formClass,
            formId: $formKey,
            version: is_int($overrides['version'] ?? null) ? $overrides['version'] : 1,
            subjectType: null,
            subjectId: null,
            tenantId: $overrides['tenantId'] ?? null,
            ownerKey: $ownerKey,
            idempotencyKey: is_string($overrides['idempotencyKey'] ?? null) ? $overrides['idempotencyKey'] : (string) Str::ulid(),
            optimisticLockHash: null,
            allowedProviders: [],
            allowedUploads: [],
            issuedAt: $now,
            expiresAt: $now + 3600,
            meta: is_array($overrides['meta'] ?? null) ? $overrides['meta'] : [],
            seed: is_string($overrides['seed'] ?? null) ? $overrides['seed'] : null,
            attemptId: is_string($overrides['attemptId'] ?? null) ? $overrides['attemptId'] : null,
        );

        return ContextSigner::issue($payload);
    }

    function e09ReadZipJson(string $zipPath, string $entryName): string
    {
        $zip = new ZipArchive;
        $opened = $zip->open($zipPath);
        if ($opened !== true) {
            return '';
        }

        $content = $zip->getFromName($entryName);
        $zip->close();

        return is_string($content) ? $content : '';
    }

    afterEach(function (): void {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        Cache::store('array')->flush();
        app(CapacityManager::class)->clearFake();
        E09SuiteRemoteProvider::$validatedBatches = [];
        E09SuiteCapacityForm::$throwInHandle = false;
        E09SuiteQuizForm::$capitalKey = 'paris';
        E09SuiteTimedForm::$expiryMode = TimerExpiry::AutoSubmit;
    });

    // -------------------------------------------------------------------------
    // 1. Option::make(), companion allowOther, exclusiveOptions, ChoiceMigration, 4A BC
    // -------------------------------------------------------------------------

    it('builds Option metadata from backed enums and strips server-only flags from JSON', function (): void {
        $fromEnum = Option::make(E09SuiteChannel::Podcast);
        expect($fromEnum->getValue())->toBe('podcast')
            ->and($fromEnum->getLabel())->toBe('Podcast Episode')
            ->and($fromEnum->getDescription())->toBe('Heard via podcast')
            ->and($fromEnum->getIcon())->toBe('headphones')
            ->and($fromEnum->getColor())->toBe('purple');

        $option = Option::make('am', 'Morning')
            ->description('09:00 start')
            ->group('Day 1')
            ->icon('sun')
            ->color('amber')
            ->meta(['room' => 'A'])
            ->disabled()
            ->exclusive()
            ->capacity(30)
            ->correct()
            ->pinned()
            ->tag('easy', 'geo');

        expect($option->isExclusive())->toBeTrue()
            ->and($option->getCapacity())->toBe(30)
            ->and($option->isCorrect())->toBeTrue()
            ->and($option->isPinned())->toBeTrue()
            ->and($option->getTags())->toBe(['easy', 'geo']);

        $serialized = $option->toArray();
        expect($serialized)->not->toHaveKeys(['correct', 'capacity', 'exclusive', 'pinned', 'tags'])
            ->and($serialized['value'])->toBe('am')
            ->and($serialized['label'])->toBe('Morning')
            ->and($serialized['description'])->toBe('09:00 start')
            ->and($serialized['group'])->toBe('Day 1')
            ->and($serialized['disabled'])->toBeTrue();

        expect(static fn (): Option => Option::make('bad', 'Bad')->capacity(-1))
            ->toThrow(InvalidArgumentException::class);
    });

    it('validates companion allowOther, inherits privacy flags, enforces exclusivity, and keeps Wave 4A inline BC', function (): void {
        $validator = app(FormValidator::class);

        $referral = RadioGroup::make('referral')
            ->label('Referral')
            ->options(['search' => 'Search', 'friend' => 'Friend'])
            ->pii(PiiCategory::Name)
            ->encrypted()
            ->redacted()
            ->allowOther(
                label: 'Other source',
                value: '__other__',
                path: 'referral_other',
                inputLabel: 'Tell us where',
                maxLength: 20,
                required: true,
                placeholder: null,
            )
            ->otherValidationMessages(['required' => 'Tell us where you heard about us.']);

        $companion = $referral->buildOtherCompanionField();
        expect($companion)->not->toBeNull()
            ->and($companion?->isEncrypted())->toBeTrue()
            ->and($companion?->isRedacted())->toBeTrue()
            ->and($companion?->getPiiCategories())->toBe([PiiCategory::Name]);

        $missingCompanion = $validator->validate([$referral], ['referral' => '__other__', 'referral_other' => '   '], 'e09-other');
        expect($missingCompanion['valid'])->toBeFalse()
            ->and($missingCompanion['errors']['referral_other'] ?? [])->toContain('Tell us where you heard about us.');

        $tooLong = $validator->validate([$referral], ['referral' => '__other__', 'referral_other' => str_repeat('x', 21)], 'e09-other');
        expect($tooLong['valid'])->toBeFalse()
            ->and($tooLong['errors'])->toHaveKey('referral_other');

        $validOther = $validator->validate([$referral], ['referral' => '__other__', 'referral_other' => 'Podcast'], 'e09-other');
        expect($validOther['valid'])->toBeTrue()
            ->and($validOther['data']['referral'])->toBe('__other__')
            ->and($validOther['data']['referral_other'])->toBe('Podcast');

        // E09 §1 normative rule: companion submitted without sentinel must be silently cleared to null.
        $tamperedCompanion = $validator->validate([$referral], ['referral' => 'search', 'referral_other' => 'Stale value'], 'e09-other');
        expect($tamperedCompanion['valid'])->toBeTrue()
            ->and($tamperedCompanion['data']['referral_other'] ?? null)->toBeNull();

        $dietary = CheckboxGroup::make('dietary')
            ->label('Dietary')
            ->options([
                Option::make('vegetarian', 'Vegetarian'),
                Option::make('vegan', 'Vegan'),
                Option::make('none', 'None')->exclusive(),
            ])
            ->exclusiveOptions(['prefer_not'])
            ->allowOther(path: 'dietary_other', required: false);

        expect($validator->validate([$dietary], ['dietary' => ['none', 'vegan']], 'e09-excl')['valid'])->toBeFalse();
        expect($validator->validate([$dietary], ['dietary' => ['none', 'prefer_not']], 'e09-excl')['valid'])->toBeFalse();
        expect($validator->validate([$dietary], ['dietary' => ['none']], 'e09-excl')['valid'])->toBeTrue();

        // Remote provider validateValues() must never receive the Other sentinel.
        $remote = MultiSelect::make('tags')
            ->label('Tags')
            ->remoteOptions(E09SuiteRemoteProvider::class)
            ->allowOther(value: '__other__', path: 'tags_other', required: false);

        $remoteResult = $validator->validate([$remote], ['tags' => ['alpha', '__other__'], 'tags_other' => 'Custom'], 'e09-remote');
        expect($remoteResult['valid'])->toBeTrue()
            ->and(E09SuiteRemoteProvider::$validatedBatches)->toHaveCount(1)
            ->and(E09SuiteRemoteProvider::$validatedBatches[0])->toBe(['alpha']);

        // Wave 4A inline { value, other } backwards compatibility stays intact.
        $inline = RadioGroup::make('legacy_source')
            ->label('Source')
            ->options(['web' => 'Web', 'tv' => 'TV'])
            ->allowOther(true, 'Other', 'Please specify...');

        expect($inline->isCompanionOtherEnabled())->toBeFalse();
        $inlineResult = $validator->validate([$inline], ['legacy_source' => ['value' => '__other__', 'other' => 'Radio']], 'e09-inline');
        expect($inlineResult['valid'])->toBeTrue()
            ->and($inlineResult['data']['legacy_source'])->toBe(['value' => '__other__', 'other' => 'Radio']);
    });

    it('migrates legacy draft values via ChoiceMigration::moveUnknownToOther()', function (): void {
        $single = ChoiceMigration::moveUnknownToOther(
            ['referral' => 'Billboard'],
            'referral',
            ['search', 'friend'],
        );
        expect($single)->toBe(['referral' => '__other__', 'referral_other' => 'Billboard']);

        $multi = ChoiceMigration::moveUnknownToOther(
            ['dietary' => ['vegan', 'Raw food', '__other__', 'Paleo'], 'custom_other' => 'Existing'],
            'dietary',
            ['vegan', 'vegetarian'],
            otherPath: 'custom_other',
        );
        expect($multi['dietary'])->toBe(['vegan', '__other__'])
            ->and($multi['custom_other'])->toBe('Existing, Raw food, Paleo');

        $inline = ChoiceMigration::moveUnknownToOther(
            ['referral' => ['value' => '__other__', 'other' => 'Newsletter']],
            'referral',
            ['search', 'friend'],
        );
        expect($inline)->toBe(['referral' => '__other__', 'referral_other' => 'Newsletter']);

        $empty = ChoiceMigration::moveUnknownToOther(['referral' => ''], 'referral', ['search']);
        expect($empty)->toBe(['referral' => '']);
    });

    it('reports E09 lint diagnostics for exclusive, sentinel, other, shuffle, pin, and pool errors', function (): void {
        $result = app(FormLinter::class)->lint(new E09SuiteLintForm, 'e09-suite-lint');
        $rules = array_column($result['diagnostics'], 'rule');

        expect($result['ok'])->toBeFalse()
            ->and($rules)->toContain('E_EXCLUSIVE_SINGLE')
            ->and($rules)->toContain('E_SENTINEL_COLLISION')
            ->and($rules)->toContain('E_OTHER_UNSUPPORTED')
            ->and($rules)->toContain('E_SHUFFLE_REMOTE')
            ->and($rules)->toContain('E_PIN_UNKNOWN')
            ->and($rules)->toContain('E_POOL_TOO_SMALL')
            ->and($rules)->toContain('E_SHUFFLE_LOGIC_JUMP');
    });

    // -------------------------------------------------------------------------
    // 2. Capacity: fake/DB stores, invariant, rollback, waitlist, HTTP, privacy
    // -------------------------------------------------------------------------

    it('maintains confirmed + held <= capacity invariant on FakeCapacityStore', function (): void {
        $store = new FakeCapacityStore;
        $pool = new PoolKey('fake-pool');
        $store->seed($pool, 'am', 2);

        $c1 = ClaimantRef::forSession('owner-1', 'idem-1', 'session');
        $c2 = ClaimantRef::forSession('owner-2', 'idem-2', 'session');
        $c3 = ClaimantRef::forSession('owner-3', 'idem-3', 'session');

        $hold = $store->hold($pool, 'am', 1, $c1, CarbonImmutable::now('UTC')->addMinutes(10));
        $snap = $store->snapshot($pool, ['am'])['am'];
        expect($snap->confirmed + $snap->held)->toBeLessThanOrEqual(2)
            ->and($snap->held)->toBe(1)
            ->and($snap->remaining)->toBe(1);

        $confirmed1 = $store->confirm($pool, 'am', 1, $c1, $hold->holdToken);
        $store->confirm($pool, 'am', 1, $c2);
        $snapFull = $store->snapshot($pool, ['am'])['am'];
        expect($snapFull->confirmed)->toBe(2)
            ->and($snapFull->held)->toBe(0)
            ->and($snapFull->remaining)->toBe(0)
            ->and($snapFull->state)->toBe(CapacityState::Full);

        expect(static fn () => $store->confirm($pool, 'am', 1, $c3))
            ->toThrow(CapacityExhaustedException::class);

        $waitlisted = $store->waitlist($pool, 'am', 1, $c3);
        expect($waitlisted->status)->toBe('waitlisted')
            ->and($store->snapshot($pool, ['am'])['am']->waitlisted)->toBe(1);

        $store->release($confirmed1->id, 'rejected');
        $afterPromote = $store->snapshot($pool, ['am'])['am'];
        expect($afterPromote->confirmed)->toBe(2)
            ->and($afterPromote->waitlisted)->toBe(0)
            ->and($afterPromote->confirmed + $afterPromote->held)->toBeLessThanOrEqual(2);
    });

    it('claims multi-option pools in ascending id order, promotes waitlist on events, and runs release command', function (): void {
        Event::fake([CapacityWaitlistPromoted::class]);
        /** @var DatabaseCapacityStore $store */
        $store = app(CapacityManager::class)->driver('database');
        $pool = new PoolKey('multi-pool');
        $store->syncCapacities($pool, ['opt_a' => 1, 'opt_b' => 1]);

        $claimant = ClaimantRef::forSession('user:1', 'idem-multi', 'sessions');
        // Pass in reverse order to exercise ascending pool-id sort.
        $claims = $store->confirmMany([
            ['pool' => $pool, 'value' => 'opt_b', 'quantity' => 1],
            ['pool' => $pool, 'value' => 'opt_a', 'quantity' => 1],
        ], $claimant);

        expect($claims)->toHaveCount(2)
            ->and($store->snapshot($pool, ['opt_a'])['opt_a']->confirmed)->toBe(1)
            ->and($store->snapshot($pool, ['opt_b'])['opt_b']->confirmed)->toBe(1);

        // Waitlist on opt_a, then release via SubmissionDeleted -> auto-promote.
        $submission = FormSubmission::factory()->forForm('e09-suite-capacity')->create();
        $subClaim = FormCapacityClaim::query()->where('id', $claims[0]->id)->firstOrFail();
        $subClaim->update(['submission_id' => $submission->id]);

        $waiter = ClaimantRef::forSession('user:2', 'idem-wait', 'sessions');
        $store->waitlist($pool, 'opt_a', 1, $waiter);

        $listener = new ReleaseCapacityOnSubmissionStatus(app(CapacityService::class), config());
        $listener->handle(new SubmissionDeleted($submission));

        expect($subClaim->fresh()?->status)->toBe('released')
            ->and($subClaim->fresh()?->release_reason)->toBe('deleted')
            ->and($store->snapshot($pool, ['opt_a'])['opt_a']->waitlisted)->toBe(0);
        Event::assertDispatched(CapacityWaitlistPromoted::class);

        // Test duck-typed SubmissionRejected and SubmissionWithdrawn release reasons.
        $subB = FormSubmission::factory()->forForm('e09-suite-capacity')->create();
        $claimB = FormCapacityClaim::query()->where('id', $claims[1]->id)->firstOrFail();
        $claimB->update(['submission_id' => $subB->id]);
        $listener->handle(new SubmissionRejected($subB));
        expect($claimB->fresh()?->release_reason)->toBe('rejected');

        $poolC = new PoolKey('withdraw-pool');
        $store->syncCapacities($poolC, ['slot' => 1]);
        $subC = FormSubmission::factory()->forForm('e09-suite-capacity')->create();
        $claimC = $store->confirm($poolC, 'slot', 1, ClaimantRef::forSubmission($subC->id));
        $listener->handle(new SubmissionWithdrawn($subC));
        expect(FormCapacityClaim::query()->find($claimC->id)?->release_reason)->toBe('withdrawn');

        // Expired hold command release.
        $poolH = new PoolKey('hold-pool');
        $store->syncCapacities($poolH, ['seat' => 1]);
        $store->hold($poolH, 'seat', 1, ClaimantRef::forSession('user:3', 'idem-hold', 'seat'), CarbonImmutable::now('UTC')->subMinute());
        expect(Artisan::call('form-builder:release-capacity-holds'))->toBe(Command::SUCCESS)
            ->and($store->snapshot($poolH, ['seat'])['seat']->held)->toBe(0);
    });

    it('rolls back DB capacity claims when AbstractForm handle() throws', function (): void {
        FormBuilder::register(E09SuiteCapacityForm::class);
        E09SuiteCapacityForm::$throwInHandle = true;

        $user = TestUser::query()->create(['name' => 'Cap User', 'email' => 'cap-rollback@example.com']);
        $token = e09IssueToken(E09SuiteCapacityForm::class, 'e09-suite-capacity', 'user:'.$user->id);

        $request = Request::create('/test/e09-suite-capacity', 'POST', [
            'contextToken' => $token,
            'session' => 'am',
        ]);
        $request->setUserResolver(static fn (): TestUser => $user);

        expect(static fn () => E09SuiteCapacityForm::make()->submit($request))
            ->toThrow(RuntimeException::class);

        $poolRow = FormCapacityPool::query()
            ->where('pool_key', 'e09-suite-pool')
            ->where('option_value', 'am')
            ->first();

        expect((int) ($poolRow?->confirmed_count ?? 0))->toBe(0)
            ->and(FormCapacityClaim::query()->whereNotNull('active')->count())->toBe(0);
    });

    it('serves GET /capacity threshold masking, POST /capacity/holds (201/409/bot), and identical 404 DELETE', function (): void {
        FormBuilder::register(E09SuiteCapacityForm::class);
        FormBuilder::register(E09SuiteBotCapacityForm::class);
        config()->set('form-builder.bot_detection.detectors.fake_verify', ['driver' => 'fake']);

        $userA = TestUser::query()->create(['name' => 'User A', 'email' => 'cap-a@example.com']);
        $userB = TestUser::query()->create(['name' => 'User B', 'email' => 'cap-b@example.com']);
        $tokenA = e09IssueToken(E09SuiteCapacityForm::class, 'e09-suite-capacity', 'user:'.$userA->id);
        $tokenB = e09IssueToken(E09SuiteCapacityForm::class, 'e09-suite-capacity', 'user:'.$userB->id);

        // GET /capacity masks remaining above threshold (pm=10 > 5 => null) and exposes <= threshold (am=2 => 2).
        $indexRes = $this->actingAs($userA)
            ->withHeader('X-Form-Context-Token', $tokenA)
            ->getJson(route('form-builder.capacity.index', ['formKey' => 'e09-suite-capacity']));

        $indexRes->assertOk()
            ->assertHeader('X-Form-Server-Time')
            ->assertJsonPath('fields.session.am.remaining', 2)
            ->assertJsonPath('fields.session.pm.remaining', null);

        // POST /capacity/holds -> 201
        $holdRes = $this->actingAs($userA)
            ->withHeader('X-Form-Context-Token', $tokenA)
            ->postJson(route('form-builder.capacity.holds.store', ['formKey' => 'e09-suite-capacity']), [
                'field' => 'session',
                'value' => 'am',
                'quantity' => 1,
            ]);
        $holdRes->assertStatus(201)->assertJsonStructure(['holdToken', 'expiresAt', 'field', 'value', 'state', 'remaining']);
        $holdToken = (string) $holdRes->json('holdToken');

        // Fill remaining seat and verify 409 capacity_full.
        $store = app(CapacityManager::class)->driver('database');
        $store->confirm(new PoolKey('e09-suite-pool'), 'am', 1, ClaimantRef::forSession('user:seed', 'seed', 'session'));
        $fullRes = $this->actingAs($userB)
            ->withHeader('X-Form-Context-Token', $tokenB)
            ->postJson(route('form-builder.capacity.holds.store', ['formKey' => 'e09-suite-capacity']), [
                'field' => 'session',
                'value' => 'am',
                'quantity' => 1,
            ]);
        $fullRes->assertStatus(409)
            ->assertJsonPath('code', FormErrorCode::CapacityFull->value)
            ->assertJsonPath('waitlist', true);

        // Foreign DELETE and unknown DELETE return identical 404 body.
        $foreignDelete = $this->actingAs($userB)
            ->withHeader('X-Form-Context-Token', $tokenB)
            ->deleteJson(route('form-builder.capacity.holds.destroy', ['formKey' => 'e09-suite-capacity', 'holdToken' => $holdToken]));
        $unknownDelete = $this->actingAs($userB)
            ->withHeader('X-Form-Context-Token', $tokenB)
            ->deleteJson(route('form-builder.capacity.holds.destroy', ['formKey' => 'e09-suite-capacity', 'holdToken' => 'nonexistent-token']));

        $foreignDelete->assertStatus(404);
        $unknownDelete->assertStatus(404);
        expect($foreignDelete->getContent())->toBe($unknownDelete->getContent());

        // Owner DELETE -> 204.
        $this->actingAs($userA)
            ->withHeader('X-Form-Context-Token', $tokenA)
            ->deleteJson(route('form-builder.capacity.holds.destroy', ['formKey' => 'e09-suite-capacity', 'holdToken' => $holdToken]))
            ->assertStatus(204);

        // Bot-protected capacity_hold requires clearance (default mode: clearance).
        $botToken = e09IssueToken(E09SuiteBotCapacityForm::class, 'e09-suite-bot-capacity', 'user:'.$userA->id);
        $this->actingAs($userA)
            ->withHeader('X-Form-Context-Token', $botToken)
            ->postJson(route('form-builder.capacity.holds.store', ['formKey' => 'e09-suite-bot-capacity']), [
                'field' => 'slot',
                'value' => 'one',
            ])
            ->assertStatus(428)
            ->assertJsonPath('code', FormErrorCode::BotClearanceRequired->value);
    });

    it('releases active claims with release_reason=erased via CapacityClaimsPrivacyResource', function (): void {
        expect(Privacy::retainableResources())->toHaveKey(CapacityClaimsPrivacyResource::RESOURCE_NAME)
            ->and(Privacy::subjectResources())->toHaveKey(CapacityClaimsPrivacyResource::RESOURCE_NAME);

        $store = app(CapacityManager::class)->driver('database');
        $pool = new PoolKey('privacy-cap-pool');
        $store->syncCapacities($pool, ['seat' => 1]);
        $claim = $store->confirm($pool, 'seat', 1, ClaimantRef::forSession('user:42', 'idem-42', 'seat'));
        $model = FormCapacityClaim::query()->findOrFail($claim->id);

        $resource = new CapacityClaimsPrivacyResource;
        expect($resource->candidates(RetentionPolicy::days(0), CarbonImmutable::now('UTC'), null)->count())->toBe(0);

        $resource->anonymise($model, AnonymisationPlan::make(Anonymiser::null()));
        $refreshed = $model->fresh();
        expect($refreshed)->not->toBeNull()
            ->and($refreshed?->status)->toBe('released')
            ->and($refreshed?->active)->toBeNull()
            ->and($refreshed?->release_reason)->toBe('erased')
            ->and($refreshed?->claimant_ref)->toStartWith('erased:')
            ->and($refreshed?->hold_token)->toBeNull();

        $writer = new DsrExportWriter(encrypt: false);
        $resource->export(new PrivacyRecordRef('form_capacity_claims', $model->id, 'subject', []), $writer);
        $exportPath = 'exports/e09-capacity-'.Str::ulid().'.zip';
        $writer->finish('local', $exportPath);
        try {
            $json = e09ReadZipJson(Storage::disk('local')->path($exportPath), "capacity_claims/{$model->id}.json");
            expect($json)->not->toBe('')
                ->and($json)->not->toContain('hold_token')
                ->and($json)->not->toContain('claimant_ref');
        } finally {
            Storage::disk('local')->delete($exportPath);
        }

        // SubjectDataErased listener path also releases with reason=erased.
        $sub = FormSubmission::factory()->forForm('e09-suite-capacity')->create();
        $claim2 = $store->confirm($pool, 'seat', 1, ClaimantRef::forSubmission($sub->id));
        (new ReleaseCapacityOnSubmissionStatus(app(CapacityService::class), config()))
            ->handle(new SubjectDataErased('req-1', [], [$sub->id], 0, null));
        expect(FormCapacityClaim::query()->find($claim2->id)?->release_reason)->toBe('erased');
    });

    // -------------------------------------------------------------------------
    // 3. Quiz: scoring modes, $quiz.*, E_SERVER_ONLY, pool, leak guard, HTTP, commands, archive, privacy
    // -------------------------------------------------------------------------

    it('grades all quiz scoring modes, custom graders, unanswered, and ungraded items accurately', function (): void {
        $grader = app(QuizGrader::class);
        $ctx = new QuestionContext('q', 'quiz-form', 'att-1', [], new QuestionKey);

        // Multi-choice AllOrNothing
        $allOrNothing = new QuestionKey(correct: ['a', 'b'], points: 4.0, penalty: 1.0, multiChoiceScoring: MultiChoiceScoring::AllOrNothing);
        expect($grader->gradeQuestion(['a', 'b'], $allOrNothing, $ctx, kind: 'multi')->awarded)->toBe(4.0)
            ->and($grader->gradeQuestion(['a'], $allOrNothing, $ctx, kind: 'multi')->awarded)->toBe(0.0)
            ->and($grader->gradeQuestion(['a'], $allOrNothing, $ctx, allowNegative: true, kind: 'multi')->awarded)->toBe(-1.0);

        // Multi-choice PartialCredit: 4 * max(0, (1 - 0) / 2) = 2.0
        $partial = new QuestionKey(correct: ['a', 'b'], points: 4.0, multiChoiceScoring: MultiChoiceScoring::PartialCredit);
        $partialGrade = $grader->gradeQuestion(['a'], $partial, $ctx, kind: 'multi');
        expect($partialGrade->awarded)->toBe(2.0)->and($partialGrade->outcome)->toBe(QuizOutcome::Partial);

        // Multi-choice PerOption: +2 per right, -2 per wrong, floored at 0
        $perOption = new QuestionKey(correct: ['a', 'b'], points: 4.0, multiChoiceScoring: MultiChoiceScoring::PerOption);
        expect($grader->gradeQuestion(['a', 'c'], $perOption, $ctx, kind: 'multi')->awarded)->toBe(0.0)
            ->and($grader->gradeQuestion(['a', 'b'], $perOption, $ctx, kind: 'multi')->outcome)->toBe(QuizOutcome::Correct);

        // Numeric tolerance
        $numeric = new QuestionKey(correct: 8849, points: 2.0, match: AnswerMatch::numeric(tolerance: 10));
        expect($grader->gradeQuestion('8840', $numeric, $ctx)->awarded)->toBe(2.0)
            ->and($grader->gradeQuestion(8865, $numeric, $ctx)->awarded)->toBe(0.0);

        // Case-insensitive + whitespace squish
        $ci = new QuestionKey(correct: ['Pacific Ocean'], points: 2.0, match: AnswerMatch::caseInsensitive());
        expect($grader->gradeQuestion('  pacific   ocean  ', $ci, $ctx)->outcome)->toBe(QuizOutcome::Correct);

        // PortableRegex
        $regex = new QuestionKey(correct: 'ignored', points: 2.0, match: AnswerMatch::regex('^E=mc\^?2$', 'i'));
        expect($grader->gradeQuestion('e=mc^2', $regex, $ctx)->outcome)->toBe(QuizOutcome::Correct)
            ->and($grader->gradeQuestion('F=ma', $regex, $ctx)->outcome)->toBe(QuizOutcome::Incorrect);

        // Ranking ExactOrder and PerPosition
        $rankExact = new QuestionKey(correct: ['a', 'b', 'c'], points: 3.0, rankingScoring: RankingScoring::ExactOrder);
        expect($grader->gradeQuestion(['a', 'c', 'b'], $rankExact, $ctx, kind: 'ranking')->awarded)->toBe(0.0);
        $rankPos = new QuestionKey(correct: ['a', 'b', 'c'], points: 3.0, rankingScoring: RankingScoring::PerPosition);
        $rankGrade = $grader->gradeQuestion(['a', 'c', 'b'], $rankPos, $ctx, kind: 'ranking');
        expect($rankGrade->awarded)->toBe(1.0)->and($rankGrade->outcome)->toBe(QuizOutcome::Partial);

        // Matrix scoring (missing row scores 0)
        $matrixKey = new QuestionKey(correct: ['r1' => 'x', 'r2' => 'y'], points: 4.0);
        $matrixGrade = $grader->gradeQuestion(['r1' => 'x'], $matrixKey, $ctx, kind: 'matrix');
        expect($matrixGrade->awarded)->toBe(2.0)->and($matrixGrade->outcome)->toBe(QuizOutcome::Partial);

        // Custom grader
        $customKey = new QuestionKey(points: 4.0, grader: E09SuiteCustomGrader::class);
        expect($grader->gradeQuestion('The mitochondria is the powerhouse', $customKey, $ctx)->awarded)->toBe(3.0);

        // Unanswered (no penalty) and ungraded
        expect($grader->gradeQuestion('', $allOrNothing, $ctx, allowNegative: true)->awarded)->toBe(0.0)
            ->and($grader->gradeQuestion('   ', $allOrNothing, $ctx)->outcome)->toBe(QuizOutcome::Unanswered)
            ->and($grader->gradeQuestion('anything', new QuestionKey(points: 5.0, ungraded: true), $ctx)->max)->toBe(0.0);
    });

    it('evaluates $quiz.* formula namespace server-side and rejects it on client with E_SERVER_ONLY', function (): void {
        expect(Engine::SERVER_ONLY_NAMESPACES)->toContain('quiz');

        try {
            app(FormulaEvaluator::class)->evaluateV2('$quiz.raw', new EvaluationContext(allowServerOnly: false));
            test()->fail('Expected FormulaException with E_SERVER_ONLY.');
        } catch (FormulaException $exception) {
            expect($exception->parityErrorCode)->toBe('E_SERVER_ONLY');
        }

        $grader = app(QuizGrader::class);
        $config = new QuizConfig(
            passMark: 70.0,
            scoreFormula: 'round(($quiz.section.part_a.raw / $quiz.section.part_a.max) * 40 + ($quiz.section.part_b.raw / $quiz.section.part_b.max) * 60, 1)',
        );
        $scored = $grader->score([
            ['path' => 'q1', 'section' => 'part_a', 'grade' => Grade::of(2.0, 4.0, QuizOutcome::Partial), 'answered' => true],
            ['path' => 'q2', 'section' => 'part_b', 'grade' => Grade::of(6.0, 6.0, QuizOutcome::Correct), 'answered' => true],
        ], $config, 'weighted-quiz', 'att-1');

        expect($scored['percent'])->toBe(80.0)
            ->and($scored['passed'])->toBeTrue()
            ->and($scored['metrics']['answered'])->toBe(2)
            ->and($scored['metrics']['count'])->toBe(2)
            ->and($scored['metrics']['section']['part_a'])->toBe(['raw' => 2.0, 'max' => 4.0]);
    });

    it('draws QuestionPool deterministically per seed, throws E_POOL_TOO_SMALL, and leaks zero quiz secrets in schema', function (): void {
        $pool = QuestionPool::make('pool')->draw(['easy' => 1, 'hard' => 1])->schema([
            RadioGroup::make('e1')->tag('easy')->options(['a' => 'A'])->correct('a'),
            RadioGroup::make('e2')->tag('easy')->options(['a' => 'A'])->correct('a'),
            RadioGroup::make('h1')->tag('hard')->options(['a' => 'A'])->correct('a'),
            RadioGroup::make('h2')->tag('hard')->options(['a' => 'A'])->correct('a'),
        ]);
        $drawer = new QuestionPoolDrawer;
        $first = $drawer->extractPaths($drawer->draw($pool, 42));
        $second = $drawer->extractPaths($drawer->draw($pool, 42));
        expect($first)->toBe($second)->toHaveCount(2);

        $tooSmall = QuestionPool::make('small')->draw(['easy' => 3])->schema([
            RadioGroup::make('e1')->tag('easy')->options(['a' => 'A'])->correct('a'),
        ]);
        expect(static fn () => $drawer->draw($tooSmall, 42))
            ->toThrow(InvalidSchemaDefinitionException::class);

        E09SuiteQuizForm::test()->assertSchemaOmitsQuizSecrets();
        $quizRequest = Request::create('/quiz', 'GET');
        $quizSession = new Store('test', new ArraySessionHandler(120), 'sess_e09_quiz_pool');
        $quizSession->start();
        $quizRequest->setLaravelSession($quizSession);
        $json = json_encode(E09SuiteQuizForm::make()->toInertiaProps($quizRequest)['schema'] ?? [], JSON_THROW_ON_ERROR);
        expect($json)->not->toContain('SECRET_FEEDBACK_PARIS_OK')
            ->and($json)->not->toContain('SECRET_FEEDBACK_PARIS_BAD')
            ->and($json)->not->toContain('SECRET_EXPLANATION_987');
    });

    it('enforces quiz HTTP endpoints, one-shot check override, attempt limits, retryAfter, result authz, commands, SchemaArchive, and privacy', function (): void {
        FormBuilder::register(E09SuiteQuizForm::class);
        FormBuilder::register(E09SuiteBotQuizForm::class);
        config()->set('form-builder.bot_detection.detectors.fake_verify', ['driver' => 'fake']);

        $owner = TestUser::query()->create(['name' => 'Quiz Owner', 'email' => 'quiz-owner@example.com']);
        $other = TestUser::query()->create(['name' => 'Other User', 'email' => 'quiz-other@example.com']);
        $reviewer = TestUser::query()->create(['name' => 'Reviewer', 'email' => 'quiz-rev@example.com']);
        Gate::define('form-builder.viewQuizResults', static fn (TestUser $user): bool => $user->id === $reviewer->id);

        $ownerToken = e09IssueToken(E09SuiteQuizForm::class, 'e09-suite-quiz', 'user:'.$owner->id);

        // Bot detection on quiz_attempt rejects request without bot token.
        $guestBotToken = e09IssueToken(E09SuiteBotQuizForm::class, 'e09-suite-bot-quiz', 'user:'.$owner->id);
        $this->actingAs($owner)
            ->withHeader('X-Form-Context-Token', $guestBotToken)
            ->postJson(route('form-builder.quiz.attempts.store', ['formKey' => 'e09-suite-bot-quiz']))
            ->assertStatus(422)
            ->assertJsonPath('code', FormErrorCode::BotCheckFailed->value);

        // Start attempt 1.
        $startRes = $this->actingAs($owner)
            ->withHeader('X-Form-Context-Token', $ownerToken)
            ->postJson(route('form-builder.quiz.attempts.store', ['formKey' => 'e09-suite-quiz']));
        $startRes->assertStatus(201)->assertJsonStructure(['attemptId', 'attemptNumber', 'contextToken', 'schema']);
        $attemptId = (string) $startRes->json('attemptId');
        $attemptToken = (string) $startRes->json('contextToken');

        // Unsubmitted result -> 409.
        $this->actingAs($owner)
            ->withHeader('X-Form-Context-Token', $attemptToken)
            ->getJson(route('form-builder.quiz.attempts.result', ['formKey' => 'e09-suite-quiz', 'attemptId' => $attemptId]))
            ->assertStatus(409);

        // Undrawn question rejected on check -> 422.
        $attempt = FormQuizAttempt::query()->findOrFail($attemptId);
        $undrawn = in_array('b1', $attempt->drawn_questions, true) ? 'b2' : 'b1';
        $this->actingAs($owner)
            ->withHeader('X-Form-Context-Token', $attemptToken)
            ->postJson(route('form-builder.quiz.check', ['formKey' => 'e09-suite-quiz']), [
                'question' => $undrawn,
                'answer' => 'a',
            ])
            ->assertStatus(422);

        // First check -> 200; second check -> 409 already_checked with original result.
        $check1 = $this->actingAs($owner)
            ->withHeader('X-Form-Context-Token', $attemptToken)
            ->postJson(route('form-builder.quiz.check', ['formKey' => 'e09-suite-quiz']), [
                'question' => 'capital_fr',
                'answer' => 'lyon',
            ]);
        $check1->assertOk()->assertJsonPath('outcome', 'incorrect');

        $check2 = $this->actingAs($owner)
            ->withHeader('X-Form-Context-Token', $attemptToken)
            ->postJson(route('form-builder.quiz.check', ['formKey' => 'e09-suite-quiz']), [
                'question' => 'capital_fr',
                'answer' => 'paris',
            ]);
        $check2->assertStatus(409)
            ->assertJsonPath('code', FormErrorCode::AlreadyChecked->value)
            ->assertJsonPath('result.outcome', 'incorrect');

        // Raw DB locked_answers must be encrypted (not plaintext 'lyon').
        $rawLocked = (string) DB::table('form_quiz_attempts')->where('id', $attemptId)->value('locked_answers');
        expect($rawLocked)->not->toContain('lyon');

        // Submit-time locked answer override beats tampered value.
        $overridden = app(QuizService::class)->applyLockedAnswers($attempt->fresh() ?? $attempt, ['capital_fr' => 'paris']);
        expect($overridden['capital_fr'])->toBe('lyon');

        // Grade attempt via QuizService (linked to submission) so result endpoint & regrade can run.
        $submission = FormSubmission::factory()->forForm('e09-suite-quiz')->create([
            'schema_hash' => $attempt->schema_hash,
            'payload' => ['capital_fr' => 'paris', 'eu_members' => ['fr', 'de']],
        ]);
        app(QuizService::class)->gradeAttempt(
            attempt: $attempt->fresh() ?? $attempt,
            config: (new E09SuiteQuizForm)->getConfig()->getQuizConfig() ?? new QuizConfig,
            values: ['capital_fr' => 'paris', 'eu_members' => ['fr', 'de']],
            keysByPath: [
                'capital_fr' => new QuestionKey(correct: 'paris', points: 2.0, feedbackIncorrect: 'SECRET_FEEDBACK_PARIS_BAD', explanation: 'SECRET_EXPLANATION_987'),
                'eu_members' => new QuestionKey(correct: ['fr', 'de'], points: 4.0, multiChoiceScoring: MultiChoiceScoring::PartialCredit),
            ],
            metaByPath: [
                'capital_fr' => ['label' => 'Capital', 'section' => 'geography', 'sectionLabel' => 'Geography', 'kind' => 'single', 'yourAnswerLabels' => ['Lyon'], 'correctAnswerLabels' => ['Paris']],
                'eu_members' => ['label' => 'EU', 'section' => 'geography', 'sectionLabel' => 'Geography', 'kind' => 'multi', 'yourAnswerLabels' => [], 'correctAnswerLabels' => []],
            ],
            submissionId: $submission->id,
        );

        // Result authz matrix: owner (200), signed URL (200), Gate reviewer (200), other user (403).
        $this->actingAs($owner)
            ->withHeader('X-Form-Context-Token', $attemptToken)
            ->getJson(route('form-builder.quiz.attempts.result', ['formKey' => 'e09-suite-quiz', 'attemptId' => $attemptId]))
            ->assertOk();

        $this->flushHeaders();
        $signedUrl = URL::temporarySignedRoute(
            'form-builder.quiz.attempts.result',
            CarbonImmutable::now('UTC')->addMinutes(10),
            ['formKey' => 'e09-suite-quiz', 'attemptId' => $attemptId],
        );
        $this->getJson($signedUrl)->assertOk();

        $this->flushHeaders();
        $this->actingAs($reviewer)
            ->getJson(route('form-builder.quiz.attempts.result', ['formKey' => 'e09-suite-quiz', 'attemptId' => $attemptId]))
            ->assertOk();

        $this->actingAs($other)
            ->getJson(route('form-builder.quiz.attempts.result', ['formKey' => 'e09-suite-quiz', 'attemptId' => $attemptId]))
            ->assertStatus(403);

        // Retry cooldown -> 409 retry_later; after cooldown attempt 2 succeeds; after 2 attempts -> 409 no_attempts_left.
        $this->actingAs($owner)
            ->withHeader('X-Form-Context-Token', $ownerToken)
            ->postJson(route('form-builder.quiz.attempts.store', ['formKey' => 'e09-suite-quiz']))
            ->assertStatus(409)
            ->assertJsonPath('code', FormErrorCode::RetryLater->value)
            ->assertJsonStructure(['retryAvailableAt']);

        Carbon::setTestNow(CarbonImmutable::now('UTC')->addMinutes(31));
        CarbonImmutable::setTestNow(CarbonImmutable::now('UTC'));
        $att2Res = $this->actingAs($owner)
            ->withHeader('X-Form-Context-Token', $ownerToken)
            ->postJson(route('form-builder.quiz.attempts.store', ['formKey' => 'e09-suite-quiz']))
            ->assertStatus(201);
        $attempt2 = FormQuizAttempt::query()->findOrFail((string) $att2Res->json('attemptId'));
        $attempt2->update(['status' => 'graded', 'submitted_at' => CarbonImmutable::now('UTC'), 'graded_at' => CarbonImmutable::now('UTC')]);

        Carbon::setTestNow(CarbonImmutable::now('UTC')->addMinutes(31));
        CarbonImmutable::setTestNow(CarbonImmutable::now('UTC'));
        // Refresh token after advancing past its 60-minute TTL.
        $ownerToken = e09IssueToken(E09SuiteQuizForm::class, 'e09-suite-quiz', 'user:'.$owner->id);
        $this->actingAs($owner)
            ->withHeader('X-Form-Context-Token', $ownerToken)
            ->postJson(route('form-builder.quiz.attempts.store', ['formKey' => 'e09-suite-quiz']))
            ->assertStatus(409)
            ->assertJsonPath('code', FormErrorCode::NoAttemptsLeft->value);

        // quiz-regrade dry-run & real run.
        Event::fake([QuizAttemptRegraded::class]);
        E09SuiteQuizForm::$capitalKey = 'lyon';
        expect(Artisan::call('form-builder:quiz-regrade', ['form' => 'e09-suite-quiz', '--attempt' => [$attemptId], '--dry-run' => true]))
            ->toBe(Command::SUCCESS);
        Event::assertNotDispatched(QuizAttemptRegraded::class);

        expect(Artisan::call('form-builder:quiz-regrade', ['form' => 'e09-suite-quiz', '--attempt' => [$attemptId]]))
            ->toBe(Command::SUCCESS);
        Event::assertDispatched(QuizAttemptRegraded::class);

        // prune-quiz-attempts marks stale in_progress attempts abandoned.
        $staleAttempt = FormQuizAttempt::query()->create([
            'scope_hash' => ScopeHash::make(null, 'e09-suite-quiz', 'stale-user', '9'),
            'form_key' => 'e09-suite-quiz',
            'form_class' => E09SuiteQuizForm::class,
            'form_version' => 1,
            'schema_hash' => $attempt->schema_hash,
            'respondent_key' => 'stale-user',
            'attempt_number' => 9,
            'seed' => 1,
            'drawn_questions' => [],
            'status' => 'in_progress',
        ]);
        DB::table('form_quiz_attempts')->where('id', $staleAttempt->id)->update([
            'updated_at' => CarbonImmutable::now('UTC')->subHours(80)->toDateTimeString(),
        ]);
        expect(Artisan::call('form-builder:prune-quiz-attempts', ['--hours' => 72]))->toBe(Command::SUCCESS)
            ->and($staleAttempt->fresh()?->status)->toBe('abandoned');

        // SchemaArchive retention guard protects form_quiz_attempts references exclusively.
        $archive = app(SchemaArchive::class);
        expect($archive->getReferenceTables())->toHaveKey('form_quiz_attempts');
        $quizOnlyHash = hash('sha256', 'e09-quiz-only-schema');
        FormQuizAttempt::query()->create([
            'scope_hash' => ScopeHash::make(null, 'e09-suite-quiz', 'archive-guard-user', '1'),
            'form_key' => 'e09-suite-quiz',
            'form_class' => E09SuiteQuizForm::class,
            'form_version' => 1,
            'schema_hash' => $quizOnlyHash,
            'respondent_key' => 'archive-guard-user',
            'attempt_number' => 1,
            'seed' => 1,
            'drawn_questions' => [],
            'status' => 'graded',
        ]);
        $oldTime = CarbonImmutable::now('UTC')->subDays(400)->toDateTimeString();
        DB::table('form_schema_versions')->insert([
            'schema_hash' => $quizOnlyHash,
            'tenant_id' => null,
            'form_key' => 'e09-suite-quiz',
            'form_class' => E09SuiteQuizForm::class,
            'form_version' => 1,
            'package_version' => 'dev',
            'format_version' => 1,
            'locale' => 'en',
            'compiled_schema' => '{"nodes":[]}',
            'size_bytes' => 12,
            'first_seen_at' => $oldTime,
            'created_at' => $oldTime,
            'updated_at' => $oldTime,
        ]);
        expect($archive->pruneUnreferenced(365))->toBe(0)
            ->and(DB::table('form_schema_versions')->where('schema_hash', $quizOnlyHash)->exists())->toBeTrue();

        // QuizAttemptsPrivacyResource anonymise nulls raw locked_answers and omits sensitive export fields.
        $privacyResource = new QuizAttemptsPrivacyResource;
        $privacyResource->anonymise($attempt->fresh() ?? $attempt, AnonymisationPlan::make(Anonymiser::null()));
        $rawRow = DB::table('form_quiz_attempts')->where('id', $attemptId)->first();
        expect($rawRow?->locked_answers)->toBeNull()
            ->and($rawRow?->respondent_id)->toBeNull()
            ->and((string) $rawRow?->respondent_key)->toStartWith('erased:');

        $writer = new DsrExportWriter(encrypt: false);
        $privacyResource->export(new PrivacyRecordRef('form_quiz_attempts', $attemptId, 'subject', []), $writer);
        $exportPath = 'exports/e09-quiz-'.Str::ulid().'.zip';
        $writer->finish('local', $exportPath);
        try {
            $json = e09ReadZipJson(Storage::disk('local')->path($exportPath), "quiz_attempts/{$attemptId}.json");
            expect($json)->not->toBe('')
                ->and($json)->not->toContain('respondent_key')
                ->and($json)->not->toContain('locked_answers');
        } finally {
            Storage::disk('local')->delete($exportPath);
        }
    });

    it('preserves 11-parameter FormSubmissionResult constructor with ShowQuizResult factory', function (): void {
        $ctor = (new ReflectionClass(FormSubmissionResult::class))->getConstructor();
        expect($ctor?->getNumberOfParameters())->toBe(11);

        $result = FormSubmissionResult::showQuizResult(['scorePercent' => 88.5, 'passed' => true], 'Done');
        expect($result->postSubmit)->toBe(PostSubmitBehavior::ShowQuizResult)
            ->and($result->receipt)->toBe(['quizResult' => ['scorePercent' => 88.5, 'passed' => true]]);
    });

    // -------------------------------------------------------------------------
    // 4. Timers: WCAG 2.2.1, grace window, auto-submit, Lock, commit-step, HTTP, commands, privacy
    // -------------------------------------------------------------------------

    it('enforces WCAG 2.2.1 TimerAccessibilityException for non-essential timers', function (): void {
        expect(static fn (): TimerConfig => new TimerConfig(minutes: 10, essential: false))
            ->toThrow(TimerAccessibilityException::class);

        expect(static fn (): TimerConfig => new TimerConfig(
            minutes: 10,
            essential: false,
            extendable: TimerExtension::by(minutes: 5, times: 9),
        ))->toThrow(TimerAccessibilityException::class);

        expect(static fn (): TimerConfig => new TimerConfig(
            minutes: 10,
            essential: false,
            extendable: TimerExtension::by(minutes: 5, times: 10, promptSeconds: 19),
        ))->toThrow(TimerAccessibilityException::class);

        expect(static fn (): TimerConfig => new TimerConfig(
            minutes: 10,
            essential: false,
            adjustable: TimerAdjust::upTo(9),
        ))->toThrow(TimerAccessibilityException::class);

        $validExtend = new TimerConfig(minutes: 10, essential: false, extendable: TimerExtension::by(5, times: 10, promptSeconds: 20));
        $validAdjust = new TimerConfig(minutes: 10, essential: false, adjustable: TimerAdjust::upTo(10));
        $validEssential = new TimerConfig(minutes: 10, essential: true);

        expect($validExtend->durationSeconds)->toBe(600)
            ->and($validAdjust->durationSeconds)->toBe(600)
            ->and($validEssential->essential)->toBeTrue();
    });

    it('enforces deadline grace (+29s ok / +31s 409), early auto-submit rejection, relaxed auto-submit, Lock 423, and commit-step override', function (): void {
        $start = CarbonImmutable::parse('2026-12-20T10:00:00Z');
        Carbon::setTestNow($start);
        CarbonImmutable::setTestNow($start);

        FormBuilder::register(E09SuiteTimedForm::class);
        $user = TestUser::query()->create(['name' => 'Timed User', 'email' => 'timed-user@example.com']);
        $timerService = app(TimerService::class);
        $ownerKey = 'user:'.$user->id;
        $sessionRef = TimerService::sessionRefFromOwnerKey($ownerKey);

        // +29s within 30s grace accepted; +31s without auto-submit header rejected with 409 timer_expired.
        $tokenGrace = e09IssueToken(E09SuiteTimedForm::class, 'e09-suite-timed', $ownerKey, ['idempotencyKey' => 'run-grace']);
        $sessionGrace = $timerService->start('e09-suite-timed', 1, $sessionRef, 'run-grace', 'form', 600, (new E09SuiteTimedForm)->getConfig()->getTimerConfig() ?? new TimerConfig(10, essential: true));

        Carbon::setTestNow($start->addSeconds(600 + 29));
        CarbonImmutable::setTestNow($start->addSeconds(600 + 29));
        $reqOk = Request::create('/test/e09-suite-timed', 'POST', [
            'contextToken' => $tokenGrace,
            'reading' => 'Read ok',
            'essay' => 'Essay ok',
        ]);
        $reqOk->headers->set('Accept', 'application/json');
        $reqOk->setUserResolver(static fn (): TestUser => $user);
        $okResponse = E09SuiteTimedForm::make()->submit($reqOk);
        expect($okResponse)->toBeInstanceOf(JsonResponse::class);
        /** @var JsonResponse $okResponse */
        $okData = $okResponse->getData(true);
        expect($okResponse->getStatusCode())->toBe(200)
            ->and($okData)->toBeArray()
            ->and(is_array($okData) ? ($okData['status'] ?? null) : null)->toBe('ok')
            ->and(is_array($okData) ? ($okData['postSubmit'] ?? null) : null)->toBe(PostSubmitBehavior::StayAndRehydrate->value)
            ->and(is_array($okData) ? ($okData['message'] ?? null) : null)->toBe('Submitted.');
        expect($sessionGrace->fresh()?->status)->toBe(TimerStatus::Submitted->value);

        Carbon::setTestNow($start);
        CarbonImmutable::setTestNow($start);
        $tokenLate = e09IssueToken(E09SuiteTimedForm::class, 'e09-suite-timed', $ownerKey, ['idempotencyKey' => 'run-late']);
        $timerService->start('e09-suite-timed', 1, $sessionRef, 'run-late', 'form', 600, (new E09SuiteTimedForm)->getConfig()->getTimerConfig() ?? new TimerConfig(10, essential: true));

        Carbon::setTestNow($start->addSeconds(600 + 31));
        CarbonImmutable::setTestNow($start->addSeconds(600 + 31));
        $reqLate = Request::create('/test/e09-suite-timed', 'POST', [
            'contextToken' => $tokenLate,
            'reading' => 'Read',
            'essay' => 'Essay',
        ]);
        $reqLate->setUserResolver(static fn (): TestUser => $user);
        try {
            E09SuiteTimedForm::make()->submit($reqLate);
            test()->fail('Expected FormBuilderException timer_expired.');
        } catch (FormBuilderException $exception) {
            expect($exception->statusCode)->toBe(409)
                ->and($exception->errorCode)->toBe(FormErrorCode::TimerExpired->value);
        }

        // Early auto-submit rejected; deadline auto-submit drops failing required/invalid fields into meta.timer.dropped.
        Carbon::setTestNow($start);
        CarbonImmutable::setTestNow($start);
        $tokenAuto = e09IssueToken(E09SuiteTimedForm::class, 'e09-suite-timed', $ownerKey, ['idempotencyKey' => 'run-auto']);
        $autoSession = $timerService->start('e09-suite-timed', 1, $sessionRef, 'run-auto', 'form', 600, (new E09SuiteTimedForm)->getConfig()->getTimerConfig() ?? new TimerConfig(10, essential: true));

        $reqEarly = Request::create('/test/e09-suite-timed', 'POST', [
            'contextToken' => $tokenAuto,
            'reading' => 'Read',
        ]);
        $reqEarly->headers->set(EnforceFormTimers::TIMER_EXPIRED_HEADER, $autoSession->id);
        $reqEarly->setUserResolver(static fn (): TestUser => $user);
        try {
            E09SuiteTimedForm::make()->submit($reqEarly);
            test()->fail('Expected early auto-submit rejection.');
        } catch (FormBuilderException $exception) {
            expect($exception->statusCode)->toBe(422);
        }

        Carbon::setTestNow($start->addSeconds(605));
        CarbonImmutable::setTestNow($start->addSeconds(605));
        $reqAuto = Request::create('/test/e09-suite-timed', 'POST', [
            'contextToken' => $tokenAuto,
            'reading' => 'Only reading filled',
            'score_guess' => 999,
        ]);
        $reqAuto->headers->set(EnforceFormTimers::TIMER_EXPIRED_HEADER, $autoSession->id);
        $reqAuto->setUserResolver(static fn (): TestUser => $user);
        E09SuiteTimedForm::make()->submit($reqAuto);
        $stored = FormSubmission::query()->where('idempotency_key', 'run-auto')->firstOrFail();
        $dropped = $stored->meta['timer']['dropped'] ?? [];
        expect($dropped)->toContain('essay')->and($dropped)->toContain('score_guess');

        // Lock mode allows relaxed submit during lock_submit_window_seconds (default 300s)
        // and rejects submit past deadline + lock_submit_window_seconds (900s) with 423 timer_locked.
        Carbon::setTestNow($start);
        CarbonImmutable::setTestNow($start);
        E09SuiteTimedForm::$expiryMode = TimerExpiry::Lock;
        $lockTimerConfig = (new E09SuiteTimedForm)->getConfig()->getTimerConfig() ?? new TimerConfig(10, onExpire: TimerExpiry::Lock, essential: true);
        $tokenLockWindow = e09IssueToken(E09SuiteTimedForm::class, 'e09-suite-timed', $ownerKey, ['idempotencyKey' => 'run-lock-window']);
        $timerService->start('e09-suite-timed', 1, $sessionRef, 'run-lock-window', 'form', 600, $lockTimerConfig);

        Carbon::setTestNow($start->addSeconds(631));
        CarbonImmutable::setTestNow($start->addSeconds(631));
        $reqLockWindow = Request::create('/test/e09-suite-timed', 'POST', [
            'contextToken' => $tokenLockWindow,
            'reading' => 'Within lock window',
        ]);
        $reqLockWindow->setUserResolver(static fn (): TestUser => $user);
        E09SuiteTimedForm::make()->submit($reqLockWindow);
        $lockWindowStored = FormSubmission::query()->where('idempotency_key', 'run-lock-window')->firstOrFail();
        expect($lockWindowStored->meta['timer']['dropped'] ?? [])->toContain('essay');

        Carbon::setTestNow($start);
        CarbonImmutable::setTestNow($start);
        $tokenLock = e09IssueToken(E09SuiteTimedForm::class, 'e09-suite-timed', $ownerKey, ['idempotencyKey' => 'run-lock']);
        $timerService->start('e09-suite-timed', 1, $sessionRef, 'run-lock', 'form', 600, $lockTimerConfig);

        Carbon::setTestNow($start->addSeconds(901));
        CarbonImmutable::setTestNow($start->addSeconds(901));
        $reqLock = Request::create('/test/e09-suite-timed', 'POST', [
            'contextToken' => $tokenLock,
            'reading' => 'Read',
            'essay' => 'Essay',
        ]);
        $reqLock->setUserResolver(static fn (): TestUser => $user);
        try {
            E09SuiteTimedForm::make()->submit($reqLock);
            test()->fail('Expected FormBuilderException timer_locked.');
        } catch (FormBuilderException $exception) {
            expect($exception->statusCode)->toBe(423)
                ->and($exception->errorCode)->toBe(FormErrorCode::TimerLocked->value);
        }

        // commit-step overrides tampered values at submit.
        $stepCfg = Step::make('part1')->timeLimit(5)->getTimeLimit();
        expect($stepCfg)->not->toBeNull();
        Carbon::setTestNow($start);
        CarbonImmutable::setTestNow($start);
        $stepSession = $timerService->start('e09-suite-timed', 1, $sessionRef, 'run-step', 'step:part1', 300, $stepCfg);
        $committed = $timerService->commitStep($stepSession, ['reading' => 'Locked answer'], ['reading'], $stepCfg);
        $overridden = $timerService->applyLockedStepValues($committed->fresh() ?? $committed, ['reading' => 'Tampered'], ['reading']);
        expect($overridden['reading'])->toBe('Locked answer');
    });

    it('covers timer HTTP endpoints, pause/resume/extend error codes, expire-timers, prune-drafts, and TimedSessionsPrivacyResource', function (): void {
        $start = CarbonImmutable::parse('2026-12-20T12:00:00Z');
        Carbon::setTestNow($start);
        CarbonImmutable::setTestNow($start);

        FormBuilder::register(E09SuiteTimedForm::class);
        $user = TestUser::query()->create(['name' => 'HTTP Timer User', 'email' => 'http-timer@example.com']);
        $token = e09IssueToken(E09SuiteTimedForm::class, 'e09-suite-timed', 'user:'.$user->id);

        $startRes = $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson(route('form-builder.timer.start', ['formKey' => 'e09-suite-timed']), ['scope' => 'form']);
        $startRes->assertStatus(201)->assertHeader('X-Form-Server-Time');
        $timerId = (string) $startRes->json('id');

        // Idempotent repeat returns 200.
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson(route('form-builder.timer.start', ['formKey' => 'e09-suite-timed']), ['scope' => 'form'])
            ->assertOk()
            ->assertHeader('X-Form-Server-Time');

        // GET /timer returns X-Form-Server-Time.
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->getJson(route('form-builder.timer.index', ['formKey' => 'e09-suite-timed']))
            ->assertOk()
            ->assertHeader('X-Form-Server-Time')
            ->assertJsonCount(1, 'timers');

        // resume when not paused -> 409 not_paused.
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson(route('form-builder.timer.resume', ['formKey' => 'e09-suite-timed']), ['timerId' => $timerId])
            ->assertStatus(409)
            ->assertJsonPath('code', FormErrorCode::NotPaused->value);

        // pause -> 200, second pause -> 409 not_running.
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson(route('form-builder.timer.pause', ['formKey' => 'e09-suite-timed']), ['timerId' => $timerId])
            ->assertOk()
            ->assertJsonPath('status', TimerStatus::Paused->value);

        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson(route('form-builder.timer.pause', ['formKey' => 'e09-suite-timed']), ['timerId' => $timerId])
            ->assertStatus(409)
            ->assertJsonPath('code', FormErrorCode::NotRunning->value);

        // Exhaust pause budget (maxTotalMinutes=5 => 300s).
        Carbon::setTestNow($start->addSeconds(301));
        CarbonImmutable::setTestNow($start->addSeconds(301));
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson(route('form-builder.timer.resume', ['formKey' => 'e09-suite-timed']), ['timerId' => $timerId])
            ->assertOk();

        // Pause again exceeds maxPauses=1 -> 409 pause_limit.
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson(route('form-builder.timer.pause', ['formKey' => 'e09-suite-timed']), ['timerId' => $timerId])
            ->assertStatus(409)
            ->assertJsonPath('code', FormErrorCode::PauseLimit->value);

        // Direct pause_budget_exhausted check via TimerService.
        $session = FormTimedSession::query()->findOrFail($timerId);
        $session->update(['pause_count' => 0, 'paused_seconds' => 300, 'status' => TimerStatus::Paused->value, 'paused_at' => CarbonImmutable::now('UTC')]);
        try {
            app(TimerService::class)->resume($session->fresh() ?? $session, (new E09SuiteTimedForm)->getConfig()->getTimerConfig() ?? new TimerConfig(10, essential: true));
            test()->fail('Expected pause_budget_exhausted.');
        } catch (FormBuilderException $exception) {
            expect($exception->errorCode)->toBe(FormErrorCode::PauseBudgetExhausted->value);
        }

        // extensions_exhausted.
        $session->update(['extensions_used' => 10, 'status' => TimerStatus::Running->value]);
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson(route('form-builder.timer.extend', ['formKey' => 'e09-suite-timed']), ['timerId' => $timerId])
            ->assertStatus(409)
            ->assertJsonPath('code', FormErrorCode::ExtensionsExhausted->value);

        // commit-step rejects outside key (422) and accepts step key (200).
        $stepRes = $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson(route('form-builder.timer.start', ['formKey' => 'e09-suite-timed']), ['scope' => 'step:part1'])
            ->assertStatus(201);
        $stepTimerId = (string) $stepRes->json('id');

        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson(route('form-builder.timer.commit-step', ['formKey' => 'e09-suite-timed']), [
                'timerId' => $stepTimerId,
                'values' => ['essay' => 'Wrong step'],
            ])
            ->assertStatus(422);

        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $token)
            ->postJson(route('form-builder.timer.commit-step', ['formKey' => 'e09-suite-timed']), [
                'timerId' => $stepTimerId,
                'values' => ['reading' => 'Secret reading notes'],
            ])
            ->assertOk();

        // TimedSessionsPrivacyResource anonymise nulls raw committed_values and excludes running from candidates.
        $stepSession = FormTimedSession::query()->findOrFail($stepTimerId);
        $privacyResource = new TimedSessionsPrivacyResource;
        expect($privacyResource->candidates(RetentionPolicy::days(0), CarbonImmutable::now('UTC'), null)->pluck('id')->all())
            ->not->toContain($timerId);

        $privacyResource->anonymise($stepSession, AnonymisationPlan::make(Anonymiser::null()));
        $rawStep = DB::table('form_timed_sessions')->where('id', $stepTimerId)->first();
        expect($rawStep?->committed_values)->toBeNull()
            ->and((string) $rawStep?->session_ref)->toStartWith('erased:');

        $writer = new DsrExportWriter(encrypt: false);
        $privacyResource->export(new PrivacyRecordRef('form_timed_sessions', $stepTimerId, 'subject', []), $writer);
        $exportPath = 'exports/e09-timer-'.Str::ulid().'.zip';
        $writer->finish('local', $exportPath);
        try {
            $json = e09ReadZipJson(Storage::disk('local')->path($exportPath), "timed_sessions/{$stepTimerId}.json");
            expect($json)->not->toBe('')
                ->and($json)->not->toContain('session_ref');
        } finally {
            Storage::disk('local')->delete($exportPath);
        }

        // expire-timers command & prune-drafts cleanup (keeps running, prunes old expired).
        Event::fake([TimerExpired::class]);
        Carbon::setTestNow($start->addHours(2));
        CarbonImmutable::setTestNow($start->addHours(2));
        expect(Artisan::call('form-builder:expire-timers'))->toBe(Command::SUCCESS)
            ->and($session->fresh()?->status)->toBe(TimerStatus::Expired->value);
        Event::assertDispatched(TimerExpired::class);

        DB::table('form_timed_sessions')->where('id', $timerId)->update([
            'updated_at' => CarbonImmutable::now('UTC')->subDays(45)->toDateTimeString(),
        ]);
        expect(Artisan::call('form-builder:prune-drafts'))->toBe(Command::SUCCESS)
            ->and(FormTimedSession::query()->find($timerId))->toBeNull();
    });

    // -------------------------------------------------------------------------
    // 5. RandomizerService
    // -------------------------------------------------------------------------

    it('shuffles deterministically for seed 42, honors explicit and auto-pinned indices, and round-trips guest seeds via draft meta', function (): void {
        $service = new RandomizerService;
        $items = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'];

        $run1 = $service->shuffleWithPins($items, 'survey.q1', 'options', 42, [0, 7]);
        $run2 = $service->shuffleWithPins($items, 'survey.q1', 'options', 42, [0, 7]);
        $otherSeed = $service->shuffleWithPins($items, 'survey.q1', 'options', 43, [0, 7]);

        expect($run1)->toBe($run2)
            ->and($run1[0])->toBe('a')
            ->and($run1[7])->toBe('h')
            ->and($run1)->not->toBe($otherSeed);

        $field = CheckboxGroup::make('brands')
            ->options([
                Option::make('pinned_first', 'First')->pinned(),
                Option::make('alpha', 'Alpha'),
                Option::make('beta', 'Beta'),
                Option::make('none', 'None')->exclusive(),
            ])
            ->allowOther(path: 'brands_other')
            ->withNotApplicable();

        $autoPinned = $field->getAutoPinnedOptionIndices();
        expect($autoPinned)->toContain(0)
            ->and($autoPinned)->toContain(3)
            ->and($autoPinned)->toContain(4);

        $authSeed1 = $service->deriveAuthenticatedSeed('survey', 'test_user', 7, 1, 'base64:key');
        $authSeed2 = $service->deriveAuthenticatedSeed('survey', 'test_user', 7, 1, 'base64:key');
        $authSeedV2 = $service->deriveAuthenticatedSeed('survey', 'test_user', 7, 2, 'base64:key');
        expect($authSeed1)->toBe($authSeed2)->and($authSeed1)->not->toBe($authSeedV2);

        expect($service->resolveSeed(new RandomizationConfig(SeedSource::Disabled), 'survey'))->toBeNull()
            ->and($service->resolveSeed(new RandomizationConfig(SeedSource::Fixed, 42), 'survey'))->toBe(42);

        // Guest seed persists in form_drafts.meta.seed and reproduces the exact order on resume.
        $guestSeed = 987654;
        $draftId = (string) Str::uuid();
        DB::table('form_drafts')->insert([
            'id' => $draftId,
            'form_key' => 'survey',
            'owner_key' => 'guest:abc',
            'payload' => '{}',
            'meta' => json_encode(['seed' => $guestSeed], JSON_THROW_ON_ERROR),
            'created_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
            'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
        ]);
        $decodedMeta = json_decode((string) DB::table('form_drafts')->where('id', $draftId)->value('meta'), true, 512, JSON_THROW_ON_ERROR);
        $restoredSeed = $service->resolveSeed(new RandomizationConfig(SeedSource::PerRespondent), 'survey', persistedSeed: (int) $decodedMeta['seed']);
        expect($restoredSeed)->toBe($guestSeed)
            ->and($service->shuffleWithPins($items, 'survey.q1', 'options', $restoredSeed))->toBe(
                $service->shuffleWithPins($items, 'survey.q1', 'options', $guestSeed),
            );
    });

    // -------------------------------------------------------------------------
    // 6. FieldPreset, MatrixField::likert(), npsFollowUp(), and reporting math
    // -------------------------------------------------------------------------

    it('registers all scale presets, builds MatrixField::likert() and npsFollowUp(), and computes exact NPS/Likert/CSAT/CES math', function (): void {
        $presets = [
            'nps',
            'likert.agreement5',
            'likert.agreement7',
            'likert.frequency5',
            'likert.satisfaction5',
            'likert.importance5',
            'likert.likelihood5',
            'csat5',
            'ces7',
        ];
        foreach ($presets as $preset) {
            expect(FieldPreset::has($preset))->toBeTrue();
            $field = FieldPreset::make($preset, 'scale_item');
            expect($field)->toBeInstanceOf(RadioGroup::class)
                ->and($field->getLayout())->toBe('scale')
                ->and($field->getReportingMeta())->not->toBeNull();
        }

        /** @var RadioGroup $nps */
        $nps = FieldPreset::make('nps', 'recommend');
        $nps->label('Recommend us?')->npsFollowUp()->withNotApplicable();
        $followUp = $nps->getNpsFollowUpField();
        expect($nps->getReportingMeta()?->exclude)->toContain('n/a')
            ->and($followUp)->not->toBeNull()
            ->and($followUp?->getName())->toBe('recommend_reason');

        $matrix = MatrixField::likert('engagement', LikertScale::Agreement5)
            ->rows(['purpose' => 'Meaningful work', 'growth' => 'Growth'])
            ->construct('engagement')
            ->scaleStackOn('sm');
        expect($matrix->isLikert())->toBeTrue()
            ->and($matrix->getConstruct())->toBe('engagement')
            ->and($matrix->getScaleStackOn())->toBe('sm');

        expect(Nps::score([10, 9, 8, 0, 6]))->toBe(0.0)
            ->and(Nps::score(['9', '10', '7', 'n/a', null]))->toBe(66.7)
            ->and(Nps::breakdown(['9', '10', '7', 'n/a', null])->excludedCount)->toBe(2)
            ->and(Nps::score([]))->toBeNull();

        $likert = Likert::summary([1, 2, 4, 5, 'n/a'], ReportingMeta::likert(LikertScale::Agreement5, exclude: ['n/a']));
        expect($likert->n)->toBe(4)
            ->and($likert->mean)->toBe(3.0)
            ->and($likert->median)->toBe(3.0)
            ->and($likert->topBox)->toBe(50.0)
            ->and($likert->bottomBox)->toBe(50.0)
            ->and($likert->excludedCount)->toBe(1);

        $reversed = Likert::summary([1, 1, 2, 5], ReportingMeta::likert(LikertScale::Agreement5, reverseScored: true));
        expect($reversed->mean)->toBe(3.75)
            ->and($reversed->median)->toBe(4.5)
            ->and($reversed->topBox)->toBe(75.0)
            ->and($reversed->bottomBox)->toBe(25.0);

        $likert7 = Likert::summary([1, 2, 3, 5, 6, 7], ReportingMeta::likert(LikertScale::Agreement7));
        expect($likert7->topBox)->toBe(50.0)->and($likert7->bottomBox)->toBe(50.0);

        expect(Csat::score([5, 4, 3, 1, 'n/a']))->toBe(50.0)
            ->and(Csat::score([]))->toBeNull()
            ->and(Ces::mean([1, 2, 6, 7, 'n/a']))->toBe(4.0)
            ->and(Ces::mean(['3', '4', '5']))->toBe(4.0)
            ->and(Ces::mean([]))->toBeNull();

        // UnitConverter absolute-zero check & UnitBounds rule (complements parity corpus).
        expect(UnitConverter::isBelowAbsoluteZero(-273.16, 'C'))->toBeTrue()
            ->and(UnitConverter::isBelowAbsoluteZero(-1.0, 'K'))->toBeTrue()
            ->and(UnitConverter::isBelowAbsoluteZero(-459.67, 'F'))->toBeFalse();

        $boundError = null;
        (new UnitBounds('temperature', 'K', ['K', 'C', 'F']))->validate('temp', -1.0, static function (string $msg) use (&$boundError): void {
            $boundError = $msg;
        });
        expect($boundError)->not->toBeNull();
    });

    // -------------------------------------------------------------------------
    // 7. Wave 4D micro-polish #1 regression: unsubscribeOneClickUrl forwarding
    // -------------------------------------------------------------------------

    it('forwards unsubscribeOneClickUrl from SendFormNotificationJob into FormSubmissionNotification', function (): void {
        Notification::fake();

        $log = FormNotificationLog::query()->create([
            'form_key' => 'e09-notif-check',
            'rule_key' => 'reminder',
            'trigger' => 'manual',
            'channel' => 'mail',
            'recipient_hash' => hash('sha256', 'reader@example.com'),
            'recipient_display' => 'r***@example.com',
            'category' => FormNotificationLog::CATEGORY_REMINDER,
            'status' => FormNotificationLog::STATUS_QUEUED,
            'dedupe_key' => hash('sha256', 'dedupe-e09-'.Str::ulid()),
        ]);

        $oneClickUrl = 'https://app.example.com/unsubscribe/one-click/token-123';
        $job = new SendFormNotificationJob(
            logId: $log->id,
            formKey: 'e09-notif-check',
            submissionId: null,
            draftId: null,
            tenantId: null,
            channel: 'mail',
            category: FormNotificationLog::CATEGORY_REMINDER,
            ruleKey: 'reminder',
            trigger: 'manual',
            recipientKind: 'email',
            recipientHash: hash('sha256', 'reader@example.com'),
            recipientRef: ['route' => 'reader@example.com'],
            rendered: [
                'subject' => 'Reminder',
                'intro' => 'Please finish your form.',
                'unsubscribeUrl' => 'https://app.example.com/unsubscribe/token-123',
                'unsubscribeOneClickUrl' => $oneClickUrl,
            ],
        );

        app()->call([$job, 'handle']);

        Notification::assertSentOnDemand(
            FormSubmissionNotification::class,
            static fn (FormSubmissionNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool => $notification->unsubscribeOneClickUrl === $oneClickUrl,
        );
    });

    // -------------------------------------------------------------------------
    // 8. SQLite up() / down() / re-up() reversibility on all 4 E09 stubs
    // -------------------------------------------------------------------------

    it('reverses and re-applies all 4 E09 migration stubs cleanly on SQLite', function (): void {
        $pools = require __DIR__.'/../../database/migrations/create_form_capacity_pools_table.php.stub';
        $claims = require __DIR__.'/../../database/migrations/create_form_capacity_claims_table.php.stub';
        $quiz = require __DIR__.'/../../database/migrations/create_form_quiz_attempts_table.php.stub';
        $timers = require __DIR__.'/../../database/migrations/create_form_timed_sessions_table.php.stub';

        // Tear down in reverse FK order (claims references pools).
        $claims->down();
        $pools->down();
        $quiz->down();
        $timers->down();

        expect(Schema::hasTable('form_capacity_claims'))->toBeFalse()
            ->and(Schema::hasTable('form_capacity_pools'))->toBeFalse()
            ->and(Schema::hasTable('form_quiz_attempts'))->toBeFalse()
            ->and(Schema::hasTable('form_timed_sessions'))->toBeFalse();

        // Re-apply in forward FK order.
        $pools->up();
        $claims->up();
        $quiz->up();
        $timers->up();

        expect(Schema::hasTable('form_capacity_pools'))->toBeTrue()
            ->and(Schema::hasTable('form_capacity_claims'))->toBeTrue()
            ->and(Schema::hasTable('form_quiz_attempts'))->toBeTrue()
            ->and(Schema::hasTable('form_timed_sessions'))->toBeTrue();
    });
}
