<?php

declare(strict_types=1);

namespace Eidos\Forms;

use Closure;
use DateTimeInterface;
use Eidos\Forms\Access\InvitationManager;
use Eidos\Forms\Actions\AbstractAction;
use Eidos\Forms\Address\AddressProviderManager;
use Eidos\Forms\Ai\AiAccessGate;
use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\Broadcasting\PresenceChannelAuthorizer;
use Eidos\Forms\Capacity\CapacityManager;
use Eidos\Forms\Collaboration\DraftHandoffStore;
use Eidos\Forms\Contracts\AutosaveDriverContract;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\DestinationDriverContract;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Contracts\FormPluginContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Destinations\Connections\ConnectionManager;
use Eidos\Forms\Destinations\DeliveryResponseClassifier;
use Eidos\Forms\Destinations\DeliveryService;
use Eidos\Forms\Destinations\DestinationDispatcher;
use Eidos\Forms\Destinations\DestinationRegistry;
use Eidos\Forms\DevTools\Preview\PreviewRegistry;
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
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Exceptions\RegistryFrozenException;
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
use Eidos\Forms\Submissions\SubmissionIndexer;
use Eidos\Forms\Submissions\SubmissionQuery;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Testing\TestableForm;
use Eidos\Forms\Uploads\ResumableUploadManager;
use Eidos\Forms\Verification\VerificationManager;
use Eidos\Forms\Verification\VerificationService;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

final class FormBuilderRegistry
{
    private readonly Container $container;

    /** @var array<string, class-string<AbstractForm>> */
    private array $forms = [];

    /** @var array<string, class-string<NodeContract>> */
    private array $fields = [];

    /** @var array<string, class-string<ContainerContract>> */
    private array $layouts = [];

    /** @var array<string, class-string<AbstractAction>> */
    private array $actions = [];

    /** @var array<string, class-string<OptionProviderContract>> */
    private array $optionProviders = [];

    /** @var array<string, Closure> */
    private array $draftDrivers = [];

    /** @var array<string, Closure> */
    private array $autosaveDrivers = [];

    /** @var array<string, Closure> */
    private array $destinationDrivers = [];

    /** @var array<string, Closure> */
    private array $schemaDrivers = [];

    /** @var array<string, Closure> */
    private array $spamDrivers = [];

    /** @var array<string, Closure> */
    private array $pdfDrivers = [];

    /** @var array<string, Closure> */
    private array $telemetryDrivers = [];

    /** @var array<string, Closure> */
    private array $mediaAdapters = [];

    /** @var array<string, Closure> */
    private array $fileScanners = [];

    /** @var array<string, Closure> */
    private array $botDetectors = [];

    /** @var array<string, Closure> */
    private array $smsDrivers = [];

    /** @var array<string, Closure> */
    private array $verificationChannels = [];

    /** @var array<string, Closure> */
    private array $moderators = [];

    /** @var array<string, Closure> */
    private array $connectionProviders = [];

    /** @var array<string, Closure> */
    private array $paymentDrivers = [];

    /** @var array<string, Closure> */
    private array $addressProviders = [];

    /** @var array<string, Closure> */
    private array $geocoders = [];

    /** @var array<string, Closure> */
    private array $resumableUploadDrivers = [];

    /** @var array<string, Closure> */
    private array $transcoders = [];

    /** @var array<string, Closure> */
    private array $capacityDrivers = [];

    private ?PluginRegistry $fallbackPluginRegistry = null;

    private ?Closure $tenantResolver = null;

    private ?Closure $jobTenantInitializer = null;

    private ?Closure $presenceChannelAuthorizer = null;

    private ?Closure $notificationRecipientFilter = null;

    private ?Closure $mailerResolver = null;

    private ?Closure $deliveryResponseClassifier = null;

    /** @var (Closure(?string, AbstractForm): bool)|null */
    private ?Closure $aiEnableCallback = null;

