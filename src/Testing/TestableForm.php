<?php

declare(strict_types=1);

namespace Eidos\Forms\Testing;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use Eidos\Forms\Access\FormAccess;
use Eidos\Forms\Access\FormAccessContext;
use Eidos\Forms\Access\InvitationManager;
use Eidos\Forms\Access\Models\FormInvitation;
use Eidos\Forms\Access\PasswordAccessGate;
use Eidos\Forms\BotDetection\BotClearanceToken;
use Eidos\Forms\BotDetection\BotDecision;
use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\Conditions\ConditionEvaluator;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Contracts\SchemaArchiveContract;
use Eidos\Forms\Contracts\TempUploadRepositoryContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Destinations\DestinationRegistry;
use Eidos\Forms\Destinations\Drivers\FakeOutboundDestinationDriver;
use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\BotDetection\BotDetectionManager;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Engine\EvaluationContext;
use Eidos\Forms\Engine\LocaleData;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\ScanStatus;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Events\BotChallengeIssued;
use Eidos\Forms\Events\BotDetected;
use Eidos\Forms\Events\BotDetectionDegraded;
use Eidos\Forms\Events\BotVerdictRecorded;
use Eidos\Forms\Events\ContentFlagged;
use Eidos\Forms\Events\DuplicateSuspected;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Exceptions\InvalidPrivacyStateException;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\Calculated;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Formulas\FormulaAst;
use Eidos\Forms\Formulas\FormulaEvaluator;
use Eidos\Forms\Formulas\FormulaParser;
use Eidos\Forms\Jobs\SendFormNotificationJob;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Logic\LookupTable;
use Eidos\Forms\Logic\NativeConstraintMode;
use Eidos\Forms\Logic\RepeaterCountValidator;
use Eidos\Forms\Logic\ServerConditionEvaluator;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Notifications\Attachment;
use Eidos\Forms\Notifications\FormSubmissionNotification;
use Eidos\Forms\Notifications\Models\FormNotificationLog;
use Eidos\Forms\Notifications\NotificationDispatcher;
use Eidos\Forms\Notifications\Receipt;
use Eidos\Forms\Persistence\TempUploadLedger;
use Eidos\Forms\Privacy\Masking\MaskedValue;
use Eidos\Forms\Privacy\Masking\MaskStrategy;
use Eidos\Forms\Privacy\Masking\RevealReason;
use Eidos\Forms\Privacy\Masking\RevealService;
use Eidos\Forms\Privacy\Models\FormFieldAccessLog;
use Eidos\Forms\Privacy\Models\FormLegalHold;
use Eidos\Forms\Privacy\PrivacyDefaultsResolver;
use Eidos\Forms\Privacy\Retention\LegalHoldScope;
use Eidos\Forms\Privacy\Retention\LegalHoldService;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Eidos\Forms\Privacy\Sensitivity;
use Eidos\Forms\Privacy\SubjectIdentifierType;
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Resume\Mail\ResumeLinkMail;
use Eidos\Forms\Resume\Models\FormGuestResume;
use Eidos\Forms\Resume\ResumeToken;
use Eidos\Forms\Schema\History\SchemaArchive;
use Eidos\Forms\Submissions\SubmissionStore;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Uploads\TempUploadData;
use Eidos\Forms\Uploads\UploadOwner;
use Eidos\Forms\Validation\NativeConstraintCompiler;
use Eidos\Forms\Verification\FieldVerificationConfig;
use Eidos\Forms\Verification\Models\FormVerification;
use Eidos\Forms\Verification\VerificationService;
use finfo;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\MailFake;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\AssertionFailedError;
use ReflectionObject;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use WeakReference;

final class TestableForm
{
    /** @var list<string> */
    private const BLOCKED_UPLOAD_EXTENSIONS = [
        'php',
        'php1',
        'php2',
        'php3',
        'php4',
        'php5',
        'php7',
        'php8',
        'pht',
        'phtml',
        'phps',
        'phar',
        'inc',
        'exe',
        'dll',
        'msi',
        'bat',
        'cmd',
        'ps1',
        'vbs',
        'sh',
        'js',
        'mjs',
        'cjs',
        'html',
        'htm',
        'xhtml',
        'shtml',
        'xml',
        'svg',
        'svgz',
        'htaccess',
        'htpasswd',
        'user.ini',
        'asp',
        'aspx',
        'jsp',
        'cgi',
        'pl',
        'py',
    ];

    /** @var class-string<AbstractForm> */
    private readonly string $formClass;

    private readonly Container $container;

    private ?Authenticatable $user = null;

    private ?Model $record = null;

    private ?string $draftId = null;

    private int|string|null $tenantId = null;

    private bool $hasTenantOverride = false;

    /** @var array<string, mixed> */
    private array $values = [];

    /** @var array<string, list<string>> */
    private array $errors = [];

    /** @var array<string, list<string>> */
    private array $warnings = [];

    /** @var list<string> */
    private array $requiredWarnings = [];

    /** @var list<string> */
    private array $acknowledgedWarnings = [];

    /** @var array<string, string> */
    private array $positiveFeedback = [];

    /** @var array<string, string> */
    private array $infoFeedback = [];

    /** @var array<string, list<array{message: string, action: array{label: string, url: string|null, method: string, event: string|null, external: bool}|null}>> */
    private array $actionableErrors = [];

    private bool $successful = false;

    private mixed $response = null;

    private ?AbstractForm $formInstance = null;

    /** @var array<string, mixed>|null */
    private ?array $lastSchema = null;

    private ?string $capturedContextToken = null;

    private ?string $capturedOwnerKey = null;

    private ?Session $sessionStore = null;

    private bool $hasSubmitted = false;

    private ?FormSubmission $capturedSubmission = null;

    /** @var array<string, list<string>> */
    private array $tempUploadTokensByField = [];

    private ?FormMode $modeOverride = null;

    /** @var array<string, array<string, mixed>> */
    private array $botDetectorPayloads = [];

    /** @var array{name: string, token: string}|null */
    private ?array $botStepUpPayload = null;

    private bool $hasBotOverride = false;

    private ?string $botClearanceToken = null;

    private bool $botDetectionDisabled = false;

    private ?string $accessGrantHeader = null;

    /** @var array<string, string> */
    private array $verificationTokens = [];

    /** @var array<string, true> */
    private array $preverifiedFields = [];

    private bool $capturingEvents = false;

    private bool $eventListenersAttached = false;

    private ?BotVerdictRecorded $lastBotVerdict = null;

    private ?BotChallengeIssued $lastBotChallenge = null;

    private ?BotDetectionDegraded $lastBotDegraded = null;

    /** @var list<BotDetected> */
    private array $capturedBotDetections = [];

    /** @var list<ContentFlagged> */
    private array $capturedContentFlags = [];

    /** @var list<DuplicateSuspected> */
    private array $capturedDuplicates = [];

    /** @var list<FormLegalHold> */
    private array $placedLegalHolds = [];

    private mixed $lastRevealedValue = null;

    private ?Throwable $lastRevealError = null;

    private bool $hasRevealAttempt = false;

    private ?FormGuestResume $lastGuestResume = null;

    private ?string $lastGuestResumeEmail = null;

    private ?bool $lastGuestResumeMailQueued = null;

    private ?string $lastResumePlainUrl = null;

    private ?FakeOutboundDestinationDriver $fakeDestinationDriver = null;

    /** @var array<string, mixed> */
    private array $contextVariables = [];

    /** @var array<string, bool> */
    private array $serverConditionFakes = [];

    private ?CarbonImmutable $travelNow = null;

    private ?string $travelTimezone = null;

