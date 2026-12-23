<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms;

use Carbon\CarbonImmutable;
use Eidos\Forms\Access\FormAccessContext;
use Eidos\Forms\Access\InvitationAccessGate;
use Eidos\Forms\Access\InvitationManager;
use Eidos\Forms\Access\Models\FormSubmissionClaim;
use Eidos\Forms\Access\OnePerEmailConstraint;
use Eidos\Forms\Actions\AbstractAction;
use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Ai\AiRunRecorder;
use Eidos\Forms\Availability\AvailabilityGuard;
use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\BotDetection\BotDetectionResult;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\Capacity\CapacityClaim;
use Eidos\Forms\Capacity\CapacityResult;
use Eidos\Forms\Capacity\CapacityService;
use Eidos\Forms\Capacity\ClaimantRef;
use Eidos\Forms\Capacity\DatabaseCapacityStore;
use Eidos\Forms\Capacity\FullBehavior;
use Eidos\Forms\Capacity\Models\FormCapacityClaim;
use Eidos\Forms\Capacity\Models\FormCapacityPool;
use Eidos\Forms\Capacity\PoolKey;
use Eidos\Forms\Collaboration\DraftHandoffStore;
use Eidos\Forms\Collaboration\ReviewCommentStore;
use Eidos\Forms\Collaboration\ReviewLockEnforcer;
use Eidos\Forms\Compliance\ConsentSnapshotRecorder;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Conditions\StepBranchEvaluator;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\DestinationDriverContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\IdempotencyStoreContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\PdfDriverContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Contracts\SchemaArchiveContract;
use Eidos\Forms\Contracts\TelemetryDriverContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\Destinations\DestinationDispatcher;
use Eidos\Forms\Destinations\DestinationEvent;
use Eidos\Forms\Destinations\DestinationPayloadSnapshot;
use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Destination\DestinationManager;
use Eidos\Forms\Drivers\Destination\DestinationPayload;
use Eidos\Forms\Drivers\Destination\DestinationResult;
use Eidos\Forms\Drivers\Destination\EloquentDestinationDriver;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Drivers\Pdf\PdfManager;
use Eidos\Forms\Drivers\Pdf\PdfOptions;
use Eidos\Forms\Drivers\Telemetry\TelemetryEvent;
use Eidos\Forms\Drivers\Telemetry\TelemetryManager;
use Eidos\Forms\Duplicates\DuplicateCheck;
use Eidos\Forms\Duplicates\DuplicateDetectionService;
use Eidos\Forms\Engine\Engine;
use Eidos\Forms\Engine\EvaluationContext;
use Eidos\Forms\Engine\LocaleData;
use Eidos\Forms\Engine\Values;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Enums\SoftValidationMode;
use Eidos\Forms\Enums\TelemetryEventType;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Events\FormSubmitted;
use Eidos\Forms\Events\PaymentSubmissionFailed;
use Eidos\Forms\Events\TimedSubmissionAutoSubmitted;
use Eidos\Forms\Exceptions\AnnotationRenderFailedException;
use Eidos\Forms\Exceptions\CapacityExhaustedException;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\FormClosedException;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidUploadTokenException;
use Eidos\Forms\Exceptions\OptimisticLockException;
use Eidos\Forms\Exceptions\QuizAttemptException;
use Eidos\Forms\Exceptions\QuotaExceededException;
use Eidos\Forms\Exceptions\UploadScanBlockedException;
use Eidos\Forms\Export\FormHtmlRenderer;
use Eidos\Forms\Export\JsonSchemaExporter;
use Eidos\Forms\Fields\AbstractDisplayElement;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\AudioRecorder;
use Eidos\Forms\Fields\Calculated;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\Combobox;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\ImageUpload;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\RadioGroup;
use Eidos\Forms\Fields\RankingField;
use Eidos\Forms\Fields\TagInput;
use Eidos\Forms\Fields\TreeSelect;
use Eidos\Forms\Fields\VideoRecorder;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\Config\FileScanningConfig;
use Eidos\Forms\Formulas\FormulaAst;
use Eidos\Forms\Formulas\FormulaEvaluator;
use Eidos\Forms\Formulas\FormulaParser;
use Eidos\Forms\Http\Middleware\EnforceFormTimers;
use Eidos\Forms\Http\Middleware\VerifyBotDetection;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Http\Middleware\VerifyOfflineReplay;
use Eidos\Forms\Jobs\ProcessDeferredSubmissionJob;
use Eidos\Forms\Jobs\TranscodeMediaJob;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\QuestionPool;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Logic\ContextVariable;
use Eidos\Forms\Logic\ContextVariableResolver;
use Eidos\Forms\Logic\FunctionRegistry;
use Eidos\Forms\Logic\LookupTable;
use Eidos\Forms\Logic\ServerConditionDefinition;
use Eidos\Forms\Logic\ServerConditionEvaluator;
use Eidos\Forms\Media\AnnotationRenderer;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Moderation\ModerationContext;
use Eidos\Forms\Moderation\ModerationOutcome;
use Eidos\Forms\Moderation\ModerationService;
use Eidos\Forms\Offline\OfflineSchemaConfig;
use Eidos\Forms\Payments\Models\FormPayment;
use Eidos\Forms\Payments\PaymentContext;
use Eidos\Forms\Payments\PaymentService;
use Eidos\Forms\Persistence\DatabaseIdempotencyStore;
use Eidos\Forms\Persistence\DeferredSubmissionStore;
use Eidos\Forms\Persistence\DtoHydrator;
use Eidos\Forms\Persistence\EloquentPersister;
use Eidos\Forms\Persistence\FormTransactionManager;
use Eidos\Forms\Persistence\IdempotencyKey;
use Eidos\Forms\Persistence\IdempotencyStore;
use Eidos\Forms\Persistence\Media\SpatieMediaLibraryAdapter;
use Eidos\Forms\Persistence\MediaPromotionCoordinator;
use Eidos\Forms\Persistence\OptimisticLockGuard;
use Eidos\Forms\Persistence\PartialSubmissionStore;
use Eidos\Forms\Persistence\RevisionStore;
use Eidos\Forms\Persistence\StoredResponse;
use Eidos\Forms\Persistence\TempUploadStore;
use Eidos\Forms\Pipelines\SubmissionContext;
use Eidos\Forms\Pipelines\SubmissionPipeline;
use Eidos\Forms\Privacy\Masking\MaskedValue;
use Eidos\Forms\Privacy\Masking\MaskedValueResolver;
use Eidos\Forms\Privacy\Masking\MaskStrategy;
use Eidos\Forms\Privacy\Masking\RevealReason;
use Eidos\Forms\Privacy\PrivacyDefaultsResolver;
use Eidos\Forms\Privacy\PrivacySchemaWalker;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Eidos\Forms\Privacy\Sensitivity;
use Eidos\Forms\Quiz\Models\FormQuizAttempt;
use Eidos\Forms\Quiz\QuestionKey;
use Eidos\Forms\Quiz\QuestionPoolDrawer;
use Eidos\Forms\Quiz\QuizResult;
use Eidos\Forms\Quiz\QuizService;
use Eidos\Forms\Randomization\RandomizerService;
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Schema\History\SchemaArchive;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Security\SpamGuard;
use Eidos\Forms\Submissions\SubmissionStore;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FeatureFlagGate;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\IdHelper;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Support\SchemaPatcher;
use Eidos\Forms\Support\StateDiffer;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Testing\FakeDataGenerator;
use Eidos\Forms\Testing\TestableForm;
use Eidos\Forms\Timers\Models\FormTimedSession;
use Eidos\Forms\Timers\StepTimerConfig;
use Eidos\Forms\Timers\TimerConfig;
use Eidos\Forms\Timers\TimerExpiry;
use Eidos\Forms\Timers\TimerService;
use Eidos\Forms\Timers\TimerStart;
use Eidos\Forms\Timers\TimerStatus;
use Eidos\Forms\Validation\ActionableError;
use Eidos\Forms\Validation\FormValidator;
use Eidos\Forms\Validation\SoftValidator;
use Eidos\Forms\Verification\FieldVerificationConfig;
use Eidos\Forms\Verification\Models\FormVerification;
use Eidos\Forms\Verification\VerificationManager;
use Eidos\Forms\Verification\VerificationService;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use ReflectionClass;
use stdClass;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

abstract class AbstractForm
{
    public const INTERNAL_KEYS = ['contextToken', '_contextToken', '_action', '_method', '_token', 'acknowledged_warnings'];

    private const CLIENT_ONLY_AUTOSAVE_DRIVERS = ['local_storage', 'session_storage', 'indexed_db', 'null'];

    private const MAX_BULK_RECORDS = 1000;

    /** @var list<string> */
    private const FORBIDDEN_PATH_SEGMENTS = ['__proto__', 'constructor', 'prototype'];

    protected int $version = 1;

    protected ?Model $record = null;

    protected ?string $draftId = null;

    private ?FormConfig $resolvedConfig = null;

    private ?string $earlyEndOutcome = null;

    /** @var list<int|string> */
    private array $bulkRecordIds = [];

    /** @var array<string, 'unchanged'|'set'|'clear'> */
    private array $bulkModes = [];

    /** @var array<string, mixed>|null */
    private ?array $lastValidatedData = null;

    /** @var array<string, list<string>> */
    private array $externalErrors = [];

    /** @var array<string, list<array{message: string, action: array{label: string, url: string|null, method: string, event: string|null, external: bool}|null}>> */
    private array $externalActionableErrors = [];

    /** @var array{record: Model, except: list<string>, includeSensitive: bool}|null */
    private ?array $cloneSource = null;

    /** @var array<string, array{old: mixed, new: mixed}> */
    private array $currentChanges = [];

    /** @var array<string, mixed>|null */
    private ?array $comparisonOriginalValues = null;

    /** @var array<string, mixed>|null */
    private ?array $comparisonProposedValues = null;

    private ?FormSubmission $lastStoredSubmission = null;

    /** @var array<string, mixed> */
    private array $lastResponseMeta = [];

    private ?CapacityResult $lastCapacityResult = null;

    private ?QuizResult $lastQuizResult = null;

    /** @var array<string, list<string|int>> */
    private array $lastPresentedOrder = [];

    /** @var array<string, mixed>|null */
    private ?array $lastTimerMeta = null;

    private ?int $lastRandomizationSeed = null;

    public function capacityResult(): ?CapacityResult
    {
        return $this->lastCapacityResult;
    }

    public function quizResult(): ?QuizResult
    {
        return $this->lastQuizResult;
    }

    /**
     * @return array<string, list<string|int>>
     */
    public function presentedOrder(): array
    {
        return $this->lastPresentedOrder;
    }

    /**
     * Return reporting metadata declared on option and matrix fields for analytics/BI exporters.
     *
     * @return array<string, array<string, mixed>>
     */
    public function reportingMetadata(): array
    {
        $metadata = [];
        $this->collectReportingMetadata($this->resolvedSchema(), null, $metadata);

        return $metadata;
    }

    public static function make(mixed ...$args): static
    {
        $instance = IlluminateContainer::getInstance()->make(static::class, $args);
        if (! $instance instanceof static) {
            throw new \RuntimeException('Unable to resolve form class ['.static::class.'].');
        }

        return $instance;
    }

    public static function test(): TestableForm
    {
        return new TestableForm(static::class);
    }

    /**
     * Generate deterministic, constraint-aware sample data for all visible editable fields.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function fakeData(
        ?int $seed = null,
        array $overrides = [],
        ?Request $request = null,
    ): array {
        return static::make()->generateFakeData($seed, $overrides, $request);
    }

    /**
     * Generate deterministic, constraint-aware sample data for all visible editable fields.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public function generateFakeData(
        ?int $seed = null,
        array $overrides = [],
        ?Request $request = null,
    ): array {
        return $this->resolveContainer()->make(FakeDataGenerator::class)->generate(
            form: $this,
            seed: $seed,
            overrides: $overrides,
            request: $request,
        );
    }

    public function id(): string
    {
        $shortName = (new ReflectionClass($this))->getShortName();
        $slug = IdHelper::slug(Str::kebab($shortName));

        return $slug !== '' ? $slug : 'form';
    }

    public function version(): int
    {
        return $this->version;
    }

    public function errorBag(): string
    {
        return $this->id();
    }

    public function profile(): ?FormProfile
    {
        return null;
    }

    public function configure(FormConfig $config): void {}

    /**
     * @return list<string>
     */
    public function middleware(): array
    {
        return [];
    }

    /**
     * @return list<NodeContract>
     */
    abstract public function schema(): array;

    /**
     * Optionally mutate a deep-cloned schema tree via SchemaPatcher without mutating base definitions.
     */
    protected function patchSchema(SchemaPatcher $patch): void {}

    /**
     * Resolve the form schema after applying patchSchema() and FormConfig::mergeSchema().
     *
     * @return list<NodeContract>
     */
    final public function resolvedSchema(): array
    {
        $patcher = SchemaPatcher::make($this->schema());
        $this->patchSchema($patcher);

        foreach ($this->getConfig()->getMergedSchemas() as $merge) {
            $patcher->append($merge['nodes'], $merge['into']);
        }

        return $patcher->apply();
    }

    public function getEarlyEndOutcome(): ?string
    {
        return $this->earlyEndOutcome;
    }

    /**
     * @return list<int|string>
     */
    public function getBulkRecordIds(): array
    {
        return $this->bulkRecordIds;
    }

    /**
     * @return array<string, 'unchanged'|'set'|'clear'>
     */
    public function getBulkModes(): array
    {
        return $this->bulkModes;
    }

    /**
     * @internal
     *
     * @return array<string, mixed>|null
     */
    public function getLastValidatedData(): ?array
    {
        return $this->lastValidatedData;
    }

    public function lastStoredSubmission(): ?FormSubmission
    {
        return $this->lastStoredSubmission;
    }

    public function actions(): ActionArea
    {
        return ActionArea::default();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [];
    }

    /**
     * @return array<string, string|list<mixed>>
     */
    public function softRules(): array
    {
        return [];
    }

    /**
     * @return array<string, string>
     */
    public function softMessages(): array
    {
        return [];
    }

    /**
     * @return array<string, ActionableError|\Closure>
     */
    public function actionableMessages(): array
    {
        return [];
    }

    /**
     * Optionally return positive or informational async feedback messages keyed by field path.
     * Positive messages for paths with hard errors or soft warnings are automatically suppressed.
     * Info messages for paths with hard errors are automatically suppressed.
     *
     * @param  array<string, mixed>  $data  Cleaned, sanitized, formula-evaluated payload.
     * @param  list<string>|null  $onlyKeys  Precognition-Validate-Only keys (null on full validation).
     * @param  array<string, list<string>>  $errors  Hard errors detected on this pass.
     * @return array{positive?: array<string, string>, info?: array<string, string>}
     */
    protected function validationFeedback(array $data, ?array $onlyKeys = null, array $errors = []): array
    {
        return [];
    }

    /**
     * Record a structured external API error (e.g., Stripe, CRM, ERP) targeting a field path or '_form'.
     * When called inside handle(), AbstractForm rolls back the DB transaction and temp uploads
     * and maps the error + ActionableError metadata back to the form's isolated error bag.
     *
     * @param  'get'|'post'  $actionMethod
     */
    public function addExternalError(
        string $field,
        string|ActionableError $message,
        ?string $actionLabel = null,
        ?string $actionUrl = null,
        string $actionMethod = 'get',
        ?string $actionEvent = null,
        bool $actionExternal = false,
    ): static {
        $trimmedField = trim($field);
        if ($trimmedField === '') {
            throw new InvalidArgumentException('External error field must not be empty.');
        }

        if ($message instanceof ActionableError) {
            if ($actionLabel !== null) {
                throw new InvalidArgumentException('Cannot specify $actionLabel when $message is already an ActionableError instance.');
            }

            $error = $message;
        } else {
            if (trim($message) === '') {
                throw new InvalidArgumentException('External error message must not be empty.');
            }

            $error = ActionableError::make($message);
            if ($actionLabel !== null) {
                $error = $error->action(
                    label: $actionLabel,
                    url: $actionUrl,
                    method: $actionMethod,
                    event: $actionEvent,
                    external: $actionExternal,
                );
            }
        }

        $this->externalErrors[$trimmedField][] = $error->getMessage();

        if ($error->hasAction()) {
            $this->externalActionableErrors[$trimmedField][] = $error->toArray();
        }

        return $this;
    }

    public function hasExternalErrors(): bool
    {
        return $this->externalErrors !== [];
    }

    /**
     * @return array{
     *     errors: array<string, list<string>>,
     *     actionableErrors: array<string, list<array{message: string, action: array{label: string, url: string|null, method: string, event: string|null, external: bool}|null}>>,
     * }
     */
    public function getExternalErrors(): array
    {
        return [
            'errors' => $this->externalErrors,
            'actionableErrors' => $this->externalActionableErrors,
        ];
    }

    public function clearExternalErrors(): static
    {
        $this->externalErrors = [];
        $this->externalActionableErrors = [];

        return $this;
    }

    public function forRecord(Model $record): static
    {
        $this->record = $record;
        $this->cloneSource = null;

        return $this;
    }

    public function getRecord(): ?Model
    {
        return $this->record;
    }

    /**
     * Hydrate initial create-mode values from an existing model without binding `$this->record`.
     *
     * @param  list<string>  $except
     */
    public function fillFromRecord(Model $source, array $except = [], bool $includeSensitive = false): static
    {
        $this->record = null;
        $this->cloneSource = [
            'record' => $source,
            'except' => $except,
            'includeSensitive' => $includeSensitive,
        ];

        return $this;
    }

    /**
     * @return array{record: Model, except: list<string>, includeSensitive: bool}|null
     */
    public function getCloneSource(): ?array
    {
        return $this->cloneSource;
    }

    /**
     * Return structured redacted field diffs computed during the current submission.
     *
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public function getChanges(): array
    {
        return $this->currentChanges;
    }

    public function withDraft(?string $draftId = null): static
    {
        $this->draftId = $draftId;

        return $this;
    }

    public function getDraftId(): ?string
    {
        return $this->draftId;
    }

    /**
     * Set original and proposed value snapshots for FormMode::Comparison.
     *
     * @param  array<string, mixed>  $originalValues
     * @param  array<string, mixed>  $proposedValues
     */
    public function compare(array $originalValues, array $proposedValues): static
    {
        $this->comparisonOriginalValues = $originalValues;
        $this->comparisonProposedValues = $proposedValues;

        return $this;
    }

    /**
     * Original values displayed on the left side in FormMode::Comparison.
     *
     * @return array<string, mixed>
     */
    public function originalValues(): array
    {
        return $this->comparisonOriginalValues ?? [];
    }