    private bool $frozen = false;

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
        $this->seedConfiguredForms();
    }

    public function freeze(): self
    {
        $this->frozen = true;

        return $this;
    }

    public function isFrozen(): bool
    {
        return $this->frozen;
    }

    /**
     * @param  class-string<AbstractForm>  $formClass
     */
    public function register(string $formClass, ?string $key = null): self
    {
        $this->assertNotFrozen(__METHOD__);

        if (! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
            throw new \InvalidArgumentException("Form class [{$formClass}] must extend ".AbstractForm::class.'.');
        }

        if ($key === null || $key === '') {
            $instance = $this->container->make($formClass);
            if (! $instance instanceof AbstractForm) {
                throw new \InvalidArgumentException("Unable to resolve form class [{$formClass}].");
            }

            $key = $instance->id();
        }

        $this->forms[$key] = $formClass;

        return $this;
    }

    public function resolve(string $formKey, ?Model $subject = null): AbstractForm
    {
        $formClass = $this->forms[$formKey] ?? null;
        if ($formClass === null) {
            throw new \InvalidArgumentException("Form [{$formKey}] is not registered.");
        }

        $form = $this->container->make($formClass);
        if (! $form instanceof AbstractForm) {
            throw new \InvalidArgumentException("Registered form [{$formKey}] did not resolve to an AbstractForm instance.");
        }

        if ($subject !== null) {
            $form->forRecord($subject);
        }

        return $form;
    }

    /**
     * @return array<string, class-string<AbstractForm>>
     */
    public function all(): array
    {
        return $this->forms;
    }

    public function hasForm(string $formKey): bool
    {
        return array_key_exists($formKey, $this->forms);
    }

    /**
     * @param  class-string<NodeContract>  $class
     */
    public function registerField(string $alias, string $class): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($alias === '') {
            throw new \InvalidArgumentException('Field alias cannot be empty.');
        }

        if (! class_exists($class)) {
            throw new \InvalidArgumentException("Field class [{$class}] must implement ".NodeContract::class.'.');
        }

        $this->fields[$alias] = $class;

        return $this;
    }

    /**
     * @return array<string, class-string<NodeContract>>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    /**
     * @param  class-string<ContainerContract>  $class
     */
    public function registerLayout(string $alias, string $class): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($alias === '') {
            throw new \InvalidArgumentException('Layout alias cannot be empty.');
        }

        if (! class_exists($class)) {
            throw new \InvalidArgumentException("Layout class [{$class}] must implement ".ContainerContract::class.'.');
        }

        $this->layouts[$alias] = $class;

        return $this;
    }

    /**
     * @return array<string, class-string<ContainerContract>>
     */
    public function getLayouts(): array
    {
        return $this->layouts;
    }

    /**
     * @param  class-string<AbstractAction>  $class
     */
    public function registerAction(string $alias, string $class): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($alias === '') {
            throw new \InvalidArgumentException('Action alias cannot be empty.');
        }

        if (! class_exists($class)) {
            throw new \InvalidArgumentException("Action class [{$class}] must extend ".AbstractAction::class.'.');
        }

        $this->actions[$alias] = $class;

        return $this;
    }

    /**
     * @return array<string, class-string<AbstractAction>>
     */
    public function getActions(): array
    {
        return $this->actions;
    }

    /**
     * @param  class-string<OptionProviderContract>  $class
     */
    public function registerOptionProvider(string $alias, string $class): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($alias === '') {
            throw new \InvalidArgumentException('Option provider alias cannot be empty.');
        }

        if (! class_exists($class)) {
            throw new \InvalidArgumentException("Option provider [{$class}] must implement ".OptionProviderContract::class.'.');
        }

        $this->optionProviders[$alias] = $class;

        return $this;
    }

    /**
     * @return array<string, class-string<OptionProviderContract>>
     */
    public function getOptionProviders(): array
    {
        return $this->optionProviders;
    }

    public function registerDraftDriver(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('Draft driver name cannot be empty.');
        }

        $this->draftDrivers[$name] = $callback;

        if ($this->container->resolved(DraftManager::class)) {
            $manager = $this->container->make(DraftManager::class);
            $manager->extend($name, $callback);
        }

        return $this;
    }

    public function registerAutosaveDriver(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('Autosave driver name cannot be empty.');
        }

        $this->autosaveDrivers[$name] = $callback;

        if ($this->container->resolved(AutosaveManager::class)) {
            $manager = $this->container->make(AutosaveManager::class);
            $manager->extend($name, $callback);
        }

        return $this;
    }

    public function registerDestinationDriver(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('Destination driver name cannot be empty.');
        }

        $this->destinationDrivers[$name] = $callback;

        if ($this->container->resolved(DestinationManager::class)) {
            $manager = $this->container->make(DestinationManager::class);
            $manager->extend($name, $callback);
        }

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function getDraftDrivers(): array
    {
        return $this->draftDrivers;
    }

    /**
     * @return array<string, Closure>
     */
    public function getAutosaveDrivers(): array
    {
        return $this->autosaveDrivers;
    }

    /**
     * @return array<string, Closure>
     */
    public function getDestinationDrivers(): array
    {
        return $this->destinationDrivers;
    }

    /**
     * @param  FormPluginContract|class-string<FormPluginContract>  $plugin
     */
    public function plugin(FormPluginContract|string $plugin): self
    {
        $this->pluginRegistry()->register($plugin);

        return $this;
    }

    /**
     * @param  FormPluginContract|class-string<FormPluginContract>  $plugin
     */
    public function registerPlugin(FormPluginContract|string $plugin): self
    {
        return $this->plugin($plugin);
    }

    /**
     * @return array<string, FormPluginContract>
     */
    public function getPlugins(): array
    {
        return $this->pluginRegistry()->all();
    }

    public function pluginRegistry(): PluginRegistry
    {
        if ($this->container->bound(PluginRegistry::class)) {
            return $this->container->make(PluginRegistry::class);
        }

        return $this->fallbackPluginRegistry ??= new PluginRegistry($this->container);
    }

    public function registerSchemaDriver(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('Schema driver name cannot be empty.');
        }

        $this->schemaDrivers[$name] = $callback;

        if ($this->container->resolved(SchemaManager::class)) {
            $manager = $this->container->make(SchemaManager::class);
            $manager->extend($name, $callback);
        }

        return $this;
    }

    public function registerSpamDriver(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('Spam driver name cannot be empty.');
        }

        $this->spamDrivers[$name] = $callback;

        if ($this->container->resolved(SpamManager::class)) {
            $manager = $this->container->make(SpamManager::class);
            $manager->extend($name, $callback);
        }

        return $this;
    }

    public function registerPdfDriver(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('PDF driver name cannot be empty.');
        }

        $this->pdfDrivers[$name] = $callback;

        if ($this->container->resolved(PdfManager::class)) {
            $manager = $this->container->make(PdfManager::class);
            $manager->extend($name, $callback);
        }

        return $this;
    }

    public function registerTelemetryDriver(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('Telemetry driver name cannot be empty.');
        }

        $this->telemetryDrivers[$name] = $callback;

        if ($this->container->resolved(TelemetryManager::class)) {
            $manager = $this->container->make(TelemetryManager::class);
            $manager->extend($name, $callback);
        }

        return $this;
    }

    public function registerMediaAdapter(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('Media adapter name cannot be empty.');
        }

        $this->mediaAdapters[$name] = $callback;

        if ($this->container->resolved(MediaAdapterManager::class)) {
            $manager = $this->container->make(MediaAdapterManager::class);
            $manager->extend($name, $callback);
        }

        return $this;
    }

    public function registerFileScanner(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('File scanner name cannot be empty.');
        }

        $this->fileScanners[$name] = $callback;

        if ($this->container->resolved(FileScannerManager::class)) {
            $manager = $this->container->make(FileScannerManager::class);
            $manager->extend($name, $callback);
        }

        return $this;
    }

    public function registerBotDetector(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('Bot detector name cannot be empty.');
        }

        $this->botDetectors[$name] = $callback;

        if ($this->container->resolved(BotDetectionManager::class)) {
            $manager = $this->container->make(BotDetectionManager::class);
            $manager->extend($name, $callback);
        }

        return $this;
    }

    public function registerSmsDriver(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('SMS driver name cannot be empty.');
        }

        $this->smsDrivers[$name] = $callback;

        if ($this->container->resolved(SmsManager::class)) {
            $manager = $this->container->make(SmsManager::class);
            $manager->extend($name, $callback);
        }

        return $this;
    }

    public function registerVerificationChannel(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('Verification channel name cannot be empty.');
        }

        $this->verificationChannels[$name] = $callback;

        if ($this->container->resolved(VerificationManager::class)) {
            $manager = $this->container->make(VerificationManager::class);
            $manager->extend($name, $callback);
        }

        return $this;
    }

    public function registerModerator(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('Moderator name cannot be empty.');
        }

        $this->moderators[$name] = $callback;

        if ($this->container->resolved(ModerationManager::class)) {
            $manager = $this->container->make(ModerationManager::class);
            $manager->extend($name, $callback);
        }

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function getSchemaDrivers(): array
    {
        return $this->schemaDrivers;
    }

    /**
     * @return array<string, Closure>
     */
    public function getSpamDrivers(): array
    {
        return $this->spamDrivers;
    }

    /**
     * @return array<string, Closure>
     */
    public function getPdfDrivers(): array
    {
        return $this->pdfDrivers;
    }

    /**
     * @return array<string, Closure>
     */
    public function getTelemetryDrivers(): array
    {
        return $this->telemetryDrivers;
    }

    /**
     * @return array<string, Closure>
     */
    public function getMediaAdapters(): array
    {
        return $this->mediaAdapters;
    }

    /**
     * @return array<string, Closure>
     */
    public function getFileScanners(): array
    {
        return $this->fileScanners;
    }

    /**
     * @return array<string, Closure>
     */
    public function getBotDetectors(): array
    {
        return $this->botDetectors;
    }

    /**
     * @return array<string, Closure>
     */
    public function getSmsDrivers(): array
    {
        return $this->smsDrivers;
    }

    /**
     * @return array<string, Closure>
     */
    public function getVerificationChannels(): array
    {
        return $this->verificationChannels;
    }

    /**
     * @return array<string, Closure>
     */
    public function getModerators(): array
    {
        return $this->moderators;
    }

    public function mediaAdapterManager(): MediaAdapterManager
    {
        return $this->container->make(MediaAdapterManager::class);
    }

    public function fileScannerManager(): FileScannerManager
    {
        return $this->container->make(FileScannerManager::class);
    }

    public function registerPaymentDriver(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('Payment driver name cannot be empty.');
        }

        $this->paymentDrivers[$name] = $callback;

        if ($this->container->resolved(PaymentManager::class)) {
            $this->container->make(PaymentManager::class)->extend($name, $callback);
        }

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function getPaymentDrivers(): array
    {
        return $this->paymentDrivers;
    }

    public function paymentManager(): PaymentManager
    {
        return $this->container->make(PaymentManager::class);
    }

    public function registerAddressProvider(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('Address provider name cannot be empty.');
        }

        $this->addressProviders[$name] = $callback;

        if ($this->container->resolved(AddressProviderManager::class)) {
            $this->container->make(AddressProviderManager::class)->extend($name, $callback);
        }

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function getAddressProviders(): array
    {
        return $this->addressProviders;
    }

    public function addressProviderManager(): AddressProviderManager
    {
        return $this->container->make(AddressProviderManager::class);
    }

    public function registerGeocoder(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('Geocoder name cannot be empty.');
        }

        $this->geocoders[$name] = $callback;

        if ($this->container->resolved(GeocoderManager::class)) {
            $this->container->make(GeocoderManager::class)->extend($name, $callback);
        }

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function getGeocoders(): array
    {
        return $this->geocoders;
    }

    public function geocoderManager(): GeocoderManager
    {
        return $this->container->make(GeocoderManager::class);
    }

    public function registerResumableUploadDriver(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('Resumable upload driver name cannot be empty.');
        }

        $this->resumableUploadDrivers[$name] = $callback;

        if ($this->container->resolved(ResumableUploadManager::class)) {
            $this->container->make(ResumableUploadManager::class)->extend($name, $callback);
        }

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function getResumableUploadDrivers(): array
    {
        return $this->resumableUploadDrivers;
    }

    public function resumableUploadManager(): ResumableUploadManager
    {
        return $this->container->make(ResumableUploadManager::class);
    }

    public function registerTranscoder(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('Transcoder name cannot be empty.');
        }

        $this->transcoders[$name] = $callback;

        if ($this->container->resolved(TranscoderManager::class)) {
            $this->container->make(TranscoderManager::class)->extend($name, $callback);
        }

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function getTranscoders(): array
    {
        return $this->transcoders;
    }

    public function transcoderManager(): TranscoderManager
    {
        return $this->container->make(TranscoderManager::class);
    }

    public function registerCapacityDriver(string $name, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if ($name === '') {
            throw new \InvalidArgumentException('Capacity driver name cannot be empty.');
        }

        $this->capacityDrivers[$name] = $callback;

        if ($this->container->resolved(CapacityManager::class)) {
            $this->container->make(CapacityManager::class)->extend($name, $callback);
        }

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function getCapacityDrivers(): array
    {
        return $this->capacityDrivers;
    }

    public function capacityManager(): CapacityManager
    {
        return $this->container->make(CapacityManager::class);
    }

    public function submissions(string|AbstractForm $form, int|string|null $tenantId = null): SubmissionQuery
    {
        $resolvedForm = null;
        if ($form instanceof AbstractForm) {
            $resolvedForm = $form;
            $formKey = $form->id();
        } elseif ($this->hasForm($form)) {
            $resolvedForm = $this->resolve($form);
            $formKey = $form;
        } elseif (class_exists($form) && is_subclass_of($form, AbstractForm::class)) {
            $instance = $this->container->make($form);
            $resolvedForm = $instance;
            $formKey = $instance->id();
        } else {
            $formKey = $form;
        }

        $resolvedTenantId = $tenantId ?? $this->resolveTenantId($this->resolveCurrentRequest());
        $indexer = $this->container->bound(SubmissionIndexer::class)
            ? $this->container->make(SubmissionIndexer::class)
            : null;

        return new SubmissionQuery(
            formKey: $formKey,
            form: $resolvedForm,
            tenantId: $resolvedTenantId,
            indexer: $indexer,
        );
    }

    public function schemaManager(): SchemaManager
    {
        return $this->container->make(SchemaManager::class);
    }

    public function spamManager(): SpamManager
    {
        return $this->container->make(SpamManager::class);
    }

    public function botDetectionManager(): BotDetectionManager
    {
        return $this->container->make(BotDetectionManager::class);
    }

    public function botDetectionGuard(): BotDetectionGuard
    {
        return $this->container->make(BotDetectionGuard::class);
    }

    public function invitationManager(): InvitationManager
    {
        return $this->container->make(InvitationManager::class);
    }

    public function smsManager(): SmsManager
    {
        return $this->container->make(SmsManager::class);
    }

    public function verificationManager(): VerificationManager
    {
        return $this->container->make(VerificationManager::class);
    }

    public function verificationService(): VerificationService
    {
        return $this->container->make(VerificationService::class);
    }

    public function fakeVerification(): VerificationService
    {
        return $this->verificationService()->fake();
    }

    public function moderationManager(): ModerationManager
    {
        return $this->container->make(ModerationManager::class);
    }

    public function moderationService(): ModerationService
    {
        return $this->container->make(ModerationService::class);
    }

    public function duplicateDetectionService(): DuplicateDetectionService
    {
        return $this->container->make(DuplicateDetectionService::class);
    }

    public function privacyManager(): PrivacyManager
    {
        return $this->container->make(PrivacyManager::class);
    }

    public function pdfManager(): PdfManager
    {
        return $this->container->make(PdfManager::class);
    }

    public function telemetryManager(): TelemetryManager
    {
        return $this->container->make(TelemetryManager::class);
    }

    public function draftManager(): DraftManager
    {
        return $this->container->make(DraftManager::class);
    }

    public function autosaveManager(): AutosaveManager
    {
        return $this->container->make(AutosaveManager::class);
    }

    public function destinationManager(): DestinationManager
    {
        return $this->container->make(DestinationManager::class);
    }

    public function draftDriver(?string $name = null): DraftDriverContract
    {
        /** @var DraftDriverContract $driver */
        $driver = $this->draftManager()->driver($name);

        return $driver;
    }

    public function autosaveDriver(?string $name = null): AutosaveDriverContract
    {
        /** @var AutosaveDriverContract $driver */
        $driver = $this->autosaveManager()->driver($name);

        return $driver;
    }

    public function destinationDriver(?string $name = null): DestinationDriverContract
    {
        /** @var DestinationDriverContract $driver */
        $driver = $this->destinationManager()->driver($name);

        return $driver;
    }

    public function registerConnectionProvider(string $driver, Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        if (trim($driver) === '') {
            throw new \InvalidArgumentException('Connection provider driver name cannot be empty.');
        }

        $this->connectionProviders[$driver] = $callback;

        if ($this->container->resolved(ConnectionManager::class)) {
            $this->container->make(ConnectionManager::class)->extend($driver, $callback);
        }

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function getConnectionProviders(): array
    {
        return $this->connectionProviders;
    }

    public function classifyDeliveryResponseUsing(?Closure $callback): self
    {
        $this->deliveryResponseClassifier = $callback;

        if ($this->container->resolved(DeliveryResponseClassifier::class)) {
            $this->container->forgetInstance(DeliveryResponseClassifier::class);
        }
        if ($this->container->resolved(DeliveryService::class)) {
            $this->container->forgetInstance(DeliveryService::class);
        }
        if ($this->container->resolved(DestinationDispatcher::class)) {
            $this->container->forgetInstance(DestinationDispatcher::class);
        }

        return $this;
    }

    public function getDeliveryResponseClassifier(): ?Closure
    {
        return $this->deliveryResponseClassifier;
    }

    public function notificationRecipientsUsing(?Closure $callback): self
    {
        $this->notificationRecipientFilter = $callback;

        if ($this->container->resolved(NotificationDispatcher::class)) {
            $this->container->make(NotificationDispatcher::class)->setRecipientFilter($callback);
        }

        return $this;
    }

    public function getNotificationRecipientFilter(): ?Closure
    {
        return $this->notificationRecipientFilter;
    }

    public function mailerUsing(?Closure $callback): self
    {
        $this->mailerResolver = $callback;

        if ($this->container->resolved(NotificationDispatcher::class)) {
            $this->container->make(NotificationDispatcher::class)->setMailerResolver($callback);
        }

        return $this;
    }

    public function getMailerResolver(): ?Closure
    {
        return $this->mailerResolver;
    }

    public function suppress(
        string $email,
        string $reason,
        string $scope = FormNotificationSuppression::SCOPE_ALL,
        int|string|null $tenantId = null,
    ): FormNotificationSuppression {
        $resolvedTenant = $tenantId !== null
            ? TenantContext::normalize($tenantId)
            : $this->resolveTenantContext()->resolveNormalized($this->resolveCurrentRequest(), enforceStrict: false);

        return $this->suppressionList()->suppress(
            email: $email,
            reason: $reason,
            scope: $scope,
            tenantId: $resolvedTenant,
        );
    }

    /**
     * Execute a callback under a temporary tenant identifier override, always restoring the prior resolver.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function withinTenant(int|string|null $tenantId, Closure $callback): mixed
    {
        $normalized = TenantContext::normalize($tenantId);
        $previous = $this->tenantResolver;
        $this->tenantResolver = static fn (?Request $request = null): ?string => $normalized;

        try {
            return $callback();
        } finally {
            $this->tenantResolver = $previous;
        }
    }

    public function destinationRegistry(): DestinationRegistry
    {
        return $this->container->make(DestinationRegistry::class);
    }

    public function destinationDispatcher(): DestinationDispatcher
    {
        return $this->container->make(DestinationDispatcher::class);
    }

    public function connectionManager(): ConnectionManager
    {
        return $this->container->make(ConnectionManager::class);
    }

    public function deliveryService(): DeliveryService
    {
        return $this->container->make(DeliveryService::class);
    }

    public function guestResumeService(): GuestResumeService
    {
        return $this->container->make(GuestResumeService::class);
    }

    public function notificationDispatcher(): NotificationDispatcher
    {
        return $this->container->make(NotificationDispatcher::class);
    }

    public function suppressionList(): SuppressionList
    {
        return $this->container->make(SuppressionList::class);
    }

    public function contextVariableResolver(): ContextVariableResolver
    {
        return $this->container->make(ContextVariableResolver::class);
    }

    public function serverConditionEvaluator(): ServerConditionEvaluator
    {
        return $this->container->make(ServerConditionEvaluator::class);
    }

    public function functionRegistry(): FunctionRegistry
    {
        return $this->container->make(FunctionRegistry::class);
    }

    public function resolveTenantUsing(?Closure $callback): self
    {
        $this->tenantResolver = $callback;

        return $this;
    }

    public function getTenantResolverCallback(): ?Closure
    {
        return $this->tenantResolver;
    }

    public function initializeTenantForJobUsing(?Closure $callback): self
    {
        $this->jobTenantInitializer = $callback;

        return $this;
    }

    public function getJobTenantInitializer(): ?Closure
    {
        return $this->jobTenantInitializer;
    }

    public function resolveTenantId(?Request $request = null): int|string|null
    {
        return $this->resolveTenantContext()->resolve($request);
    }

    /**
     * Issue an encrypted `schema_load` context token for lazy modal/slide-over loading.
     *
     * @param  class-string<AbstractForm>  $formClass
     */
    public function schemaToken(string $formClass, ?Model $subject = null, ?Request $request = null): string
    {
        if (! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
            throw new \InvalidArgumentException("Form class [{$formClass}] must extend ".AbstractForm::class.'.');
        }

        $request ??= $this->resolveCurrentRequest();
        if ($request === null) {
            throw new InvalidContextTokenException('An HTTP request is required to issue a form schema token.');
        }

        $form = $this->container->make($formClass);
        if (! $form instanceof AbstractForm) {
            throw new \InvalidArgumentException("Unable to resolve form class [{$formClass}].");
        }

        if ($subject !== null) {
            $form->forRecord($subject);
        }

        $rawKey = $subject?->getKey();
        $subjectId = is_int($rawKey) || is_string($rawKey) ? $rawKey : null;
        $now = Carbon::now()->getTimestamp();
        $ttlMinutes = $this->contextTtlMinutes();

        return ContextSigner::issue(new ContextTokenPayload(
            v: 1,
            purpose: 'schema_load',
            formClass: $formClass,
            formId: $form->id(),
            version: $form->version(),
            subjectType: $subject !== null ? $subject::class : null,
            subjectId: $subjectId,
            tenantId: $this->resolveTenantId($request),
            ownerKey: ContextSigner::resolveOwnerKey($request),
            idempotencyKey: (string) Str::uuid(),
            optimisticLockHash: null,
            allowedProviders: [],
            allowedUploads: [],
            issuedAt: $now,
            expiresAt: $now + ($ttlMinutes * 60),
            meta: [],
        ));
    }

    /**
     * Issue a signed temporary URL granting guest access to a form that opts in via allowGuestLinks().
     *
     * @param  class-string<AbstractForm>  $formClass
     * @param  array<string, mixed>  $context
     */
    public function signedGuestUrl(
        string $formClass,
        DateTimeInterface $expires,
        array $context = [],
        bool $singleUse = false,
        ?string $routeName = null,
    ): string {
        if (! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
            throw new \InvalidArgumentException("Form class [{$formClass}] must extend ".AbstractForm::class.'.');
        }

        $form = $this->container->make($formClass);
        if (! $form instanceof AbstractForm) {
            throw new \InvalidArgumentException("Unable to resolve form class [{$formClass}].");
        }

        $rawTenant = array_key_exists('tenantId', $context) ? $context['tenantId'] : null;
        $tenantId = is_int($rawTenant) || is_string($rawTenant)
            ? $rawTenant
            : $this->resolveTenantId($this->resolveCurrentRequest());

        $linkId = Str::orderedUuid()->toString();
        $now = Carbon::now('UTC')->getTimestamp();
        $expiresAt = Carbon::instance($expires)->setTimezone('UTC')->getTimestamp();

        $token = ContextSigner::issue(new ContextTokenPayload(
            v: 1,
            purpose: 'guest',
            formClass: $formClass,
            formId: $form->id(),
            version: $form->version(),
            subjectType: null,
            subjectId: null,
            tenantId: $tenantId,
            ownerKey: ContextSigner::GUEST_LINK_PREFIX.$linkId,
            idempotencyKey: (string) Str::uuid(),
            optimisticLockHash: null,
            allowedProviders: [],
            allowedUploads: [],
            issuedAt: $now,
            expiresAt: $expiresAt,
            meta: [
                'linkId' => $linkId,
                'singleUse' => $singleUse,
                'guestContext' => $context,
            ],
        ));

        return URL::temporarySignedRoute(
            $routeName ?? 'form-builder.guest.show',
            $expires,
            [
                'formKey' => $form->id(),
                'token' => $token,
            ],
        );
    }

    /**
     * Create a draft handoff token record and return its temporary signed URL.
     */
    public function signedDraftHandoffUrl(
        DraftRecord $draft,
        DateTimeInterface $expires,
        ?string $stage = null,
        ?string $toRole = null,
        ?string $toOwnerKey = null,
    ): string {
        $store = $this->container->make(DraftHandoffStore::class);
        $created = $store->create(
            draftId: $draft->id,
            formKey: $draft->formKey,
            fromOwnerKey: $draft->ownerKey,
            expiresAt: $expires,
            stage: $stage,
            toOwnerKey: $toOwnerKey,
            toRole: $toRole,
            tenantId: $draft->tenantId,
            subjectId: $draft->subjectId,
        );

        return URL::temporarySignedRoute(
            'form-builder.handoff.show',
            $expires,
            [
                'formKey' => $draft->formKey,
                'token' => $created['token'],
            ],
        );
    }

    /**
     * Register an authorization callback for form presence channels (and wire Broadcast::channel when available).
     */
    public function registerPresenceChannel(?Closure $authorizer = null): void
    {
        $this->presenceChannelAuthorizer = $authorizer;

        if (! class_exists(Broadcast::class) || ! $this->container->bound('Illuminate\Contracts\Broadcasting\Factory')) {
            return;
        }

        $rawPrefix = 'form-builder.presence';
        if ($this->container->bound('config')) {
            $configuredPrefix = $this->container->make('config')->get('form-builder.presence.channel_prefix', 'form-builder.presence');
            if (is_string($configuredPrefix) && trim($configuredPrefix) !== '') {
                $rawPrefix = $configuredPrefix;
            }
        }
        $prefix = PresenceChannelAuthorizer::sanitizePrefix($rawPrefix);

        $guard = $this->container->bound(PresenceChannelAuthorizer::class)
            ? $this->container->make(PresenceChannelAuthorizer::class)
            : new PresenceChannelAuthorizer;

        $resolveTenant = function (): ?string {
            try {
                return $this->resolveTenantContext()->resolveNormalized($this->resolveCurrentRequest(), enforceStrict: false);
            } catch (InvalidTenantContextException) {
                return null;
            }
        };

        $singleTenantHandler = static function (mixed $user, string $formKey, int|string|null $subjectId = null) use ($authorizer, $guard, $resolveTenant): array|false {
            if ($resolveTenant() !== null) {
                return false;
            }

            return $guard->authorize($user, $formKey, null, null, $authorizer, $subjectId);
        };

        $tenantHandler = static function (mixed $user, string $tenantHash, string $formKey, int|string|null $subjectId = null) use ($authorizer, $guard, $resolveTenant): array|false {
            $userTenantId = $resolveTenant();
            if ($userTenantId === null) {
                return false;
            }

            $expectedHash = substr(hash('sha256', $userTenantId), 0, 24);
            if (! hash_equals($expectedHash, $tenantHash)) {
                return false;
            }

            return $guard->authorize($user, $formKey, $userTenantId, $userTenantId, $authorizer, $subjectId);
        };

        Broadcast::channel("{$prefix}.f.{formKey}", static fn (mixed $user, string $formKey): array|false => $singleTenantHandler($user, $formKey));
        Broadcast::channel("{$prefix}.f.{formKey}.s.{subjectId}", static fn (mixed $user, string $formKey, string $subjectId): array|false => $singleTenantHandler($user, $formKey, $subjectId));
        Broadcast::channel("{$prefix}.t.{tenantHash}.f.{formKey}", static fn (mixed $user, string $tenantHash, string $formKey): array|false => $tenantHandler($user, $tenantHash, $formKey));
        Broadcast::channel("{$prefix}.t.{tenantHash}.f.{formKey}.s.{subjectId}", static fn (mixed $user, string $tenantHash, string $formKey, string $subjectId): array|false => $tenantHandler($user, $tenantHash, $formKey, $subjectId));
    }

    public function getPresenceChannelAuthorizer(): ?Closure
    {
        return $this->presenceChannelAuthorizer;
    }

    /**
     * @param  class-string<AbstractForm>  $formClass
     */
    public function test(string $formClass): TestableForm
    {
        if (! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
            throw new \InvalidArgumentException("Form class [{$formClass}] must extend ".AbstractForm::class.'.');
        }

        return new TestableForm($formClass);
    }

    /**
     * @param  array<string, Closure|Authenticatable|null>  $personas
     */
    public function previewPersonas(array $personas): self
    {
        $this->assertNotFrozen(__METHOD__);

        $this->container->make(PreviewRegistry::class)->registerPersonas($personas);

        return $this;
    }

    /**
     * @param  Closure(string): ?Authenticatable  $resolver
     */
    public function resolvePreviewSubjectUsing(Closure $resolver): self
    {
        $this->assertNotFrozen(__METHOD__);

        $this->container->make(PreviewRegistry::class)->resolveSubjectUsing($resolver);

        return $this;
    }

    /**
     * @param  Closure(string, int): array{data: list<array{id: string, label: string, description?: string}>, has_more: bool}  $searcher
     */
    public function searchPreviewSubjectsUsing(Closure $searcher): self
    {
        $this->assertNotFrozen(__METHOD__);

        $this->container->make(PreviewRegistry::class)->searchSubjectsUsing($searcher);

        return $this;
    }

    /**
     * @param  Closure(?string, AbstractForm): bool  $callback
     */
    public function enableAiUsing(Closure $callback): self
    {
        $this->assertNotFrozen(__METHOD__);

        $this->aiEnableCallback = $callback;

        if ($this->container->resolved(AiAccessGate::class)) {
            $this->container->make(AiAccessGate::class)->enableAiUsing($callback);
        }

        return $this;
    }

    /**
     * @return (Closure(?string, AbstractForm): bool)|null
     */
    public function getAiEnableCallback(): ?Closure
    {
        return $this->aiEnableCallback;
    }

    private function assertNotFrozen(string $operation): void
    {
        if ($this->frozen) {
            throw RegistryFrozenException::forMutation($operation);
        }
    }

    private function seedConfiguredForms(): void
    {
        if (! $this->container->bound('config')) {
            return;
        }

        $config = $this->container->make('config');

        $forms = $config->get('form-builder.forms', []);
        if (! is_array($forms)) {
            return;
        }

        foreach ($forms as $key => $formClass) {
            if (! is_string($formClass) || ! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
                continue;
            }

            $formKey = is_string($key) && $key !== '' ? $key : null;
            $this->register($formClass, $formKey);
        }
    }

    private function resolveTenantContext(): TenantContext
    {
        $activeContainer = IlluminateContainer::getInstance();
        if ($activeContainer->bound(TenantContext::class)) {
            return $activeContainer->make(TenantContext::class);
        }

        if ($this->container->bound(TenantContext::class)) {
            return $this->container->make(TenantContext::class);
        }

        return new TenantContext($activeContainer->bound('config') ? $activeContainer : $this->container);
    }

    private function resolveCurrentRequest(): ?Request
    {
        $activeContainer = IlluminateContainer::getInstance();
        if ($activeContainer->bound('request')) {
            return $activeContainer->make('request');
        }

        if (! $this->container->bound('request')) {
            return null;
        }

        return $this->container->make('request');
    }

    private function contextTtlMinutes(): int
    {
        if (! $this->container->bound('config')) {
            return 240;
        }

        $config = $this->container->make('config');

        $ttl = $config->get('form-builder.security.context_ttl_minutes', 240);

        return is_int($ttl) && $ttl > 0 ? $ttl : (is_numeric($ttl) && (int) $ttl > 0 ? (int) $ttl : 240);
    }
}
