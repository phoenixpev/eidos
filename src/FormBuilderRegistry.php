<?php

declare(strict_types=1);

namespace Eidos\Forms;

use Closure;
use Eidos\Forms\Actions\AbstractAction;
use Eidos\Forms\Contracts\AutosaveDriverContract;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\DestinationDriverContract;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Destination\DestinationManager;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Testing\TestableForm;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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

    private ?Closure $tenantResolver = null;

    private ?Closure $jobTenantInitializer = null;

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
        $this->seedConfiguredForms();
    }

    /**
     * @param  class-string<AbstractForm>  $formClass
     */
    public function register(string $formClass, ?string $key = null): self
    {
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

    public function draftManager(): DraftManager
    {
        $manager = $this->container->make(DraftManager::class);

        foreach ($this->draftDrivers as $name => $callback) {
            $manager->extend($name, $callback);
        }

        return $manager;
    }

    public function autosaveManager(): AutosaveManager
    {
        $manager = $this->container->make(AutosaveManager::class);

        foreach ($this->autosaveDrivers as $name => $callback) {
            $manager->extend($name, $callback);
        }

        return $manager;
    }

    public function destinationManager(): DestinationManager
    {
        $manager = $this->container->make(DestinationManager::class);

        foreach ($this->destinationDrivers as $name => $callback) {
            $manager->extend($name, $callback);
        }

        return $manager;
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
     * @param  class-string<AbstractForm>  $formClass
     */
    public function test(string $formClass): TestableForm
    {
        if (! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
            throw new \InvalidArgumentException("Form class [{$formClass}] must extend ".AbstractForm::class.'.');
        }

        return new TestableForm($formClass);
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
        if ($this->container->bound(TenantContext::class)) {
            return $this->container->make(TenantContext::class);
        }

        return new TenantContext($this->container);
    }

    private function resolveCurrentRequest(): ?Request
    {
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
