<?php

declare(strict_types=1);

namespace Eidos\Forms\Facades;

use Closure;
use DateTimeInterface;
use Eidos\Forms\Access\InvitationManager;
use Eidos\Forms\Actions\AbstractAction;
use Eidos\Forms\Address\AddressProviderManager;
use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\Capacity\CapacityManager;
use Eidos\Forms\Contracts\AutosaveDriverContract;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\DestinationDriverContract;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Contracts\FormPluginContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Destinations\Connections\ConnectionManager;
use Eidos\Forms\Destinations\DeliveryService;
use Eidos\Forms\Destinations\DestinationDispatcher;
use Eidos\Forms\Destinations\DestinationRegistry;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\BotDetection\BotDetectionManager;
use Eidos\Forms\Drivers\Destination\DestinationManager;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Drivers\Draft\DraftRecord;
use Eidos\Forms\Drivers\Moderation\ModerationManager;
use Eidos\Forms\Drivers\Pdf\PdfManager;
use Eidos\Forms\Drivers\Schema\SchemaManager;
use Eidos\Forms\Drivers\Sms\SmsManager;
use Eidos\Forms\Drivers\Spam\SpamManager;
use Eidos\Forms\Drivers\Telemetry\TelemetryManager;
use Eidos\Forms\Duplicates\DuplicateDetectionService;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Geocode\GeocoderManager;
use Eidos\Forms\Logic\ContextVariableResolver;
use Eidos\Forms\Logic\FunctionRegistry;
use Eidos\Forms\Logic\ServerConditionEvaluator;
use Eidos\Forms\Media\TranscoderManager;
use Eidos\Forms\Moderation\ModerationService;
use Eidos\Forms\Notifications\Models\FormNotificationSuppression;
use Eidos\Forms\Notifications\NotificationDispatcher;
use Eidos\Forms\Notifications\SuppressionList;
use Eidos\Forms\Payments\PaymentManager;
use Eidos\Forms\Persistence\Media\MediaAdapterManager;
use Eidos\Forms\Plugins\PluginRegistry;
use Eidos\Forms\Privacy\PrivacyManager;
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Scanning\FileScannerManager;
use Eidos\Forms\Submissions\SubmissionQuery;
use Eidos\Forms\Testing\TestableForm;
use Eidos\Forms\Uploads\ResumableUploadManager;
use Eidos\Forms\Verification\VerificationManager;
use Eidos\Forms\Verification\VerificationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;

