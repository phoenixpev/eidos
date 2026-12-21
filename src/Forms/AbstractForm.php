<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms;

use Carbon\CarbonImmutable;
use Eidos\Forms\Actions\AbstractAction;
use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Events\FormSubmitted;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\OptimisticLockException;
use Eidos\Forms\Export\JsonSchemaExporter;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Persistence\DtoHydrator;
use Eidos\Forms\Persistence\EloquentPersister;
use Eidos\Forms\Persistence\FormTransactionManager;
use Eidos\Forms\Persistence\IdempotencyStore;
use Eidos\Forms\Persistence\OptimisticLockGuard;
use Eidos\Forms\Persistence\TempUploadStore;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\IdHelper;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Testing\TestableForm;
use Eidos\Forms\Validation\ActionableError;
use Eidos\Forms\Validation\FormValidator;
use Eidos\Forms\Validation\SoftValidator;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use ReflectionClass;
use stdClass;

abstract class AbstractForm
{
    public const INTERNAL_KEYS = ['contextToken', '_contextToken', '_action', '_method', '_token', 'acknowledged_warnings'];

    private const CLIENT_ONLY_AUTOSAVE_DRIVERS = ['local_storage', 'session_storage', 'null'];

    protected int $version = 1;

    protected ?Model $record = null;

    protected ?string $draftId = null;

    private ?FormConfig $resolvedConfig = null;

    /** @var array<string, list<string>> */
    private array $externalErrors = [];

    /** @var array<string, list<array{message: string, action: array{label: string, url: string|null, method: string, event: string|null, external: bool}|null}>> */
    private array $externalActionableErrors = [];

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