    /**
     * Proposed values displayed on the right side in FormMode::Comparison.
     *
     * @return array<string, mixed>
     */
    public function proposedValues(): array
    {
        return $this->comparisonProposedValues ?? [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function migrateDraft(array $data, int $fromVersion): array
    {
        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function beforeFill(array $data): array
    {
        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function afterFill(array $data): array
    {
        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function beforeValidate(array $data): array
    {
        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function beforeSave(array $data): array
    {
        return $data;
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function afterSave(mixed $result, array $changes): void {}

    public function getConfig(): FormConfig
    {
        if ($this->resolvedConfig !== null) {
            return $this->resolvedConfig;
        }

        $config = FormConfig::fromDefaults($this->id());
        $config->applyProfile($this->profile());
        $this->configure($config);

        $this->resolvedConfig = $config;

        return $config;
    }

    public function mode(FormMode $mode): static
    {
        $this->getConfig()->mode($mode);

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getEffectiveMiddleware(): array
    {
        $merged = [];
        foreach ([...$this->getConfig()->getMiddleware(), ...$this->middleware()] as $entry) {
            $trimmed = trim($entry);
            if ($trimmed !== '' && ! in_array($trimmed, $merged, true)) {
                $merged[] = $trimmed;
            }
        }

        return $merged;
    }

    /**
     * @return array<string, mixed>
     */
    public function toInertiaProps(?Request $request = null): array
    {
        $container = $this->resolveContainer();
        if ($request === null && $container->bound('request')) {
            $request = $container->make('request');
        }

        $serializer = $container->make(SchemaSerializer::class);

        return $serializer->serialize($this, $request, $this->draftId);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(?Request $request = null): array
    {
        return $this->toInertiaProps($request);
    }

    /**
     * Export this form as a Draft 2020-12 JSON Schema object.
     * Sensitive/redacted/encrypted fields are omitted by default.
     *
     * @return array<string, mixed>
     */
    public function toJsonSchema(?Request $request = null, bool $includeSensitive = false): array
    {
        return $this->resolveJsonSchemaExporter()->exportJsonSchema(
            form: $this,
            request: $request,
            includeSensitive: $includeSensitive,
            internalKeys: $this->effectiveInternalKeys(),
        );
    }

    /**
     * Export this form's payload schema for OpenAPI 3.1.0 components.schemas.
     * Sensitive/redacted/encrypted fields are included as writeOnly: true by default
     * with default/examples always stripped.
     *
     * @return array<string, mixed>
     */
    public function toOpenApiSchema(?Request $request = null, bool $includeSensitive = true): array
    {
        return $this->resolveJsonSchemaExporter()->exportOpenApiSchema(
            form: $this,
            request: $request,
            includeSensitive: $includeSensitive,
            internalKeys: $this->effectiveInternalKeys(),
        );
    }

    /**
     * Export this form as a standalone OpenAPI 3.1.0 document.
     * Sensitive/redacted/encrypted fields are included as writeOnly: true by default
     * with default/examples always stripped.
     *
     * @return array<string, mixed>
     */
    public function toOpenApiDocument(
        ?Request $request = null,
        bool $includeSensitive = true,
        ?string $title = null,
        string $apiVersion = '1.0.0',
    ): array {
        return $this->resolveJsonSchemaExporter()->exportOpenApiDocument(
            forms: [$this],
            request: $request,
            includeSensitive: $includeSensitive,
            title: $title ?? 'Eidos Forms API',
            apiVersion: $apiVersion,
            internalKeys: $this->effectiveInternalKeys(),
        );
    }

    /**
     * Render the form schema and values into raw PDF bytes via the configured PDF driver.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>|null  $preSerialized
     * @param  array{
     *     rawNodes: list<NodeContract>,
     *     nodes: list<NodeContract>,
     *     config: FormConfig,
     *     version: int,
     *     driverFingerprint: string,
     *     prunedPaths: list<string>,
     *     featureGate: FeatureFlagGate|null,
     *     featureScope: mixed,
     * }|null  $preResolvedEffective
     */
    public function toPdf(
        array $values = [],
        array $options = [],
        ?Request $request = null,
        ?array $preSerialized = null,
        ?array $preResolvedEffective = null,
    ): string {
        $container = $this->resolveContainer();
        $serializer = $this->resolveSerializer($container);
        $authContext = [
            'user' => $request?->user(),
            'record' => $this->record,
            'form' => $this,
            'request' => $request,
        ];
        $effective = $preResolvedEffective ?? $serializer->resolveEffectiveSchema($this, $request, $authContext);
        $config = $effective['config'];

        $serialized = $preSerialized ?? $serializer->serialize(
            $this,
            $request,
            encryptHistory: false,
            preResolvedEffective: $effective,
        );
        /** @var array<array-key, array<string, mixed>> $schemaNodes */
        $schemaNodes = is_array($serialized['schema'] ?? null) ? $serialized['schema'] : [];

        if ($values === []) {
            $initial = $serialized['initialValues'] ?? [];
            $resolvedValues = is_array($initial) ? $initial : [];
        } else {
            $resolvedValues = $values;
            $serializer->stripUnauthorizedValuesWithEffective($effective, $authContext, $resolvedValues);
        }

        /** @var array<string, mixed> $resolvedValues */
        $redactedPaths = $this->collectRedactedPaths($effective['rawNodes'], $config);

        $mergedOptions = [...$config->getPdfOptions(), ...$options];
        $pdfOptions = PdfOptions::fromConfig($mergedOptions);
        $title = $pdfOptions->title !== null && trim($pdfOptions->title) !== ''
            ? $pdfOptions->title
            : Str::headline($this->id());

        $html = $container->make(FormHtmlRenderer::class)->render(
            nodes: $schemaNodes,
            values: $resolvedValues,
            title: $title,
            redactedPaths: $redactedPaths,
            options: $pdfOptions,
        );

        $driver = $container->make(PdfManager::class)->driver($config->getPdfDriver());
        if (! $driver instanceof PdfDriverContract) {
            throw new \UnexpectedValueException('Configured PDF driver must implement '.PdfDriverContract::class.'.');
        }

        return $driver->render($html, $pdfOptions);
    }

    /**
     * Render and return a downloadable PDF HTTP response.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $options
     */
    public function downloadPdf(array $values = [], array $options = [], ?Request $request = null): SymfonyResponse
    {
        $bytes = $this->toPdf($values, $options, $request);
        $pdfOptions = PdfOptions::fromConfig([...$this->getConfig()->getPdfOptions(), ...$options]);

        return new SymfonyResponse($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$pdfOptions->sanitizedFilename().'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @return list<string>
     */
    public function getSensitivePaths(): array
    {
        return $this->collectResolvedPrivacyPaths(
            static fn (array $resolved): bool => $resolved['sensitive'],
            static fn (FieldContract $field): bool => $field->isSensitive(),
        );
    }

    /**
     * Decrypt, version-migrate, map `aliasFrom()` renames, and drop unknown keys from draft/autosave payloads.
     *
     * @param  array<string, mixed>  $rawPayload
     * @return array<string, mixed>
     */
    public function hydrateDraftPayload(array $rawPayload, int $fromVersion, ?string $encryptionContext = null): array
    {
        $serializer = $this->resolveSerializer($this->resolveContainer());
        $effective = $serializer->resolveEffectiveSchema($this);
        $encryptedPaths = $this->getEncryptedPaths();

        $data = FieldEncryption::decryptPayload($rawPayload, $encryptedPaths, $encryptionContext);

        if ($fromVersion < $effective['version']) {
            $data = $this->migrateDraft($data, $fromVersion);
        }

        $hydrated = [];
        $this->hydrateKnownNodes($effective['nodes'], $data, $data, null, $hydrated);

        return $hydrated;
    }

    /**
     * Extract persistable values respecting `shouldSave()`, casts, dehydrate callbacks, and `DateRangePicker::mapTo()`.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $state
     * @param  list<NodeContract>|null  $nodes
     * @return array<string, mixed>
     */
    public function extractPersistableData(array $validated, array $state, ?array $nodes = null): array
    {
        if ($nodes === null) {
            $nodes = $this->resolveSerializer($this->resolveContainer())->resolveEffectiveSchema($this)['nodes'];
        } else {
            $nodes = $this->expandCompanionNodesForServer($nodes);
        }

        $persistable = [];
        $this->extractNodes($nodes, $validated, $state, null, $persistable);

        return $persistable;
    }

    /**
     * @return list<string>
     */
    public function getEncryptedPaths(): array
    {
        return $this->collectResolvedPrivacyPaths(
            static fn (array $resolved): bool => $resolved['encrypted'],
            static fn (FieldContract $field): bool => $field->isEncrypted(),
        );
    }

    /**
     * @return list<string>
     */
    public function getRedactedPaths(): array
    {
        return $this->collectRedactedPaths();
    }

    /**
     * @return list<string>
     */
    public function getExcludedFromDraftPaths(): array
    {
        return $this->collectResolvedPrivacyPaths(
            static fn (array $resolved): bool => $resolved['excludeFromDrafts'] || $resolved['masked'] !== null,
            static fn (FieldContract $field): bool => $field->isExcludedFromDrafts() || self::isPrivacyMaskedField($field),
        );
    }

    /**
     * @return list<string>
     */
    public function getExcludedFromAutosavePaths(): array
    {
        return $this->collectResolvedPrivacyPaths(
            static fn (array $resolved): bool => $resolved['excludeFromAutosave'] || $resolved['masked'] !== null,
            static fn (FieldContract $field): bool => $field->isExcludedFromAutosave() || self::isPrivacyMaskedField($field),
        );
    }

    /**
     * @return list<string>
     */
    private function getExcludedFromDestinationPaths(): array
    {
        return $this->collectResolvedPrivacyPaths(
            static fn (array $resolved): bool => ! $resolved['destinations'],
            static fn (FieldContract $field): bool => $field instanceof AbstractField && $field->isExcludedFromDestinations(),
        );
    }

    /**
     * Run cleaning, sanitization, and validation against an HTTP request without invoking persistence or `handle()`.
     *
     * @param  list<string>|null  $onlyKeys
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
     *     meta?: array<string, mixed>,
     * }
     */
    public function validateRequest(Request $request, ?array $onlyKeys = null, bool $isSubmit = false): array
    {
        $container = $this->resolveContainer();
        $serializer = $this->resolveSerializer($container);
        $rawInput = $this->extractRequestPayload($request);
        $input = $rawInput;
        $authContext = [
            'user' => $request->user(),
            'record' => $this->record,
            'form' => $this,
            'request' => $request,
        ];
        $verifiedToken = $this->resolveVerifiedContextToken($request, $container);
        $handoffStage = $verifiedToken !== null ? $this->extractHandoffStage($verifiedToken) : null;
        if ($handoffStage !== null) {
            $authContext['stage'] = $handoffStage;
        }
        if ($verifiedToken !== null && isset($verifiedToken->meta['guestContext']) && is_array($verifiedToken->meta['guestContext'])) {
            $authContext['guestContext'] = $verifiedToken->meta['guestContext'];
        }

        $effective = $serializer->resolveEffectiveSchema($this, $request, $authContext);
        $config = $effective['config'];
        $nodes = $effective['nodes'];

        $logicMeta = $this->hydrateEnterpriseLogicContext(
            container: $container,
            config: $config,
            nodes: $nodes,
            payload: $verifiedToken,
            request: $request,
            input: $input,
            authContext: $authContext,
            bypassServerConditionCache: false,
        );

        $requestedOnlyKeys = $onlyKeys;
        if ($requestedOnlyKeys === null && $request->hasHeader('Precognition-Validate-Only')) {
            $header = (string) $request->header('Precognition-Validate-Only', '');
            $parsed = array_values(array_filter(
                array_map('trim', explode(',', $header)),
                static fn (string $key): bool => $key !== '',
            ));
            $requestedOnlyKeys = $parsed !== [] ? $parsed : null;
        }

        /** @var array<string, list<string>> $modeErrors */
        $modeErrors = [];

        if ($config->getMode() === FormMode::BulkEdit) {
            $bulkConfig = $config->getBulkEdit();
            $modesKey = $bulkConfig['modesKey'];
            $rawModes = $rawInput[$modesKey] ?? null;
            unset($input[$bulkConfig['recordIdsKey']], $input[$modesKey]);

            /** @var array<string, array{multi: bool, mappedKeys: array{start: string, end: string}|null}> $editableMap */
            $editableMap = [];
            $this->collectBulkEditableFields($nodes, $authContext, null, false, false, false, false, $editableMap);

            $parsedModes = $this->parseBulkModes(
                container: $container,
                modesKey: $modesKey,
                rawModes: is_array($rawModes) ? $rawModes : [],
                editableMap: $editableMap,
            );
            $modeErrors = $parsedModes['errors'];
            $modes = $parsedModes['modes'];
            $activeKeys = $parsedModes['activeKeys'];

            if ($activeKeys === []) {
                if ($isSubmit) {
                    $modeErrors['_bulk'][] = $this->translatedError(
                        $container,
                        'form-builder::form-builder.errors.bulk_no_fields',
                        [],
                        'Choose at least one field to update or clear.',
                    );
                }

                return [
                    'data' => [],
                    'errors' => $modeErrors,
                    'valid' => $modeErrors === [],
                    'warnings' => [],
                    'requiredWarnings' => [],
                    'warningModes' => [],
                    'positive' => [],
                    'info' => [],
                    'actionableErrors' => [],
                ];
            }

            if ($requestedOnlyKeys !== null) {
                $onlyKeys = array_values(array_intersect($requestedOnlyKeys, $activeKeys));
                if ($onlyKeys === []) {
                    return [
                        'data' => [],
                        'errors' => $modeErrors,
                        'valid' => $modeErrors === [],
                        'warnings' => [],
                        'requiredWarnings' => [],
                        'warningModes' => [],
                        'positive' => [],
                        'info' => [],
                        'actionableErrors' => [],
                    ];
                }
            } else {
                $onlyKeys = $activeKeys;
            }

            $bulkInput = [];
            $clearedPaths = [];
            foreach ($activeKeys as $activePath) {
                if ($modes[$activePath] === 'clear') {
                    $clearedValue = $editableMap[$activePath]['multi'] ? [] : null;
                    $clearedPaths[$activePath] = $clearedValue;
                    PathResolver::set($bulkInput, $activePath, $clearedValue);
                } elseif (PathResolver::exists($input, $activePath)) {
                    PathResolver::set($bulkInput, $activePath, PathResolver::get($input, $activePath));
                }
            }

            $input = $this->beforeValidate($bulkInput);
            foreach ($clearedPaths as $clearedPath => $clearedValue) {
                PathResolver::set($input, $clearedPath, $clearedValue);
            }
        } else {
            $onlyKeys = $requestedOnlyKeys;
            $input = $this->beforeValidate($input);
        }

        $serializer->stripPrunedValuesWithNodes($effective['rawNodes'], $input, $effective['featureGate'], $effective['featureScope']);

        $originalState = $this->record !== null
            ? $serializer->hydrateRecordStateFromNodes($nodes, $this->record, $authContext)
            : [];

        $ownerKey = $this->tryResolveOwnerKey($request);
        $tenantId = $this->resolveTenantContext($container)->resolve($request);
        $authContext['tenantId'] = $tenantId;
        $authContext['tenant_id'] = $tenantId;
        $rawKey = $this->record?->getKey();
        $subjectId = is_int($rawKey) || is_string($rawKey) ? $rawKey : null;

        $optionContext = new OptionContext(
            formId: $this->id(),
            fieldPath: null,
            ownerKey: $ownerKey,
            subjectId: $subjectId,
            dependencies: $input,
            tenantId: $tenantId,
            user: $request->user(),
            meta: [],
        );

        $validator = $container->make(FormValidator::class);
        $moderationService = $container->bound(ModerationService::class)
            ? $container->make(ModerationService::class)
            : null;
        $moderationContext = $moderationService !== null
            ? new ModerationContext(
                formKey: $this->id(),
                tenantId: $tenantId,
                locale: app()->bound('translator') ? app()->getLocale() : null,
                isPrecognition: $request->isPrecognitive(),
                allowRemote: true,
                defaults: $config->getModerationDefaults(),
            )
            : null;

        $result = $validator->validate(
            nodes: $nodes,
            data: $input,
            formId: $this->id(),
            formMessages: $this->messages(),
            originalState: $originalState,
            context: $authContext,
            onlyKeys: $onlyKeys,
            bailByDefault: $config->bailsByDefault(),
            optionContext: $optionContext,
            isSubmit: $isSubmit,
            computedVariables: $config->getComputedVariables(),
            today: CarbonImmutable::now($config->getTimezone())->toDateString(),
            formSoftRules: $this->softRules(),
            formSoftMessages: $this->softMessages(),
            formActionableMessages: $this->actionableMessages(),
            softValidationMode: $config->getSoftValidationMode(),
            feedbackResolver: fn (array $data, ?array $keys, array $errors): array => $this->validationFeedback($data, $keys, $errors),
            moderationService: $moderationService,
            moderationContext: $moderationContext,
        );

        if ($container->bound(DuplicateDetectionService::class)) {
            $dupWarnings = $this->evaluateDuplicateChecks(
                container: $container,
                config: $config,
                nodes: $nodes,
                values: $result['data'],
                tenantId: $tenantId,
                user: $request->user(),
                ignoreKey: $subjectId,
                onlyKeys: $onlyKeys,
                isPrecognition: ! $isSubmit || $request->isPrecognitive(),
                verificationTokens: $this->extractVerificationTokens($request),
                idempotencyKey: $verifiedToken?->idempotencyKey,
                sessionId: $request->hasSession() ? $request->session()->getId() : null,
            );
            foreach ($dupWarnings['warnings'] as $dupPath => $dupMessages) {
                foreach ($dupMessages as $dupMessage) {
                    $result['warnings'][$dupPath][] = $dupMessage;
                }
            }
            if ($dupWarnings['requiredWarnings'] !== []) {
                $result['requiredWarnings'] = array_values(array_unique([...$result['requiredWarnings'], ...$dupWarnings['requiredWarnings']]));
            }
            foreach ($dupWarnings['warningModes'] as $dupPath => $dupMode) {
                $result['warningModes'][$dupPath] = $dupMode;
            }
            if ($dupWarnings['warningActions'] !== []) {
                $result['warningActions'] = $dupWarnings['warningActions'];
            }
        }

        if ($modeErrors !== []) {
            $result['errors'] = [...$modeErrors, ...$result['errors']];
            $result['valid'] = false;
        }

        $calculatedMeta = $this->extractCalculatedMeta($nodes, $result['data'], $authContext);
        if ($calculatedMeta !== []) {
            $logicMeta['calculated'] = $calculatedMeta;
        }
        if ($logicMeta !== []) {
            $result['meta'] = $logicMeta;
        }

        return $result;
    }

    /**
     * Full submission pipeline: verify token -> idempotency -> validate -> transaction/upload promotion -> handle -> purge -> event -> response.
     */
    public function submit(Request $request): mixed
    {
        $container = $this->resolveContainer();
        $config = $this->getConfig();
        $rawToken = $this->extractContextToken($request);
        $expectedTenantId = $this->resolveTenantContext($container)->resolve($request);

        $payload = ContextSigner::verify(
            token: $rawToken,
            request: $request,
            expectedFormKey: $this->id(),
            allowSchemaLoad: false,
            expectedTenantId: $expectedTenantId,
            allowConsumedGuestLink: true,
            allowLocked: $config->getAccessGates() === [],
        );

        $this->assertBoundRecordMatchesToken($payload);

        $rawAction = $request->isMethod('GET') || $request->isMethod('HEAD')
            ? null
            : ($request->isJson() ? $request->json('_action') : $request->post('_action'));
        $actionName = is_string($rawAction) && $rawAction !== '' ? $rawAction : null;

        $liveResponse = null;

        $execute = function () use ($container, $config, $request, $payload, $actionName, &$liveResponse): array {
            $outcome = $this->executeSubmitPipelineUnlocked(
                $container,
                $config,
                $request,
                $payload,
                $actionName,
                $this->extractSingleUseGuestLink($payload),
            );
            $liveResponse = $outcome['response'];

            return $outcome['replay'];
        };

        try {
            if (
                str_starts_with($payload->ownerKey, ContextSigner::GUEST_LINK_PREFIX)
                && ! $config->allowsGuestLinks()
            ) {
                throw new FormBuilderException(
                    message: $this->translatedError($container, 'form-builder::form-builder.errors.guest_link_disabled', [], 'Guest links are not enabled for this form.'),
                    errorCode: 'guest_link_disabled',
                    statusCode: 403,
                );
            }

            $singleUseGuestLink = $this->extractSingleUseGuestLink($payload);
            if (
                $singleUseGuestLink !== null
                && ContextSigner::isGuestLinkConsumed($this->id(), $singleUseGuestLink['linkId'], $payload->tenantId)
            ) {
                throw new FormBuilderException(
                    message: $this->translatedError($container, 'form-builder::form-builder.errors.guest_link_consumed', [], 'This guest link has already been used.'),
                    errorCode: 'guest_link_consumed',
                    statusCode: 410,
                );
            }

            if (
                $request->hasSession()
                && $container->bound(GuestResumeService::class)
                && $container->make(GuestResumeService::class)->isSessionSuperseded(
                    formKey: $this->id(),
                    session: $request->session(),
                    tenantId: $payload->tenantId !== null ? (string) $payload->tenantId : null,
                )
            ) {
                throw new FormBuilderException(
                    message: $this->translatedError($container, 'form-builder::form-builder.resume.superseded', [], 'This form session has been superseded by a newer resume link.'),
                    errorCode: FormErrorCode::ResumeSessionSuperseded->value,
                    statusCode: 409,
                );
            }

            if ($config->usesIdempotency() && $request->attributes->get(VerifyOfflineReplay::OFFLINE_ALREADY_CLAIMED_ATTRIBUTE) !== true) {
                $idempotencyDriver = $this->readConfigString($container, 'form-builder.security.idempotency_store', 'cache');
                $offlineConfig = $config->getOfflineConfig();
                $offlineEnabled = $offlineConfig instanceof OfflineSchemaConfig
                    && $offlineConfig->enabled
                    && $container->bound('config')
                    && $container->make('config')->get('form-builder.integrations.offline.enabled', false) === true;

                if (
                    ($idempotencyDriver === 'database' && $container->bound(IdempotencyStoreContract::class))
                    || ($offlineEnabled && $container->bound(DatabaseIdempotencyStore::class))
                ) {
                    $durableStore = $offlineEnabled && $container->bound(DatabaseIdempotencyStore::class)
                        ? $container->make(DatabaseIdempotencyStore::class)
                        : $container->make(IdempotencyStoreContract::class);
                    $idemKey = new IdempotencyKey(
                        tenantId: $payload->tenantId !== null ? (string) $payload->tenantId : null,
                        formKey: $this->id(),
                        key: $payload->idempotencyKey,
                        ownerKey: $payload->ownerKey,
                        tokenId: $payload->tokenId,
                    );
                    $fingerprint = hash(
                        'sha256',
                        json_encode(['action' => $actionName, 'payload' => $this->extractRequestPayload($request)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '',
                    );
                    $claim = $durableStore->claim($idemKey, $fingerprint);

                    if ($claim->isCompleted()) {
                        $replay = $claim->response !== null ? $claim->response->body : [];
                    } elseif ($claim->isInProgress()) {
                        throw new FormBuilderException(
                            message: 'A submission with this idempotency key is already being processed.',
                            errorCode: FormErrorCode::IdempotencyInProgress->value,
                            statusCode: 409,
                        );
                    } elseif ($claim->isMismatch()) {
                        throw new FormBuilderException(
                            message: 'This idempotency key was already used with a different payload.',
                            errorCode: FormErrorCode::IdempotencyPayloadMismatch->value,
                            statusCode: 409,
                        );
                    } else {
                        try {
                            $replay = $execute();
                            $status = isset($replay['status']) && is_int($replay['status']) ? $replay['status'] : 200;
                            $durableStore->complete(
                                $idemKey,
                                new StoredResponse(status: $status, body: $replay, submissionId: $this->lastStoredSubmission?->id),
                                $this->lastStoredSubmission?->id,
                            );
                        } catch (\Throwable $exception) {
                            $durableStore->release($idemKey);

                            throw $exception;
                        }
                    }
                } else {
                    $idempotencyStore = $container->make(IdempotencyStore::class);

                    $replay = $idempotencyStore->remember(
                        key: $payload->idempotencyKey,
                        callback: $execute,
                        ttlSeconds: $this->idempotencyTtlSeconds($container),
                        tenantId: $payload->tenantId,
                    );
                }
            } else {
                $replay = $execute();
            }
        } catch (OptimisticLockException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return new JsonResponse($exception->toArray(), OptimisticLockException::STATUS_CODE);
            }

            throw ValidationException::withMessages([
                '_conflict' => [$this->optimisticLockMessage($container, $exception)],
            ])->errorBag($this->errorBag());
        } catch (FormBuilderException $exception) {
            if (
                ($exception->statusCode === 403 && in_array($exception->errorCode, ['forbidden_inline_field', 'forbidden_action', 'guest_link_disabled'], true))
                || in_array($exception->errorCode, [
                    FormClosedException::ERROR_CODE,
                    QuotaExceededException::ERROR_CODE,
                    'guest_link_consumed',
                    FormErrorCode::ResumeSessionSuperseded->value,
                    FormErrorCode::IdempotencyInProgress->value,
                    FormErrorCode::IdempotencyPayloadMismatch->value,
                    FormErrorCode::AttemptClosed->value,
                ], true)
            ) {
                if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                    return new JsonResponse($exception->toArray(), $exception->statusCode);
                }

                throw new HttpException($exception->statusCode, $exception->getMessage(), $exception);
            }

            throw $exception;
        }

        if ($liveResponse !== null) {
            return $liveResponse;
        }

        return $this->reconstructReplayResponse($replay, $request);
    }

    abstract public function handle(mixed $data): mixed;

    /**
     * @param  array{linkId: string, expiresAt: int}|null  $singleUseGuestLink
     * @return array{response: mixed, replay: array<string, mixed>}
     */
    private function executeSubmitPipelineUnlocked(
        Container $container,
        FormConfig $config,
        Request $request,
        ContextTokenPayload $payload,
        ?string $actionName,
        ?array $singleUseGuestLink,
    ): array {
        $startedAtHr = hrtime(true);

        $this->clearExternalErrors();
        $this->earlyEndOutcome = null;
        $this->bulkRecordIds = [];
        $this->bulkModes = [];
        $this->lastValidatedData = null;
        $this->currentChanges = [];
        $this->lastResponseMeta = [];
        $this->lastCapacityResult = null;
        $this->lastQuizResult = null;
        $this->lastPresentedOrder = [];
        $this->lastTimerMeta = null;
        $this->lastRandomizationSeed = null;

        $authContext = [
            'user' => $request->user(),
            'record' => $this->record,
            'form' => $this,
            'request' => $request,
        ];
        $handoffStage = $this->extractHandoffStage($payload);
        if ($handoffStage !== null) {
            $authContext['stage'] = $handoffStage;
        }
        if (isset($payload->meta['guestContext']) && is_array($payload->meta['guestContext'])) {
            $authContext['guestContext'] = $payload->meta['guestContext'];
        }

        $serializer = $this->resolveSerializer($container);
        $effective = $serializer->resolveEffectiveSchema(
            form: $this,
            request: $request,
            context: $authContext,
            tenantId: $payload->tenantId,
            resolveTenant: false,
        );
        $config = $effective['config'];
        $nodes = $effective['nodes'];

        if (
            str_starts_with($payload->ownerKey, ContextSigner::GUEST_LINK_PREFIX)
            && ! $config->allowsGuestLinks()
        ) {
            throw new FormBuilderException(
                message: $this->translatedError($container, 'form-builder::form-builder.errors.guest_link_disabled', [], 'Guest links are not enabled for this form.'),
                errorCode: 'guest_link_disabled',
                statusCode: 403,
            );
        }

        $matchedAction = $this->findAction($actionName);
        if ($matchedAction !== null) {
            $actionAllowedByFeature = $effective['featureGate'] === null
                || $effective['featureGate']->allows(
                    $matchedAction->getFeatureFlag(),
                    $matchedAction->isFeatureFlagNegated(),
                    $effective['featureScope'],
                );

            if (! $matchedAction->canBeSeen($authContext) || ! $actionAllowedByFeature) {
                throw new FormBuilderException(
                    'You are not authorized to perform this action.',
                    'forbidden_action',
                    403,
                );
            }
        }

        $acknowledgedWarnings = $this->extractAcknowledgedWarnings($request);
        $expectsPlainJson = $request->expectsJson() && ! $request->header('X-Inertia');

        $rawKey = $this->record?->getKey();
        $subjectId = is_int($rawKey) || is_string($rawKey) ? $rawKey : null;

        // Enforce E05 access gates & invitation prefill locking before validation.
        $grantedInvitation = null;
        $grantedInvitationGate = null;
        $claimConstraints = [];
        $accessGates = $config->getAccessGates();
        if ($accessGates !== []) {
            $accessContext = new FormAccessContext(
                formKey: $this->id(),
                tenantId: $payload->tenantId,
                request: $request,
                user: $request->user() instanceof Authenticatable ? $request->user() : null,
                contextPayload: $payload,
                form: $this,
            );

            foreach ($accessGates as $gate) {
                if ($gate instanceof OnePerEmailConstraint) {
                    $claimConstraints[] = $gate;

                    continue;
                }

                $gateState = $gate->resolve($accessContext);
                if (! $gateState->isGranted()) {
                    $errorCode = $gate instanceof InvitationAccessGate
                        ? FormErrorCode::InvitationInvalid->value
                        : FormErrorCode::AccessLocked->value;

                    throw new FormBuilderException(
                        message: $this->translatedError($container, 'form-builder::form-builder.errors.access_locked', [], 'This form is currently locked.'),
                        errorCode: $errorCode,
                        statusCode: 403,
                        details: ['gate' => $gate->key(), 'reason' => $gateState->reason],
                    );
                }

                if ($gate instanceof InvitationAccessGate) {
                    $invId = $gateState->grantClaims['invitation_id'] ?? $payload->invitationId;
                    if (is_string($invId) && $invId !== '' && $container->bound(InvitationManager::class)) {
                        $grantedInvitation = $container->make(InvitationManager::class)->findById($invId, $this->id(), $payload->tenantId);
                        $grantedInvitationGate = $gate;
                    }
                }
            }
        }

        $verificationTokens = $this->extractVerificationTokens($request);

        $requestInput = $this->extractRequestPayload($request);
        $rawInput = $requestInput;
        if ($grantedInvitation !== null && $grantedInvitationGate->getPrefillMap() !== []) {
            $rawInput = $container->make(InvitationManager::class)->applyPrefill(
                input: $rawInput,
                invitation: $grantedInvitation,
                prefillMap: $grantedInvitationGate->getPrefillMap(),
                lockPrefilled: $grantedInvitationGate->shouldLockPrefilled(),
            );
        }

        $originalState = $this->record !== null
            ? $serializer->hydrateRecordStateFromNodes($nodes, $this->record, $authContext)
            : $this->loadHandoffDraftValues($container, $config, $payload, $subjectId, $serializer, $effective, $authContext);

        // Reject forged ['disk', 'path'] file objects on raw request-submitted FileUpload/ImageUpload fields (SEC-014).
        // Evaluated against raw request input + hydrated record state so server-side hooks and forRecord() keep working.
        $this->assertNoForgedUploadRefs($nodes, $requestInput, $originalState, $expectsPlainJson, null);

        /** @var list<string>|null $onlyKeys */
        $onlyKeys = null;
        /** @var array<string, array{multi: bool, mappedKeys: array{start: string, end: string}|null}>|null $bulkEditableMap */
        $bulkEditableMap = null;
        /** @var array{mappedKeys: array{start: string, end: string}|null}|null $inlineTarget */
        $inlineTarget = null;
        $inlineField = null;

        if ($request->hasHeader('X-Form-Inline-Field')) {
            $rawInlineField = $request->header('X-Form-Inline-Field');
            $candidate = is_string($rawInlineField) ? trim($rawInlineField) : '';

            if (
                $config->getMode() === FormMode::BulkEdit
                || ! $this->isValidFieldPath($candidate)
            ) {
                throw new FormBuilderException(
                    $this->translatedError($container, 'form-builder::form-builder.errors.forbidden_inline_field', [], 'You are not allowed to modify this field.'),
                    'forbidden_inline_field',
                    403,
                );
            }

            $inlineTarget = $this->resolveInlineEditableTarget($nodes, $candidate, $authContext, $originalState, $rawInput);
            if ($inlineTarget === null) {
                throw new FormBuilderException(
                    $this->translatedError($container, 'form-builder::form-builder.errors.forbidden_inline_field', [], 'You are not allowed to modify this field.'),
                    'forbidden_inline_field',
                    403,
                );
            }

            $inlineField = $candidate;
            $onlyKeys = [$inlineField];

            $validationInput = $originalState;
            if (PathResolver::exists($rawInput, $inlineField)) {
                PathResolver::set($validationInput, $inlineField, PathResolver::get($rawInput, $inlineField));
            } else {
                PathResolver::forget($validationInput, $inlineField);
            }

            $input = $this->beforeValidate($validationInput);
        } elseif ($config->getMode() === FormMode::BulkEdit) {
            $bulkPrepared = $this->prepareBulkEditSubmission($container, $config, $nodes, $rawInput, $authContext, $expectsPlainJson);
            $this->bulkRecordIds = $bulkPrepared['recordIds'];
            $this->bulkModes = $bulkPrepared['modes'];
            $onlyKeys = $bulkPrepared['activeKeys'];
            $bulkEditableMap = $bulkPrepared['editableMap'];

            $input = $this->beforeValidate($bulkPrepared['input']);
            foreach ($bulkPrepared['clearedPaths'] as $clearedPath => $clearedValue) {
                PathResolver::set($input, $clearedPath, $clearedValue);
            }
        } else {
            $input = $this->beforeValidate($rawInput);
        }

        $serializer->stripPrunedValuesWithNodes($effective['rawNodes'], $input, $effective['featureGate'], $effective['featureScope']);

        if (self::containsMaskedPayload($input) && $container->bound(MaskedValueResolver::class)) {
            $input = $container->make(MaskedValueResolver::class)->resolve(
                data: $input,
                tenantId: $payload->tenantId,
                formKey: $this->id(),
                viewerKey: $payload->ownerKey,
                valueLoader: static fn (array $claims): mixed => PathResolver::get($originalState, $claims['fieldPath']),
            );
        }

        $reviewLockState = $this->resolveReviewLockedState(
            container: $container,
            config: $config,
            payload: $payload,
            serializer: $serializer,
            originalState: $originalState,
            subjectId: $subjectId,
        );
        if ($reviewLockState['lockedFields'] !== []) {
            $input = ReviewLockEnforcer::enforceLockedValues(
                submitted: $input,
                original: $reviewLockState['original'],
                lockedFields: $reviewLockState['lockedFields'],
            );
        }

        $optionContext = new OptionContext(
            formId: $this->id(),
            fieldPath: null,
            ownerKey: $payload->ownerKey,
            subjectId: $subjectId,
            dependencies: $input,
            tenantId: $payload->tenantId,
            user: $request->user(),
            meta: [],
        );

        $spamDrivers = $this->resolveEffectiveSpamDrivers($container, $config);
        if ($spamDrivers !== [] && $container->bound(SpamGuard::class)) {
            $container->make(SpamGuard::class)->verify(
                request: $request,
                formKey: $this->id(),
                drivers: $spamDrivers,
                overrides: $config->getSpamOverrides(),
                isPrecognition: false,
                errorBag: $this->errorBag(),
                asJsonResponse: $expectsPlainJson,
                consumeHoneypot: false,
            );
        }

        $botResult = $request->attributes->get(VerifyBotDetection::RESULT_ATTRIBUTE);
        if (! $botResult instanceof BotDetectionResult) {
            $botResult = null;
        }

        // Enforce E04 bot detection unless VerifyBotDetection middleware already evaluated this request.
        if ($container->bound(BotDetectionGuard::class) && $botResult === null) {
            $botGuard = $container->make(BotDetectionGuard::class);
            $botStack = $botGuard->resolveStackForConfig($config);
            if ($botStack instanceof BotDetectionStack) {
                $botResult = $botGuard->verify(
                    request: $request,
                    stack: $botStack,
                    formKey: $this->id(),
                    formClass: static::class,
                    endpoint: 'submit',
                    contextFingerprint: hash('sha256', $payload->idempotencyKey),
                    tenantId: $payload->tenantId,
                    user: $request->user() instanceof Authenticatable ? $request->user() : null,
                    offlineReplay: $request->attributes->get(VerifyBotDetection::OFFLINE_REPLAY_ATTRIBUTE) === true,
                    contextTtlSeconds: max(1, $payload->expiresAt - Carbon::now()->getTimestamp()),
                );
                if (! $botResult->allowed()) {
                    $resolvedBotStack = $botGuard->manager()->stack($botStack, 'submit');
                    $botCode = BotDetectionGuard::errorCodeFor($botResult);
                    $retryAfter = $botCode === FormErrorCode::BotUnavailable
                        ? $botGuard->manager()->circuitBreaker()->cooldownSeconds()
                        : null;
                    $botDetails = BotDetectionGuard::errorDetailsFor($botResult, $resolvedBotStack, $retryAfter);
                    $botReason = is_string($botDetails['reason'] ?? null) ? $botDetails['reason'] : null;

                    throw new FormBuilderException(
                        message: BotDetectionGuard::localizedMessageFor($botCode, $botReason),
                        errorCode: $botCode->value,
                        statusCode: $botCode === FormErrorCode::BotUnavailable ? 503 : 422,
                        details: $botDetails,
                    );
                }
            }
        }

        $this->lastResponseMeta = $this->hydrateEnterpriseLogicContext(
            container: $container,
            config: $config,
            nodes: $nodes,
            payload: $payload,
            request: $request,
            input: $input,
            authContext: $authContext,
            bypassServerConditionCache: true,
        );

        $authContext['context_idempotency_key'] = $payload->idempotencyKey;
        $authContext['tenantId'] = $payload->tenantId;
        $authContext['tenant_id'] = $payload->tenantId;
        $authContext['owned_draft_id'] = $this->draftId;
        $authContext['payment_context'] = new PaymentContext(
            formKey: $this->id(),
            fieldPath: '',
            tenantId: $payload->tenantId,
            user: $request->user() instanceof Authenticatable ? $request->user() : null,
            ownerKey: $payload->ownerKey,
            contextHash: hash('sha256', $payload->idempotencyKey),
            draftId: $this->draftId,
        );

        $activeTimerSession = $this->enforceTimerForSubmit($container, $config, $payload, $request, $authContext, $nodes, $input);

        $randConfig = $config->getRandomizationConfig();
        if ($randConfig !== null && $container->bound(RandomizerService::class)) {
            $user = $request->user();
            $persistedSeed = $payload->seed !== null && is_numeric($payload->seed) ? (int) $payload->seed : null;
            $this->lastRandomizationSeed = $container->make(RandomizerService::class)->resolveSeed(
                config: $randConfig,
                formKey: $this->id(),
                userMorph: $user instanceof Model ? $user->getMorphClass() : null,
                userId: $user instanceof Authenticatable && (is_int($user->getAuthIdentifier()) || is_string($user->getAuthIdentifier()))
                    ? $user->getAuthIdentifier()
                    : null,
                persistedSeed: $persistedSeed,
                appKey: is_string(config('app.key')) ? config('app.key') : null,
            );

            if ($this->lastRandomizationSeed !== null) {
                $this->lastPresentedOrder = $this->computePresentedOrder(
                    nodes: $nodes,
                    seed: $this->lastRandomizationSeed,
                    randomizer: $container->make(RandomizerService::class),
                    drawer: $container->make(QuestionPoolDrawer::class),
                );
            }
        }

        $validator = $container->make(FormValidator::class);

        $today = CarbonImmutable::now($config->getTimezone())->toDateString();

        $moderationService = $container->bound(ModerationService::class)
            ? $container->make(ModerationService::class)
            : null;
        $moderationContext = $moderationService !== null
            ? new ModerationContext(
                formKey: $this->id(),
                tenantId: $payload->tenantId,
                locale: app()->bound('translator') ? app()->getLocale() : null,
                isPrecognition: false,
                allowRemote: true,
                defaults: $config->getModerationDefaults(),
            )
            : null;
        /** @var array<string, ModerationOutcome>|null $moderationOutcomes */
        $moderationOutcomes = null;
        /** @var list<string>|null $moderationRedactedPaths */
        $moderationRedactedPaths = null;

        $validation = $validator->validate(
            nodes: $nodes,
            data: $input,
            formId: $this->id(),
            formMessages: $this->messages(),
            originalState: $originalState,
            context: $authContext,
            onlyKeys: $onlyKeys,
            bailByDefault: $config->bailsByDefault(),
            optionContext: $optionContext,
            isSubmit: true,
            computedVariables: $config->getComputedVariables(),
            today: $today,
            formSoftRules: $this->softRules(),
            formSoftMessages: $this->softMessages(),
            formActionableMessages: $this->actionableMessages(),
            softValidationMode: $config->getSoftValidationMode(),
            feedbackResolver: fn (array $data, ?array $keys, array $errors): array => $this->validationFeedback($data, $keys, $errors),
            moderationService: $moderationService,
            moderationContext: $moderationContext,
            moderationOutcomes: $moderationOutcomes,
            moderationRedactedPaths: $moderationRedactedPaths,
        );

        $silentDuplicateTargets = [];
        /** @var array<string, list<array{message: string, action: array<string, mixed>}>> $warningActions */
        $warningActions = [];
        if ($container->bound(DuplicateDetectionService::class)) {
            $dupEval = $this->evaluateDuplicateChecks(
                container: $container,
                config: $config,
                nodes: $nodes,
                values: $validation['data'],
                tenantId: $payload->tenantId,
                user: $request->user(),
                ignoreKey: $subjectId,
                onlyKeys: $onlyKeys,
                isPrecognition: false,
                verificationTokens: $verificationTokens,
                idempotencyKey: $payload->idempotencyKey,
                sessionId: $request->hasSession() ? $request->session()->getId() : null,
            );
            $silentDuplicateTargets = $dupEval['silentTargets'];
            $warningActions = $dupEval['warningActions'];
            foreach ($dupEval['warnings'] as $dupPath => $dupMessages) {
                foreach ($dupMessages as $dupMessage) {
                    $validation['warnings'][$dupPath][] = $dupMessage;
                }
            }
            if ($dupEval['requiredWarnings'] !== []) {
                $validation['requiredWarnings'] = array_values(array_unique([...$validation['requiredWarnings'], ...$dupEval['requiredWarnings']]));
            }
            foreach ($dupEval['warningModes'] as $dupPath => $dupMode) {
                $validation['warningModes'][$dupPath] = $dupMode;
            }
        }

        if (! $validation['valid']) {
            throw FormValidationException::fromFeedback(
                errors: $validation['errors'],
                errorBag: $this->errorBag(),
                warnings: $validation['warnings'],
                requiredWarnings: $validation['requiredWarnings'],
                warningsRequireAcknowledgement: false,
                positive: $validation['positive'],
                info: $validation['info'],
                actionableErrors: $validation['actionableErrors'],
                asJsonResponse: $expectsPlainJson,
                formId: $this->id(),
                warningActions: $warningActions,
            );
        }

        $unacknowledged = SoftValidator::unacknowledgedTokens(
            $validation['requiredWarnings'],
            $acknowledgedWarnings,
        );
        if ($unacknowledged !== []) {
            throw FormValidationException::fromFeedback(
                errors: ['_warnings' => [$this->acknowledgeWarningsMessage($container)]],
                errorBag: $this->errorBag(),
                warnings: $validation['warnings'],
                requiredWarnings: $validation['requiredWarnings'],
                warningsRequireAcknowledgement: true,
                positive: $validation['positive'],
                info: $validation['info'],
                actionableErrors: $validation['actionableErrors'],
                asJsonResponse: $expectsPlainJson,
                formId: $this->id(),
                warningActions: $warningActions,
            );
        }

        $validated = $validation['data'];
        if ($reviewLockState['lockedFields'] !== []) {
            $validated = ReviewLockEnforcer::enforceLockedValues(
                submitted: $validated,
                original: $reviewLockState['original'],
                lockedFields: $reviewLockState['lockedFields'],
            );
        }
        $this->lastValidatedData = $validated;

        if (($validation['droppedFields'] ?? []) !== []) {
            $this->lastTimerMeta = [...($this->lastTimerMeta ?? []), 'dropped' => $validation['droppedFields']];
        }

        /** @var array<string, FormPayment> $verifiedPayments */
        $verifiedPayments = $validation['verifiedPayments'] ?? [];

        $calculatedMeta = $this->extractCalculatedMeta($nodes, $validated, $authContext);
        if ($calculatedMeta !== []) {
            $this->lastResponseMeta['calculated'] = $calculatedMeta;
        }

        $verificationFields = $container->bound(VerificationService::class)
            ? $this->collectVerificationFields($nodes, null)
            : [];
        $sessionId = $request->hasSession() ? $request->session()->getId() : null;

        if (StepBranchEvaluator::hasStepJumpRules($nodes)) {
            $branchVariables = $this->evaluateComputedVariablesForBranching($container, $config, $validated, $today, $authContext);
            $branchResult = (new StepBranchEvaluator)->evaluate($nodes, $validated, $authContext, $branchVariables);
            $this->earlyEndOutcome = $branchResult['earlyEndOutcome'];
        }

        $persistable = $this->extractPersistableData($validated, $validated, $nodes);
        if ($inlineField !== null) {
            $persistable = $this->filterPersistableToInlineField($persistable, $inlineField, $inlineTarget['mappedKeys']);
        } elseif ($bulkEditableMap !== null && $onlyKeys !== null) {
            $persistable = $this->filterPersistableToPaths($persistable, $onlyKeys, $bulkEditableMap);
        }
        $persistable = $this->beforeSave($persistable);
        $serializer->stripPrunedValuesWithNodes($effective['rawNodes'], $persistable, $effective['featureGate'], $effective['featureScope']);

        $botMeta = $botResult?->toSummary();
        $moderationMeta = ($moderationOutcomes !== null && $moderationOutcomes !== [])
            ? ModerationService::buildSummaryMeta($moderationOutcomes, $moderationRedactedPaths ?? [])
            : null;

        if ($config->isQueued() || $config->isDeferred()) {
            if ($singleUseGuestLink !== null) {
                $this->claimSingleUseGuestLinkOrFail($container, $payload, $singleUseGuestLink);
            }

            try {
                $outcome = $this->enqueueDeferredSubmission(
                    container: $container,
                    config: $config,
                    request: $request,
                    payload: $payload,
                    serializer: $serializer,
                    authContext: $authContext,
                    validated: $validated,
                    persistable: $persistable,
                    originalState: $originalState,
                    actionName: $actionName,
                    matchedAction: $matchedAction,
                    warnings: $validation['warnings'],
                    positive: $validation['positive'],
                    info: $validation['info'],
                    verificationFields: $verificationFields,
                    verificationTokens: $verificationTokens,
                    claimConstraints: $claimConstraints,
                    sessionId: $sessionId,
                    redeemInvitationId: $grantedInvitation?->id,
                    botMeta: $botMeta,
                    moderationMeta: $moderationMeta,
                    moderationService: $moderationService,
                    moderationOutcomes: $moderationOutcomes,
                    moderationRedactedPaths: $moderationRedactedPaths ?? [],
                    silentDuplicateTargets: $silentDuplicateTargets,
                    ignoreKey: $subjectId,
                    verifiedPayments: $verifiedPayments,
                );
            } catch (\Throwable $exception) {
                if ($singleUseGuestLink !== null) {
                    ContextSigner::releaseGuestLink($this->id(), $singleUseGuestLink['linkId'], $payload->tenantId);
                }

                throw $exception;
            }

            $this->consumeHoneypotToken($container, $request, $config, $spamDrivers);

            return $outcome;
        }

        $actorRawId = $request->user()?->getAuthIdentifier();
        $actorId = is_scalar($actorRawId) ? (string) $actorRawId : null;
        $submitDurationMs = (int) max(0, round((hrtime(true) - $startedAtHr) / 1_000_000));
        $sessionHash = $this->resolveTelemetrySessionHash($container, $request);

        $waitlistAcknowledged = filter_var($request->input('_waitlist_acknowledged', false), FILTER_VALIDATE_BOOLEAN)
            || filter_var($request->header('X-Form-Waitlist-Acknowledged', 'false'), FILTER_VALIDATE_BOOLEAN);
        $clientHoldTokens = $this->extractCapacityHoldTokens($request);

        $result = $this->executeCoreSubmission(
            container: $container,
            config: $config,
            payload: $payload,
            nodes: $nodes,
            authContext: $authContext,
            validated: $validated,
            persistable: $persistable,
            originalState: $originalState,
            actionName: $actionName,
            actorId: $actorId,
            originalSubjectId: $subjectId,
            warnings: $validation['warnings'],
            positive: $validation['positive'],
            info: $validation['info'],
            expectsPlainJson: $expectsPlainJson,
            failOnDestinationError: false,
            durationMs: $submitDurationMs,
            sessionHash: $sessionHash,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
            singleUseGuestLink: $singleUseGuestLink,
            rawNodes: $effective['rawNodes'],
            source: $request->attributes->get(VerifyBotDetection::OFFLINE_REPLAY_ATTRIBUTE) === true ? 'offline_replay' : 'http',
            transport: $request->header('X-Inertia') ? 'inertia' : ($expectsPlainJson ? 'json' : 'http'),
            botMeta: $botMeta,
            moderationMeta: $moderationMeta,
            verificationFields: $verificationFields,
            verificationTokens: $verificationTokens,
            claimConstraints: $claimConstraints,
            sessionId: $sessionId,
            redeemInvitationId: $grantedInvitation?->id,
            verifiedPayments: $verifiedPayments,
            activeTimerSession: $activeTimerSession,
            waitlistAcknowledged: $waitlistAcknowledged,
            clientHoldTokens: $clientHoldTokens,
        );

        $storedSubmissionId = $this->lastStoredSubmission?->id;

        if ($container->bound(AiRunRecorder::class)) {
            $rawFbMeta = $request->input('_fb_meta');
            $aiRuns = $this->extractAiRunsMeta($rawFbMeta);
            if ($aiRuns !== []) {
                try {
                    $container->make(AiRunRecorder::class)->recordAppliedRuns(
                        formKey: $this->id(),
                        aiRuns: $aiRuns,
                        submissionId: $storedSubmissionId,
                        tenantId: $payload->tenantId !== null ? (string) $payload->tenantId : null,
                        actor: $request->user() instanceof Authenticatable ? $request->user() : null,
                    );
                } catch (\Throwable $exception) {
                    $this->logPostCommitWarning(
                        $container,
                        'Failed to record applied AI runs after submission commit.',
                        $payload,
                        $exception,
                    );
                }
            }
        }

        if ($moderationService !== null && $moderationOutcomes !== null && $moderationOutcomes !== []) {
            $moderationService->recordFlags(
                formKey: $this->id(),
                tenantId: $payload->tenantId,
                submissionId: $storedSubmissionId,
                outcomes: $moderationOutcomes,
                redactedPaths: $moderationRedactedPaths ?? [],
            );
        }

        if ($silentDuplicateTargets !== []) {
            $dupService = $container->make(DuplicateDetectionService::class);
            foreach ($silentDuplicateTargets as [$dupCheck, $dupPath, $dupName]) {
                $dupService->dispatchSilentCheck(
                    check: $dupCheck,
                    formKey: $this->id(),
                    fieldPath: $dupPath,
                    rawValues: $validated,
                    tenantId: $payload->tenantId,
                    submissionId: $storedSubmissionId,
                    ignoreKey: $subjectId,
                    checkName: $dupName,
                );
            }
        }

        $this->consumeHoneypotToken($container, $request, $config, $spamDrivers);

        if ($request->hasSession() && $container->bound(GuestResumeService::class)) {
            try {
                $container->make(GuestResumeService::class)->revokeForSession(
                    formKey: $this->id(),
                    session: $request->session(),
                    tenantId: $payload->tenantId !== null ? (string) $payload->tenantId : null,
                );
            } catch (\Throwable $exception) {
                $this->logPostCommitWarning(
                    $container,
                    'Failed to revoke guest resume binding after submission commit.',
                    $payload,
                    $exception,
                );
            }
        }

        return $this->buildPostSubmitOutcome(
            request: $request,
            config: $config,
            payload: $payload,
            serializer: $serializer,
            authContext: $authContext,
            validated: $validated,
            matchedAction: $matchedAction,
            result: $result,
            warnings: $validation['warnings'],
            positive: $validation['positive'],
            info: $validation['info'],
        );
    }

    /**
     * Execute a claimed deferred submission row inside ProcessDeferredSubmissionJob.
     *
     * @internal
     *
     * @param  array<string, mixed>  $decodedEnvelope
     * @return array{message: string|null, receipt: array<string, mixed>|null, redirect: string|null}
     */
    public function processDeferredSubmission(
        Container $container,
        object $row,
        array $decodedEnvelope,
    ): array {
        $this->clearExternalErrors();
        $this->earlyEndOutcome = null;
        $this->bulkRecordIds = [];
        $this->bulkModes = [];
        $this->currentChanges = [];

        $tenantId = DeferredSubmissionStore::stringProperty($row, 'tenant_id');
        $serializer = $this->resolveSerializer($container);
        $effective = $serializer->resolveEffectiveSchema(
            form: $this,
            request: null,
            context: [
                'user' => null,
                'record' => $this->record,
                'form' => $this,
                'request' => null,
            ],
            tenantId: $tenantId,
            resolveTenant: false,
        );
        $config = $effective['config'];
        $nodes = $effective['nodes'];

        $validated = isset($decodedEnvelope['validated']) && is_array($decodedEnvelope['validated'])
            ? $decodedEnvelope['validated']
            : [];
        $persistable = isset($decodedEnvelope['persistable']) && is_array($decodedEnvelope['persistable'])
            ? $decodedEnvelope['persistable']
            : $validated;
        $originalState = isset($decodedEnvelope['originalState']) && is_array($decodedEnvelope['originalState'])
            ? $decodedEnvelope['originalState']
            : [];
        /** @var array<string, mixed> $validated */
        /** @var array<string, mixed> $persistable */
        /** @var array<string, mixed> $originalState */
        $this->lastValidatedData = $validated;

        $allowedUploads = [];
        if (isset($decodedEnvelope['allowedUploads']) && is_array($decodedEnvelope['allowedUploads'])) {
            foreach ($decodedEnvelope['allowedUploads'] as $uploadPath) {
                if (is_string($uploadPath) && $uploadPath !== '') {
                    $allowedUploads[] = $uploadPath;
                }
            }
        }

        $optimisticLockHash = isset($decodedEnvelope['optimisticLockHash']) && is_string($decodedEnvelope['optimisticLockHash'])
            ? $decodedEnvelope['optimisticLockHash']
            : null;
        $ownerKey = DeferredSubmissionStore::stringProperty($row, 'owner_key') ?? 'guest:default';
        $idempotencyKey = DeferredSubmissionStore::stringProperty($row, 'idempotency_key') ?? (string) Str::uuid();
        $actionName = DeferredSubmissionStore::stringProperty($row, 'action_name');
        $actorId = DeferredSubmissionStore::stringProperty($row, 'actor_id');
        $subjectType = DeferredSubmissionStore::stringProperty($row, 'subject_type');
        $subjectId = DeferredSubmissionStore::stringProperty($row, 'subject_id');
        $rawVersion = property_exists($row, 'form_version') ? $row->form_version : $this->version();
        $formVersion = is_int($rawVersion) ? $rawVersion : (is_numeric($rawVersion) ? (int) $rawVersion : $this->version());

        $now = Carbon::now()->getTimestamp();
        $deferredInvitationId = isset($decodedEnvelope['invitationId']) && is_string($decodedEnvelope['invitationId']) && $decodedEnvelope['invitationId'] !== ''
            ? $decodedEnvelope['invitationId']
            : null;
        $payload = new ContextTokenPayload(
            v: 1,
            purpose: 'form',
            formClass: static::class,
            formId: $this->id(),
            version: $formVersion,
            subjectType: $this->record !== null ? $this->record::class : $subjectType,
            subjectId: $subjectId,
            tenantId: $tenantId,
            ownerKey: $ownerKey,
            idempotencyKey: $idempotencyKey,
            optimisticLockHash: $optimisticLockHash,
            allowedProviders: [],
            allowedUploads: $allowedUploads,
            issuedAt: $now,
            expiresAt: $now + 3600,
            invitationId: $deferredInvitationId,
        );

        $authContext = [
            'user' => null,
            'record' => $this->record,
            'form' => $this,
            'request' => null,
        ];

        $quotaReserved = ($decodedEnvelope['quotaReserved'] ?? false) === true;
        $preHashedIp = isset($decodedEnvelope['ipHash']) && is_string($decodedEnvelope['ipHash']) && $decodedEnvelope['ipHash'] !== ''
            ? $decodedEnvelope['ipHash']
            : null;
        $deferredUserAgent = isset($decodedEnvelope['userAgent']) && is_string($decodedEnvelope['userAgent']) && $decodedEnvelope['userAgent'] !== ''
            ? $decodedEnvelope['userAgent']
            : null;
        /** @var array<string, mixed>|null $deferredBotMeta */
        $deferredBotMeta = isset($decodedEnvelope['botMeta']) && is_array($decodedEnvelope['botMeta'])
            ? $decodedEnvelope['botMeta']
            : null;
        /** @var array<string, mixed>|null $deferredModerationMeta */
        $deferredModerationMeta = isset($decodedEnvelope['moderationMeta']) && is_array($decodedEnvelope['moderationMeta'])
            ? $decodedEnvelope['moderationMeta']
            : null;

        $result = $this->executeCoreSubmission(
            container: $container,
            config: $config,
            payload: $payload,
            nodes: $nodes,
            authContext: $authContext,
            validated: $validated,
            persistable: $persistable,
            originalState: $originalState,
            actionName: $actionName,
            actorId: $actorId,
            originalSubjectId: $subjectId,
            warnings: [],
            positive: [],
            info: [],
            expectsPlainJson: true,
            failOnDestinationError: true,
            deferredSubmissionId: DeferredSubmissionStore::stringProperty($row, 'id'),
            deferredIdempotencyHash: DeferredSubmissionStore::stringProperty($row, 'idempotency_hash'),
            userAgent: $deferredUserAgent,
            preHashedIp: $preHashedIp,
            quotaReserved: $quotaReserved,
            rawNodes: $effective['rawNodes'],
            source: 'deferred',
            transport: 'queue',
            botMeta: $deferredBotMeta,
            moderationMeta: $deferredModerationMeta,
        );

        if ($result instanceof FormSubmissionResult) {
            $receipt = $result->receipt !== null ? FormSubmissionResult::sanitizeReceipt($result->receipt) : null;
            if ($receipt !== null && $this->lastStoredSubmission !== null && ! array_key_exists('reference', $receipt)) {
                $receipt['reference'] = $this->lastStoredSubmission->reference;
            }

            return [
                'message' => $result->message,
                'receipt' => $receipt,
                'redirect' => $result->response instanceof RedirectResponse ? $result->response->getTargetUrl() : null,
            ];
        }

        if ($result instanceof RedirectResponse) {
            return [
                'message' => null,
                'receipt' => null,
                'redirect' => $result->getTargetUrl(),
            ];
        }

        return [
            'message' => null,
            'receipt' => null,
            'redirect' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $authContext
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $persistable
     * @param  array<string, mixed>  $originalState
     * @param  array<string, list<string>>  $warnings
     * @param  array<string, string>  $positive
     * @param  array<string, string>  $info
     * @param  list<array{0: string, 1: FieldContract, 2: FieldVerificationConfig}>  $verificationFields
     * @param  array<string, string>  $verificationTokens
     * @param  list<OnePerEmailConstraint>  $claimConstraints
     * @param  array<string, mixed>|null  $botMeta
     * @param  array<string, mixed>|null  $moderationMeta
     * @param  array<string, ModerationOutcome>|null  $moderationOutcomes
     * @param  list<string>  $moderationRedactedPaths
     * @param  list<array{0: DuplicateCheck, 1: string, 2: string|null}>  $silentDuplicateTargets
     * @param  array<string, FormPayment>  $verifiedPayments
     * @return array{response: mixed, replay: array<string, mixed>}
     */
    private function enqueueDeferredSubmission(
        Container $container,
        FormConfig $config,
        Request $request,
        ContextTokenPayload $payload,
        SchemaSerializer $serializer,
        array $authContext,
        array $validated,
        array $persistable,
        array $originalState,
        ?string $actionName,
        ?AbstractAction $matchedAction,
        array $warnings,
        array $positive,
        array $info,
        array $verificationFields = [],
        array $verificationTokens = [],
        array $claimConstraints = [],
        ?string $sessionId = null,
        ?string $redeemInvitationId = null,
        ?array $botMeta = null,
        ?array $moderationMeta = null,
        ?ModerationService $moderationService = null,
        ?array $moderationOutcomes = null,
        array $moderationRedactedPaths = [],
        array $silentDuplicateTargets = [],
        int|string|null $ignoreKey = null,
        array $verifiedPayments = [],
    ): array {
        $scheduledFor = null;
        $status = 'queued';

        if ($config->isDeferred() && $config->getDeferredScheduledForField() !== null) {
            $rawSchedule = PathResolver::get($validated, $config->getDeferredScheduledForField());
            $parsedSchedule = $this->parseDeferredSchedule($rawSchedule, $config->getTimezone());
            if ($parsedSchedule !== null && $parsedSchedule->greaterThan(CarbonImmutable::now('UTC'))) {
                $scheduledFor = $parsedSchedule;
                $status = 'scheduled';
            }
        }

        $user = $request->user();
        $actorType = $user !== null ? $user::class : null;
        $actorRawId = $user?->getAuthIdentifier();
        $actorId = is_scalar($actorRawId) ? (string) $actorRawId : null;

        $rawSubjectKey = $this->record?->getKey();
        $enqueueSubjectId = is_int($rawSubjectKey) || is_string($rawSubjectKey)
            ? $rawSubjectKey
            : $payload->subjectId;

        $ipHash = null;
        $truncatedUserAgent = null;
        if ($config->capturesConsentSnapshot() && $container->bound(ConsentSnapshotRecorder::class)) {
            $recorder = $container->make(ConsentSnapshotRecorder::class);
            $ipHash = $recorder->hashIp($request->ip());
            $truncatedUserAgent = $recorder->truncateUserAgent($request->userAgent());
        }

        $availabilityConfig = $config->getAvailabilityConfig();
        $hasAvailability = $availabilityConfig !== null && ($availabilityConfig->hasWindow() || $availabilityConfig->hasQuota());

        $store = $container->make(DeferredSubmissionStore::class);
        $transactions = $container->make(FormTransactionManager::class);
        $envelope = [
            'validated' => $validated,
            'persistable' => $persistable,
            'originalState' => $originalState,
            'optimisticLockHash' => $payload->optimisticLockHash,
            'allowedUploads' => $payload->allowedUploads,
            'quotaReserved' => $hasAvailability,
            'ipHash' => $ipHash,
            'userAgent' => $truncatedUserAgent,
            'invitationId' => $redeemInvitationId,
            'botMeta' => $botMeta,
            'moderationMeta' => $moderationMeta,
        ];

        /** @var array{row: object, created: bool} $enqueued */
        $enqueued = $transactions->run(function () use (
            $store,
            $container,
            $availabilityConfig,
            $hasAvailability,
            $payload,
            $actorType,
            $actorId,
            $enqueueSubjectId,
            $actionName,
            $status,
            $config,
            $scheduledFor,
            $envelope,
            $verificationFields,
            $validated,
            $authContext,
            $verificationTokens,
            $sessionId,
            $claimConstraints,
            $redeemInvitationId,
            $verifiedPayments,
        ): array {
            $record = $store->createOrFind(
                tenantId: $payload->tenantId,
                formKey: $this->id(),
                formClass: static::class,
                formVersion: $payload->version,
                ownerKey: $payload->ownerKey,
                actorType: $actorType,
                actorId: $actorId,
                subjectType: $this->record !== null ? $this->record::class : $payload->subjectType,
                subjectId: $enqueueSubjectId,
                actionName: $actionName,
                idempotencyKey: $payload->idempotencyKey,
                status: $status,
                queueConnection: $config->getDeferredConnection(),
                queueName: $config->getDeferredQueue(),
                scheduledFor: $scheduledFor,
                maxAttempts: $config->getDeferredMaxAttempts(),
                envelope: $envelope,
                connectionName: $this->record?->getConnectionName(),
            );

            if ($record['created']) {
                $createdSubmissionId = DeferredSubmissionStore::stringProperty($record['row'], 'id');

                if ($hasAvailability) {
                    $availabilityGuard = $container->bound(AvailabilityGuard::class)
                        ? $container->make(AvailabilityGuard::class)
                        : new AvailabilityGuard($container->bound('db') ? $container->make('db') : null);

                    $availabilityGuard->reserveSlot(
                        formKey: $this->id(),
                        config: $availabilityConfig,
                        tenantId: $payload->tenantId,
                        actorKey: $payload->ownerKey,
                        connectionName: $this->record?->getConnectionName(),
                    );
                }

                if ($verificationFields !== [] || $claimConstraints !== []) {
                    $this->verifyAndClaimForSubmission(
                        container: $container,
                        verificationFields: $verificationFields,
                        validated: $validated,
                        authContext: $authContext,
                        verificationTokens: $verificationTokens,
                        payload: $payload,
                        sessionId: $sessionId,
                        claimConstraints: $claimConstraints,
                        submissionId: $createdSubmissionId !== '' ? $createdSubmissionId : null,
                    );
                }

                if ($redeemInvitationId !== null && $container->bound(InvitationManager::class)) {
                    $container->make(InvitationManager::class)->redeem(
                        invitationId: $redeemInvitationId,
                        formKey: $this->id(),
                        tenantId: $payload->tenantId,
                        submissionId: $createdSubmissionId !== '' ? $createdSubmissionId : null,
                    );
                }

                if ($verifiedPayments !== [] && $container->bound(PaymentService::class)) {
                    $paymentService = $container->make(PaymentService::class);
                    foreach ($verifiedPayments as $paymentRow) {
                        $consumed = $paymentService->consumeAtomically(
                            payment: $paymentRow,
                            submissionId: $createdSubmissionId !== null && $createdSubmissionId !== ''
                                ? $createdSubmissionId
                                : $payload->idempotencyKey,
                            submissionReference: null,
                        );
                        if (! $consumed) {
                            throw new FormBuilderException(
                                message: 'This payment has already been used for another submission.',
                                errorCode: FormErrorCode::PaymentAlreadyConsumed->value,
                                statusCode: 409,
                            );
                        }
                    }
                }
            }

            return $record;
        }, $this->record?->getConnectionName());

        $this->markHandoffClaimedIfPresent($container, $payload);

        $row = $enqueued['row'];
        $created = $enqueued['created'];
        $submissionId = DeferredSubmissionStore::stringProperty($row, 'id') ?? '';
        $rowStatus = DeferredSubmissionStore::stringProperty($row, 'status') ?? $status;
        $rowScheduledFor = DeferredSubmissionStore::stringProperty($row, 'scheduled_for');

        if ($created && $submissionId !== '') {
            if ($moderationService !== null && $moderationOutcomes !== null && $moderationOutcomes !== []) {
                $moderationService->recordFlags(
                    formKey: $this->id(),
                    tenantId: $payload->tenantId,
                    submissionId: $submissionId,
                    outcomes: $moderationOutcomes,
                    redactedPaths: $moderationRedactedPaths,
                );
            }

            if ($silentDuplicateTargets !== [] && $container->bound(DuplicateDetectionService::class)) {
                $dupService = $container->make(DuplicateDetectionService::class);
                foreach ($silentDuplicateTargets as [$dupCheck, $dupPath, $dupName]) {
                    $dupService->dispatchSilentCheck(
                        check: $dupCheck,
                        formKey: $this->id(),
                        fieldPath: $dupPath,
                        rawValues: $validated,
                        tenantId: $payload->tenantId,
                        submissionId: $submissionId,
                        ignoreKey: $ignoreKey,
                        checkName: $dupName,
                    );
                }
            }

            $job = new ProcessDeferredSubmissionJob(
                deferredSubmissionId: $submissionId,
                tenantId: $payload->tenantId !== null ? (string) $payload->tenantId : null,
                tries: $config->getDeferredMaxAttempts(),
                backoffSeconds: $config->getDeferredBackoff(),
                timeout: $config->getDeferredTimeoutSeconds(),
            );

            if ($config->getDeferredConnection() !== null) {
                $job->onConnection($config->getDeferredConnection());
            }

            if ($config->getDeferredQueue() !== null) {
                $job->onQueue($config->getDeferredQueue());
            }

            if ($scheduledFor !== null) {
                $job->delay($scheduledFor);
            }

            $job->afterCommit();

            try {
                $dispatcher = $container->make(BusDispatcher::class);
                $dispatcher->dispatch($job);
            } catch (\Throwable $exception) {
                try {
                    $store->markFailed($submissionId, $payload->tenantId, 'dispatch_failed');
                } catch (\Throwable) {
                    // Cleanup failure must not mask the original dispatch error.
                }

                try {
                    if ($container->bound('log')) {
                        Log::error('Failed to dispatch deferred form submission job.', [
                            'submission_id' => $submissionId,
                            'form_id' => $this->id(),
                            'tenant_id_hash' => $this->hashTenantId($payload->tenantId),
                            'idempotency_hash' => DeferredSubmissionStore::stringProperty($row, 'idempotency_hash')
                                ?? hash('sha256', $payload->idempotencyKey),
                            'reason_code' => 'dispatch_failed',
                            'exception' => $exception::class,
                            'code' => $exception->getCode(),
                        ]);
                    }
                } catch (\Throwable) {
                    // Logging failure must not mask the original dispatch error.
                }

                throw $exception;
            }
        }

        $routePrefix = trim($config->getRoutePrefix(), '/');
        $statusEndpoint = $routePrefix === ''
            ? "/{$this->id()}/submissions/{$submissionId}/status"
            : "/{$routePrefix}/{$this->id()}/submissions/{$submissionId}/status";
        $receiptMessage = match ($rowStatus) {
            'scheduled' => $this->translatedError($container, 'form-builder::form-builder.receipt.scheduled_message', [], 'Your submission has been scheduled for processing.'),
            'failed' => DeferredSubmissionStore::clientErrorMessage(DeferredSubmissionStore::stringProperty($row, 'error_message')),
            default => $this->translatedError($container, 'form-builder::form-builder.receipt.queued_message', [], 'Your submission has been queued for processing.'),
        };

        $receipt = [
            'title' => $this->translatedError($container, 'form-builder::form-builder.receipt.queued_title', [], 'Submission received'),
            'message' => $receiptMessage,
            'status' => $rowStatus,
            'submissionId' => $submissionId,
            'statusEndpoint' => $statusEndpoint,
            'scheduledFor' => $rowScheduledFor !== null && $rowScheduledFor !== ''
                ? CarbonImmutable::parse($rowScheduledFor, 'UTC')->setTimezone('UTC')->format(\DateTimeInterface::ATOM)
                : $scheduledFor?->format(\DateTimeInterface::ATOM),
            'submittedAt' => CarbonImmutable::now('UTC')->format(\DateTimeInterface::ATOM),
            'allowNewSubmission' => true,
            'printable' => true,
        ];

        $receiptResult = FormSubmissionResult::showReceipt(
            receipt: $receipt,
            message: $receiptMessage,
        );

        return $this->buildPostSubmitOutcome(
            request: $request,
            config: $config,
            payload: $payload,
            serializer: $serializer,
            authContext: $authContext,
            validated: $validated,
            matchedAction: $matchedAction,
            result: $receiptResult,
            warnings: $warnings,
            positive: $positive,
            info: $info,
        );
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $persistable
     * @param  array<string, mixed>  $originalState
     * @param  array<string, list<string>>  $warnings
     * @param  array<string, string>  $positive
     * @param  array<string, string>  $info
     * @param  array{linkId: string, expiresAt: int}|null  $singleUseGuestLink
     * @param  list<NodeContract>|null  $rawNodes
     * @param  array<string, mixed>|null  $botMeta
     * @param  array<string, mixed>|null  $moderationMeta
     * @param  list<array{0: string, 1: FieldContract, 2: FieldVerificationConfig}>  $verificationFields
     * @param  array<string, string>  $verificationTokens
     * @param  list<OnePerEmailConstraint>  $claimConstraints
     * @param  array<string, FormPayment>  $verifiedPayments
     * @param  array<string, array<string, string>>  $clientHoldTokens
     */
    private function executeCoreSubmission(
        Container $container,
        FormConfig $config,
        ContextTokenPayload $payload,
        array $nodes,
        array $authContext,
        array &$validated,
        array &$persistable,
        array $originalState,
        ?string $actionName,
        ?string $actorId,
        int|string|null $originalSubjectId,
        array $warnings,
        array $positive,
        array $info,
        bool $expectsPlainJson,
        bool $failOnDestinationError,
        ?string $deferredSubmissionId = null,
        ?string $deferredIdempotencyHash = null,
        ?int $durationMs = null,
        ?string $sessionHash = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?array $singleUseGuestLink = null,
        ?string $preHashedIp = null,
        bool $quotaReserved = false,
        ?array $rawNodes = null,
        ?string $source = null,
        ?string $transport = null,
        ?array $botMeta = null,
        ?array $moderationMeta = null,
        array $verificationFields = [],
        array $verificationTokens = [],
        array $claimConstraints = [],
        ?string $sessionId = null,
        ?string $redeemInvitationId = null,
        array $verifiedPayments = [],
        ?FormTimedSession $activeTimerSession = null,
        bool $waitlistAcknowledged = false,
        array $clientHoldTokens = [],
    ): mixed {
        $this->currentChanges = StateDiffer::diff($originalState, $persistable, $this->getRedactedPaths());

        /** @var list<array{name: string, driver: DestinationDriverContract, config: array<string, mixed>}> $inlineDestinations */
        $inlineDestinations = [];
        /** @var list<array{name: string, driver: DestinationDriverContract, config: array<string, mixed>}> $outboundDestinations */
        $outboundDestinations = [];
        $hasEloquentDestination = false;

        $configuredDestinations = $config->getDestinations();
        if ($configuredDestinations !== []) {
            $destinationManager = $this->resolveDestinationManager($container);
            foreach ($configuredDestinations as $entry) {
                /** @var DestinationDriverContract $driver */
                $driver = $destinationManager->driver($entry['driver']);
                $resolvedEntry = [
                    'name' => $entry['driver'],
                    'driver' => $driver,
                    'config' => $entry['config'],
                ];

                if ($driver->isTransactional()) {
                    $inlineDestinations[] = $resolvedEntry;
                    if ($driver instanceof EloquentDestinationDriver) {
                        $hasEloquentDestination = true;
                    }
                } else {
                    $outboundDestinations[] = $resolvedEntry;
                }
            }
        }

        $pipelineSteps = $config->getPipelineSteps();
        $pipelineTransactional = $config->isPipelineTransactional();
        $pipelineRunner = $pipelineSteps !== []
            ? ($container->bound(SubmissionPipeline::class)
                ? $container->make(SubmissionPipeline::class)
                : new SubmissionPipeline($container))
            : null;

        $transactions = $container->make(FormTransactionManager::class);
        $previousRecord = $this->record;
        $this->lastStoredSubmission = null;
        $submissionStore = null;
        $storedSubmission = null;
        $scanConfig = $config->getFileScanningConfig();

        // Wait for pending upload scans before opening the DB transaction to avoid holding locks / stale snapshots.
        $this->preflightUploadScans($container, $scanConfig, $payload, $nodes, $persistable);

        try {
            $result = $transactions->run(function () use (
                $container,
                $config,
                $payload,
                $transactions,
                $authContext,
                $nodes,
                &$persistable,
                &$validated,
                $originalState,
                $warnings,
                $positive,
                $info,
                $expectsPlainJson,
                $inlineDestinations,
                $hasEloquentDestination,
                $pipelineSteps,
                $pipelineTransactional,
                $pipelineRunner,
                $actionName,
                $ipAddress,
                $userAgent,
                $singleUseGuestLink,
                $preHashedIp,
                $quotaReserved,
                $rawNodes,
                $source,
                $botMeta,
                $moderationMeta,
                $verificationFields,
                $verificationTokens,
                $claimConstraints,
                $sessionId,
                $redeemInvitationId,
                $scanConfig,
                $verifiedPayments,
                $activeTimerSession,
                $waitlistAcknowledged,
                $clientHoldTokens,
                &$submissionStore,
                &$storedSubmission,
            ): mixed {
                if ($singleUseGuestLink !== null) {
                    $this->claimSingleUseGuestLinkOrFail($container, $payload, $singleUseGuestLink);
                    $transactions->onRollback(function () use ($singleUseGuestLink, $payload): void {
                        ContextSigner::releaseGuestLink($this->id(), $singleUseGuestLink['linkId'], $payload->tenantId);
                    });
                }

                if ($this->record !== null && $this->record->exists && $config->usesOptimisticLock()) {
                    $guard = $container->make(OptimisticLockGuard::class);

                    $guard->assertUnchanged(
                        model: $this->record,
                        expectedHash: $payload->optimisticLockHash,
                        column: $config->getOptimisticLockColumn(),
                    );
                }

                $availabilityConfig = $config->getAvailabilityConfig();
                if (! $quotaReserved && $availabilityConfig !== null && ($availabilityConfig->hasWindow() || $availabilityConfig->hasQuota())) {
                    $availabilityGuard = $container->bound(AvailabilityGuard::class)
                        ? $container->make(AvailabilityGuard::class)
                        : new AvailabilityGuard($container->bound('db') ? $container->make('db') : null);

                    $availabilityGuard->reserveSlot(
                        formKey: $this->id(),
                        config: $availabilityConfig,
                        tenantId: $payload->tenantId,
                        actorKey: $payload->ownerKey,
                        connectionName: $this->record?->getConnectionName(),
                    );
                }

                // Consume OTP tokens and record one-per-email/phone claims atomically inside the DB transaction
                // before promoting uploads or persisting data so downstream failures roll back both.
                $consumedAndClaimed = ['verifications' => [], 'claims' => []];
                if ($verificationFields !== [] || $claimConstraints !== []) {
                    $consumedAndClaimed = $this->verifyAndClaimForSubmission(
                        container: $container,
                        verificationFields: $verificationFields,
                        validated: $validated,
                        authContext: $authContext,
                        verificationTokens: $verificationTokens,
                        payload: $payload,
                        sessionId: $sessionId,
                        claimConstraints: $claimConstraints,
                    );
                }

                $shouldDeferModelBound = ($this->record !== null && ! $this->record->exists)
                    || ($hasEloquentDestination && $this->record === null);
                /** @var list<array{absolutePath: string, trackingPath: string, field: FileUpload, value: mixed}> $deferredUploads */
                $deferredUploads = [];

                // Render Wave 4E annotations (track derived files & defer original deletion to afterCommit).
                $this->renderAnnotationsBeforePromotion($container, $nodes, $persistable, $payload, $transactions);

                // Snapshot clean transcodable uploads before promotion removes temp ledger tokens.
                $transcodeQueue = $this->collectTranscodableUploads($container, $nodes, $persistable, $payload);

                $this->promoteUploads($container, $persistable, $payload, $transactions, $nodes, $shouldDeferModelBound, $deferredUploads, $scanConfig);

                // Atomic Wave 4E capacity claims inside the submission transaction (rolls back on any throw).
                $this->claimCapacityForSubmission($container, $nodes, $validated, $payload, $waitlistAcknowledged, $clientHoldTokens);

                // Lock quiz attempt row and sync locked immediate-check answers before persistence.
                $quizConfig = $config->getQuizConfig();
                $lockedQuizAttempt = null;
                if ($quizConfig !== null && $payload->attemptId !== null) {
                    $lockedQuizAttempt = $this->lockQuizAttemptForSubmission($payload);
                    if (! $lockedQuizAttempt instanceof FormQuizAttempt || $lockedQuizAttempt->status !== 'in_progress') {
                        throw QuizAttemptException::attemptClosed();
                    }

                    if ($container->bound(QuizService::class)) {
                        $lockedAnswers = $lockedQuizAttempt->locked_answers;
                        if (is_array($lockedAnswers) && $lockedAnswers !== []) {
                            $quizService = $container->make(QuizService::class);
                            $validated = $quizService->applyLockedAnswers($lockedQuizAttempt, $validated);
                            $persistable = $quizService->applyLockedAnswers($lockedQuizAttempt, $persistable);
                            $this->lastValidatedData = $validated;
                            $this->currentChanges = StateDiffer::diff($originalState, $persistable, $this->getRedactedPaths());
                        }
                    }
                }

                $submissionConfig = $config->getSubmissionConfig();
                $shouldStoreSubmission = $submissionConfig !== null
                    ? $submissionConfig->enabled
                    : $this->readConfigBool($container, 'form-builder.submissions.store_by_default', false);

                if ($shouldStoreSubmission) {
                    $submissionStore = $this->resolveSubmissionStore($container);
                    $schemaArchive = $this->resolveSchemaArchive($container);
                    $archivedSchemaHash = $schemaArchive->ensure($this);
                    $submitter = ($authContext['user'] ?? null) instanceof Authenticatable
                        ? $authContext['user']
                        : null;
                    $submissionMeta = $this->buildSubmissionStoreMeta(
                        source: $source,
                        ipAddress: $ipAddress,
                        preHashedIp: $preHashedIp,
                        userAgent: $userAgent,
                        botMeta: $botMeta,
                        moderationMeta: $moderationMeta,
                    );

                    $storedSubmission = $submissionStore->record(
                        form: $this,
                        values: $persistable,
                        processingStatus: 'processing',
                        status: 'submitted',
                        submitter: $submitter,
                        subject: $this->record,
                        idempotencyKey: $payload->idempotencyKey,
                        meta: $submissionMeta,
                        schemaHash: $archivedSchemaHash,
                        nodes: $nodes,
                        tenantId: $payload->tenantId,
                        submissionConfig: $submissionConfig,
                        dispatchEvent: true,
                    );
                    $this->lastStoredSubmission = $storedSubmission;

                    foreach ($consumedAndClaimed['verifications'] as $verificationRow) {
                        $verificationRow->submission_id = $storedSubmission->id;
                        $verificationRow->save();
                    }

                    foreach ($consumedAndClaimed['claims'] as $claimRow) {
                        $claimRow->submission_id = $storedSubmission->id;
                        $claimRow->save();
                    }

                    if ($this->lastCapacityResult !== null) {
                        $capClaimIds = array_map(
                            static fn ($claim): string => $claim->id,
                            [...$this->lastCapacityResult->allConfirmed(), ...$this->lastCapacityResult->allWaitlisted()],
                        );
                        if ($capClaimIds !== []) {
                            FormCapacityClaim::query()
                                ->whereIn('id', $capClaimIds)
                                ->update(['submission_id' => $storedSubmission->id]);
                        }
                    }
                }

                // Grade Wave 4E quiz attempt after submission persistence so QuizAttemptSubmitted carries submissionId.
                if ($lockedQuizAttempt instanceof FormQuizAttempt) {
                    $this->gradeQuizForSubmission(
                        $container,
                        $config,
                        $nodes,
                        $validated,
                        $payload,
                        $authContext,
                        $storedSubmission?->id,
                        $lockedQuizAttempt,
                    );
                }

                if ($storedSubmission instanceof FormSubmission && $this->lastQuizResult !== null) {
                    $updatedMeta = is_array($storedSubmission->meta) ? $storedSubmission->meta : [];
                    $updatedMeta['quiz'] = $this->lastQuizResult->toSubmissionMeta();
                    $storedSubmission->meta = $updatedMeta;
                    $storedSubmission->save();
                }

                // Atomic single-use payment consumption inside the submission transaction.
                if ($verifiedPayments !== [] && $container->bound(PaymentService::class)) {
                    $paymentService = $container->make(PaymentService::class);
                    foreach ($verifiedPayments as $paymentRow) {
                        $consumed = $paymentService->consumeAtomically(
                            payment: $paymentRow,
                            submissionId: $storedSubmission instanceof FormSubmission ? $storedSubmission->id : $payload->idempotencyKey,
                            submissionReference: $storedSubmission?->reference,
                        );
                        if (! $consumed) {
                            throw new FormBuilderException(
                                message: 'This payment has already been used for another submission.',
                                errorCode: FormErrorCode::PaymentAlreadyConsumed->value,
                                statusCode: 409,
                            );
                        }
                    }
                }

                if ($activeTimerSession instanceof FormTimedSession) {
                    $activeTimerSession->status = TimerStatus::Submitted->value;
                    $activeTimerSession->submitted_at = CarbonImmutable::now('UTC');
                    $activeTimerSession->save();
                }

                foreach ($transcodeQueue as $job) {
                    $transactions->afterCommit(static function () use ($job): void {
                        dispatch($job);
                    });
                }

                // Redeem the invitation slot inside the DB transaction prior to persistence/outbound destinations.
                if ($redeemInvitationId !== null && $container->bound(InvitationManager::class)) {
                    $container->make(InvitationManager::class)->redeem(
                        invitationId: $redeemInvitationId,
                        formKey: $this->id(),
                        tenantId: $payload->tenantId,
                        submissionId: $storedSubmission?->id,
                    );
                }

                $dtoClass = $config->getDtoClass();
                $destination = function (SubmissionContext $ctx) use (
                    $container,
                    $dtoClass,
                    $payload,
                    $transactions,
                    $authContext,
                    $nodes,
                    &$persistable,
                    &$deferredUploads,
                    $validated,
                    $inlineDestinations,
                    $hasEloquentDestination,
                    $actionName,
                    $scanConfig,
                ): mixed {
                    if (($dtoClass === null || $deferredUploads !== []) && is_array($ctx->data)) {
                        /** @var array<string, mixed> $updatedData */
                        $updatedData = $ctx->data;
                        $persistable = $updatedData;
                    }

                    $didPromoteDeferred = false;

                    if ($this->record !== null && ! $hasEloquentDestination) {
                        $this->persistRecord($container, $persistable, $validated, $authContext, $nodes);
                        $ctx->record = $this->record;

                        if ($deferredUploads !== []) {
                            $promotedEntries = $this->promoteDeferredUploads($container, $persistable, $payload, $transactions, $deferredUploads, $scanConfig);
                            $this->persistDeferredUploadChanges($container, $promotedEntries, $validated, $authContext, $nodes);
                            $deferredUploads = [];
                            $didPromoteDeferred = true;
                            if ($dtoClass === null) {
                                $ctx->data = $persistable;
                            }
                        }
                    }

                    if ($inlineDestinations !== []) {
                        foreach ($inlineDestinations as $entry) {
                            $destPayload = $this->buildDestinationPayload(
                                payload: $payload,
                                data: $persistable,
                                changes: $this->currentChanges,
                                actionName: $actionName,
                                meta: [
                                    'validated' => $validated,
                                    'authContext' => [...$authContext, 'record' => $this->record],
                                    'nodes' => $nodes,
                                ],
                            );
                            $destResult = $entry['driver']->deliver($this, $destPayload, $entry['config']);
                            if (! $destResult->ok) {
                                throw new \RuntimeException(
                                    $destResult->message ?? "Transactional destination [{$entry['name']}] failed.",
                                );
                            }

                            if ($deferredUploads !== [] && $this->record !== null && $this->record->exists) {
                                $promotedEntries = $this->promoteDeferredUploads($container, $persistable, $payload, $transactions, $deferredUploads, $scanConfig);
                                $this->persistDeferredUploadChanges($container, $promotedEntries, $validated, $authContext, $nodes);
                                $deferredUploads = [];
                                $didPromoteDeferred = true;
                                if ($dtoClass === null) {
                                    $ctx->data = $persistable;
                                }
                            }
                        }

                        if ($deferredUploads !== []) {
                            $promotedEntries = $this->promoteDeferredUploads($container, $persistable, $payload, $transactions, $deferredUploads, $scanConfig);
                            $this->persistDeferredUploadChanges($container, $promotedEntries, $validated, $authContext, $nodes);
                            $deferredUploads = [];
                            $didPromoteDeferred = true;
                            if ($dtoClass === null) {
                                $ctx->data = $persistable;
                            }
                        }

                        $ctx->record = $this->record;
                    }

                    if ($dtoClass !== null) {
                        $handleArg = ! $didPromoteDeferred && $ctx->data instanceof $dtoClass
                            ? $ctx->data
                            : $container->make(DtoHydrator::class)->hydrate($dtoClass, $persistable);
                        $handled = $this->handle($handleArg);
                    } else {
                        $handled = $this->handle($persistable);
                    }

                    $ctx->result = $handled;

                    return $handled;
                };

                $initialContextData = ($dtoClass !== null && $deferredUploads === [])
                    ? $container->make(DtoHydrator::class)->hydrate($dtoClass, $persistable)
                    : $persistable;

                $submissionContext = new SubmissionContext(
                    form: $this,
                    data: $initialContextData,
                    validated: $validated,
                    changes: $this->currentChanges,
                    record: $this->record,
                    tenantId: $payload->tenantId,
                    ownerKey: $payload->ownerKey,
                    idempotencyKey: $payload->idempotencyKey,
                    actionName: $actionName,
                );

                if ($pipelineRunner !== null && $pipelineTransactional) {
                    $handled = $pipelineRunner->run($submissionContext, $pipelineSteps, $destination);
                } else {
                    $handled = $destination($submissionContext);
                }

                if ($this->hasExternalErrors()) {
                    $external = $this->getExternalErrors();
                    $this->clearExternalErrors();

                    throw FormValidationException::fromFeedback(
                        errors: $external['errors'],
                        errorBag: $this->errorBag(),
                        warnings: $warnings,
                        requiredWarnings: [],
                        warningsRequireAcknowledgement: false,
                        positive: $positive,
                        info: $info,
                        actionableErrors: $external['actionableErrors'],
                        asJsonResponse: $expectsPlainJson,
                        formId: $this->id(),
                    );
                }

                if ($config->capturesConsentSnapshot() && $container->bound(ConsentSnapshotRecorder::class)) {
                    $recorder = $container->make(ConsentSnapshotRecorder::class);
                    $redactedPaths = $this->resolveSerializer($container)->collectEffectiveSensitivePaths(
                        $rawNodes ?? $nodes,
                        $config,
                        includePasswords: true,
                    );
                    $consents = $recorder->collectConsents(
                        nodes: $nodes,
                        submittedValues: $validated,
                        interpolationData: $validated,
                        authContext: $authContext,
                        redactedPaths: $redactedPaths,
                    );

                    if ($consents !== []) {
                        $rawSubjectId = $this->record?->getKey();
                        $consentSubjectId = is_int($rawSubjectId) || is_string($rawSubjectId)
                            ? $rawSubjectId
                            : $payload->subjectId;

                        $recorder->record(
                            tenantId: $payload->tenantId,
                            formKey: $this->id(),
                            formClass: static::class,
                            formVersion: $payload->version,
                            subjectType: $this->record !== null ? $this->record::class : $payload->subjectType,
                            subjectId: $consentSubjectId,
                            ownerKey: $payload->ownerKey,
                            idempotencyKey: $payload->idempotencyKey,
                            ipAddress: $ipAddress,
                            userAgent: $userAgent,
                            consents: $consents,
                            connectionName: $this->record?->getConnectionName(),
                            preHashedIp: $preHashedIp,
                        );
                    }
                }

                if ($storedSubmission !== null && $submissionStore !== null) {
                    $storedSubmission = $submissionStore->markCompleted(
                        $storedSubmission,
                        dispatchEvent: true,
                        subject: $this->record,
                        payload: $persistable,
                        form: $this,
                        nodes: $nodes,
                    );
                    $this->lastStoredSubmission = $storedSubmission;
                }

                return $handled;
            }, $this->record?->getConnectionName());
        } catch (\Throwable $exception) {
            $this->record = $previousRecord;
            if ($storedSubmission !== null && $submissionStore !== null) {
                // Defer markFailed until after rollback with persist: false so PostgreSQL 25P02 never masks $exception.
                try {
                    $submissionStore->markFailed($storedSubmission, $exception, dispatchEvent: true, persist: false);
                } catch (\Throwable) {
                    // Event listener failure must never mask the original submission exception.
                }

                $submissionStore->forgetLastRecorded($this->id());
                $this->lastStoredSubmission = null;
            }

            if ($verifiedPayments !== [] && $container->bound('events')) {
                $reasonCode = $exception instanceof FormBuilderException
                    ? $exception->errorCode
                    : 'submission_failed';
                $dispatcher = $container->make('events');
                foreach ($verifiedPayments as $paymentRow) {
                    try {
                        $dispatcher->dispatch(new PaymentSubmissionFailed(
                            paymentId: $paymentRow->id,
                            formKey: $this->id(),
                            tenantId: $payload->tenantId,
                            amount: $paymentRow->amount,
                            currency: $paymentRow->currency,
                            status: $paymentRow->status->value,
                            reasonCode: $reasonCode,
                        ));
                    } catch (\Throwable) {
                        // Listener failure must never mask the original submission exception.
                    }
                }
            }

            throw $exception;
        }

        $this->markHandoffClaimedIfPresent($container, $payload, $deferredSubmissionId, $deferredIdempotencyHash);

        // Post-commit hooks (isolated so failures after DB commit never prevent idempotency caching).
        if ($pipelineRunner !== null && ! $pipelineTransactional) {
            try {
                $postCommitContext = new SubmissionContext(
                    form: $this,
                    data: $persistable,
                    validated: $validated,
                    changes: $this->currentChanges,
                    record: $this->record,
                    tenantId: $payload->tenantId,
                    ownerKey: $payload->ownerKey,
                    idempotencyKey: $payload->idempotencyKey,
                    actionName: $actionName,
                    result: $result,
                );
                $result = $pipelineRunner->run(
                    $postCommitContext,
                    $pipelineSteps,
                    static fn (SubmissionContext $ctx): mixed => $ctx->result,
                );
            } catch (\Throwable $exception) {
                $this->logPostCommitWarning(
                    $container,
                    'Non-transactional submission pipeline failed after transaction commit.',
                    $payload,
                    $exception,
                    deferredSubmissionId: $deferredSubmissionId,
                    deferredIdempotencyHash: $deferredIdempotencyHash,
                );
            }
        }

        if ($config->revisionsEnabled() && $container->bound(RevisionStore::class)) {
            try {
                $container->make(RevisionStore::class)->record(
                    form: $this,
                    payload: $payload,
                    persistable: $persistable,
                    changes: $this->currentChanges,
                    actionName: $actionName,
                    actorId: $actorId,
                );
            } catch (\Throwable $exception) {
                $this->logPostCommitWarning(
                    $container,
                    'Failed to record form revision after transaction commit.',
                    $payload,
                    $exception,
                    deferredSubmissionId: $deferredSubmissionId,
                    deferredIdempotencyHash: $deferredIdempotencyHash,
                );
            }
        }

        foreach ($outboundDestinations as $entry) {
            $destResult = null;

            try {
                $destPayload = $this->buildDestinationPayload(
                    payload: $payload,
                    data: $persistable,
                    changes: $this->currentChanges,
                    actionName: $actionName,
                );
                $destResult = $entry['driver']->deliver($this, $destPayload, $entry['config']);
                if (! $destResult->ok) {
                    $this->logDestinationWarning(
                        $container,
                        $entry['name'],
                        $payload,
                        $destResult,
                        deferredSubmissionId: $deferredSubmissionId,
                        deferredIdempotencyHash: $deferredIdempotencyHash,
                    );
                }
            } catch (\Throwable $exception) {
                $this->logPostCommitWarning(
                    $container,
                    'Outbound destination threw after transaction commit.',
                    $payload,
                    $exception,
                    reasonCode: 'destination_failed',
                    driverName: $entry['name'],
                    deferredSubmissionId: $deferredSubmissionId,
                    deferredIdempotencyHash: $deferredIdempotencyHash,
                );
                if ($failOnDestinationError && ($entry['config']['fail_on_destination_error'] ?? false) === true) {
                    throw $exception;
                }

                continue;
            }

            if (
                $failOnDestinationError
                && ! $destResult->ok
                && ($entry['config']['fail_on_destination_error'] ?? false) === true
            ) {
                throw new \RuntimeException(
                    $destResult->message ?? "Outbound destination [{$entry['name']}] delivery failed.",
                );
            }
        }

        $outboundFluent = $config->getOutboundDestinations();
        if ($outboundFluent !== [] && $container->bound(DestinationDispatcher::class)) {
            try {
                $nowUtc = CarbonImmutable::now('UTC');
                $subjectRef = $this->lastStoredSubmission?->id;
                if (! is_string($subjectRef) || $subjectRef === '') {
                    $subjectRef = $payload->idempotencyKey !== ''
                        ? $payload->idempotencyKey
                        : Str::ulid()->toBase32();
                }

                $subjectRevision = '0';
                if ($originalSubjectId !== null) {
                    $editCount = $this->lastStoredSubmission?->edit_count;
                    $subjectRevision = is_int($editCount) && $editCount > 0
                        ? $editCount.':'.$nowUtc->format('Y-m-d\TH:i:s.u\Z')
                        : $nowUtc->format('Y-m-d\TH:i:s.u\Z');
                }

                $excludedFields = $this->getExcludedFromDestinationPaths();
                $sensitivePaths = $this->getSensitivePaths();
                $files = $this->extractDestinationFileDescriptors(
                    container: $container,
                    nodes: $nodes,
                    data: $persistable,
                    excludedFields: $excludedFields,
                    sensitivePaths: $sensitivePaths,
                );

                $snapshot = new DestinationPayloadSnapshot(
                    event: $originalSubjectId !== null ? DestinationEvent::SubmissionUpdated : DestinationEvent::SubmissionCreated,
                    formKey: $this->id(),
                    formVersion: $payload->version,
                    schemaHash: $payload->schemaHash,
                    data: $persistable,
                    tenantId: $payload->tenantId !== null ? (string) $payload->tenantId : null,
                    submissionId: $this->lastStoredSubmission?->id,
                    submissionReference: $this->lastStoredSubmission?->reference,
                    submissionStatus: $this->lastStoredSubmission?->status,
                    submittedAt: $nowUtc,
                    subjectRef: $subjectRef,
                    subjectRevision: $subjectRevision,
                    files: $files,
                    excludedFields: $excludedFields,
                    meta: ['action' => $actionName, 'source' => $source],
                    occurredAt: $nowUtc,
                    triggeredBy: $source ?? 'system',
                );

                $container->make(DestinationDispatcher::class)->dispatch(
                    destinations: $outboundFluent,
                    payload: $snapshot,
                    sensitivePaths: $sensitivePaths,
                    afterCommit: false,
                );
            } catch (\Throwable $exception) {
                $this->logPostCommitWarning(
                    $container,
                    'E03 outbound destination dispatch threw after transaction commit.',
                    $payload,
                    $exception,
                    reasonCode: 'destination_failed',
                    deferredSubmissionId: $deferredSubmissionId,
                    deferredIdempotencyHash: $deferredIdempotencyHash,
                );
            }
        }

        try {
            $this->afterSave($result, $this->currentChanges);
        } catch (\Throwable $exception) {
            $this->logPostCommitWarning(
                $container,
                'Form afterSave hook failed after transaction commit.',
                $payload,
                $exception,
                deferredSubmissionId: $deferredSubmissionId,
                deferredIdempotencyHash: $deferredIdempotencyHash,
            );
        }

        try {
            $this->purgeDraftsAndAutosaves($container, $config, $payload->ownerKey, $originalSubjectId, $payload->tenantId);
        } catch (\Throwable $exception) {
            $this->logPostCommitWarning(
                $container,
                'Failed to purge form drafts or autosaves after transaction commit.',
                $payload,
                $exception,
                deferredSubmissionId: $deferredSubmissionId,
                deferredIdempotencyHash: $deferredIdempotencyHash,
            );
        }

        $partialConfig = $config->getPartialCaptureConfig();
        if ($partialConfig !== null && $partialConfig->enabled && $container->bound(PartialSubmissionStore::class)) {
            try {
                $container->make(PartialSubmissionStore::class)->markCompleted(
                    formKey: $this->id(),
                    ownerKey: $payload->ownerKey,
                    tenantId: $payload->tenantId,
                );
            } catch (\Throwable $exception) {
                $this->logPostCommitWarning(
                    $container,
                    'Failed to mark partial submission capture as completed after transaction commit.',
                    $payload,
                    $exception,
                    deferredSubmissionId: $deferredSubmissionId,
                    deferredIdempotencyHash: $deferredIdempotencyHash,
                );
            }
        }

        try {
            $this->dispatchSubmittedEvent(
                $container,
                $payload,
                $originalSubjectId,
                $actionName,
                $persistable,
                source: $source,
                durationMs: $durationMs,
                transport: $transport,
            );
        } catch (\Throwable $exception) {
            $this->logPostCommitWarning(
                $container,
                'Failed to dispatch FormSubmitted event after transaction commit.',
                $payload,
                $exception,
                deferredSubmissionId: $deferredSubmissionId,
                deferredIdempotencyHash: $deferredIdempotencyHash,
            );
        }

        if (
            ($this->lastTimerMeta['auto_submitted'] ?? false) === true
            && isset($this->lastTimerMeta['session_id'])
            && is_string($this->lastTimerMeta['session_id'])
            && $container->bound('events')
        ) {
            try {
                /** @var list<string> $droppedPaths */
                $droppedPaths = [];
                if (isset($this->lastTimerMeta['dropped']) && is_array($this->lastTimerMeta['dropped'])) {
                    foreach ($this->lastTimerMeta['dropped'] as $droppedPath) {
                        if (is_string($droppedPath)) {
                            $droppedPaths[] = $droppedPath;
                        }
                    }
                }

                $container->make('events')->dispatch(new TimedSubmissionAutoSubmitted(
                    timerId: $this->lastTimerMeta['session_id'],
                    formKey: $this->id(),
                    droppedPaths: $droppedPaths,
                    finalizedFromAutosave: ($this->lastTimerMeta['finalized_from_autosave'] ?? false) === true,
                    tenantId: TenantContext::normalize($payload->tenantId),
                ));
            } catch (\Throwable $exception) {
                $this->logPostCommitWarning(
                    $container,
                    'Failed to dispatch TimedSubmissionAutoSubmitted event after transaction commit.',
                    $payload,
                    $exception,
                    deferredSubmissionId: $deferredSubmissionId,
                    deferredIdempotencyHash: $deferredIdempotencyHash,
                );
            }
        }

        $this->recordSubmittedTelemetry(
            container: $container,
            config: $config,
            payload: $payload,
            durationMs: $durationMs,
            sessionHash: $sessionHash,
            deferredSubmissionId: $deferredSubmissionId,
            deferredIdempotencyHash: $deferredIdempotencyHash,
        );

        return $result;
    }

    private function recordSubmittedTelemetry(
        Container $container,
        FormConfig $config,
        ContextTokenPayload $payload,
        ?int $durationMs,
        ?string $sessionHash,
        ?string $deferredSubmissionId = null,
        ?string $deferredIdempotencyHash = null,
    ): void {
        $formOverride = $config->getTelemetryEnabledOverride();
        $driverName = $config->getTelemetryDriver();
        $globalDriver = $this->readConfigString($container, 'form-builder.telemetry.driver', 'null');
        $effectiveDriver = ($driverName !== null && $driverName !== '') ? $driverName : $globalDriver;

        $enabled = $formOverride ?? ($effectiveDriver !== 'null');
        if (! $enabled || ! $container->bound(TelemetryManager::class)) {
            return;
        }

        try {
            $driver = $container->make(TelemetryManager::class)->driver($driverName);
            if (! $driver instanceof TelemetryDriverContract) {
                throw new \UnexpectedValueException('Configured telemetry driver must implement '.TelemetryDriverContract::class.'.');
            }

            $event = new TelemetryEvent(
                formKey: $this->id(),
                eventType: TelemetryEventType::FormSubmitted,
                formVersion: $payload->version,
                tenantId: TenantContext::normalize($payload->tenantId),
                durationMs: $durationMs,
                sessionHash: $sessionHash,
            );

            $driver->record($event);
        } catch (\Throwable $exception) {
            $this->logPostCommitWarning(
                $container,
                'Failed to record form submission telemetry after transaction commit.',
                $payload,
                $exception,
                reasonCode: 'telemetry_failed',
                driverName: $effectiveDriver,
                deferredSubmissionId: $deferredSubmissionId,
                deferredIdempotencyHash: $deferredIdempotencyHash,
            );
        }
    }

    private function resolveTelemetrySessionHash(Container $container, Request $request): ?string
    {
        if (! $request->hasSession()) {
            return null;
        }

        $appKey = $this->readConfigString($container, 'app.key', '');
        if ($appKey === '') {
            return null;
        }

        $sessionId = $request->session()->getId();
        if ($sessionId === '') {
            return null;
        }

        return TelemetryEvent::hashSession($sessionId, $appKey);
    }

    private function readConfigBool(Container $container, string $key, bool $default): bool
    {
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_bool($value) ? $value : $default;
    }

    private function resolveSubmissionStore(Container $container): SubmissionStore
    {
        return $container->bound(SubmissionStore::class)
            ? $container->make(SubmissionStore::class)
            : new SubmissionStore(container: $container);
    }

    private function resolveSchemaArchive(Container $container): SchemaArchiveContract
    {
        return $container->bound(SchemaArchiveContract::class)
            ? $container->make(SchemaArchiveContract::class)
            : new SchemaArchive($container);
    }

    /**
     * @param  array<string, mixed>|null  $botMeta
     * @param  array<string, mixed>|null  $moderationMeta
     * @return array<string, mixed>
     */
    private function buildSubmissionStoreMeta(
        ?string $source,
        ?string $ipAddress,
        ?string $preHashedIp,
        ?string $userAgent,
        ?array $botMeta = null,
        ?array $moderationMeta = null,
    ): array {
        $meta = [
            'source' => $source !== null && trim($source) !== '' ? trim($source) : 'web',
        ];

        if ($preHashedIp !== null && $preHashedIp !== '') {
            $meta['ip_hash'] = $preHashedIp;
        } elseif ($ipAddress !== null && $ipAddress !== '') {
            $ipKey = KeyDerivation::deriveKey(KeyDerivation::INFO_IP_HASH);
            $meta['ip_hash'] = hash_hmac('sha256', $ipAddress, $ipKey);
        }

        if ($userAgent !== null && $userAgent !== '') {
            $meta['user_agent'] = Str::substr($userAgent, 0, 512, 'UTF-8');
        }

        if ($botMeta !== null) {
            $meta['bot'] = $botMeta;
        }

        if ($moderationMeta !== null) {
            $meta['moderation'] = $moderationMeta;
        }

        if ($this->lastRandomizationSeed !== null) {
            $meta['seed'] = $this->lastRandomizationSeed;
        }

        if ($this->lastQuizResult !== null) {
            $meta['quiz'] = $this->lastQuizResult->toSubmissionMeta();
        }

        if ($this->lastCapacityResult !== null) {
            $meta['capacity'] = $this->lastCapacityResult->toSubmissionMeta();
        }

        if ($this->lastTimerMeta !== null) {
            $meta['timer'] = $this->lastTimerMeta;
        }

        return $meta;
    }

    /**
     * Resolve E10 context variables, lookup tables, and server conditions into `$authContext`
     * and return response `meta` (`variables`, `serverConditions`).
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $authContext
     * @return array<string, mixed>
     */
    private function hydrateEnterpriseLogicContext(
        Container $container,
        FormConfig $config,
        array $nodes,
        ?ContextTokenPayload $payload,
        Request $request,
        array $input,
        array &$authContext,
        bool $bypassServerConditionCache,
    ): array {
        $meta = [];
        $authContext['engine_version'] = $this->resolveEngineVersion($container);
        $authContext['engine_timezone'] = $config->getTimezone();
        $authContext['engine_lookup_tables'] = $config->getLookupTables();
        if ($container->bound('translator')) {
            $locale = (string) $container->make('translator')->getLocale();
            if ($locale !== '') {
                $authContext['engine_locale'] = $locale;
            }
        }

        $payloadVars = $payload !== null && is_array($payload->vars) ? $payload->vars : [];
        /** @var array<string, mixed> $frozenContext */
        $frozenContext = [];
        if (is_array($payloadVars['context'] ?? null)) {
            foreach ($payloadVars['context'] as $k => $v) {
                if (is_string($k)) {
                    $frozenContext[$k] = $v;
                }
            }
        }
        /** @var array<string, mixed> $frozenUser */
        $frozenUser = [];
        if (is_array($payloadVars['user'] ?? null)) {
            foreach ($payloadVars['user'] as $k => $v) {
                if (is_string($k)) {
                    $frozenUser[$k] = $v;
                }
            }
        }
        $viewer = $request->user() instanceof Authenticatable ? $request->user() : null;
        if (! array_key_exists('authenticated', $frozenUser)) {
            $frozenUser['authenticated'] = $viewer !== null;
        }

        $contextDefs = $config->getContextVariables();
        if ($contextDefs !== []) {
            $resolver = $container->bound(ContextVariableResolver::class)
                ? $container->make(ContextVariableResolver::class)
                : new ContextVariableResolver;
            $resolved = $resolver->resolvePerRequest(
                formKey: $this->id(),
                contextDefinitions: $contextDefs,
                frozenContext: $frozenContext,
                request: $request,
                user: $viewer,
            );
            /** @var array<string, mixed> $contextVars */
            $contextVars = $resolved['context'];

            $perRequestMeta = [];
            foreach ($contextDefs as $key => $def) {
                if ($def instanceof ContextVariable && $def->isPerRequest()) {
                    $perRequestMeta[$key] = $contextVars[$key] ?? null;
                }
            }
            if ($perRequestMeta !== []) {
                $meta['variables'] = ['context' => $perRequestMeta];
            }
        } else {
            /** @var array<string, mixed> $contextVars */
            $contextVars = $frozenContext;
        }

        $authContext['engine_context_vars'] = $contextVars;
        $authContext['engine_user_vars'] = $frozenUser;

        /** @var array<string, true> $visiblePaths */
        $visiblePaths = [];
        /** @var list<array{flagKey: string, definition: ServerConditionDefinition, scope: string|null, scopeRow: array<string, mixed>|null}> $pendingEvaluations */
        $pendingEvaluations = [];
        /** @var array<string, true> $seenFlagKeys */
        $seenFlagKeys = [];
        $enqueue = static function (ServerConditionDefinition $def, ?string $activeScope, ?array $activeRow) use (&$pendingEvaluations, &$seenFlagKeys): void {
            $hasRowDep = false;
            foreach ($def->dependsOn as $dep) {
                if (str_starts_with($dep, '$.')) {
                    $hasRowDep = true;
                    break;
                }
            }

            $effectiveScope = ($activeScope !== null && ($def->scope !== null || $hasRowDep))
                ? $activeScope
                : null;
            $flagKey = $effectiveScope !== null ? "{$def->key}@{$effectiveScope}" : $def->key;
            if (isset($seenFlagKeys[$flagKey])) {
                return;
            }
            $seenFlagKeys[$flagKey] = true;
            $pendingEvaluations[] = [
                'flagKey' => $flagKey,
                'definition' => $def,
                'scope' => $effectiveScope,
                'scopeRow' => $effectiveScope !== null ? $activeRow : null,
            ];
        };

        $collectServerDefs = function (
            array $items,
            bool $ancestorCanSee,
            ?string $prefix,
            ?string $activeScope,
            ?array $activeRow,
            bool $collectConditions,
        ) use (&$collectServerDefs, &$visiblePaths, $authContext, $input, $enqueue): void {
            foreach ($items as $node) {
                $canSee = $ancestorCanSee && CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext);
                if (! $canSee) {
                    continue;
                }

                if ($node instanceof BlockBuilder) {
                    $containerPath = $this->joinPath($prefix, $node->getName());
                    $visiblePaths[$containerPath] = true;
                    if ($collectConditions) {
                        foreach ($this->extractNodeServerConditions($node) as $def) {
                            $enqueue($def, $activeScope, $activeRow);
                        }
                    }

                    $allowedBlocks = [];
                    foreach ($node->getBlocks() as $block) {
                        if (! $block->canBeSeen($authContext)) {
                            continue;
                        }
                        $allowedBlocks[$block->getType()] = $block;
                        $collectServerDefs(
                            $block->getSchema(),
                            true,
                            "{$containerPath}.{$block->getType()}.{$node->getDataKey()}",
                            $activeScope,
                            $activeRow,
                            false,
                        );
                    }

                    if ($collectConditions && $allowedBlocks !== []) {
                        $rows = PathResolver::get($input, $containerPath);
                        if (is_array($rows)) {
                            $typeKey = $node->getTypeKey();
                            $dataKey = $node->getDataKey();
                            foreach ($rows as $index => $row) {
                                if (! is_int($index) || ! is_array($row)) {
                                    continue;
                                }
                                $blockType = $row[$typeKey] ?? null;
                                if (! is_string($blockType) || ! isset($allowedBlocks[$blockType])) {
                                    continue;
                                }
                                /** @var array<string, mixed> $blockRow */
                                $blockRow = is_array($row[$dataKey] ?? null) ? $row[$dataKey] : [];
                                $blockScope = "{$containerPath}.{$index}.{$dataKey}";
                                $collectServerDefs(
                                    $allowedBlocks[$blockType]->getSchema(),
                                    true,
                                    $blockScope,
                                    $blockScope,
                                    $blockRow,
                                    true,
                                );
                            }
                        }
                    }

                    continue;
                }

                if ($node instanceof Repeater) {
                    $containerPath = $this->joinPath($prefix, $node->getName());
                    $visiblePaths[$containerPath] = true;
                    if ($collectConditions) {
                        foreach ($this->extractNodeServerConditions($node) as $def) {
                            $enqueue($def, $activeScope, $activeRow);
                        }
                    }

                    $children = [...$node->getChildren(), ...$node->getPivotSchema()];
                    $collectServerDefs($children, true, $containerPath, $activeScope, $activeRow, false);

                    if ($collectConditions) {
                        $rows = PathResolver::get($input, $containerPath);
                        if (is_array($rows)) {
                            foreach ($rows as $index => $row) {
                                if (! is_int($index) || ! is_array($row)) {
                                    continue;
                                }
                                /** @var array<string, mixed> $rowData */
                                $rowData = $row;
                                $rowScope = "{$containerPath}.{$index}";
                                $collectServerDefs($children, true, $rowScope, $rowScope, $rowData, true);
                            }
                        }
                    }

                    continue;
                }

                if ($node instanceof ContainerContract) {
                    $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                    $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                        ? $this->joinPath($prefix, $groupPrefix)
                        : $prefix;
                    if ($nextPrefix !== null && $nextPrefix !== '') {
                        $visiblePaths[$nextPrefix] = true;
                    }
                    if ($collectConditions) {
                        foreach ($this->extractNodeServerConditions($node) as $def) {
                            $enqueue($def, $activeScope, $activeRow);
                        }
                    }

                    $collectServerDefs($node->getChildren(), true, $nextPrefix, $activeScope, $activeRow, $collectConditions);

                    continue;
                }

                if ($node instanceof AbstractField || $node instanceof AbstractDisplayElement) {
                    $path = $this->joinPath($prefix, $node->getName());
                    if ($path !== '') {
                        $visiblePaths[$path] = true;
                    }
                    if ($collectConditions) {
                        foreach ($node->getServerConditions() as $def) {
                            $enqueue($def, $activeScope, $activeRow);
                        }
                    }
                }
            }
        };

        $collectServerDefs($nodes, true, null, null, null, true);

        foreach ($config->getServerConditions() as $condKey => $definition) {
            if ($definition->targetPath !== null && ! $this->isServerConditionTargetVisible($definition->targetPath, $visiblePaths)) {
                continue;
            }

            $effectiveKey = $condKey !== '' ? $condKey : $definition->key;
            if ($definition->scope !== null) {
                $scopeBase = rtrim(str_replace('.*', '', $definition->scope), '.');
                $rows = $scopeBase !== '' ? PathResolver::get($input, $scopeBase) : null;
                if (is_array($rows)) {
                    foreach ($rows as $index => $row) {
                        if (! is_int($index) || ! is_array($row)) {
                            continue;
                        }
                        $rowScope = "{$scopeBase}.{$index}";
                        $flagKey = "{$effectiveKey}@{$rowScope}";
                        if (isset($seenFlagKeys[$flagKey])) {
                            continue;
                        }
                        $seenFlagKeys[$flagKey] = true;
                        /** @var array<string, mixed> $rowData */
                        $rowData = $row;
                        $pendingEvaluations[] = [
                            'flagKey' => $flagKey,
                            'definition' => $definition,
                            'scope' => $rowScope,
                            'scopeRow' => $rowData,
                        ];
                    }
                }

                continue;
            }

            if (isset($seenFlagKeys[$effectiveKey])) {
                continue;
            }
            $seenFlagKeys[$effectiveKey] = true;
            $pendingEvaluations[] = [
                'flagKey' => $effectiveKey,
                'definition' => $definition,
                'scope' => null,
                'scopeRow' => null,
            ];
        }

        if ($pendingEvaluations !== []) {
            $evaluator = $container->bound(ServerConditionEvaluator::class)
                ? $container->make(ServerConditionEvaluator::class)
                : new ServerConditionEvaluator(container: $container);
            $flags = [];
            $guestKey = $viewer === null ? $payload?->ownerKey : null;
            $variables = ['context' => $contextVars, 'user' => $frozenUser];

            foreach ($pendingEvaluations as $item) {
                $definition = $item['definition'];
                $scope = $item['scope'];
                $rowData = $item['scopeRow'];
                $declaredValues = [];
                $scopeRow = [];

                foreach ($definition->dependsOn as $dep) {
                    if (str_starts_with($dep, '$context.')) {
                        $declaredValues[$dep] = PathResolver::get($contextVars, substr($dep, 9));
                    } elseif (str_starts_with($dep, '$user.')) {
                        $declaredValues[$dep] = PathResolver::get($frozenUser, substr($dep, 6));
                    } elseif (str_starts_with($dep, '$.') && $scope !== null) {
                        $relPath = substr($dep, 2);
                        $raw = $rowData !== null
                            ? PathResolver::get($rowData, $relPath)
                            : PathResolver::get($input, "{$scope}.{$relPath}");
                        $normalized = Values::normalize($raw);
                        $declaredValues[$dep] = $normalized;
                        $scopeRow[$relPath] = $normalized;
                    } else {
                        $declaredValues[$dep] = Values::normalize(PathResolver::get($input, $dep));
                    }
                }

                $flags[$item['flagKey']] = $evaluator->evaluate(
                    formKey: $this->id(),
                    definition: $definition,
                    declaredValues: $declaredValues,
                    scope: $scope,
                    scopeRow: $scopeRow !== [] ? $scopeRow : null,
                    user: $viewer,
                    tenantId: $payload?->tenantId,
                    subject: $this->record,
                    variables: $variables,
                    guestKey: $guestKey,
                    bypassCache: $bypassServerConditionCache,
                );
            }
            $authContext['engine_server_flags'] = $flags;
            $meta['serverConditions'] = $flags;
        }

        return $meta;
    }

    /**
     * @param  array<string, true>  $visiblePaths
     */
    private function isServerConditionTargetVisible(string $targetPath, array $visiblePaths): bool
    {
        if (isset($visiblePaths[$targetPath])) {
            return true;
        }

        $normalized = preg_replace('/\.\d+(?=\.)/', '', $targetPath) ?? $targetPath;
        if (isset($visiblePaths[$normalized])) {
            return true;
        }

        $withoutWildcards = str_replace('.*.', '.', $targetPath);

        return isset($visiblePaths[$withoutWildcards]);
    }

    /**
     * @return list<ServerConditionDefinition>
     */
    private function extractNodeServerConditions(object $node): array
    {
        if (! method_exists($node, 'getServerConditions')) {
            return [];
        }

        $nodeDefs = $node->getServerConditions();
        if (! is_array($nodeDefs)) {
            return [];
        }

        $definitions = [];
        foreach ($nodeDefs as $def) {
            if ($def instanceof ServerConditionDefinition) {
                $definitions[] = $def;
            }
        }

        return $definitions;
    }

    /**
     * Collect evaluated Calculated field values from validated data for `meta.calculated`,
     * excluding unauthorized (`canSee(false)`) and sensitive/redacted/encrypted fields.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $authContext
     * @return array<string, mixed>
     */
    private function extractCalculatedMeta(
        array $nodes,
        array $data,
        array $authContext = [],
        ?string $prefix = null,
        bool $ancestorCanSee = true,
    ): array {
        $calculated = [];

        foreach ($nodes as $node) {
            $canSee = $ancestorCanSee && CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext);
            if (! $canSee) {
                continue;
            }

            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $rows = PathResolver::get($data, $containerPath);
                if (is_array($rows)) {
                    $typeKey = $node->getTypeKey();
                    $dataKey = $node->getDataKey();
                    $allowedBlocks = [];
                    foreach ($node->getBlocks() as $block) {
                        if ($block->canBeSeen($authContext)) {
                            $allowedBlocks[$block->getType()] = $block;
                        }
                    }

                    foreach ($rows as $index => $row) {
                        if (! is_array($row) || ! is_int($index)) {
                            continue;
                        }
                        $blockType = $row[$typeKey] ?? null;
                        if (! is_string($blockType) || ! isset($allowedBlocks[$blockType])) {
                            continue;
                        }
                        foreach ($this->extractCalculatedMeta($allowedBlocks[$blockType]->getSchema(), $data, $authContext, "{$containerPath}.{$index}.{$dataKey}", true) as $k => $v) {
                            $calculated[$k] = $v;
                        }
                    }
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $repeaterPath = $this->joinPath($prefix, $node->getName());
                $rows = PathResolver::get($data, $repeaterPath);
                if (is_array($rows)) {
                    $children = [...$node->getChildren(), ...$node->getPivotSchema()];
                    foreach ($rows as $index => $row) {
                        if (is_array($row) && is_int($index)) {
                            foreach ($this->extractCalculatedMeta($children, $data, $authContext, "{$repeaterPath}.{$index}", true) as $k => $v) {
                                $calculated[$k] = $v;
                            }
                        }
                    }
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;
                foreach ($this->extractCalculatedMeta($node->getChildren(), $data, $authContext, $nextPrefix, true) as $k => $v) {
                    $calculated[$k] = $v;
                }

                continue;
            }

            if ($node instanceof Calculated) {
                if ($node->isRedacted() || $node->isSensitive() || $node->isEncrypted()) {
                    continue;
                }

                $fieldPath = $this->joinPath($prefix, $node->getName());
                if (PathResolver::exists($data, $fieldPath)) {
                    $calculated[$fieldPath] = PathResolver::get($data, $fieldPath);
                }
            }
        }

        return $calculated;
    }

    /**
     * Extract uploaded file descriptors from promoted submission data for E03 DestinationPayloadSnapshot.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $data
     * @param  list<string>  $excludedFields
     * @param  list<string>  $sensitivePaths
     * @return list<array{field: string, index: int, disk: string, path: string, name: string, mime: string, size: int}>
     */
    private function extractDestinationFileDescriptors(
        Container $container,
        array $nodes,
        array $data,
        array $excludedFields,
        ?string $prefix = null,
        ?string $trackingPrefix = null,
        array $sensitivePaths = [],
    ): array {
        /** @var list<array{field: string, index: int, disk: string, path: string, name: string, mime: string, size: int}> $descriptors */
        $descriptors = [];
        $defaultDisk = $this->readConfigString($container, 'filesystems.default', 'local');

        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $containerTracking = $this->joinPath($trackingPrefix, $node->getName());
                $rows = PathResolver::get($data, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                foreach ($rows as $index => $row) {
                    if (! is_array($row) || ! is_int($index)) {
                        continue;
                    }
                    $blockType = $row[$typeKey] ?? null;
                    if (! is_string($blockType)) {
                        continue;
                    }
                    $block = $node->getBlock($blockType);
                    if ($block === null) {
                        continue;
                    }
                    foreach ($this->extractDestinationFileDescriptors(
                        $container,
                        $block->getSchema(),
                        $data,
                        $excludedFields,
                        "{$containerPath}.{$index}.{$dataKey}",
                        "{$containerTracking}.*.{$dataKey}",
                        $sensitivePaths,
                    ) as $descriptor) {
                        $descriptors[] = $descriptor;
                    }
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $repeaterPath = $this->joinPath($prefix, $node->getName());
                $repeaterTracking = $this->joinPath($trackingPrefix, $node->getName());
                $rows = PathResolver::get($data, $repeaterPath);
                if (! is_array($rows)) {
                    continue;
                }

                $children = [...$node->getChildren(), ...$node->getPivotSchema()];
                foreach ($rows as $index => $row) {
                    if (! is_array($row) || ! is_int($index)) {
                        continue;
                    }
                    foreach ($this->extractDestinationFileDescriptors(
                        $container,
                        $children,
                        $data,
                        $excludedFields,
                        "{$repeaterPath}.{$index}",
                        "{$repeaterTracking}.*",
                        $sensitivePaths,
                    ) as $descriptor) {
                        $descriptors[] = $descriptor;
                    }
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;
                $nextTracking = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($trackingPrefix, $groupPrefix)
                    : $trackingPrefix;
                foreach ($this->extractDestinationFileDescriptors($container, $node->getChildren(), $data, $excludedFields, $nextPrefix, $nextTracking, $sensitivePaths) as $descriptor) {
                    $descriptors[] = $descriptor;
                }

                continue;
            }

            if (! $node instanceof FileUpload) {
                continue;
            }

            $fieldPath = $this->joinPath($prefix, $node->getName());
            $fieldTracking = $this->joinPath($trackingPrefix, $node->getName());
            if (
                $fieldPath === ''
                || $node->isSensitive()
                || $node->isExcludedFromDestinations()
                || DestinationDispatcher::pathMatchesExcluded($fieldPath, $excludedFields)
                || DestinationDispatcher::pathMatchesExcluded($fieldTracking, $excludedFields)
                || DestinationDispatcher::pathMatchesExcluded($fieldPath, $sensitivePaths)
                || DestinationDispatcher::pathMatchesExcluded($fieldTracking, $sensitivePaths)
            ) {
                continue;
            }

            $value = PathResolver::get($data, $fieldPath);
            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            $disk = $node->getDisk() ?? $defaultDisk;
            if ($disk === '') {
                $disk = 'local';
            }

            $entries = is_array($value) && ! array_key_exists('path', $value)
                ? array_values($value)
                : [$value];

            $fileIndex = 0;
            foreach ($entries as $entry) {
                $entryDisk = $disk;
                $entryPath = '';
                $entryName = '';
                $entryMime = '';
                $entrySize = null;

                if (is_string($entry)) {
                    $entryPath = trim($entry);
                } elseif (is_array($entry) && is_string($entry['path'] ?? null)) {
                    $entryPath = trim($entry['path']);
                    if (is_string($entry['disk'] ?? null) && trim($entry['disk']) !== '') {
                        $entryDisk = trim($entry['disk']);
                    }
                    if (is_string($entry['name'] ?? null) && trim($entry['name']) !== '') {
                        $entryName = trim($entry['name']);
                    }
                    if (is_string($entry['mime'] ?? null) && trim($entry['mime']) !== '') {
                        $entryMime = trim($entry['mime']);
                    }
                    if (is_int($entry['size'] ?? null) && $entry['size'] >= 0) {
                        $entrySize = $entry['size'];
                    }
                } else {
                    continue;
                }

                if ($entryPath === '' || str_contains($entryPath, '..') || str_contains($entryPath, "\0")) {
                    continue;
                }

                if ($entryName === '') {
                    $entryName = basename($entryPath);
                }

                if ($entryMime === '' || $entrySize === null) {
                    try {
                        $storage = Storage::disk($entryDisk);
                        if ($storage->exists($entryPath)) {
                            if ($entryMime === '') {
                                $detectedMime = $storage->mimeType($entryPath);
                                if (is_string($detectedMime) && trim($detectedMime) !== '') {
                                    $entryMime = trim($detectedMime);
                                }
                            }
                            if ($entrySize === null) {
                                $entrySize = max(0, $storage->size($entryPath));
                            }
                        }
                    } catch (\Throwable) {
                        // Metadata lookup failures must never block outbound dispatch.
                    }
                }

                $descriptors[] = [
                    'field' => $fieldPath,
                    'index' => $fileIndex,
                    'disk' => $entryDisk,
                    'path' => $entryPath,
                    'name' => $entryName,
                    'mime' => $entryMime !== '' ? $entryMime : 'application/octet-stream',
                    'size' => $entrySize ?? 0,
                ];
                $fileIndex++;
            }
        }

        return $descriptors;
    }

    private function resolveEngineVersion(Container $container): int
    {
        if (! $container->bound('config')) {
            return Engine::VERSION;
        }

        $raw = $container->make('config')->get('form-builder.logic.engine_version', Engine::VERSION);

        return is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : Engine::VERSION);
    }

    private function readConfigString(Container $container, string $key, string $default): string
    {
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @param  array<string, mixed>  $meta
     */
    private function buildDestinationPayload(
        ContextTokenPayload $payload,
        array $data,
        array $changes,
        ?string $actionName,
        array $meta = [],
    ): DestinationPayload {
        $rawKey = $this->record?->getKey();
        $subjectId = is_int($rawKey) || is_string($rawKey) ? $rawKey : $payload->subjectId;

        return new DestinationPayload(
            formId: $this->id(),
            formClass: static::class,
            formVersion: $payload->version,
            data: $data,
            changes: $changes,
            idempotencyKey: $payload->idempotencyKey,
            ownerKey: $payload->ownerKey,
            tenantId: $payload->tenantId,
            subjectType: $this->record !== null ? $this->record::class : $payload->subjectType,
            subjectId: $subjectId,
            actionName: $actionName,
            excludedFields: $this->getExcludedFromDestinationPaths(),
            meta: $meta,
        );
    }

    private function resolveDestinationManager(Container $container): DestinationManager
    {
        if ($container->bound(FormBuilderRegistry::class)) {
            return $container->make(FormBuilderRegistry::class)->destinationManager();
        }

        return $container->make(DestinationManager::class);
    }

    private function parseDeferredSchedule(mixed $value, string $timezone): ?CarbonImmutable
    {
        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone('UTC');
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, $timezone)->setTimezone('UTC');
        } catch (\Throwable) {
            return null;
        }
    }

    private function logDestinationWarning(
        Container $container,
        string $driverName,
        ContextTokenPayload $payload,
        DestinationResult $result,
        ?string $deferredSubmissionId = null,
        ?string $deferredIdempotencyHash = null,
    ): void {
        try {
            if ($container->bound('log')) {
                $context = [
                    'form_id' => $this->id(),
                    'driver' => $driverName,
                    'reason_code' => 'destination_failed',
                    'status_code' => $result->statusCode,
                    'message' => $result->message,
                    'tenant_id_hash' => $this->hashTenantId($payload->tenantId),
                    'idempotency_key_hash' => hash('sha256', $payload->idempotencyKey),
                ];

                if ($deferredSubmissionId !== null && $deferredSubmissionId !== '') {
                    $context['submission_id'] = $deferredSubmissionId;
                }

                if ($deferredIdempotencyHash !== null && $deferredIdempotencyHash !== '') {
                    $context['deferred_idempotency_hash'] = $deferredIdempotencyHash;
                }

                foreach (['error_code', 'attempts', 'payload_bytes', 'max_payload_bytes', 'exception', 'mailer'] as $metaKey) {
                    if (array_key_exists($metaKey, $result->meta)) {
                        $context[$metaKey] = $result->meta[$metaKey];
                    }
                }

                Log::warning('Outbound form destination delivery failed.', $context);
            }
        } catch (\Throwable) {
            // Logging failure must never override the committed submission outcome.
        }
    }

    /**
     * @param  array<string, mixed>  $persistable
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $authContext
     * @param  list<NodeContract>|null  $nodes
     */
    private function persistRecord(
        Container $container,
        array $persistable,
        array $validated,
        array $authContext = [],
        ?array $nodes = null,
    ): void {
        if ($this->record === null) {
            return;
        }

        $persister = $container->make(EloquentPersister::class);

        $this->record = $persister->persist(
            record: $this->record,
            data: $persistable,
            schema: $nodes ?? $this->resolvedSchema(),
            state: $validated,
            context: $authContext,
        );
    }

    /**
     * Preflight upload scan readiness outside the database transaction using a single aggregate deadline.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $persistable
     */
    private function preflightUploadScans(
        Container $container,
        ?FileScanningConfig $scanConfig,
        ContextTokenPayload $payload,
        array $nodes,
        array $persistable,
    ): void {
        if ($payload->allowedUploads === [] || ! $this->containsTempUploadToken($persistable)) {
            return;
        }

        $tempUploads = $container->bound(TempUploadStore::class)
            ? $container->make(TempUploadStore::class)
            : new TempUploadStore($container);
        $ledger = $tempUploads->getLedger();
        $ledgerAvailable = $ledger !== null && $ledger->isAvailable();

        /** @var list<array{upload: TempUpload, fieldPath: string, config?: ?FileScanningConfig, overrides?: ?array<string, mixed>}> $items */
        $items = [];
        /** @var array{fieldPath: string, uploadId: string}|null $requiredCoordinatorTarget */
        $requiredCoordinatorTarget = null;

        $this->collectPendingUploadScans(
            nodes: $nodes,
            data: $persistable,
            payload: $payload,
            tempUploads: $tempUploads,
            ledgerAvailable: $ledgerAvailable,
            scanConfig: $scanConfig,
            dataPrefix: null,
            trackingPrefix: null,
            items: $items,
            requiredCoordinatorTarget: $requiredCoordinatorTarget,
        );

        if ($items === []) {
            return;
        }

        $scanCoordinator = $tempUploads->getScanCoordinator();
        if ($scanCoordinator === null) {
            if ($requiredCoordinatorTarget !== null) {
                throw UploadScanBlockedException::failed(
                    $requiredCoordinatorTarget['fieldPath'],
                    $requiredCoordinatorTarget['uploadId'],
                    'scanner_coordinator_unavailable',
                );
            }

            return;
        }

        $scanCoordinator->preflightPromotable($items);
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $data
     * @param  list<array{upload: TempUpload, fieldPath: string, config?: ?FileScanningConfig, overrides?: ?array<string, mixed>}>  $items
     * @param  array{fieldPath: string, uploadId: string}|null  $requiredCoordinatorTarget
     */
    private function collectPendingUploadScans(
        array $nodes,
        array $data,
        ContextTokenPayload $payload,
        TempUploadStore $tempUploads,
        bool $ledgerAvailable,
        ?FileScanningConfig $scanConfig,
        ?string $dataPrefix,
        ?string $trackingPrefix,
        array &$items,
        ?array &$requiredCoordinatorTarget,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($dataPrefix, $node->getName());
                $containerTracking = $this->joinPath($trackingPrefix, $node->getName());
                $entries = PathResolver::get($data, $containerPath);
                if (! is_array($entries)) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                foreach ($entries as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }

                    $blockType = $entry[$typeKey] ?? null;
                    if (! is_string($blockType)) {
                        continue;
                    }

                    $block = $node->getBlock($blockType);
                    if ($block === null) {
                        continue;
                    }

                    $itemData = $entry[$dataKey] ?? null;
                    if (! is_array($itemData)) {
                        continue;
                    }

                    /** @var array<string, mixed> $itemData */
                    $this->collectPendingUploadScans(
                        nodes: $block->getSchema(),
                        data: $itemData,
                        payload: $payload,
                        tempUploads: $tempUploads,
                        ledgerAvailable: $ledgerAvailable,
                        scanConfig: $scanConfig,
                        dataPrefix: null,
                        trackingPrefix: "{$containerTracking}.{$blockType}.{$dataKey}",
                        items: $items,
                        requiredCoordinatorTarget: $requiredCoordinatorTarget,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $this->joinPath($dataPrefix, $node->getName());
                $containerTracking = $this->joinPath($trackingPrefix, $node->getName());
                $rows = PathResolver::get($data, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                foreach ($rows as $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $row */
                    $this->collectPendingUploadScans(
                        nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                        data: $row,
                        payload: $payload,
                        tempUploads: $tempUploads,
                        ledgerAvailable: $ledgerAvailable,
                        scanConfig: $scanConfig,
                        dataPrefix: null,
                        trackingPrefix: $containerTracking,
                        items: $items,
                        requiredCoordinatorTarget: $requiredCoordinatorTarget,
                    );
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextDataPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($dataPrefix, $groupPrefix)
                    : $dataPrefix;
                $nextTrackingPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($trackingPrefix, $groupPrefix)
                    : $trackingPrefix;

                $this->collectPendingUploadScans(
                    nodes: $node->getChildren(),
                    data: $data,
                    payload: $payload,
                    tempUploads: $tempUploads,
                    ledgerAvailable: $ledgerAvailable,
                    scanConfig: $scanConfig,
                    dataPrefix: $nextDataPrefix,
                    trackingPrefix: $nextTrackingPrefix,
                    items: $items,
                    requiredCoordinatorTarget: $requiredCoordinatorTarget,
                );

                continue;
            }

            if (! $node instanceof FileUpload) {
                continue;
            }

            $dataPath = $this->joinPath($dataPrefix, $node->getName());
            $trackingPath = $this->joinPath($trackingPrefix, $node->getName());

            if (! in_array($trackingPath, $payload->allowedUploads, true) || ! PathResolver::exists($data, $dataPath)) {
                continue;
            }

            $tokens = $this->extractTempTokensFromValue(PathResolver::get($data, $dataPath), $node);
            if ($tokens === []) {
                continue;
            }

            $scanOverrides = $node->getScanOverrides();
            $scanFlags = $tempUploads->resolveEffectiveScanFlags($scanConfig, $scanOverrides);

            if (! $ledgerAvailable) {
                if ($scanFlags['enabled'] && $scanFlags['require_clean']) {
                    throw UploadScanBlockedException::failed($trackingPath, null, 'ledger_unavailable');
                }

                continue;
            }

            foreach ($tokens as $token) {
                $record = $tempUploads->findRecord($token, $payload->ownerKey, $this->id(), $trackingPath, $payload->tenantId);
                if ($record === null) {
                    if ($scanFlags['enabled']) {
                        throw new InvalidUploadTokenException('The requested upload could not be found.');
                    }

                    continue;
                }

                $isPendingUploaded = $record->status === TempUploadStatus::Uploaded && $record->scan_status === 'pending';
                if (
                    ! $scanFlags['enabled']
                    && in_array($record->status, [TempUploadStatus::Uploaded, TempUploadStatus::Clean], true)
                    && ! $isPendingUploaded
                ) {
                    continue;
                }

                $effectiveOverrides = (! $scanFlags['enabled'] && $isPendingUploaded)
                    ? [...$scanOverrides, 'enabled' => true]
                    : $scanOverrides;

                if ($scanFlags['enabled'] && $scanFlags['require_clean'] && $requiredCoordinatorTarget === null) {
                    $requiredCoordinatorTarget = [
                        'fieldPath' => $trackingPath,
                        'uploadId' => $record->id,
                    ];
                }

                $items[] = [
                    'upload' => $record,
                    'fieldPath' => $trackingPath,
                    'config' => $scanConfig,
                    'overrides' => $effectiveOverrides,
                ];
            }
        }
    }

    /**
     * @param  array<string, mixed>  $persistable
     * @param  list<NodeContract>|null  $nodes
     * @param  list<array{absolutePath: string, trackingPath: string, field: FileUpload, value: mixed}>  $deferredUploads
     */
    private function promoteUploads(
        Container $container,
        array &$persistable,
        ContextTokenPayload $payload,
        FormTransactionManager $transactions,
        ?array $nodes = null,
        bool $deferModelBound = false,
        array &$deferredUploads = [],
        ?FileScanningConfig $scanConfig = null,
    ): void {
        if ($payload->allowedUploads === []) {
            return;
        }

        if (! $this->containsTempUploadToken($persistable)) {
            return;
        }

        $coordinator = $container->make(MediaPromotionCoordinator::class);

        $this->promoteNodeUploads(
            nodes: $nodes ?? $this->resolvedSchema(),
            data: $persistable,
            payload: $payload,
            coordinator: $coordinator,
            transactions: $transactions,
            dataPrefix: null,
            trackingPrefix: null,
            absolutePrefix: null,
            deferModelBound: $deferModelBound,
            deferredUploads: $deferredUploads,
            scanConfig: $scanConfig,
        );
    }

    /**
     * @param  array<string, mixed>  $persistable
     * @param  list<array{absolutePath: string, trackingPath: string, field: FileUpload, value: mixed}>  $deferredUploads
     * @return list<array{absolutePath: string, field: FileUpload, promoted: mixed}>
     */
    private function promoteDeferredUploads(
        Container $container,
        array &$persistable,
        ContextTokenPayload $payload,
        FormTransactionManager $transactions,
        array $deferredUploads,
        ?FileScanningConfig $scanConfig = null,
    ): array {
        if ($this->record === null || ! $this->record->exists) {
            throw new FormBuilderException(
                'The target model must be persisted before promoting model-bound media uploads.',
                'media_model_invalid',
                422,
            );
        }

        $coordinator = $container->make(MediaPromotionCoordinator::class);
        $promotedEntries = [];

        foreach ($deferredUploads as $entry) {
            $promoted = $this->promoteUploadValue(
                value: $entry['value'],
                field: $entry['field'],
                trackingPath: $entry['trackingPath'],
                payload: $payload,
                coordinator: $coordinator,
                transactions: $transactions,
                scanConfig: $scanConfig,
            );
            PathResolver::set($persistable, $entry['absolutePath'], $promoted);
            $promotedEntries[] = [
                'absolutePath' => $entry['absolutePath'],
                'field' => $entry['field'],
                'promoted' => $promoted,
            ];
        }

        return $promotedEntries;
    }

    /**
     * @param  list<array{absolutePath: string, field: FileUpload, promoted: mixed}>  $promotedEntries
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $authContext
     * @param  list<NodeContract>  $nodes
     */
    private function persistDeferredUploadChanges(
        Container $container,
        array $promotedEntries,
        array $validated,
        array $authContext,
        array $nodes,
    ): void {
        if ($this->record === null || ! $this->record->exists || $promotedEntries === []) {
            return;
        }

        $topLevelData = [];
        /** @var list<NodeContract> $topLevelFields */
        $topLevelFields = [];
        /** @var array<string, mixed> $nestedAttributes */
        $nestedAttributes = [];

        foreach ($promotedEntries as $entry) {
            $field = $entry['field'];
            if (! $field->shouldSave($validated)) {
                continue;
            }

            $absolutePath = $entry['absolutePath'];
            if (! str_contains($absolutePath, '.')) {
                if (! $this->isPersistableRootField($nodes, $absolutePath, $authContext)) {
                    continue;
                }

                $topLevelData[$absolutePath] = $entry['promoted'];
                $topLevelFields[] = $field;

                continue;
            }

            $segments = explode('.', $absolutePath, 2);
            $rootKey = $segments[0];
            $relativePath = $segments[1];
            $containerType = $this->resolvePersistableRootContainerType($nodes, $rootKey, $authContext);
            if ($rootKey === '' || $relativePath === '' || $containerType === null) {
                continue;
            }

            if (! array_key_exists($rootKey, $nestedAttributes)) {
                $existing = $this->record->getAttribute($rootKey);
                if ($existing === null && $containerType === 'group') {
                    $existing = [];
                }

                if (! is_array($existing)) {
                    continue;
                }

                $nestedAttributes[$rootKey] = $existing;
            }

            /** @var array<string, mixed> $rootArray */
            $rootArray = $nestedAttributes[$rootKey];
            PathResolver::set($rootArray, $relativePath, $entry['promoted']);
            $nestedAttributes[$rootKey] = $rootArray;
        }

        if ($topLevelFields !== []) {
            $this->record = $container->make(EloquentPersister::class)->persist(
                record: $this->record,
                data: $topLevelData,
                schema: $topLevelFields,
                state: $validated,
                context: $authContext,
            );
        }

        if ($nestedAttributes !== []) {
            $this->record->fill($nestedAttributes);
            if ($this->record->isDirty()) {
                $this->record->save();
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     */
    private function isPersistableRootField(array $nodes, string $fieldName, array $authContext): bool
    {
        foreach ($nodes as $node) {
            if (
                (method_exists($node, 'canBeSeen') && $node->canBeSeen($authContext) === false)
                || (method_exists($node, 'canBeEdited') && $node->canBeEdited($authContext) === false)
            ) {
                continue;
            }

            if ($node instanceof Repeater || $node instanceof BlockBuilder) {
                continue;
            }

            if ($node instanceof Group) {
                if ($node->getRelationship() !== null || ($node->getPrefix() !== null && $node->getPrefix() !== '')) {
                    continue;
                }

                if ($this->isPersistableRootField($node->getChildren(), $fieldName, $authContext)) {
                    return true;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                if ($this->isPersistableRootField($node->getChildren(), $fieldName, $authContext)) {
                    return true;
                }

                continue;
            }

            if ($node instanceof FileUpload && $node->getName() === $fieldName) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return 'group'|'collection'|null
     */
    private function resolvePersistableRootContainerType(array $nodes, string $rootKey, array $authContext): ?string
    {
        foreach ($nodes as $node) {
            if (
                (method_exists($node, 'canBeSeen') && $node->canBeSeen($authContext) === false)
                || (method_exists($node, 'canBeEdited') && $node->canBeEdited($authContext) === false)
            ) {
                continue;
            }

            if ($node instanceof Repeater) {
                if ($node->getRelationship() === null && $node->getName() === $rootKey) {
                    return 'collection';
                }

                continue;
            }

            if ($node instanceof BlockBuilder) {
                if ($node->getName() === $rootKey) {
                    return 'collection';
                }

                continue;
            }

            if ($node instanceof Group) {
                if ($node->getRelationship() !== null) {
                    continue;
                }

                $prefix = $node->getPrefix();
                if ($prefix !== null && $prefix !== '') {
                    if ($prefix === $rootKey) {
                        return 'group';
                    }

                    continue;
                }

                $nestedType = $this->resolvePersistableRootContainerType($node->getChildren(), $rootKey, $authContext);
                if ($nestedType !== null) {
                    return $nestedType;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $nestedType = $this->resolvePersistableRootContainerType($node->getChildren(), $rootKey, $authContext);
                if ($nestedType !== null) {
                    return $nestedType;
                }
            }
        }

        return null;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $data
     * @param  list<array{absolutePath: string, trackingPath: string, field: FileUpload, value: mixed}>  $deferredUploads
     */
    private function promoteNodeUploads(
        array $nodes,
        array &$data,
        ContextTokenPayload $payload,
        MediaPromotionCoordinator $coordinator,
        FormTransactionManager $transactions,
        ?string $dataPrefix,
        ?string $trackingPrefix,
        ?string $absolutePrefix,
        bool $deferModelBound,
        array &$deferredUploads,
        ?FileScanningConfig $scanConfig = null,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($dataPrefix, $node->getName());
                $containerTracking = $this->joinPath($trackingPrefix, $node->getName());
                $containerAbsolute = $this->joinPath($absolutePrefix, $node->getName());
                $items = PathResolver::get($data, $containerPath);
                if (! is_array($items)) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                foreach ($items as $index => $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $blockType = $item[$typeKey] ?? null;
                    if (! is_string($blockType)) {
                        continue;
                    }

                    $block = $node->getBlock($blockType);
                    if ($block === null) {
                        continue;
                    }

                    $itemData = $item[$dataKey] ?? null;
                    if (! is_array($itemData)) {
                        continue;
                    }

                    $blockTrackingPrefix = "{$containerTracking}.{$blockType}.{$dataKey}";
                    $blockAbsolutePrefix = "{$containerAbsolute}.{$index}.{$dataKey}";
                    /** @var array<string, mixed> $itemData */
                    $this->promoteNodeUploads(
                        nodes: $block->getSchema(),
                        data: $itemData,
                        payload: $payload,
                        coordinator: $coordinator,
                        transactions: $transactions,
                        dataPrefix: null,
                        trackingPrefix: $blockTrackingPrefix,
                        absolutePrefix: $blockAbsolutePrefix,
                        deferModelBound: $deferModelBound,
                        deferredUploads: $deferredUploads,
                        scanConfig: $scanConfig,
                    );
                    $item[$dataKey] = $itemData;
                    $items[$index] = $item;
                }

                PathResolver::set($data, $containerPath, $items);

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $this->joinPath($dataPrefix, $node->getName());
                $containerTracking = $this->joinPath($trackingPrefix, $node->getName());
                $containerAbsolute = $this->joinPath($absolutePrefix, $node->getName());
                $rows = PathResolver::get($data, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                foreach ($rows as $index => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    $rowAbsolutePrefix = "{$containerAbsolute}.{$index}";
                    /** @var array<string, mixed> $row */
                    $this->promoteNodeUploads(
                        nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                        data: $row,
                        payload: $payload,
                        coordinator: $coordinator,
                        transactions: $transactions,
                        dataPrefix: null,
                        trackingPrefix: $containerTracking,
                        absolutePrefix: $rowAbsolutePrefix,
                        deferModelBound: $deferModelBound,
                        deferredUploads: $deferredUploads,
                        scanConfig: $scanConfig,
                    );
                    $rows[$index] = $row;
                }

                PathResolver::set($data, $containerPath, $rows);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextDataPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($dataPrefix, $groupPrefix)
                    : $dataPrefix;
                $nextTrackingPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($trackingPrefix, $groupPrefix)
                    : $trackingPrefix;
                $nextAbsolutePrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($absolutePrefix, $groupPrefix)
                    : $absolutePrefix;

                $this->promoteNodeUploads(
                    nodes: $node->getChildren(),
                    data: $data,
                    payload: $payload,
                    coordinator: $coordinator,
                    transactions: $transactions,
                    dataPrefix: $nextDataPrefix,
                    trackingPrefix: $nextTrackingPrefix,
                    absolutePrefix: $nextAbsolutePrefix,
                    deferModelBound: $deferModelBound,
                    deferredUploads: $deferredUploads,
                    scanConfig: $scanConfig,
                );

                continue;
            }

            if (! $node instanceof FileUpload) {
                continue;
            }

            $dataPath = $this->joinPath($dataPrefix, $node->getName());
            $trackingPath = $this->joinPath($trackingPrefix, $node->getName());
            $absolutePath = $this->joinPath($absolutePrefix, $node->getName());

            if (! in_array($trackingPath, $payload->allowedUploads, true)) {
                continue;
            }

            if (! PathResolver::exists($data, $dataPath)) {
                continue;
            }

            $value = PathResolver::get($data, $dataPath);
            if (! $this->valueHasTempToken($value, $node)) {
                continue;
            }

            if ($deferModelBound && $this->isModelBoundAdapter($coordinator, $node)) {
                $deferredUploads[] = [
                    'absolutePath' => $absolutePath,
                    'trackingPath' => $trackingPath,
                    'field' => $node,
                    'value' => $value,
                ];

                if ($node->isMultiple() && is_array($value)) {
                    $filtered = array_values(array_filter(
                        $value,
                        fn (mixed $entry): bool => $this->extractTempToken($entry) === null,
                    ));
                    PathResolver::set($data, $dataPath, $filtered);
                } else {
                    PathResolver::forget($data, $dataPath);
                }

                continue;
            }

            $promoted = $this->promoteUploadValue($value, $node, $trackingPath, $payload, $coordinator, $transactions, $scanConfig);
            PathResolver::set($data, $dataPath, $promoted);
        }
    }

    private function promoteUploadValue(
        mixed $value,
        FileUpload $field,
        string $trackingPath,
        ContextTokenPayload $payload,
        MediaPromotionCoordinator $coordinator,
        FormTransactionManager $transactions,
        ?FileScanningConfig $scanConfig = null,
    ): mixed {
        $scanOverrides = $field->getScanOverrides();
        $token = $this->extractTempToken($value);
        if ($token !== null) {
            return $coordinator->promote(
                token: $token,
                ownerKey: $payload->ownerKey,
                formId: $this->id(),
                fieldPath: $trackingPath,
                disk: $field->getDisk(),
                directory: $field->getDirectory(),
                transactions: $transactions,
                tenantId: $payload->tenantId,
                model: $this->record,
                adapter: $field->getMediaAdapter(),
                collection: $field->getMediaCollection(),
                scanConfig: $scanConfig,
                scanOverrides: $scanOverrides,
            )->storagePath();
        }

        if ($field->isMultiple() && is_array($value)) {
            /** @var list<string> $tokens */
            $tokens = [];
            /** @var list<int|null> $tokenPositions */
            $tokenPositions = [];
            $promotedList = [];

            foreach ($value as $entry) {
                $entryToken = $this->extractTempToken($entry);
                if ($entryToken !== null) {
                    $tokenPositions[] = count($promotedList);
                    $tokens[] = $entryToken;
                    $promotedList[] = null;
                } else {
                    $tokenPositions[] = null;
                    $promotedList[] = $entry;
                }
            }

            if ($tokens !== []) {
                $references = $coordinator->promoteMany(
                    tokens: $tokens,
                    ownerKey: $payload->ownerKey,
                    formId: $this->id(),
                    fieldPath: $trackingPath,
                    disk: $field->getDisk(),
                    directory: $field->getDirectory(),
                    transactions: $transactions,
                    tenantId: $payload->tenantId,
                    model: $this->record,
                    adapter: $field->getMediaAdapter(),
                    collection: $field->getMediaCollection(),
                    scanConfig: $scanConfig,
                    scanOverrides: $scanOverrides,
                );

                $refIndex = 0;
                foreach ($tokenPositions as $pos) {
                    if ($pos !== null && isset($references[$refIndex])) {
                        $promotedList[$pos] = $references[$refIndex]->storagePath();
                        $refIndex++;
                    }
                }
            }

            return $promotedList;
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    private function extractTempTokensFromValue(mixed $value, FileUpload $field): array
    {
        $token = $this->extractTempToken($value);
        if ($token !== null) {
            return [$token];
        }

        if (! $field->isMultiple() || ! is_array($value)) {
            return [];
        }

        $tokens = [];
        foreach ($value as $entry) {
            $entryToken = $this->extractTempToken($entry);
            if ($entryToken !== null) {
                $tokens[] = $entryToken;
            }
        }

        return $tokens;
    }

    private function isModelBoundAdapter(MediaPromotionCoordinator $coordinator, FileUpload $field): bool
    {
        $adapter = $coordinator->resolveAdapter($field->getMediaAdapter());

        return $adapter instanceof SpatieMediaLibraryAdapter
            || (method_exists($adapter, 'requiresPersistedModel') && $adapter->requiresPersistedModel() === true);
    }

    private function valueHasTempToken(mixed $value, FileUpload $field): bool
    {
        if ($this->extractTempToken($value) !== null) {
            return true;
        }

        if ($field->isMultiple() && is_array($value)) {
            foreach ($value as $entry) {
                if ($this->extractTempToken($entry) !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Reject forged associative file reference objects containing `disk`/`path` keys
     * in raw request-submitted FileUpload/ImageUpload fields unless verbatim-identical
     * to the hydrated `$originalState` (e.g. from `$form->forRecord()`).
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<array-key, mixed>  $submitted
     * @param  array<array-key, mixed>  $original
     */
    private function assertNoForgedUploadRefs(
        array $nodes,
        array $submitted,
        array $original,
        bool $expectsPlainJson,
        ?string $prefix,
    ): void {
        /** @var array<string, list<string>> $errors */
        $errors = [];
        $this->collectForgedUploadRefErrors($nodes, $submitted, $original, $prefix, $errors);

        if ($errors !== []) {
            throw FormValidationException::fromFeedback(
                errors: $errors,
                errorBag: $this->errorBag(),
                asJsonResponse: $expectsPlainJson,
                formId: $this->id(),
            );
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<array-key, mixed>  $submitted
     * @param  array<array-key, mixed>  $original
     * @param  array<string, list<string>>  $errors
     */
    private function collectForgedUploadRefErrors(
        array $nodes,
        array $submitted,
        array $original,
        ?string $prefix,
        array &$errors,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $name = $node->getName();
                $fullPath = $this->joinPath($prefix, $name);
                if (! isset($submitted[$name]) || ! is_array($submitted[$name])) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                $originalRows = isset($original[$name]) && is_array($original[$name]) ? $original[$name] : [];

                foreach ($submitted[$name] as $idx => $subRow) {
                    if (! is_array($subRow)) {
                        continue;
                    }
                    $blockType = $subRow[$typeKey] ?? null;
                    if (! is_string($blockType)) {
                        continue;
                    }
                    $block = $node->getBlock($blockType);
                    $subBlockData = $subRow[$dataKey] ?? null;
                    if ($block === null || ! is_array($subBlockData)) {
                        continue;
                    }

                    $origRow = isset($originalRows[$idx]) && is_array($originalRows[$idx]) && ($originalRows[$idx][$typeKey] ?? null) === $blockType
                        ? $originalRows[$idx]
                        : [];
                    $origBlockData = isset($origRow[$dataKey]) && is_array($origRow[$dataKey]) ? $origRow[$dataKey] : [];

                    $this->collectForgedUploadRefErrors(
                        $block->getSchema(),
                        $subBlockData,
                        $origBlockData,
                        "{$fullPath}.{$idx}.{$dataKey}",
                        $errors,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $name = $node->getName();
                $fullPath = $this->joinPath($prefix, $name);
                if (! isset($submitted[$name]) || ! is_array($submitted[$name])) {
                    continue;
                }

                $originalRows = isset($original[$name]) && is_array($original[$name]) ? $original[$name] : [];
                $rowSchema = [...$node->getChildren(), ...$node->getPivotSchema()];

                foreach ($submitted[$name] as $idx => $subRow) {
                    if (! is_array($subRow)) {
                        continue;
                    }
                    $origRow = isset($originalRows[$idx]) && is_array($originalRows[$idx]) ? $originalRows[$idx] : [];
                    $this->collectForgedUploadRefErrors($rowSchema, $subRow, $origRow, "{$fullPath}.{$idx}", $errors);
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                if ($groupPrefix !== null && $groupPrefix !== '') {
                    if (! isset($submitted[$groupPrefix]) || ! is_array($submitted[$groupPrefix])) {
                        continue;
                    }
                    $origGroup = isset($original[$groupPrefix]) && is_array($original[$groupPrefix]) ? $original[$groupPrefix] : [];
                    $this->collectForgedUploadRefErrors(
                        $node->getChildren(),
                        $submitted[$groupPrefix],
                        $origGroup,
                        $this->joinPath($prefix, $groupPrefix),
                        $errors,
                    );

                    continue;
                }

                $this->collectForgedUploadRefErrors($node->getChildren(), $submitted, $original, $prefix, $errors);

                continue;
            }

            if (! $node instanceof FileUpload) {
                continue;
            }

            $name = $node->getName();
            if (! array_key_exists($name, $submitted)) {
                continue;
            }

            $fullPath = $this->joinPath($prefix, $name);
            $value = $submitted[$name];
            $existing = $original[$name] ?? null;

            if ($this->uploadRefMatchesVerbatim($value, $existing)) {
                continue;
            }

            if ($node->isMultiple() && is_array($value) && array_is_list($value)) {
                $existingEntries = is_array($existing) && array_is_list($existing) ? $existing : [];
                foreach ($value as $entry) {
                    if ($this->matchesAnyOriginalUpload($entry, $existingEntries)) {
                        continue;
                    }
                    if ($this->isForgedUploadRefObject($entry)) {
                        $errors[$fullPath] = ['Invalid file reference submitted.'];
                        break;
                    }
                }

                continue;
            }

            if ($this->isForgedUploadRefObject($value)) {
                $errors[$fullPath] = ['Invalid file reference submitted.'];
            }
        }
    }

    private function isForgedUploadRefObject(mixed $value): bool
    {
        if (! is_array($value) || array_is_list($value)) {
            return false;
        }

        foreach (array_keys($value) as $key) {
            if (in_array(strtolower((string) $key), ['disk', 'path', 'storedpath', 'stored_path'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<mixed>  $existingEntries
     */
    private function matchesAnyOriginalUpload(mixed $candidate, array $existingEntries): bool
    {
        foreach ($existingEntries as $existing) {
            if ($this->uploadRefMatchesVerbatim($candidate, $existing)) {
                return true;
            }
        }

        return false;
    }

    private function uploadRefMatchesVerbatim(mixed $candidate, mixed $existing): bool
    {
        if (! is_array($candidate) || ! is_array($existing)) {
            return $candidate === $existing;
        }

        if (count($candidate) !== count($existing)) {
            return false;
        }

        foreach ($candidate as $key => $value) {
            if (! array_key_exists($key, $existing)) {
                return false;
            }

            if (! $this->uploadRefMatchesVerbatim($value, $existing[$key])) {
                return false;
            }
        }

        return true;
    }

    private function extractTempToken(mixed $value): ?string
    {
        if (is_string($value) && str_starts_with($value, 'tmp_')) {
            return $value;
        }

        if (is_array($value) && ! array_is_list($value) && isset($value['token']) && is_string($value['token']) && str_starts_with($value['token'], 'tmp_')) {
            if ($this->isForgedUploadRefObject($value)) {
                return null;
            }

            return $value['token'];
        }

        return null;
    }

    /**
     * @param  array<int|string, mixed>  $data
     */
    private function containsTempUploadToken(array $data): bool
    {
        foreach ($data as $key => $value) {
            if ($key === 'token' && is_string($value) && str_starts_with($value, 'tmp_')) {
                return true;
            }

            if (is_string($value) && str_starts_with($value, 'tmp_')) {
                return true;
            }

            if (is_array($value) && $this->containsTempUploadToken($value)) {
                return true;
            }
        }

        return false;
    }

    private function purgeDraftsAndAutosaves(
        Container $container,
        FormConfig $config,
        string $ownerKey,
        int|string|null $subjectId,
        int|string|null $tenantId = null,
    ): void {
        if ($config->draftsEnabled() && $config->purgesDraftsOnSubmit() && $container->bound(DraftManager::class)) {
            $draftManager = $container->make(DraftManager::class);
            $draftKey = new DraftKey(
                formKey: $this->id(),
                ownerKey: $ownerKey,
                subjectId: $subjectId,
                tenantId: $tenantId,
            );
            $draftManager->driver($config->getDraftDriver())->delete($draftKey, $this->draftId);
        }

        if (
            $config->autosaveEnabled()
            && $config->purgesAutosaveOnSubmit()
            && ! in_array($config->getAutosaveDriver(), self::CLIENT_ONLY_AUTOSAVE_DRIVERS, true)
            && $container->bound(AutosaveManager::class)
        ) {
            $autosaveManager = $container->make(AutosaveManager::class);
            $autosaveKey = new AutosaveKey(
                formKey: $this->id(),
                ownerKey: $ownerKey,
                subjectId: $subjectId,
                tenantId: $tenantId,
            );
            $autosaveManager->driver($config->getAutosaveDriver())->delete($autosaveKey);
        }
    }

    /**
     * @param  array<string, mixed>  $persistable
     */
    private function dispatchSubmittedEvent(
        Container $container,
        ContextTokenPayload $payload,
        int|string|null $subjectId,
        ?string $actionName,
        array $persistable,
        ?string $source = null,
        ?int $durationMs = null,
        ?string $transport = null,
    ): void {
        if (! $container->bound('events')) {
            return;
        }

        $redacted = Redactor::redact($persistable, $this->getRedactedPaths());

        $event = new FormSubmitted(
            formId: $this->id(),
            formClass: static::class,
            ownerKey: $payload->ownerKey,
            subjectId: $subjectId,
            idempotencyKey: $payload->idempotencyKey,
            actionName: $actionName,
            redactedData: $redacted,
            tenantId: $payload->tenantId,
            source: $source,
            durationMs: $durationMs,
            transport: $transport,
        );

        $dispatcher = $container->make('events');
        $dispatcher->dispatch($event);
    }

    /**
     * @param  array<string, mixed>  $authContext
     * @param  array<string, mixed>  $validated
     * @param  array<string, list<string>>  $warnings
     * @param  array<string, string>  $positive
     * @param  array<string, string>  $info
     * @return array{response: mixed, replay: array<string, mixed>}
     */
    private function buildPostSubmitOutcome(
        Request $request,
        FormConfig $config,
        ContextTokenPayload $payload,
        SchemaSerializer $serializer,
        array $authContext,
        array $validated,
        ?AbstractAction $matchedAction,
        mixed $result,
        array $warnings = [],
        array $positive = [],
        array $info = [],
    ): array {
        if ($result instanceof OptionItem) {
            $result = FormSubmissionResult::createdOption($result);
        }

        $postSubmit = $result instanceof FormSubmissionResult
            ? $result->postSubmit
            : ($result instanceof RedirectResponse
                ? PostSubmitBehavior::Redirect
                : ($matchedAction?->getPostSubmit() ?? PostSubmitBehavior::Redirect));

        if ($postSubmit === PostSubmitBehavior::ShowQuizResult && $this->lastQuizResult !== null && ! $result instanceof FormSubmissionResult) {
            $result = FormSubmissionResult::showQuizResult($this->lastQuizResult->toArray());
        }

        if ($postSubmit === PostSubmitBehavior::Redirect) {
            $response = $result instanceof FormSubmissionResult ? $result->response : $result;

            return [
                'response' => $response,
                'replay' => $this->buildReplayPayload($response, null),
            ];
        }

        if ($this->record !== null && $this->record->exists) {
            $fresh = $this->record->fresh();
            if ($fresh instanceof Model) {
                $this->record = $fresh;
                $authContext['record'] = $fresh;
            }
        }

        $freshInitialValues = $result instanceof FormSubmissionResult ? $result->initialValues : null;
        if ($freshInitialValues === null) {
            if ($postSubmit === PostSubmitBehavior::ResetAndStay || $postSubmit === PostSubmitBehavior::ShowReceipt) {
                $freshInitialValues = $serializer->extractDefaults($this, $authContext);
                if ($postSubmit === PostSubmitBehavior::ResetAndStay) {
                    foreach ($matchedAction?->getPreserveFields() ?? [] as $fieldPath) {
                        if (PathResolver::exists($validated, $fieldPath)) {
                            PathResolver::set($freshInitialValues, $fieldPath, PathResolver::get($validated, $fieldPath));
                        }
                    }
                }
            } else {
                $defaults = $serializer->extractDefaults($this, $authContext);
                $modelData = $this->record !== null
                    ? $serializer->hydrateRecordState($this, $this->record, $authContext)
                    : [];
                $freshInitialValues = $this->afterFill(
                    $serializer->mergeArraysRecursive($defaults, $this->beforeFill($modelData)),
                );
                $serializer->stripUnauthorizedValues($this, $freshInitialValues, $request);
            }
        }

        $effectiveForMask = $serializer->resolveEffectiveSchema($this, $request, $authContext);
        $rawMaskSubjectKey = $this->record?->getKey();
        $maskSubjectId = is_int($rawMaskSubjectKey) || is_string($rawMaskSubjectKey) ? $rawMaskSubjectKey : $payload->subjectId;
        $serializer->maskValuesForNodes(
            nodes: $effectiveForMask['nodes'],
            values: $freshInitialValues,
            formDefaults: $effectiveForMask['config']->getPrivacyDefaults(),
            formId: $this->id(),
            subjectType: $this->record !== null ? $this->record::class : $payload->subjectType,
            subjectId: $maskSubjectId,
            submissionId: $this->lastStoredSubmission?->id,
            tenantId: $payload->tenantId,
            ownerKey: $payload->ownerKey,
            expiresAt: Carbon::now()->getTimestamp() + ($this->contextTtlMinutes($this->resolveContainer()) * 60),
        );

        $rotatedToken = ($result instanceof FormSubmissionResult && $result->contextToken !== null)
            ? $result->contextToken
            : $this->rotateContextToken($payload, $config);

        $mergedWarnings = $warnings;
        $mergedPositive = $positive;
        $mergedInfo = $info;
        if ($result instanceof FormSubmissionResult) {
            foreach ($result->warnings as $path => $messages) {
                $mergedWarnings[$path] = array_values(array_unique([...($mergedWarnings[$path] ?? []), ...$messages]));
            }
            $mergedPositive = [...$mergedPositive, ...$result->positive];
            $mergedInfo = [...$mergedInfo, ...$result->info];
        }

        $sanitizedReceipt = $result instanceof FormSubmissionResult && $result->receipt !== null
            ? FormSubmissionResult::sanitizeReceipt($result->receipt)
            : null;
        if ($sanitizedReceipt !== null && $this->lastStoredSubmission !== null && ! array_key_exists('reference', $sanitizedReceipt)) {
            $sanitizedReceipt['reference'] = $this->lastStoredSubmission->reference;
        }
        if ($sanitizedReceipt !== null && $this->lastStoredSubmission !== null && $config->getReceipt() !== null) {
            $emailedTo = is_string($this->lastStoredSubmission->guest_email) && $this->lastStoredSubmission->guest_email !== ''
                ? GuestResumeService::maskEmail($this->lastStoredSubmission->guest_email)
                : null;
            $sanitizedReceipt['receiptEmail'] = [
                'reference' => $this->lastStoredSubmission->reference,
                'emailedTo' => $emailedTo,
                'pdfAvailable' => $config->getReceipt()->hasPdfAttachment(),
            ];
        }

        $submissionResult = new FormSubmissionResult(
            postSubmit: $postSubmit,
            response: $result instanceof FormSubmissionResult ? $result->response : null,
            initialValues: $freshInitialValues,
            contextToken: $rotatedToken,
            message: $result instanceof FormSubmissionResult ? $result->message : null,
            reloadOnly: $result instanceof FormSubmissionResult
                ? $result->reloadOnly
                : ($matchedAction?->getReloadOnly() ?? []),
            createdOption: $result instanceof FormSubmissionResult ? $result->createdOption : null,
            warnings: $mergedWarnings,
            positive: $mergedPositive,
            info: $mergedInfo,
            receipt: $sanitizedReceipt,
        );

        $flashPayload = $submissionResult->toFlashPayload($this->id());
        if ($this->lastResponseMeta !== []) {
            $flashPayload['meta'] = $this->lastResponseMeta;
        }

        if ($submissionResult->response instanceof RedirectResponse) {
            $response = $submissionResult->response->with('formBuilder', $flashPayload);

            return [
                'response' => $response,
                'replay' => $this->buildReplayPayload($response, $flashPayload),
            ];
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            $response = new JsonResponse([
                'status' => 'ok',
                ...$flashPayload,
                'warnings' => $mergedWarnings === [] ? new stdClass : $mergedWarnings,
                'positive' => $mergedPositive === [] ? new stdClass : $mergedPositive,
                'info' => $mergedInfo === [] ? new stdClass : $mergedInfo,
                'warningsRequireAcknowledgement' => false,
            ]);

            return [
                'response' => $response,
                'replay' => $this->buildReplayPayload($response, $flashPayload),
            ];
        }

        $response = $this->redirectBack($flashPayload);

        return [
            'response' => $response,
            'replay' => $this->buildReplayPayload($response, $flashPayload),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $flash
     * @return array<string, mixed>
     */
    private function buildReplayPayload(mixed $response, ?array $flash): array
    {
        if ($response instanceof RedirectResponse) {
            return [
                'kind' => 'redirect',
                'url' => $response->getTargetUrl(),
                'status' => $response->getStatusCode(),
                'flash' => $flash,
            ];
        }

        if ($response instanceof JsonResponse) {
            return [
                'kind' => 'json',
                'json' => json_encode($response->getData(false), JSON_THROW_ON_ERROR),
                'status' => $response->getStatusCode(),
            ];
        }

        if ($response === null || is_scalar($response) || is_array($response)) {
            return [
                'kind' => 'value',
                'value' => $response,
            ];
        }

        return [
            'kind' => 'value',
            'value' => $response instanceof Model ? $response->toArray() : null,
        ];
    }

    private function reconstructReplayResponse(mixed $replay, Request $request): mixed
    {
        if (! is_array($replay)) {
            return $replay;
        }

        $kind = $replay['kind'] ?? null;

        if ($kind === 'redirect' && isset($replay['url']) && is_string($replay['url'])) {
            $status = isset($replay['status']) && is_int($replay['status']) ? $replay['status'] : 302;
            $redirect = new RedirectResponse($replay['url'], $status);
            if ($request->hasSession()) {
                $session = $request->session();
                if ($session instanceof Store) {
                    $redirect->setSession($session);
                }
                if (isset($replay['flash']) && is_array($replay['flash'])) {
                    $redirect->with('formBuilder', $replay['flash']);
                }
            }

            return $redirect;
        }

        if ($kind === 'json') {
            $status = isset($replay['status']) && is_int($replay['status']) ? $replay['status'] : 200;
            if (isset($replay['json']) && is_string($replay['json'])) {
                return new JsonResponse(json_decode($replay['json'], false, 512, JSON_THROW_ON_ERROR), $status);
            }

            return new JsonResponse($replay['data'] ?? [], $status);
        }

        if ($kind === 'value') {
            return $replay['value'] ?? null;
        }

        return $replay;
    }

    /**
     * @param  array<string, mixed>  $flashPayload
     */
    private function redirectBack(array $flashPayload): RedirectResponse
    {
        $container = $this->resolveContainer();
        if ($container->bound('redirect')) {
            $redirector = $container->make('redirect');
            $response = $redirector->back();

            return $response->with('formBuilder', $flashPayload);
        }

        $redirect = new RedirectResponse('/');
        if ($container->bound('request')) {
            $request = $container->make('request');
            if ($request->hasSession()) {
                $session = $request->session();
                if ($session instanceof Store) {
                    $redirect->setSession($session);
                }
                $redirect->with('formBuilder', $flashPayload);
            }
        }

        return $redirect;
    }

    private function rotateContextToken(ContextTokenPayload $previous, FormConfig $config): string
    {
        $now = Carbon::now()->getTimestamp();
        $ttlMinutes = $this->contextTtlMinutes($this->resolveContainer());
        $optimisticLockHash = ($this->record !== null && $this->record->exists && $config->usesOptimisticLock())
            ? OptimisticLockGuard::computeHash($this->record, $config->getOptimisticLockColumn())
            : null;

        $rawKey = $this->record?->getKey();
        $subjectId = is_int($rawKey) || is_string($rawKey) ? $rawKey : $previous->subjectId;

        return ContextSigner::issue(new ContextTokenPayload(
            v: 1,
            purpose: 'form',
            formClass: static::class,
            formId: $this->id(),
            version: $previous->version,
            subjectType: $this->record !== null ? $this->record::class : $previous->subjectType,
            subjectId: $subjectId,
            tenantId: $previous->tenantId,
            ownerKey: $previous->ownerKey,
            idempotencyKey: (string) Str::uuid(),
            optimisticLockHash: $optimisticLockHash,
            allowedProviders: $previous->allowedProviders,
            allowedUploads: $previous->allowedUploads,
            issuedAt: $now,
            expiresAt: $now + ($ttlMinutes * 60),
            meta: $previous->meta,
            allowedLookups: $previous->allowedLookups,
            allowedCreateForms: $previous->allowedCreateForms,
            tokenId: $previous->tokenId,
            schemaHash: $previous->schemaHash,
            tz: $previous->tz,
            submissionId: $previous->submissionId,
            editGrant: $previous->editGrant,
            offlineUntil: $previous->offlineUntil,
            offlineMulti: $previous->offlineMulti,
            authHash: $previous->authHash,
            invitationId: $previous->invitationId,
            locked: $previous->locked,
            seed: $previous->seed,
            attemptId: $config->getQuizConfig() !== null ? null : $previous->attemptId,
            vars: $previous->vars,
            varsHash: $previous->varsHash,
        ));
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $rootSource
     * @param  array<string, mixed>  $hydrated
     */
    private function hydrateKnownNodes(
        array $nodes,
        array $source,
        array $rootSource,
        ?string $prefix,
        array &$hydrated,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $path = $this->joinPath($prefix, $node->getName());
                $resolved = $this->readWithAliasFallback($source, $rootSource, $prefix, $node->getName(), []);
                if (! $resolved['exists'] || ! is_array($resolved['value'])) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                $items = [];
                foreach ($resolved['value'] as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $blockType = $item[$typeKey] ?? null;
                    if (! is_string($blockType)) {
                        continue;
                    }

                    $block = $node->getBlock($blockType);
                    if ($block === null) {
                        continue;
                    }

                    $rawData = $item[$dataKey] ?? [];
                    /** @var array<string, mixed> $rawData */
                    $rawData = is_array($rawData) ? $rawData : [];
                    $hydratedData = [];
                    $this->hydrateKnownNodes($block->getSchema(), $rawData, $rootSource, null, $hydratedData);

                    $items[] = [
                        $typeKey => $blockType,
                        $dataKey => $hydratedData,
                    ];
                }

                PathResolver::set($hydrated, $path, $items);

                continue;
            }

            if ($node instanceof Repeater) {
                $path = $this->joinPath($prefix, $node->getName());
                $resolved = $this->readWithAliasFallback($source, $rootSource, $prefix, $node->getName(), []);
                if (! $resolved['exists'] || ! is_array($resolved['value'])) {
                    continue;
                }

                $repeaterNodes = [...$node->getChildren(), ...$node->getPivotSchema()];
                $keyName = $this->resolveRepeaterKeyName($node);
                $rows = [];
                foreach ($resolved['value'] as $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $row */
                    $hydratedRow = [];
                    $this->hydrateKnownNodes($repeaterNodes, $row, $rootSource, null, $hydratedRow);

                    if ($keyName !== null && ! array_key_exists($keyName, $hydratedRow)) {
                        $rawKey = $row[$keyName] ?? ($keyName === 'id' ? ($row['id'] ?? null) : null);
                        if ((is_int($rawKey) || is_string($rawKey)) && $rawKey !== '') {
                            $hydratedRow[$keyName] = $rawKey;
                        }
                    }

                    $rows[] = $hydratedRow;
                }

                PathResolver::set($hydrated, $path, $rows);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->hydrateKnownNodes($node->getChildren(), $source, $rootSource, $nextPrefix, $hydrated);

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $path = $this->joinPath($prefix, $node->getName());
            $resolved = $this->readWithAliasFallback($source, $rootSource, $prefix, $node->getName(), $node->getAliases());
            if ($resolved['exists']) {
                PathResolver::set($hydrated, $path, $resolved['value']);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $rootSource
     * @param  list<string>  $aliases
     * @return array{exists: bool, value: mixed}
     */
    private function readWithAliasFallback(
        array $source,
        array $rootSource,
        ?string $prefix,
        string $name,
        array $aliases,
    ): array {
        $targetPath = $this->joinPath($prefix, $name);

        if (PathResolver::exists($source, $targetPath)) {
            return ['exists' => true, 'value' => PathResolver::get($source, $targetPath)];
        }

        foreach ($aliases as $alias) {
            if (str_contains($alias, '.')) {
                if (PathResolver::exists($rootSource, $alias)) {
                    return ['exists' => true, 'value' => PathResolver::get($rootSource, $alias)];
                }

                continue;
            }

            $scopedAlias = $this->joinPath($prefix, $alias);
            if (PathResolver::exists($source, $scopedAlias)) {
                return ['exists' => true, 'value' => PathResolver::get($source, $scopedAlias)];
            }

            if ($prefix !== null && $prefix !== '' && PathResolver::exists($rootSource, $alias)) {
                return ['exists' => true, 'value' => PathResolver::get($rootSource, $alias)];
            }
        }

        return ['exists' => false, 'value' => null];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $persistable
     */
    private function extractNodes(
        array $nodes,
        array $validated,
        array $state,
        ?string $prefix,
        array &$persistable,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                if (! PathResolver::exists($validated, $containerPath)) {
                    continue;
                }

                $items = PathResolver::get($validated, $containerPath);
                if (! is_array($items)) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                $extractedItems = [];
                foreach ($items as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $blockType = $item[$typeKey] ?? null;
                    if (! is_string($blockType)) {
                        continue;
                    }

                    $block = $node->getBlock($blockType);
                    if ($block === null) {
                        continue;
                    }

                    $rawData = $item[$dataKey] ?? [];
                    /** @var array<string, mixed> $rawData */
                    $rawData = is_array($rawData) ? $rawData : [];
                    $extractedData = [];
                    $this->extractNodes($block->getSchema(), $rawData, $state, null, $extractedData);

                    $extractedItems[] = [
                        $typeKey => $blockType,
                        $dataKey => $extractedData,
                    ];
                }

                PathResolver::set($persistable, $containerPath, $extractedItems);

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                if (! PathResolver::exists($validated, $containerPath)) {
                    continue;
                }

                $rows = PathResolver::get($validated, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $repeaterNodes = [...$node->getChildren(), ...$node->getPivotSchema()];
                $keyName = $this->resolveRepeaterKeyName($node);
                $extractedRows = [];
                foreach ($rows as $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $row */
                    $extractedRow = [];
                    $this->extractNodes($repeaterNodes, $row, $state, null, $extractedRow);

                    if ($keyName !== null && ! array_key_exists($keyName, $extractedRow)) {
                        $rawKey = $row[$keyName] ?? ($keyName === 'id' ? ($row['id'] ?? null) : null);
                        if ((is_int($rawKey) || is_string($rawKey)) && $rawKey !== '') {
                            $extractedRow[$keyName] = $rawKey;
                        }
                    }

                    $extractedRows[] = $extractedRow;
                }

                PathResolver::set($persistable, $containerPath, $extractedRows);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->extractNodes($node->getChildren(), $validated, $state, $nextPrefix, $persistable);

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            if (! $node->shouldSave($state)) {
                continue;
            }

            $path = $this->joinPath($prefix, $node->getName());
            if (! PathResolver::exists($validated, $path)) {
                continue;
            }

            $value = PathResolver::get($validated, $path);

            if ($node instanceof MatrixField && $node->getExpandableDetailSchema() !== [] && is_array($value)) {
                $detailFields = $node->getExpandableDetailSchema();
                foreach ($value as $rowIndex => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $rowState */
                    $rowState = $row;
                    foreach ($detailFields as $detailField) {
                        if (! $detailField->shouldSave($rowState)) {
                            unset($row[$detailField->getName()]);
                        }
                    }

                    $value[$rowIndex] = $row;
                }
            }

            $cast = $node->getCast();
            if ($cast !== null) {
                $value = $cast->fromFrontend($value);
            }

            if ($node instanceof AbstractField) {
                $dehydrate = $node->getDehydrateCallback();
                if ($dehydrate !== null) {
                    $value = $dehydrate($value, $state);
                }
            }

            if ($node instanceof DateRangePicker && $node->getMappedKeys() !== null) {
                $mapped = $node->getMappedKeys();
                $startPath = $this->joinPath($prefix, $mapped['start']);
                $endPath = $this->joinPath($prefix, $mapped['end']);

                PathResolver::set($persistable, $startPath, is_array($value) ? ($value['start'] ?? null) : null);
                PathResolver::set($persistable, $endPath, is_array($value) ? ($value['end'] ?? null) : null);

                continue;
            }

            PathResolver::set($persistable, $path, $value);
        }
    }

    /**
     * Resolve effective privacy-derived dot paths with container inheritance, falling back to raw field flags.
     *
     * @param  callable(array{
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
     * }): bool  $resolvedPredicate
     * @param  callable(FieldContract): bool  $fieldPredicate
     * @param  list<NodeContract>|null  $rawNodes
     * @return list<string>
     */
    private function collectResolvedPrivacyPaths(
        callable $resolvedPredicate,
        callable $fieldPredicate,
        ?array $rawNodes = null,
        ?FormConfig $config = null,
    ): array {
        $container = $this->resolveContainer();
        $serializer = $this->resolveSerializer($container);
        if ($rawNodes === null || $config === null) {
            $effective = $serializer->resolveEffectiveSchema($this);
            $rawNodes = $effective['rawNodes'];
            $config = $effective['config'];
        }

        $expandedNodes = $this->expandCompanionNodesForServer($rawNodes);

        if (! $container->bound(PrivacyDefaultsResolver::class)) {
            return $serializer->collectSecurityPathsFromNodes($expandedNodes, $fieldPredicate);
        }

        $resolver = $container->make(PrivacyDefaultsResolver::class);
        $paths = [];

        foreach (PrivacySchemaWalker::walk($expandedNodes, $resolver, $config->getPrivacyDefaults()) as $entry) {
            if ($resolvedPredicate($entry['resolved'])) {
                $paths[] = $entry['path'];
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * @param  list<NodeContract>|null  $rawNodes
     * @return list<string>
     */
    private function collectRedactedPaths(?array $rawNodes = null, ?FormConfig $config = null): array
    {
        return $this->collectResolvedPrivacyPaths(
            static fn (array $resolved): bool => $resolved['redacted'] || $resolved['encrypted'] || $resolved['sensitive'] || $resolved['masked'] !== null,
            static fn (FieldContract $field): bool => $field->isRedacted() || $field->isEncrypted() || $field->isSensitive() || self::isPrivacyMaskedField($field),
            $rawNodes,
            $config,
        );
    }

    private static function isPrivacyMaskedField(FieldContract $field): bool
    {
        return $field instanceof AbstractField
            && $field->hasExplicitPrivacyAttribute('masked')
            && ! $field->isMaskingExplicitlyDisabled();
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $rawInput
     * @param  array<string, mixed>  $authContext
     * @return array{
     *     recordIds: list<int|string>,
     *     modes: array<string, 'unchanged'|'set'|'clear'>,
     *     activeKeys: list<string>,
     *     input: array<string, mixed>,
     *     clearedPaths: array<string, mixed>,
     *     editableMap: array<string, array{multi: bool, mappedKeys: array{start: string, end: string}|null}>,
     * }
     */
    private function prepareBulkEditSubmission(
        Container $container,
        FormConfig $config,
        array $nodes,
        array $rawInput,
        array $authContext,
        bool $expectsPlainJson,
    ): array {
        $bulkConfig = $config->getBulkEdit();
        $recordIdsKey = $bulkConfig['recordIdsKey'];
        $modesKey = $bulkConfig['modesKey'];

        /** @var array<string, list<string>> $errors */
        $errors = [];

        $rawRecordIds = $rawInput[$recordIdsKey] ?? null;
        /** @var list<int|string> $recordIds */
        $recordIds = [];
        if (! is_array($rawRecordIds) || $rawRecordIds === []) {
            $errors[$recordIdsKey][] = $this->translatedError(
                $container,
                'form-builder::form-builder.errors.bulk_no_records',
                [],
                'Select at least one record to update.',
            );
        } elseif (count($rawRecordIds) > self::MAX_BULK_RECORDS) {
            $errors[$recordIdsKey][] = $this->translatedError(
                $container,
                'form-builder::form-builder.errors.bulk_too_many_records',
                ['max' => (string) self::MAX_BULK_RECORDS],
                'You can update at most '.self::MAX_BULK_RECORDS.' records at a time.',
            );
        } else {
            /** @var array<string, true> $seenIds */
            $seenIds = [];
            foreach ($rawRecordIds as $rawId) {
                if (is_int($rawId)) {
                    $normalizedId = $rawId;
                    $dedupeKey = (string) $rawId;
                } elseif (is_string($rawId)) {
                    $trimmed = trim($rawId);
                    if (
                        $trimmed === ''
                        || strlen($rawId) > 128
                        || preg_match('/[\x00-\x1F\x7F]/', $rawId) === 1
                    ) {
                        $errors[$recordIdsKey][] = $this->translatedError(
                            $container,
                            'form-builder::form-builder.errors.bulk_invalid_record_id',
                            [],
                            'One or more selected record identifiers are invalid.',
                        );

                        break;
                    }

                    $normalizedId = $trimmed;
                    $dedupeKey = $trimmed;
                } else {
                    $errors[$recordIdsKey][] = $this->translatedError(
                        $container,
                        'form-builder::form-builder.errors.bulk_invalid_record_id',
                        [],
                        'One or more selected record identifiers are invalid.',
                    );

                    break;
                }

                if (! isset($seenIds[$dedupeKey])) {
                    $seenIds[$dedupeKey] = true;
                    $recordIds[] = $normalizedId;
                }
            }
        }

        /** @var array<string, array{multi: bool, mappedKeys: array{start: string, end: string}|null}> $editableMap */
        $editableMap = [];
        $this->collectBulkEditableFields($nodes, $authContext, null, false, false, false, false, $editableMap);

        $rawModes = $rawInput[$modesKey] ?? null;
        $parsedModes = $this->parseBulkModes(
            container: $container,
            modesKey: $modesKey,
            rawModes: is_array($rawModes) ? $rawModes : [],
            editableMap: $editableMap,
        );
        $modes = $parsedModes['modes'];
        $activeKeys = $parsedModes['activeKeys'];
        foreach ($parsedModes['errors'] as $errorKey => $messages) {
            $errors[$errorKey] = [...($errors[$errorKey] ?? []), ...$messages];
        }

        if ($activeKeys === []) {
            $errors['_bulk'][] = $this->translatedError(
                $container,
                'form-builder::form-builder.errors.bulk_no_fields',
                [],
                'Choose at least one field to update or clear.',
            );
        }

        if ($errors !== []) {
            throw FormValidationException::fromFeedback(
                errors: $errors,
                errorBag: $this->errorBag(),
                asJsonResponse: $expectsPlainJson,
                formId: $this->id(),
            );
        }

        $bulkInput = [];
        $clearedPaths = [];
        foreach ($activeKeys as $activePath) {
            if ($modes[$activePath] === 'clear') {
                $clearedValue = $editableMap[$activePath]['multi'] ? [] : null;
                $clearedPaths[$activePath] = $clearedValue;
                PathResolver::set($bulkInput, $activePath, $clearedValue);
            } elseif (PathResolver::exists($rawInput, $activePath)) {
                PathResolver::set($bulkInput, $activePath, PathResolver::get($rawInput, $activePath));
            }
        }

        return [
            'recordIds' => $recordIds,
            'modes' => $modes,
            'activeKeys' => $activeKeys,
            'input' => $bulkInput,
            'clearedPaths' => $clearedPaths,
            'editableMap' => $editableMap,
        ];
    }

    /**
     * @param  array<mixed, mixed>  $rawModes
     * @param  array<string, array{multi: bool, mappedKeys: array{start: string, end: string}|null}>  $editableMap
     * @return array{
     *     modes: array<string, 'unchanged'|'set'|'clear'>,
     *     activeKeys: list<string>,
     *     errors: array<string, list<string>>,
     * }
     */
    private function parseBulkModes(
        Container $container,
        string $modesKey,
        array $rawModes,
        array $editableMap,
    ): array {
        /** @var array<string, 'unchanged'|'set'|'clear'> $modes */
        $modes = [];
        /** @var list<string> $activeKeys */
        $activeKeys = [];
        /** @var array<string, list<string>> $errors */
        $errors = [];

        foreach ($rawModes as $fieldPath => $mode) {
            if (! is_string($fieldPath) || ! $this->isValidFieldPath($fieldPath) || ! isset($editableMap[$fieldPath])) {
                $safeField = is_string($fieldPath) ? $fieldPath : get_debug_type($fieldPath);
                $errors["{$modesKey}.{$safeField}"][] = $this->translatedError(
                    $container,
                    'form-builder::form-builder.errors.bulk_invalid_field',
                    ['field' => $safeField],
                    "You are not allowed to bulk edit field {$safeField}.",
                );

                continue;
            }

            if ($mode !== 'unchanged' && $mode !== 'set' && $mode !== 'clear') {
                $errors["{$modesKey}.{$fieldPath}"][] = $this->translatedError(
                    $container,
                    'form-builder::form-builder.errors.bulk_invalid_mode',
                    ['field' => $fieldPath],
                    "Invalid bulk edit mode for field {$fieldPath}.",
                );

                continue;
            }

            $modes[$fieldPath] = $mode;
            if ($mode === 'set' || $mode === 'clear') {
                $activeKeys[] = $fieldPath;
            }
        }

        return [
            'modes' => $modes,
            'activeKeys' => $activeKeys,
            'errors' => $errors,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, array{multi: bool, mappedKeys: array{start: string, end: string}|null}>  $editableMap
     */
    private function collectBulkEditableFields(
        array $nodes,
        array $authContext,
        ?string $prefix,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        bool $ancestorReadonly,
        bool $ancestorDisabled,
        array &$editableMap,
    ): void {
        foreach ($nodes as $node) {
            $cannotSee = $ancestorCannotSee || (method_exists($node, 'canBeSeen') && $node->canBeSeen($authContext) === false);
            $cannotEdit = $ancestorCannotEdit || (method_exists($node, 'canBeEdited') && $node->canBeEdited($authContext) === false);
            $isReadonly = $ancestorReadonly || (method_exists($node, 'isReadonly') && $node->isReadonly() === true);
            $isDisabled = $ancestorDisabled || (method_exists($node, 'isDisabled') && $node->isDisabled() === true);

            if ($node instanceof Repeater || $node instanceof BlockBuilder) {
                if (! $cannotSee && ! $cannotEdit && ! $isReadonly && ! $isDisabled) {
                    $path = $this->joinPath($prefix, $node->getName());
                    if ($path !== '') {
                        $editableMap[$path] = [
                            'multi' => true,
                            'mappedKeys' => null,
                        ];
                    }
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectBulkEditableFields(
                    nodes: $node->getChildren(),
                    authContext: $authContext,
                    prefix: $nextPrefix,
                    ancestorCannotSee: $cannotSee,
                    ancestorCannotEdit: $cannotEdit,
                    ancestorReadonly: $isReadonly,
                    ancestorDisabled: $isDisabled,
                    editableMap: $editableMap,
                );

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            if ($node instanceof AbstractField && $node->getFormula() !== null) {
                continue;
            }

            if ($cannotSee || $cannotEdit || $isReadonly || $isDisabled) {
                continue;
            }

            $path = $this->joinPath($prefix, $node->getName());
            if ($path === '') {
                continue;
            }

            $editableMap[$path] = [
                'multi' => $this->isMultiValueField($node),
                'mappedKeys' => $node instanceof DateRangePicker ? $node->getMappedKeys() : null,
            ];
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, mixed>  $originalState
     * @param  array<string, mixed>  $rawInput
     * @return array{mappedKeys: array{start: string, end: string}|null}|null
     */
    private function resolveInlineEditableTarget(
        array $nodes,
        string $targetPath,
        array $authContext,
        array $originalState,
        array $rawInput,
        ?string $prefix = null,
        bool $ancestorCannotSee = false,
        bool $ancestorCannotEdit = false,
        bool $ancestorReadonly = false,
        bool $ancestorDisabled = false,
    ): ?array {
        foreach ($nodes as $node) {
            $cannotSee = $ancestorCannotSee || (method_exists($node, 'canBeSeen') && $node->canBeSeen($authContext) === false);
            $cannotEdit = $ancestorCannotEdit || (method_exists($node, 'canBeEdited') && $node->canBeEdited($authContext) === false);
            $isReadonly = $ancestorReadonly || (method_exists($node, 'isReadonly') && $node->isReadonly() === true);
            $isDisabled = $ancestorDisabled || (method_exists($node, 'isDisabled') && $node->isDisabled() === true);

            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $dataKey = $node->getDataKey();
                $pattern = '/^'.preg_quote($containerPath, '/').'\.(\d+)\.'.preg_quote($dataKey, '/').'\./';
                if (preg_match($pattern, $targetPath, $matches) === 1) {
                    if ($cannotSee || $cannotEdit || $isReadonly || $isDisabled) {
                        return null;
                    }

                    $itemIndex = $matches[1];
                    $itemSource = $this->record !== null ? $originalState : $rawInput;
                    $item = PathResolver::get($itemSource, "{$containerPath}.{$itemIndex}");
                    if (! is_array($item)) {
                        return null;
                    }

                    $blockType = $item[$node->getTypeKey()] ?? null;
                    if (! is_string($blockType)) {
                        return null;
                    }

                    $block = $node->getBlock($blockType);
                    if ($block === null || ! $block->canBeSeen($authContext)) {
                        return null;
                    }

                    return $this->resolveInlineEditableTarget(
                        nodes: $block->getSchema(),
                        targetPath: $targetPath,
                        authContext: $authContext,
                        originalState: $originalState,
                        rawInput: $rawInput,
                        prefix: "{$containerPath}.{$itemIndex}.{$dataKey}",
                        ancestorCannotSee: false,
                        ancestorCannotEdit: false,
                        ancestorReadonly: false,
                        ancestorDisabled: false,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $pattern = '/^'.preg_quote($containerPath, '/').'\.(\d+)\./';
                if (preg_match($pattern, $targetPath, $matches) === 1) {
                    if ($cannotSee || $cannotEdit || $isReadonly || $isDisabled) {
                        return null;
                    }

                    $rowIndex = $matches[1];

                    return $this->resolveInlineEditableTarget(
                        nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                        targetPath: $targetPath,
                        authContext: $authContext,
                        originalState: $originalState,
                        rawInput: $rawInput,
                        prefix: "{$containerPath}.{$rowIndex}",
                        ancestorCannotSee: false,
                        ancestorCannotEdit: false,
                        ancestorReadonly: false,
                        ancestorDisabled: false,
                    );
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $found = $this->resolveInlineEditableTarget(
                    nodes: $node->getChildren(),
                    targetPath: $targetPath,
                    authContext: $authContext,
                    originalState: $originalState,
                    rawInput: $rawInput,
                    prefix: $nextPrefix,
                    ancestorCannotSee: $cannotSee,
                    ancestorCannotEdit: $cannotEdit,
                    ancestorReadonly: $isReadonly,
                    ancestorDisabled: $isDisabled,
                );

                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $fieldPath = $this->joinPath($prefix, $node->getName());
            if ($fieldPath !== $targetPath) {
                continue;
            }

            if (
                $cannotSee
                || $cannotEdit
                || $isReadonly
                || $isDisabled
                || ($node instanceof AbstractField && $node->getFormula() !== null)
            ) {
                return null;
            }

            return [
                'mappedKeys' => $node instanceof DateRangePicker ? $node->getMappedKeys() : null,
            ];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $persistable
     * @param  array{start: string, end: string}|null  $mappedKeys
     * @return array<string, mixed>
     */
    private function filterPersistableToInlineField(array $persistable, string $fieldPath, ?array $mappedKeys): array
    {
        $filtered = [];

        if ($mappedKeys !== null) {
            $dotPos = strrpos($fieldPath, '.');
            $parentPrefix = $dotPos !== false ? substr($fieldPath, 0, $dotPos) : null;
            foreach ([$mappedKeys['start'], $mappedKeys['end']] as $mappedKey) {
                $mappedPath = $this->joinPath($parentPrefix, $mappedKey);
                if (PathResolver::exists($persistable, $mappedPath)) {
                    PathResolver::set($filtered, $mappedPath, PathResolver::get($persistable, $mappedPath));
                }
            }

            return $filtered;
        }

        if (PathResolver::exists($persistable, $fieldPath)) {
            PathResolver::set($filtered, $fieldPath, PathResolver::get($persistable, $fieldPath));
        }

        return $filtered;
    }

    /**
     * @param  array<string, mixed>  $persistable
     * @param  list<string>  $activeKeys
     * @param  array<string, array{multi: bool, mappedKeys: array{start: string, end: string}|null}>  $editableMap
     * @return array<string, mixed>
     */
    private function filterPersistableToPaths(array $persistable, array $activeKeys, array $editableMap): array
    {
        $filtered = [];

        foreach ($activeKeys as $activeKey) {
            $mappedKeys = $editableMap[$activeKey]['mappedKeys'] ?? null;
            if ($mappedKeys !== null) {
                $dotPos = strrpos($activeKey, '.');
                $parentPrefix = $dotPos !== false ? substr($activeKey, 0, $dotPos) : null;
                foreach ([$mappedKeys['start'], $mappedKeys['end']] as $mappedKey) {
                    $mappedPath = $this->joinPath($parentPrefix, $mappedKey);
                    if (PathResolver::exists($persistable, $mappedPath)) {
                        PathResolver::set($filtered, $mappedPath, PathResolver::get($persistable, $mappedPath));
                    }
                }

                continue;
            }

            if (PathResolver::exists($persistable, $activeKey)) {
                PathResolver::set($filtered, $activeKey, PathResolver::get($persistable, $activeKey));
            }
        }

        return $filtered;
    }

    private function isMultiValueField(FieldContract $field): bool
    {
        return $field instanceof MultiSelect
            || $field instanceof CheckboxGroup
            || $field instanceof TagInput
            || ($field instanceof Combobox && $field->isMultiple())
            || ($field instanceof FileUpload && $field->isMultiple());
    }

    private function isValidFieldPath(string $path): bool
    {
        if ($path === '' || strlen($path) > 256 || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return false;
        }

        foreach (explode('.', $path) as $segment) {
            if ($segment === '' || in_array($segment, self::FORBIDDEN_PATH_SEGMENTS, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $authContext
     * @return array<string, mixed>
     */
    private function evaluateComputedVariablesForBranching(
        Container $container,
        FormConfig $config,
        array $state,
        string $today,
        array $authContext = [],
    ): array {
        $rawVariables = $config->getComputedVariables();
        if ($rawVariables === []) {
            return [];
        }

        $parser = $container->bound(FormulaParser::class)
            ? $container->make(FormulaParser::class)
            : new FormulaParser;
        $evaluator = $container->bound(FormulaEvaluator::class)
            ? $container->make(FormulaEvaluator::class)
            : new FormulaEvaluator($parser);

        $engineVersion = $this->resolveEngineVersion($container);
        $useV2 = $engineVersion >= 2;
        $registry = $useV2 && $container->bound(FunctionRegistry::class)
            ? $container->make(FunctionRegistry::class)
            : null;
        $lookupTables = $config->getLookupTables();
        $serverOnlyNamespaces = array_values(array_unique([
            ...Engine::SERVER_ONLY_NAMESPACES,
            ...FormulaEvaluator::registeredNamespaces(),
        ]));

        /** @var array<string, array{name: string, ast: FormulaAst, variables: list<string>}> $parsed */
        $parsed = [];
        foreach ($rawVariables as $name => $expression) {
            $ast = $useV2
                ? $parser->parseV2(
                    expression: $expression,
                    registry: $registry,
                    lookupTables: $lookupTables,
                    serverOnlyNamespaces: $serverOnlyNamespaces,
                )
                : $parser->parse($expression);
            $parsed[$name] = [
                'name' => $name,
                'ast' => $ast,
                'variables' => $ast->getDependencies()['variables'],
            ];
        }

        /** @var array<string, 0|1|2> $visitState */
        $visitState = [];
        /** @var list<array{name: string, ast: FormulaAst}> $sorted */
        $sorted = [];

        foreach (array_keys($parsed) as $name) {
            $this->visitBranchingVariable($name, $parsed, $visitState, $sorted);
        }

        /** @var array<string, mixed> $variables */
        $variables = [];
        if ($useV2) {
            /** @var array<string, mixed> $contextVars */
            $contextVars = is_array($authContext['engine_context_vars'] ?? null) ? $authContext['engine_context_vars'] : [];
            /** @var array<string, mixed> $userVars */
            $userVars = is_array($authContext['engine_user_vars'] ?? null)
                ? $authContext['engine_user_vars']
                : ['authenticated' => ($authContext['user'] ?? null) !== null];
            if (! array_key_exists('authenticated', $userVars)) {
                $userVars['authenticated'] = ($authContext['user'] ?? null) !== null;
            }
            /** @var array<string, bool> $serverFlags */
            $serverFlags = [];
            if (is_array($authContext['engine_server_flags'] ?? null)) {
                foreach ($authContext['engine_server_flags'] as $flagKey => $flagValue) {
                    if (is_string($flagKey)) {
                        $serverFlags[$flagKey] = (bool) $flagValue;
                    }
                }
            }
            /** @var array<string, LookupTable> $resolvedLookups */
            $resolvedLookups = $lookupTables;
            if (is_array($authContext['engine_lookup_tables'] ?? null)) {
                foreach ($authContext['engine_lookup_tables'] as $tableName => $table) {
                    if (is_string($tableName) && $table instanceof LookupTable) {
                        $resolvedLookups[$tableName] = $table;
                    }
                }
            }
            $timezone = is_string($authContext['engine_timezone'] ?? null) && $authContext['engine_timezone'] !== ''
                ? $authContext['engine_timezone']
                : $config->getTimezone();
            if ($timezone === '') {
                $timezone = 'UTC';
            }
            $locale = is_string($authContext['engine_locale'] ?? null) && $authContext['engine_locale'] !== ''
                ? $authContext['engine_locale']
                : ($container->bound('translator') ? (string) $container->make('translator')->getLocale() : 'en');
            if ($locale === '') {
                $locale = 'en';
            }
            $now = $today !== ''
                ? CarbonImmutable::parse($today, $timezone)->setTimezone('UTC')
                : CarbonImmutable::now('UTC');
            $localeData = $container->bound(LocaleData::class)
                ? $container->make(LocaleData::class)
                : LocaleData::default();
            $functions = $registry ?? new FunctionRegistry;

            foreach ($sorted as $entry) {
                $evalCtx = new EvaluationContext(
                    state: $state,
                    scope: null,
                    computed: $variables,
                    variables: [
                        'context' => $contextVars,
                        'user' => $userVars,
                    ],
                    lookupTables: $resolvedLookups,
                    serverFlags: $serverFlags,
                    timezone: $timezone,
                    locale: $locale,
                    now: $now,
                    localeData: $localeData,
                    functions: $functions,
                    allowServerOnly: false,
                );
                $variables[$entry['name']] = $evaluator->evaluateV2($entry['ast'], $evalCtx);
            }

            return $variables;
        }

        foreach ($sorted as $entry) {
            $variables[$entry['name']] = $evaluator->evaluate(
                formula: $entry['ast'],
                state: $state,
                frames: [],
                variables: $variables,
                today: $today,
            );
        }

        return $variables;
    }

    /**
     * @param  array<string, array{name: string, ast: FormulaAst, variables: list<string>}>  $parsed
     * @param  array<string, 0|1|2>  $visitState
     * @param  list<array{name: string, ast: FormulaAst}>  $sorted
     */
    private function visitBranchingVariable(
        string $name,
        array $parsed,
        array &$visitState,
        array &$sorted,
    ): void {
        $status = $visitState[$name] ?? 0;
        if ($status !== 0) {
            return;
        }

        $visitState[$name] = 1;
        foreach ($parsed[$name]['variables'] as $dependency) {
            if (isset($parsed[$dependency])) {
                $this->visitBranchingVariable($dependency, $parsed, $visitState, $sorted);
            }
        }

        $visitState[$name] = 2;
        $sorted[] = [
            'name' => $parsed[$name]['name'],
            'ast' => $parsed[$name]['ast'],
        ];
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function translatedError(Container $container, string $key, array $replace, string $fallback): string
    {
        if ($container->bound('translator')) {
            $translator = $container->make('translator');
            if ($translator->has($key)) {
                $translated = $translator->get($key, $replace);
                if (is_string($translated)) {
                    return $translated;
                }
            }
        }

        $formatted = $fallback;
        foreach ($replace as $name => $value) {
            $formatted = str_replace(":{$name}", $value, $formatted);
        }

        return $formatted;
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @param  array<mixed, mixed>  $data
     */
    private static function containsMaskedPayload(array $data): bool
    {
        if (MaskedValue::isMaskedPayload($data)) {
            return true;
        }

        foreach ($data as $value) {
            if (is_array($value) && self::containsMaskedPayload($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return list<array{0: string, 1: FieldContract, 2: FieldVerificationConfig}>
     */
    private function collectVerificationFields(array $nodes, ?string $prefix): array
    {
        $collected = [];
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $nextPrefix = ($node instanceof Group && $node->getPrefix() !== null && $node->getPrefix() !== '')
                    ? $this->joinPath($prefix, $node->getPrefix())
                    : $prefix;
                array_push($collected, ...$this->collectVerificationFields($node->getChildren(), $nextPrefix));

                continue;
            }

            if ($node instanceof FieldContract && method_exists($node, 'getVerificationConfig')) {
                $cfg = $node->getVerificationConfig();
                if ($cfg instanceof FieldVerificationConfig) {
                    $path = $this->joinPath($prefix, $node->getName());
                    $collected[] = [$path, $node, $cfg];
                }
            }
        }

        return $collected;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return list<array{0: DuplicateCheck, 1: string, 2: string|null}>
     */
    private function collectFieldDuplicateChecks(array $nodes, ?string $prefix): array
    {
        $collected = [];
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $nextPrefix = ($node instanceof Group && $node->getPrefix() !== null && $node->getPrefix() !== '')
                    ? $this->joinPath($prefix, $node->getPrefix())
                    : $prefix;
                array_push($collected, ...$this->collectFieldDuplicateChecks($node->getChildren(), $nextPrefix));

                continue;
            }

            if ($node instanceof FieldContract && method_exists($node, 'getDuplicateCheck')) {
                $check = $node->getDuplicateCheck();
                if ($check instanceof DuplicateCheck) {
                    $path = $this->joinPath($prefix, $node->getName());
                    $collected[] = [$check, $path, null];
                }
            }
        }

        return $collected;
    }

    /**
     * @return array<string, string>
     */
    private function extractVerificationTokens(Request $request): array
    {
        $rawVerificationTokens = $request->input('_fb_verifications', []);
        /** @var array<string, string> $verificationTokens */
        $verificationTokens = [];
        if (is_array($rawVerificationTokens)) {
            foreach ($rawVerificationTokens as $tokenPath => $tokenValue) {
                if (is_string($tokenPath) && is_string($tokenValue) && trim($tokenValue) !== '') {
                    $verificationTokens[$tokenPath] = trim($tokenValue);
                }
            }
        }

        return $verificationTokens;
    }

    /**
     * Consume OTP verification tokens and insert one-per-email/phone claims inside the active DB transaction.
     *
     * @param  list<array{0: string, 1: FieldContract, 2: FieldVerificationConfig}>  $verificationFields
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $authContext
     * @param  array<string, string>  $verificationTokens
     * @param  list<OnePerEmailConstraint>  $claimConstraints
     * @return array{verifications: list<FormVerification>, claims: list<FormSubmissionClaim>}
     */
    private function verifyAndClaimForSubmission(
        Container $container,
        array $verificationFields,
        array $validated,
        array $authContext,
        array $verificationTokens,
        ContextTokenPayload $payload,
        ?string $sessionId,
        array $claimConstraints,
        ?string $submissionId = null,
    ): array {
        $verifiedFields = [];
        /** @var list<FormVerification> $consumedVerifications */
        $consumedVerifications = [];
        /** @var list<FormSubmissionClaim> $recordedClaims */
        $recordedClaims = [];

        if ($verificationFields !== []) {
            $verificationService = $container->make(VerificationService::class);
            foreach ($verificationFields as [$vPath, $vField, $vConfig]) {
                $vValue = PathResolver::get($validated, $vPath);
                if (! is_string($vValue) || trim($vValue) === '') {
                    continue;
                }

                if ($vConfig->skipWhen !== null) {
                    $vUser = ($authContext['user'] ?? null) instanceof Authenticatable ? $authContext['user'] : null;
                    $vNormalized = $container->bound(VerificationManager::class)
                        ? $container->make(VerificationManager::class)->channel($vConfig->channel)->normalize($vValue, $vField)
                        : $vValue;

                    if (($vConfig->skipWhen)($vUser, $vNormalized) === true) {
                        $verifiedFields[$vPath] = true;

                        continue;
                    }
                }

                $token = $verificationTokens[$vPath] ?? '';
                if ($token === '') {
                    if ($vConfig->required) {
                        throw new FormBuilderException(
                            message: 'Please verify this field before submitting.',
                            errorCode: FormErrorCode::VerificationRequired->value,
                            statusCode: 422,
                            details: ['field' => $vPath],
                        );
                    }

                    continue;
                }

                $consumedVerifications[] = $verificationService->consumeForSubmission(
                    token: $token,
                    formKey: $this->id(),
                    tenantId: $payload->tenantId,
                    templatePath: $vPath,
                    field: $vField,
                    channel: $vConfig->channel,
                    submittedValue: $vValue,
                    idempotencyKey: $payload->idempotencyKey,
                    sessionId: $sessionId,
                    submissionId: $submissionId,
                );
                $verifiedFields[$vPath] = true;
            }
        }

        foreach ($claimConstraints as $constraint) {
            $claimValue = PathResolver::get($validated, $constraint->getField());
            if (! is_string($claimValue) || trim($claimValue) === '') {
                continue;
            }

            if ($constraint->requiresVerification() && ! isset($verifiedFields[$constraint->getField()])) {
                throw new FormBuilderException(
                    message: 'Please verify this field before submitting.',
                    errorCode: FormErrorCode::VerificationRequired->value,
                    statusCode: 422,
                    details: ['field' => $constraint->getField()],
                );
            }

            $recordedClaims[] = $constraint->claim(
                formKey: $this->id(),
                tenantId: $payload->tenantId,
                value: $claimValue,
                submissionId: $submissionId,
            );
        }

        return [
            'verifications' => $consumedVerifications,
            'claims' => $recordedClaims,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $values
     * @param  list<string>|null  $onlyKeys
     * @param  array<string, string>  $verificationTokens
     * @return array{
     *     warnings: array<string, list<string>>,
     *     requiredWarnings: list<string>,
     *     warningModes: array<string, string>,
     *     warningActions: array<string, list<array{message: string, action: array<string, mixed>}>>,
     *     silentTargets: list<array{0: DuplicateCheck, 1: string, 2: string|null}>,
     * }
     */
    private function evaluateDuplicateChecks(
        Container $container,
        FormConfig $config,
        array $nodes,
        array $values,
        int|string|null $tenantId,
        mixed $user,
        int|string|null $ignoreKey,
        ?array $onlyKeys,
        bool $isPrecognition,
        array $verificationTokens = [],
        ?string $idempotencyKey = null,
        ?string $sessionId = null,
    ): array {
        $targets = $this->collectFieldDuplicateChecks($nodes, null);
        foreach ($config->getDuplicateChecks() as $index => $check) {
            $fields = $check->getFields();
            $path = $check->getAttachTo() ?? ($fields[0] ?? '_form');
            $targets[] = [$check, $path, "form:{$index}"];
        }

        /** @var array<string, list<string>> $warnings */
        $warnings = [];
        /** @var list<string> $requiredWarnings */
        $requiredWarnings = [];
        /** @var array<string, string> $warningModes */
        $warningModes = [];
        /** @var array<string, list<array{message: string, action: array<string, mixed>}>> $warningActions */
        $warningActions = [];
        /** @var list<array{0: DuplicateCheck, 1: string, 2: string|null}> $silentTargets */
        $silentTargets = [];

        if ($targets === []) {
            return [
                'warnings' => $warnings,
                'requiredWarnings' => $requiredWarnings,
                'warningModes' => $warningModes,
                'warningActions' => $warningActions,
                'silentTargets' => $silentTargets,
            ];
        }

        $service = $container->make(DuplicateDetectionService::class);
        $authenticatable = $user instanceof Authenticatable ? $user : null;
        $verificationService = $container->bound(VerificationService::class)
            ? $container->make(VerificationService::class)
            : null;
        /** @var array<string, array{0: string, 1: FieldContract, 2: FieldVerificationConfig}> $verificationMap */
        $verificationMap = [];
        if ($verificationService !== null && $verificationTokens !== []) {
            foreach ($this->collectVerificationFields($nodes, null) as $entry) {
                $verificationMap[$entry[0]] = $entry;
            }
        }

        foreach ($targets as [$check, $fieldPath, $checkName]) {
            if ($onlyKeys !== null && $onlyKeys !== [] && ! in_array($fieldPath, $onlyKeys, true)) {
                $fields = $check->getFields();
                if ($fields === [] || array_intersect($fields, $onlyKeys) === []) {
                    continue;
                }
            }

            $fieldVerified = false;
            if ($verificationService !== null && $verificationTokens !== []) {
                $pathsToCheck = $check->getFields() !== [] ? $check->getFields() : [$fieldPath];
                foreach ($pathsToCheck as $candidatePath) {
                    $token = $verificationTokens[$candidatePath] ?? '';
                    $meta = $verificationMap[$candidatePath] ?? null;
                    if ($token === '' || $meta === null) {
                        continue;
                    }

                    $candidateVal = PathResolver::get($values, $candidatePath);
                    if (! is_string($candidateVal) || trim($candidateVal) === '') {
                        continue;
                    }

                    if ($verificationService->isTokenValidForField(
                        token: $token,
                        formKey: $this->id(),
                        tenantId: $tenantId,
                        templatePath: $candidatePath,
                        field: $meta[1],
                        channel: $meta[2]->channel,
                        submittedValue: $candidateVal,
                        idempotencyKey: $idempotencyKey,
                        sessionId: $sessionId,
                    )) {
                        $fieldVerified = true;
                        break;
                    }
                }
            }

            $eval = $service->evaluate(
                check: $check,
                formKey: $this->id(),
                fieldPath: $fieldPath,
                rawValues: $values,
                tenantId: $tenantId,
                user: $authenticatable,
                ignoreKey: $ignoreKey,
                isPrecognition: $isPrecognition,
                fieldVerified: $fieldVerified,
            );

            if ($eval['shouldQueueSilent']) {
                $silentTargets[] = [$check, $fieldPath, $checkName];
            }

            if ($eval['matched'] && is_string($eval['message']) && trim($eval['message']) !== '') {
                $attach = $eval['field'];
                $warnings[$attach][] = $eval['message'];
                $warningModes[$attach] = $check->getEnforcement()->value;
                if (is_array($eval['action'] ?? null)) {
                    $warningActions[$attach][] = [
                        'message' => $eval['message'],
                        'action' => $eval['action'],
                    ];
                }
                if ($check->getEnforcement() === SoftValidationMode::RequireAcknowledgement) {
                    $requiredWarnings[] = SoftValidator::tokenFor($attach, $eval['message']);
                }
            }
        }

        return [
            'warnings' => $warnings,
            'requiredWarnings' => $requiredWarnings,
            'warningModes' => $warningModes,
            'warningActions' => $warningActions,
            'silentTargets' => $silentTargets,
        ];
    }

    /**
     * Optional hook executed after a submitted record is edited via the self-service edit window.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     */
    public function handleEdit(array $values, FormSubmission $submission, array $changes = []): void {}

    /**
     * Optional hook to tailor the node list rendered by blank print/PDF views.
     *
     * @param  list<NodeContract>  $nodes
     * @return list<NodeContract>
     */
    public function blankPrintSchema(array $nodes): array
    {
        return $nodes;
    }

    /**
     * @return list<array{runId: string, appliedPaths: list<string>}>
     */
    private function extractAiRunsMeta(mixed $rawFbMeta): array
    {
        if (! is_array($rawFbMeta) || ! isset($rawFbMeta['aiRuns']) || ! is_array($rawFbMeta['aiRuns'])) {
            return [];
        }

        $runs = [];
        foreach (array_slice($rawFbMeta['aiRuns'], 0, 50) as $entry) {
            if (! is_array($entry) || ! is_string($entry['runId'] ?? null) || $entry['runId'] === '') {
                continue;
            }
            $applied = [];
            if (is_array($entry['appliedPaths'] ?? null)) {
                foreach ($entry['appliedPaths'] as $path) {
                    if (is_string($path) && $path !== '') {
                        $applied[] = $path;
                    }
                }
            }
            $runs[] = ['runId' => $entry['runId'], 'appliedPaths' => $applied];
        }

        return $runs;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractRequestPayload(Request $request): array
    {
        $payload = $request->all();
        foreach ($this->effectiveInternalKeys() as $key) {
            unset($payload[$key]);
        }

        // Strip reserved package transport keys without mutating public INTERNAL_KEYS.
        foreach (array_keys($payload) as $key) {
            if (is_string($key) && str_starts_with($key, '_fb_')) {
                unset($payload[$key]);
            }
        }

        /** @var array<string, mixed> $payload */
        return $payload;
    }

    /**
     * @return list<string>
     */
    private function effectiveInternalKeys(): array
    {
        $internalKeys = self::INTERNAL_KEYS;

        $container = $this->resolveContainer();
        if ($container->bound(SpamGuard::class)) {
            $internalKeys = [
                ...$internalKeys,
                ...$container->make(SpamGuard::class)->internalKeys($this->getConfig()->getSpamOverrides()),
            ];
        }

        return array_values(array_unique($internalKeys));
    }

    /**
     * @param  list<string>  $spamDrivers
     */
    private function consumeHoneypotToken(
        Container $container,
        Request $request,
        FormConfig $config,
        array $spamDrivers,
    ): void {
        if ($spamDrivers !== [] && $container->bound(SpamGuard::class)) {
            $container->make(SpamGuard::class)->consumeHoneypot(
                request: $request,
                formKey: $this->id(),
                drivers: $spamDrivers,
                overrides: $config->getSpamOverrides(),
            );
        }
    }

    /**
     * @return list<string>
     */
    private function resolveEffectiveSpamDrivers(Container $container, FormConfig $config): array
    {
        if ($container->bound(SpamGuard::class)) {
            return $container->make(SpamGuard::class)->resolveEffectiveDrivers($config);
        }

        $spamConfig = $config->getSpamConfig();
        if ($spamConfig !== null) {
            return $spamConfig->hasActiveDrivers() ? $spamConfig->drivers : [];
        }

        if (! $container->bound('config')) {
            return [];
        }

        $defaultDriver = $container->make('config')->get('form-builder.spam.default', 'null');
        if (is_string($defaultDriver) && trim($defaultDriver) !== '' && trim($defaultDriver) !== 'null') {
            return [trim($defaultDriver)];
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private function extractAcknowledgedWarnings(Request $request): array
    {
        $raw = in_array($request->getMethod(), ['GET', 'HEAD'], true)
            ? $request->query('acknowledged_warnings', [])
            : ($request->isJson() ? $request->json('acknowledged_warnings', []) : $request->post('acknowledged_warnings', []));

        if (! is_array($raw)) {
            return [];
        }

        $tokens = [];
        foreach (array_slice($raw, 0, 200) as $item) {
            if (! is_string($item)) {
                continue;
            }

            $trimmed = trim($item);
            if ($trimmed === '' || strlen($trimmed) > 256) {
                continue;
            }

            $tokens[] = $trimmed;
        }

        return $tokens;
    }

    private function acknowledgeWarningsMessage(Container $container): string
    {
        if ($container->bound('translator')) {
            $translator = $container->make('translator');
            $key = 'form-builder::form-builder.warnings.acknowledge_required';
            if ($translator->has($key)) {
                $translated = $translator->get($key);
                if (is_string($translated)) {
                    return $translated;
                }
            }
        }

        return 'Please acknowledge the warnings before proceeding.';
    }

    private function extractContextToken(Request $request): string
    {
        $headerToken = $request->header('X-Form-Context-Token');
        if (is_string($headerToken) && trim($headerToken) !== '') {
            return trim($headerToken);
        }

        if (in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            if (! $this->allowLegacyQueryTokenOnSubmit()) {
                return '';
            }

            $queryToken = $request->query('contextToken');
            if (! is_string($queryToken) || trim($queryToken) === '') {
                $queryToken = $request->query('_contextToken', '');
            }

            return is_string($queryToken) ? trim($queryToken) : '';
        }

        $bodyToken = $request->isJson() ? $request->json('contextToken') : $request->post('contextToken');
        if (! is_string($bodyToken) || trim($bodyToken) === '') {
            $bodyToken = $request->isJson() ? $request->json('_contextToken') : $request->post('_contextToken');
        }

        return is_string($bodyToken) ? trim($bodyToken) : '';
    }

    private function allowLegacyQueryTokenOnSubmit(): bool
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return false;
        }

        return $container->make('config')->get('form-builder.security.allow_legacy_query_token_on_submit', false) === true;
    }

    private function assertBoundRecordMatchesToken(ContextTokenPayload $payload): void
    {
        if ($this->record === null) {
            if ($payload->subjectType !== null || $payload->subjectId !== null) {
                throw new InvalidContextTokenException('The form context token is bound to a record and cannot be used without a matching record.');
            }

            return;
        }

        if ($payload->subjectType === null || $payload->subjectType !== $this->record::class) {
            throw new InvalidContextTokenException('The form context token does not match the target record type.');
        }

        if (! $this->record->exists) {
            if ($payload->subjectId !== null) {
                throw new InvalidContextTokenException('The form context token does not match an unsaved record.');
            }

            return;
        }

        if ($payload->subjectId === null) {
            throw new InvalidContextTokenException('The form context token is missing required record binding.');
        }

        $rawKey = $this->record->getKey();
        $currentId = is_int($rawKey) || is_string($rawKey) ? (string) $rawKey : '';
        if ($currentId === '' || ! hash_equals((string) $payload->subjectId, $currentId)) {
            throw new InvalidContextTokenException('The form context token does not match the target record.');
        }
    }

    private function logPostCommitWarning(
        Container $container,
        string $message,
        ContextTokenPayload $payload,
        \Throwable $exception,
        string $reasonCode = 'processing_failed',
        ?string $driverName = null,
        ?string $deferredSubmissionId = null,
        ?string $deferredIdempotencyHash = null,
    ): void {
        try {
            if ($container->bound('log')) {
                $context = [
                    'form_id' => $this->id(),
                    'tenant_id_hash' => $this->hashTenantId($payload->tenantId),
                    'idempotency_key_hash' => hash('sha256', $payload->idempotencyKey),
                    'reason_code' => $reasonCode,
                    'exception' => $exception::class,
                    'code' => $exception->getCode(),
                ];

                if ($driverName !== null && $driverName !== '') {
                    $context['driver'] = $driverName;
                }

                if ($deferredSubmissionId !== null && $deferredSubmissionId !== '') {
                    $context['submission_id'] = $deferredSubmissionId;
                }

                if ($deferredIdempotencyHash !== null && $deferredIdempotencyHash !== '') {
                    $context['deferred_idempotency_hash'] = $deferredIdempotencyHash;
                }

                Log::warning($message, $context);
            }
        } catch (\Throwable) {
            // Logging failure must never override the committed submission outcome.
        }
    }

    private function hashTenantId(int|string|null $tenantId): ?string
    {
        if ($tenantId === null || (string) $tenantId === '') {
            return null;
        }

        return hash('sha256', (string) $tenantId);
    }

    private function findAction(?string $actionName): ?AbstractAction
    {
        if ($actionName === null) {
            return null;
        }

        foreach ($this->actions()->getActions() as $action) {
            if ($action->getName() === $actionName) {
                return $action;
            }
        }

        return null;
    }

    private function tryResolveOwnerKey(Request $request): ?string
    {
        try {
            return ContextSigner::resolveOwnerKey($request);
        } catch (InvalidContextTokenException) {
            return null;
        }
    }

    private function resolveTenantContext(Container $container): TenantContext
    {
        if ($container->bound(TenantContext::class)) {
            return $container->make(TenantContext::class);
        }

        return new TenantContext($container);
    }

    private function resolveSerializer(Container $container): SchemaSerializer
    {
        return $container->make(SchemaSerializer::class);
    }

    private function resolveJsonSchemaExporter(): JsonSchemaExporter
    {
        return $this->resolveContainer()->make(JsonSchemaExporter::class);
    }

    private function optimisticLockMessage(Container $container, OptimisticLockException $exception): string
    {
        if ($container->bound('translator')) {
            $translator = $container->make('translator');
            $key = 'form-builder::form-builder.errors.optimistic_lock';
            if ($translator->has($key)) {
                $translated = $translator->get($key);
                if (is_string($translated)) {
                    return $translated;
                }
            }
        }

        return $exception->getMessage();
    }

    private function idempotencyTtlSeconds(Container $container): int
    {
        if (! $container->bound('config')) {
            return 86400;
        }

        $config = $container->make('config');

        $ttl = $config->get('form-builder.security.idempotency_ttl_seconds', 86400);

        return is_int($ttl) && $ttl > 0 ? $ttl : (is_numeric($ttl) && (int) $ttl > 0 ? (int) $ttl : 86400);
    }

    private function contextTtlMinutes(Container $container): int
    {
        if (! $container->bound('config')) {
            return 240;
        }

        $config = $container->make('config');

        $ttl = $config->get('form-builder.security.context_ttl_minutes', 240);

        return is_int($ttl) && $ttl > 0 ? $ttl : (is_numeric($ttl) && (int) $ttl > 0 ? (int) $ttl : 240);
    }

    private function resolveRepeaterKeyName(Repeater $repeater): ?string
    {
        $relationship = $repeater->getRelationship();
        if ($relationship === null) {
            return null;
        }

        if ($this->record !== null && method_exists($this->record, $relationship)) {
            $relation = $this->record->{$relationship}();
            if ($relation instanceof Relation) {
                return $relation->getRelated()->getKeyName();
            }
        }

        return 'id';
    }

    private function joinPath(?string $prefix, string $segment): string
    {
        if ($prefix === null || $prefix === '') {
            return $segment;
        }

        if ($segment === '') {
            return $prefix;
        }

        return "{$prefix}.{$segment}";
    }

    private function resolveContainer(): Container
    {
        return IlluminateContainer::getInstance();
    }

    /**
     * @param  array<string, mixed>  $originalState
     * @return array{lockedFields: list<string>, original: array<string, mixed>}
     */
    private function resolveReviewLockedState(
        Container $container,
        FormConfig $config,
        ContextTokenPayload $payload,
        SchemaSerializer $serializer,
        array $originalState,
        int|string|null $subjectId,
    ): array {
        if (! $config->reviewsEnabled() || ! $config->locksApprovedOnChangesRequested()) {
            return ['lockedFields' => [], 'original' => $originalState];
        }

        if (! $container->bound(ReviewCommentStore::class)) {
            return ['lockedFields' => [], 'original' => $originalState];
        }

        $handoffDraftId = isset($payload->meta['handoffDraftId']) && is_string($payload->meta['handoffDraftId']) && $payload->meta['handoffDraftId'] !== ''
            ? $payload->meta['handoffDraftId']
            : null;
        $handoffFromOwnerKey = isset($payload->meta['handoffFromOwnerKey']) && is_string($payload->meta['handoffFromOwnerKey']) && $payload->meta['handoffFromOwnerKey'] !== ''
            ? $payload->meta['handoffFromOwnerKey']
            : null;
        $handoffSubjectId = isset($payload->meta['handoffSubjectId']) && is_string($payload->meta['handoffSubjectId']) && $payload->meta['handoffSubjectId'] !== ''
            ? $payload->meta['handoffSubjectId']
            : null;
        $metaActiveDraftId = isset($payload->meta['activeDraftId']) && is_string($payload->meta['activeDraftId']) && $payload->meta['activeDraftId'] !== ''
            ? $payload->meta['activeDraftId']
            : null;

        $activeDraftId = ($this->draftId !== null && $this->draftId !== '')
            ? $this->draftId
            : ($handoffDraftId ?? $metaActiveDraftId);

        if ($activeDraftId !== null) {
            $targetType = 'draft';
            $targetId = $activeDraftId;
        } elseif ($this->record !== null && $this->record->exists && $subjectId !== null) {
            $targetType = 'record';
            $targetId = (string) $subjectId;
        } else {
            return ['lockedFields' => [], 'original' => $originalState];
        }

        $groupedComments = $container->make(ReviewCommentStore::class)->listGrouped(
            formKey: $this->id(),
            targetType: $targetType,
            targetId: $targetId,
            tenantId: $payload->tenantId,
        );

        $lockedFields = ReviewLockEnforcer::resolveLocks($groupedComments, true)['lockedFields'];
        if ($lockedFields === []) {
            return ['lockedFields' => [], 'original' => $originalState];
        }

        $lockOriginal = $originalState;
        if ($targetType === 'draft' && $container->bound(DraftManager::class)) {
            $draftOwner = $handoffFromOwnerKey ?? $payload->ownerKey;
            $draftSubjectId = $handoffDraftId !== null && $targetId === $handoffDraftId && $handoffSubjectId !== null
                ? $handoffSubjectId
                : $subjectId;
            $draftKey = new DraftKey(
                formKey: $this->id(),
                ownerKey: $draftOwner,
                subjectId: $draftSubjectId,
                tenantId: $payload->tenantId,
            );
            $draftRecord = $container->make(DraftManager::class)->driver($config->getDraftDriver())->find($draftKey, $targetId);
            if ($draftRecord !== null) {
                $encryptionContext = FieldEncryption::scopeContext($draftKey->scopeHash());
                $draftValues = $this->hydrateDraftPayload($draftRecord->payload, $draftRecord->version, $encryptionContext);
                $lockOriginal = $serializer->mergeArraysRecursive($originalState, $draftValues);
            }
        }

        return ['lockedFields' => $lockedFields, 'original' => $lockOriginal];
    }

    /**
     * Hydrate prior-stage handoff draft values into `$originalState` so `canEdit(false)` fields
     * preserve server-authoritative values across multi-stage submissions.
     *
     * @param  array{
     *     rawNodes: list<NodeContract>,
     *     nodes: list<NodeContract>,
     *     config: FormConfig,
     *     version: int,
     *     driverFingerprint: string,
     *     prunedPaths: list<string>,
     *     featureGate: FeatureFlagGate|null,
     *     featureScope: mixed,
     * }  $effective
     * @param  array<string, mixed>  $authContext
     * @return array<string, mixed>
     */
    private function loadHandoffDraftValues(
        Container $container,
        FormConfig $config,
        ContextTokenPayload $payload,
        int|string|null $subjectId,
        SchemaSerializer $serializer,
        array $effective,
        array $authContext,
    ): array {
        $handoffDraftId = isset($payload->meta['handoffDraftId']) && is_string($payload->meta['handoffDraftId']) && $payload->meta['handoffDraftId'] !== ''
            ? $payload->meta['handoffDraftId']
            : null;
        $handoffFromOwnerKey = isset($payload->meta['handoffFromOwnerKey']) && is_string($payload->meta['handoffFromOwnerKey']) && $payload->meta['handoffFromOwnerKey'] !== ''
            ? $payload->meta['handoffFromOwnerKey']
            : null;

        if ($handoffDraftId === null || $handoffFromOwnerKey === null || ! $container->bound(DraftManager::class)) {
            return [];
        }

        $handoffSubjectId = isset($payload->meta['handoffSubjectId']) && is_string($payload->meta['handoffSubjectId']) && $payload->meta['handoffSubjectId'] !== ''
            ? $payload->meta['handoffSubjectId']
            : null;

        $draftKey = new DraftKey(
            formKey: $this->id(),
            ownerKey: $handoffFromOwnerKey,
            subjectId: $handoffSubjectId ?? $subjectId,
            tenantId: $payload->tenantId,
        );

        $draftRecord = $container->make(DraftManager::class)->driver($config->getDraftDriver())->find($draftKey, $handoffDraftId);
        if ($draftRecord === null) {
            return [];
        }

        $encryptionContext = FieldEncryption::scopeContext($draftKey->scopeHash());
        $draftValues = $this->hydrateDraftPayload($draftRecord->payload, $draftRecord->version, $encryptionContext);
        $serializer->stripUnauthorizedValuesWithEffective($effective, $authContext, $draftValues);

        return $draftValues;
    }

    private function extractHandoffStage(ContextTokenPayload $payload): ?string
    {
        $stage = $payload->meta['handoffStage'] ?? null;

        return is_string($stage) && trim($stage) !== '' ? trim($stage) : null;
    }

    private function resolveVerifiedContextToken(Request $request, Container $container): ?ContextTokenPayload
    {
        $attr = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if ($attr instanceof ContextTokenPayload) {
            return $attr;
        }

        $rawToken = $this->extractContextToken($request);
        if ($rawToken === '') {
            return null;
        }

        try {
            $expectedTenantId = $this->resolveTenantContext($container)->resolve($request);

            return ContextSigner::verify(
                token: $rawToken,
                request: $request,
                expectedFormKey: $this->id(),
                allowSchemaLoad: true,
                expectedTenantId: $expectedTenantId,
            );
        } catch (InvalidContextTokenException) {
            return null;
        }
    }

    private function markHandoffClaimedIfPresent(
        Container $container,
        ContextTokenPayload $payload,
        ?string $deferredSubmissionId = null,
        ?string $deferredIdempotencyHash = null,
    ): void {
        $handoffId = isset($payload->meta['handoffId']) && is_string($payload->meta['handoffId']) && trim($payload->meta['handoffId']) !== ''
            ? trim($payload->meta['handoffId'])
            : null;
        if ($handoffId === null || ! $container->bound(DraftHandoffStore::class)) {
            return;
        }

        try {
            $container->make(DraftHandoffStore::class)->markClaimed($handoffId, $payload->tenantId);
        } catch (\Throwable $exception) {
            $this->logPostCommitWarning(
                $container,
                'Failed to mark draft handoff claimed after submission.',
                $payload,
                $exception,
                deferredSubmissionId: $deferredSubmissionId,
                deferredIdempotencyHash: $deferredIdempotencyHash,
            );
        }
    }

    /**
     * @return array{linkId: string, expiresAt: int}|null
     */
    private function extractSingleUseGuestLink(ContextTokenPayload $payload): ?array
    {
        $linkId = ContextSigner::extractGuestLinkId($payload->ownerKey);
        if ($linkId === null || ($payload->meta['singleUse'] ?? false) !== true) {
            return null;
        }

        $expiresAt = isset($payload->meta['guestExpiresAt']) && is_int($payload->meta['guestExpiresAt'])
            ? $payload->meta['guestExpiresAt']
            : $payload->expiresAt;

        return [
            'linkId' => $linkId,
            'expiresAt' => $expiresAt,
        ];
    }

    /**
     * @param  array{linkId: string, expiresAt: int}  $singleUseGuestLink
     */
    private function claimSingleUseGuestLinkOrFail(
        Container $container,
        ContextTokenPayload $payload,
        array $singleUseGuestLink,
    ): void {
        $claimed = ContextSigner::consumeGuestLink(
            formKey: $this->id(),
            linkId: $singleUseGuestLink['linkId'],
            expiresAt: $singleUseGuestLink['expiresAt'],
            tenantId: $payload->tenantId,
        );

        if (! $claimed) {
            throw new FormBuilderException(
                message: $this->translatedError($container, 'form-builder::form-builder.errors.guest_link_consumed', [], 'This guest link has already been used.'),
                errorCode: 'guest_link_consumed',
                statusCode: 410,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $authContext
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $input
     */
    private function enforceTimerForSubmit(
        Container $container,
        FormConfig $config,
        ContextTokenPayload $payload,
        Request $request,
        array &$authContext,
        array $nodes,
        array &$input,
    ): ?FormTimedSession {
        if (! $container->bound(TimerService::class)) {
            return null;
        }

        $timerService = $container->make(TimerService::class);
        $tenantId = TenantContext::normalize($payload->tenantId);
        $sessionRef = TimerService::sessionRefFromOwnerKey($payload->ownerKey);
        $runKey = $payload->attemptId ?? $payload->idempotencyKey;
        $startScopeRaw = $request->attributes->get(EnforceFormTimers::TIMER_START_ATTRIBUTE)
            ?? $request->header(EnforceFormTimers::TIMER_START_HEADER);
        $startScope = is_string($startScopeRaw) && trim($startScopeRaw) !== '' ? trim($startScopeRaw) : null;

        /** @var array<string, array{fields: list<string>, config: StepTimerConfig}> $timedSteps */
        $timedSteps = [];
        $this->collectTimedStepFields($nodes, null, $timedSteps);

        $timerConfig = $config->getTimerConfig();
        if ($timedSteps !== []) {
            if ($startScope !== null && str_starts_with($startScope, 'step:')) {
                $requestedStep = substr($startScope, 5);
                if (isset($timedSteps[$requestedStep]) && $timerConfig?->startOn === TimerStart::FirstInteraction) {
                    $timerService->start(
                        formKey: $this->id(),
                        formVersion: $payload->version,
                        sessionRef: $sessionRef,
                        runKey: $runKey,
                        scope: $startScope,
                        durationSeconds: $timedSteps[$requestedStep]['config']->durationSeconds,
                        timerConfig: $timedSteps[$requestedStep]['config'],
                        tenantId: $tenantId,
                        quizAttemptId: $payload->attemptId,
                    );
                }
            }

            $stepScopes = array_map(static fn (string $stepName): string => "step:{$stepName}", array_keys($timedSteps));
            $stepQuery = FormTimedSession::query()
                ->where('form_key', $this->id())
                ->where('session_ref', $sessionRef)
                ->where('run_key', $runKey)
                ->whereIn('scope', $stepScopes)
                ->whereIn('status', [TimerStatus::Committed->value, TimerStatus::Expired->value, TimerStatus::Running->value]);

            if ($tenantId !== null) {
                $stepQuery->where('tenant_id', $tenantId);
            } else {
                $stepQuery->whereNull('tenant_id');
            }

            $rawDefaultGrace = $container->bound('config')
                ? $container->make('config')->get('form-builder.timers.grace_seconds', 30)
                : 30;
            $fallbackGrace = $timerConfig !== null
                ? $timerConfig->graceSeconds()
                : (is_int($rawDefaultGrace) && $rawDefaultGrace >= 0 ? $rawDefaultGrace : 30);
            $stepCheckNow = CarbonImmutable::now('UTC');

            /** @var FormTimedSession $stepSession */
            foreach ($stepQuery->get() as $stepSession) {
                $stepName = str_starts_with($stepSession->scope, 'step:')
                    ? substr($stepSession->scope, 5)
                    : $stepSession->scope;
                if (! isset($timedSteps[$stepName])) {
                    continue;
                }

                if ($stepSession->status === TimerStatus::Running->value) {
                    $stepGrace = max(0, $timedSteps[$stepName]['config']->grace ?? $fallbackGrace);
                    if ($stepSession->deadline_at === null || ! $stepCheckNow->greaterThan($stepSession->deadline_at->addSeconds($stepGrace))) {
                        continue;
                    }

                    if (! $timerService->expireIfOverdue($stepSession, $stepGrace, $stepCheckNow)) {
                        $stepSession->refresh();
                        if (! in_array($stepSession->status, [TimerStatus::Committed->value, TimerStatus::Expired->value], true)) {
                            continue;
                        }
                    }
                }

                $input = $timerService->applyLockedStepValues(
                    session: $stepSession,
                    values: $input,
                    stepFields: $timedSteps[$stepName]['fields'],
                );
            }
        }

        if ($timerConfig === null) {
            return null;
        }

        $query = FormTimedSession::query()
            ->where('form_key', $this->id())
            ->where('session_ref', $sessionRef)
            ->where('run_key', $runKey)
            ->where('scope', 'form');

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        } else {
            $query->whereNull('tenant_id');
        }

        /** @var FormTimedSession|null $session */
        $session = $query->first();

        if (! $session instanceof FormTimedSession && $timerConfig->startOn === TimerStart::FirstInteraction && $startScope === 'form') {
            $session = $timerService->start(
                formKey: $this->id(),
                formVersion: $payload->version,
                sessionRef: $sessionRef,
                runKey: $runKey,
                scope: 'form',
                durationSeconds: $timerConfig->durationSeconds,
                timerConfig: $timerConfig,
                tenantId: $tenantId,
                quizAttemptId: $payload->attemptId,
            );
        }

        if (! $session instanceof FormTimedSession) {
            if ($timerConfig->onExpire === TimerExpiry::WarnOnly) {
                return null;
            }

            throw new FormBuilderException(
                message: $timerConfig->onExpire === TimerExpiry::Lock
                    ? 'This timed form is locked because no active timer session exists.'
                    : 'An active timer session is required to submit this timed form.',
                errorCode: $timerConfig->onExpire === TimerExpiry::Lock
                    ? FormErrorCode::TimerLocked->value
                    : FormErrorCode::TimerExpired->value,
                statusCode: $timerConfig->onExpire === TimerExpiry::Lock ? 423 : 409,
            );
        }

        if ($session->status === TimerStatus::Submitted->value) {
            throw new FormBuilderException(
                message: 'This timed form has already been submitted.',
                errorCode: FormErrorCode::TimerExpired->value,
                statusCode: 409,
            );
        }

        $hasExplicitLockWindow = $timerConfig->lockSubmitWindowSeconds !== null
            || ($container->bound('config') && is_int($container->make('config')->get('form-builder.timers.lock_submit_window_seconds')));

        $inLockSubmitWindow = false;
        if ($timerConfig->onExpire === TimerExpiry::Lock && $hasExplicitLockWindow && $session->deadline_at !== null) {
            $lockWindowSeconds = $timerConfig->lockSubmitWindowSeconds;
            if ($lockWindowSeconds === null && $container->bound('config')) {
                $rawLockWindow = $container->make('config')->get('form-builder.timers.lock_submit_window_seconds');
                if (is_int($rawLockWindow) && $rawLockWindow >= 0) {
                    $lockWindowSeconds = $rawLockWindow;
                }
            }

            if ($lockWindowSeconds !== null && $lockWindowSeconds >= 0) {
                $inLockSubmitWindow = CarbonImmutable::now('UTC')->lessThanOrEqualTo(
                    $session->deadline_at->utc()->addSeconds($lockWindowSeconds),
                );
            }
        }

        if ($session->status === TimerStatus::Expired->value && $timerConfig->onExpire !== TimerExpiry::WarnOnly && ! $inLockSubmitWindow) {
            if ($timerConfig->onExpire === TimerExpiry::Lock) {
                throw new FormBuilderException(
                    message: 'This timed form is locked because the time limit has expired.',
                    errorCode: FormErrorCode::TimerLocked->value,
                    statusCode: 423,
                );
            }

            throw new FormBuilderException(
                message: 'The time limit for this form has expired.',
                errorCode: FormErrorCode::TimerExpired->value,
                statusCode: 409,
            );
        }

        $rawAutoSubmitId = $request->attributes->get(EnforceFormTimers::TIMER_EXPIRED_ATTRIBUTE)
            ?? $request->header(EnforceFormTimers::TIMER_EXPIRED_HEADER);
        $autoSubmitTimerId = is_string($rawAutoSubmitId) && trim($rawAutoSubmitId) !== ''
            ? trim($rawAutoSubmitId)
            : null;

        $effectiveTimerConfig = ($timerConfig->onExpire === TimerExpiry::Lock && ! $hasExplicitLockWindow)
            ? new TimerConfig(
                minutes: $timerConfig->minutes,
                startOn: $timerConfig->startOn,
                onExpire: TimerExpiry::AutoSubmit,
                grace: $timerConfig->graceSeconds(),
                warnAt: $timerConfig->warnAt,
                essential: true,
                lockSubmitWindowSeconds: 0,
            )
            : $timerConfig;

        try {
            $decision = $timerService->assertSubmitAllowed(
                session: $session,
                timerConfig: $effectiveTimerConfig,
                autoSubmitTimerId: $autoSubmitTimerId,
            );
        } catch (FormBuilderException $exception) {
            if ($timerConfig->onExpire === TimerExpiry::Lock && $exception->errorCode === FormErrorCode::TimerExpired->value) {
                throw new FormBuilderException(
                    message: 'This timed form is locked because the time limit has expired.',
                    errorCode: FormErrorCode::TimerLocked->value,
                    statusCode: 423,
                    previous: $exception,
                );
            }

            throw $exception;
        }

        $finalizedFromAutosave = $decision['mode'] === 'late_autosave';
        $autoSubmitted = $finalizedFromAutosave
            || ($decision['mode'] === 'auto_submit' && in_array($timerConfig->onExpire, [TimerExpiry::AutoSubmit, TimerExpiry::Lock], true));
        if ($autoSubmitted) {
            $authContext['timer_auto_submit'] = true;
        }

        $this->lastTimerMeta = [
            'session_id' => $session->id,
            'auto_submitted' => $autoSubmitted,
            'late' => $decision['expired'],
            'finalized_from_autosave' => $finalizedFromAutosave,
        ];

        return $session;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, array{fields: list<string>, config: StepTimerConfig}>  $timedSteps
     */
    private function collectTimedStepFields(array $nodes, ?string $prefix, array &$timedSteps): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Step) {
                $stepTimerConfig = $node->getTimeLimit();
                if ($stepTimerConfig === null) {
                    continue;
                }

                /** @var list<string> $fields */
                $fields = [];
                $stepPrefix = $node->getPrefix();
                $nextPrefix = $stepPrefix !== null && $stepPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $stepPrefix)
                    : $prefix;
                $this->collectFieldPathsForStep($node->getChildren(), $nextPrefix, $fields);
                $timedSteps[$node->getName()] = [
                    'fields' => array_values(array_unique($fields)),
                    'config' => $stepTimerConfig,
                ];

                continue;
            }

            if ($node instanceof ContainerContract) {
                $containerPrefix = $node->getPrefix();
                $nextPrefix = $containerPrefix !== null && $containerPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $containerPrefix)
                    : $prefix;
                $this->collectTimedStepFields($node->getChildren(), $nextPrefix, $timedSteps);
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  list<string>  $paths
     */
    private function collectFieldPathsForStep(array $nodes, ?string $prefix, array &$paths): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Repeater || $node instanceof BlockBuilder) {
                $paths[] = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());

                continue;
            }

            if ($node instanceof ContainerContract) {
                $containerPrefix = $node->getPrefix();
                $nextPrefix = $containerPrefix !== null && $containerPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $containerPrefix)
                    : $prefix;
                $this->collectFieldPathsForStep($node->getChildren(), $nextPrefix, $paths);

                continue;
            }

            if ($node instanceof FieldContract) {
                $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                if ($path !== '') {
                    $paths[] = $path;
                }
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $validated
     * @param  array<string, array<string, string>>  $clientHoldTokens
     */
    private function claimCapacityForSubmission(
        Container $container,
        array $nodes,
        array $validated,
        ContextTokenPayload $payload,
        bool $waitlistAcknowledged = false,
        array $clientHoldTokens = [],
    ): void {
        if (! $container->bound(CapacityService::class)) {
            return;
        }

        $capacityService = $container->make(CapacityService::class);
        $tenantId = TenantContext::normalize($payload->tenantId);

        /** @var list<array{field: AbstractOptionField, fieldPath: string, pool: PoolKey, value: string|int, valueStr: string, quantity: int, holdToken: string|null, claimant: ClaimantRef, poolId: int|null}> $entries */
        $entries = [];
        /** @var list<array{field: AbstractOptionField, fieldPath: string, selectedValues: list<string|int>, quantity: int, holdTokensByValue: array<string, string>, claimant: ClaimantRef}> $fieldSpecs */
        $fieldSpecs = [];

        $this->collectCapacityFieldSpecs(
            $nodes,
            null,
            $validated,
            $capacityService,
            $payload,
            $tenantId,
            $clientHoldTokens,
            $fieldSpecs,
        );

        if ($fieldSpecs === []) {
            return;
        }

        /** @var array<string, list<CapacityClaim>> $confirmedByField */
        $confirmedByField = [];
        /** @var array<string, list<CapacityClaim>> $waitlistedByField */
        $waitlistedByField = [];
        $store = $capacityService->store();

        if ($store instanceof DatabaseCapacityStore) {
            $hasWaitlistField = false;
            /** @var array<string, string> $scopeHashes */
            $scopeHashes = [];

            foreach ($fieldSpecs as $spec) {
                $pool = $capacityService->poolKeyForField($spec['field'], $this->id(), $spec['fieldPath'], $tenantId);
                $capacities = $capacityService->resolveCapacities($spec['field'], $this->id(), $spec['fieldPath'], $tenantId, $validated);
                if ($capacities !== []) {
                    $store->syncCapacities($pool, $capacities);
                }

                if ($spec['field']->getWhenFullBehavior() === FullBehavior::Waitlist) {
                    $hasWaitlistField = true;
                }

                /** @var array<string, true> $seen */
                $seen = [];
                foreach ($spec['selectedValues'] as $val) {
                    $valStr = (string) $val;
                    if (isset($seen[$valStr]) || ! array_key_exists($valStr, $capacities) || $capacities[$valStr] === null) {
                        continue;
                    }
                    $seen[$valStr] = true;
                    $hash = $pool->scopeHash($valStr);
                    $scopeHashes[$hash] = $hash;
                    $entries[] = [
                        'field' => $spec['field'],
                        'fieldPath' => $spec['fieldPath'],
                        'pool' => $pool,
                        'value' => $val,
                        'valueStr' => $valStr,
                        'quantity' => $spec['quantity'],
                        'holdToken' => $spec['holdTokensByValue'][$valStr] ?? null,
                        'claimant' => $spec['claimant'],
                        'poolId' => null,
                    ];
                }
            }

            if ($entries === []) {
                return;
            }

            /** @var array<string, int> $poolIdByHash */
            $poolIdByHash = [];
            foreach (FormCapacityPool::query()->whereIn('scope_hash', array_values($scopeHashes))->get(['id', 'scope_hash']) as $poolRow) {
                $poolIdByHash[(string) $poolRow->scope_hash] = (int) $poolRow->id;
            }

            foreach ($entries as $idx => $entry) {
                $entries[$idx]['poolId'] = $poolIdByHash[$entry['pool']->scopeHash($entry['valueStr'])] ?? null;
            }

            usort(
                $entries,
                static function (array $a, array $b): int {
                    $idCmp = ($a['poolId'] ?? PHP_INT_MAX) <=> ($b['poolId'] ?? PHP_INT_MAX);
                    if ($idCmp !== 0) {
                        return $idCmp;
                    }

                    $poolCmp = strcmp($a['pool']->key, $b['pool']->key);

                    return $poolCmp !== 0 ? $poolCmp : strcmp($a['valueStr'], $b['valueStr']);
                },
            );

            $uniqueFieldPaths = array_values(array_unique(array_column($entries, 'fieldPath')));
            $batchClaimant = count($uniqueFieldPaths) === 1
                ? $entries[0]['claimant']
                : ClaimantRef::forSession($payload->ownerKey, $payload->idempotencyKey, 'form');

            /** @var list<array{pool: PoolKey, value: string|int, quantity: int, holdToken: ?string}> $batch */
            $batch = [];
            /** @var array<string, list<string>> $fieldPathsByPoolValue */
            $fieldPathsByPoolValue = [];

            foreach ($entries as $entry) {
                $batch[] = [
                    'pool' => $entry['pool'],
                    'value' => $entry['value'],
                    'quantity' => $entry['quantity'],
                    'holdToken' => $entry['holdToken'],
                ];
                $fieldPathsByPoolValue[$entry['pool']->key."\0".$entry['valueStr']][] = $entry['fieldPath'];
            }

            try {
                $claims = $store->confirmMany($batch, $batchClaimant);
                foreach ($claims as $claim) {
                    $mapKey = $claim->poolKey."\0".$claim->optionValue;
                    $targetField = isset($fieldPathsByPoolValue[$mapKey]) && $fieldPathsByPoolValue[$mapKey] !== []
                        ? array_shift($fieldPathsByPoolValue[$mapKey])
                        : 'form';
                    $confirmedByField[$targetField][] = $claim;
                }
            } catch (CapacityExhaustedException $exception) {
                if (! $hasWaitlistField) {
                    throw $exception;
                }

                // Laravel's nested transaction savepoint rolled back partial confirmMany() writes;
                // retry entry-by-entry in ascending pool_id order with waitlist fallback.
                foreach ($entries as $entry) {
                    $res = $capacityService->claimForField(
                        field: $entry['field'],
                        formKey: $this->id(),
                        fieldPath: $entry['fieldPath'],
                        selectedValues: [$entry['value']],
                        quantity: $entry['quantity'],
                        claimant: $entry['claimant'],
                        waitlistAcknowledged: $waitlistAcknowledged,
                        holdTokensByValue: $entry['holdToken'] !== null ? [$entry['valueStr'] => $entry['holdToken']] : [],
                        tenantId: $tenantId,
                    );

                    foreach ($res['confirmed'] as $claim) {
                        $confirmedByField[$entry['fieldPath']][] = $claim;
                    }
                    foreach ($res['waitlisted'] as $claim) {
                        $waitlistedByField[$entry['fieldPath']][] = $claim;
                    }
                }
            }
        } else {
            foreach ($fieldSpecs as $spec) {
                $result = $capacityService->claimForField(
                    field: $spec['field'],
                    formKey: $this->id(),
                    fieldPath: $spec['fieldPath'],
                    selectedValues: $spec['selectedValues'],
                    quantity: $spec['quantity'],
                    claimant: $spec['claimant'],
                    waitlistAcknowledged: $waitlistAcknowledged,
                    holdTokensByValue: $spec['holdTokensByValue'],
                    tenantId: $tenantId,
                );

                if ($result['confirmed'] !== []) {
                    $confirmedByField[$spec['fieldPath']] = $result['confirmed'];
                }
                if ($result['waitlisted'] !== []) {
                    $waitlistedByField[$spec['fieldPath']] = $result['waitlisted'];
                }
            }
        }

        if ($confirmedByField !== [] || $waitlistedByField !== []) {
            $this->lastCapacityResult = new CapacityResult($confirmedByField, $waitlistedByField);
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $validated
     * @param  array<string, array<string, string>>  $clientHoldTokens
     * @param  list<array{field: AbstractOptionField, fieldPath: string, selectedValues: list<string|int>, quantity: int, holdTokensByValue: array<string, string>, claimant: ClaimantRef}>  $fieldSpecs
     */
    private function collectCapacityFieldSpecs(
        array $nodes,
        ?string $prefix,
        array $validated,
        CapacityService $service,
        ContextTokenPayload $payload,
        ?string $tenantId,
        array $clientHoldTokens,
        array &$fieldSpecs,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $containerPrefix = $node->getPrefix();
                $nextPrefix = $containerPrefix !== null && $containerPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $containerPrefix)
                    : $prefix;
                $this->collectCapacityFieldSpecs($node->getChildren(), $nextPrefix, $validated, $service, $payload, $tenantId, $clientHoldTokens, $fieldSpecs);

                continue;
            }

            if (! $node instanceof AbstractOptionField || ! $node->hasCapacity()) {
                continue;
            }

            $fieldPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            $raw = PathResolver::get($validated, $fieldPath);
            if ($raw === null || $raw === '' || $raw === []) {
                continue;
            }

            /** @var list<string|int> $selectedValues */
            $selectedValues = [];
            foreach (is_array($raw) ? $raw : [$raw] as $entry) {
                if (is_string($entry) || is_int($entry)) {
                    $selectedValues[] = $entry;
                }
            }
            if ($selectedValues === []) {
                continue;
            }

            $quantity = 1;
            $quantityConfig = $node->getQuantityFrom();
            if ($quantityConfig !== null) {
                $rawQty = PathResolver::get($validated, $quantityConfig['field']);
                if (is_int($rawQty) || is_float($rawQty) || (is_string($rawQty) && is_numeric($rawQty))) {
                    $quantity = max(1, min($quantityConfig['max'], (int) $rawQty));
                }
            }

            $claimant = ClaimantRef::forSession($payload->ownerKey, $payload->idempotencyKey, $fieldPath);
            $holdTokensByValue = $this->resolveHoldTokensForField(
                service: $service,
                fieldPath: $fieldPath,
                claimant: $claimant,
                tenantId: $tenantId,
                clientHoldTokens: $clientHoldTokens,
            );

            $fieldSpecs[] = [
                'field' => $node,
                'fieldPath' => $fieldPath,
                'selectedValues' => $selectedValues,
                'quantity' => $quantity,
                'holdTokensByValue' => $holdTokensByValue,
                'claimant' => $claimant,
            ];
        }
    }

    /**
     * @param  array<string, array<string, string>>  $clientHoldTokens
     * @return array<string, string>
     */
    private function resolveHoldTokensForField(
        CapacityService $service,
        string $fieldPath,
        ClaimantRef $claimant,
        ?string $tenantId,
        array $clientHoldTokens,
    ): array {
        if (! $service->store() instanceof DatabaseCapacityStore) {
            return [];
        }

        /** @var array<string, string> $resolved */
        $resolved = [];
        $activeQuery = FormCapacityClaim::query()
            ->where('claimant_ref', $claimant->ref)
            ->where('status', 'held')
            ->whereNotNull('active')
            ->whereNotNull('hold_token')
            ->where('expires_at', '>', CarbonImmutable::now('UTC'));

        if ($tenantId !== null) {
            $activeQuery->where('tenant_id', $tenantId);
        } else {
            $activeQuery->whereNull('tenant_id');
        }

        /** @var array<string, string> $ownedByValue */
        $ownedByValue = [];
        foreach ($activeQuery->get(['option_value', 'hold_token']) as $holdRow) {
            if (is_string($holdRow->hold_token) && $holdRow->hold_token !== '') {
                $ownedByValue[(string) $holdRow->option_value] = $holdRow->hold_token;
            }
        }

        foreach ($clientHoldTokens[$fieldPath] ?? [] as $optionValue => $candidateToken) {
            $optKey = (string) $optionValue;
            if (isset($ownedByValue[$optKey]) && hash_equals($ownedByValue[$optKey], $candidateToken)) {
                $resolved[$optKey] = $candidateToken;
            }
        }

        foreach ($ownedByValue as $optionValue => $ownedToken) {
            if (! isset($resolved[$optionValue])) {
                $resolved[$optionValue] = $ownedToken;
            }
        }

        return $resolved;
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function extractCapacityHoldTokens(Request $request): array
    {
        $raw = $request->input('_capacity_holds');
        if (! is_array($raw)) {
            $header = $request->header('X-Form-Capacity-Holds');
            if (is_string($header) && trim($header) !== '') {
                $decoded = json_decode($header, true);
                $raw = is_array($decoded) ? $decoded : [];
            } else {
                $raw = [];
            }
        }

        /** @var array<string, array<string, string>> $normalized */
        $normalized = [];
        foreach ($raw as $fieldPath => $entries) {
            if (! is_string($fieldPath) || $fieldPath === '' || ! is_array($entries)) {
                continue;
            }

            foreach ($entries as $optionValue => $token) {
                if (is_string($token) && trim($token) !== '') {
                    $normalized[$fieldPath][(string) $optionValue] = trim($token);
                }
            }
        }

        return $normalized;
    }

    private function lockQuizAttemptForSubmission(ContextTokenPayload $payload): ?FormQuizAttempt
    {
        if ($payload->attemptId === null) {
            return null;
        }

        $tenantId = TenantContext::normalize($payload->tenantId);
        $query = FormQuizAttempt::query()
            ->whereKey($payload->attemptId)
            ->where('form_key', $this->id());

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        } else {
            $query->whereNull('tenant_id');
        }

        /** @var FormQuizAttempt|null $attempt */
        $attempt = $query->lockForUpdate()->first();

        return $attempt;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $authContext
     */
    private function gradeQuizForSubmission(
        Container $container,
        FormConfig $config,
        array $nodes,
        array &$validated,
        ContextTokenPayload $payload,
        array $authContext,
        ?string $submissionId = null,
        ?FormQuizAttempt $lockedAttempt = null,
    ): void {
        $quizConfig = $config->getQuizConfig();
        if ($quizConfig === null || ! $container->bound(QuizService::class) || $payload->attemptId === null) {
            return;
        }

        $attempt = $lockedAttempt ?? $this->lockQuizAttemptForSubmission($payload);
        if (! $attempt instanceof FormQuizAttempt || $attempt->status !== 'in_progress') {
            return;
        }

        $quizService = $container->make(QuizService::class);
        $lockedValues = $quizService->applyLockedAnswers($attempt, $validated);
        $validated = $lockedValues;
        /** @var array<string, QuestionKey> $keysByPath */
        $keysByPath = [];
        /** @var array<string, array{label: string, section: string|null, sectionLabel: string|null, kind: string, yourAnswerLabels: list<string>, correctAnswerLabels: list<string>}> $metaByPath */
        $metaByPath = [];
        $this->collectQuizKeys($nodes, null, $keysByPath, $metaByPath);

        $externalKeys = $quizService->resolveExternalKeys(
            config: $quizConfig,
            formKey: $this->id(),
            attempt: $attempt,
            tenantId: TenantContext::normalize($payload->tenantId),
            context: $authContext,
        );
        foreach ($externalKeys as $path => $key) {
            $keysByPath[$path] = $key;
        }

        $this->lastQuizResult = $quizService->gradeAttempt(
            attempt: $attempt,
            config: $quizConfig,
            values: $lockedValues,
            keysByPath: $keysByPath,
            metaByPath: $metaByPath,
            submissionId: $submissionId ?? $this->lastStoredSubmission?->id,
        );
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, QuestionKey>  $keysByPath
     * @param  array<string, array{label: string, section: string|null, sectionLabel: string|null, kind: string, yourAnswerLabels: list<string>, correctAnswerLabels: list<string>}>  $metaByPath
     */
    private function collectQuizKeys(
        array $nodes,
        ?string $prefix,
        array &$keysByPath,
        array &$metaByPath,
        ?string $section = null,
        ?string $sectionLabel = null,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $containerPrefix = $node->getPrefix();
                $nextPrefix = $containerPrefix !== null && $containerPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $containerPrefix)
                    : $prefix;
                $nextSection = $section;
                $nextSectionLabel = $sectionLabel;
                if ($node instanceof Section || $node instanceof Step || $node instanceof QuestionPool) {
                    $nextSection = $node->getName() !== '' ? $node->getName() : $section;
                    $nextSectionLabel = $node->getLabel() ?? $nextSection;
                }
                $this->collectQuizKeys($node->getChildren(), $nextPrefix, $keysByPath, $metaByPath, $nextSection, $nextSectionLabel);

                continue;
            }

            if (! $node instanceof AbstractField) {
                continue;
            }

            $key = null;
            $kind = 'single';

            if ($node instanceof AbstractOptionField) {
                $isMulti = $node instanceof CheckboxGroup
                    || $node instanceof MultiSelect
                    || ($node instanceof TreeSelect && $node->isMultiple());
                $kind = match (true) {
                    $isMulti => 'multi',
                    $node instanceof RankingField => 'ranking',
                    default => 'single',
                };

                if (! $node->hasCorrectAnswer()) {
                    $correctOptions = $node->getCorrectOptionValues();
                    if ($correctOptions !== []) {
                        $override = $isMulti ? $correctOptions : $correctOptions[0];
                        $key = $node->toQuestionKey($override, useOverride: true);
                    } else {
                        $key = $node->toQuestionKey();
                    }
                } else {
                    $key = $node->toQuestionKey();
                }
            } elseif ($node instanceof MatrixField) {
                $kind = 'matrix';
                $key = $node->toQuestionKey();
            } elseif (method_exists($node, 'toQuestionKey')) {
                $resolvedKey = $node->toQuestionKey();
                if ($resolvedKey instanceof QuestionKey) {
                    $key = $resolvedKey;
                }
            }

            if ($key instanceof QuestionKey) {
                $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $label = $node->getLabel();
                $keysByPath[$path] = $key;
                $metaByPath[$path] = [
                    'label' => $label !== '' ? $label : $path,
                    'section' => $section ?? $prefix,
                    'sectionLabel' => $sectionLabel,
                    'kind' => $kind,
                    'yourAnswerLabels' => [],
                    'correctAnswerLabels' => [],
                ];
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return array<string, list<string|int>>
     */
    private function computePresentedOrder(
        array $nodes,
        int $seed,
        RandomizerService $randomizer,
        QuestionPoolDrawer $drawer,
        ?string $prefix = null,
    ): array {
        $order = [];
        foreach ($nodes as $node) {
            if ($node instanceof QuestionPool) {
                $drawn = $drawer->draw($node, $seed);
                $order[CapabilityAllowlistCollector::joinPath($prefix, $node->getName())] = $drawer->extractPaths($drawn);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $containerPrefix = $node->getPrefix();
                $nextPrefix = $containerPrefix !== null && $containerPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $containerPrefix)
                    : $prefix;
                foreach ($this->computePresentedOrder($node->getChildren(), $seed, $randomizer, $drawer, $nextPrefix) as $k => $v) {
                    $order[$k] = $v;
                }

                continue;
            }

            if ($node instanceof AbstractOptionField && $node->shouldShuffleOptions() && $node->getOptionProvider() === null) {
                $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $options = $node->getOptions();
                $pinnedIndices = $node->getAutoPinnedOptionIndices();
                $shuffled = $randomizer->shuffleWithPins($options, $path, 'options', $seed, $pinnedIndices);
                $order[$path] = array_map(static fn ($opt): string|int => $opt->value, $shuffled);
            }
        }

        return $order;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, array<string, mixed>>  $metadata
     */
    private function collectReportingMetadata(array $nodes, ?string $prefix, array &$metadata): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $containerPrefix = $node->getPrefix();
                $nextPrefix = $containerPrefix !== null && $containerPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $containerPrefix)
                    : $prefix;
                $this->collectReportingMetadata($node->getChildren(), $nextPrefix, $metadata);

                continue;
            }

            if ($node instanceof AbstractOptionField && $node->getReportingMeta() !== null) {
                $metadata[CapabilityAllowlistCollector::joinPath($prefix, $node->getName())] = $node->getReportingMeta()->toArray();

                continue;
            }

            if ($node instanceof MatrixField) {
                $baseMeta = $node->getReportingMeta();
                if ($baseMeta === null) {
                    continue;
                }

                $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $metadata[$path] = $baseMeta->toArray();

                $serialized = $node->toArray();
                $serializedProps = $serialized['props'] ?? null;
                $rows = is_array($serializedProps) && isset($serializedProps['rows']) && is_array($serializedProps['rows'])
                    ? $serializedProps['rows']
                    : [];

                foreach ($rows as $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    $rowKey = $row['key'] ?? ($row['_rowKey'] ?? null);
                    if (! is_string($rowKey) || $rowKey === '') {
                        continue;
                    }

                    $rowConstruct = isset($row['construct']) && is_string($row['construct']) && $row['construct'] !== ''
                        ? $row['construct']
                        : null;
                    $rowReverse = isset($row['reverseScored']) && is_bool($row['reverseScored'])
                        ? $row['reverseScored']
                        : null;

                    if ($rowConstruct === null && $rowReverse === null) {
                        continue;
                    }

                    $rowMeta = $baseMeta;
                    if ($rowConstruct !== null) {
                        $rowMeta = $rowMeta->withConstruct($rowConstruct);
                    }
                    if ($rowReverse !== null) {
                        $rowMeta = $rowMeta->withReverseScored($rowReverse);
                    }

                    $metadata["{$path}.{$rowKey}"] = $rowMeta->toArray();
                }
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $persistable
     */
    private function renderAnnotationsBeforePromotion(
        Container $container,
        array $nodes,
        array &$persistable,
        ContextTokenPayload $payload,
        ?FormTransactionManager $transactions = null,
        ?string $dataPrefix = null,
        ?string $trackingPrefix = null,
    ): void {
        $tempUploads = $container->bound(TempUploadStore::class)
            ? $container->make(TempUploadStore::class)
            : null;
        $renderer = $container->bound(AnnotationRenderer::class)
            ? $container->make(AnnotationRenderer::class)
            : new AnnotationRenderer($container);

        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($dataPrefix, $node->getName());
                $containerTracking = $this->joinPath($trackingPrefix, $node->getName());
                $items = PathResolver::get($persistable, $containerPath);
                if (! is_array($items)) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                foreach ($items as $index => $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $blockType = $item[$typeKey] ?? null;
                    if (! is_string($blockType)) {
                        continue;
                    }

                    $block = $node->getBlock($blockType);
                    if ($block === null) {
                        continue;
                    }

                    $itemData = $item[$dataKey] ?? null;
                    if (! is_array($itemData)) {
                        continue;
                    }

                    /** @var array<string, mixed> $itemData */
                    $this->renderAnnotationsBeforePromotion(
                        container: $container,
                        nodes: $block->getSchema(),
                        persistable: $itemData,
                        payload: $payload,
                        transactions: $transactions,
                        dataPrefix: null,
                        trackingPrefix: "{$containerTracking}.{$blockType}.{$dataKey}",
                    );
                    $item[$dataKey] = $itemData;
                    $items[$index] = $item;
                }

                PathResolver::set($persistable, $containerPath, $items);

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $this->joinPath($dataPrefix, $node->getName());
                $containerTracking = $this->joinPath($trackingPrefix, $node->getName());
                $rows = PathResolver::get($persistable, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $repeaterNodes = [...$node->getChildren(), ...$node->getPivotSchema()];
                foreach ($rows as $index => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $row */
                    $this->renderAnnotationsBeforePromotion(
                        container: $container,
                        nodes: $repeaterNodes,
                        persistable: $row,
                        payload: $payload,
                        transactions: $transactions,
                        dataPrefix: null,
                        trackingPrefix: $containerTracking,
                    );
                    $rows[$index] = $row;
                }

                PathResolver::set($persistable, $containerPath, $rows);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $containerPrefix = $node->getPrefix();
                $nextDataPrefix = $containerPrefix !== null && $containerPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($dataPrefix, $containerPrefix)
                    : $dataPrefix;
                $nextTrackingPrefix = $containerPrefix !== null && $containerPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($trackingPrefix, $containerPrefix)
                    : $trackingPrefix;
                $this->renderAnnotationsBeforePromotion(
                    $container,
                    $node->getChildren(),
                    $persistable,
                    $payload,
                    $transactions,
                    $nextDataPrefix,
                    $nextTrackingPrefix,
                );

                continue;
            }

            if (! $node instanceof ImageUpload) {
                continue;
            }

            $annotationConfig = $node->getAnnotationConfig();
            if ($annotationConfig === null) {
                continue;
            }

            $dataPath = CapabilityAllowlistCollector::joinPath($dataPrefix, $node->getName());
            $trackingPath = CapabilityAllowlistCollector::joinPath($trackingPrefix, $node->getName());
            $value = PathResolver::get($persistable, $dataPath);

            if ($node->isMultiple() && is_array($value) && array_is_list($value)) {
                $updatedList = $value;
                foreach ($value as $idx => $entry) {
                    $updatedList[$idx] = $this->renderSingleAnnotationValue(
                        entry: $entry,
                        tempUploads: $tempUploads,
                        renderer: $renderer,
                        payload: $payload,
                        trackingPath: $trackingPath,
                        redactOriginal: $annotationConfig['redactOriginal'],
                        transactions: $transactions,
                    );
                }
                PathResolver::set($persistable, $dataPath, $updatedList);

                continue;
            }

            $rendered = $this->renderSingleAnnotationValue(
                entry: $value,
                tempUploads: $tempUploads,
                renderer: $renderer,
                payload: $payload,
                trackingPath: $trackingPath,
                redactOriginal: $annotationConfig['redactOriginal'],
                transactions: $transactions,
            );
            if ($rendered !== $value) {
                PathResolver::set($persistable, $dataPath, $rendered);
            }
        }
    }

    private function renderSingleAnnotationValue(
        mixed $entry,
        ?TempUploadStore $tempUploads,
        AnnotationRenderer $renderer,
        ContextTokenPayload $payload,
        string $trackingPath,
        bool $redactOriginal,
        ?FormTransactionManager $transactions,
    ): mixed {
        if (! is_array($entry) || ! array_key_exists('annotation', $entry) || $entry['annotation'] === null) {
            return $entry;
        }

        if (! isset($entry['token']) || ! is_string($entry['token']) || $entry['token'] === '' || ! is_array($entry['annotation'])) {
            throw AnnotationRenderFailedException::invalidImage('Invalid annotation payload supplied.');
        }

        if (! $tempUploads instanceof TempUploadStore) {
            throw AnnotationRenderFailedException::renderError(
                'temp_upload_store_unavailable',
                'Upload ledger is unavailable for annotation rendering.',
            );
        }

        $record = $tempUploads->findRecord($entry['token'], $payload->ownerKey, $this->id(), $trackingPath, $payload->tenantId);
        $isAnnotatableStatus = $record instanceof TempUpload && (
            $record->status === TempUploadStatus::Clean
            || ($record->status === TempUploadStatus::Uploaded && $record->scan_status === 'skipped')
        );

        if (! $isAnnotatableStatus) {
            throw AnnotationRenderFailedException::invalidImage('The uploaded image is not ready for annotation rendering.');
        }

        /** @var array<string, mixed> $layer */
        $layer = $entry['annotation'];
        $result = $renderer->annotate(
            original: $record,
            layer: $layer,
            redactOriginal: $redactOriginal,
            transactions: $transactions,
        );

        return $result['token'];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return list<NodeContract>
     */
    private function expandCompanionNodesForServer(array $nodes, ?string $prefix = null): array
    {
        /** @var array<string, true> $existingNames */
        $existingNames = [];
        foreach ($nodes as $node) {
            $name = $node->getName();
            if ($name !== '') {
                $existingNames[$name] = true;
            }
        }

        $expanded = [];
        foreach ($nodes as $node) {
            if ($node instanceof Repeater) {
                $expandedChildren = $this->expandCompanionNodesForServer($node->getChildren(), null);
                if ($expandedChildren !== $node->getChildren()) {
                    $cloned = clone $node;
                    $cloned->schema($expandedChildren);
                    $expanded[] = $cloned;

                    continue;
                }
            } elseif ($node instanceof BlockBuilder) {
                $expanded[] = $node;

                continue;
            } elseif ($node instanceof AbstractContainer) {
                $containerPrefix = $node->getPrefix();
                $nextPrefix = $containerPrefix !== null && $containerPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $containerPrefix)
                    : $prefix;
                $expandedChildren = $this->expandCompanionNodesForServer($node->getChildren(), $nextPrefix);
                if ($expandedChildren !== $node->getChildren()) {
                    $cloned = clone $node;
                    $cloned->schema($expandedChildren);
                    $expanded[] = $cloned;

                    continue;
                }
            }

            $expanded[] = $node;

            if ($node instanceof AbstractOptionField && $node->isCompanionOtherEnabled()) {
                $companion = $node->buildOtherCompanionField();
                if ($companion !== null && ! isset($existingNames[$companion->getName()])) {
                    $spec = $node->getOtherSpec();
                    if ($spec !== null && $companion->getVisibleCondition() === null) {
                        $sourcePath = $prefix !== null && $prefix !== ''
                            ? CapabilityAllowlistCollector::joinPath($prefix, $node->getName())
                            : $node->getPath();
                        $isMulti = $node instanceof CheckboxGroup
                            || $node instanceof MultiSelect
                            || ($node instanceof Combobox && $node->isMultiple())
                            || ($node instanceof TreeSelect && $node->isMultiple());
                        $companion->visibleWhen(
                            $isMulti
                                ? Condition::contains($sourcePath, $spec['value'])
                                : Condition::equals($sourcePath, $spec['value']),
                        );
                    }
                    $expanded[] = $companion;
                    $existingNames[$companion->getName()] = true;
                }
            }

            if ($node instanceof RadioGroup) {
                $followUp = $node->getNpsFollowUpField();
                if ($followUp !== null && ! isset($existingNames[$followUp->getName()])) {
                    $expanded[] = $followUp;
                    $existingNames[$followUp->getName()] = true;
                }
            }
        }

        return $expanded;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $persistable
     * @return list<TranscodeMediaJob>
     */
    private function collectTranscodableUploads(
        Container $container,
        array $nodes,
        array $persistable,
        ContextTokenPayload $payload,
        ?string $prefix = null,
    ): array {
        if (! $container->bound(TempUploadStore::class)) {
            return [];
        }

        $tempUploads = $container->make(TempUploadStore::class);
        $jobs = [];

        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $containerPrefix = $node->getPrefix();
                $nextPrefix = $containerPrefix !== null && $containerPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $containerPrefix)
                    : $prefix;
                $jobs = [...$jobs, ...$this->collectTranscodableUploads($container, $node->getChildren(), $persistable, $payload, $nextPrefix)];

                continue;
            }

            if (! $node instanceof AudioRecorder && ! $node instanceof VideoRecorder) {
                continue;
            }

            $targetMime = $node->getTranscodeTargetMime();
            if ($targetMime === null || $targetMime === '') {
                continue;
            }

            $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            $token = $this->extractTempToken(PathResolver::get($persistable, $path));
            if ($token === null) {
                continue;
            }

            $record = $tempUploads->findRecord($token, $payload->ownerKey, $this->id(), $path, $payload->tenantId);
            if ($record instanceof TempUpload && $record->status === TempUploadStatus::Clean) {
                $jobs[] = new TranscodeMediaJob(
                    sourceUploadId: $record->id,
                    targetMime: $targetMime,
                    tenantId: $payload->tenantId,
                );
            }
        }

        return $jobs;
    }
}