/**
 * @method static FormBuilderRegistry register(class-string<AbstractForm> $formClass, ?string $key = null)
 * @method static AbstractForm resolve(string $formKey, ?Model $subject = null)
 * @method static array<string, class-string<AbstractForm>> all()
 * @method static bool hasForm(string $formKey)
 * @method static FormBuilderRegistry registerField(string $alias, class-string<NodeContract> $class)
 * @method static array<string, class-string<NodeContract>> getFields()
 * @method static FormBuilderRegistry registerLayout(string $alias, class-string<ContainerContract> $class)
 * @method static array<string, class-string<ContainerContract>> getLayouts()
 * @method static FormBuilderRegistry registerAction(string $alias, class-string<AbstractAction> $class)
 * @method static array<string, class-string<AbstractAction>> getActions()
 * @method static FormBuilderRegistry registerOptionProvider(string $alias, class-string<OptionProviderContract> $class)
 * @method static array<string, class-string<OptionProviderContract>> getOptionProviders()
 * @method static FormBuilderRegistry registerDraftDriver(string $name, Closure $callback)
 * @method static FormBuilderRegistry registerAutosaveDriver(string $name, Closure $callback)
 * @method static FormBuilderRegistry registerDestinationDriver(string $name, Closure $callback)
 * @method static array<string, Closure> getDraftDrivers()
 * @method static array<string, Closure> getAutosaveDrivers()
 * @method static array<string, Closure> getDestinationDrivers()
 * @method static FormBuilderRegistry plugin(FormPluginContract|class-string<FormPluginContract> $plugin)
 * @method static FormBuilderRegistry registerPlugin(FormPluginContract|class-string<FormPluginContract> $plugin)
 * @method static array<string, FormPluginContract> getPlugins()
 * @method static PluginRegistry pluginRegistry()
 * @method static FormBuilderRegistry registerSchemaDriver(string $name, Closure $callback)
 * @method static FormBuilderRegistry registerSpamDriver(string $name, Closure $callback)
 * @method static FormBuilderRegistry registerPdfDriver(string $name, Closure $callback)
 * @method static FormBuilderRegistry registerTelemetryDriver(string $name, Closure $callback)
 * @method static FormBuilderRegistry registerMediaAdapter(string $name, Closure $callback)
 * @method static FormBuilderRegistry registerFileScanner(string $name, Closure $callback)
 * @method static array<string, Closure> getSchemaDrivers()
 * @method static array<string, Closure> getSpamDrivers()
 * @method static array<string, Closure> getPdfDrivers()
 * @method static array<string, Closure> getTelemetryDrivers()
 * @method static array<string, Closure> getMediaAdapters()
 * @method static array<string, Closure> getFileScanners()
 * @method static SchemaManager schemaManager()
 * @method static SpamManager spamManager()
 * @method static BotDetectionManager botDetectionManager()
 * @method static BotDetectionGuard botDetectionGuard()
 * @method static InvitationManager invitationManager()
 * @method static SmsManager smsManager()
 * @method static VerificationManager verificationManager()
 * @method static VerificationService verificationService()
 * @method static VerificationService fakeVerification()
 * @method static ModerationManager moderationManager()
 * @method static ModerationService moderationService()
 * @method static DuplicateDetectionService duplicateDetectionService()
 * @method static PrivacyManager privacyManager()
 * @method static PdfManager pdfManager()
 * @method static TelemetryManager telemetryManager()
 * @method static MediaAdapterManager mediaAdapterManager()
 * @method static FileScannerManager fileScannerManager()
 * @method static FormBuilderRegistry registerPaymentDriver(string $name, Closure $callback)
 * @method static array<string, Closure> getPaymentDrivers()
 * @method static PaymentManager paymentManager()
 * @method static FormBuilderRegistry registerAddressProvider(string $name, Closure $callback)
 * @method static array<string, Closure> getAddressProviders()
 * @method static AddressProviderManager addressProviderManager()
 * @method static FormBuilderRegistry registerGeocoder(string $name, Closure $callback)
 * @method static array<string, Closure> getGeocoders()
 * @method static GeocoderManager geocoderManager()
 * @method static FormBuilderRegistry registerResumableUploadDriver(string $name, Closure $callback)
 * @method static array<string, Closure> getResumableUploadDrivers()
 * @method static ResumableUploadManager resumableUploadManager()
 * @method static FormBuilderRegistry registerTranscoder(string $name, Closure $callback)
 * @method static array<string, Closure> getTranscoders()
 * @method static TranscoderManager transcoderManager()
 * @method static FormBuilderRegistry registerCapacityDriver(string $name, Closure $callback)
 * @method static array<string, Closure> getCapacityDrivers()
 * @method static CapacityManager capacityManager()
 * @method static SubmissionQuery submissions(string|AbstractForm $form, int|string|null $tenantId = null)
 * @method static DraftManager draftManager()
 * @method static AutosaveManager autosaveManager()
 * @method static DestinationManager destinationManager()
 * @method static DraftDriverContract draftDriver(?string $name = null)
 * @method static AutosaveDriverContract autosaveDriver(?string $name = null)
 * @method static DestinationDriverContract destinationDriver(?string $name = null)
 * @method static FormBuilderRegistry registerConnectionProvider(string $driver, Closure $callback)
 * @method static array<string, Closure> getConnectionProviders()
 * @method static FormBuilderRegistry classifyDeliveryResponseUsing(?Closure $callback)
 * @method static Closure|null getDeliveryResponseClassifier()
 * @method static FormBuilderRegistry notificationRecipientsUsing(?Closure $callback)
 * @method static Closure|null getNotificationRecipientFilter()
 * @method static FormBuilderRegistry mailerUsing(?Closure $callback)
 * @method static Closure|null getMailerResolver()
 * @method static FormNotificationSuppression suppress(string $email, string $reason, string $scope = FormNotificationSuppression::SCOPE_ALL, int|string|null $tenantId = null)
 * @method static mixed withinTenant(int|string|null $tenantId, Closure $callback)
 * @method static DestinationRegistry destinationRegistry()
 * @method static DestinationDispatcher destinationDispatcher()
 * @method static ConnectionManager connectionManager()
 * @method static DeliveryService deliveryService()
 * @method static GuestResumeService guestResumeService()
 * @method static NotificationDispatcher notificationDispatcher()
 * @method static SuppressionList suppressionList()
 * @method static ContextVariableResolver contextVariableResolver()
 * @method static ServerConditionEvaluator serverConditionEvaluator()
 * @method static FunctionRegistry functionRegistry()
 * @method static FormBuilderRegistry resolveTenantUsing(?Closure $callback)
 * @method static Closure|null getTenantResolverCallback()
 * @method static FormBuilderRegistry initializeTenantForJobUsing(?Closure $callback)
 * @method static Closure|null getJobTenantInitializer()
 * @method static int|string|null resolveTenantId(?Request $request = null)
 * @method static string schemaToken(class-string<AbstractForm> $formClass, ?Model $subject = null, ?Request $request = null)
 * @method static string signedGuestUrl(class-string<AbstractForm> $formClass, DateTimeInterface $expires, array<string, mixed> $context = [], bool $singleUse = false, ?string $routeName = null)
 * @method static string signedDraftHandoffUrl(DraftRecord $draft, DateTimeInterface $expires, ?string $stage = null, ?string $toRole = null, ?string $toOwnerKey = null)
 * @method static void registerPresenceChannel(?Closure $authorizer = null)
 * @method static Closure|null getPresenceChannelAuthorizer()
 * @method static TestableForm test(class-string<AbstractForm> $formClass)
 * @method static FormBuilderRegistry freeze()
 * @method static bool isFrozen()
 * @method static FormBuilderRegistry previewPersonas(array<string, Closure|\Illuminate\Contracts\Auth\Authenticatable|null> $personas)
 * @method static FormBuilderRegistry resolvePreviewSubjectUsing(Closure $resolver)
 * @method static FormBuilderRegistry searchPreviewSubjectsUsing(Closure $searcher)
 * @method static FormBuilderRegistry enableAiUsing(Closure $callback)
 *
 * @see FormBuilderRegistry
 */
final class FormBuilder extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return FormBuilderRegistry::class;
    }
}
