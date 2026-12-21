<?php

declare(strict_types=1);

use Eidos\Forms\Contracts\AutosaveDriverContract;
use Eidos\Forms\Contracts\DestinationDriverContract;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Contracts\FormPluginContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\PdfDriverContract;
use Eidos\Forms\Contracts\SchemaDriverContract;
use Eidos\Forms\Contracts\SpamDriverContract;
use Eidos\Forms\Contracts\TelemetryDriverContract;
use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Autosave\AutosavePayload;
use Eidos\Forms\Drivers\Autosave\AutosaveRecord;
use Eidos\Forms\Drivers\Destination\DestinationManager;
use Eidos\Forms\Drivers\Destination\DestinationPayload;
use Eidos\Forms\Drivers\Destination\DestinationResult;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Drivers\Draft\DraftPayload;
use Eidos\Forms\Drivers\Draft\DraftRecord;
use Eidos\Forms\Drivers\Pdf\PdfManager;
use Eidos\Forms\Drivers\Pdf\PdfOptions;
use Eidos\Forms\Drivers\Schema\SchemaDefinitionHydrator;
use Eidos\Forms\Drivers\Schema\SchemaManager;
use Eidos\Forms\Drivers\Spam\SpamManager;
use Eidos\Forms\Drivers\Spam\SpamVerificationResult;
use Eidos\Forms\Drivers\Telemetry\TelemetryEvent;
use Eidos\Forms\Drivers\Telemetry\TelemetryManager;
use Eidos\Forms\Enums\TelemetryEventType;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\FormBuilderServiceProvider;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Plugins\PluginRegistry;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\RoutingServiceProvider;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\TranslationServiceProvider;

final class PluginArchCustomField extends TextInput
{
    public function getComponent(): string
    {
        return 'plugin-custom-text';
    }
}

final class PluginArchCustomLayout extends AbstractContainer
{
    public static function make(string $name = ''): self
    {
        $instance = new self;
        $instance->name = $name;

        return $instance;
    }

    public function getComponent(): string
    {
        return 'plugin-card';
    }

    /**
     * @return array<string, mixed>
     */
    protected function containerProps(): array
    {
        return ['variant' => 'card'];
    }
}

final class PluginArchSchemaDriver implements SchemaDriverContract
{
    public function name(): string
    {
        return 'plugin-schema';
    }

    /**
     * @return list<NodeContract>
     */
    public function resolve(AbstractForm $form, int|string|null $tenantId = null): array
    {
        return [
            TextInput::make('from_plugin_schema')->label('From Plugin Schema'),
        ];
    }

    public function fingerprint(AbstractForm $form, int|string|null $tenantId = null): string
    {
        return hash('sha256', 'plugin-schema|'.$form->id().'|'.($tenantId ?? 'global'));
    }
}

