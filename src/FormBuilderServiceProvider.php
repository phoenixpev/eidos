<?php

declare(strict_types=1);

namespace Eidos\Forms;

use Eidos\Forms\Access\InvitationManager;
use Eidos\Forms\Access\OnePerEmailConstraint;
use Eidos\Forms\Address\AddressProviderManager;
use Eidos\Forms\Ai\AiAccessGate;
use Eidos\Forms\Ai\AiClassifier;
use Eidos\Forms\Ai\AiDocumentLookupProvider;
use Eidos\Forms\Ai\AiManager;
use Eidos\Forms\Ai\AiRunRecorder;
use Eidos\Forms\Ai\AiSourcePolicy;
use Eidos\Forms\Ai\FormBlueprintGenerator;
use Eidos\Forms\Ai\FormBlueprintValidator;
use Eidos\Forms\Ai\PiiRedactor;
use Eidos\Forms\Analytics\AnalyticsAggregator;
use Eidos\Forms\Analytics\AnalyticsManager;
use Eidos\Forms\Availability\AvailabilityGuard;
use Eidos\Forms\BotDetection\BotCircuitBreaker;
use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\BotDetection\BotStatsRecorder;
use Eidos\Forms\Branding\BrandingResolver;
use Eidos\Forms\Broadcasting\PresenceChannelAuthorizer;
use Eidos\Forms\Caching\SchemaCache;
use Eidos\Forms\Capacity\CapacityManager;
use Eidos\Forms\Capacity\CapacityService;
use Eidos\Forms\Capacity\Listeners\ReleaseCapacityOnSubmissionStatus;
use Eidos\Forms\Collaboration\DraftHandoffStore;
use Eidos\Forms\Collaboration\ReviewCommentStore;
use Eidos\Forms\Commands\AggregateAnalyticsCommand;
use Eidos\Forms\Commands\ApplyRetentionCommand;
use Eidos\Forms\Commands\ArchiveSchemasCommand;
use Eidos\Forms\Commands\BotStatsCommand;
use Eidos\Forms\Commands\CacheFormsCommand;
use Eidos\Forms\Commands\CheckBotDetectionCommand;
use Eidos\Forms\Commands\CheckFormsCommand;
use Eidos\Forms\Commands\CheckSlaCommand;
use Eidos\Forms\Commands\DiffFormsCommand;
use Eidos\Forms\Commands\DocsFormsCommand;
use Eidos\Forms\Commands\DocumentFieldsCommand;
use Eidos\Forms\Commands\EngineEvalCommand;
use Eidos\Forms\Commands\EngineRegistryCommand;
use Eidos\Forms\Commands\ExperimentReportCommand;
use Eidos\Forms\Commands\ExpireTimersCommand;
use Eidos\Forms\Commands\ExportSchemaCommand;
use Eidos\Forms\Commands\ExportTranslationsCommand;
use Eidos\Forms\Commands\FixtureFormCommand;
use Eidos\Forms\Commands\GenerateTypesCommand;
use Eidos\Forms\Commands\HashPasswordCommand;
use Eidos\Forms\Commands\ImportTranslationsCommand;
use Eidos\Forms\Commands\MakeFormCommand;
use Eidos\Forms\Commands\MakeFormFieldCommand;
use Eidos\Forms\Commands\MakeOptionProviderCommand;
use Eidos\Forms\Commands\McpManifestCommand;
use Eidos\Forms\Commands\PrivacyDsrOverdueCommand;
use Eidos\Forms\Commands\PrivacyEraseCommand;
use Eidos\Forms\Commands\PrivacyExportCommand;
use Eidos\Forms\Commands\PrivacyMapCommand;
use Eidos\Forms\Commands\PrivacyReindexCommand;
use Eidos\Forms\Commands\ProcessSigningCommand;
use Eidos\Forms\Commands\PruneAiRunsCommand;
use Eidos\Forms\Commands\PruneBotStatsCommand;
use Eidos\Forms\Commands\PruneDestinationsCommand;
use Eidos\Forms\Commands\PruneDraftsCommand;
use Eidos\Forms\Commands\PruneExportsCommand;
use Eidos\Forms\Commands\PruneNotificationLogsCommand;
use Eidos\Forms\Commands\PruneQuizAttemptsCommand;
use Eidos\Forms\Commands\PruneSchemaVersionsCommand;
use Eidos\Forms\Commands\PruneSubmissionsCommand;
use Eidos\Forms\Commands\PruneTelemetryCommand;
use Eidos\Forms\Commands\PruneUploadsCommand;
use Eidos\Forms\Commands\PruneVerificationsCommand;
use Eidos\Forms\Commands\PublishComponentCommand;
use Eidos\Forms\Commands\QuarantineCommand;
use Eidos\Forms\Commands\QuizRegradeCommand;
use Eidos\Forms\Commands\ReconcilePaymentsCommand;
use Eidos\Forms\Commands\ReindexSubmissionsCommand;
use Eidos\Forms\Commands\ReleaseCapacityHoldsCommand;
use Eidos\Forms\Commands\RotateDestinationSecretCommand;
use Eidos\Forms\Commands\ScannerHealthCommand;
use Eidos\Forms\Commands\ScanObjectCommand;
use Eidos\Forms\Commands\SendDraftRemindersCommand;
use Eidos\Forms\Commands\SnapshotFormsCommand;
use Eidos\Forms\Commands\SweepDestinationsCommand;
use Eidos\Forms\Commands\TranslationStatusCommand;
use Eidos\Forms\Commands\UpgradeFormBuilderCommand;
use Eidos\Forms\Commands\VerifyEnvelopeCommand;
use Eidos\Forms\Compliance\ConsentSnapshotRecorder;
use Eidos\Forms\Conditions\ConditionEvaluator;
use Eidos\Forms\Conditions\HiddenStateCleaner;
use Eidos\Forms\Conflicts\ConflictResolver;
use Eidos\Forms\Contracts\BrandingResolverContract;
use Eidos\Forms\Contracts\ConditionDescriberContract;
use Eidos\Forms\Contracts\ConflictResolverContract;
use Eidos\Forms\Contracts\DeliveryLoggerContract;
use Eidos\Forms\Contracts\DnsResolverContract;
use Eidos\Forms\Contracts\EmbedPolicyContract;
use Eidos\Forms\Contracts\EndpointHealthContract;
use Eidos\Forms\Contracts\FeatureFlagResolverContract;
use Eidos\Forms\Contracts\FilterPresetRepositoryContract;
use Eidos\Forms\Contracts\FormPluginContract;
use Eidos\Forms\Contracts\HeadlessFormRegistryContract;
use Eidos\Forms\Contracts\IdempotencyStoreContract;
use Eidos\Forms\Contracts\PiiRedactorContract;
use Eidos\Forms\Contracts\ReferenceGeneratorContract;
use Eidos\Forms\Contracts\SchemaArchiveContract;
use Eidos\Forms\Contracts\SchemaSnapshotterContract;
use Eidos\Forms\Contracts\SubmissionExporterContract;
use Eidos\Forms\Contracts\TaskStatusResolverContract;
use Eidos\Forms\Contracts\TempUploadRepositoryContract;
use Eidos\Forms\Contracts\TenantResolverContract;
use Eidos\Forms\Contracts\TracerContract;
use Eidos\Forms\Contracts\TranslationStoreContract;
use Eidos\Forms\DataProviders\SelectedHydrator;
use Eidos\Forms\Destinations\Connections\ConnectionManager;
use Eidos\Forms\Destinations\DeliveryResponseClassifier;
use Eidos\Forms\Destinations\DeliveryService;
use Eidos\Forms\Destinations\DeliveryStatus;
use Eidos\Forms\Destinations\DestinationDispatcher;
use Eidos\Forms\Destinations\DestinationEvent;
use Eidos\Forms\Destinations\DestinationHttpClientFactory;
use Eidos\Forms\Destinations\DestinationPayloadSnapshot;
use Eidos\Forms\Destinations\DestinationRegistry;
use Eidos\Forms\Destinations\EndpointHealthTracker;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Eidos\Forms\Destinations\OAuth\OAuthConnectionService;
use Eidos\Forms\Destinations\OAuth\OAuthStateStore;
use Eidos\Forms\DevTools\Docs\DataDictionaryManager;
use Eidos\Forms\DevTools\Preview\FormPreviewer;
use Eidos\Forms\DevTools\Preview\PreviewRegistry;
use Eidos\Forms\DevTools\Snapshot\SchemaSnapshotter;
use Eidos\Forms\Documents\DocumentGenerator;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\BotDetection\BotDetectionManager;
use Eidos\Forms\Drivers\Destination\DestinationManager;
use Eidos\Forms\Drivers\DocumentConverter\DocumentConverterManager;
use Eidos\Forms\Drivers\DocumentTemplate\DocumentTemplateManager;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Drivers\Moderation\ModerationManager;
use Eidos\Forms\Drivers\Pdf\PdfManager;
use Eidos\Forms\Drivers\Schema\SchemaDefinitionHydrator;
use Eidos\Forms\Drivers\Schema\SchemaManager;
use Eidos\Forms\Drivers\Sms\SmsManager;
use Eidos\Forms\Drivers\Spam\SpamManager;
use Eidos\Forms\Drivers\Telemetry\TelemetryManager;
use Eidos\Forms\Duplicates\DuplicateDetectionService;
use Eidos\Forms\Embed\EmbedPolicy;
use Eidos\Forms\Engine\LocaleData;
use Eidos\Forms\Events\SubjectDataErased;
use Eidos\Forms\Events\SubmissionDeleted;
use Eidos\Forms\Events\SubmissionProcessed;
use Eidos\Forms\Events\SubmissionReceived;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Experiments\ExperimentResolver;
use Eidos\Forms\Experiments\ExperimentsManager;
use Eidos\Forms\Export\FormHtmlRenderer;
use Eidos\Forms\Export\JsonSchemaExporter;
use Eidos\Forms\FilterPresets\FilterPresetRepository;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Formulas\FormulaEvaluator;
use Eidos\Forms\Formulas\FormulaParser;
use Eidos\Forms\Geocode\GeocoderManager;
use Eidos\Forms\Headless\HeadlessFormRegistry;
use Eidos\Forms\Headless\HeadlessRequestGuard;
use Eidos\Forms\Http\Middleware\HandleFormInvitation;
use Eidos\Forms\Http\Middleware\ShareFormBuilderFlash;
use Eidos\Forms\Http\Middleware\VerifyBotDetection;
use Eidos\Forms\Http\Middleware\VerifyOfflineReplay;
use Eidos\Forms\Http\Middleware\VerifyWebhookSignature;
use Eidos\Forms\I18n\TranslationOverlayBuilder;
use Eidos\Forms\I18n\TranslationStoreManager;
use Eidos\Forms\Logic\ContextVariableResolver;
use Eidos\Forms\Logic\FunctionRegistry;
use Eidos\Forms\Logic\RepeaterCountValidator;
use Eidos\Forms\Logic\ServerConditionEvaluator;
use Eidos\Forms\Mcp\McpDraftTool;
use Eidos\Forms\Mcp\McpFormServer;
use Eidos\Forms\Mcp\McpToolRegistry;
use Eidos\Forms\Media\TranscoderManager;
use Eidos\Forms\Models\FormFilterPreset;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Moderation\ModerationService;
use Eidos\Forms\Notifications\Channels\SlackWebhookChannel;
use Eidos\Forms\Notifications\Channels\TeamsWebhookChannel;
use Eidos\Forms\Notifications\NotificationDispatcher;
use Eidos\Forms\Notifications\NotificationTrigger;
use Eidos\Forms\Notifications\ReceiptPdfRenderer;
use Eidos\Forms\Notifications\SuppressionList;
use Eidos\Forms\Observability\AttachFormBuilderContext;
use Eidos\Forms\Observability\NullTracer;
use Eidos\Forms\Observability\OpenTelemetryTracer;
use Eidos\Forms\Observability\TraceContext;
use Eidos\Forms\Offline\OfflineSubmissionService;
use Eidos\Forms\Payments\AmountCalculator;
use Eidos\Forms\Payments\PaymentManager;
use Eidos\Forms\Payments\PaymentService;
use Eidos\Forms\Persistence\CacheIdempotencyStore;
use Eidos\Forms\Persistence\DatabaseIdempotencyStore;
use Eidos\Forms\Persistence\DeferredSubmissionStore;
use Eidos\Forms\Persistence\DtoHydrator;
use Eidos\Forms\Persistence\EloquentPersister;
use Eidos\Forms\Persistence\FormTransactionManager;
use Eidos\Forms\Persistence\IdempotencyStore;
use Eidos\Forms\Persistence\Media\MediaAdapterManager;
use Eidos\Forms\Persistence\MediaPromotionCoordinator;
use Eidos\Forms\Persistence\OptimisticLockGuard;
use Eidos\Forms\Persistence\PartialSubmissionStore;
use Eidos\Forms\Persistence\RevisionStore;
use Eidos\Forms\Persistence\TemplateStore;
use Eidos\Forms\Persistence\TempUploadLedger;
use Eidos\Forms\Persistence\TempUploadStore;
use Eidos\Forms\Pipelines\SubmissionPipeline;
use Eidos\Forms\Plugins\PluginRegistry;
use Eidos\Forms\Policies\FilterPresetPolicy;
use Eidos\Forms\Policies\FormSubmissionPolicy;
use Eidos\Forms\Print\BlankPrintRenderer;
use Eidos\Forms\Print\ConditionDescriber;
use Eidos\Forms\Privacy\Dsr\DsrService;
use Eidos\Forms\Privacy\Dsr\SubjectIndex;
use Eidos\Forms\Privacy\Dsr\SubjectIndexer;
use Eidos\Forms\Privacy\Dsr\SubjectNormalizer;
use Eidos\Forms\Privacy\Masking\MaskedValueResolver;
use Eidos\Forms\Privacy\Masking\MaskTokenService;
use Eidos\Forms\Privacy\Masking\RevealService;
use Eidos\Forms\Privacy\PrivacyDefaultsResolver;
use Eidos\Forms\Privacy\PrivacyManager;
use Eidos\Forms\Privacy\Resources\AiRunsPrivacyResource;
use Eidos\Forms\Privacy\Resources\AutosavesPrivacyResource;
use Eidos\Forms\Privacy\Resources\CapacityClaimsPrivacyResource;
use Eidos\Forms\Privacy\Resources\ConsentSnapshotsPrivacyResource;
use Eidos\Forms\Privacy\Resources\DraftHandoffsPrivacyResource;
use Eidos\Forms\Privacy\Resources\DraftRemindersPrivacyResource;
use Eidos\Forms\Privacy\Resources\DraftsPrivacyResource;
use Eidos\Forms\Privacy\Resources\DsrRequestsPrivacyResource;
use Eidos\Forms\Privacy\Resources\FieldAccessLogsPrivacyResource;
use Eidos\Forms\Privacy\Resources\FilterPresetDefaultsPrivacyResource;
use Eidos\Forms\Privacy\Resources\FilterPresetsPrivacyResource;
use Eidos\Forms\Privacy\Resources\GeneratedDocumentsPrivacyResource;
use Eidos\Forms\Privacy\Resources\GuestResumesPrivacyResource;
use Eidos\Forms\Privacy\Resources\IdempotencyRecordsPrivacyResource;
use Eidos\Forms\Privacy\Resources\InvitationsPrivacyResource;
use Eidos\Forms\Privacy\Resources\NotificationLogsPrivacyResource;
use Eidos\Forms\Privacy\Resources\NotificationSuppressionsPrivacyResource;
use Eidos\Forms\Privacy\Resources\PartialSubmissionsPrivacyResource;
use Eidos\Forms\Privacy\Resources\PaymentEventsPrivacyResource;
use Eidos\Forms\Privacy\Resources\PaymentsPrivacyResource;
use Eidos\Forms\Privacy\Resources\QuizAttemptsPrivacyResource;
use Eidos\Forms\Privacy\Resources\ReviewCommentsPrivacyResource;
use Eidos\Forms\Privacy\Resources\RevisionsPrivacyResource;
use Eidos\Forms\Privacy\Resources\SigningEnvelopesPrivacyResource;
use Eidos\Forms\Privacy\Resources\SigningEventsPrivacyResource;
use Eidos\Forms\Privacy\Resources\SigningSignersPrivacyResource;
use Eidos\Forms\Privacy\Resources\SubmissionApprovalsPrivacyResource;
use Eidos\Forms\Privacy\Resources\SubmissionClaimsPrivacyResource;
use Eidos\Forms\Privacy\Resources\SubmissionExportsPrivacyResource;
use Eidos\Forms\Privacy\Resources\SubmissionsPrivacyResource;
use Eidos\Forms\Privacy\Resources\SubmissionTransitionsPrivacyResource;
use Eidos\Forms\Privacy\Resources\TempUploadsPrivacyResource;
use Eidos\Forms\Privacy\Resources\TimedSessionsPrivacyResource;
use Eidos\Forms\Privacy\Resources\UploadSessionsPrivacyResource;
use Eidos\Forms\Privacy\Resources\VerificationsPrivacyResource;
use Eidos\Forms\Privacy\Resources\WebhookDeliveriesPrivacyResource;
use Eidos\Forms\Privacy\Resources\WebhookDeliveryAttemptsPrivacyResource;
use Eidos\Forms\Privacy\Retention\LegalHoldService;
use Eidos\Forms\Privacy\Retention\RetentionRunner;
use Eidos\Forms\Privacy\SubjectIdentifierType;
use Eidos\Forms\Pulse\PulseCardRegistrar;
use Eidos\Forms\Quiz\QuestionPoolDrawer;
use Eidos\Forms\Quiz\QuizFormulaNamespace;
use Eidos\Forms\Quiz\QuizGrader;
use Eidos\Forms\Quiz\QuizService;
use Eidos\Forms\Randomization\RandomizerService;
use Eidos\Forms\Recurrence\RecurrenceEngine;
use Eidos\Forms\Recurrence\RecurrenceSummarizer;
use Eidos\Forms\Reminders\DraftReminderPlanner;
use Eidos\Forms\Reporting\ScalePresets;
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Scanning\FileScannerManager;
use Eidos\Forms\Scanning\ScanCoordinator;
use Eidos\Forms\Schema\History\HistoricalSchemaResolver;
use Eidos\Forms\Schema\History\SchemaArchive;
use Eidos\Forms\Security\FormLogRedactionTap;
use Eidos\Forms\Security\InertiaHistoryEncryptor;
use Eidos\Forms\Security\RedactingLogProcessor;
use Eidos\Forms\Security\SpamGuard;
use Eidos\Forms\Signing\CompletionCertificate;
use Eidos\Forms\Signing\EnvelopeService;
use Eidos\Forms\Signing\SigningAuditLog;
use Eidos\Forms\Submissions\RandomReferenceGenerator;
use Eidos\Forms\Submissions\SubmissionExporter;
use Eidos\Forms\Submissions\SubmissionIndexer;
use Eidos\Forms\Submissions\SubmissionStore;
use Eidos\Forms\Submissions\UndoSendCoordinator;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\FeatureFlagGate;
use Eidos\Forms\Support\FormBuilderContext;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\FormLinter;
use Eidos\Forms\Support\HtmlSanitizer;
use Eidos\Forms\Support\ImageProcessor;
use Eidos\Forms\Support\NullTenantResolver;
use Eidos\Forms\Support\PennantFeatureFlagResolver;
use Eidos\Forms\Support\SchemaDefinitionResolver;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Support\WebhookUrlGuard;
use Eidos\Forms\TaskList\TaskStatusResolver;
use Eidos\Forms\Testing\FakeDataGenerator;
use Eidos\Forms\Testing\Parity\EngineRegistryExporter;
use Eidos\Forms\Testing\Parity\ParityRunner;
use Eidos\Forms\Timers\TimerService;
use Eidos\Forms\Units\UnitConverter;
use Eidos\Forms\Units\UnitRegistry;
use Eidos\Forms\Uploads\FinalizeResumableUpload;
use Eidos\Forms\Uploads\ResumableUploadManager;
use Eidos\Forms\Validation\FormValidator;
use Eidos\Forms\Validation\NativeConstraintCompiler;
use Eidos\Forms\Validation\SoftValidator;
use Eidos\Forms\Verification\VerificationManager;
use Eidos\Forms\Verification\VerificationService;
use Eidos\Forms\Workflows\WorkflowEngine;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Manager;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class FormBuilderServiceProvider extends ServiceProvider
{
    /** @var array<string, string> */
    private const DEFAULT_RATE_LIMITS = [
        'options' => '120,1',
        'validate' => '60,1',
        'autosave' => '60,1',
        'drafts' => '60,1',
        'uploads' => '30,1',
        'upload-status' => '120,1',
        'templates' => '60,1',
        'revisions' => '60,1',
        'pdf' => '15,1',
        'telemetry' => '120,1',
        'guest' => '30,1',
        'reviews' => '60,1',
        'mcp' => '60,1',
        'context-refresh' => '30,1',
        'admin' => '60,1',
        'bot-verify' => '30,1',
        'access-unlock' => '10,1',
        'invitation-resend' => '5,1',
        'verification-send' => '5,1',
        'verification-confirm' => '20,1',
        'duplicates' => '30,1',
        'session-keepalive' => '6,1',
        'reveal' => '20,1',
        'privacy-admin' => '30,1',
        'resume' => '5,1',
        'resume-consume' => '20,1',
        'unsubscribe' => '30,1',
        'integrations-admin' => '60,1',
        'conditions' => '60,1',
        'address' => '60,1',
        'geocode' => '30,1',
        'payments' => '10,1',
        'payment-return' => '30,1',
        'upload-chunks' => '600,1',
        'capacity' => '30,1',
        'quiz' => '30,1',
        'timer' => '30,1',
        // Wave 4F (24 new -> 61 total)
        'inbox' => '120,1',
        'export' => '10,1',
        'transitions' => '30,1',
        'submission-edit' => '20,1',
        'submission-lookup' => '5,1',
        'undo' => '10,1',
        'documents' => '30,1',
        'signing' => '30,1',
        'oauth' => '10,1',
        'offline' => '30,1',
        'print' => '10,1',
        'embed' => '30,1',
        'i18n' => '30,1',
        'conflicts' => '20,1',
        'filter-presets' => '30,1',
        'nodes' => '120,1',
        'hydrate' => '60,1',
        'analytics' => '120,1',
        'headless-schema' => '60,1',
        'headless-validate' => '60,1',
        'headless-submit' => '10,1',
        'headless-guest-submit' => '5,1',
        'dev' => '30,1',
        'ai' => '10,1',
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/form-builder.php', 'form-builder');

        $this->app->bind(TenantResolverContract::class, static function (Application $app): TenantResolverContract {
            $config = $app->bound('config') ? $app->make('config') : null;
            $resolverClass = $config instanceof ConfigRepository
                ? $config->get('form-builder.tenancy.resolver', NullTenantResolver::class)
                : NullTenantResolver::class;

            if ($resolverClass === null || $resolverClass === '') {
                return new NullTenantResolver;
            }

            if (! is_string($resolverClass) || ! class_exists($resolverClass) || ! is_a($resolverClass, TenantResolverContract::class, true)) {
                throw new \InvalidArgumentException('Configured form-builder.tenancy.resolver must be a class-string implementing '.TenantResolverContract::class.'.');
            }

            $resolver = $app->make($resolverClass);
            if (! $resolver instanceof TenantResolverContract) {
                throw new \InvalidArgumentException('Configured form-builder.tenancy.resolver must implement '.TenantResolverContract::class.'.');
            }

            return $resolver;
        });

        $this->app->singleton(
            TenantContext::class,
            static fn (Application $app): TenantContext => new TenantContext($app),
        );

        $this->app->scoped(
            FormBuilderContext::class,
            static function (Application $app): FormBuilderContext {
                $config = $app->bound('config') ? $app->make('config') : null;
                $rawLocale = $config instanceof ConfigRepository ? $config->get('app.locale', 'en') : 'en';
                $rawTimezone = $config instanceof ConfigRepository ? $config->get('app.timezone', 'UTC') : 'UTC';
                $locale = is_string($rawLocale) && trim($rawLocale) !== '' ? trim($rawLocale) : 'en';
                $timezone = is_string($rawTimezone) && trim($rawTimezone) !== '' ? trim($rawTimezone) : 'UTC';

                return new FormBuilderContext($locale, $timezone);
            },
        );

        $this->app->singleton(
            FormBuilderRegistry::class,
            static fn (Application $app): FormBuilderRegistry => new FormBuilderRegistry($app),
        );

        $this->app->singleton(
            PluginRegistry::class,
            static fn (Application $app): PluginRegistry => new PluginRegistry($app),
        );

        $this->app->scoped(
            SchemaDefinitionHydrator::class,
            static function (Application $app): SchemaDefinitionHydrator {
                $config = $app->bound('config') ? $app->make('config') : null;
                $allowedRelationships = $config instanceof ConfigRepository
                    ? self::readStringList($config->get('form-builder.schema.allowed_relationships', []))
                    : [];
                $allowedDisks = $config instanceof ConfigRepository
                    ? self::readStringList($config->get('form-builder.schema.allowed_disks', []))
                    : [];

                return new SchemaDefinitionHydrator(
                    registry: $app->make(FormBuilderRegistry::class),
                    allowedRelationships: $allowedRelationships,
                    allowedDisks: $allowedDisks,
                );
            },
        );

        $this->bindScopedManager(
            SchemaManager::class,
            static fn (Application $app): SchemaManager => new SchemaManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getSchemaDrivers(),
        );

        $this->app->scoped(
            SchemaDefinitionResolver::class,
            static fn (Application $app): SchemaDefinitionResolver => new SchemaDefinitionResolver(
                $app->make(SchemaManager::class),
            ),
        );

        $this->app->scoped(
            SchemaCache::class,
            static function (Application $app): SchemaCache {
                $config = $app->bound('config') ? $app->make('config') : null;

                return new SchemaCache(
                    cacheFactory: $app->make('cache'),
                    config: $config instanceof ConfigRepository ? $config : null,
                );
            },
        );

        $this->app->bind(FeatureFlagResolverContract::class, static function (Application $app): FeatureFlagResolverContract {
            $config = $app->bound('config') ? $app->make('config') : null;
            $resolverClass = $config instanceof ConfigRepository
                ? $config->get('form-builder.features.resolver', PennantFeatureFlagResolver::class)
                : PennantFeatureFlagResolver::class;

            if ($resolverClass === null || $resolverClass === '') {
                return new PennantFeatureFlagResolver($app);
            }

            if (! is_string($resolverClass) || ! class_exists($resolverClass) || ! is_a($resolverClass, FeatureFlagResolverContract::class, true)) {
                throw new \InvalidArgumentException('Configured form-builder.features.resolver must be a class-string implementing '.FeatureFlagResolverContract::class.'.');
            }

            $resolver = $app->make($resolverClass);
            if (! $resolver instanceof FeatureFlagResolverContract) {
                throw new \InvalidArgumentException('Configured form-builder.features.resolver must implement '.FeatureFlagResolverContract::class.'.');
            }

            return $resolver;
        });

        $this->app->scoped(
            FeatureFlagGate::class,
            static fn (Application $app): FeatureFlagGate => new FeatureFlagGate(
                $app->make(FeatureFlagResolverContract::class),
            ),
        );

        $this->app->singleton(
            InertiaHistoryEncryptor::class,
            static fn (Application $app): InertiaHistoryEncryptor => new InertiaHistoryEncryptor($app),
        );

        $this->app->scoped(
            RedactingLogProcessor::class,
            static fn (Application $app): RedactingLogProcessor => new RedactingLogProcessor(container: $app),
        );

        $this->app->scoped(
            FormLogRedactionTap::class,
            static fn (): FormLogRedactionTap => new FormLogRedactionTap,
        );

        $this->bindScopedManager(
            SpamManager::class,
            static fn (Application $app): SpamManager => new SpamManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getSpamDrivers(),
        );

        $this->app->scoped(
            SpamGuard::class,
            static fn (Application $app): SpamGuard => new SpamGuard(
                $app->make(SpamManager::class),
            ),
        );

        $this->app->scoped(
            BotCircuitBreaker::class,
            static function (Application $app): BotCircuitBreaker {
                $cache = $app->bound('cache.store') ? $app->make('cache.store') : null;
                $config = $app->bound('config') ? $app->make('config') : null;

                return new BotCircuitBreaker(
                    container: $app,
                    cache: $cache instanceof CacheRepository ? $cache : null,
                    config: $config instanceof ConfigRepository ? $config : null,
                );
            },
        );

        $this->app->scoped(
            BotStatsRecorder::class,
            static function (Application $app): BotStatsRecorder {
                $config = $app->bound('config') ? $app->make('config') : null;

                return new BotStatsRecorder(
                    container: $app,
                    config: $config instanceof ConfigRepository ? $config : null,
                );
            },
        );

        $this->bindScopedManager(
            BotDetectionManager::class,
            static fn (Application $app): BotDetectionManager => new BotDetectionManager(
                container: $app,
                circuitBreaker: $app->make(BotCircuitBreaker::class),
            ),
            static fn (FormBuilderRegistry $registry): array => $registry->getBotDetectors(),
        );

        $this->app->scoped(
            BotDetectionGuard::class,
            static function (Application $app): BotDetectionGuard {
                $guard = new BotDetectionGuard(
                    manager: $app->make(BotDetectionManager::class),
                    statsRecorder: $app->make(BotStatsRecorder::class),
                    container: $app,
                );

                $guard->setStackResolver(static function (string $formClass, string $formKey, string $endpoint) use ($app): ?BotDetectionStack {
                    if (class_exists($formClass) && is_subclass_of($formClass, AbstractForm::class)) {
                        $reflection = new \ReflectionClass($formClass);
                        $constructor = $reflection->getConstructor();
                        if ($reflection->isInstantiable() && ! $reflection->isAnonymous() && ($constructor === null || $constructor->getNumberOfRequiredParameters() === 0)) {
                            $form = $app->make($formClass);
                            $config = $form->getConfig();
                            if ($config->isBotDetectionDisabled()) {
                                return null;
                            }

                            $stack = $config->getBotDetectionStack();
                            if ($stack !== null) {
                                return $stack;
                            }
                        }
                    }

                    $cfg = $app->bound('config') ? $app->make('config') : null;
                    if ($cfg instanceof ConfigRepository && $cfg->get('form-builder.bot_detection.apply_by_default', false) === true) {
                        return BotDetectionStack::make();
                    }

                    return null;
                });

                return $guard;
            },
        );

        $this->app->scoped(
            InvitationManager::class,
            static function (Application $app): InvitationManager {
                $config = $app->bound('config') ? $app->make('config') : null;

                return new InvitationManager(
                    config: $config instanceof ConfigRepository ? $config : null,
                );
            },
        );

        $this->bindScopedManager(
            SmsManager::class,
            static fn (Application $app): SmsManager => new SmsManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getSmsDrivers(),
        );

        $this->bindScopedManager(
            VerificationManager::class,
            static fn (Application $app): VerificationManager => new VerificationManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getVerificationChannels(),
        );

        $this->app->scoped(
            VerificationService::class,
            static function (Application $app): VerificationService {
                $config = $app->bound('config') ? $app->make('config') : null;

                return new VerificationService(
                    manager: $app->make(VerificationManager::class),
                    config: $config instanceof ConfigRepository ? $config : null,
                );
            },
        );

        $this->bindScopedManager(
            ModerationManager::class,
            static fn (Application $app): ModerationManager => new ModerationManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getModerators(),
        );

        $this->app->scoped(
            ModerationService::class,
            static fn (Application $app): ModerationService => new ModerationService(
                manager: $app->make(ModerationManager::class),
                container: $app,
            ),
        );

        $this->app->scoped(
            DuplicateDetectionService::class,
            static fn (Application $app): DuplicateDetectionService => new DuplicateDetectionService($app),
        );

        $this->app->scoped(
            SubjectNormalizer::class,
            static function (Application $app): SubjectNormalizer {
                $normalizer = new SubjectNormalizer($app);
                if ($app->bound(PrivacyManager::class)) {
                    $app->make(PrivacyManager::class)->applyNormalizerHooks($normalizer);
                }

                return $normalizer;
            },
        );

        $this->app->scoped(
            SubjectIndex::class,
            static fn (): SubjectIndex => new SubjectIndex,
        );

        $this->app->scoped(
            SubjectIndexer::class,
            static fn (Application $app): SubjectIndexer => new SubjectIndexer(
                normalizer: $app->make(SubjectNormalizer::class),
                container: $app,
            ),
        );

        $this->app->scoped(
            PrivacyDefaultsResolver::class,
            static function (Application $app): PrivacyDefaultsResolver {
                $resolver = new PrivacyDefaultsResolver($app);
                if ($app->bound(PrivacyManager::class)) {
                    $app->make(PrivacyManager::class)->applyDefaultsResolverHooks($resolver);
                }

                return $resolver;
            },
        );

        $this->app->scoped(
            LegalHoldService::class,
            static fn (Application $app): LegalHoldService => new LegalHoldService(
                normalizer: $app->make(SubjectNormalizer::class),
                container: $app,
            ),
        );

        $this->app->scoped(
            MaskTokenService::class,
            static fn (Application $app): MaskTokenService => new MaskTokenService($app),
        );

        $this->app->scoped(
            MaskedValueResolver::class,
            static fn (Application $app): MaskedValueResolver => new MaskedValueResolver(
                tokens: $app->make(MaskTokenService::class),
            ),
        );

        $this->app->scoped(
            RevealService::class,
            static function (Application $app): RevealService {
                $reveal = new RevealService(
                    tokens: $app->make(MaskTokenService::class),
                    container: $app,
                );
                if ($app->bound(PrivacyManager::class)) {
                    $app->make(PrivacyManager::class)->applyRevealHooks($reveal);
                }

                return $reveal;
            },
        );

        // Register all 37 built-in privacy resources inside the singleton PrivacyManager factory
        // so resource registrations and custom categories survive Octane scoped resets while
        // individual resources resolve request-scoped drivers and normalizers dynamically.
        $this->app->singleton(
            PrivacyManager::class,
            static function (Application $app): PrivacyManager {
                $privacy = new PrivacyManager($app);
                $archive = $app->make(SchemaArchiveContract::class);

                $resources = [
                    new SubmissionsPrivacyResource(schemaArchive: $archive, container: $app),
                    new DraftsPrivacyResource(container: $app),
                    new AutosavesPrivacyResource(container: $app),
                    new RevisionsPrivacyResource(container: $app),
                    new ConsentSnapshotsPrivacyResource(container: $app),
                    new PartialSubmissionsPrivacyResource(container: $app),
                    new ReviewCommentsPrivacyResource(container: $app),
                    new DraftHandoffsPrivacyResource(container: $app),
                    new TempUploadsPrivacyResource(container: $app),
                    new InvitationsPrivacyResource(container: $app),
                    new SubmissionClaimsPrivacyResource(container: $app),
                    new VerificationsPrivacyResource(container: $app),
                    new FieldAccessLogsPrivacyResource(container: $app),
                    new DsrRequestsPrivacyResource(container: $app),
                    new GuestResumesPrivacyResource(container: $app),
                    new NotificationLogsPrivacyResource(container: $app),
                    new NotificationSuppressionsPrivacyResource(container: $app),
                    new WebhookDeliveriesPrivacyResource(container: $app),
                    new WebhookDeliveryAttemptsPrivacyResource(container: $app),
                    new IdempotencyRecordsPrivacyResource(container: $app),
                    new PaymentsPrivacyResource(container: $app),
                    new PaymentEventsPrivacyResource(container: $app),
                    new UploadSessionsPrivacyResource(container: $app),
                    new CapacityClaimsPrivacyResource(container: $app),
                    new QuizAttemptsPrivacyResource(container: $app),
                    new TimedSessionsPrivacyResource(container: $app),
                    // Wave 4F (11 new -> 37 total)
                    new SubmissionTransitionsPrivacyResource(container: $app),
                    new SubmissionApprovalsPrivacyResource(container: $app),
                    new SubmissionExportsPrivacyResource(container: $app),
                    new DraftRemindersPrivacyResource(container: $app),
                    new GeneratedDocumentsPrivacyResource(container: $app),
                    new SigningEnvelopesPrivacyResource(container: $app),
                    new SigningSignersPrivacyResource(container: $app),
                    new SigningEventsPrivacyResource(container: $app),
                    new FilterPresetsPrivacyResource(container: $app),
                    new FilterPresetDefaultsPrivacyResource(container: $app),
                    new AiRunsPrivacyResource(container: $app),
                ];

                foreach ($resources as $resource) {
                    $privacy->registerResource($resource);
                }

                return $privacy;
            },
        );

        $this->app->scoped(
            RetentionRunner::class,
            static fn (Application $app): RetentionRunner => new RetentionRunner(
                privacy: $app->make(PrivacyManager::class),
                legalHolds: $app->make(LegalHoldService::class),
                container: $app,
            ),
        );

        $this->app->scoped(
            DsrService::class,
            static fn (Application $app): DsrService => new DsrService(
                privacy: $app->make(PrivacyManager::class),
                normalizer: $app->make(SubjectNormalizer::class),
                index: $app->make(SubjectIndex::class),
                legalHolds: $app->make(LegalHoldService::class),
                container: $app,
            ),
        );

        $this->bindScopedManager(
            PdfManager::class,
            static fn (Application $app): PdfManager => new PdfManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getPdfDrivers(),
        );

        $this->app->singleton(FormHtmlRenderer::class);

        $this->bindScopedManager(
            TelemetryManager::class,
            static fn (Application $app): TelemetryManager => new TelemetryManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getTelemetryDrivers(),
        );

        $this->app->scoped(
            SchemaSerializer::class,
            static fn (Application $app): SchemaSerializer => new SchemaSerializer($app),
        );

        $this->app->singleton(JsonSchemaExporter::class);

        $this->app->singleton(
            FormLinter::class,
            static fn (Application $app): FormLinter => new FormLinter(
                $app->make(FormulaParser::class),
            ),
        );

        $this->app->singleton(
            FakeDataGenerator::class,
            static fn (Application $app): FakeDataGenerator => new FakeDataGenerator($app),
        );

        $this->app->singleton(
            ContextSigner::class,
            static fn (): ContextSigner => new ContextSigner,
        );

        $this->app->singleton(FormulaParser::class);

        $this->app->singleton(
            FormulaEvaluator::class,
            static fn (Application $app): FormulaEvaluator => new FormulaEvaluator(
                $app->make(FormulaParser::class),
            ),
        );

        $this->app->singleton(
            SoftValidator::class,
            static fn (Application $app): SoftValidator => new SoftValidator(
                container: $app,
            ),
        );

        $this->app->scoped(
            FormValidator::class,
            static fn (Application $app): FormValidator => new FormValidator(
                container: $app,
                formulaParser: $app->make(FormulaParser::class),
                formulaEvaluator: $app->make(FormulaEvaluator::class),
                softValidator: $app->make(SoftValidator::class),
            ),
        );

        $this->bindScopedManager(
            DraftManager::class,
            static fn (Application $app): DraftManager => new DraftManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getDraftDrivers(),
        );

        $this->bindScopedManager(
            AutosaveManager::class,
            static fn (Application $app): AutosaveManager => new AutosaveManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getAutosaveDrivers(),
        );

        $this->app->scoped(
            FormTransactionManager::class,
            static function (Application $app): FormTransactionManager {
                $db = $app->bound('db') ? $app->make('db') : null;

                return new FormTransactionManager(
                    db: $db instanceof ConnectionResolverInterface ? $db : null,
                );
            },
        );

        $this->app->singleton(
            IdempotencyStore::class,
            static function (Application $app): IdempotencyStore {
                $config = $app->bound('config') ? $app->make('config') : null;
                $rawTtl = $config instanceof ConfigRepository
                    ? $config->get('form-builder.security.idempotency_ttl_seconds', 86400)
                    : 86400;
                $ttl = is_int($rawTtl) && $rawTtl > 0
                    ? $rawTtl
                    : (is_numeric($rawTtl) && (int) $rawTtl > 0 ? (int) $rawTtl : 86400);

                $rawLock = $config instanceof ConfigRepository
                    ? $config->get('form-builder.security.idempotency_lock_seconds', 30)
                    : 30;
                $lockSeconds = is_int($rawLock) && $rawLock > 0
                    ? $rawLock
                    : (is_numeric($rawLock) && (int) $rawLock > 0 ? (int) $rawLock : 30);

                $rawWait = $config instanceof ConfigRepository
                    ? $config->get('form-builder.security.idempotency_wait_seconds', 5)
                    : 5;
                $waitSeconds = is_int($rawWait) && $rawWait >= 0
                    ? $rawWait
                    : (is_numeric($rawWait) && (int) $rawWait >= 0 ? (int) $rawWait : 5);

                $cache = $app->bound('cache.store') ? $app->make('cache.store') : null;

                return new IdempotencyStore(
                    cache: $cache instanceof CacheRepository ? $cache : null,
                    defaultTtlSeconds: $ttl,
                    lockSeconds: $lockSeconds,
                    waitSeconds: $waitSeconds,
                );
            },
        );

        $this->app->singleton(OptimisticLockGuard::class);

        $this->app->singleton(HtmlSanitizer::class);
        $this->app->singleton(ImageProcessor::class);

        $this->app->singleton(
            TempUploadLedger::class,
            static fn (Application $app): TempUploadLedger => new TempUploadLedger($app),
        );

        $this->app->singleton(
            TempUploadRepositoryContract::class,
            static fn (Application $app): TempUploadRepositoryContract => $app->make(TempUploadLedger::class),
        );

        $this->bindScopedManager(
            FileScannerManager::class,
            static fn (Application $app): FileScannerManager => new FileScannerManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getFileScanners(),
        );

        $this->app->scoped(
            ScanCoordinator::class,
            static fn (Application $app): ScanCoordinator => new ScanCoordinator(
                scanners: $app->make(FileScannerManager::class),
                ledger: $app->make(TempUploadRepositoryContract::class),
                container: $app,
            ),
        );

        $this->app->singleton(
            TempUploadStore::class,
            static fn (Application $app): TempUploadStore => new TempUploadStore($app),
        );

        $this->app->singleton(
            SubmissionIndexer::class,
            static function (Application $app): SubmissionIndexer {
                $config = $app->bound('config') ? $app->make('config') : null;
                $rawMax = $config instanceof ConfigRepository
                    ? $config->get('form-builder.submissions.search.max_length', SubmissionIndexer::DEFAULT_MAX_SEARCH_LENGTH)
                    : SubmissionIndexer::DEFAULT_MAX_SEARCH_LENGTH;
                $maxLength = is_int($rawMax) && $rawMax > 0
                    ? $rawMax
                    : (is_numeric($rawMax) && (int) $rawMax > 0 ? (int) $rawMax : SubmissionIndexer::DEFAULT_MAX_SEARCH_LENGTH);

                return new SubmissionIndexer($maxLength);
            },
        );

        $this->app->bind(ReferenceGeneratorContract::class, static function (Application $app): ReferenceGeneratorContract {
            $config = $app->bound('config') ? $app->make('config') : null;
            $generator = $config instanceof ConfigRepository
                ? $config->get('form-builder.submissions.reference.generator', 'random')
                : 'random';

            if ($generator === null || $generator === '' || $generator === 'random') {
                return new RandomReferenceGenerator;
            }

            if (! is_string($generator) || ! class_exists($generator) || ! is_a($generator, ReferenceGeneratorContract::class, true)) {
                throw new \InvalidArgumentException(
                    "Configured form-builder.submissions.reference.generator must be 'random' or a class-string implementing ".ReferenceGeneratorContract::class.'.',
                );
            }

            $resolved = $app->make($generator);
            if (! $resolved instanceof ReferenceGeneratorContract) {
                throw new \InvalidArgumentException(
                    'Configured form-builder.submissions.reference.generator must implement '.ReferenceGeneratorContract::class.'.',
                );
            }

            return $resolved;
        });

        $this->app->singleton(
            SchemaArchive::class,
            static function (Application $app): SchemaArchive {
                $archive = new SchemaArchive($app);
                $config = $app->bound('config') ? $app->make('config') : null;

                $referenceTables = [
                    ['form-builder.submissions.table', 'form_submissions'],
                    ['form-builder.drafts.table', 'form_drafts'],
                    ['form-builder.autosave.table', 'form_autosaves'],
                    ['form-builder.revisions.table', 'form_revisions'],
                    ['form-builder.compliance.consent_table', 'form_consent_snapshots'],
                    ['form-builder.quiz.attempts_table', 'form_quiz_attempts'],
                    ['form-builder.documents.table', 'form_generated_documents'],
                ];

                foreach ($referenceTables as [$configKey, $defaultTable]) {
                    $rawTable = $config instanceof ConfigRepository
                        ? $config->get($configKey, $defaultTable)
                        : $defaultTable;
                    $table = is_string($rawTable) && trim($rawTable) !== '' ? trim($rawTable) : $defaultTable;
                    $archive->registerReferenceTable($table);
                }

                return $archive;
            },
        );

        $this->app->singleton(
            SchemaArchiveContract::class,
            static fn (Application $app): SchemaArchiveContract => $app->make(SchemaArchive::class),
        );

        $this->app->scoped(
            SubmissionStore::class,
            static fn (Application $app): SubmissionStore => new SubmissionStore(
                indexer: $app->make(SubmissionIndexer::class),
                schemaArchive: $app->make(SchemaArchiveContract::class),
                referenceGenerator: $app->make(ReferenceGeneratorContract::class),
                container: $app,
            ),
        );

        $this->bindScopedManager(
            MediaAdapterManager::class,
            static fn (Application $app): MediaAdapterManager => new MediaAdapterManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getMediaAdapters(),
        );

        $this->app->scoped(
            MediaPromotionCoordinator::class,
            static fn (Application $app): MediaPromotionCoordinator => new MediaPromotionCoordinator(
                tempUploads: $app->make(TempUploadStore::class),
                mediaAdapters: $app->make(MediaAdapterManager::class),
            ),
        );

        $this->app->singleton(EloquentPersister::class);
        $this->app->singleton(DtoHydrator::class);
        $this->app->singleton(WebhookUrlGuard::class);

        $this->bindScopedManager(
            DestinationManager::class,
            static fn (Application $app): DestinationManager => new DestinationManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getDestinationDrivers(),
        );

        $this->app->scoped(
            SubmissionPipeline::class,
            static fn (Application $app): SubmissionPipeline => new SubmissionPipeline($app),
        );

        $this->app->scoped(
            DeferredSubmissionStore::class,
            static function (Application $app): DeferredSubmissionStore {
                $db = $app->make('db');

                $config = $app->bound('config') ? $app->make('config') : null;
                $rawTable = $config instanceof ConfigRepository
                    ? $config->get('form-builder.deferred_submissions.table', 'form_deferred_submissions')
                    : 'form_deferred_submissions';
                $table = is_string($rawTable) && $rawTable !== '' ? $rawTable : 'form_deferred_submissions';

                return new DeferredSubmissionStore(
                    db: $db,
                    table: $table,
                );
            },
        );

        $this->app->scoped(
            RevisionStore::class,
            static function (Application $app): RevisionStore {
                $db = $app->make('db');

                $config = $app->bound('config') ? $app->make('config') : null;
                $rawTable = $config instanceof ConfigRepository
                    ? $config->get('form-builder.revisions.table', 'form_revisions')
                    : 'form_revisions';
                $table = is_string($rawTable) && $rawTable !== '' ? $rawTable : 'form_revisions';

                $rawMax = $config instanceof ConfigRepository
                    ? $config->get('form-builder.revisions.max_per_subject', 100)
                    : 100;
                $maxPerSubject = is_int($rawMax) && $rawMax > 0
                    ? $rawMax
                    : (is_numeric($rawMax) && (int) $rawMax > 0 ? (int) $rawMax : 100);

                return new RevisionStore(
                    db: $db,
                    table: $table,
                    defaultMaxPerSubject: $maxPerSubject,
                );
            },
        );

        $this->app->scoped(
            TemplateStore::class,
            static function (Application $app): TemplateStore {
                $db = $app->make('db');

                $config = $app->bound('config') ? $app->make('config') : null;
                $rawTable = $config instanceof ConfigRepository
                    ? $config->get('form-builder.templates.table', 'form_templates')
                    : 'form_templates';
                $table = is_string($rawTable) && $rawTable !== '' ? $rawTable : 'form_templates';

                return new TemplateStore(
                    db: $db,
                    table: $table,
                );
            },
        );

        $this->app->scoped(
            AvailabilityGuard::class,
            static function (Application $app): AvailabilityGuard {
                $db = $app->bound('db') ? $app->make('db') : null;
                $config = $app->bound('config') ? $app->make('config') : null;
                $rawTable = $config instanceof ConfigRepository
                    ? $config->get('form-builder.availability.table', 'form_quota_counters')
                    : 'form_quota_counters';
                $table = is_string($rawTable) && $rawTable !== '' ? $rawTable : 'form_quota_counters';

                return new AvailabilityGuard(
                    db: $db instanceof ConnectionResolverInterface ? $db : null,
                    table: $table,
                );
            },
        );

        $this->app->scoped(
            ConsentSnapshotRecorder::class,
            static function (Application $app): ConsentSnapshotRecorder {
                $db = $app->bound('db') ? $app->make('db') : null;
                $config = $app->bound('config') ? $app->make('config') : null;
                $rawTable = $config instanceof ConfigRepository
                    ? $config->get('form-builder.compliance.consent_table', 'form_consent_snapshots')
                    : 'form_consent_snapshots';
                $table = is_string($rawTable) && $rawTable !== '' ? $rawTable : 'form_consent_snapshots';

                $rawSalt = $config instanceof ConfigRepository
                    ? $config->get('form-builder.compliance.ip_hash_salt')
                    : null;
                $salt = is_string($rawSalt) && trim($rawSalt) !== '' ? $rawSalt : null;

                return new ConsentSnapshotRecorder(
                    db: $db instanceof ConnectionResolverInterface ? $db : null,
                    table: $table,
                    ipHashSalt: $salt,
                );
            },
        );

        $this->app->scoped(
            DraftHandoffStore::class,
            static function (Application $app): DraftHandoffStore {
                $db = $app->bound('db') ? $app->make('db') : null;
                $config = $app->bound('config') ? $app->make('config') : null;
                $rawTable = $config instanceof ConfigRepository
                    ? $config->get('form-builder.drafts.handoff_table', 'form_draft_handoffs')
                    : 'form_draft_handoffs';
                $table = is_string($rawTable) && $rawTable !== '' ? $rawTable : 'form_draft_handoffs';

                return new DraftHandoffStore(
                    db: $db instanceof ConnectionResolverInterface ? $db : null,
                    table: $table,
                );
            },
        );

        $this->app->scoped(
            ReviewCommentStore::class,
            static function (Application $app): ReviewCommentStore {
                $db = $app->bound('db') ? $app->make('db') : null;
                $config = $app->bound('config') ? $app->make('config') : null;
                $rawTable = $config instanceof ConfigRepository
                    ? $config->get('form-builder.reviews.table', 'form_review_comments')
                    : 'form_review_comments';
                $table = is_string($rawTable) && $rawTable !== '' ? $rawTable : 'form_review_comments';

                return new ReviewCommentStore(
                    db: $db instanceof ConnectionResolverInterface ? $db : null,
                    table: $table,
                );
            },
        );

        $this->app->singleton(PresenceChannelAuthorizer::class);

        $this->app->scoped(
            PartialSubmissionStore::class,
            static function (Application $app): PartialSubmissionStore {
                $db = $app->bound('db') ? $app->make('db') : null;
                $config = $app->bound('config') ? $app->make('config') : null;
                $rawTable = $config instanceof ConfigRepository
                    ? $config->get('form-builder.partial_capture.table', 'form_partial_submissions')
                    : 'form_partial_submissions';
                $table = is_string($rawTable) && $rawTable !== '' ? $rawTable : 'form_partial_submissions';

                return new PartialSubmissionStore(
                    db: $db instanceof ConnectionResolverInterface ? $db : null,
                    table: $table,
                );
            },
        );

        $this->app->scoped(
            McpToolRegistry::class,
            static fn (Application $app): McpToolRegistry => new McpToolRegistry(
                registry: $app->make(FormBuilderRegistry::class),
                serializer: $app->make(SchemaSerializer::class),
                container: $app,
            ),
        );

        $this->app->scoped(
            McpDraftTool::class,
            static fn (Application $app): McpDraftTool => new McpDraftTool(
                toolRegistry: $app->make(McpToolRegistry::class),
                serializer: $app->make(SchemaSerializer::class),
                exporter: $app->make(JsonSchemaExporter::class),
                cleaner: new HiddenStateCleaner,
                validator: $app->make(FormValidator::class),
                drafts: $app->make(DraftManager::class),
                tenantContext: $app->make(TenantContext::class),
                spamGuard: $app->make(SpamGuard::class),
                container: $app,
            ),
        );

        $this->app->scoped(
            McpFormServer::class,
            static function (Application $app): McpFormServer {
                $config = $app->bound('config') ? $app->make('config') : null;
                $rawName = $config instanceof ConfigRepository
                    ? $config->get('form-builder.mcp.server_name', McpFormServer::DEFAULT_SERVER_NAME)
                    : McpFormServer::DEFAULT_SERVER_NAME;
                $rawVersion = $config instanceof ConfigRepository
                    ? $config->get('form-builder.mcp.server_version', McpFormServer::DEFAULT_SERVER_VERSION)
                    : McpFormServer::DEFAULT_SERVER_VERSION;

                return new McpFormServer(
                    draftTool: $app->make(McpDraftTool::class),
                    serverName: is_string($rawName) && trim($rawName) !== '' ? trim($rawName) : McpFormServer::DEFAULT_SERVER_NAME,
                    serverVersion: is_string($rawVersion) && trim($rawVersion) !== '' ? trim($rawVersion) : McpFormServer::DEFAULT_SERVER_VERSION,
                );
            },
        );

        // E03 Outbound Destinations, Health Tracking, Connections & Durable Idempotency.
        $this->app->scoped(
            DestinationHttpClientFactory::class,
            static function (Application $app): DestinationHttpClientFactory {
                $dnsResolver = $app->bound(DnsResolverContract::class)
                    ? $app->make(DnsResolverContract::class)
                    : null;

                return new DestinationHttpClientFactory(
                    dnsResolver: $dnsResolver,
                    urlGuard: $dnsResolver !== null ? null : $app->make(WebhookUrlGuard::class),
                );
            },
        );

        $this->app->scoped(
            DeliveryResponseClassifier::class,
            static function (Application $app): DeliveryResponseClassifier {
                $custom = $app->bound(FormBuilderRegistry::class)
                    ? $app->make(FormBuilderRegistry::class)->getDeliveryResponseClassifier()
                    : null;

                return new DeliveryResponseClassifier($custom);
            },
        );

        $this->app->scoped(
            EndpointHealthTracker::class,
            static function (Application $app): EndpointHealthTracker {
                $cache = $app->bound('cache.store') ? $app->make('cache.store') : null;

                return new EndpointHealthTracker($cache instanceof CacheRepository ? $cache : null);
            },
        );

        $this->app->scoped(
            EndpointHealthContract::class,
            static fn (Application $app): EndpointHealthContract => $app->make(EndpointHealthTracker::class),
        );

        $this->app->scoped(
            ConnectionManager::class,
            static function (Application $app): ConnectionManager {
                $manager = new ConnectionManager($app);

                if ($app->bound(FormBuilderRegistry::class)) {
                    foreach ($app->make(FormBuilderRegistry::class)->getConnectionProviders() as $driver => $callback) {
                        $manager->extend($driver, $callback);
                    }
                }

                return $manager;
            },
        );

        $this->app->scoped(
            DestinationRegistry::class,
            static fn (Application $app): DestinationRegistry => new DestinationRegistry($app),
        );

        $this->app->scoped(
            DeliveryService::class,
            static fn (Application $app): DeliveryService => new DeliveryService(
                registry: $app->make(DestinationRegistry::class),
                health: $app->make(EndpointHealthContract::class),
                classifier: $app->make(DeliveryResponseClassifier::class),
                httpFactory: $app->make(DestinationHttpClientFactory::class),
                connectionManager: $app->make(ConnectionManager::class),
            ),
        );

        $this->app->scoped(
            DeliveryLoggerContract::class,
            static fn (Application $app): DeliveryLoggerContract => $app->make(DeliveryService::class),
        );

        $this->app->scoped(
            DestinationDispatcher::class,
            static fn (Application $app): DestinationDispatcher => new DestinationDispatcher(
                registry: $app->make(DestinationRegistry::class),
                deliveryService: $app->make(DeliveryService::class),
            ),
        );

        $this->app->scoped(
            DatabaseIdempotencyStore::class,
            static function (Application $app): DatabaseIdempotencyStore {
                $config = $app->bound('config') ? $app->make('config') : null;
                $retentionRaw = $config instanceof ConfigRepository
                    ? $config->get('form-builder.integrations.offline.idempotency_retention_hours', 192)
                    : 192;
                $retentionHours = is_int($retentionRaw) && $retentionRaw >= 1
                    ? $retentionRaw
                    : (is_numeric($retentionRaw) && (int) $retentionRaw >= 1 ? (int) $retentionRaw : 192);
                $lockRaw = $config instanceof ConfigRepository
                    ? $config->get('form-builder.security.idempotency_lock_seconds', 60)
                    : 60;
                $lockSeconds = is_int($lockRaw) && $lockRaw >= 1
                    ? $lockRaw
                    : (is_numeric($lockRaw) && (int) $lockRaw >= 1 ? (int) $lockRaw : 60);

                return new DatabaseIdempotencyStore($retentionHours, $lockSeconds);
            },
        );

        $this->app->scoped(
            IdempotencyStoreContract::class,
            static function (Application $app): IdempotencyStoreContract {
                $config = $app->bound('config') ? $app->make('config') : null;
                $driver = $config instanceof ConfigRepository
                    ? $config->get('form-builder.security.idempotency_store', 'cache')
                    : 'cache';

                if ($driver === 'database') {
                    return $app->make(DatabaseIdempotencyStore::class);
                }

                $ttlRaw = $config instanceof ConfigRepository
                    ? $config->get('form-builder.security.idempotency_ttl_seconds', 86400)
                    : 86400;
                $ttlSeconds = is_int($ttlRaw) && $ttlRaw >= 1
                    ? $ttlRaw
                    : (is_numeric($ttlRaw) && (int) $ttlRaw >= 1 ? (int) $ttlRaw : 86400);
                $lockRaw = $config instanceof ConfigRepository
                    ? $config->get('form-builder.security.idempotency_lock_seconds', 30)
                    : 30;
                $lockSeconds = is_int($lockRaw) && $lockRaw >= 1
                    ? $lockRaw
                    : (is_numeric($lockRaw) && (int) $lockRaw >= 1 ? (int) $lockRaw : 30);
                $cache = $app->bound('cache.store') ? $app->make('cache.store') : null;

                return new CacheIdempotencyStore(
                    cache: $cache instanceof CacheRepository ? $cache : null,
                    ttlSeconds: $ttlSeconds,
                    lockSeconds: $lockSeconds,
                );
            },
        );

        // E02 Guest Resume, Conditional Notifications, Receipts & Suppression.
        $this->app->scoped(
            SuppressionList::class,
            static fn (): SuppressionList => new SuppressionList,
        );

        $this->app->scoped(
            GuestResumeService::class,
            static function (Application $app): GuestResumeService {
                $config = $app->bound('config') ? $app->make('config') : null;

                return new GuestResumeService(
                    drafts: $app->make(DraftManager::class),
                    suppressions: $app->make(SuppressionList::class),
                    config: $config instanceof ConfigRepository ? $config : null,
                    container: $app,
                );
            },
        );

        $this->app->scoped(
            ReceiptPdfRenderer::class,
            static function (Application $app): ReceiptPdfRenderer {
                $config = $app->bound('config') ? $app->make('config') : null;

                return new ReceiptPdfRenderer(
                    pdfs: $app->make(PdfManager::class),
                    htmlRenderer: $app->make(FormHtmlRenderer::class),
                    config: $config instanceof ConfigRepository ? $config : null,
                    container: $app,
                );
            },
        );

        $this->app->scoped(
            NotificationDispatcher::class,
            static function (Application $app): NotificationDispatcher {
                $config = $app->bound('config') ? $app->make('config') : null;
                $dispatcher = new NotificationDispatcher(
                    suppressions: $app->make(SuppressionList::class),
                    conditions: new ConditionEvaluator,
                    config: $config instanceof ConfigRepository ? $config : null,
                    container: $app,
                );

                if ($app->bound(FormBuilderRegistry::class)) {
                    $registry = $app->make(FormBuilderRegistry::class);
                    $dispatcher->setRecipientFilter($registry->getNotificationRecipientFilter());
                    $dispatcher->setMailerResolver($registry->getMailerResolver());
                }

                return $dispatcher;
            },
        );

        $this->app->scoped(
            SlackWebhookChannel::class,
            static function (Application $app): SlackWebhookChannel {
                $config = $app->bound('config') ? $app->make('config') : null;

                return new SlackWebhookChannel(
                    httpFactory: $app->make(DestinationHttpClientFactory::class),
                    dispatcher: $app->make(DestinationDispatcher::class),
                    config: $config instanceof ConfigRepository ? $config : null,
                );
            },
        );

        $this->app->scoped(
            TeamsWebhookChannel::class,
            static function (Application $app): TeamsWebhookChannel {
                $config = $app->bound('config') ? $app->make('config') : null;

                return new TeamsWebhookChannel(
                    httpFactory: $app->make(DestinationHttpClientFactory::class),
                    dispatcher: $app->make(DestinationDispatcher::class),
                    config: $config instanceof ConfigRepository ? $config : null,
                );
            },
        );

        // E10 Engine v2, Context Variables, Server Conditions, Native Constraints & Parity Tooling.
        $this->app->singleton(
            LocaleData::class,
            static fn (): LocaleData => LocaleData::default(),
        );

        $this->app->scoped(
            FunctionRegistry::class,
            static fn (): FunctionRegistry => new FunctionRegistry,
        );

        $this->app->scoped(
            ContextVariableResolver::class,
            static function (Application $app): ContextVariableResolver {
                $config = $app->bound('config') ? $app->make('config') : null;
                $maxBytesRaw = $config instanceof ConfigRepository
                    ? $config->get('form-builder.logic.context_variables.max_bytes', ContextVariableResolver::DEFAULT_MAX_BYTES)
                    : ContextVariableResolver::DEFAULT_MAX_BYTES;
                $maxBytes = is_int($maxBytesRaw) && $maxBytesRaw >= 1
                    ? $maxBytesRaw
                    : (is_numeric($maxBytesRaw) && (int) $maxBytesRaw >= 1 ? (int) $maxBytesRaw : ContextVariableResolver::DEFAULT_MAX_BYTES);

                $maxListRaw = $config instanceof ConfigRepository
                    ? $config->get('form-builder.logic.context_variables.max_list_items', ContextVariableResolver::DEFAULT_MAX_LIST_ITEMS)
                    : ContextVariableResolver::DEFAULT_MAX_LIST_ITEMS;
                $maxListItems = is_int($maxListRaw) && $maxListRaw >= 1
                    ? $maxListRaw
                    : (is_numeric($maxListRaw) && (int) $maxListRaw >= 1 ? (int) $maxListRaw : ContextVariableResolver::DEFAULT_MAX_LIST_ITEMS);

                $events = $app->bound('events') ? $app->make('events') : null;

                return new ContextVariableResolver(
                    events: $events instanceof EventDispatcher ? $events : null,
                    maxBytes: $maxBytes,
                    maxListItems: $maxListItems,
                );
            },
        );

        $this->app->scoped(
            ServerConditionEvaluator::class,
            static function (Application $app): ServerConditionEvaluator {
                $config = $app->bound('config') ? $app->make('config') : null;
                $cache = $app->bound('cache.store') ? $app->make('cache.store') : null;
                $events = $app->bound('events') ? $app->make('events') : null;
                $logger = $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null;

                $ttlRaw = $config instanceof ConfigRepository
                    ? $config->get('form-builder.logic.server_conditions.default_cache_ttl', 60)
                    : 60;
                $defaultCacheTtl = is_int($ttlRaw) && $ttlRaw >= 0
                    ? $ttlRaw
                    : (is_numeric($ttlRaw) && (int) $ttlRaw >= 0 ? (int) $ttlRaw : 60);

                $timeoutRaw = $config instanceof ConfigRepository
                    ? $config->get('form-builder.logic.server_conditions.timeout_ms', 3000)
                    : 3000;
                $timeoutMs = is_int($timeoutRaw) && $timeoutRaw >= 1
                    ? $timeoutRaw
                    : (is_numeric($timeoutRaw) && (int) $timeoutRaw >= 1 ? (int) $timeoutRaw : 3000);

                $dispatchEvents = $config instanceof ConfigRepository
                    && $config->get('form-builder.logic.server_conditions.dispatch_events', false) === true;

                return new ServerConditionEvaluator(
                    cache: $cache instanceof CacheRepository ? $cache : null,
                    container: $app,
                    events: $events instanceof EventDispatcher ? $events : null,
                    logger: $logger instanceof LoggerInterface ? $logger : null,
                    defaultCacheTtl: $defaultCacheTtl,
                    timeoutMs: $timeoutMs,
                    dispatchEvents: $dispatchEvents,
                );
            },
        );

        $this->app->singleton(NativeConstraintCompiler::class);
        $this->app->singleton(RepeaterCountValidator::class);
        $this->app->singleton(EngineRegistryExporter::class);

        $this->app->scoped(
            ParityRunner::class,
            static fn (Application $app): ParityRunner => new ParityRunner(
                formulaEvaluator: $app->make(FormulaEvaluator::class),
                localeData: $app->make(LocaleData::class),
                functions: $app->make(FunctionRegistry::class),
            ),
        );

        // Wave 4E: E07 Additional Fields, E08 Resumable Media & Transcoding, E09 Capacity, Quiz, Timers & Randomization.
        $this->bindScopedManager(
            AddressProviderManager::class,
            static fn (Application $app): AddressProviderManager => new AddressProviderManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getAddressProviders(),
        );

        $this->bindScopedManager(
            GeocoderManager::class,
            static fn (Application $app): GeocoderManager => new GeocoderManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getGeocoders(),
        );

        $this->bindScopedManager(
            PaymentManager::class,
            static fn (Application $app): PaymentManager => new PaymentManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getPaymentDrivers(),
        );

        $this->app->singleton(
            AmountCalculator::class,
            static fn (Application $app): AmountCalculator => new AmountCalculator(
                evaluator: $app->make(FormulaEvaluator::class),
            ),
        );

        $this->app->scoped(
            PaymentService::class,
            static function (Application $app): PaymentService {
                $events = $app->bound('events') ? $app->make('events') : null;

                return new PaymentService(
                    payments: $app->make(PaymentManager::class),
                    calculator: $app->make(AmountCalculator::class),
                    events: $events instanceof EventDispatcher ? $events : null,
                );
            },
        );

        $this->app->singleton(RecurrenceEngine::class);

        $this->app->singleton(
            RecurrenceSummarizer::class,
            static fn (Application $app): RecurrenceSummarizer => new RecurrenceSummarizer(
                engine: $app->make(RecurrenceEngine::class),
            ),
        );

        $this->app->singleton(UnitRegistry::class, static fn (): UnitRegistry => UnitRegistry::default());
        $this->app->singleton(UnitConverter::class);

        $this->bindScopedManager(
            ResumableUploadManager::class,
            static fn (Application $app): ResumableUploadManager => new ResumableUploadManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getResumableUploadDrivers(),
        );

        $this->app->scoped(
            FinalizeResumableUpload::class,
            static fn (Application $app): FinalizeResumableUpload => new FinalizeResumableUpload(
                manager: $app->make(ResumableUploadManager::class),
                ledger: $app->make(TempUploadRepositoryContract::class),
                scanCoordinator: $app->bound(ScanCoordinator::class) ? $app->make(ScanCoordinator::class) : null,
                container: $app,
            ),
        );

        $this->bindScopedManager(
            TranscoderManager::class,
            static fn (Application $app): TranscoderManager => new TranscoderManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getTranscoders(),
        );

        $this->bindScopedManager(
            CapacityManager::class,
            static fn (Application $app): CapacityManager => new CapacityManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getCapacityDrivers(),
        );

        $this->app->scoped(
            CapacityService::class,
            static fn (Application $app): CapacityService => new CapacityService(
                manager: $app->make(CapacityManager::class),
                config: $app->make('config'),
                container: $app,
            ),
        );

        $this->app->singleton(RandomizerService::class);

        $this->app->singleton(
            QuestionPoolDrawer::class,
            static fn (Application $app): QuestionPoolDrawer => new QuestionPoolDrawer(
                randomizer: $app->make(RandomizerService::class),
            ),
        );

        $this->app->scoped(
            QuizGrader::class,
            static fn (Application $app): QuizGrader => new QuizGrader(
                formulas: $app->make(FormulaEvaluator::class),
                container: $app,
            ),
        );

        $this->app->scoped(
            QuizService::class,
            static fn (Application $app): QuizService => new QuizService(
                grader: $app->make(QuizGrader::class),
                config: $app->make('config'),
                container: $app,
            ),
        );

        $this->app->scoped(
            TimerService::class,
            static fn (Application $app): TimerService => new TimerService(
                config: $app->make('config'),
            ),
        );

        $this->registerWave4FServices();
    }

    private function registerWave4FServices(): void
    {
        // E01 Workflows, Exports, Undo-Send & Historical Schema
        $this->app->scoped(
            WorkflowEngine::class,
            static fn (Application $app): WorkflowEngine => new WorkflowEngine(
                container: $app,
                events: $app->bound('events') ? $app->make('events') : null,
            ),
        );

        $this->app->scoped(
            SubmissionExporter::class,
            static fn (Application $app): SubmissionExporter => new SubmissionExporter($app),
        );
        $this->app->scoped(
            SubmissionExporterContract::class,
            static fn (Application $app): SubmissionExporterContract => $app->make(SubmissionExporter::class),
        );

        $this->app->scoped(
            UndoSendCoordinator::class,
            static fn (Application $app): UndoSendCoordinator => new UndoSendCoordinator(
                deferredStore: $app->make(DeferredSubmissionStore::class),
                db: $app->bound('db') ? $app->make('db') : null,
                container: $app,
            ),
        );

        $this->app->scoped(
            HistoricalSchemaResolver::class,
            static fn (Application $app): HistoricalSchemaResolver => new HistoricalSchemaResolver(
                archive: $app->make(SchemaArchiveContract::class),
                container: $app,
            ),
        );

        // E02 F4 Reminders, F5 Documents & F6 E-Signing
        $this->app->scoped(
            DraftReminderPlanner::class,
            static fn (Application $app): DraftReminderPlanner => new DraftReminderPlanner(
                registry: $app->make(FormBuilderRegistry::class),
                suppressions: $app->make(SuppressionList::class),
                resumes: $app->make(GuestResumeService::class),
                db: $app->make('db'),
                config: $app->bound('config') ? $app->make('config') : null,
                container: $app,
            ),
        );

        $this->app->scoped(
            DocumentTemplateManager::class,
            static fn (Application $app): DocumentTemplateManager => new DocumentTemplateManager($app),
        );

        $this->app->scoped(
            DocumentConverterManager::class,
            static fn (Application $app): DocumentConverterManager => new DocumentConverterManager($app),
        );

        $this->app->scoped(
            DocumentGenerator::class,
            static fn (Application $app): DocumentGenerator => new DocumentGenerator(
                templates: $app->make(DocumentTemplateManager::class),
                converters: $app->make(DocumentConverterManager::class),
                config: $app->bound('config') ? $app->make('config') : null,
                container: $app,
            ),
        );

        $this->app->scoped(
            SigningAuditLog::class,
            static fn (Application $app): SigningAuditLog => new SigningAuditLog($app),
        );

        $this->app->scoped(
            CompletionCertificate::class,
            static fn (Application $app): CompletionCertificate => new CompletionCertificate(
                pdfs: $app->make(PdfManager::class),
                auditLog: $app->make(SigningAuditLog::class),
                config: $app->bound('config') ? $app->make('config') : null,
                container: $app,
            ),
        );

        $this->app->scoped(
            EnvelopeService::class,
            static fn (Application $app): EnvelopeService => new EnvelopeService(
                auditLog: $app->make(SigningAuditLog::class),
                certificates: $app->make(CompletionCertificate::class),
                documents: $app->make(DocumentGenerator::class),
                suppressions: $app->make(SuppressionList::class),
                registry: $app->make(FormBuilderRegistry::class),
                config: $app->bound('config') ? $app->make('config') : null,
                container: $app,
            ),
        );

        // E03 OAuth PKCE & Offline Replay
        $this->app->scoped(
            OAuthStateStore::class,
            static function (Application $app): OAuthStateStore {
                $cache = $app->bound('cache.store') ? $app->make('cache.store') : null;

                return new OAuthStateStore($cache instanceof CacheRepository ? $cache : null);
            },
        );

        $this->app->scoped(
            OAuthConnectionService::class,
            static fn (Application $app): OAuthConnectionService => new OAuthConnectionService(
                connections: $app->make(ConnectionManager::class),
                stateStore: $app->make(OAuthStateStore::class),
                container: $app,
            ),
        );

        $this->app->scoped(
            OfflineSubmissionService::class,
            static function (Application $app): OfflineSubmissionService {
                $cache = $app->bound('cache.store') ? $app->make('cache.store') : null;

                return new OfflineSubmissionService(
                    idempotencyStore: $app->make(DatabaseIdempotencyStore::class),
                    container: $app,
                    cache: $cache instanceof CacheRepository ? $cache : null,
                    tenantContext: $app->make(TenantContext::class),
                );
            },
        );

        // E11 UX Patterns, Print, Embed, Branding, i18n, Conflicts & Filter Presets
        $this->app->singleton(TaskStatusResolver::class);
        $this->app->singleton(TaskStatusResolverContract::class, static fn (Application $app): TaskStatusResolverContract => $app->make(TaskStatusResolver::class));

        $this->app->singleton(ConditionDescriber::class);
        $this->app->singleton(ConditionDescriberContract::class, static fn (Application $app): ConditionDescriberContract => $app->make(ConditionDescriber::class));

        $this->app->scoped(
            BlankPrintRenderer::class,
            static fn (Application $app): BlankPrintRenderer => new BlankPrintRenderer(
                serializer: $app->make(SchemaSerializer::class),
                describer: $app->make(ConditionDescriberContract::class),
                brandingResolver: $app->make(BrandingResolver::class),
                container: $app,
            ),
        );

        $this->app->scoped(EmbedPolicy::class, static fn (Application $app): EmbedPolicy => new EmbedPolicy($app));
        $this->app->scoped(EmbedPolicyContract::class, static fn (Application $app): EmbedPolicyContract => $app->make(EmbedPolicy::class));

        $this->app->scoped(BrandingResolver::class, static fn (Application $app): BrandingResolver => new BrandingResolver($app));
        $this->app->scoped(BrandingResolverContract::class, static fn (Application $app): BrandingResolverContract => $app->make(BrandingResolver::class));

        $this->app->scoped(
            TranslationStoreManager::class,
            static fn (Application $app): TranslationStoreManager => new TranslationStoreManager($app),
        );
        $this->app->scoped(
            TranslationStoreContract::class,
            static function (Application $app): TranslationStoreContract {
                $store = $app->make(TranslationStoreManager::class)->driver();
                if (! $store instanceof TranslationStoreContract) {
                    throw new \InvalidArgumentException('Configured translation store must implement '.TranslationStoreContract::class.'.');
                }

                return $store;
            },
        );
        $this->app->scoped(
            TranslationOverlayBuilder::class,
            static fn (Application $app): TranslationOverlayBuilder => new TranslationOverlayBuilder(
                storeManager: $app->make(TranslationStoreManager::class),
                serializer: $app->make(SchemaSerializer::class),
                container: $app,
            ),
        );

        $this->app->scoped(
            ConflictResolver::class,
            static fn (Application $app): ConflictResolver => new ConflictResolver(
                serializer: $app->make(SchemaSerializer::class),
                container: $app,
            ),
        );
        $this->app->scoped(ConflictResolverContract::class, static fn (Application $app): ConflictResolverContract => $app->make(ConflictResolver::class));

        $this->app->scoped(
            FilterPresetRepository::class,
            static fn (Application $app): FilterPresetRepository => new FilterPresetRepository($app),
        );
        $this->app->scoped(FilterPresetRepositoryContract::class, static fn (Application $app): FilterPresetRepositoryContract => $app->make(FilterPresetRepository::class));

        // E12 Headless, Batching, Observability, Analytics & Experiments
        $this->app->singleton(HeadlessFormRegistry::class, static fn (Application $app): HeadlessFormRegistry => new HeadlessFormRegistry($app));
        $this->app->singleton(HeadlessFormRegistryContract::class, static fn (Application $app): HeadlessFormRegistryContract => $app->make(HeadlessFormRegistry::class));

        $this->app->scoped(
            HeadlessRequestGuard::class,
            static fn (Application $app): HeadlessRequestGuard => new HeadlessRequestGuard(
                headlessRegistry: $app->make(HeadlessFormRegistryContract::class),
                container: $app,
            ),
        );

        $this->app->scoped(TraceContext::class, static fn (): TraceContext => new TraceContext);

        $this->app->scoped(
            TracerContract::class,
            static function (Application $app): TracerContract {
                $config = $app->bound('config') ? $app->make('config') : null;
                $enabled = $config instanceof ConfigRepository && $config->get('form-builder.observability.otel.enabled', false) === true;

                if ($enabled && OpenTelemetryTracer::isAvailable()) {
                    return new OpenTelemetryTracer($app);
                }

                return new NullTracer;
            },
        );

        $this->app->scoped(
            SelectedHydrator::class,
            static fn (Application $app): SelectedHydrator => new SelectedHydrator(
                container: $app,
                tracer: $app->make(TracerContract::class),
                events: $app->bound('events') ? $app->make('events') : null,
            ),
        );

        $this->app->scoped(AnalyticsManager::class, static fn (Application $app): AnalyticsManager => new AnalyticsManager($app));
        $this->app->scoped(ExperimentsManager::class, static fn (Application $app): ExperimentsManager => new ExperimentsManager($app));
        $this->app->scoped(ExperimentResolver::class, static fn (Application $app): ExperimentResolver => new ExperimentResolver($app));
        $this->app->scoped(
            AnalyticsAggregator::class,
            static fn (Application $app): AnalyticsAggregator => new AnalyticsAggregator(
                connections: $app->bound('db') ? $app->make('db') : null,
                container: $app,
            ),
        );

        // E13 Dev Tooling, Snapshots, Docs, Preview-as & AI Helpers
        $this->app->scoped(SchemaSnapshotter::class, static fn (Application $app): SchemaSnapshotter => new SchemaSnapshotter($app));
        $this->app->scoped(SchemaSnapshotterContract::class, static fn (Application $app): SchemaSnapshotterContract => $app->make(SchemaSnapshotter::class));

        $this->app->scoped(DataDictionaryManager::class);
        $this->app->singleton(PreviewRegistry::class);

        $this->app->scoped(
            FormPreviewer::class,
            static fn (Application $app): FormPreviewer => new FormPreviewer(
                container: $app,
                serializer: $app->make(SchemaSerializer::class),
                tenantContext: $app->make(TenantContext::class),
            ),
        );

        $this->app->scoped(AiManager::class, static fn (Application $app): AiManager => new AiManager($app));
        $this->app->scoped(
            AiAccessGate::class,
            static function (Application $app): AiAccessGate {
                $gate = new AiAccessGate(
                    config: $app->bound('config') ? $app->make('config') : null,
                );

                if ($app->bound(FormBuilderRegistry::class)) {
                    $callback = $app->make(FormBuilderRegistry::class)->getAiEnableCallback();
                    if ($callback !== null) {
                        $gate->enableAiUsing($callback);
                    }
                }

                return $gate;
            },
        );
        $this->app->scoped(
            AiSourcePolicy::class,
            static fn (Application $app): AiSourcePolicy => new AiSourcePolicy(
                config: $app->bound('config') ? $app->make('config') : null,
            ),
        );
        $this->app->scoped(
            AiRunRecorder::class,
            static fn (Application $app): AiRunRecorder => new AiRunRecorder(
                config: $app->bound('config') ? $app->make('config') : null,
                events: $app->bound('events') ? $app->make('events') : null,
            ),
        );
        $this->app->singleton(PiiRedactorContract::class, static fn (): PiiRedactorContract => new PiiRedactor);
        $this->app->scoped(
            AiClassifier::class,
            static function (Application $app): AiClassifier {
                $cache = $app->bound('cache.store') ? $app->make('cache.store') : null;

                return new AiClassifier(
                    container: $app,
                    aiManager: $app->make(AiManager::class),
                    accessGate: $app->make(AiAccessGate::class),
                    sourcePolicy: $app->make(AiSourcePolicy::class),
                    runRecorder: $app->make(AiRunRecorder::class),
                    redactor: $app->make(PiiRedactorContract::class),
                    config: $app->bound('config') ? $app->make('config') : null,
                    cache: $cache instanceof CacheRepository ? $cache : null,
                    events: $app->bound('events') ? $app->make('events') : null,
                );
            },
        );
        $this->app->scoped(
            AiDocumentLookupProvider::class,
            static fn (Application $app): AiDocumentLookupProvider => new AiDocumentLookupProvider(
                aiManager: $app->make(AiManager::class),
                accessGate: $app->make(AiAccessGate::class),
                sourcePolicy: $app->make(AiSourcePolicy::class),
                runRecorder: $app->make(AiRunRecorder::class),
                tempUploads: $app->make(TempUploadStore::class),
                registry: $app->make(FormBuilderRegistry::class),
                validatorFactory: $app->make(ValidatorFactory::class),
                config: $app->bound('config') ? $app->make('config') : null,
                events: $app->bound('events') ? $app->make('events') : null,
            ),
        );
        $this->app->singleton(FormBlueprintValidator::class);
        $this->app->singleton(FormBlueprintGenerator::class);
    }

    public function boot(): void
    {
        ScalePresets::register();
        FormulaEvaluator::namespace('quiz', QuizFormulaNamespace::class);
        $this->bootPlugins();
        $this->app->booted(function (): void {
            $this->bootPlugins();
            $this->app->make(PluginRegistry::class)->freeze();

            $headlessRegistry = $this->app->make(HeadlessFormRegistry::class);
            $config = $this->app->bound('config') ? $this->app->make('config') : null;
            $configuredCachePath = $config instanceof ConfigRepository ? $config->get('form-builder.headless.cache_path') : null;
            $cachePath = is_string($configuredCachePath) && trim($configuredCachePath) !== ''
                ? trim($configuredCachePath)
                : $this->app->bootstrapPath('cache/form-builder.php');

            if (is_file($cachePath)) {
                $cached = require $cachePath;
                if (is_array($cached)) {
                    $headlessRegistry->loadCachedMap($cached);
                }
            }

            $shouldFreeze = ! $this->app->environment('testing')
                && (! $config instanceof ConfigRepository || $config->get('form-builder.octane.freeze_registries', true) === true);

            if ($shouldFreeze) {
                $headlessRegistry->freeze();
                $this->app->make(FormBuilderRegistry::class)->freeze();
            }
        });

        $this->registerMiddlewareAliases();
        $this->registerPolicies();
        $this->registerNotificationChannels();
        $this->loadRoutesFrom(__DIR__.'/../routes/form-builder.php');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'form-builder');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'form-builder');
        PulseCardRegistrar::register();

        $this->registerRateLimiters();
        $this->registerEventListeners();
        $this->registerExceptionRenderables();

        if ($this->app->runningInConsole()) {
            $timestamp = time();

            $this->publishes([
                __DIR__.'/../config/form-builder.php' => $this->app->configPath('form-builder.php'),
            ], 'form-builder-config');

            $this->publishesMigrations([
                __DIR__.'/../database/migrations/create_form_drafts_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp).'_create_form_drafts_table.php'),
                __DIR__.'/../database/migrations/create_form_autosaves_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 1).'_create_form_autosaves_table.php'),
                __DIR__.'/../database/migrations/create_form_revisions_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 2).'_create_form_revisions_table.php'),
                __DIR__.'/../database/migrations/create_form_templates_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 3).'_create_form_templates_table.php'),
                __DIR__.'/../database/migrations/create_form_deferred_submissions_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 4).'_create_form_deferred_submissions_table.php'),
                __DIR__.'/../database/migrations/create_form_schema_definitions_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 5).'_create_form_schema_definitions_table.php'),
                __DIR__.'/../database/migrations/create_form_telemetry_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 6).'_create_form_telemetry_table.php'),
                __DIR__.'/../database/migrations/create_form_quota_counters_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 7).'_create_form_quota_counters_table.php'),
                __DIR__.'/../database/migrations/create_form_consent_snapshots_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 8).'_create_form_consent_snapshots_table.php'),
                __DIR__.'/../database/migrations/create_form_draft_handoffs_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 9).'_create_form_draft_handoffs_table.php'),
                __DIR__.'/../database/migrations/create_form_review_comments_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 10).'_create_form_review_comments_table.php'),
                __DIR__.'/../database/migrations/create_form_partial_submissions_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 11).'_create_form_partial_submissions_table.php'),
                __DIR__.'/../database/migrations/create_form_submissions_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 12).'_create_form_submissions_table.php'),
                __DIR__.'/../database/migrations/create_form_schema_versions_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 13).'_create_form_schema_versions_table.php'),
                __DIR__.'/../database/migrations/create_form_temp_uploads_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 14).'_create_form_temp_uploads_table.php'),
                __DIR__.'/../database/migrations/add_edition_columns_to_form_base_tables.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 15).'_add_edition_columns_to_form_base_tables.php'),
                __DIR__.'/../database/migrations/create_form_bot_detection_stats_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 16).'_create_form_bot_detection_stats_table.php'),
                __DIR__.'/../database/migrations/create_form_invitations_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 17).'_create_form_invitations_table.php'),
                __DIR__.'/../database/migrations/create_form_submission_claims_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 18).'_create_form_submission_claims_table.php'),
                __DIR__.'/../database/migrations/create_form_verifications_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 19).'_create_form_verifications_table.php'),
                __DIR__.'/../database/migrations/create_form_subject_index_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 20).'_create_form_subject_index_table.php'),
                __DIR__.'/../database/migrations/create_form_legal_holds_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 21).'_create_form_legal_holds_table.php'),
                __DIR__.'/../database/migrations/create_form_retention_runs_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 22).'_create_form_retention_runs_table.php'),
                __DIR__.'/../database/migrations/create_form_retention_actions_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 23).'_create_form_retention_actions_table.php'),
                __DIR__.'/../database/migrations/create_form_dsr_requests_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 24).'_create_form_dsr_requests_table.php'),
                __DIR__.'/../database/migrations/create_form_field_access_logs_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 25).'_create_form_field_access_logs_table.php'),
                __DIR__.'/../database/migrations/create_form_guest_resumes_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 26).'_create_form_guest_resumes_table.php'),
                __DIR__.'/../database/migrations/create_form_notification_logs_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 27).'_create_form_notification_logs_table.php'),
                __DIR__.'/../database/migrations/create_form_notification_suppressions_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 28).'_create_form_notification_suppressions_table.php'),
                __DIR__.'/../database/migrations/create_form_destination_connections_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 29).'_create_form_destination_connections_table.php'),
                __DIR__.'/../database/migrations/create_form_destination_endpoints_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 30).'_create_form_destination_endpoints_table.php'),
                __DIR__.'/../database/migrations/create_form_webhook_deliveries_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 31).'_create_form_webhook_deliveries_table.php'),
                __DIR__.'/../database/migrations/create_form_webhook_delivery_attempts_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 32).'_create_form_webhook_delivery_attempts_table.php'),
                __DIR__.'/../database/migrations/create_form_idempotency_records_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 33).'_create_form_idempotency_records_table.php'),
                __DIR__.'/../database/migrations/create_form_upload_sessions_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 34).'_create_form_upload_sessions_table.php'),
                __DIR__.'/../database/migrations/create_form_capacity_pools_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 35).'_create_form_capacity_pools_table.php'),
                __DIR__.'/../database/migrations/create_form_capacity_claims_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 36).'_create_form_capacity_claims_table.php'),
                __DIR__.'/../database/migrations/create_form_quiz_attempts_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 37).'_create_form_quiz_attempts_table.php'),
                __DIR__.'/../database/migrations/create_form_timed_sessions_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 38).'_create_form_timed_sessions_table.php'),
                __DIR__.'/../database/migrations/create_form_payments_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 39).'_create_form_payments_table.php'),
                __DIR__.'/../database/migrations/create_form_payment_events_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 40).'_create_form_payment_events_table.php'),
                // Wave 4F (14 new -> 55 total, matching 000037..000050 order)
                __DIR__.'/../database/migrations/create_form_submission_transitions_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 41).'_create_form_submission_transitions_table.php'),
                __DIR__.'/../database/migrations/create_form_submission_approvals_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 42).'_create_form_submission_approvals_table.php'),
                __DIR__.'/../database/migrations/create_form_submission_exports_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 43).'_create_form_submission_exports_table.php'),
                __DIR__.'/../database/migrations/create_form_draft_reminders_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 44).'_create_form_draft_reminders_table.php'),
                __DIR__.'/../database/migrations/create_form_generated_documents_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 45).'_create_form_generated_documents_table.php'),
                __DIR__.'/../database/migrations/create_form_signing_envelopes_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 46).'_create_form_signing_envelopes_table.php'),
                __DIR__.'/../database/migrations/create_form_signing_signers_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 47).'_create_form_signing_signers_table.php'),
                __DIR__.'/../database/migrations/create_form_signing_events_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 48).'_create_form_signing_events_table.php'),
                __DIR__.'/../database/migrations/create_form_filter_presets_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 49).'_create_form_filter_presets_table.php'),
                __DIR__.'/../database/migrations/create_form_filter_preset_defaults_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 50).'_create_form_filter_preset_defaults_table.php'),
                __DIR__.'/../database/migrations/create_form_translations_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 51).'_create_form_translations_table.php'),
                __DIR__.'/../database/migrations/create_form_field_metrics_daily_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 52).'_create_form_field_metrics_daily_table.php'),
                __DIR__.'/../database/migrations/create_form_funnel_metrics_daily_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 53).'_create_form_funnel_metrics_daily_table.php'),
                __DIR__.'/../database/migrations/create_form_ai_runs_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 54).'_create_form_ai_runs_table.php'),
                // Post-v0.4.0 additive performance indexes (matching 000051)
                __DIR__.'/../database/migrations/add_wave4f_performance_indexes.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 55).'_add_wave4f_performance_indexes.php'),
            ], 'form-builder-migrations');

            $this->publishes([
                __DIR__.'/../resources/stubs/form-builder-sw.js' => $this->app->publicPath('sw-form-builder.js'),
            ], 'form-builder-sw');

            $this->publishes([
                __DIR__.'/../resources/moderation/wordlists' => $this->app->resourcePath('form-builder/moderation/wordlists'),
            ], 'form-builder-moderation');

            $this->publishes([
                __DIR__.'/../lang' => $this->app->langPath('vendor/form-builder'),
            ], 'form-builder-lang');

            $this->publishes([
                __DIR__.'/../stubs' => $this->app->basePath('stubs/form-builder'),
            ], 'form-builder-stubs');

            $commands = [
                AggregateAnalyticsCommand::class,
                ApplyRetentionCommand::class,
                ArchiveSchemasCommand::class,
                BotStatsCommand::class,
                CacheFormsCommand::class,
                CheckBotDetectionCommand::class,
                CheckFormsCommand::class,
                CheckSlaCommand::class,
                DiffFormsCommand::class,
                DocsFormsCommand::class,
                DocumentFieldsCommand::class,
                ExperimentReportCommand::class,
                ExpireTimersCommand::class,
                ExportSchemaCommand::class,
                ExportTranslationsCommand::class,
                FixtureFormCommand::class,
                GenerateTypesCommand::class,
                HashPasswordCommand::class,
                ImportTranslationsCommand::class,
                MakeFormCommand::class,
                MakeFormFieldCommand::class,
                MakeOptionProviderCommand::class,
                McpManifestCommand::class,
                PrivacyDsrOverdueCommand::class,
                PrivacyEraseCommand::class,
                PrivacyExportCommand::class,
                PrivacyMapCommand::class,
                PrivacyReindexCommand::class,
                ProcessSigningCommand::class,
                PruneAiRunsCommand::class,
                PruneBotStatsCommand::class,
                PruneDestinationsCommand::class,
                PruneDraftsCommand::class,
                PruneExportsCommand::class,
                PruneNotificationLogsCommand::class,
                PruneQuizAttemptsCommand::class,
                PruneSchemaVersionsCommand::class,
                PruneSubmissionsCommand::class,
                PruneTelemetryCommand::class,
                PruneUploadsCommand::class,
                PruneVerificationsCommand::class,
                PublishComponentCommand::class,
                QuarantineCommand::class,
                QuizRegradeCommand::class,
                ReconcilePaymentsCommand::class,
                ReindexSubmissionsCommand::class,
                ReleaseCapacityHoldsCommand::class,
                RotateDestinationSecretCommand::class,
                ScannerHealthCommand::class,
                ScanObjectCommand::class,
                SendDraftRemindersCommand::class,
                SnapshotFormsCommand::class,
                SweepDestinationsCommand::class,
                TranslationStatusCommand::class,
                UpgradeFormBuilderCommand::class,
                VerifyEnvelopeCommand::class,
            ];

            if ($this->app->environment(['local', 'testing'])) {
                $commands[] = EngineEvalCommand::class;
                $commands[] = EngineRegistryCommand::class;
            }

            $this->commands($commands);
        }
    }

    private function bootPlugins(): void
    {
        $pluginRegistry = $this->app->make(PluginRegistry::class);
        if ($pluginRegistry->isFrozen()) {
            return;
        }

        $config = $this->app->bound('config') ? $this->app->make('config') : null;
        $configuredPlugins = $config instanceof ConfigRepository
            ? $config->get('form-builder.plugins', [])
            : [];

        $registry = $this->app->make(FormBuilderRegistry::class);

        if (is_array($configuredPlugins)) {
            foreach ($configuredPlugins as $plugin) {
                if ($plugin instanceof FormPluginContract || is_string($plugin)) {
                    /** @var FormPluginContract|class-string<FormPluginContract> $plugin */
                    $pluginRegistry->register($plugin);
                }
            }
        }

        $pluginRegistry->registerAll($registry);
        $pluginRegistry->bootAll($registry);
    }

    private function registerMiddlewareAliases(): void
    {
        if (! $this->app->bound('router')) {
            return;
        }

        $router = $this->app->make('router');
        $router->aliasMiddleware('form-builder.bot', VerifyBotDetection::class);
        $router->aliasMiddleware('form-builder.invitation', HandleFormInvitation::class);
        $router->aliasMiddleware('form-builder.verify-webhook', VerifyWebhookSignature::class);
        $router->aliasMiddleware('form-builder.offline-replay', VerifyOfflineReplay::class);
        $router->aliasMiddleware('form-builder.flash', ShareFormBuilderFlash::class);
        $router->aliasMiddleware('form-builder.context', AttachFormBuilderContext::class);
    }

    private function registerPolicies(): void
    {
        if (! $this->app->bound(GateContract::class)) {
            return;
        }

        Gate::policy(FormSubmission::class, FormSubmissionPolicy::class);
        Gate::policy(FormFilterPreset::class, FilterPresetPolicy::class);
    }

    private function registerNotificationChannels(): void
    {
        $app = $this->app;

        Notification::resolved(static function (ChannelManager $channels) use ($app): void {
            $channels->extend('slack_webhook', static fn (): SlackWebhookChannel => $app->make(SlackWebhookChannel::class));
            $channels->extend('teams', static fn (): TeamsWebhookChannel => $app->make(TeamsWebhookChannel::class));
        });
    }

    private function registerEventListeners(): void
    {
        $app = $this->app;

        Event::listen(SubmissionDeleted::class, static function (SubmissionDeleted $event) use ($app): void {
            $submission = $event->submission;
            OnePerEmailConstraint::releaseForSubmission($submission->id);

            if ($app->bound(SubjectIndexer::class)) {
                $app->make(SubjectIndexer::class)->deleteForRecord(
                    SubmissionsPrivacyResource::RESOURCE_NAME,
                    $submission->id,
                    $submission->tenant_id,
                );
            }

            if ($app->bound(CapacityService::class)) {
                (new ReleaseCapacityOnSubmissionStatus(
                    capacity: $app->make(CapacityService::class),
                    config: $app->make('config'),
                ))->handle($event);
            }

            if (Schema::hasTable(FormWebhookDelivery::configuredTable())) {
                FormWebhookDelivery::query()
                    ->forTenant($submission->tenant_id)
                    ->where('submission_id', $submission->id)
                    ->whereIn('status', [DeliveryStatus::Pending->value, DeliveryStatus::Retrying->value])
                    ->update([
                        'status' => DeliveryStatus::Cancelled->value,
                        'next_attempt_at' => null,
                        'completed_at' => now('UTC'),
                    ]);
            }
        });

        Event::listen(SubmissionProcessed::class, static function (SubmissionProcessed $event) use ($app): void {
            if (! $app->bound(NotificationDispatcher::class) || ! $app->bound(FormBuilderRegistry::class)) {
                return;
            }

            $submission = $event->submission;
            $form = null;
            $registry = $app->make(FormBuilderRegistry::class);

            if ($submission->form_class !== null && class_exists($submission->form_class) && is_subclass_of($submission->form_class, AbstractForm::class)) {
                $resolved = $app->make($submission->form_class);
                if ($resolved instanceof AbstractForm) {
                    $form = $resolved;
                }
            } elseif ($submission->form_key !== '' && $registry->hasForm($submission->form_key)) {
                $form = $registry->resolve($submission->form_key);
            }

            if (! $form instanceof AbstractForm) {
                return;
            }

            $config = $form->getConfig();
            $rules = $config->getNotificationRules();
            $receipt = $config->getReceipt();
            if ($receipt !== null) {
                $rules[] = $receipt->toNotificationRule($form);
            }

            if ($rules === []) {
                return;
            }

            $app->make(NotificationDispatcher::class)->dispatch(
                form: $form,
                submission: $submission,
                trigger: NotificationTrigger::processed(),
                rules: $rules,
            );
        });

        Event::listen(SubjectDataErased::class, static function (SubjectDataErased $event) use ($app): void {
            if ($app->bound(CapacityService::class) && $event->erasedSubmissionIds !== []) {
                (new ReleaseCapacityOnSubmissionStatus(
                    capacity: $app->make(CapacityService::class),
                    config: $app->make('config'),
                ))->handle($event);
            }

            if (
                $event->erasedSubmissionIds === []
                || ! $app->bound('config')
                || $app->make('config')->get('form-builder.integrations.enabled', false) !== true
                || ! $app->bound(DestinationDispatcher::class)
                || ! $app->bound(FormBuilderRegistry::class)
                || ! Schema::hasTable(FormWebhookDelivery::configuredTable())
            ) {
                return;
            }

            $registry = $app->make(FormBuilderRegistry::class);
            $dispatcher = $app->make(DestinationDispatcher::class);
            /** @var array<string, true> $seen */
            $seen = [];

            foreach (array_chunk(array_values(array_unique($event->erasedSubmissionIds)), 500) as $chunk) {
                $rows = FormWebhookDelivery::query()
                    ->select(['form_key', 'submission_id', 'tenant_id'])
                    ->forTenant($event->tenantId)
                    ->whereIn('submission_id', $chunk)
                    ->distinct()
                    ->get();

                foreach ($rows as $row) {
                    $formKey = $row->form_key;
                    $submissionId = is_string($row->submission_id) ? $row->submission_id : '';
                    if ($formKey === '' || $submissionId === '' || ! $registry->hasForm($formKey)) {
                        continue;
                    }

                    $tenantId = is_string($row->tenant_id) ? $row->tenant_id : $event->tenantId;
                    $dedupeKey = $formKey.'|'.$submissionId.'|'.($tenantId ?? '');
                    if (isset($seen[$dedupeKey])) {
                        continue;
                    }
                    $seen[$dedupeKey] = true;

                    $form = $registry->resolve($formKey);
                    $erasureDestinations = array_values(array_filter(
                        $form->getConfig()->getOutboundDestinations(),
                        static fn ($dest): bool => in_array(DestinationEvent::SubmissionErased, $dest->toEndpointConfig()->events, true),
                    ));

                    if ($erasureDestinations === []) {
                        continue;
                    }

                    $snapshot = new DestinationPayloadSnapshot(
                        event: DestinationEvent::SubmissionErased,
                        formKey: $formKey,
                        formVersion: $form->version(),
                        schemaHash: null,
                        data: [
                            'submissionId' => $submissionId,
                            'requestId' => $event->requestId,
                        ],
                        tenantId: $tenantId,
                        submissionId: $submissionId,
                        subjectRef: 'erasure:'.$event->requestId.':'.$submissionId,
                        subjectRevision: '1',
                        triggeredBy: 'privacy',
                    );

                    $dispatcher->dispatch(
                        destinations: $erasureDestinations,
                        payload: $snapshot,
                        afterCommit: false,
                    );
                }
            }
        });

        Event::listen(SubmissionReceived::class, static function (SubmissionReceived $event) use ($app): void {
            if (! $app->bound(SubjectIndexer::class) || ! $app->bound(FormBuilderRegistry::class)) {
                return;
            }

            $submission = $event->submission;
            $rawPayload = $submission->payload;
            /** @var array<string, mixed> $values */
            $values = is_array($rawPayload) ? $rawPayload : [];

            $extra = [];
            if (is_string($submission->guest_email) && trim($submission->guest_email) !== '') {
                $extra[] = [
                    'type' => SubjectIdentifierType::Email->value,
                    'value' => $submission->guest_email,
                    'fieldPath' => null,
                    'role' => 'subject',
                ];
            }

            $nodes = [];
            $registry = $app->make(FormBuilderRegistry::class);
            if ($submission->form_class !== null && class_exists($submission->form_class) && is_subclass_of($submission->form_class, AbstractForm::class)) {
                $form = $app->make($submission->form_class);
                if ($form instanceof AbstractForm) {
                    $nodes = $form->resolvedSchema();
                }
            } elseif ($submission->form_key !== '' && $registry->hasForm($submission->form_key)) {
                $nodes = $registry->resolve($submission->form_key)->resolvedSchema();
            }

            $indexMentions = $app->bound('config')
                && $app->make('config')->get('form-builder.privacy.dsr.index_mentions', false) === true;

            $indexer = $app->make(SubjectIndexer::class);
            if ($extra === [] && ! $indexer->hasIndexableFields($nodes, $indexMentions)) {
                return;
            }

            $indexer->indexPayload(
                resource: SubmissionsPrivacyResource::RESOURCE_NAME,
                recordId: $submission->id,
                tenantId: $submission->tenant_id,
                nodes: $nodes,
                values: $values,
                extraIdentifiers: $extra,
            );
        });
    }

    private function registerExceptionRenderables(): void
    {
        if (! $this->app->bound(ExceptionHandler::class)) {
            return;
        }

        /** @var ExceptionHandler $handler */
        $handler = $this->app->make(ExceptionHandler::class);
        if (! method_exists($handler, 'renderable')) {
            return;
        }

        $handler->renderable(static function (TokenMismatchException $exception, Request $request): ?JsonResponse {
            if ($request->header('X-Form-Builder') !== '1') {
                return null;
            }

            return self::csrfMismatchJsonResponse();
        });

        // Laravel's Handler::prepareException() wraps TokenMismatchException in HttpException(419).
        $handler->renderable(static function (HttpExceptionInterface $exception, Request $request): ?JsonResponse {
            if ($request->header('X-Form-Builder') !== '1' || $exception->getStatusCode() !== 419) {
                return null;
            }

            return self::csrfMismatchJsonResponse();
        });

        $handler->renderable(static function (AuthenticationException $exception, Request $request): ?JsonResponse {
            if ($request->header('X-Form-Builder') !== '1') {
                return null;
            }

            $key = 'form-builder::form-builder.errors.unauthenticated';
            $translated = trans($key);
            $message = is_string($translated) && $translated !== '' && $translated !== $key
                ? $translated
                : 'Your session has expired. Please sign in again.';

            return new JsonResponse([
                'error' => FormErrorCode::Unauthenticated->value,
                'code' => FormErrorCode::Unauthenticated->value,
                'message' => $message,
            ], Response::HTTP_UNAUTHORIZED, [
                'Cache-Control' => 'no-store',
            ]);
        });
    }

    private static function csrfMismatchJsonResponse(): JsonResponse
    {
        $key = 'form-builder::form-builder.errors.csrf_token_mismatch';
        $translated = trans($key);
        $message = is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : 'Your session has expired. Please refresh and try again.';

        return new JsonResponse([
            'error' => 'csrf_token_mismatch',
            'code' => 'csrf_token_mismatch',
            'message' => $message,
        ], 419, [
            'Cache-Control' => 'no-store',
        ]);
    }

    private function registerRateLimiters(): void
    {
        $app = $this->app;
        $config = $app->bound('config') ? $app->make('config') : null;
        $configured = $config instanceof ConfigRepository
            ? $config->get('form-builder.security.rate_limits', [])
            : [];

        foreach (self::DEFAULT_RATE_LIMITS as $bucket => $defaultSpec) {
            $rawSpec = is_array($configured) && is_string($configured[$bucket] ?? null)
                ? $configured[$bucket]
                : $defaultSpec;

            [$maxAttempts, $decayMinutes] = $this->parseRateLimit($rawSpec, $defaultSpec);

            RateLimiter::for("form-builder.{$bucket}", static function (Request $request) use ($app, $bucket, $maxAttempts, $decayMinutes): Limit|array {
                if ($bucket === 'submission-lookup') {
                    // Never include untrusted route {formKey} or unverified tenant header in lookup rate-limit keys.
                    $ipKey = 'ip:'.($request->ip() ?? 'anonymous');
                    $userId = $request->user()?->getAuthIdentifier();
                    if (is_scalar($userId) && (string) $userId !== '') {
                        return [
                            Limit::perMinutes($decayMinutes, $maxAttempts)->by('lookup:u:'.(string) $userId),
                            Limit::perMinutes($decayMinutes, $maxAttempts)->by('lookup:'.$ipKey),
                        ];
                    }

                    return Limit::perMinutes($decayMinutes, $maxAttempts)->by('lookup:'.$ipKey);
                }

                $routeFormKey = $request->route('formKey');
                $formKey = is_string($routeFormKey) && $routeFormKey !== '' ? $routeFormKey : 'global';

                $actor = $request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'anonymous';
                $actorKey = is_scalar($actor) ? (string) $actor : 'anonymous';

                $tenantKey = null;
                if ($app->bound(TenantContext::class)) {
                    try {
                        $tenantKey = $app->make(TenantContext::class)->resolveNormalized($request, enforceStrict: false);
                    } catch (InvalidTenantContextException) {
                        $tenantKey = null;
                    }
                }

                $limitKey = $tenantKey !== null
                    ? $tenantKey.'|'.$actorKey.'|'.$formKey
                    : $actorKey.'|'.$formKey;

                return Limit::perMinutes($decayMinutes, $maxAttempts)->by($limitKey);
            });
        }
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function parseRateLimit(string $spec, string $fallback): array
    {
        $parts = array_map('trim', explode(',', $spec));
        $max = is_numeric($parts[0]) ? max(1, (int) $parts[0]) : null;
        $decay = isset($parts[1]) && is_numeric($parts[1]) ? max(1, (int) $parts[1]) : 1;

        if ($max === null) {
            $fallbackParts = array_map('trim', explode(',', $fallback));
            $max = max(1, (int) $fallbackParts[0]);
            $decay = max(1, (int) ($fallbackParts[1] ?? 1));
        }

        return [$max, $decay];
    }

    /**
     * @template TManager of Manager
     *
     * @param  class-string<TManager>  $managerClass
     * @param  callable(Application): TManager  $factory
     * @param  callable(FormBuilderRegistry): array<string, \Closure>  $driversResolver
     */
    private function bindScopedManager(string $managerClass, callable $factory, callable $driversResolver): void
    {
        $this->app->scoped(
            $managerClass,
            static function (Application $app) use ($factory, $driversResolver): Manager {
                $manager = $factory($app);

                if ($app->bound(FormBuilderRegistry::class)) {
                    foreach ($driversResolver($app->make(FormBuilderRegistry::class)) as $name => $callback) {
                        $manager->extend($name, $callback);
                    }
                }

                return $manager;
            },
        );
    }

    /**
     * @return list<string>
     */
    private static function readStringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $items = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $items[] = trim($entry);
            }
        }

        return $items;
    }
}