        return $this;
    }

    public function getRecord(): ?Model
    {
        return $this->record;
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
            internalKeys: self::INTERNAL_KEYS,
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
            internalKeys: self::INTERNAL_KEYS,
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
            internalKeys: self::INTERNAL_KEYS,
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
        $data = FieldEncryption::decryptPayload($rawPayload, $this->getEncryptedPaths(), $encryptionContext);

        if ($fromVersion < $this->version()) {
            $data = $this->migrateDraft($data, $fromVersion);
        }

        $hydrated = [];
        $this->hydrateKnownNodes($this->schema(), $data, $data, null, $hydrated);

        return $hydrated;
    }

    /**
     * Extract persistable values respecting `shouldSave()`, casts, dehydrate callbacks, and `DateRangePicker::mapTo()`.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public function extractPersistableData(array $validated, array $state): array
    {
        $persistable = [];
        $this->extractNodes($this->schema(), $validated, $state, null, $persistable);

        return $persistable;
    }

    /**
     * @return list<string>
     */
    public function getEncryptedPaths(): array
    {
        return $this->collectSecurityPaths(static fn (FieldContract $field): bool => $field->isEncrypted());
    }

    /**
     * @return list<string>
     */
    public function getRedactedPaths(): array
    {
        return $this->collectSecurityPaths(
            static fn (FieldContract $field): bool => $field->isRedacted() || $field->isEncrypted() || $field->isSensitive(),
        );
    }

    /**
     * @return list<string>
     */
    public function getExcludedFromDraftPaths(): array
    {
        return $this->collectSecurityPaths(static fn (FieldContract $field): bool => $field->isExcludedFromDrafts());
    }

    /**
     * @return list<string>
     */
    public function getExcludedFromAutosavePaths(): array
    {
        return $this->collectSecurityPaths(static fn (FieldContract $field): bool => $field->isExcludedFromAutosave());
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
     * }
     */
    public function validateRequest(Request $request, ?array $onlyKeys = null, bool $isSubmit = false): array
    {
        $container = $this->resolveContainer();
        $config = $this->getConfig();
        $input = $this->extractRequestPayload($request);
        $input = $this->beforeValidate($input);

        if ($onlyKeys === null && $request->hasHeader('Precognition-Validate-Only')) {
            $header = (string) $request->header('Precognition-Validate-Only', '');
            $parsed = array_values(array_filter(
                array_map('trim', explode(',', $header)),
                static fn (string $key): bool => $key !== '',
            ));
            $onlyKeys = $parsed !== [] ? $parsed : null;
        }

        $authContext = [
            'user' => $request->user(),
            'record' => $this->record,
            'form' => $this,
            'request' => $request,
        ];

        $originalState = $this->record !== null
            ? $this->resolveSerializer($container)->hydrateRecordState($this, $this->record, $authContext)
            : [];

        $ownerKey = $this->tryResolveOwnerKey($request);
        $tenantId = $this->resolveTenantContext($container)->resolve($request);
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

        return $validator->validate(
            nodes: $this->schema(),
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
        );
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
        );

        $this->assertBoundRecordMatchesToken($payload);

        $actionName = $request->input('_action');
        $actionName = is_string($actionName) && $actionName !== '' ? $actionName : null;
        $matchedAction = $this->findAction($actionName);

        $liveResponse = null;

        $execute = function () use ($container, $config, $request, $payload, $actionName, $matchedAction, &$liveResponse): array {
            $outcome = $this->executeSubmitPipeline($container, $config, $request, $payload, $actionName, $matchedAction);
            $liveResponse = $outcome['response'];

            return $outcome['replay'];
        };

        try {
            if ($config->usesIdempotency()) {
                $idempotencyStore = $container->make(IdempotencyStore::class);

                $replay = $idempotencyStore->remember(
                    key: $payload->idempotencyKey,
                    callback: $execute,
                    ttlSeconds: $this->idempotencyTtlSeconds($container),
                    tenantId: $payload->tenantId,
                );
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
        }

        if ($liveResponse !== null) {
            return $liveResponse;
        }

        return $this->reconstructReplayResponse($replay, $request);
    }

    abstract public function handle(mixed $data): mixed;

    /**
     * @return array{response: mixed, replay: array<string, mixed>}
     */
    private function executeSubmitPipeline(
        Container $container,
        FormConfig $config,
        Request $request,
        ContextTokenPayload $payload,
        ?string $actionName,
        ?AbstractAction $matchedAction,
    ): array {
        $this->clearExternalErrors();

        $authContext = [
            'user' => $request->user(),
            'record' => $this->record,
            'form' => $this,
            'request' => $request,
        ];

        $acknowledgedWarnings = $this->extractAcknowledgedWarnings($request);
        $expectsPlainJson = $request->expectsJson() && ! $request->header('X-Inertia');

        $rawInput = $this->extractRequestPayload($request);
        $input = $this->beforeValidate($rawInput);

        $serializer = $this->resolveSerializer($container);
        $originalState = $this->record !== null
            ? $serializer->hydrateRecordState($this, $this->record, $authContext)
            : [];

        $rawKey = $this->record?->getKey();
        $subjectId = is_int($rawKey) || is_string($rawKey) ? $rawKey : null;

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

        $validator = $container->make(FormValidator::class);

        $validation = $validator->validate(
            nodes: $this->schema(),
            data: $input,
            formId: $this->id(),
            formMessages: $this->messages(),
            originalState: $originalState,
            context: $authContext,
            onlyKeys: null,
            bailByDefault: $config->bailsByDefault(),
            optionContext: $optionContext,
            isSubmit: true,
            computedVariables: $config->getComputedVariables(),
            today: CarbonImmutable::now($config->getTimezone())->toDateString(),
            formSoftRules: $this->softRules(),
            formSoftMessages: $this->softMessages(),
            formActionableMessages: $this->actionableMessages(),
            softValidationMode: $config->getSoftValidationMode(),
            feedbackResolver: fn (array $data, ?array $keys, array $errors): array => $this->validationFeedback($data, $keys, $errors),
        );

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
            );
        }

        $validated = $validation['data'];
        $persistable = $this->extractPersistableData($validated, $validated);
        $persistable = $this->beforeSave($persistable);

        $transactions = $container->make(FormTransactionManager::class);

        $result = $transactions->run(function () use ($container, $config, $payload, $transactions, $authContext, &$persistable, $validated, $validation, $expectsPlainJson): mixed {
            if ($this->record !== null && $this->record->exists && $config->usesOptimisticLock()) {
                $guard = $container->make(OptimisticLockGuard::class);

                $guard->assertUnchanged(
                    model: $this->record,
                    expectedHash: $payload->optimisticLockHash,
                    column: $config->getOptimisticLockColumn(),
                );
            }

            $this->promoteUploads($container, $persistable, $payload, $transactions);

            $dtoClass = $config->getDtoClass();
            if ($dtoClass !== null) {
                $hydrator = $container->make(DtoHydrator::class);

                if ($this->record !== null) {
                    $this->persistRecord($container, $persistable, $validated, $authContext);
                }

                $dto = $hydrator->hydrate($dtoClass, $persistable);

                $handled = $this->handle($dto);
            } else {
                if ($this->record !== null) {
                    $this->persistRecord($container, $persistable, $validated, $authContext);
                }

                $handled = $this->handle($persistable);
            }

            if ($this->hasExternalErrors()) {
                $external = $this->getExternalErrors();
                $this->clearExternalErrors();

                throw FormValidationException::fromFeedback(
                    errors: $external['errors'],
                    errorBag: $this->errorBag(),
                    warnings: $validation['warnings'],
                    requiredWarnings: $validation['requiredWarnings'],
                    warningsRequireAcknowledgement: false,
                    positive: $validation['positive'],
                    info: $validation['info'],
                    actionableErrors: $external['actionableErrors'],
                    asJsonResponse: $expectsPlainJson,
                    formId: $this->id(),
                );
            }

            return $handled;
        }, $this->record?->getConnectionName());

        // Isolate post-commit hooks so failures after commit never prevent IdempotencyStore
        // from persisting the replay payload and triggering duplicate writes on retry.
        try {
            $this->afterSave($result, $persistable);
        } catch (\Throwable $exception) {
            $this->logPostCommitWarning($container, 'Form afterSave hook failed after transaction commit.', $payload, $exception);
        }

        try {
            $this->purgeDraftsAndAutosaves($container, $config, $payload->ownerKey, $subjectId, $payload->tenantId);
        } catch (\Throwable $exception) {
            $this->logPostCommitWarning($container, 'Failed to purge form drafts or autosaves after transaction commit.', $payload, $exception);
        }

        try {
            $this->dispatchSubmittedEvent($container, $payload, $subjectId, $actionName, $persistable);
        } catch (\Throwable $exception) {
            $this->logPostCommitWarning($container, 'Failed to dispatch FormSubmitted event after transaction commit.', $payload, $exception);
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
     * @param  array<string, mixed>  $persistable
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $authContext
     */
    private function persistRecord(Container $container, array $persistable, array $validated, array $authContext = []): void
    {
        if ($this->record === null) {
            return;
        }

        $persister = $container->make(EloquentPersister::class);

        $this->record = $persister->persist(
            record: $this->record,
            data: $persistable,
            schema: $this->schema(),
            state: $validated,
            context: $authContext,
        );
    }

    /**
     * @param  array<string, mixed>  $persistable
     */
    private function promoteUploads(
        Container $container,
        array &$persistable,
        ContextTokenPayload $payload,
        FormTransactionManager $transactions,
    ): void {
        if ($payload->allowedUploads === []) {
            return;
        }

        if (! $this->containsTempUploadToken($persistable)) {
            return;
        }

        $uploadStore = $container->make(TempUploadStore::class);

        $this->promoteNodeUploads($this->schema(), $persistable, $payload, $uploadStore, $transactions, null, null);
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $data
     */
    private function promoteNodeUploads(
        array $nodes,
        array &$data,
        ContextTokenPayload $payload,
        TempUploadStore $uploadStore,
        FormTransactionManager $transactions,
        ?string $dataPrefix,
        ?string $trackingPrefix,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof Repeater) {
                $containerPath = $this->joinPath($dataPrefix, $node->getName());
                $containerTracking = $this->joinPath($trackingPrefix, $node->getName());
                $rows = PathResolver::get($data, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                foreach ($rows as $index => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $row */
                    $this->promoteNodeUploads([...$node->getChildren(), ...$node->getPivotSchema()], $row, $payload, $uploadStore, $transactions, null, $containerTracking);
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

                $this->promoteNodeUploads($node->getChildren(), $data, $payload, $uploadStore, $transactions, $nextDataPrefix, $nextTrackingPrefix);

                continue;
            }

            if (! $node instanceof FileUpload) {
                continue;
            }

            $dataPath = $this->joinPath($dataPrefix, $node->getName());
            $trackingPath = $this->joinPath($trackingPrefix, $node->getName());

            if (! in_array($trackingPath, $payload->allowedUploads, true)) {
                continue;
            }

            if (! PathResolver::exists($data, $dataPath)) {
                continue;
            }

            $value = PathResolver::get($data, $dataPath);
            $promoted = $this->promoteUploadValue($value, $node, $trackingPath, $payload, $uploadStore, $transactions);
            PathResolver::set($data, $dataPath, $promoted);
        }
    }

    private function promoteUploadValue(
        mixed $value,
        FileUpload $field,
        string $trackingPath,
        ContextTokenPayload $payload,
        TempUploadStore $uploadStore,
        FormTransactionManager $transactions,
    ): mixed {
        $token = $this->extractTempToken($value);
        if ($token !== null) {
            return $uploadStore->promote(
                token: $token,
                ownerKey: $payload->ownerKey,
                formId: $this->id(),
                fieldPath: $trackingPath,
                disk: $field->getDisk(),
                directory: $field->getDirectory(),
                transactions: $transactions,
                tenantId: $payload->tenantId,
            );
        }

        if ($field->isMultiple() && is_array($value)) {
            $promotedList = [];
            foreach ($value as $entry) {
                $entryToken = $this->extractTempToken($entry);
                if ($entryToken !== null) {
                    $promotedList[] = $uploadStore->promote(
                        token: $entryToken,
                        ownerKey: $payload->ownerKey,
                        formId: $this->id(),
                        fieldPath: $trackingPath,
                        disk: $field->getDisk(),
                        directory: $field->getDirectory(),
                        transactions: $transactions,
                        tenantId: $payload->tenantId,
                    );
                } else {
                    $promotedList[] = $entry;
                }
            }

            return $promotedList;
        }

        return $value;
    }

    private function extractTempToken(mixed $value): ?string
    {
        if (is_string($value) && str_starts_with($value, 'tmp_')) {
            return $value;
        }

        if (is_array($value) && isset($value['token']) && is_string($value['token']) && str_starts_with($value['token'], 'tmp_')) {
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
            if ($postSubmit === PostSubmitBehavior::ResetAndStay) {
                $freshInitialValues = $serializer->extractDefaults($this, $authContext);
                foreach ($matchedAction?->getPreserveFields() ?? [] as $fieldPath) {
                    if (PathResolver::exists($validated, $fieldPath)) {
                        PathResolver::set($freshInitialValues, $fieldPath, PathResolver::get($validated, $fieldPath));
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
        );

        $flashPayload = $submissionResult->toFlashPayload($this->id());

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
            version: $this->version(),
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
     * @param  callable(FieldContract): bool  $predicate
     * @return list<string>
     */
    private function collectSecurityPaths(callable $predicate): array
    {
        $paths = [];
        $this->walkSecurityPaths($this->schema(), null, $predicate, $paths);

        return array_values(array_unique($paths));
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  callable(FieldContract): bool  $predicate
     * @param  list<string>  $paths
     */
    private function walkSecurityPaths(array $nodes, ?string $prefix, callable $predicate, array &$paths): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Repeater) {
                $nextPrefix = $this->joinPath($prefix, $node->getName()).'.*';
                $this->walkSecurityPaths([...$node->getChildren(), ...$node->getPivotSchema()], $nextPrefix, $predicate, $paths);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->walkSecurityPaths($node->getChildren(), $nextPrefix, $predicate, $paths);

                continue;
            }

            if ($node instanceof FieldContract && $predicate($node)) {
                $paths[] = $this->joinPath($prefix, $node->getName());
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function extractRequestPayload(Request $request): array
    {
        $payload = $request->all();
        foreach (self::INTERNAL_KEYS as $key) {
            unset($payload[$key]);
        }

        /** @var array<string, mixed> $payload */
        return $payload;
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
    ): void {
        try {
            if ($container->bound('log')) {
                Log::warning($message, [
                    'form_id' => $this->id(),
                    'idempotency_key_hash' => hash('sha256', $payload->idempotencyKey),
                    'exception' => $exception::class,
                    'error' => $exception->getMessage(),
                ]);
            }
        } catch (\Throwable) {
            // Logging failure must never override the committed submission outcome.
        }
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
}