final class PluginArchSpamDriver implements SpamDriverContract
{
    public function name(): string
    {
        return 'plugin-spam';
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function verify(Request $request, array $config = []): SpamVerificationResult
    {
        if ($request->input('plugin_spam_token') === 'allow') {
            return SpamVerificationResult::pass($this->name(), 0.99);
        }

        return SpamVerificationResult::fail($this->name(), 'rejected', 'Blocked by plugin spam driver.');
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function clientPayload(string $formKey, array $config = []): array
    {
        return ['provider' => $this->name(), 'formKey' => $formKey];
    }
}

final class PluginArchPdfDriver implements PdfDriverContract
{
    public function render(string $html, PdfOptions $options): string
    {
        return '%PDF-PLUGIN:'.$options->paper.':'.$html;
    }
}

final class PluginArchTelemetryDriver implements TelemetryDriverContract
{
    /** @var list<TelemetryEvent> */
    public static array $recorded = [];

    public function record(TelemetryEvent $event): void
    {
        self::$recorded[] = $event;
    }

    /**
     * @return array{
     *     counts: array<string, int>,
     *     avgDurationMs: float|null,
     *     stepDropOffs: array<string, int>,
     *     topValidationFailures: list<array{fieldPath: string, ruleName: string, count: int}>
     * }
     */
    public function summarize(string $formKey, ?string $tenantId = null, ?DateTimeInterface $since = null): array
    {
        return [
            'counts' => [TelemetryEventType::FormViewed->value => count(self::$recorded)],
            'avgDurationMs' => 12.5,
            'stepDropOffs' => [],
            'topValidationFailures' => [],
        ];
    }

    public function pruneOlderThan(int $days): int
    {
        $count = count(self::$recorded);
        self::$recorded = [];

        return $count;
    }
}

final class PluginArchFullExtensionPlugin implements FormPluginContract
{
    /** @var list<string> */
    public static array $events = [];

    public function id(): string
    {
        return 'plugin-arch-full';
    }

    public function register(FormBuilderRegistry $registry): void
    {
        self::$events[] = 'register';

        $registry->registerField('plugin-custom-text', PluginArchCustomField::class);
        $registry->registerLayout('plugin-card', PluginArchCustomLayout::class);
        $registry->registerSchemaDriver('plugin-schema', static fn (): SchemaDriverContract => new PluginArchSchemaDriver);
        $registry->registerSpamDriver('plugin-spam', static fn (): SpamDriverContract => new PluginArchSpamDriver);
        $registry->registerPdfDriver('plugin-pdf', static fn (): PdfDriverContract => new PluginArchPdfDriver);
        $registry->registerTelemetryDriver('plugin-telemetry', static fn (): TelemetryDriverContract => new PluginArchTelemetryDriver);
    }

    public function boot(FormBuilderRegistry $registry): void
    {
        self::$events[] = 'boot';
    }
}

final class PluginArchClassStringPlugin implements FormPluginContract
{
    public static int $registerCount = 0;

    public static int $bootCount = 0;

    public function __construct(
        private readonly FormBuilderRegistry $registry,
    ) {}

    public function id(): string
    {
        return 'plugin-arch-class-string';
    }

    public function register(FormBuilderRegistry $registry): void
    {
        self::$registerCount++;
        $registry->registerField('plugin-di-field', PluginArchCustomField::class);
    }

    public function boot(FormBuilderRegistry $registry): void
    {
        self::$bootCount++;
        expect($registry)->toBe($this->registry);
    }
}

final class PluginArchConflictAlphaPlugin implements FormPluginContract
{
    public function id(): string
    {
        return 'plugin-arch-shared-id';
    }

    public function register(FormBuilderRegistry $registry): void {}

    public function boot(FormBuilderRegistry $registry): void {}
}

final class PluginArchConflictBetaPlugin implements FormPluginContract
{
    public function id(): string
    {
        return 'plugin-arch-shared-id';
    }

    public function register(FormBuilderRegistry $registry): void {}

    public function boot(FormBuilderRegistry $registry): void {}
}

final class PluginArchConfiguredPlugin implements FormPluginContract
{
    /** @var list<string> */
    public static array $events = [];

    public function id(): string
    {
        return 'plugin-arch-configured';
    }

    public function register(FormBuilderRegistry $registry): void
    {
        self::$events[] = 'register';
        $registry->registerSchemaDriver('configured-schema', static fn (): SchemaDriverContract => new PluginArchSchemaDriver);
    }

    public function boot(FormBuilderRegistry $registry): void
    {
        self::$events[] = 'boot';
    }
}

final class PluginArchNotAPlugin {}

final class PluginArchEmptyIdPlugin implements FormPluginContract
{
    public function id(): string
    {
        return '   ';
    }

    public function register(FormBuilderRegistry $registry): void {}

    public function boot(FormBuilderRegistry $registry): void {}
}

final class PluginArchControlCharIdPlugin implements FormPluginContract
{
    public function id(): string
    {
        return "invalid\nid";
    }

    public function register(FormBuilderRegistry $registry): void {}

    public function boot(FormBuilderRegistry $registry): void {}
}

final class PluginArchSampleForm extends AbstractForm
{
    public function id(): string
    {
        return 'plugin-arch-sample';
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

beforeEach(function (): void {
    PluginArchFullExtensionPlugin::$events = [];
    PluginArchTelemetryDriver::$recorded = [];
    PluginArchClassStringPlugin::$registerCount = 0;
    PluginArchClassStringPlugin::$bootCount = 0;
    PluginArchConfiguredPlugin::$events = [];
});

/**
 * Replace the booted frozen PluginRegistry singleton for unit-style FormBuilder::plugin() tests
 * without weakening production freeze() semantics.
 */
function pluginArchResetRegistry(Application $app): PluginRegistry
{
    $registry = new PluginRegistry($app);
    $app->instance(PluginRegistry::class, $registry);

    return $registry;
}

function pluginArchBootRegistry(Application $app, PluginRegistry $pluginRegistry): void
{
    $formBuilderRegistry = $app->make(FormBuilderRegistry::class);
    $pluginRegistry->registerAll($formBuilderRegistry);
    $pluginRegistry->bootAll($formBuilderRegistry);
}

function pluginArchCreateUnbootedApp(): Application
{
    $app = new Application(dirname(__DIR__, 2));
    $app->instance('env', 'testing');
    $app->instance('config', new Repository([
        'cache' => [
            'default' => 'array',
            'stores' => [
                'array' => ['driver' => 'array'],
            ],
        ],
    ]));
    $app->register(EventServiceProvider::class);
    $app->register(FilesystemServiceProvider::class);
    $app->register(RoutingServiceProvider::class);
    $app->register(TranslationServiceProvider::class);
    $app->register(CacheServiceProvider::class);
    $app->register(FormBuilderServiceProvider::class);

    return $app;
}

it('freezes the booted PluginRegistry and rejects late mutations with LogicException', function (): void {
    $pluginRegistry = app(PluginRegistry::class);

    expect($pluginRegistry->isFrozen())->toBeTrue();
    expect(static fn () => FormBuilder::plugin(new PluginArchFullExtensionPlugin))
        ->toThrow(LogicException::class);
    expect(static fn () => FormBuilder::plugin(PluginArchClassStringPlugin::class))
        ->toThrow(LogicException::class);
    expect(static fn () => $pluginRegistry->register(new PluginArchFullExtensionPlugin))
        ->toThrow(LogicException::class);
    expect(PluginArchFullExtensionPlugin::$events)->toBe([]);
    expect(PluginArchClassStringPlugin::$registerCount)->toBe(0);
    expect(PluginArchClassStringPlugin::$bootCount)->toBe(0);

    $fresh = new PluginRegistry($this->app);
    $queued = new PluginArchConfiguredPlugin;
    expect($fresh->isFrozen())->toBeFalse();
    $fresh->register($queued);
    $fresh->freeze();
    expect($fresh->isFrozen())->toBeTrue();

    expect(static fn () => $fresh->register(new PluginArchConfiguredPlugin))
        ->toThrow(LogicException::class);
    expect(static fn () => $fresh->registerAll(app(FormBuilderRegistry::class)))
        ->toThrow(LogicException::class);
    expect(static fn () => $fresh->bootAll(app(FormBuilderRegistry::class)))
        ->toThrow(LogicException::class);
    expect(PluginArchConfiguredPlugin::$events)->toBe([]);
});

it('invokes register() and boot() once in order for a plugin instance registered via FormBuilder::plugin()', function (): void {
    $pluginRegistry = pluginArchResetRegistry($this->app);
    $plugin = new PluginArchFullExtensionPlugin;

    FormBuilder::plugin($plugin);
    pluginArchBootRegistry($this->app, $pluginRegistry);

    expect(PluginArchFullExtensionPlugin::$events)->toBe(['register', 'boot']);
    expect(FormBuilder::getPlugins())->toHaveKey('plugin-arch-full');
    expect(FormBuilder::pluginRegistry()->has('plugin-arch-full'))->toBeTrue();
    expect(FormBuilder::pluginRegistry()->get('plugin-arch-full'))->toBe($plugin);
});

it('supports registering a plugin by class-string and resolves dependencies from the container', function (): void {
    $pluginRegistry = pluginArchResetRegistry($this->app);
    FormBuilder::plugin(PluginArchClassStringPlugin::class);
    pluginArchBootRegistry($this->app, $pluginRegistry);

    expect(PluginArchClassStringPlugin::$registerCount)->toBe(1);
    expect(PluginArchClassStringPlugin::$bootCount)->toBe(1);
    expect(FormBuilder::getFields())->toHaveKey('plugin-di-field', PluginArchCustomField::class);
    expect(FormBuilder::pluginRegistry()->get('plugin-arch-class-string'))
        ->toBeInstanceOf(PluginArchClassStringPlugin::class);
});

it('is idempotent when the exact same plugin class is registered multiple times via instance or class-string', function (): void {
    $pluginRegistry = pluginArchResetRegistry($this->app);
    FormBuilder::plugin(new PluginArchFullExtensionPlugin);
    FormBuilder::plugin(new PluginArchFullExtensionPlugin);
    FormBuilder::plugin(PluginArchFullExtensionPlugin::class);
    pluginArchBootRegistry($this->app, $pluginRegistry);

    expect(PluginArchFullExtensionPlugin::$events)->toBe(['register', 'boot']);
    expect(FormBuilder::getPlugins())->toHaveCount(1);

    FormBuilder::plugin(PluginArchClassStringPlugin::class);
    FormBuilder::plugin(PluginArchClassStringPlugin::class);
    pluginArchBootRegistry($this->app, $pluginRegistry);

    expect(PluginArchClassStringPlugin::$registerCount)->toBe(1);
    expect(PluginArchClassStringPlugin::$bootCount)->toBe(1);
});

it('throws InvalidArgumentException when a conflicting plugin class registers an existing plugin ID', function (): void {
    pluginArchResetRegistry($this->app);
    FormBuilder::plugin(new PluginArchConflictAlphaPlugin);

    expect(static fn () => FormBuilder::plugin(new PluginArchConflictBetaPlugin))
        ->toThrow(InvalidArgumentException::class, 'plugin-arch-shared-id');
});

it('rejects invalid plugin class strings', function (string $invalidClass): void {
    pluginArchResetRegistry($this->app);

    expect(static fn () => FormBuilder::plugin($invalidClass))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'empty string' => [''],
    'missing class' => ['Eidos\\Forms\\Tests\\DoesNotExistPlugin'],
    'non-plugin class' => [PluginArchNotAPlugin::class],
]);

it('rejects plugin IDs that are empty or contain control characters', function (FormPluginContract $plugin): void {
    pluginArchResetRegistry($this->app);

    expect(static fn () => FormBuilder::plugin($plugin))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'whitespace only' => [new PluginArchEmptyIdPlugin],
    'control character' => [new PluginArchControlCharIdPlugin],
]);

it('registers and resolves custom field, layout, schema driver, spam driver, pdf driver, and telemetry driver', function (): void {
    $pluginRegistry = pluginArchResetRegistry($this->app);
    FormBuilder::plugin(new PluginArchFullExtensionPlugin);
    pluginArchBootRegistry($this->app, $pluginRegistry);

    expect(FormBuilder::getFields()['plugin-custom-text'] ?? null)->toBe(PluginArchCustomField::class);
    expect(FormBuilder::getLayouts()['plugin-card'] ?? null)->toBe(PluginArchCustomLayout::class);

    $hydrator = app(SchemaDefinitionHydrator::class);
    $hydrated = $hydrator->hydrate([
        [
            'component' => 'plugin-card',
            'name' => 'card_container',
            'children' => [
                ['component' => 'plugin-custom-text', 'name' => 'custom_input', 'label' => 'Custom'],
            ],
        ],
    ]);

    expect($hydrated)->toHaveCount(1);
    expect($hydrated[0])->toBeInstanceOf(PluginArchCustomLayout::class);
    expect($hydrated[0]->getChildren()[0])->toBeInstanceOf(PluginArchCustomField::class);

    $schemaDriver = FormBuilder::schemaManager()->driver('plugin-schema');
    expect($schemaDriver)->toBeInstanceOf(PluginArchSchemaDriver::class);
    expect($schemaDriver->name())->toBe('plugin-schema');
    expect($schemaDriver->resolve(new PluginArchSampleForm)[0]->getName())->toBe('from_plugin_schema');
    expect(app(SchemaManager::class)->driver('plugin-schema'))->toBeInstanceOf(PluginArchSchemaDriver::class);

    $spamDriver = FormBuilder::spamManager()->driver('plugin-spam');
    expect($spamDriver)->toBeInstanceOf(PluginArchSpamDriver::class);
    expect($spamDriver->verify(Request::create('/submit', 'POST', ['plugin_spam_token' => 'allow']))->passed)->toBeTrue();
    expect($spamDriver->verify(Request::create('/submit', 'POST'))->passed)->toBeFalse();
    expect(app(SpamManager::class)->driver('plugin-spam'))->toBeInstanceOf(PluginArchSpamDriver::class);

    $pdfDriver = FormBuilder::pdfManager()->driver('plugin-pdf');
    expect($pdfDriver)->toBeInstanceOf(PluginArchPdfDriver::class);
    expect($pdfDriver->render('<p>Hi</p>', new PdfOptions(paper: 'letter')))->toBe('%PDF-PLUGIN:letter:<p>Hi</p>');
    expect(app(PdfManager::class)->driver('plugin-pdf'))->toBeInstanceOf(PluginArchPdfDriver::class);

    $telemetryDriver = FormBuilder::telemetryManager()->driver('plugin-telemetry');
    expect($telemetryDriver)->toBeInstanceOf(PluginArchTelemetryDriver::class);
    $telemetryDriver->record(new TelemetryEvent(
        formKey: 'plugin-arch-sample',
        eventType: TelemetryEventType::FormViewed,
    ));
    expect($telemetryDriver->summarize('plugin-arch-sample')['counts'][TelemetryEventType::FormViewed->value])->toBe(1);
    expect($telemetryDriver->pruneOlderThan(30))->toBe(1);
    expect(app(TelemetryManager::class)->driver('plugin-telemetry'))->toBeInstanceOf(PluginArchTelemetryDriver::class);
});

it('forwards plugin-registered drivers even when managers were resolved before plugin registration', function (): void {
    $pluginRegistry = pluginArchResetRegistry($this->app);
    $schemaManager = app(SchemaManager::class);
    $spamManager = app(SpamManager::class);
    $pdfManager = app(PdfManager::class);
    $telemetryManager = app(TelemetryManager::class);

    FormBuilder::plugin(new PluginArchFullExtensionPlugin);
    pluginArchBootRegistry($this->app, $pluginRegistry);

    expect($schemaManager->driver('plugin-schema'))->toBeInstanceOf(PluginArchSchemaDriver::class);
    expect($spamManager->driver('plugin-spam'))->toBeInstanceOf(PluginArchSpamDriver::class);
    expect($pdfManager->driver('plugin-pdf'))->toBeInstanceOf(PluginArchPdfDriver::class);
    expect($telemetryManager->driver('plugin-telemetry'))->toBeInstanceOf(PluginArchTelemetryDriver::class);
});

it('registers and boots plugins listed in config(form-builder.plugins) via PluginRegistry and FormBuilderServiceProvider', function (): void {
    $previousFacadeApp = Facade::getFacadeApplication();
    $freshApp = pluginArchCreateUnbootedApp();
    $freshApp->make('config')->set('form-builder.plugins', [PluginArchConfiguredPlugin::class]);

    try {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($freshApp);
        $freshApp->boot();

        expect(PluginArchConfiguredPlugin::$events)->toBe(['register', 'boot']);
        expect($freshApp->make(PluginRegistry::class)->has('plugin-arch-configured'))->toBeTrue();
        expect($freshApp->make(PluginRegistry::class)->isFrozen())->toBeTrue();
        expect(FormBuilder::schemaManager()->driver('configured-schema'))->toBeInstanceOf(PluginArchSchemaDriver::class);
        expect(static fn () => FormBuilder::plugin(new PluginArchFullExtensionPlugin))->toThrow(LogicException::class);
    } finally {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($previousFacadeApp);
    }
});

it('boots late plugins registered during AppServiceProvider::boot() and supports transitive plugin registration', function (): void {
    $events = [];
    $childPlugin = new class($events) implements FormPluginContract
    {
        /** @param list<string> $events */
        public function __construct(private array &$events) {}

        public function id(): string
        {
            return 'plugin-arch-child';
        }

        public function register(FormBuilderRegistry $registry): void
        {
            $this->events[] = 'child:register';
        }

        public function boot(FormBuilderRegistry $registry): void
        {
            $this->events[] = 'child:boot';
        }
    };

    $parentPlugin = new class($events, $childPlugin) implements FormPluginContract
    {
        /** @param list<string> $events */
        public function __construct(
            private array &$events,
            private readonly FormPluginContract $child,
        ) {}

        public function id(): string
        {
            return 'plugin-arch-parent';
        }

        public function register(FormBuilderRegistry $registry): void
        {
            $this->events[] = 'parent:register';
            $registry->pluginRegistry()->register($this->child);
        }

        public function boot(FormBuilderRegistry $registry): void
        {
            $this->events[] = 'parent:boot';
        }
    };

    // Simulate unbooted app registering a plugin before $app->booted() fires.
    $previousFacadeApp = Facade::getFacadeApplication();
    $freshApp = pluginArchCreateUnbootedApp();
    $freshApp->make(FormBuilderRegistry::class)->plugin($parentPlugin);
    expect($events)->toBe([]);

    try {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($freshApp);
        $freshApp->boot();
    } finally {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($previousFacadeApp);
    }

    expect($events)->toBe(['parent:register', 'child:register', 'parent:boot', 'child:boot']);
    expect($freshApp->make(PluginRegistry::class)->isFrozen())->toBeTrue();
    expect(static fn () => $freshApp->make(FormBuilderRegistry::class)->plugin(new PluginArchFullExtensionPlugin))
        ->toThrow(LogicException::class);
});

it('hydrates custom draft, autosave, and destination drivers registered by a plugin when resolved from the container', function (): void {
    $pluginRegistry = pluginArchResetRegistry($this->app);

    $customDraftDriver = new class implements DraftDriverContract
    {
        public function save(DraftKey $key, DraftPayload $payload): DraftRecord
        {
            throw new LogicException('Not used in test');
        }

        public function find(DraftKey $key, ?string $draftId = null): ?DraftRecord
        {
            return null;
        }

        /**
         * @return Collection<int, DraftRecord>
         */
        public function list(DraftKey $key): Collection
        {
            return collect();
        }

        public function delete(DraftKey $key, ?string $draftId = null): void {}

        public function deleteForOwner(string $ownerKey, ?string $tenantId = null): int
        {
            return 0;
        }

        public function pruneExpired(): int
        {
            return 0;
        }
    };

    $customAutosaveDriver = new class implements AutosaveDriverContract
    {
        public function save(AutosaveKey $key, AutosavePayload $payload): ?AutosaveRecord
        {
            return null;
        }

        public function find(AutosaveKey $key): ?AutosaveRecord
        {
            return null;
        }

        public function delete(AutosaveKey $key): void {}

        public function deleteForOwner(string $ownerKey, ?string $tenantId = null): int
        {
            return 0;
        }

        public function pruneExpired(): int
        {
            return 0;
        }
    };

    $customDestinationDriver = new class implements DestinationDriverContract
    {
        public function name(): string
        {
            return 'plugin-dest';
        }

        public function isTransactional(): bool
        {
            return false;
        }

        public function deliver(AbstractForm $form, DestinationPayload $payload, array $config = []): DestinationResult
        {
            return DestinationResult::success($this->name());
        }
    };

    $plugin = new class($customDraftDriver, $customAutosaveDriver, $customDestinationDriver) implements FormPluginContract
    {
        public function __construct(
            private readonly DraftDriverContract $draft,
            private readonly AutosaveDriverContract $autosave,
            private readonly DestinationDriverContract $destination,
        ) {}

        public function id(): string
        {
            return 'plugin-arch-persistence-drivers';
        }

        public function register(FormBuilderRegistry $registry): void
        {
            $registry->registerDraftDriver('plugin-draft', fn (): DraftDriverContract => $this->draft);
            $registry->registerAutosaveDriver('plugin-autosave', fn (): AutosaveDriverContract => $this->autosave);
            $registry->registerDestinationDriver('plugin-dest', fn (): DestinationDriverContract => $this->destination);
        }

        public function boot(FormBuilderRegistry $registry): void {}
    };

    FormBuilder::plugin($plugin);
    pluginArchBootRegistry($this->app, $pluginRegistry);
    $this->app->forgetScopedInstances();

    expect(app(DraftManager::class)->driver('plugin-draft'))->toBe($customDraftDriver);
    expect(app(AutosaveManager::class)->driver('plugin-autosave'))->toBe($customAutosaveDriver);
    expect(app(DestinationManager::class)->driver('plugin-dest'))->toBe($customDestinationDriver);
});

it('boots a plugin registered by a downstream ServiceProvider::boot() after FormBuilderServiceProvider::boot()', function (): void {
    $events = [];
    $downstreamPlugin = new class($events) implements FormPluginContract
    {
        /** @param list<string> $events */
        public function __construct(private array &$events) {}

        public function id(): string
        {
            return 'plugin-arch-downstream-provider';
        }

        public function register(FormBuilderRegistry $registry): void
        {
            $this->events[] = 'downstream:register';
        }

        public function boot(FormBuilderRegistry $registry): void
        {
            $this->events[] = 'downstream:boot';
        }
    };

    $previousFacadeApp = Facade::getFacadeApplication();
    $freshApp = pluginArchCreateUnbootedApp();

    $downstreamProvider = new class($freshApp, $downstreamPlugin) extends ServiceProvider
    {
        public function __construct($app, private readonly FormPluginContract $plugin)
        {
            parent::__construct($app);
        }

        public function boot(): void
        {
            $this->app->make(FormBuilderRegistry::class)->plugin($this->plugin);
        }
    };
    $freshApp->register($downstreamProvider);

    try {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($freshApp);
        $freshApp->boot();
    } finally {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($previousFacadeApp);
    }

    expect($events)->toBe(['downstream:register', 'downstream:boot']);
    expect($freshApp->make(PluginRegistry::class)->isFrozen())->toBeTrue();
    expect(static fn () => $freshApp->make(FormBuilderRegistry::class)->plugin(new PluginArchFullExtensionPlugin))
        ->toThrow(LogicException::class);
});
