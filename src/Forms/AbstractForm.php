<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms;

use Eidos\Forms\Actions\AbstractAction;
use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Events\FormSubmitted;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\OptimisticLockException;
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
use Eidos\Forms\Testing\TestableForm;
use Eidos\Forms\Validation\FormValidator;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Response;

abstract class AbstractForm
{
    private const INTERNAL_KEYS = ['contextToken', '_contextToken', '_action', '_method', '_token'];

    private const CLIENT_ONLY_AUTOSAVE_DRIVERS = ['local_storage', 'session_storage', 'null'];

    protected int $version = 1;

    protected ?Model $record = null;

    protected ?string $draftId = null;

    private ?FormConfig $resolvedConfig = null;

    public static function make(mixed ...$args): static
    {
        $instance = IlluminateContainer::getInstance()->make(static::class, $args);
        if (! $instance instanceof static) {
            throw new \RuntimeException('Unable to resolve form class [' . static::class . '].');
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
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function migrateDraft(array $data, int $fromVersion): array
    {
        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function beforeFill(array $data): array
    {
        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function afterFill(array $data): array
    {
        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function beforeValidate(array $data): array
    {
        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function beforeSave(array $data): array
    {
        return $data;
    }

    /**
     * @param array<string, mixed> $changes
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
            $bound = $container->make('request');
            if ($bound instanceof Request) {
                $request = $bound;
            }
        }

        $serializer = $container->make(SchemaSerializer::class);
        if (! $serializer instanceof SchemaSerializer) {
            $serializer = new SchemaSerializer($container);
        }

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
     * Decrypt, version-migrate, map `aliasFrom()` renames, and drop unknown keys from draft/autosave payloads.
     *
     * @param array<string, mixed> $rawPayload
     * @return array<string, mixed>
     */
    public function hydrateDraftPayload(array $rawPayload, int $fromVersion): array
    {
        $data = FieldEncryption::decryptPayload($rawPayload);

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
     * @param array<string, mixed> $validated
     * @param array<string, mixed> $state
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
        return $this->collectSecurityPaths(static fn (FieldContract $field): bool => $field->isRedacted());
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
     * @param list<string>|null $onlyKeys
     * @return array{data: array<string, mixed>, errors: array<string, list<string>>, valid: bool}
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
        $rawKey = $this->record?->getKey();
        $subjectId = is_int($rawKey) || is_string($rawKey) ? $rawKey : null;

        $optionContext = new OptionContext(
            formId: $this->id(),
            fieldPath: null,
            ownerKey: $ownerKey,
            subjectId: $subjectId,
            dependencies: $input,
            tenantId: null,
            user: $request->user(),
            meta: [],
        );

        $validator = $container->make(FormValidator::class);
        if (! $validator instanceof FormValidator) {
            $validator = new FormValidator();
        }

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

        $payload = ContextSigner::verify(
            token: $rawToken,
            request: $request,
            expectedFormKey: $this->id(),
            allowSchemaLoad: false,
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
                if (! $idempotencyStore instanceof IdempotencyStore) {
                    throw new \RuntimeException('IdempotencyStore is not properly bound in the container.');
                }

                $replay = $idempotencyStore->remember(
                    key: $payload->idempotencyKey,
                    callback: $execute,
                    ttlSeconds: $this->idempotencyTtlSeconds($container),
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
        $authContext = [
            'user' => $request->user(),
            'record' => $this->record,
            'form' => $this,
            'request' => $request,
        ];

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
            tenantId: null,
            user: $request->user(),
            meta: [],
        );

        $validator = $container->make(FormValidator::class);
        if (! $validator instanceof FormValidator) {
            $validator = new FormValidator();
        }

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
        );

        if (! $validation['valid']) {
            throw ValidationException::withMessages($validation['errors'])->errorBag($this->errorBag());
        }

        $validated = $validation['data'];
        $persistable = $this->extractPersistableData($validated, $validated);
        $persistable = $this->beforeSave($persistable);

        $transactions = $container->make(FormTransactionManager::class);
        if (! $transactions instanceof FormTransactionManager) {
            throw new \RuntimeException('FormTransactionManager is not properly bound in the container.');
        }

        $result = $transactions->run(function () use ($container, $config, $payload, $transactions, &$persistable, $validated): mixed {
            if ($this->record !== null && $this->record->exists && $config->usesOptimisticLock()) {
                $guard = $container->make(OptimisticLockGuard::class);
                if (! $guard instanceof OptimisticLockGuard) {
                    throw new \RuntimeException('OptimisticLockGuard is not properly bound in the container.');
                }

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
                if (! $hydrator instanceof DtoHydrator) {
                    throw new \RuntimeException('DtoHydrator is not properly bound in the container.');
                }

                if ($this->record !== null) {
                    $this->persistRecord($container, $persistable, $validated);
                }

                $dto = $hydrator->hydrate($dtoClass, $persistable);

                return $this->handle($dto);
            }

            if ($this->record !== null) {
                $this->persistRecord($container, $persistable, $validated);
            }

            return $this->handle($persistable);
        });

        $this->afterSave($result, $persistable);

        $this->purgeDraftsAndAutosaves($container, $config, $payload->ownerKey, $subjectId);

        $this->dispatchSubmittedEvent($container, $payload, $subjectId, $actionName, $persistable);

        return $this->buildPostSubmitOutcome(
            request: $request,
            config: $config,
            payload: $payload,
            serializer: $serializer,
            authContext: $authContext,
            validated: $validated,
            matchedAction: $matchedAction,
            result: $result,
        );
    }

    /**
     * @param array<string, mixed> $persistable
     * @param array<string, mixed> $validated
     */
    private function persistRecord(Container $container, array $persistable, array $validated): void
    {
        if ($this->record === null) {
            return;
        }

        $persister = $container->make(EloquentPersister::class);
        if (! $persister instanceof EloquentPersister) {
            throw new \RuntimeException('EloquentPersister is not properly bound in the container.');
        }

        $this->record = $persister->persist(
            record: $this->record,
            data: $persistable,
            schema: $this->schema(),
            state: $validated,
        );
    }

    /**
     * @param array<string, mixed> $persistable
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
        if (! $uploadStore instanceof TempUploadStore) {
            throw new \RuntimeException('TempUploadStore is not properly bound in the container.');
        }

        $this->promoteNodeUploads($this->schema(), $persistable, $payload, $uploadStore, $transactions, null, null);
    }

    /**
     * @param list<NodeContract> $nodes
     * @param array<string, mixed> $data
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
                    $this->promoteNodeUploads($node->getChildren(), $row, $payload, $uploadStore, $transactions, null, $containerTracking);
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
     * @param array<int|string, mixed> $data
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
    ): void {
        if ($config->draftsEnabled() && $config->purgesDraftsOnSubmit() && $container->bound(DraftManager::class)) {
            $draftManager = $container->make(DraftManager::class);
            if ($draftManager instanceof DraftManager) {
                $draftKey = new DraftKey(
                    formKey: $this->id(),
                    ownerKey: $ownerKey,
                    subjectId: $subjectId,
                    tenantId: null,
                );
                $draftManager->driver($config->getDraftDriver())->delete($draftKey, $this->draftId);
            }
        }

        if (
            $config->autosaveEnabled()
            && $config->purgesAutosaveOnSubmit()
            && ! in_array($config->getAutosaveDriver(), self::CLIENT_ONLY_AUTOSAVE_DRIVERS, true)
            && $container->bound(AutosaveManager::class)
        ) {
            $autosaveManager = $container->make(AutosaveManager::class);
            if ($autosaveManager instanceof AutosaveManager) {
                $autosaveKey = new AutosaveKey(
                    formKey: $this->id(),
                    ownerKey: $ownerKey,
                    subjectId: $subjectId,
                    tenantId: null,
                );
                $autosaveManager->driver($config->getAutosaveDriver())->delete($autosaveKey);
            }
        }
    }

    /**
     * @param array<string, mixed> $persistable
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
        );

        $dispatcher = $container->make('events');
        if (method_exists($dispatcher, 'dispatch')) {
            $dispatcher->dispatch($event);
        }
    }

    /**
     * @param array<string, mixed> $authContext
     * @param array<string, mixed> $validated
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
    ): array {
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
            }
        }

        $rotatedToken = ($result instanceof FormSubmissionResult && $result->contextToken !== null)
            ? $result->contextToken
            : $this->rotateContextToken($payload, $config);

        $submissionResult = new FormSubmissionResult(
            postSubmit: $postSubmit,
            response: $result instanceof FormSubmissionResult ? $result->response : null,
            initialValues: $freshInitialValues,
            contextToken: $rotatedToken,
            message: $result instanceof FormSubmissionResult ? $result->message : null,
            reloadOnly: $result instanceof FormSubmissionResult
                ? $result->reloadOnly
                : ($matchedAction?->getReloadOnly() ?? []),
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
     * @param array<string, mixed>|null $flash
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
                'data' => $response->getData(true),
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

    /**
     * @param array<string, mixed> $replay
     */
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
                $redirect->setSession($request->session());
                if (isset($replay['flash']) && is_array($replay['flash'])) {
                    $redirect->with('formBuilder', $replay['flash']);
                }
            }

            return $redirect;
        }

        if ($kind === 'json') {
            $status = isset($replay['status']) && is_int($replay['status']) ? $replay['status'] : 200;

            return new JsonResponse($replay['data'] ?? [], $status);
        }

        if ($kind === 'value') {
            return $replay['value'] ?? null;
        }

        return $replay;
    }

    /**
     * @param array<string, mixed> $flashPayload
     */
    private function redirectBack(array $flashPayload): RedirectResponse
    {
        $container = $this->resolveContainer();
        if ($container->bound('redirect')) {
            $redirector = $container->make('redirect');
            if (is_object($redirector) && method_exists($redirector, 'back')) {
                $response = $redirector->back();
                if ($response instanceof RedirectResponse) {
                    return $response->with('formBuilder', $flashPayload);
                }
            }
        }

        $redirect = new RedirectResponse('/');
        if ($container->bound('request')) {
            $request = $container->make('request');
            if ($request instanceof Request && $request->hasSession()) {
                $redirect->setSession($request->session());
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
        ));
    }

    /**
     * @param list<NodeContract> $nodes
     * @param array<string, mixed> $source
     * @param array<string, mixed> $rootSource
     * @param array<string, mixed> $hydrated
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

                $rows = [];
                foreach ($resolved['value'] as $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $row */
                    $hydratedRow = [];
                    $this->hydrateKnownNodes($node->getChildren(), $row, $rootSource, null, $hydratedRow);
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
     * @param array<string, mixed> $source
     * @param array<string, mixed> $rootSource
     * @param list<string> $aliases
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
     * @param list<NodeContract> $nodes
     * @param array<string, mixed> $validated
     * @param array<string, mixed> $state
     * @param array<string, mixed> $persistable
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

                $extractedRows = [];
                foreach ($rows as $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $row */
                    $extractedRow = [];
                    $this->extractNodes($node->getChildren(), $row, $state, null, $extractedRow);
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
     * @param callable(FieldContract): bool $predicate
     * @return list<string>
     */
    private function collectSecurityPaths(callable $predicate): array
    {
        $paths = [];
        $this->walkSecurityPaths($this->schema(), null, $predicate, $paths);

        return array_values(array_unique($paths));
    }

    /**
     * @param list<NodeContract> $nodes
     * @param callable(FieldContract): bool $predicate
     * @param list<string> $paths
     */
    private function walkSecurityPaths(array $nodes, ?string $prefix, callable $predicate, array &$paths): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Repeater) {
                $nextPrefix = $this->joinPath($prefix, $node->getName()) . '.*';
                $this->walkSecurityPaths($node->getChildren(), $nextPrefix, $predicate, $paths);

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

    private function extractContextToken(Request $request): string
    {
        $headerToken = $request->header('X-Form-Context-Token');
        if (is_string($headerToken) && trim($headerToken) !== '') {
            return trim($headerToken);
        }

        $bodyToken = $request->input('contextToken', $request->input('_contextToken', ''));

        return is_string($bodyToken) ? trim($bodyToken) : '';
    }

    private function assertBoundRecordMatchesToken(ContextTokenPayload $payload): void
    {
        if ($this->record === null) {
            return;
        }

        if ($payload->subjectType !== null && $this->record::class !== $payload->subjectType) {
            throw new InvalidContextTokenException('The form context token does not match the target record type.');
        }

        if ($payload->subjectId !== null) {
            $rawKey = $this->record->getKey();
            $currentId = is_int($rawKey) || is_string($rawKey) ? (string) $rawKey : '';
            if (! hash_equals((string) $payload->subjectId, $currentId)) {
                throw new InvalidContextTokenException('The form context token does not match the target record.');
            }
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

    private function resolveSerializer(Container $container): SchemaSerializer
    {
        $serializer = $container->make(SchemaSerializer::class);

        return $serializer instanceof SchemaSerializer ? $serializer : new SchemaSerializer($container);
    }

    private function optimisticLockMessage(Container $container, OptimisticLockException $exception): string
    {
        if ($container->bound('translator')) {
            $translator = $container->make('translator');
            if ($translator instanceof Translator) {
                $key = 'form-builder::form-builder.errors.optimistic_lock';
                if ($translator->has($key)) {
                    $translated = $translator->get($key);
                    if (is_string($translated)) {
                        return $translated;
                    }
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
        if (! $config instanceof ConfigRepository) {
            return 86400;
        }

        $ttl = $config->get('form-builder.security.idempotency_ttl_seconds', 86400);

        return is_int($ttl) && $ttl > 0 ? $ttl : (is_numeric($ttl) && (int) $ttl > 0 ? (int) $ttl : 86400);
    }

    private function contextTtlMinutes(Container $container): int
    {
        if (! $container->bound('config')) {
            return 240;
        }

        $config = $container->make('config');
        if (! $config instanceof ConfigRepository) {
            return 240;
        }

        $ttl = $config->get('form-builder.security.context_ttl_minutes', 240);

        return is_int($ttl) && $ttl > 0 ? $ttl : (is_numeric($ttl) && (int) $ttl > 0 ? (int) $ttl : 240);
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