    /**
     * @param  class-string<AbstractForm>  $formClass
     */
    public function __construct(string $formClass, ?Container $container = null)
    {
        if (! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
            throw new InvalidArgumentException("Form class [{$formClass}] must extend ".AbstractForm::class.'.');
        }

        $this->formClass = $formClass;
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    public function actingAs(Authenticatable $user): self
    {
        $this->user = $user;
        $this->invalidateSchemaCache();

        return $this;
    }

    public function forRecord(Model $model): self
    {
        $this->record = $model;
        $this->form()->forRecord($model);
        $this->invalidateSchemaCache();

        return $this;
    }

    public function forTenant(int|string|null $tenantId): self
    {
        $normalized = $tenantId !== null ? TenantContext::normalize($tenantId) : null;
        $this->tenantId = $normalized !== null && is_int($tenantId) ? $tenantId : $normalized;
        $this->hasTenantOverride = true;
        $this->invalidateSchemaCache();

        return $this;
    }

    public function withDraft(?string $draftId = null): self
    {
        $this->draftId = $draftId;
        $this->form()->withDraft($draftId);
        $this->invalidateSchemaCache();

        return $this;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function fill(array $values): self
    {
        foreach ($values as $path => $value) {
            PathResolver::set($this->values, $path, $value);
        }

        return $this;
    }

    public function set(string $path, mixed $value): self
    {
        PathResolver::set($this->values, $path, $value);

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(): array
    {
        /** @var array<string, mixed> $serialized */
        $serialized = $this->withScopedTenant(function (): array {
            $form = $this->form();
            $request = $this->buildRequest('GET');

            $serialized = $form->toInertiaProps($request);
            $this->lastSchema = $serialized;
            $this->capturedContextToken = isset($serialized['contextToken']) && is_string($serialized['contextToken'])
                ? $serialized['contextToken']
                : null;
            $this->capturedOwnerKey = ContextSigner::resolveOwnerKey($request);

            return $serialized;
        });

        return $serialized;
    }

    public function form(): AbstractForm
    {
        if ($this->formInstance === null) {
            $instance = $this->container->make($this->formClass);
            if (! $instance instanceof AbstractForm) {
                throw new InvalidArgumentException("Form class [{$this->formClass}] did not resolve to an AbstractForm instance.");
            }

            if ($this->record !== null) {
                $instance->forRecord($this->record);
            }

            if ($this->draftId !== null) {
                $instance->withDraft($this->draftId);
            }

            if ($this->modeOverride !== null) {
                $reflection = new ReflectionObject($instance);
                if ($reflection->hasMethod('mode')) {
                    $reflection->getMethod('mode')->invoke($instance, $this->modeOverride);
                }
            }

            $this->formInstance = $instance;
        }

        return $this->formInstance;
    }

    public function response(): mixed
    {
        return $this->response;
    }

    /**
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    public function assertFieldVisible(string $path): self
    {
        $found = $this->locateFieldInSchema($path);
        Assert::assertNotNull($found, "Expected field [{$path}] to be visible, but it was omitted from the schema.");
        Assert::assertTrue($found['visible'], "Expected field [{$path}] to be visible, but its visibility condition evaluated to false.");

        return $this;
    }

    public function assertFieldHidden(string $path): self
    {
        $found = $this->locateFieldInSchema($path);
        Assert::assertFalse(
            $found !== null && $found['visible'],
            "Expected field [{$path}] to be hidden, but it is visible.",
        );

        return $this;
    }

    public function assertFieldReadonly(string $path): self
    {
        $found = $this->locateFieldInSchema($path);
        Assert::assertNotNull($found, "Expected field [{$path}] to be readonly, but it was omitted from the schema.");
        Assert::assertTrue($found['readonly'], "Expected field [{$path}] to be readonly, but it is editable.");

        return $this;
    }

    /**
     * @param  list<string|int>  $expectedLabelsOrValues
     */
    public function assertFieldOptionsAvailable(string $path, array $expectedLabelsOrValues): self
    {
        $found = $this->locateFieldInSchema($path);
        Assert::assertNotNull($found, "Expected field [{$path}] to exist in schema when asserting available options.");

        /** @var list<string> $available */
        $available = [];
        $node = $found['node'];

        $collect = static function (mixed $items) use (&$available): void {
            if (! is_array($items)) {
                return;
            }

            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }

                if (isset($item['value']) && (is_string($item['value']) || is_int($item['value']))) {
                    $available[] = (string) $item['value'];
                }

                if (isset($item['label']) && is_string($item['label'])) {
                    $available[] = $item['label'];
                }
            }
        };

        $collect($node['options'] ?? []);

        $remote = $node['remote'] ?? null;
        if (is_array($remote)) {
            $collect($remote['hydratedSelected'] ?? []);

            $rawField = $this->findRawOptionField($this->form()->resolvedSchema(), $this->normalizeFieldPath($path), null);
            if ($rawField !== null && $rawField->getOptionProvider() !== null) {
                $providerRef = $rawField->getOptionProvider();
                $provider = $providerRef instanceof OptionProviderContract
                    ? $providerRef
                    : $this->container->make($providerRef);

                if ($provider instanceof OptionProviderContract) {
                    $state = $this->effectiveState();
                    $rawKey = $this->record?->getKey();
                    $subjectId = is_int($rawKey) || is_string($rawKey) ? $rawKey : null;
                    $optionContext = new OptionContext(
                        formId: $this->form()->id(),
                        fieldPath: $this->normalizeFieldPath($path),
                        ownerKey: $this->resolveOwnerKey(),
                        subjectId: $subjectId,
                        dependencies: $state,
                        tenantId: $this->resolveTenantId(),
                        user: $this->user,
                        meta: [],
                    );

                    $collection = $provider->search(new OptionQuery(
                        search: '',
                        page: 1,
                        perPage: 100,
                        dependencies: $state,
                        context: $optionContext,
                    ));

                    foreach ($collection->items as $item) {
                        $available[] = (string) $item->value;
                        $available[] = $item->label;
                    }
                }
            }
        }

        $available = array_values(array_unique($available));

        foreach ($expectedLabelsOrValues as $expected) {
            Assert::assertContains(
                (string) $expected,
                $available,
                "Expected option [{$expected}] to be available for field [{$path}].",
            );
        }

        return $this;
    }

    public function validateStep(string $stepName): self
    {
        $step = $this->findStep($this->form()->resolvedSchema(), $stepName);
        if (! $step instanceof Step) {
            Assert::fail("Step [{$stepName}] was not found on form [{$this->form()->id()}].");
        }

        $paths = [];
        $this->collectNodePaths($step->getChildren(), null, $paths);

        return $this->validate($paths);
    }

    /**
     * @param  list<string>  $onlyKeys
     */
    public function validate(array $onlyKeys = []): self
    {
        return $this->withScopedTenant(function () use ($onlyKeys): self {
            $payload = $this->effectiveState();
            $request = $this->buildRequest('POST', $payload, [
                'Precognition' => 'true',
            ]);

            if ($onlyKeys !== []) {
                $request->headers->set('Precognition-Validate-Only', implode(',', $onlyKeys));
            }

            $result = $this->form()->validateRequest(
                request: $request,
                onlyKeys: $onlyKeys !== [] ? $onlyKeys : null,
                isSubmit: false,
            );

            $this->errors = $result['errors'];
            $this->warnings = $result['warnings'];
            $this->requiredWarnings = $result['requiredWarnings'];
            $this->positiveFeedback = $result['positive'];
            $this->infoFeedback = $result['info'];
            $this->actionableErrors = $result['actionableErrors'];
            $this->successful = $result['valid'];
            $this->response = null;

            return $this;
        });
    }

    public function submit(): self
    {
        return $this->withScopedTenant(function (): self {
            if ($this->capturedContextToken === null) {
                $this->schema();
            }

            $form = $this->form();
            $payload = $this->effectiveState();
            if ($this->acknowledgedWarnings !== []) {
                $payload['acknowledged_warnings'] = $this->acknowledgedWarnings;
            }
            $botPayload = $this->resolveSubmitBotPayload();
            if ($botPayload !== null) {
                $payload[BotDetectionGuard::RESERVED_INPUT_KEY] = $botPayload;
            }
            if ($this->verificationTokens !== []) {
                $payload['_fb_verifications'] = $this->verificationTokens;
            }
            $method = $form->getConfig()->getEndpointMethod();
            $request = $this->buildRequest($method, $payload);

            $previousSubmission = $this->resolveStoreLastRecorded($form->id());
            $this->hasSubmitted = true;
            $this->capturedSubmission = null;
            $this->resetCapturedEvents();
            $this->attachEventListeners();

            $restoreBotFake = false;
            $botManager = null;
            if ($this->botDetectionDisabled && $this->container->bound(BotDetectionManager::class)) {
                $botManager = $this->container->make(BotDetectionManager::class);
                if (! $botManager->isFaking()) {
                    $fake = $botManager->fake();
                    foreach ($botManager->defaultDetectors() as $detectorName) {
                        $fake->pass($detectorName);
                    }
                    $restoreBotFake = true;
                }
            }

            $this->capturingEvents = true;

            try {
                $result = $form->submit($request);
                $currentSubmission = $this->resolveStoreLastRecorded($form->id());
                if (
                    $currentSubmission !== null
                    && ($previousSubmission === null || $currentSubmission->id !== $previousSubmission->id)
                ) {
                    $this->capturedSubmission = $currentSubmission;
                }
                $this->errors = [];
                $this->warnings = [];
                $this->requiredWarnings = [];
                $this->positiveFeedback = [];
                $this->infoFeedback = [];
                $this->actionableErrors = [];
                if ($result instanceof JsonResponse) {
                    $decoded = $result->getData(true);
                    if (is_array($decoded)) {
                        $this->hydrateFeedbackFromArray($decoded);
                    }
                } elseif ($result instanceof RedirectResponse) {
                    $flash = ($result->getSession() ?? $this->resolveSession())->get('formBuilder');
                    if (is_array($flash)) {
                        $this->hydrateFeedbackFromArray($flash);
                    }
                }
                $this->successful = ! ($result instanceof Response && $result->getStatusCode() >= 400);
                $this->response = $result;
            } catch (ValidationException $exception) {
                $normalized = [];
                foreach ($exception->errors() as $key => $messages) {
                    $normalized[(string) $key] = array_values(array_map('strval', $messages));
                }

                $this->errors = $normalized;
                if ($exception instanceof FormValidationException) {
                    $this->warnings = $exception->warnings;
                    $this->requiredWarnings = $exception->requiredWarnings;
                    $this->positiveFeedback = $exception->positive;
                    $this->infoFeedback = $exception->info;
                    $this->actionableErrors = $exception->actionableErrors;
                } else {
                    $this->warnings = [];
                    $this->requiredWarnings = [];
                    $this->positiveFeedback = [];
                    $this->infoFeedback = [];
                    $this->actionableErrors = [];
                }
                $this->successful = false;
                $this->response = null;
            } finally {
                $this->capturingEvents = false;
                if ($restoreBotFake) {
                    $botManager->clearFake();
                }
            }

            return $this;
        });
    }

    /**
     * @param  array<int|string, string>  $keysOrMessages
     */
    public function assertHasErrors(array $keysOrMessages): self
    {
        foreach ($keysOrMessages as $key => $value) {
            if (is_int($key)) {
                Assert::assertArrayHasKey(
                    $value,
                    $this->errors,
                    "Expected validation error for field [{$value}], but none was found.",
                );

                continue;
            }

            Assert::assertArrayHasKey(
                $key,
                $this->errors,
                "Expected validation error for field [{$key}], but none was found.",
            );

            $messages = $this->errors[$key];
            $matched = false;
            foreach ($messages as $message) {
                if ($message === $value || str_contains($message, $value)) {
                    $matched = true;

                    break;
                }
            }

            Assert::assertTrue(
                $matched,
                "Expected field [{$key}] to have error containing [{$value}], got: ".implode('; ', $messages),
            );
        }

        return $this;
    }

    /**
     * @param  list<string>  $keys
     */
    public function assertHasNoErrors(array $keys = []): self
    {
        if ($keys === []) {
            Assert::assertSame(
                [],
                $this->errors,
                'Expected no validation errors, got: '.json_encode($this->errors),
            );

            return $this;
        }

        foreach ($keys as $key) {
            Assert::assertArrayNotHasKey(
                $key,
                $this->errors,
                "Expected no validation error for field [{$key}], got: ".implode('; ', $this->errors[$key] ?? []),
            );
        }

        return $this;
    }

    /**
     * Acknowledge the supplied warning tokens, or all currently active required warnings when omitted.
     *
     * @param  list<string>|null  $tokens
     */
    public function acknowledgeWarnings(?array $tokens = null): self
    {
        $toAcknowledge = $tokens ?? $this->requiredWarnings;
        $merged = $this->acknowledgedWarnings;

        foreach ($toAcknowledge as $token) {
            $trimmed = trim($token);
            if ($trimmed !== '' && ! in_array($trimmed, $merged, true)) {
                $merged[] = $trimmed;
            }
        }

        $this->acknowledgedWarnings = $merged;

        return $this;
    }

    /**
     * @param  array<int|string, string>  $keysOrMessages
     */
    public function assertHasWarnings(array $keysOrMessages = []): self
    {
        if ($keysOrMessages === []) {
            Assert::assertNotEmpty(
                $this->warnings,
                'Expected soft validation warnings, but none were found.',
            );

            return $this;
        }

        foreach ($keysOrMessages as $key => $value) {
            if (is_int($key)) {
                Assert::assertArrayHasKey(
                    $value,
                    $this->warnings,
                    "Expected soft warning for field [{$value}], but none was found.",
                );

                continue;
            }

            Assert::assertArrayHasKey(
                $key,
                $this->warnings,
                "Expected soft warning for field [{$key}], but none was found.",
            );

            $messages = $this->warnings[$key];
            $matched = false;
            foreach ($messages as $message) {
                if ($message === $value || str_contains($message, $value)) {
                    $matched = true;

                    break;
                }
            }

            Assert::assertTrue(
                $matched,
                "Expected field [{$key}] to have soft warning containing [{$value}], got: ".implode('; ', $messages),
            );
        }

        return $this;
    }

    /**
     * @param  list<string>  $keys
     */
    public function assertHasNoWarnings(array $keys = []): self
    {
        if ($keys === []) {
            Assert::assertSame(
                [],
                $this->warnings,
                'Expected no soft warnings, got: '.json_encode($this->warnings),
            );

            return $this;
        }

        foreach ($keys as $key) {
            Assert::assertArrayNotHasKey(
                $key,
                $this->warnings,
                "Expected no soft warning for field [{$key}], got: ".implode('; ', $this->warnings[$key] ?? []),
            );
        }

        return $this;
    }

    /**
     * @param  array<int|string, string>  $keysOrMessages
     */
    public function assertHasPositiveFeedback(array $keysOrMessages = []): self
    {
        if ($keysOrMessages === []) {
            Assert::assertNotEmpty(
                $this->positiveFeedback,
                'Expected positive validation feedback, but none was found.',
            );

            return $this;
        }

        $this->assertFeedbackMapMatches($this->positiveFeedback, $keysOrMessages, 'positive');

        return $this;
    }

    /**
     * @param  array<int|string, string>  $keysOrMessages
     */
    public function assertHasInfoFeedback(array $keysOrMessages = []): self
    {
        if ($keysOrMessages === []) {
            Assert::assertNotEmpty(
                $this->infoFeedback,
                'Expected informational validation feedback, but none was found.',
            );

            return $this;
        }

        $this->assertFeedbackMapMatches($this->infoFeedback, $keysOrMessages, 'info');

        return $this;
    }

    public function assertHasActionableError(
        string $key,
        ?string $actionLabel = null,
        ?string $actionUrl = null,
        ?string $actionEvent = null,
        ?string $messageContains = null,
    ): self {
        Assert::assertArrayHasKey(
            $key,
            $this->actionableErrors,
            "Expected actionable error for [{$key}], but none was found.",
        );

        $entries = $this->actionableErrors[$key];
        Assert::assertNotEmpty(
            $entries,
            "Expected at least one actionable error entry for [{$key}].",
        );

        if (
            $actionLabel === null
            && $actionUrl === null
            && $actionEvent === null
            && $messageContains === null
        ) {
            return $this;
        }

        $matched = false;
        foreach ($entries as $entry) {
            $action = $entry['action'];
            if ($messageContains !== null && ! str_contains($entry['message'], $messageContains)) {
                continue;
            }
            if ($actionLabel !== null && ($action === null || $action['label'] !== $actionLabel)) {
                continue;
            }
            if ($actionUrl !== null && ($action === null || $action['url'] !== $actionUrl)) {
                continue;
            }
            if ($actionEvent !== null && ($action === null || $action['event'] !== $actionEvent)) {
                continue;
            }

            $matched = true;

            break;
        }

        Assert::assertTrue(
            $matched,
            "Expected actionable error for [{$key}] matching requested criteria, got: ".json_encode($entries),
        );

        return $this;
    }

    public function assertSuccessful(): self
    {
        Assert::assertSame(
            [],
            $this->errors,
            'Expected form to be successful, but validation errors were present: '.json_encode($this->errors),
        );
        Assert::assertTrue($this->successful, 'Expected form submission or validation to be successful.');

        return $this;
    }

    public function assertDraftCleared(): self
    {
        $manager = $this->container->make(DraftManager::class);

        $form = $this->form();
        /** @var DraftDriverContract $driver */
        $driver = $manager->driver($form->getConfig()->getDraftDriver());
        $rawKey = $this->record?->getKey();
        $subjectId = is_int($rawKey) || is_string($rawKey) ? $rawKey : null;
        $draftKey = new DraftKey(
            formKey: $form->id(),
            ownerKey: $this->resolveOwnerKey(),
            subjectId: $subjectId,
            tenantId: $this->resolveTenantId(),
        );

        if ($this->draftId !== null) {
            Assert::assertNull(
                $driver->find($draftKey, $this->draftId),
                "Expected draft [{$this->draftId}] to be cleared.",
            );

            return $this;
        }

        Assert::assertTrue(
            $driver->list($draftKey)->isEmpty(),
            "Expected all drafts for form [{$form->id()}] to be cleared.",
        );

        return $this;
    }

    public function assertAutosaveCleared(): self
    {
        $manager = $this->container->make(AutosaveManager::class);

        $form = $this->form();
        $driver = $manager->driver($form->getConfig()->getAutosaveDriver());
        $rawKey = $this->record?->getKey();
        $subjectId = is_int($rawKey) || is_string($rawKey) ? $rawKey : null;
        $autosaveKey = new AutosaveKey(
            formKey: $form->id(),
            ownerKey: $this->resolveOwnerKey(),
            subjectId: $subjectId,
            tenantId: $this->resolveTenantId(),
        );

        Assert::assertNull(
            $driver->find($autosaveKey),
            "Expected autosave for form [{$form->id()}] to be cleared.",
        );

        return $this;
    }

    public function assertSchemaMatchesSnapshot(string $snapshotPath, bool $update = false): static
    {
        $envUpdate = $update;
        if (! $envUpdate) {
            $flag = getenv('FORM_BUILDER_UPDATE_SNAPSHOTS');
            if ($flag === false && isset($_ENV['FORM_BUILDER_UPDATE_SNAPSHOTS']) && is_string($_ENV['FORM_BUILDER_UPDATE_SNAPSHOTS'])) {
                $flag = $_ENV['FORM_BUILDER_UPDATE_SNAPSHOTS'];
            }
            if ($flag === false && isset($_SERVER['FORM_BUILDER_UPDATE_SNAPSHOTS']) && is_string($_SERVER['FORM_BUILDER_UPDATE_SNAPSHOTS'])) {
                $flag = $_SERVER['FORM_BUILDER_UPDATE_SNAPSHOTS'];
            }
            $envUpdate = $flag === '1' || $flag === 'true';
        }

        SchemaSnapshotAssertion::assertMatches(
            schema: $this->lastSchema ?? $this->schema(),
            snapshotPath: $snapshotPath,
            update: $envUpdate,
        );

        return $this;
    }

    public function assertSubmissionStored(?Closure $assert = null): static
    {
        $submission = $this->resolveLastSubmission();
        Assert::assertNotNull(
            $submission,
            "Expected a submission to be stored for form [{$this->form()->id()}], but none was recorded.",
        );

        if ($assert !== null) {
            $assert($submission);
        }

        return $this;
    }

    public function assertSubmissionNotStored(): static
    {
        $submission = $this->resolveLastSubmission();
        if ($submission !== null) {
            Assert::fail(
                "Expected no submission to be stored for form [{$this->form()->id()}], but reference [{$submission->reference}] was recorded.",
            );
        }

        return $this;
    }

    public function assertReferenceMatches(string $pattern): static
    {
        $submission = $this->submission();
        Assert::assertMatchesRegularExpression(
            $pattern,
            $submission->reference,
            "Expected submission reference [{$submission->reference}] to match pattern [{$pattern}].",
        );

        return $this;
    }

    public function submission(): FormSubmission
    {
        $submission = $this->resolveLastSubmission();
        if ($submission === null) {
            Assert::fail(
                "Expected a stored submission for form [{$this->form()->id()}], but none was recorded.",
            );
        }

        return $submission;
    }

    public function assertSchemaArchived(): static
    {
        $this->withScopedTenant(function (): void {
            $form = $this->form();
            $archive = $this->resolveSchemaArchive();
            $hash = $archive->hash($form);

            Assert::assertNotNull(
                $archive->find($hash),
                "Expected schema version [{$hash}] for form [{$form->id()}] to be archived, but it was not found.",
            );
        });

        return $this;
    }

    public function withTempUpload(string $field, UploadedFile $file, ?ScanStatus $scan = null): static
    {
        $this->withScopedTenant(function () use ($field, $file, $scan): void {
            $realPath = $file->getRealPath();
            if (! is_string($realPath) || $realPath === '' || ! is_file($realPath)) {
                throw new InvalidArgumentException('Unable to read the uploaded file.');
            }

            $form = $this->form();
            $normalizedFieldPath = $this->normalizeFieldPath($field);
            $rawFileField = $this->findRawFileField($form->resolvedSchema(), $normalizedFieldPath, null);

            $this->capturedOwnerKey ??= ContextSigner::resolveOwnerKey($this->buildRequest('GET'));
            $ownerKey = $this->capturedOwnerKey;
            $normalizedTenantId = TenantContext::normalize($this->resolveTenantId());
            $tenantSegment = TenantContext::pathSegment($normalizedTenantId);

            $originalName = $this->sanitizeUploadOriginalName($file->getClientOriginalName());
            $clientExtension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
            $guessedExtension = strtolower((string) ($file->guessExtension() ?? ''));
            $storageExt = $this->resolveSafeUploadExtension($guessedExtension, $clientExtension);
            $rawLedgerExt = $storageExt !== '' ? $storageExt : ($clientExtension !== '' ? $clientExtension : $guessedExtension);
            $ledgerExt = $rawLedgerExt !== '' ? Str::substr($rawLedgerExt, 0, 16) : null;

            $mime = $this->detectUploadMime($file, $realPath);
            $rawClientMime = $file->getClientMimeType();
            $clientMime = $rawClientMime !== '' ? strtolower(trim($rawClientMime)) : null;
            $size = (int) ($file->getSize() ?: 0);
            $rawChecksum = hash_file('sha256', $realPath);
            $checksum = is_string($rawChecksum) ? $rawChecksum : null;
            [$width, $height] = $this->extractUploadImageDimensions($realPath, $mime);

            $tempDisk = $this->readConfigString('form-builder.uploads.temp_disk', 'local');
            $baseTempDir = trim($this->normalizeUploadPath($this->readConfigString('form-builder.uploads.temp_directory', 'form-builder/tmp')), '/');
            if ($baseTempDir === '') {
                $baseTempDir = 'form-builder/tmp';
            }
            $tempDir = $tenantSegment !== null ? $this->normalizeUploadPath($baseTempDir.'/'.$tenantSegment) : $baseTempDir;

            $uuid = strtolower(Str::uuid()->toString());
            $token = 'tmp_'.$uuid;
            $storedPath = $this->normalizeUploadPath($tempDir.'/'.$uuid.($storageExt !== '' ? '.'.$storageExt : ''));
            $metaPath = $this->normalizeUploadPath($tempDir.'/'.$uuid.'.meta.json');

            $now = CarbonImmutable::now('UTC');
            $expiresAt = $now->addHours($this->readConfigPositiveInt('form-builder.uploads.prune_after_hours', 24));
            $storage = Storage::disk($tempDisk);

            $this->writeStreamToDisk($storage, $storedPath, $realPath, 'Failed to store temporary upload file for testing.');

            $metaWritten = false;
            $quarantineWritten = false;
            $quarantineDisk = null;
            $quarantinePath = null;

            try {
                $metadata = [
                    'token' => $token,
                    'disk' => $tempDisk,
                    'ownerKey' => $ownerKey,
                    'tenantId' => $normalizedTenantId,
                    'formId' => $form->id(),
                    'fieldPath' => $normalizedFieldPath,
                    'originalName' => $originalName,
                    'mime' => $mime,
                    'size' => $size,
                    'width' => $width,
                    'height' => $height,
                    'storedPath' => $storedPath,
                    'createdAt' => $now->format(DATE_ATOM),
                ];

                $metaWritten = $storage->put($metaPath, json_encode($metadata, JSON_THROW_ON_ERROR));
                if (! $metaWritten) {
                    throw new RuntimeException('Failed to store temporary upload metadata for testing.');
                }

                if ($scan === ScanStatus::Infected) {
                    $quarantineDisk = $this->readConfigString('form-builder.file_scanning.quarantine.disk', $tempDisk);
                    $quarantineDir = trim(
                        $this->normalizeUploadPath($this->readConfigString('form-builder.file_scanning.quarantine.directory', 'form-builder/quarantine')),
                        '/',
                    );
                    if ($quarantineDir === '') {
                        $quarantineDir = 'form-builder/quarantine';
                    }
                    $quarantinePath = $this->normalizeUploadPath(
                        ($tenantSegment !== null ? $quarantineDir.'/'.$tenantSegment : $quarantineDir)
                        .'/'.$uuid
                        .($storageExt !== '' ? '.'.$storageExt : ''),
                    );

                    if ($this->hasFilesystemDisk($quarantineDisk)) {
                        $this->writeStreamToDisk(
                            Storage::disk($quarantineDisk),
                            $quarantinePath,
                            $realPath,
                            'Failed to write quarantined temporary upload file for testing.',
                        );
                        $quarantineWritten = true;
                    }
                }

                $ledger = $this->resolveTempUploadLedger();
                if ($ledger->isAvailable()) {
                    $status = match ($scan) {
                        ScanStatus::Clean => TempUploadStatus::Clean,
                        ScanStatus::Infected => TempUploadStatus::Quarantined,
                        ScanStatus::Error => TempUploadStatus::ScanFailed,
                        ScanStatus::Unscannable => TempUploadStatus::Rejected,
                        ScanStatus::Skipped, null => TempUploadStatus::Uploaded,
                    };

                    $ledger->create(new TempUploadData(
                        token: $token,
                        formKey: $form->id(),
                        fieldPath: $normalizedFieldPath,
                        ownerKey: $ownerKey,
                        disk: $tempDisk,
                        path: $storedPath,
                        originalName: $originalName,
                        size: $size,
                        expiresAt: $expiresAt,
                        tenantId: $normalizedTenantId,
                        status: $status,
                        transport: 'multipart_form',
                        clientMime: $clientMime,
                        detectedMime: $mime,
                        extension: $ledgerExt,
                        checksumSha256: $checksum,
                        scanDriver: $scan !== null ? 'fake' : null,
                        scanStatus: $scan?->value,
                        scanSignatures: $scan === ScanStatus::Infected ? ['Test.Simulated.Threat'] : null,
                        scanAttempts: $scan !== null && $scan !== ScanStatus::Skipped ? 1 : 0,
                        scannedAt: $scan !== null ? $now : null,
                        quarantineDisk: $quarantineDisk,
                        quarantinePath: $quarantinePath,
                    ));
                }
            } catch (Throwable $exception) {
                $storage->delete($storedPath);
                if ($metaWritten) {
                    $storage->delete($metaPath);
                }
                if ($quarantineWritten && $quarantineDisk !== null && $quarantinePath !== null) {
                    Storage::disk($quarantineDisk)->delete($quarantinePath);
                }

                throw $exception;
            }

            $this->tempUploadTokensByField[$normalizedFieldPath][] = $token;

            if ($rawFileField !== null && $rawFileField->isMultiple()) {
                $existing = PathResolver::get($this->values, $field);
                $next = is_array($existing) ? $existing : [];
                $next[] = $token;
                PathResolver::set($this->values, $field, $next);
            } else {
                PathResolver::set($this->values, $field, $token);
            }
        });

        return $this;
    }

    public function assertUploadQuarantined(string $field): static
    {
        $this->withScopedTenant(function () use ($field): void {
            $form = $this->form();
            $normalizedFieldPath = $this->normalizeFieldPath($field);
            $tokens = $this->collectUploadTokensForField($field, $normalizedFieldPath);

            Assert::assertNotEmpty(
                $tokens,
                "Expected at least one temporary upload token for field [{$field}] on form [{$form->id()}].",
            );

            $ledger = $this->resolveTempUploadLedger();
            if (! $ledger->isAvailable()) {
                Assert::fail(
                    'Cannot assert upload quarantine status because the temporary upload ledger table is not available.',
                );
            }

            $owner = UploadOwner::make(
                formKey: $form->id(),
                fieldPath: $normalizedFieldPath,
                ownerKey: $this->resolveOwnerKey(),
                tenantId: $this->resolveTenantId(),
            );

            $foundAny = false;
            $statuses = [];

            foreach ($tokens as $token) {
                $upload = $ledger->findByToken($token, $owner);
                if ($upload === null) {
                    $statuses[] = "{$token}=missing";

                    continue;
                }

                $foundAny = true;
                $statuses[] = "{$token}={$upload->status->value}";

                if ($upload->status === TempUploadStatus::Quarantined) {
                    return;
                }
            }

            $detail = $foundAny
                ? implode(', ', $statuses)
                : 'no matching ledger rows found ('.implode(', ', $statuses).')';

            Assert::fail(
                "Expected temporary upload for field [{$field}] on form [{$form->id()}] to be quarantined, got: {$detail}.",
            );
        });

        return $this;
    }

    /**
     * @param  array<string, string>  $feedback
     * @param  array<int|string, string>  $keysOrMessages
     */
    private function assertFeedbackMapMatches(array $feedback, array $keysOrMessages, string $kind): void
    {
        foreach ($keysOrMessages as $key => $value) {
            if (is_int($key)) {
                Assert::assertArrayHasKey(
                    $value,
                    $feedback,
                    "Expected {$kind} feedback for field [{$value}], but none was found.",
                );

                continue;
            }

            Assert::assertArrayHasKey(
                $key,
                $feedback,
                "Expected {$kind} feedback for field [{$key}], but none was found.",
            );

            $actual = $feedback[$key];
            Assert::assertTrue(
                $actual === $value || str_contains($actual, $value),
                "Expected field [{$key}] to have {$kind} feedback containing [{$value}], got: {$actual}",
            );
        }
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    private function hydrateFeedbackFromArray(array $data): void
    {
        if (isset($data['warnings']) && is_array($data['warnings'])) {
            foreach ($data['warnings'] as $path => $messages) {
                if (is_string($path) && is_array($messages)) {
                    $this->warnings[$path] = array_values(array_map(
                        static fn (mixed $msg): string => is_scalar($msg) ? (string) $msg : '',
                        $messages,
                    ));
                }
            }
        }

        if (isset($data['requiredWarnings']) && is_array($data['requiredWarnings'])) {
            $tokens = [];
            foreach ($data['requiredWarnings'] as $token) {
                if (is_string($token) && $token !== '') {
                    $tokens[] = $token;
                }
            }
            $this->requiredWarnings = $tokens;
        }

        if (isset($data['positive']) && is_array($data['positive'])) {
            foreach ($data['positive'] as $path => $message) {
                if (is_string($path) && is_string($message)) {
                    $this->positiveFeedback[$path] = $message;
                }
            }
        }

        if (isset($data['info']) && is_array($data['info'])) {
            foreach ($data['info'] as $path => $message) {
                if (is_string($path) && is_string($message)) {
                    $this->infoFeedback[$path] = $message;
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function effectiveState(): array
    {
        $schema = $this->lastSchema ?? $this->schema();
        $initial = is_array($schema['initialValues'] ?? null) ? $schema['initialValues'] : [];

        return $this->mergeState($initial, $this->values);
    }

    /**
     * @param  array<int|string, mixed>  $base
     * @param  array<int|string, mixed>  $override
     * @return array<string, mixed>
     */
    private function mergeState(array $base, array $override): array
    {
        $merged = $base;

        foreach ($override as $key => $value) {
            if (
                is_array($value)
                && ! array_is_list($value)
                && isset($merged[$key])
                && is_array($merged[$key])
                && ! array_is_list($merged[$key])
            ) {
                $merged[$key] = $this->mergeState($merged[$key], $value);

                continue;
            }

            $merged[$key] = $value;
        }

        /** @var array<string, mixed> $merged */
        return $merged;
    }

    /**
     * @return array{node: array<string, mixed>, visible: bool, readonly: bool}|null
     */
    private function locateFieldInSchema(string $path): ?array
    {
        $schema = $this->lastSchema ?? $this->schema();
        $nodes = $schema['schema'] ?? [];
        if (! is_array($nodes)) {
            return null;
        }

        $state = $this->effectiveState();
        $variables = $this->evaluateComputedVariables($schema, $state);
        $normalizedTarget = $this->normalizeFieldPath($path);
        $evaluator = new ConditionEvaluator;

        return $this->searchSerializedNodes(
            nodes: $nodes,
            targetPath: $normalizedTarget,
            state: $state,
            variables: $variables,
            evaluator: $evaluator,
            repeaterPrefix: null,
            ancestorVisible: true,
            ancestorReadonly: false,
        );
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function evaluateComputedVariables(array $schema, array $state): array
    {
        $rawVariables = $schema['computedVariables'] ?? null;
        if (! is_array($rawVariables) || $rawVariables === []) {
            return [];
        }

        $ui = is_array($schema['ui'] ?? null) ? $schema['ui'] : [];
        $timezone = isset($ui['timezone']) && is_string($ui['timezone']) && $ui['timezone'] !== ''
            ? $ui['timezone']
            : $this->form()->getConfig()->getTimezone();
        $today = CarbonImmutable::now($timezone)->toDateString();

        $formulaEvaluator = $this->container->bound(FormulaEvaluator::class)
            ? $this->container->make(FormulaEvaluator::class)
            : new FormulaEvaluator;

        /** @var array<string, mixed> $variables */
        $variables = [];

        foreach ($rawVariables as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $name = $entry['name'] ?? null;
            if (! is_string($name) || $name === '') {
                continue;
            }

            $formula = null;
            if (isset($entry['ast']) && is_array($entry['ast'])) {
                $formula = FormulaAst::fromArray($entry['ast']);
            } elseif (isset($entry['expression']) && is_string($entry['expression'])) {
                $formula = $entry['expression'];
            }

            if ($formula === null) {
                continue;
            }

            $variables[$name] = $formulaEvaluator->evaluate(
                formula: $formula,
                state: $state,
                frames: [],
                variables: $variables,
                today: $today,
            );
        }

        return $variables;
    }

    /**
     * @param  array<int|string, mixed>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $variables
     * @return array{node: array<string, mixed>, visible: bool, readonly: bool}|null
     */
    private function searchSerializedNodes(
        array $nodes,
        string $targetPath,
        array $state,
        array $variables,
        ConditionEvaluator $evaluator,
        ?string $repeaterPrefix,
        bool $ancestorVisible,
        bool $ancestorReadonly,
    ): ?array {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            /** @var array<string, mixed> $node */
            $conditions = is_array($node['conditions'] ?? null) ? $node['conditions'] : [];
            $visibleCondition = is_array($conditions['visible'] ?? null) ? $conditions['visible'] : null;
            $readonlyCondition = is_array($conditions['readonly'] ?? null) ? $conditions['readonly'] : null;

            $nodeVisible = $ancestorVisible;
            $nodeReadonly = $ancestorReadonly || (bool) ($node['readonly'] ?? false);

            if ($this->usesV2EvaluationContext()) {
                $evalContext = $this->buildEvaluationContext($state, $this->lastSchema ?? [], $variables);
                $nodeVisible = $nodeVisible && $evaluator->evaluateV2($visibleCondition, $evalContext);
                if (! $nodeReadonly && $readonlyCondition !== null) {
                    $nodeReadonly = $evaluator->evaluateV2($readonlyCondition, $evalContext);
                }
            } else {
                $nodeVisible = $nodeVisible && $evaluator->evaluate($visibleCondition, $state, [], $variables);
                if (! $nodeReadonly && $readonlyCondition !== null) {
                    $nodeReadonly = $evaluator->evaluate($readonlyCondition, $state, [], $variables);
                }
            }

            $nodeType = $node['nodeType'] ?? null;
            $nodePath = is_string($node['path'] ?? null) ? $node['path'] : (is_string($node['name'] ?? null) ? $node['name'] : '');
            $fullPath = $repeaterPrefix !== null && $nodePath !== ''
                ? "{$repeaterPrefix}.{$nodePath}"
                : $nodePath;

            if ($nodeType === 'container') {
                if ($fullPath === $targetPath) {
                    return [
                        'node' => $node,
                        'visible' => $nodeVisible,
                        'readonly' => $nodeReadonly,
                    ];
                }

                $children = is_array($node['children'] ?? null) ? $node['children'] : [];
                $component = $node['component'] ?? null;
                $nextRepeaterPrefix = ($component === 'repeater' || $component === 'table_repeater')
                    ? $fullPath
                    : $repeaterPrefix;

                $found = $this->searchSerializedNodes(
                    nodes: $children,
                    targetPath: $targetPath,
                    state: $state,
                    variables: $variables,
                    evaluator: $evaluator,
                    repeaterPrefix: $nextRepeaterPrefix,
                    ancestorVisible: $nodeVisible,
                    ancestorReadonly: $nodeReadonly,
                );

                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($fullPath === $targetPath) {
                return [
                    'node' => $node,
                    'visible' => $nodeVisible,
                    'readonly' => $nodeReadonly,
                ];
            }
        }

        return null;
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    private function findStep(array $nodes, string $stepName): ?Step
    {
        foreach ($nodes as $node) {
            if ($node instanceof Step && $node->getName() === $stepName) {
                return $node;
            }

            if ($node instanceof ContainerContract) {
                $found = $this->findStep($node->getChildren(), $stepName);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  list<string>  $paths
     */
    private function collectNodePaths(array $nodes, ?string $prefix, array &$paths): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Repeater) {
                $paths[] = $this->joinPath($prefix, $node->getName());

                continue;
            }

            if ($node instanceof Group) {
                $groupPrefix = $node->getPrefix();
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectNodePaths($node->getChildren(), $nextPrefix, $paths);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $this->collectNodePaths($node->getChildren(), $prefix, $paths);

                continue;
            }

            if ($node->getName() !== '') {
                $paths[] = $this->joinPath($prefix, $node->getName());
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    private function findRawOptionField(array $nodes, string $targetPath, ?string $prefix): ?AbstractOptionField
    {
        foreach ($nodes as $node) {
            if ($node instanceof Repeater) {
                $nextPrefix = $this->joinPath($prefix, $node->getName());
                $found = $this->findRawOptionField($node->getChildren(), $targetPath, $nextPrefix);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $found = $this->findRawOptionField($node->getChildren(), $targetPath, $nextPrefix);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof AbstractOptionField && $this->joinPath($prefix, $node->getName()) === $targetPath) {
                return $node;
            }
        }

        return null;
    }

    private function normalizeFieldPath(string $path): string
    {
        return preg_replace('/\.\d+\./', '.', $path) ?? $path;
    }

    private function joinPath(?string $prefix, string $segment): string
    {
        if ($prefix === null || $prefix === '') {
            return $segment;
        }

        return $segment === '' ? $prefix : "{$prefix}.{$segment}";
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     */
    private function buildRequest(string $method, array $payload = [], array $headers = []): Request
    {
        $endpoint = $this->form()->getConfig()->getEndpointUrl();
        $uri = $endpoint !== '' ? $endpoint : "/_form-builder/{$this->form()->id()}/test";

        $request = Request::create($uri, $method, $payload);
        $request->headers->set('Accept', 'application/json');

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        if ($this->capturedContextToken !== null) {
            $request->headers->set('X-Form-Context-Token', $this->capturedContextToken);
        }

        if ($this->botClearanceToken !== null) {
            $request->headers->set(BotClearanceToken::HEADER, $this->botClearanceToken);
        }

        if ($this->accessGrantHeader !== null) {
            $request->headers->set('X-Form-Access', $this->accessGrantHeader);
        }

        $request->setLaravelSession($this->resolveSession());
        $request->setUserResolver(fn (): ?Authenticatable => $this->user);

        return $request;
    }

    private function resolveSession(): Session
    {
        if ($this->sessionStore !== null) {
            return $this->sessionStore;
        }

        if ($this->container->bound('session.store')) {
            $session = $this->container->make('session.store');
            if (! $session->isStarted()) {
                $session->start();
            }

            $this->sessionStore = $session;

            return $session;
        }

        $store = new Store('fb_test', new ArraySessionHandler(120), Str::random(40));
        $store->start();
        $this->sessionStore = $store;

        return $store;
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function withScopedTenant(Closure $callback): mixed
    {
        if (! $this->hasTenantOverride || ! $this->container->bound(FormBuilderRegistry::class)) {
            return $callback();
        }

        $registry = $this->container->make(FormBuilderRegistry::class);
        $previous = $registry->getTenantResolverCallback();
        $tenantId = $this->tenantId;
        $registry->resolveTenantUsing(static fn (?Request $request = null): int|string|null => $tenantId);

        try {
            return $callback();
        } finally {
            $registry->resolveTenantUsing($previous);
        }
    }

    private function resolveTenantId(): int|string|null
    {
        if ($this->hasTenantOverride) {
            return $this->tenantId;
        }

        $context = $this->container->bound(TenantContext::class)
            ? $this->container->make(TenantContext::class)
            : new TenantContext($this->container);

        return $context->resolve();
    }

    private function resolveOwnerKey(): string
    {
        if ($this->capturedOwnerKey !== null) {
            return $this->capturedOwnerKey;
        }

        $request = $this->buildRequest('GET');

        return ContextSigner::resolveOwnerKey($request);
    }

    private function invalidateSchemaCache(): void
    {
        $this->lastSchema = null;
        $this->capturedContextToken = null;
        $this->capturedOwnerKey = null;
    }

    private function resolveLastSubmission(): ?FormSubmission
    {
        if ($this->hasSubmitted) {
            return $this->capturedSubmission;
        }

        return $this->resolveStoreLastRecorded($this->form()->id());
    }

    private function resolveStoreLastRecorded(string $formKey): ?FormSubmission
    {
        if (! $this->container->bound(SubmissionStore::class)) {
            return null;
        }

        return $this->container->make(SubmissionStore::class)->lastRecorded($formKey);
    }

    private function resolveSchemaArchive(): SchemaArchiveContract
    {
        if ($this->container->bound(SchemaArchiveContract::class)) {
            return $this->container->make(SchemaArchiveContract::class);
        }

        if ($this->container->bound(SchemaArchive::class)) {
            return $this->container->make(SchemaArchive::class);
        }

        return new SchemaArchive($this->container);
    }

    private function resolveTempUploadLedger(): TempUploadRepositoryContract
    {
        if ($this->container->bound(TempUploadRepositoryContract::class)) {
            return $this->container->make(TempUploadRepositoryContract::class);
        }

        if ($this->container->bound(TempUploadLedger::class)) {
            return $this->container->make(TempUploadLedger::class);
        }

        return new TempUploadLedger($this->container);
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    private function findRawFileField(array $nodes, string $targetPath, ?string $prefix): ?FileUpload
    {
        foreach ($nodes as $node) {
            if ($node instanceof Repeater) {
                $nextPrefix = $this->joinPath($prefix, $node->getName());
                $found = $this->findRawFileField($node->getChildren(), $targetPath, $nextPrefix);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $found = $this->findRawFileField($node->getChildren(), $targetPath, $nextPrefix);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof FileUpload && $this->joinPath($prefix, $node->getName()) === $targetPath) {
                return $node;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function collectUploadTokensForField(string $field, string $normalizedFieldPath): array
    {
        $tokens = [];
        $value = PathResolver::get($this->values, $field);

        if (is_string($value) && str_starts_with($value, 'tmp_')) {
            $tokens[] = $value;
        } elseif (is_array($value)) {
            foreach ($value as $item) {
                if (is_string($item) && str_starts_with($item, 'tmp_')) {
                    $tokens[] = $item;
                } elseif (is_array($item) && isset($item['token']) && is_string($item['token']) && str_starts_with($item['token'], 'tmp_')) {
                    $tokens[] = $item['token'];
                }
            }
        }

        if ($tokens === []) {
            return $this->tempUploadTokensByField[$normalizedFieldPath] ?? [];
        }

        return $tokens;
    }

    private function sanitizeUploadOriginalName(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/', '', $base) ?? 'upload';
        $trimmed = trim($cleaned);

        return $trimmed !== '' ? Str::substr($trimmed, 0, 255) : 'upload';
    }

    private function resolveSafeUploadExtension(string $guessedExtension, string $clientExtension): string
    {
        if (
            $guessedExtension !== ''
            && preg_match('/^[a-z0-9]{1,10}$/', $guessedExtension) === 1
            && ! in_array($guessedExtension, self::BLOCKED_UPLOAD_EXTENSIONS, true)
        ) {
            return $guessedExtension;
        }

        if (
            $clientExtension !== ''
            && preg_match('/^[a-z0-9]{1,10}$/', $clientExtension) === 1
            && ! in_array($clientExtension, self::BLOCKED_UPLOAD_EXTENSIONS, true)
        ) {
            return $clientExtension;
        }

        return '';
    }

    private function detectUploadMime(UploadedFile $file, string $realPath): string
    {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detected = $finfo->file($realPath);
        if (is_string($detected) && $detected !== '') {
            return strtolower(trim($detected));
        }

        $fallback = $file->getMimeType();

        return is_string($fallback) && $fallback !== '' ? strtolower(trim($fallback)) : 'application/octet-stream';
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    private function extractUploadImageDimensions(string $realPath, string $mime): array
    {
        if (! str_starts_with($mime, 'image/') || $mime === 'image/svg+xml') {
            return [null, null];
        }

        $info = @getimagesize($realPath);
        if (! is_array($info)) {
            return [null, null];
        }

        return [
            $info[0] > 0 ? $info[0] : null,
            $info[1] > 0 ? $info[1] : null,
        ];
    }

    private function writeStreamToDisk(Filesystem $disk, string $path, string $realPath, string $failureMessage): void
    {
        $stream = fopen($realPath, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Unable to open the uploaded file for storage.');
        }

        try {
            $written = $disk->writeStream($path, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (! $written) {
            throw new RuntimeException($failureMessage);
        }
    }

    private function normalizeUploadPath(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $collapsed = preg_replace('#/+#', '/', $normalized);

        return is_string($collapsed) ? $collapsed : $normalized;
    }

    private function readConfigString(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }

    private function readConfigPositiveInt(string $key, int $default): int
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);
        if (is_int($value) && $value >= 1) {
            return $value;
        }

        return is_numeric($value) && (int) $value >= 1 ? (int) $value : $default;
    }

    // -------------------------------------------------------------------------
    // Wave 4C — E04 Bot Detection helpers
    // -------------------------------------------------------------------------

    public function withBotToken(string $detector, string $token): self
    {
        $this->botDetectorPayloads[$detector] = ['token' => $token];
        $this->hasBotOverride = true;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function withBotPayload(string $detector, array $payload): self
    {
        $this->botDetectorPayloads[$detector] = $payload;
        $this->hasBotOverride = true;

        return $this;
    }

    public function withBotStepUp(string $detector, string $token = 'fake-pass'): self
    {
        $this->botStepUpPayload = [
            'name' => $detector,
            'token' => $token,
        ];
        $this->hasBotOverride = true;

        return $this;
    }

    public function withBotClearance(string $clearance): self
    {
        $this->botClearanceToken = $clearance;

        return $this;
    }

    public function withoutBotDetection(): self
    {
        $this->botDetectionDisabled = true;

        return $this;
    }

    public function assertBotDecision(BotDecision|string $decision): self
    {
        $expected = $decision instanceof BotDecision ? $decision->value : strtolower(trim($decision));
        $actual = $this->resolveObservedBotDecision();

        Assert::assertNotNull(
            $actual,
            "Expected bot decision [{$expected}], but no bot detection verdict, metadata, or error response was captured.",
        );
        Assert::assertSame(
            $expected,
            $actual,
            "Expected bot decision [{$expected}], got [{$actual}].",
        );

        return $this;
    }

    public function assertBotPassed(): self
    {
        return $this->assertBotDecision(BotDecision::Allow);
    }

    public function assertBotBlocked(?string $reason = null): self
    {
        $this->assertBotDecision(BotDecision::Block);

        if ($reason !== null) {
            $actualReason = $this->resolveObservedBotReason();
            Assert::assertSame(
                $reason,
                $actualReason,
                "Expected bot block reason [{$reason}], got [".($actualReason ?? 'null').'].',
            );
        }

        return $this;
    }

    public function assertBotChallenged(?string $stepUp = null): self
    {
        $this->assertBotDecision(BotDecision::Challenge);

        if ($stepUp !== null) {
            $actualStepUp = $this->lastBotChallenge?->stepUpDetector;
            if ($actualStepUp === null || $actualStepUp === '') {
                $body = $this->decodedResponseArray();
                $details = is_array($body['details'] ?? null) ? $body['details'] : [];
                $actualStepUp = isset($details['stepUp']) && is_string($details['stepUp']) ? $details['stepUp'] : null;
            }

            Assert::assertSame(
                $stepUp,
                $actualStepUp,
                "Expected bot step-up detector [{$stepUp}], got [".($actualStepUp ?? 'null').'].',
            );
        }

        return $this;
    }

    public function assertBotSkipped(?string $reason = null): self
    {
        $meta = $this->capturedBotMeta();
        $skipped = ($meta['skipped'] ?? false) === true;

        Assert::assertTrue($skipped, 'Expected bot detection to be skipped, but it was not marked skipped.');

        if ($reason !== null) {
            $actual = isset($meta['skipReason']) && is_string($meta['skipReason'])
                ? $meta['skipReason']
                : (isset($meta['primary_reason']) && is_string($meta['primary_reason']) ? $meta['primary_reason'] : null);

            Assert::assertSame(
                $reason,
                $actual,
                "Expected bot skip reason [{$reason}], got [".($actual ?? 'null').'].',
            );
        }

        return $this;
    }

    public function assertBotDegraded(): self
    {
        $meta = $this->capturedBotMeta();
        $degraded = $this->lastBotDegraded !== null
            || ($this->lastBotVerdict->degraded ?? false)
            || (($meta['degraded'] ?? false) === true);

        Assert::assertTrue($degraded, 'Expected bot detection to be degraded, but no degraded verdict or event was captured.');

        return $this;
    }

    // -------------------------------------------------------------------------
    // Wave 4C — E05 Access, Invitations, OTP, Moderation, Duplicates, Recovery
    // -------------------------------------------------------------------------

    public function unlockWith(string $password): self
    {
        $this->withScopedTenant(function () use ($password): void {
            $form = $this->form();
            $gates = $this->extractAccessGates($form);
            $passwordGate = null;

            foreach ($gates as $gate) {
                if ($gate instanceof PasswordAccessGate) {
                    $passwordGate = $gate;
                    break;
                }
            }

            if ($passwordGate === null) {
                Assert::fail("Form [{$form->id()}] does not configure a password access gate.");
            }

            $request = $this->buildRequest('POST');
            $context = new FormAccessContext(
                formKey: $form->id(),
                tenantId: $this->resolveTenantId(),
                request: $request,
                user: $this->user,
                form: $form,
                accessGrantHeader: $this->accessGrantHeader,
            );

            $passwordGate->attemptUnlock($context, $password, botTokenVerified: true);
            $this->invalidateSchemaCache();
        });

        return $this;
    }

    public function withInvitation(FormInvitation|string $invitationOrToken): self
    {
        $this->withScopedTenant(function () use ($invitationOrToken): void {
            $form = $this->form();
            $tenantId = TenantContext::normalize($this->resolveTenantId());

            if ($invitationOrToken instanceof FormInvitation) {
                $invitation = $invitationOrToken;
            } else {
                $manager = $this->container->bound(InvitationManager::class)
                    ? $this->container->make(InvitationManager::class)
                    : new InvitationManager;

                $invitation = $manager->findByToken($invitationOrToken, $form->id(), $tenantId);
                if ($invitation === null) {
                    Assert::fail("Unable to resolve invitation token for form [{$form->id()}].");
                }
            }

            $this->resolveSession()->put(
                FormAccess::sessionGrantKey($form->id(), 'invitation', $tenantId),
                ['invitation_id' => $invitation->id],
            );
            $this->invalidateSchemaCache();
        });

        return $this;
    }

    /**
     * @param  array<string, mixed>|string  $grant
     */
    public function withAccessGrant(string $gate, array|string $grant = []): self
    {
        if (is_string($grant)) {
            $this->accessGrantHeader = $grant;
            $this->invalidateSchemaCache();

            return $this;
        }

        $this->withScopedTenant(function () use ($gate, $grant): void {
            $form = $this->form();
            $tenantId = TenantContext::normalize($this->resolveTenantId());
            $sessionKey = FormAccess::sessionGrantKey($form->id(), $gate, $tenantId);
            $data = $grant;

            if ($gate === PasswordAccessGate::GATE_KEY && ! isset($data['fp'])) {
                foreach ($this->extractAccessGates($form) as $candidate) {
                    if ($candidate instanceof PasswordAccessGate) {
                        $request = $this->buildRequest('GET');
                        $context = new FormAccessContext(
                            formKey: $form->id(),
                            tenantId: $tenantId,
                            request: $request,
                            user: $this->user,
                            form: $form,
                        );
                        $headless = $candidate->issueHeadlessGrant($context);
                        if ($headless !== null) {
                            $this->accessGrantHeader = $headless;
                            $this->invalidateSchemaCache();

                            return;
                        }
                    }
                }
            }

            if (! isset($data['exp'])) {
                $data['exp'] = CarbonImmutable::now('UTC')->addHours(12)->getTimestamp();
            }

            $this->resolveSession()->put($sessionKey, $data);
            $this->invalidateSchemaCache();
        });

        return $this;
    }

    public function assertLocked(?string $reason = null): self
    {
        $body = $this->decodedResponseArray();
        if (($body['code'] ?? null) === FormErrorCode::AccessLocked->value) {
            if ($reason !== null) {
                $details = is_array($body['details'] ?? null) ? $body['details'] : [];
                $actualReason = isset($details['reason']) && is_string($details['reason']) ? $details['reason'] : null;
                Assert::assertSame(
                    $reason,
                    $actualReason,
                    "Expected lock reason [{$reason}], got [".($actualReason ?? 'null').'].',
                );
            }

            return $this;
        }

        $schema = $this->lastSchema ?? $this->schema();
        $access = is_array($schema['access'] ?? null) ? $schema['access'] : null;
        $state = is_array($access) && isset($access['state']) && is_string($access['state']) ? $access['state'] : null;

        Assert::assertSame(
            'locked',
            $state,
            'Expected form to be locked, got state ['.($state ?? 'null').'].',
        );

        if ($reason !== null) {
            $actualReason = isset($access['reason']) && is_string($access['reason'])
                ? $access['reason']
                : null;
            Assert::assertSame(
                $reason,
                $actualReason,
                "Expected lock reason [{$reason}], got [".($actualReason ?? 'null').'].',
            );
        }

        return $this;
    }

    public function withExpiredContext(int $seconds = 60): self
    {
        if ($this->capturedContextToken === null) {
            $this->schema();
        }

        if ($this->capturedContextToken === null) {
            Assert::fail('Unable to mint an expired context token because schema() did not produce one.');
        }

        $decoded = json_decode(Crypt::decryptString($this->capturedContextToken), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            Assert::fail('Captured context token payload did not decode to an array.');
        }

        $expiredAt = CarbonImmutable::now('UTC')->getTimestamp() - max(1, $seconds);
        $decoded['expiresAt'] = $expiredAt;
        $issuedAt = isset($decoded['issuedAt']) && is_int($decoded['issuedAt']) ? $decoded['issuedAt'] : $expiredAt - 60;
        $decoded['issuedAt'] = min($issuedAt, $expiredAt - 60);

        $this->capturedContextToken = ContextSigner::issue(ContextTokenPayload::fromArray($decoded));

        return $this;
    }

    public function withVerifiedField(string $field, ?string $value = null): self
    {
        if ($value !== null) {
            PathResolver::set($this->values, $field, $value);
        }

        $this->withScopedTenant(function () use ($field, $value): void {
            $normalizedPath = $this->normalizeFieldPath($field);
            $this->preverifiedFields[$normalizedPath] = true;

            $rawValue = $value ?? PathResolver::get($this->values, $field);
            if (! is_string($rawValue) || trim($rawValue) === '') {
                return;
            }

            if (! $this->container->bound(VerificationService::class)) {
                return;
            }

            $service = $this->container->make(VerificationService::class);
            $rawField = $this->findRawField($this->form()->resolvedSchema(), $normalizedPath, null);
            $channel = 'email';
            if ($rawField !== null) {
                $cfg = $this->extractFieldVerificationConfig($rawField);
                if ($cfg !== null) {
                    $channel = $cfg->channel;
                }
            }

            $normalizedTenant = TenantContext::normalize($this->resolveTenantId());
            $idempotencyKey = $this->resolveIdempotencyKeyForVerification();
            $contextFp = $service->contextFingerprint($idempotencyKey);
            $now = CarbonImmutable::now('UTC');
            $normalizedTarget = $channel === 'sms'
                ? '+'.(preg_replace('/\D+/', '', trim($rawValue)) ?? '')
                : mb_strtolower(trim($rawValue), 'UTF-8');

            try {
                $row = new FormVerification;
                $row->fill([
                    'tenant_id' => $normalizedTenant,
                    'form_key' => $this->form()->id(),
                    'field_path' => $normalizedPath,
                    'channel' => $channel,
                    'target_hash' => $service->blindIndex($channel, $normalizedTarget),
                    'target_hint' => $channel === 'sms' ? '••••' : '•••@•••',
                    'code_hash' => $service->hashCode('000000'),
                    'attempts' => 0,
                    'max_attempts' => 5,
                    'send_count' => 1,
                    'last_sent_at' => $now,
                    'expires_at' => $now->addMinutes(30),
                    'verified_at' => $now,
                    'context_fingerprint' => $contextFp,
                    'session_hash' => $service->hashSession($this->resolveSession()->getId()),
                ]);
                $row->save();

                $this->verificationTokens[$normalizedPath] = $service->issueToken($row, $contextFp);
            } catch (Throwable) {
                // Keep preverifiedFields marker even if verification table is not migrated in unit tests.
            }
        });

        return $this;
    }

    public function verifyField(string $field, ?string $value = null): self
    {
        if ($value !== null) {
            PathResolver::set($this->values, $field, $value);
        }

        $this->withScopedTenant(function () use ($field): void {
            $normalizedPath = $this->normalizeFieldPath($field);
            $rawValue = PathResolver::get($this->values, $field);
            if (! is_string($rawValue) || trim($rawValue) === '') {
                Assert::fail("Cannot verify field [{$field}] because its value is empty.");
            }

            if (! $this->container->bound(VerificationService::class)) {
                Assert::fail('VerificationService is not bound in the container.');
            }

            $service = $this->container->make(VerificationService::class);
            if (! $service->isFaking()) {
                Assert::fail('Call FormBuilder::fakeVerification() or VerificationService::fake() before using verifyField().');
            }

            $rawField = $this->findRawField($this->form()->resolvedSchema(), $normalizedPath, null);
            if (! $rawField instanceof FieldContract) {
                Assert::fail("Field [{$field}] was not found on form [{$this->form()->id()}].");
            }

            $fieldConfig = $this->extractFieldVerificationConfig($rawField) ?? new FieldVerificationConfig(channel: 'email');
            $idempotencyKey = $this->resolveIdempotencyKeyForVerification();
            $sessionId = $this->resolveSession()->getId();
            $tenantId = $this->resolveTenantId();

            $sent = $service->send(
                formKey: $this->form()->id(),
                tenantId: $tenantId,
                field: $rawField,
                fieldPath: $normalizedPath,
                rawValue: $rawValue,
                idempotencyKey: $idempotencyKey,
                fieldConfig: $fieldConfig,
                sessionId: $sessionId,
                ip: '127.0.0.1',
                user: $this->user,
            );

            if ($sent['status'] === 'verified') {
                $this->verificationTokens[$normalizedPath] = $sent['verificationToken'];
                $this->preverifiedFields[$normalizedPath] = true;

                return;
            }

            $code = $service->codeFor($normalizedPath);
            if ($code === null) {
                Assert::fail("Fake verification service did not record a code for field [{$normalizedPath}].");
            }

            $confirmed = $service->confirm(
                verificationId: $sent['verificationId'],
                formKey: $this->form()->id(),
                tenantId: $tenantId,
                fieldPath: $normalizedPath,
                code: $code,
                idempotencyKey: $idempotencyKey,
                sessionId: $sessionId,
            );

            $this->verificationTokens[$normalizedPath] = $confirmed['verificationToken'];
            $this->preverifiedFields[$normalizedPath] = true;
        });

        return $this;
    }

    public function assertFieldRequiresVerification(string $field): self
    {
        $normalizedPath = $this->normalizeFieldPath($field);

        if (isset($this->errors[$field]) || isset($this->errors[$normalizedPath])) {
            return $this;
        }

        $found = $this->locateFieldInSchema($field);
        $verification = is_array($found['node']['verification'] ?? null) ? $found['node']['verification'] : null;
        if (is_array($verification) && ($verification['required'] ?? false) === true) {
            return $this;
        }

        $rawField = $this->findRawField($this->form()->resolvedSchema(), $normalizedPath, null);
        $config = $rawField !== null ? $this->extractFieldVerificationConfig($rawField) : null;
        if ($config !== null && $config->required) {
            return $this;
        }

        Assert::fail("Expected field [{$field}] to require verification, but neither validation errors nor verification configuration indicated it.");
    }

    public function assertFieldVerified(string $field): self
    {
        $normalizedPath = $this->normalizeFieldPath($field);

        if (isset($this->preverifiedFields[$normalizedPath]) || isset($this->verificationTokens[$normalizedPath])) {
            return $this;
        }

        $found = $this->locateFieldInSchema($field);
        $verification = is_array($found['node']['verification'] ?? null) ? $found['node']['verification'] : null;
        if (is_array($verification) && isset($verification['preverified'])) {
            return $this;
        }

        $hasDbRow = false;
        try {
            $hasDbRow = FormVerification::query()
                ->where('form_key', $this->form()->id())
                ->where('field_path', $normalizedPath)
                ->whereNotNull('verified_at')
                ->forTenant($this->resolveTenantId())
                ->exists();
        } catch (Throwable) {
            $hasDbRow = false;
        }

        Assert::assertTrue($hasDbRow, "Expected field [{$field}] to be verified, but no verified state or row was found.");

        return $this;
    }

    public function assertModerationWarning(string $field, ?string $category = null): self
    {
        $hasWarning = isset($this->warnings[$field]) && $this->warnings[$field] !== [];
        $metaFlags = $this->capturedModerationFlags();
        $matchingFlag = $this->hasMatchingModerationFlag($metaFlags, $field, $category);

        if ($category === null) {
            Assert::assertTrue(
                $hasWarning || $matchingFlag,
                "Expected moderation warning for field [{$field}], but none was found.",
            );

            return $this;
        }

        $textMatched = false;
        foreach ($this->warnings[$field] ?? [] as $message) {
            if (stripos($message, $category) !== false) {
                $textMatched = true;
                break;
            }
        }

        Assert::assertTrue(
            $matchingFlag || $textMatched,
            "Expected moderation warning for field [{$field}] with category [{$category}], but none was found.",
        );

        return $this;
    }

    public function assertModerationBlocked(string $field): self
    {
        Assert::assertFalse($this->successful, "Expected submission to be blocked by moderation on field [{$field}], but it succeeded.");
        Assert::assertArrayHasKey(
            $field,
            $this->errors,
            "Expected moderation block error for field [{$field}], but none was found.",
        );

        return $this;
    }

    public function assertContentFlagged(string $field, ?string $category = null): self
    {
        $matched = false;

        foreach ($this->capturedContentFlags as $event) {
            if ($this->hasMatchingModerationFlag($event->flags, $field, $category)) {
                $matched = true;
                break;
            }
        }

        if (! $matched) {
            $matched = $this->hasMatchingModerationFlag($this->capturedModerationFlags(), $field, $category);
        }

        $detail = $category !== null ? " with category [{$category}]" : '';
        Assert::assertTrue($matched, "Expected field [{$field}] to be flagged by moderation{$detail}, but no matching flag was recorded.");

        return $this;
    }

    public function assertFieldFlagged(string $field, ?string $category = null): self
    {
        return $this->assertContentFlagged($field, $category);
    }

    public function assertDuplicateWarning(string $field): self
    {
        Assert::assertArrayHasKey(
            $field,
            $this->warnings,
            "Expected duplicate warning for field [{$field}], but none was found.",
        );
        Assert::assertNotEmpty(
            $this->warnings[$field],
            "Expected non-empty duplicate warning for field [{$field}].",
        );

        return $this;
    }

    public function assertNoDuplicateWarning(string $field): self
    {
        Assert::assertArrayNotHasKey(
            $field,
            $this->warnings,
            "Expected no duplicate warning for field [{$field}], got: ".implode('; ', $this->warnings[$field] ?? []),
        );

        return $this;
    }

    public function assertDuplicateSuspected(?string $field = null): self
    {
        $matched = false;

        foreach ($this->capturedDuplicates as $event) {
            if ($field === null || $event->field === $field) {
                $matched = true;
                break;
            }
        }

        if (! $matched && $field === null) {
            $submission = $this->resolveLastSubmission();
            $rawMeta = $submission?->getAttribute('meta');
            $meta = is_array($rawMeta) ? $rawMeta : [];
            $dupMeta = is_array($meta['duplicates'] ?? null) ? $meta['duplicates'] : [];
            $matched = ($dupMeta['suspected'] ?? false) === true;
        }

        $detail = $field !== null ? " for field [{$field}]" : '';
        Assert::assertTrue($matched, "Expected duplicate suspicion{$detail}, but none was recorded.");

        return $this;
    }

    // -------------------------------------------------------------------------
    // Wave 4C — E06 Compliance, Privacy, Legal Holds & Masked Reveal helpers
    // -------------------------------------------------------------------------

    public function mode(FormMode $mode): self
    {
        $this->modeOverride = $mode;
        if ($this->formInstance !== null) {
            $reflection = new ReflectionObject($this->formInstance);
            if ($reflection->hasMethod('mode')) {
                $reflection->getMethod('mode')->invoke($this->formInstance, $mode);
            }
        }
        $this->invalidateSchemaCache();

        return $this;
    }

    public function withLegalHold(
        LegalHoldScope $scope,
        string $reason = 'Test legal hold',
        ?DateTimeInterface $expiresAt = null,
    ): self {
        $this->withScopedTenant(function () use ($scope, $reason, $expiresAt): void {
            $service = $this->container->bound(LegalHoldService::class)
                ? $this->container->make(LegalHoldService::class)
                : new LegalHoldService(container: $this->container);

            $this->placedLegalHolds[] = $service->place(
                scope: $scope,
                reason: $reason,
                by: $this->user,
                expiresAt: $expiresAt,
                tenantId: $this->resolveTenantId(),
            );
        });

        return $this;
    }

    public function assertFieldPii(string $path, PiiCategoryContract|string ...$categories): self
    {
        $field = $this->requireRawAbstractField($path);
        $actualKeys = array_map(
            static fn (PiiCategoryContract $cat): string => $cat->key(),
            $field->getPiiCategories(),
        );

        Assert::assertNotEmpty($actualKeys, "Expected field [{$path}] to be tagged as PII, but it has no PII categories.");

        foreach ($categories as $expected) {
            $key = $expected instanceof PiiCategoryContract ? $expected->key() : $expected;
            Assert::assertContains(
                $key,
                $actualKeys,
                "Expected field [{$path}] to carry PII category [{$key}], got: ".implode(', ', $actualKeys),
            );
        }

        return $this;
    }

    public function assertFieldSensitivity(string $path, Sensitivity $expected): self
    {
        $resolved = $this->resolveFieldPrivacy($path);
        $actual = $resolved['sensitivity'];

        Assert::assertSame(
            $expected,
            $actual,
            "Expected field [{$path}] sensitivity [{$expected->value}], got [".($actual->value ?? 'null').'].',
        );

        return $this;
    }

    public function assertFieldEncryptedAtRest(string $path): self
    {
        $resolved = $this->resolveFieldPrivacy($path);

        Assert::assertTrue(
            $resolved['encrypted'],
            "Expected field [{$path}] to be encrypted at rest.",
        );

        return $this;
    }

    public function assertFieldExcludedFromTelemetry(string $path): self
    {
        $resolved = $this->resolveFieldPrivacy($path);

        Assert::assertTrue(
            $resolved['excludeFromTelemetryValues'],
            "Expected field [{$path}] to be excluded from telemetry values.",
        );

        return $this;
    }

    public function assertSubjectIdentifier(string $path, SubjectIdentifierType|string|null $expectedType = null): self
    {
        $field = $this->requireRawAbstractField($path);
        Assert::assertTrue($field->isSubjectIdentifier(), "Expected field [{$path}] to be marked as a subject identifier.");

        if ($expectedType !== null) {
            $expected = $expectedType instanceof SubjectIdentifierType ? $expectedType->value : strtolower(trim($expectedType));
            $actual = $field->getSubjectIdentifierType();
            Assert::assertSame(
                $expected,
                $actual,
                "Expected field [{$path}] subject identifier type [{$expected}], got [".($actual ?? 'null').'].',
            );
        }

        return $this;
    }

    public function assertFieldMasked(string $path, ?string $expectedDisplay = null): self
    {
        $schema = $this->lastSchema ?? $this->schema();
        $initial = is_array($schema['initialValues'] ?? null) ? $schema['initialValues'] : [];
        $value = PathResolver::get($initial, $path);
        $masked = is_array($value) ? MaskedValue::fromArray($value) : null;

        Assert::assertNotNull(
            $masked,
            "Expected field [{$path}] in initialValues to be a MaskedValue payload.",
        );

        if ($expectedDisplay !== null) {
            Assert::assertSame(
                $expectedDisplay,
                $masked->display,
                "Expected masked display [{$expectedDisplay}] for field [{$path}], got [{$masked->display}].",
            );
        }

        return $this;
    }

    public function reveal(string $path, ?string $reason = null): self
    {
        $this->hasRevealAttempt = true;
        $this->lastRevealedValue = null;
        $this->lastRevealError = null;

        $this->withScopedTenant(function () use ($path, $reason): void {
            $schema = $this->lastSchema ?? $this->schema();
            $initial = is_array($schema['initialValues'] ?? null) ? $schema['initialValues'] : [];
            $value = PathResolver::get($initial, $path);
            $masked = is_array($value) ? MaskedValue::fromArray($value) : null;

            if ($masked === null) {
                Assert::fail("Cannot reveal field [{$path}] because its initialValues entry is not a MaskedValue payload.");
            }

            $field = $this->requireRawAbstractField($path);
            $resolved = $this->resolveFieldPrivacy($path);
            $revealService = $this->container->make(RevealService::class);
            $form = $this->form();
            $record = $this->record;
            $authContext = [
                'user' => $this->user,
                'record' => $record,
                'form' => $form,
                'request' => null,
            ];
            $canSee = CapabilityAllowlistCollector::nodeCanBeSeen($field, $authContext);

            $result = $revealService->reveal(
                maskToken: $masked->maskToken,
                tenantId: $this->resolveTenantId(),
                formKey: $form->id(),
                fieldPath: $this->normalizeFieldPath($path),
                viewerKey: $this->resolveOwnerKey(),
                viewer: $this->user,
                subject: $record,
                canSee: $canSee,
                ability: $resolved['revealAbility'],
                reasonPolicy: $resolved['revealReason'],
                reason: $reason,
                remaskAfterSeconds: $resolved['remaskAfter'],
                categories: $resolved['categories'],
                valueLoader: fn (): mixed => $this->loadRecordFieldValue($path),
                ipAddress: '127.0.0.1',
                userAgent: 'TestableForm',
            );

            $this->lastRevealedValue = $result['value'];
        });

        return $this;
    }

    public function assertRevealForbidden(string $path, ?string $reason = null): self
    {
        try {
            $this->reveal($path, $reason);
            Assert::fail("Expected reveal of field [{$path}] to be forbidden, but it succeeded.");
        } catch (InvalidPrivacyStateException $exception) {
            $this->lastRevealError = $exception;
            Assert::assertTrue(
                $exception->errorCode === FormErrorCode::RevealForbidden->value || $exception->statusCode === 403,
                "Expected reveal of field [{$path}] to fail with reveal_forbidden (403), got [{$exception->errorCode}] ({$exception->statusCode}).",
            );
        }

        return $this;
    }

    public function assertRevealed(mixed $expected): self
    {
        Assert::assertTrue($this->hasRevealAttempt, 'Expected reveal() to be called before assertRevealed().');
        Assert::assertNull($this->lastRevealError, 'Expected reveal() to succeed, but an error occurred.');
        Assert::assertSame($expected, $this->lastRevealedValue);

        return $this;
    }

    public function assertAccessLogged(string $path, string $action = 'reveal'): self
    {
        $normalizedPath = $this->normalizeFieldPath($path);
        $query = FormFieldAccessLog::query()
            ->where('form_key', $this->form()->id())
            ->where('field_path', $normalizedPath)
            ->where('action', $action)
            ->forTenant($this->resolveTenantId());

        if ($this->record instanceof FormSubmission) {
            $query->where('submission_id', $this->record->id);
        }

        Assert::assertTrue(
            $query->exists(),
            "Expected a FormFieldAccessLog entry for field [{$normalizedPath}] with action [{$action}].",
        );

        return $this;
    }

    /**
     * @return list<FormLegalHold>
     */
    public function placedLegalHolds(): array
    {
        return $this->placedLegalHolds;
    }

    public function asGuest(): self
    {
        $this->user = null;
        $this->invalidateSchemaCache();

        return $this;
    }

    public function saveForLater(string $email, bool $reminderConsent = false): self
    {
        return $this->withScopedTenant(function () use ($email, $reminderConsent): self {
            $service = $this->resolveGuestResumeService();
            $result = $service->issue(
                form: $this->form(),
                email: $email,
                values: $this->effectiveState(),
                returnUrl: '/',
                reminderConsent: $reminderConsent,
                boundResumeId: $this->lastGuestResume?->id,
                tenantId: $this->resolveTenantId(),
            );

            $this->lastGuestResume = $result['resume'];
            $this->lastGuestResumeEmail = GuestResumeService::normalizeEmail($email);
            $this->lastGuestResumeMailQueued = $result['mailQueued'];
            $this->lastResumePlainUrl = $result['plainUrl'];

            return $this;
        });
    }

    public function assertResumeLinkSent(string $email): self
    {
        $normalized = GuestResumeService::normalizeEmail($email);
        $mailRoot = Mail::getFacadeRoot();

        if ($mailRoot instanceof MailFake) {
            $queued = $mailRoot->queued(ResumeLinkMail::class, static fn (ResumeLinkMail $mail): bool => $mail->hasTo($normalized));
            $sent = $mailRoot->sent(ResumeLinkMail::class, static fn (ResumeLinkMail $mail): bool => $mail->hasTo($normalized));
            Assert::assertTrue(
                $queued->isNotEmpty() || $sent->isNotEmpty(),
                "Expected a ResumeLinkMail to be queued or sent to [{$normalized}].",
            );

            return $this;
        }

        Assert::assertTrue(
            $this->lastGuestResumeMailQueued === true && $this->lastGuestResumeEmail === $normalized,
            "Expected a resume link to be sent to [{$normalized}].",
        );

        return $this;
    }

    public function assertResumeLinkNotSent(): self
    {
        $mailRoot = Mail::getFacadeRoot();

        if ($mailRoot instanceof MailFake) {
            $queued = $mailRoot->queued(ResumeLinkMail::class);
            $sent = $mailRoot->sent(ResumeLinkMail::class);
            Assert::assertTrue(
                $queued->isEmpty() && $sent->isEmpty(),
                'Expected no ResumeLinkMail to be queued or sent, but one was dispatched.',
            );
        }

        Assert::assertNotTrue(
            $this->lastGuestResumeMailQueued,
            'Expected no resume link to be queued, but saveForLater() queued one.',
        );

        return $this;
    }

    public function resumeFromLastLink(): self
    {
        return $this->withScopedTenant(function (): self {
            $rawToken = $this->extractLastResumeToken();
            Assert::assertNotNull($rawToken, 'Unable to locate a resume link token from Mail::fake() or the last saveForLater() call.');
            Assert::assertNotNull(ResumeToken::parse($rawToken), "Resume token [{$rawToken}] is malformed.");

            $service = $this->resolveGuestResumeService();
            $consumed = $service->consume(
                formKey: $this->form()->id(),
                rawToken: $rawToken,
                tenantId: $this->resolveTenantId(),
                session: $this->resolveSession(),
            );
            Assert::assertNotNull($consumed, 'Expected resume link token to be valid and consumable.');

            $this->lastGuestResume = $consumed;
            $draft = $service->hydrateBoundDraft($this->form(), $consumed);
            Assert::assertNotNull($draft, 'Expected bound guest resume draft to exist.');

            $draftKey = new DraftKey(
                formKey: $consumed->form_key,
                ownerKey: $consumed->draftOwnerKey(),
                subjectId: null,
                tenantId: $consumed->tenant_id,
            );
            $decrypted = FieldEncryption::decryptPayload(
                $draft->payload,
                $this->form()->getEncryptedPaths(),
                FieldEncryption::scopeContext($draftKey->scopeHash()),
            );

            $this->values = $decrypted;
            $this->invalidateSchemaCache();

            return $this;
        });
    }

    public function assertNotificationRouted(string $ruleKey, string|Closure|null $to = null, ?string $channel = null): self
    {
        $logs = $this->queryNotificationLogs($ruleKey, $channel);
        $jobs = $this->findQueuedNotificationJobs($ruleKey, $channel);

        if ($to === null) {
            Assert::assertTrue(
                $logs !== [] || $jobs !== [],
                "Expected notification rule [{$ruleKey}] to be routed, but no matching log or queued job was found.",
            );

            return $this;
        }

        $matched = false;
        if ($to instanceof Closure) {
            foreach ($logs as $log) {
                if ($to($log) === true) {
                    $matched = true;

                    break;
                }
            }
            if (! $matched) {
                foreach ($jobs as $job) {
                    if ($to($job) === true) {
                        $matched = true;

                        break;
                    }
                }
            }
        } else {
            $masked = GuestResumeService::maskEmail($to);
            foreach ($logs as $log) {
                $expectedHash = NotificationDispatcher::hashRecipient($log->channel, $to);
                if (
                    hash_equals($expectedHash, $log->recipient_hash)
                    || $log->recipient_display === $to
                    || $log->recipient_display === $masked
                    || $log->recipient_display === $log->channel.':'.$to
                ) {
                    $matched = true;

                    break;
                }
            }
            if (! $matched) {
                foreach ($jobs as $job) {
                    $expectedHash = NotificationDispatcher::hashRecipient($job->channel, $to);
                    if (
                        hash_equals($expectedHash, $job->recipientHash)
                        || ($job->recipientRef['routeKey'] ?? null) === $to
                        || ($job->recipientRef['route'] ?? null) === $to
                    ) {
                        $matched = true;

                        break;
                    }
                }
            }
        }

        Assert::assertTrue(
            $matched,
            "Expected notification rule [{$ruleKey}] to be routed to the specified recipient.",
        );

        return $this;
    }

    public function assertNotificationNotRouted(string $ruleKey): self
    {
        $logs = $this->queryNotificationLogs($ruleKey, null);
        $jobs = $this->findQueuedNotificationJobs($ruleKey, null);

        Assert::assertTrue(
            $logs === [] && $jobs === [],
            "Expected notification rule [{$ruleKey}] not to be routed, but a matching log or queued job was found.",
        );

        return $this;
    }

    public function assertNotificationContent(string $ruleKey, Closure $assert): self
    {
        $jobs = $this->findQueuedNotificationJobs($ruleKey, null);
        if ($jobs !== []) {
            $job = $jobs[count($jobs) - 1];
            $result = $assert($job->rendered, $job);
            Assert::assertNotFalse($result, "Notification content assertion failed for rule [{$ruleKey}].");

            return $this;
        }

        $notificationRoot = Notification::getFacadeRoot();
        if ($notificationRoot instanceof NotificationFake) {
            $matched = $this->findFakeNotification($notificationRoot, $ruleKey);

            if ($matched instanceof FormSubmissionNotification) {
                $rendered = [
                    'subject' => $matched->subject,
                    'intro' => $matched->intro,
                    'lines' => $matched->lines,
                    'summary' => $matched->summary,
                    'viewUrl' => $matched->viewUrl,
                    'editUrl' => $matched->editUrl,
                    'inboxUrl' => $matched->inboxUrl,
                    'submissionReference' => $matched->submissionReference,
                ];
                $result = $assert($rendered, $matched);
                Assert::assertNotFalse($result, "Notification content assertion failed for rule [{$ruleKey}].");

                return $this;
            }
        }

        Assert::fail("No queued or faked notification content found for rule [{$ruleKey}]. Enable Queue::fake() or Notification::fake() before submitting.");
    }

    public function assertReceiptSent(?string $to = null, ?bool $withPdf = null): self
    {
        $this->assertNotificationRouted(Receipt::RULE_KEY, $to, 'mail');

        if ($withPdf !== null) {
            $jobs = $this->findQueuedNotificationJobs(Receipt::RULE_KEY, 'mail');
            $hasPdf = false;
            if ($jobs !== []) {
                foreach ($jobs as $job) {
                    foreach ($job->attachmentDescriptors as $descriptor) {
                        if (($descriptor['type'] ?? null) === Attachment::TYPE_SUBMISSION_PDF) {
                            $hasPdf = true;

                            break 2;
                        }
                    }
                }
            } else {
                $notificationRoot = Notification::getFacadeRoot();
                if ($notificationRoot instanceof NotificationFake) {
                    $matched = $this->findFakeNotification($notificationRoot, Receipt::RULE_KEY);
                    if ($matched instanceof FormSubmissionNotification && $matched->mailAttachments !== []) {
                        $hasPdf = true;
                    }
                }
            }

            Assert::assertSame(
                $withPdf,
                $hasPdf,
                $withPdf
                    ? 'Expected receipt notification to include a PDF attachment, but none was attached.'
                    : 'Expected receipt notification not to include a PDF attachment, but one was attached.',
            );
        }

        return $this;
    }

    public function assertReceiptNotSent(): self
    {
        return $this->assertNotificationNotRouted(Receipt::RULE_KEY);
    }

    public function fakeDestinations(?FakeOutboundDestinationDriver $driver = null): self
    {
        if ($this->container->bound(DestinationRegistry::class)) {
            $registry = $this->container->make(DestinationRegistry::class);
        } else {
            $registry = new DestinationRegistry($this->container);
            $this->container->instance(DestinationRegistry::class, $registry);
        }

        $this->fakeDestinationDriver = $registry->fake($driver);

        return $this;
    }

    public function assertDestinationDispatched(string $endpointKey, ?Closure $callback = null): self
    {
        $fake = $this->requireFakeDestinations();
        Assert::assertTrue(
            $fake->hasDispatched($endpointKey, $callback),
            "Expected destination [{$endpointKey}] to be dispatched, but no matching delivery was recorded.",
        );

        return $this;
    }

    public function assertDestinationNotDispatched(string $endpointKey): self
    {
        $fake = $this->requireFakeDestinations();
        Assert::assertFalse(
            $fake->hasDispatched($endpointKey),
            "Expected destination [{$endpointKey}] not to be dispatched, but a delivery was recorded.",
        );

        return $this;
    }

    public function assertDestinationExcluded(string $endpointKey, string $fieldPath): self
    {
        $fake = $this->requireFakeDestinations();
        Assert::assertTrue(
            $fake->hasExcluded($endpointKey, $fieldPath),
            "Expected field [{$fieldPath}] to be excluded from destination [{$endpointKey}].",
        );

        return $this;
    }

    /**
     * @param  array<string, mixed>  $variables
     */
    public function withContextVariables(array $variables): self
    {
        $this->contextVariables = [...$this->contextVariables, ...$variables];
        $this->invalidateSchemaCache();

        return $this;
    }

    public function fakeServerCondition(string $key, bool $result, ?string $scope = null): self
    {
        $fakeKey = $scope !== null && $scope !== '' ? "{$key}@{$scope}" : $key;
        $this->serverConditionFakes[$fakeKey] = $result;

        if ($this->container->bound(ServerConditionEvaluator::class)) {
            $this->container->make(ServerConditionEvaluator::class)->fake($key, $result, $scope);
        }

        $this->invalidateSchemaCache();

        return $this;
    }

    /**
     * @param  array<string, mixed>  $expectedValues
     */
    public function assertServerConditionEvaluatedWith(string $key, array $expectedValues, ?string $scope = null): self
    {
        if (! $this->container->bound(ServerConditionEvaluator::class)) {
            Assert::fail('ServerConditionEvaluator is not bound in the container.');
        }

        $recorded = $this->container->make(ServerConditionEvaluator::class)->recordedEvaluations();
        $expectedCanonical = $this->canonicalizeForComparison($expectedValues);
        $matched = false;

        foreach ($recorded as $entry) {
            if ($entry['key'] !== $key) {
                continue;
            }
            if ($scope !== null && $entry['scope'] !== $scope) {
                continue;
            }
            if ($this->canonicalizeForComparison($entry['values']) === $expectedCanonical) {
                $matched = true;

                break;
            }
        }

        Assert::assertTrue(
            $matched,
            "Expected server condition [{$key}] to be evaluated with the specified declared values.",
        );

        return $this;
    }

    public function travelTo(CarbonInterface|DateTimeInterface|string $datetime, ?string $timezone = null): self
    {
        $tz = $timezone ?? 'UTC';
        $instant = match (true) {
            $datetime instanceof CarbonInterface => CarbonImmutable::instance($datetime),
            $datetime instanceof DateTimeInterface => CarbonImmutable::instance($datetime),
            default => CarbonImmutable::parse($datetime, $tz),
        };

        $this->travelNow = $instant->setTimezone('UTC');
        $this->travelTimezone = $timezone;
        $this->invalidateSchemaCache();

        return $this;
    }

    public function assertCalculated(string $path, mixed $expected, float $delta = 0.0001): self
    {
        $actual = $this->evaluateCalculatedFieldValue($path)['value'];

        if ((is_int($expected) || is_float($expected)) && (is_int($actual) || is_float($actual))) {
            Assert::assertEqualsWithDelta(
                (float) $expected,
                (float) $actual,
                $delta,
                "Expected calculated field [{$path}] to equal [{$expected}], got [{$actual}].",
            );

            return $this;
        }

        Assert::assertSame(
            $expected,
            $actual,
            "Expected calculated field [{$path}] to match expected value.",
        );

        return $this;
    }

    public function assertCalculatedDisplay(string $path, string $expected): self
    {
        $evaluated = $this->evaluateCalculatedFieldValue($path);
        $field = $evaluated['field'];
        $context = $evaluated['context'];

        $formatted = $field->getDisplayFormat()->format(
            value: $evaluated['value'],
            timezone: $context->timezone,
            defaultLocale: $context->locale,
            nowMs: $context->nowMs,
            localeData: $context->resolvedLocaleData(),
        );
        $display = $formatted ?? $field->getEmptyDisplay();

        Assert::assertSame(
            $expected,
            $display,
            "Expected calculated field [{$path}] display [{$expected}], got [{$display}].",
        );

        return $this;
    }

    /**
     * @param  array<string, string|int|float|bool|null>  $expected
     */
    public function assertNativeAttributes(string $path, array $expected): self
    {
        $actual = $this->resolveNativeAttributes($path);

        foreach ($expected as $attr => $expectedValue) {
            if ($expectedValue === null) {
                Assert::assertArrayNotHasKey(
                    $attr,
                    $actual,
                    "Expected native attribute [{$attr}] to be absent on field [{$path}].",
                );

                continue;
            }

            Assert::assertArrayHasKey(
                $attr,
                $actual,
                "Expected native attribute [{$attr}] to be present on field [{$path}].",
            );
            Assert::assertSame(
                $expectedValue,
                $actual[$attr],
                "Expected native attribute [{$attr}] on field [{$path}] to match expected value.",
            );
        }

        return $this;
    }

    public function assertRepeaterCount(string $repeaterPath, int $expected): self
    {
        $normalized = $this->normalizeFieldPath($repeaterPath);
        $node = $this->findRawRepeater($this->form()->resolvedSchema(), $normalized, null);
        if (! $node instanceof Repeater) {
            Assert::fail("Repeater [{$repeaterPath}] was not found on form [{$this->form()->id()}].");
        }

        $state = $this->effectiveState();
        $countFrom = null;

        $reflection = new ReflectionObject($node);
        if ($reflection->hasMethod('getCountFrom')) {
            $rawCountFrom = $reflection->getMethod('getCountFrom')->invoke($node);
            if (is_array($rawCountFrom)) {
                $countFrom = $rawCountFrom;
            }
        }

        if ($countFrom === null) {
            $found = $this->locateFieldInSchema($normalized);
            if ($found !== null && is_array($found['node']['countFrom'] ?? null)) {
                $countFrom = $found['node']['countFrom'];
            }
        }

        if (is_array($countFrom) && isset($countFrom['field']) && is_string($countFrom['field'])) {
            $source = $countFrom['field'];
            $sourceFound = $this->locateFieldInSchema($source);
            $effectiveSource = ($sourceFound !== null && ! $sourceFound['visible'])
                ? null
                : PathResolver::get($state, $source);
            $minItems = isset($countFrom['min']) && is_int($countFrom['min'])
                ? $countFrom['min']
                : $node->getMinItems();
            $maxItems = isset($countFrom['max']) && is_int($countFrom['max'])
                ? $countFrom['max']
                : $node->getMaxItems();

            $actual = (new RepeaterCountValidator)->targetCount($effectiveSource, $minItems, $maxItems);
        } else {
            $rows = PathResolver::get($state, $normalized);
            $actual = is_array($rows) && array_is_list($rows) ? count($rows) : 0;
        }

        Assert::assertSame(
            $expected,
            $actual,
            "Expected repeater [{$repeaterPath}] count [{$expected}], got [{$actual}].",
        );

        return $this;
    }

    private function usesV2EvaluationContext(): bool
    {
        return $this->contextVariables !== []
            || $this->serverConditionFakes !== []
            || $this->travelNow !== null;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $computed
     */
    private function buildEvaluationContext(array $state, array $schema = [], array $computed = []): EvaluationContext
    {
        $config = $this->form()->getConfig();
        $timezone = $this->travelTimezone ?? $config->getTimezone();
        $locale = 'en';
        if ($this->container->bound('translator')) {
            $resolved = $this->container->make('translator')->getLocale();
            if ($resolved !== '') {
                $locale = $resolved;
            }
        }

        /** @var array<string, mixed> $schemaContextVars */
        $schemaContextVars = is_array($schema['variables']['context'] ?? null) ? $schema['variables']['context'] : [];
        /** @var array<string, mixed> $schemaUserVars */
        $schemaUserVars = is_array($schema['variables']['user'] ?? null) ? $schema['variables']['user'] : [];
        $mergedContextVars = [...$schemaContextVars, ...$this->contextVariables];
        if (! array_key_exists('authenticated', $schemaUserVars)) {
            $schemaUserVars['authenticated'] = $this->user !== null;
        }

        /** @var array<string, LookupTable> $lookupTables */
        $lookupTables = [];
        if (isset($schema['lookupTables']) && is_array($schema['lookupTables'])) {
            foreach ($schema['lookupTables'] as $name => $spec) {
                if (is_string($name) && is_array($spec)) {
                    /** @var array<string, mixed> $spec */
                    $lookupTables[$name] = LookupTable::fromArray($name, $spec);
                }
            }
        }

        $now = $this->travelNow ?? CarbonImmutable::now('UTC');

        return new EvaluationContext(
            state: $state,
            computed: $computed,
            variables: ['context' => $mergedContextVars, 'user' => $schemaUserVars],
            lookupTables: $lookupTables,
            serverFlags: $this->serverConditionFakes,
            timezone: $timezone !== '' ? $timezone : 'UTC',
            locale: $locale,
            now: $now,
            localeData: LocaleData::default(),
            allowServerOnly: true,
        );
    }

    /**
     * @return array{field: Calculated, value: mixed, context: EvaluationContext}
     */
    private function evaluateCalculatedFieldValue(string $path): array
    {
        $normalized = $this->normalizeFieldPath($path);
        $field = $this->requireRawAbstractField($normalized);
        if (! $field instanceof Calculated) {
            Assert::fail("Field [{$path}] is not a Calculated field.");
        }

        $schema = $this->lastSchema ?? $this->schema();
        $state = $this->effectiveState();
        $context = $this->buildEvaluationContext($state, $schema);
        $formula = $field->getFormula();

        if ($formula === null || trim($formula) === '') {
            return ['field' => $field, 'value' => null, 'context' => $context];
        }

        $ast = (new FormulaParser)->parseV2(
            expression: $formula,
            allowServerOnly: $field->isServerOnly(),
            lookupTables: $context->lookupTables,
        );
        $value = (new FormulaEvaluator)->evaluateV2($ast, $context);

        return ['field' => $field, 'value' => $value, 'context' => $context];
    }

    /**
     * @return array<string, string|int|float|bool>
     */
    private function resolveNativeAttributes(string $path): array
    {
        $found = $this->locateFieldInSchema($path);
        if ($found !== null && is_array($found['node']['native'] ?? null)) {
            $native = [];
            foreach ($found['node']['native'] as $key => $value) {
                if (is_string($key) && (is_string($value) || is_int($value) || is_float($value) || is_bool($value))) {
                    $native[$key] = $value;
                }
            }

            return $native;
        }

        $field = $this->requireRawAbstractField($path);
        $state = $this->effectiveState();
        $config = $this->form()->getConfig();
        $mode = NativeConstraintMode::Hints;
        $reflection = new ReflectionObject($config);
        if ($reflection->hasMethod('getNativeConstraintsMode')) {
            $rawMode = $reflection->getMethod('getNativeConstraintsMode')->invoke($config);
            if ($rawMode instanceof NativeConstraintMode) {
                $mode = $rawMode;
            } elseif (is_string($rawMode)) {
                $mode = NativeConstraintMode::tryFrom($rawMode) ?? NativeConstraintMode::Hints;
            }
        }

        $explicit = [];
        $except = [];
        $fieldReflection = new ReflectionObject($field);
        if ($fieldReflection->hasMethod('getNativeConstraints')) {
            $rawExplicit = $fieldReflection->getMethod('getNativeConstraints')->invoke($field);
            if (is_array($rawExplicit)) {
                foreach ($rawExplicit as $key => $value) {
                    if (is_string($key) && (is_string($value) || is_int($value) || is_float($value) || is_bool($value))) {
                        $explicit[$key] = $value;
                    }
                }
            }
        }
        if ($fieldReflection->hasMethod('getNativeConstraintsExcept')) {
            $rawExcept = $fieldReflection->getMethod('getNativeConstraintsExcept')->invoke($field);
            if (is_array($rawExcept)) {
                foreach ($rawExcept as $item) {
                    if (is_string($item)) {
                        $except[] = $item;
                    }
                }
            }
        }

        $now = $this->travelNow ?? CarbonImmutable::now('UTC');
        $nowMs = ((int) $now->getTimestamp()) * 1000 + intdiv((int) $now->microsecond, 1000);
        $timezone = $this->travelTimezone ?? $config->getTimezone();

        return (new NativeConstraintCompiler)->compile(
            field: $field,
            state: $state,
            mode: $mode,
            timezone: $timezone !== '' ? $timezone : 'UTC',
            nowMs: $nowMs,
            explicit: $explicit,
            except: $except,
        );
    }

    private function resolveGuestResumeService(): GuestResumeService
    {
        return $this->container->make(GuestResumeService::class);
    }

    private function extractLastResumeToken(): ?string
    {
        $url = null;
        $mailRoot = Mail::getFacadeRoot();
        if ($mailRoot instanceof MailFake) {
            $queued = $mailRoot->queued(ResumeLinkMail::class);
            if ($queued->isNotEmpty()) {
                $last = $queued->last();
                if ($last instanceof ResumeLinkMail) {
                    $url = $last->resumeUrl;
                }
            }
            if ($url === null) {
                $sent = $mailRoot->sent(ResumeLinkMail::class);
                if ($sent->isNotEmpty()) {
                    $last = $sent->last();
                    if ($last instanceof ResumeLinkMail) {
                        $url = $last->resumeUrl;
                    }
                }
            }
        }

        $url ??= $this->lastResumePlainUrl;
        if ($url === null || $url === '') {
            return null;
        }

        $path = parse_url($url, PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            return null;
        }

        $token = rawurldecode(basename($path));

        return $token !== '' ? $token : null;
    }

    private function findFakeNotification(NotificationFake $fake, string $ruleKey): ?FormSubmissionNotification
    {
        $matched = null;
        foreach ($fake->sentNotifications() as $byNotifiableKey) {
            if (! is_array($byNotifiableKey)) {
                continue;
            }
            foreach ($byNotifiableKey as $byNotificationClass) {
                if (! is_array($byNotificationClass)) {
                    continue;
                }
                foreach ($byNotificationClass as $records) {
                    if (! is_array($records)) {
                        continue;
                    }
                    foreach ($records as $record) {
                        $notif = is_array($record) ? ($record['notification'] ?? null) : null;
                        if ($notif instanceof FormSubmissionNotification && $notif->ruleKey === $ruleKey) {
                            $matched = $notif;
                        }
                    }
                }
            }
        }

        return $matched;
    }

    /**
     * @return list<FormNotificationLog>
     */
    private function queryNotificationLogs(string $ruleKey, ?string $channel): array
    {
        if ($this->hasSubmitted && $this->capturedSubmission === null) {
            return [];
        }

        if (! Schema::hasTable(FormNotificationLog::configuredTable())) {
            return [];
        }

        $tenantId = $this->resolveTenantId();
        $query = FormNotificationLog::query()
            ->withoutTenantScope()
            ->forTenant($tenantId)
            ->where('form_key', $this->form()->id())
            ->where('rule_key', $ruleKey)
            ->where('status', '!=', FormNotificationLog::STATUS_SKIPPED);

        if ($channel !== null) {
            $query->where('channel', $channel);
        }

        if ($this->capturedSubmission !== null) {
            $query->where('submission_id', $this->capturedSubmission->id);
        }

        /** @var list<FormNotificationLog> $rows */
        $rows = $query->get()->all();

        return $rows;
    }

    /**
     * @return list<SendFormNotificationJob>
     */
    private function findQueuedNotificationJobs(string $ruleKey, ?string $channel): array
    {
        if ($this->hasSubmitted && $this->capturedSubmission === null) {
            return [];
        }

        $queueRoot = Queue::getFacadeRoot();
        if (! $queueRoot instanceof QueueFake) {
            return [];
        }

        $formKey = $this->form()->id();
        $submissionId = $this->capturedSubmission?->id;

        $pushed = $queueRoot->pushed(SendFormNotificationJob::class, static function (SendFormNotificationJob $job) use ($formKey, $ruleKey, $channel, $submissionId): bool {
            if ($job->formKey !== $formKey || $job->ruleKey !== $ruleKey) {
                return false;
            }
            if ($channel !== null && $job->channel !== $channel) {
                return false;
            }
            if ($submissionId !== null && $job->submissionId !== $submissionId) {
                return false;
            }

            return true;
        });

        /** @var list<SendFormNotificationJob> $jobs */
        $jobs = [];
        foreach ($pushed as $job) {
            if ($job instanceof SendFormNotificationJob) {
                $jobs[] = $job;
            }
        }

        return $jobs;
    }

    private function requireFakeDestinations(): FakeOutboundDestinationDriver
    {
        if ($this->fakeDestinationDriver === null) {
            Assert::fail('Call ->fakeDestinations() before asserting outbound destination dispatches.');
        }

        return $this->fakeDestinationDriver;
    }

    private function canonicalizeForComparison(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map($this->canonicalizeForComparison(...), $value);
        }

        ksort($value);
        foreach ($value as $k => $v) {
            $value[$k] = $this->canonicalizeForComparison($v);
        }

        return $value;
    }

    private function resetCapturedEvents(): void
    {
        $this->lastBotVerdict = null;
        $this->lastBotChallenge = null;
        $this->lastBotDegraded = null;
        $this->capturedBotDetections = [];
        $this->capturedContentFlags = [];
        $this->capturedDuplicates = [];
    }

    private function attachEventListeners(): void
    {
        if ($this->eventListenersAttached || ! $this->container->bound(Dispatcher::class)) {
            return;
        }

        $this->eventListenersAttached = true;
        $dispatcher = $this->container->make(Dispatcher::class);
        $weak = WeakReference::create($this);

        $dispatcher->listen(BotVerdictRecorded::class, static function (BotVerdictRecorded $event) use ($weak): void {
            $self = $weak->get();
            if ($self !== null && $self->capturingEvents) {
                $self->lastBotVerdict = $event;
            }
        });

        $dispatcher->listen(BotDetected::class, static function (BotDetected $event) use ($weak): void {
            $self = $weak->get();
            if ($self !== null && $self->capturingEvents) {
                $self->capturedBotDetections[] = $event;
            }
        });

        $dispatcher->listen(BotChallengeIssued::class, static function (BotChallengeIssued $event) use ($weak): void {
            $self = $weak->get();
            if ($self !== null && $self->capturingEvents) {
                $self->lastBotChallenge = $event;
            }
        });

        $dispatcher->listen(BotDetectionDegraded::class, static function (BotDetectionDegraded $event) use ($weak): void {
            $self = $weak->get();
            if ($self !== null && $self->capturingEvents) {
                $self->lastBotDegraded = $event;
            }
        });

        $dispatcher->listen(ContentFlagged::class, static function (ContentFlagged $event) use ($weak): void {
            $self = $weak->get();
            if ($self !== null && $self->capturingEvents) {
                $self->capturedContentFlags[] = $event;
            }
        });

        $dispatcher->listen(DuplicateSuspected::class, static function (DuplicateSuspected $event) use ($weak): void {
            $self = $weak->get();
            if ($self !== null && $self->capturingEvents) {
                $self->capturedDuplicates[] = $event;
            }
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveSubmitBotPayload(): ?array
    {
        if ($this->hasBotOverride) {
            $payload = [
                'v' => 1,
                'detectors' => $this->botDetectorPayloads,
            ];
            if ($this->botStepUpPayload !== null) {
                $payload['stepUp'] = $this->botStepUpPayload;
            }

            return $payload;
        }

        if ($this->botDetectionDisabled) {
            return null;
        }

        $schema = $this->lastSchema;
        $botConfig = is_array($schema['botDetection'] ?? null) ? $schema['botDetection'] : null;
        $detectors = is_array($botConfig) && is_array($botConfig['detectors'] ?? null) ? $botConfig['detectors'] : [];
        if ($detectors === []) {
            return null;
        }

        $autoDetectors = [];
        foreach ($detectors as $descriptor) {
            if (! is_array($descriptor)) {
                continue;
            }

            $name = isset($descriptor['name']) && is_string($descriptor['name']) ? $descriptor['name'] : '';
            $driver = isset($descriptor['driver']) && is_string($descriptor['driver']) ? $descriptor['driver'] : '';
            $props = is_array($descriptor['props'] ?? null) ? $descriptor['props'] : [];

            if ($name === '') {
                continue;
            }

            if ($driver === 'fake') {
                $autoDetectors[$name] = ['token' => 'fake-pass'];
            } elseif ($driver === 'honeypot' && isset($props['nonce']) && is_string($props['nonce'])) {
                $entry = ['nonce' => $props['nonce'], 'value' => ''];
                $jsProof = is_array($props['jsProof'] ?? null) ? $props['jsProof'] : [];
                if (($jsProof['enabled'] ?? false) === true && ($jsProof['difficulty'] ?? 0) === 0) {
                    $entry['proof'] = $props['nonce'];
                }
                $autoDetectors[$name] = $entry;
            }
        }

        if ($autoDetectors === []) {
            return null;
        }

        return [
            'v' => 1,
            'detectors' => $autoDetectors,
        ];
    }

    private function resolveObservedBotDecision(): ?string
    {
        if ($this->lastBotVerdict !== null) {
            return $this->lastBotVerdict->decision->value;
        }

        if ($this->lastBotChallenge !== null) {
            return BotDecision::Challenge->value;
        }

        if ($this->capturedBotDetections !== []) {
            return BotDecision::Block->value;
        }

        $meta = $this->capturedBotMeta();
        if (isset($meta['decision']) && is_string($meta['decision'])) {
            return strtolower($meta['decision']);
        }

        $body = $this->decodedResponseArray();
        $code = isset($body['code']) && is_string($body['code']) ? $body['code'] : null;

        return match ($code) {
            FormErrorCode::BotChallengeRequired->value => BotDecision::Challenge->value,
            FormErrorCode::BotCheckFailed->value,
            FormErrorCode::BotUnavailable->value,
            FormErrorCode::BotUnavailableClient->value => BotDecision::Block->value,
            default => null,
        };
    }

    private function resolveObservedBotReason(): ?string
    {
        if ($this->lastBotVerdict?->primaryReason !== null) {
            return $this->lastBotVerdict->primaryReason;
        }

        $meta = $this->capturedBotMeta();
        if (isset($meta['primary_reason']) && is_string($meta['primary_reason'])) {
            return $meta['primary_reason'];
        }

        $body = $this->decodedResponseArray();
        $details = is_array($body['details'] ?? null) ? $body['details'] : [];

        return isset($details['reason']) && is_string($details['reason']) ? $details['reason'] : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function capturedBotMeta(): array
    {
        $submission = $this->resolveLastSubmission();
        $rawMeta = $submission?->getAttribute('meta');
        $meta = is_array($rawMeta) ? $rawMeta : [];
        $bot = $meta['bot'] ?? null;

        /** @var array<string, mixed> $result */
        $result = is_array($bot) ? $bot : [];

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function capturedModerationFlags(): array
    {
        $submission = $this->resolveLastSubmission();
        $rawMeta = $submission?->getAttribute('meta');
        $meta = is_array($rawMeta) ? $rawMeta : [];
        $moderation = is_array($meta['moderation'] ?? null) ? $meta['moderation'] : [];
        $rawFlags = is_array($moderation['flags'] ?? null) ? $moderation['flags'] : [];

        $flags = [];
        foreach ($rawFlags as $flag) {
            if (is_array($flag)) {
                /** @var array<string, mixed> $flag */
                $flags[] = $flag;
            }
        }

        return $flags;
    }

    /**
     * @param  list<array<string, mixed>>  $flags
     */
    private function hasMatchingModerationFlag(array $flags, string $field, ?string $category): bool
    {
        foreach ($flags as $flag) {
            if (($flag['field'] ?? null) !== $field) {
                continue;
            }

            if ($category === null || ($flag['category'] ?? null) === $category) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodedResponseArray(): array
    {
        if (! $this->response instanceof JsonResponse) {
            return [];
        }

        $decoded = $this->response->getData(true);
        if (! is_array($decoded)) {
            return [];
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @return list<object>
     */
    private function extractAccessGates(AbstractForm $form): array
    {
        $config = $form->getConfig();
        $reflection = new ReflectionObject($config);
        if (! $reflection->hasMethod('getAccessGates')) {
            return [];
        }

        $raw = $reflection->getMethod('getAccessGates')->invoke($config);
        if (! is_array($raw)) {
            return [];
        }

        $gates = [];
        foreach ($raw as $gate) {
            if (is_object($gate)) {
                $gates[] = $gate;
            }
        }

        return $gates;
    }

    private function extractFieldVerificationConfig(NodeContract $field): ?FieldVerificationConfig
    {
        $reflection = new ReflectionObject($field);
        if (! $reflection->hasMethod('getVerificationConfig')) {
            return null;
        }

        $raw = $reflection->getMethod('getVerificationConfig')->invoke($field);

        return $raw instanceof FieldVerificationConfig ? $raw : null;
    }

    private function resolveIdempotencyKeyForVerification(): string
    {
        if ($this->capturedContextToken === null) {
            $this->schema();
        }

        if ($this->capturedContextToken !== null) {
            try {
                $decoded = json_decode(Crypt::decryptString($this->capturedContextToken), true, 512, JSON_THROW_ON_ERROR);
                if (is_array($decoded) && isset($decoded['idempotencyKey']) && is_string($decoded['idempotencyKey']) && $decoded['idempotencyKey'] !== '') {
                    return $decoded['idempotencyKey'];
                }
            } catch (Throwable) {
                // Fall back to deterministic session key below.
            }
        }

        return 'test-'.$this->form()->id().'-'.$this->resolveSession()->getId();
    }

    /**
     * @return array{
     *     categories: list<PiiCategoryContract>,
     *     sensitivity: Sensitivity|null,
     *     encrypted: bool,
     *     redacted: bool,
     *     sensitive: bool,
     *     excludeFromAutosave: bool,
     *     excludeFromDrafts: bool,
     *     excludeFromPartialCapture: bool,
     *     excludeFromTelemetryValues: bool,
     *     excludeFromTelemetryTiming: bool,
     *     destinations: bool,
     *     masked: MaskStrategy|null,
     *     revealable: bool,
     *     revealAbility: string|null,
     *     revealReason: RevealReason,
     *     remaskAfter: int,
     *     retention: RetentionPolicy|null,
     *     offlineAllowed: bool,
     * }
     */
    private function resolveFieldPrivacy(string $path): array
    {
        $field = $this->requireRawAbstractField($path);
        $resolver = $this->container->bound(PrivacyDefaultsResolver::class)
            ? $this->container->make(PrivacyDefaultsResolver::class)
            : new PrivacyDefaultsResolver($this->container);

        $formDefaults = [];
        $config = $this->form()->getConfig();
        $reflection = new ReflectionObject($config);
        if ($reflection->hasMethod('getPrivacyDefaults')) {
            $raw = $reflection->getMethod('getPrivacyDefaults')->invoke($config);
            if (is_array($raw)) {
                /** @var array<string, mixed> $raw */
                $formDefaults = $raw;
            }
        }

        return $resolver->resolve($field, $formDefaults);
    }

    private function requireRawAbstractField(string $path): AbstractField
    {
        $normalizedPath = $this->normalizeFieldPath($path);
        $field = $this->findRawField($this->form()->resolvedSchema(), $normalizedPath, null);

        if (! $field instanceof AbstractField) {
            Assert::fail("Field [{$path}] was not found on form [{$this->form()->id()}].");
        }

        return $field;
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    private function findRawRepeater(array $nodes, string $targetPath, ?string $prefix): ?Repeater
    {
        foreach ($nodes as $node) {
            if ($node instanceof Repeater) {
                $nextPrefix = $this->joinPath($prefix, $node->getName());
                if ($nextPrefix === $targetPath) {
                    return $node;
                }

                $found = $this->findRawRepeater([...$node->getChildren(), ...$node->getPivotSchema()], $targetPath, $nextPrefix);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $found = $this->findRawRepeater($node->getChildren(), $targetPath, $nextPrefix);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    private function findRawField(array $nodes, string $targetPath, ?string $prefix): ?NodeContract
    {
        foreach ($nodes as $node) {
            if ($node instanceof Repeater) {
                $nextPrefix = $this->joinPath($prefix, $node->getName());
                $found = $this->findRawField([...$node->getChildren(), ...$node->getPivotSchema()], $targetPath, $nextPrefix);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $found = $this->findRawField($node->getChildren(), $targetPath, $nextPrefix);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($this->joinPath($prefix, $node->getName()) === $targetPath) {
                return $node;
            }
        }

        return null;
    }

    private function loadRecordFieldValue(string $path): mixed
    {
        $record = $this->record;
        if ($record === null) {
            return null;
        }

        if ($record instanceof FormSubmission) {
            $payload = $record->getAttribute('payload');
            if (is_array($payload)) {
                /** @var array<string, mixed> $payload */
                return PathResolver::get($payload, $path);
            }
        }

        if (! str_contains($path, '.')) {
            return $record->getAttribute($path);
        }

        return PathResolver::get($record->getAttributes(), $path);
    }

    private function hasFilesystemDisk(string $disk): bool
    {
        if (! $this->container->bound('config')) {
            return false;
        }

        $disks = $this->container->make('config')->get('filesystems.disks');

        return is_array($disks) && array_key_exists($disk, $disks) && is_array($disks[$disk]);
    }

    /**
     * Assert that the form serialized schema exposes zero quiz answer keys, penalties, feedback, or explanations.
     */
    public function assertSchemaOmitsQuizSecrets(?Request $request = null): self
    {
        $props = $this->form()->toInertiaProps($request ?? $this->buildRequest('GET'));
        $schema = $props['schema'] ?? [];
        $forbidden = ['correct', 'correctAnswer', 'correct_answer', 'penalty', 'feedback', 'explanation', 'grader', 'questionGrader', 'answerKey', 'scoreFormula'];

        $stack = is_array($schema) ? $schema : [];
        while ($stack !== []) {
            $node = array_pop($stack);
            if (! is_array($node)) {
                continue;
            }
            foreach ($forbidden as $key) {
                if (array_key_exists($key, $node)) {
                    throw new AssertionFailedError("Serialized schema leaked forbidden quiz key [{$key}].");
                }
            }
            foreach (['props', 'quiz'] as $nested) {
                if (isset($node[$nested]) && is_array($node[$nested])) {
                    foreach ($forbidden as $key) {
                        if (array_key_exists($key, $node[$nested])) {
                            throw new AssertionFailedError("Serialized schema leaked forbidden quiz key [{$nested}.{$key}].");
                        }
                    }
                }
            }
            if (isset($node['options']) && is_array($node['options'])) {
                foreach ($node['options'] as $opt) {
                    if (is_array($opt)) {
                        foreach (['correct', 'penalty', 'feedback', 'explanation'] as $optKey) {
                            if (array_key_exists($optKey, $opt)) {
                                throw new AssertionFailedError("Serialized option leaked forbidden quiz key [{$optKey}].");
                            }
                        }
                    }
                }
            }
            if (isset($node['children']) && is_array($node['children'])) {
                foreach ($node['children'] as $child) {
                    $stack[] = $child;
                }
            }
        }

        return $this;
    }

    /**
     * Assert that a field in the serialized schema contains the expected Wave 4E property key.
     */
    public function assertFieldSchemaHas(string $fieldPath, string $key, ?Request $request = null): self
    {
        $props = $this->form()->toInertiaProps($request ?? $this->buildRequest('GET'));
        $schema = $props['schema'] ?? [];
        $found = $this->findSerializedField(is_array($schema) ? $schema : [], $fieldPath);

        if ($found === null) {
            throw new AssertionFailedError("Field [{$fieldPath}] was not found in serialized schema.");
        }

        $exists = array_key_exists($key, $found)
            || (isset($found['props']) && is_array($found['props']) && array_key_exists($key, $found['props']));

        if (! $exists) {
            throw new AssertionFailedError("Field [{$fieldPath}] serialized schema does not contain [{$key}].");
        }

        return $this;
    }

    /**
     * Assert that the form has the configured quiz, timer, or randomization config.
     */
    public function assertHasQuizConfig(): self
    {
        if ($this->form()->getConfig()->getQuizConfig() === null) {
            throw new AssertionFailedError('Expected form to define a quiz() configuration.');
        }

        return $this;
    }

    public function assertHasTimerConfig(): self
    {
        if ($this->form()->getConfig()->getTimerConfig() === null) {
            throw new AssertionFailedError('Expected form to define a timeLimit() configuration.');
        }

        return $this;
    }

    public function assertHasRandomizationConfig(): self
    {
        if ($this->form()->getConfig()->getRandomizationConfig() === null) {
            throw new AssertionFailedError('Expected form to define a randomization() configuration.');
        }

        return $this;
    }

    public function assertHasCapacityField(string $fieldPath): self
    {
        $field = $this->findRawField($this->form()->resolvedSchema(), $fieldPath, null);
        if (! $field instanceof AbstractOptionField || ! $field->hasCapacity()) {
            throw new AssertionFailedError("Expected field [{$fieldPath}] to be an option field with capacity configured.");
        }

        return $this;
    }

    /**
     * @param  array<array-key, mixed>  $nodes
     * @return array<string, mixed>|null
     */
    private function findSerializedField(array $nodes, string $fieldPath): ?array
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            if (($node['path'] ?? null) === $fieldPath || ($node['name'] ?? null) === $fieldPath) {
                return $node;
            }
            if (isset($node['children']) && is_array($node['children'])) {
                $nested = $this->findSerializedField($node['children'], $fieldPath);
                if ($nested !== null) {
                    return $nested;
                }
            }
        }

        return null;
    }
}
