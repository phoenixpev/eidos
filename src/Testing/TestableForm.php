<?php

declare(strict_types=1);

namespace Eidos\Forms\Testing;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Conditions\ConditionEvaluator;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Contracts\SchemaArchiveContract;
use Eidos\Forms\Contracts\TempUploadRepositoryContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Enums\ScanStatus;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Formulas\FormulaAst;
use Eidos\Forms\Formulas\FormulaEvaluator;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Persistence\TempUploadLedger;
use Eidos\Forms\Schema\History\SchemaArchive;
use Eidos\Forms\Submissions\SubmissionStore;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Uploads\TempUploadData;
use Eidos\Forms\Uploads\UploadOwner;
use finfo;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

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
            $method = $form->getConfig()->getEndpointMethod();
            $request = $this->buildRequest($method, $payload);

            $previousSubmission = $this->resolveStoreLastRecorded($form->id());
            $this->hasSubmitted = true;
            $this->capturedSubmission = null;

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
        SchemaSnapshotAssertion::assertMatches(
            schema: $this->lastSchema ?? $this->schema(),
            snapshotPath: $snapshotPath,
            update: $update,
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

            $nodeVisible = $ancestorVisible && $evaluator->evaluate($visibleCondition, $state, [], $variables);
            $nodeReadonly = $ancestorReadonly
                || (bool) ($node['readonly'] ?? false)
                || ($readonlyCondition !== null && $evaluator->evaluate($readonlyCondition, $state, [], $variables));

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

        $store = $this->container->make(SubmissionStore::class);

        return $store instanceof SubmissionStore ? $store->lastRecorded($formKey) : null;
    }

    private function resolveSchemaArchive(): SchemaArchiveContract
    {
        if ($this->container->bound(SchemaArchiveContract::class)) {
            $archive = $this->container->make(SchemaArchiveContract::class);
            if ($archive instanceof SchemaArchiveContract) {
                return $archive;
            }
        }

        if ($this->container->bound(SchemaArchive::class)) {
            $archive = $this->container->make(SchemaArchive::class);
            if ($archive instanceof SchemaArchive) {
                return $archive;
            }
        }

        return new SchemaArchive($this->container);
    }

    private function resolveTempUploadLedger(): TempUploadRepositoryContract
    {
        if ($this->container->bound(TempUploadRepositoryContract::class)) {
            $repo = $this->container->make(TempUploadRepositoryContract::class);
            if ($repo instanceof TempUploadRepositoryContract) {
                return $repo;
            }
        }

        if ($this->container->bound(TempUploadLedger::class)) {
            $ledger = $this->container->make(TempUploadLedger::class);
            if ($ledger instanceof TempUploadLedger) {
                return $ledger;
            }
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

    private function hasFilesystemDisk(string $disk): bool
    {
        if (! $this->container->bound('config')) {
            return false;
        }

        $disks = $this->container->make('config')->get('filesystems.disks');

        return is_array($disks) && array_key_exists($disk, $disks) && is_array($disks[$disk]);
    }
}
