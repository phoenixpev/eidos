<?php

declare(strict_types=1);

namespace Eidos\Forms;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Access\FormAccessContext;
use Eidos\Forms\Access\InvitationAccessGate;
use Eidos\Forms\Access\InvitationManager;
use Eidos\Forms\Access\PasswordAccessGate;
use Eidos\Forms\Ai\AiAccessGate;
use Eidos\Forms\Ai\AiTrigger;
use Eidos\Forms\Availability\AvailabilityGuard;
use Eidos\Forms\BotDetection\BotDetectionContext;
use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\Branding\BrandingResolver;
use Eidos\Forms\Broadcasting\PresenceChannelAuthorizer;
use Eidos\Forms\Caching\CompiledSchemaBlueprint;
use Eidos\Forms\Caching\SchemaCache;
use Eidos\Forms\Capacity\CapacityService;
use Eidos\Forms\Collaboration\DraftReviewSerializer;
use Eidos\Forms\Collaboration\ReviewCommentStore;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Contracts\BlockContract;
use Eidos\Forms\Contracts\BrandingResolverContract;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Contracts\SchemaArchiveContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Drivers\Draft\DraftRecord;
use Eidos\Forms\Drivers\Schema\PhpSchemaDriver;
use Eidos\Forms\Duplicates\DuplicateCheck;
use Eidos\Forms\Duplicates\DuplicateDetectionService;
use Eidos\Forms\Engine\DependencyGraphCompiler;
use Eidos\Forms\Engine\Engine;
use Eidos\Forms\Engine\Values;
use Eidos\Forms\Enums\ClearWhenHidden;
use Eidos\Forms\Enums\Density;
use Eidos\Forms\Enums\FormLayout;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\LabelPosition;
use Eidos\Forms\Enums\ThemePreset;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Events\CapacityChanged;
use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Fields\AbstractDisplayElement;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\Calculated;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\Combobox;
use Eidos\Forms\Fields\DatePicker;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\DateTimePicker;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Fields\MorphToSelect;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\RadioGroup;
use Eidos\Forms\Fields\RichText;
use Eidos\Forms\Fields\TreeSelect;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Formulas\FormulaAst;
use Eidos\Forms\Formulas\FormulaParser;
use Eidos\Forms\Http\Controllers\DraftHandoffController;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\I18n\LangFilesTranslationStore;
use Eidos\Forms\I18n\TranslationOverlayBuilder;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Logic\ContextVariableResolver;
use Eidos\Forms\Logic\FunctionRegistry;
use Eidos\Forms\Logic\ServerConditionDefinition;
use Eidos\Forms\Logic\ServerConditionEvaluator;
use Eidos\Forms\Moderation\FieldModerationConfig;
use Eidos\Forms\Persistence\EloquentPersister;
use Eidos\Forms\Persistence\OptimisticLockGuard;
use Eidos\Forms\Print\BlankPrintRenderer;
use Eidos\Forms\Privacy\Masking\MaskedValue;
use Eidos\Forms\Privacy\Masking\MaskStrategy;
use Eidos\Forms\Privacy\Masking\MaskTokenService;
use Eidos\Forms\Privacy\Masking\RevealReason;
use Eidos\Forms\Privacy\Masking\RevealService;
use Eidos\Forms\Privacy\PrivacyDefaultsResolver;
use Eidos\Forms\Privacy\PrivacySchemaWalker;
use Eidos\Forms\Quiz\Models\FormQuizAttempt;
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Security\InertiaHistoryEncryptor;
use Eidos\Forms\Security\SpamGuard;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\DevToolsGate;
use Eidos\Forms\Support\FeatureFlagGate;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\SchemaDefinitionResolver;
use Eidos\Forms\Support\SchemaHasher;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\TaskList\TaskStatusResolver;
use Eidos\Forms\Validation\NativeConstraintCompiler;
use Eidos\Forms\Verification\FieldVerificationConfig;
use Eidos\Forms\Verification\VerificationService;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use stdClass;
use Throwable;
use WeakMap;

final class SchemaSerializer
{
    private const CLIENT_ONLY_AUTOSAVE_DRIVERS = ['local_storage', 'session_storage', 'indexed_db', 'null'];

    /** @var WeakMap<NodeContract, true>|null */
    private static ?WeakMap $implicitOtherNodes = null;

    private readonly Container $container;

    private readonly ?FormulaParser $formulaParser;

    public function __construct(?Container $container = null, ?FormulaParser $formulaParser = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
        $this->formulaParser = $formulaParser;
    }

    /**
     * Serialize an AbstractForm into the canonical Phase 1 camelCase JSON schema.
     *
     * @param  array<string, mixed>|null  $draftOverrideValues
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
     * @return array<string, mixed>
     */
    public function serialize(
        AbstractForm $form,
        ?Request $request = null,
        ?string $activeDraftId = null,
        ?array $draftOverrideValues = null,
        bool $encryptHistory = true,
        ?array $preResolvedEffective = null,
        ?string $ownerKeyOverride = null,
    ): array {
        $formId = $form->id();
        $subject = $form->getRecord();
        $subjectType = $subject !== null ? $subject::class : null;
        $rawSubjectKey = $subject?->getKey();
        $subjectId = is_int($rawSubjectKey) || is_string($rawSubjectKey) ? $rawSubjectKey : null;
        $guestLinkMeta = $this->resolveGuestLinkAttribute($request);
        $handoffMeta = $this->resolveHandoffAttribute($request);
        $embedOwnerKey = $ownerKeyOverride !== null ? $this->validateOwnerKeyOverride($ownerKeyOverride) : null;
        $ownerKeyForDrivers = ($guestLinkMeta === null && $embedOwnerKey === null && $request !== null)
            ? ContextSigner::resolveOwnerKey($request)
            : null;
        $tokenOwnerKey = $guestLinkMeta !== null
            ? $guestLinkMeta['ownerKey']
            : ($embedOwnerKey ?? $ownerKeyForDrivers ?? 'guest:default');
        $tenantId = $this->resolveTenantContext()->resolve($request);
        $activeDraftId ??= $handoffMeta['draftId'] ?? $form->getDraftId();

        $authContext = [
            'user' => $request?->user(),
            'record' => $subject,
            'form' => $form,
            'request' => $request,
        ];
        if ($guestLinkMeta !== null && $guestLinkMeta['guestContext'] !== []) {
            $authContext['guestContext'] = $guestLinkMeta['guestContext'];
        }
        if ($handoffMeta !== null && $handoffMeta['stage'] !== null) {
            $authContext['stage'] = $handoffMeta['stage'];
        }

        $effective = $preResolvedEffective ?? $this->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $authContext,
            tenantId: $tenantId,
            resolveTenant: false,
        );
        $rawNodes = $effective['rawNodes'];
        $nodes = $effective['nodes'];
        $config = $effective['config'];
        $driverVersion = $effective['version'];
        $driverFingerprint = $effective['driverFingerprint'];
        $featureGate = $effective['featureGate'];
        $featureScope = $effective['featureScope'];
        $featurePrunedPaths = $effective['prunedPaths'];
        $routePrefix = trim($config->getRoutePrefix(), '/');
        $now = Carbon::now()->getTimestamp();
        $ttlMinutes = $this->contextTtlMinutes();
        $tokenIdempotencyKey = (string) Str::uuid();
        $authHash = $request !== null ? ContextSigner::computeAuthHash($request) : null;
        $invitationId = null;
        $grantedInvitation = null;
        $grantedInvitationGate = null;

        // Evaluate E05 access gates BEFORE hydrating drafts, initialValues, or schema nodes.
        $accessGates = $config->getAccessGates();
        if ($accessGates !== [] && $request !== null) {
            $accessContext = new FormAccessContext(
                formKey: $formId,
                tenantId: $tenantId,
                request: $request,
                user: $request->user() instanceof Authenticatable ? $request->user() : null,
                form: $form,
            );

            foreach ($accessGates as $gate) {
                $gateState = $gate->resolve($accessContext);
                if (! $gateState->isGranted()) {
                    $tokenExpiresAt = $now + ($ttlMinutes * 60);
                    $lockedToken = ContextSigner::issue(new ContextTokenPayload(
                        v: 1,
                        purpose: 'form',
                        formClass: $form::class,
                        formId: $formId,
                        version: $driverVersion,
                        subjectType: $subjectType,
                        subjectId: $subjectId,
                        tenantId: $tenantId,
                        ownerKey: $tokenOwnerKey,
                        idempotencyKey: $tokenIdempotencyKey,
                        optimisticLockHash: null,
                        allowedProviders: [],
                        allowedUploads: [],
                        issuedAt: $now,
                        expiresAt: $tokenExpiresAt,
                        meta: [],
                        authHash: $authHash,
                        locked: true,
                    ));

                    $descriptor = $gate->lockedDescriptor($accessContext);
                    $defaultTitle = $gate instanceof InvitationAccessGate ? 'Invitation required' : 'Access restricted';
                    $defaultMessage = $gate instanceof InvitationAccessGate
                        ? 'A valid invitation link is required to access this form.'
                        : 'Enter the access password to continue.';

                    $accessPayload = [
                        'state' => $gateState->status->value,
                        'gate' => $gate->key(),
                        'reason' => $gateState->reason,
                        'title' => is_string($descriptor['title'] ?? null) && $descriptor['title'] !== '' ? $descriptor['title'] : $defaultTitle,
                        'message' => is_string($descriptor['message'] ?? null) && $descriptor['message'] !== '' ? $descriptor['message'] : $defaultMessage,
                    ];

                    if (isset($descriptor['lockedUntil']) && is_string($descriptor['lockedUntil'])) {
                        $accessPayload['lockedUntil'] = $descriptor['lockedUntil'];
                    }

                    if ($gate instanceof PasswordAccessGate) {
                        $accessPayload['unlockEndpoint'] = $this->routeUrl($routePrefix, "{$formId}/access/unlock");
                    }

                    if ($gate instanceof InvitationAccessGate && $gate->allowsSelfServiceResend()) {
                        $accessPayload['invitationResendEndpoint'] = $this->routeUrl($routePrefix, "{$formId}/invitations/resend");
                    }

                    $lockedPayload = [
                        'id' => $formId,
                        'version' => $driverVersion,
                        'schemaFormat' => 1,
                        'contextRefreshEndpoint' => $this->resolveContextRefreshEndpoint($routePrefix, $formId),
                        'contextToken' => $lockedToken,
                        'errorBag' => $form->errorBag(),
                        'mode' => $config->getMode()->value,
                        'endpoint' => [
                            'url' => $config->getEndpointUrl(),
                            'method' => $config->getEndpointMethod(),
                        ],
                        'ui' => [
                            'theme' => $config->getTheme()->value,
                            'density' => $config->getDensity()->value,
                            'columns' => $config->getColumns(),
                            'gap' => $config->getGap(),
                            'labelPosition' => $config->getLabelPosition()->value,
                            'showProgress' => false,
                            'dirtyGuard' => false,
                            'clearWhenHidden' => $config->getClearWhenHidden()->value,
                            'timezone' => $config->getTimezone(),
                            'wizardNavigation' => $config->getWizardNavigation()->value,
                            'errorDisplay' => $config->getErrorDisplay(),
                            'modal' => $config->getModal(),
                            'shortcuts' => $config->getShortcuts(),
                            'layout' => $config->getLayout()->value,
                            'splitPreview' => $config->getSplitPreview(),
                            'outlineSidebar' => $config->getOutlineSidebar(),
                            'filter' => $config->getFilter(),
                            'bulkEdit' => $config->getBulkEdit(),
                            'conversational' => $config->getConversational(),
                            'history' => $config->getHistoryConfig(),
                        ],
                        'validation' => [
                            'mode' => $config->getValidationMode()->value,
                            'usePrecognition' => false,
                            'endpoint' => '',
                            'debounceMs' => $config->getValidationDebounceMs(),
                            'softMode' => $config->getSoftValidationMode()->value,
                        ],
                        'autosave' => [
                            'enabled' => false,
                            'driver' => 'null',
                            'debounceMs' => $config->getAutosaveDebounceMs(),
                            'endpoint' => '',
                            'ttlHours' => 0,
                            'storageScope' => '',
                            'subjectKey' => null,
                            'offlineQueue' => false,
                            'crossTabSync' => false,
                            'pendingRestore' => null,
                        ],
                        'drafts' => [
                            'enabled' => false,
                            'activeDraftId' => null,
                            'endpoint' => '',
                            'availableDrafts' => [],
                        ],
                        'initialValues' => new stdClass,
                        'readOnlyValues' => new stdClass,
                        'deprecatedFields' => new stdClass,
                        'computedVariables' => [],
                        'schema' => [],
                        'actions' => ['position' => 'right', 'align' => 'end', 'items' => []],
                        'access' => $accessPayload,
                        'session' => $this->serializeSessionSchema($config, $routePrefix, $formId, $request, $authHash, []),
                    ];

                    $botEndpoint = $gate instanceof PasswordAccessGate ? 'access_unlock' : 'invitation_resend';
                    if (
                        ($gate instanceof PasswordAccessGate && $gate->requiresBotToken($accessContext))
                        || ($gate instanceof InvitationAccessGate && $gate->allowsSelfServiceResend())
                    ) {
                        $lockedBot = $this->serializeBotDetection(
                            form: $form,
                            config: $config,
                            request: $request,
                            routePrefix: $routePrefix,
                            formId: $formId,
                            tenantId: $tenantId,
                            idempotencyKey: $tokenIdempotencyKey,
                            ttlSeconds: $ttlMinutes * 60,
                            endpoint: $botEndpoint,
                        );
                        if ($lockedBot !== null) {
                            $lockedPayload['botDetection'] = $lockedBot;
                        }
                    }

                    return $lockedPayload;
                }

                if ($gate instanceof InvitationAccessGate) {
                    $claimId = $gateState->grantClaims['invitation_id'] ?? null;
                    if (is_string($claimId) && $claimId !== '') {
                        $invitationId = $claimId;
                        $grantedInvitationGate = $gate;
                        if ($this->container->bound(InvitationManager::class)) {
                            $grantedInvitation = $this->container->make(InvitationManager::class)->findById($claimId, $formId, $tenantId);
                        }
                    }
                }
            }
        }

        $blueprint = $this->resolveCompiledBlueprint($form, $config, $rawNodes, $driverVersion, $driverFingerprint);
        $computedVariables = $blueprint !== null
            ? $blueprint->computedVariables
            : $this->serializeComputedVariables($config);
        $hashes = $this->resolveHashesFromEffective($rawNodes, $computedVariables, $blueprint);
        $compiledFormulaAsts = $hashes['formulaAsts'];

        // Draft list + optional active draft hydration.
        $availableDrafts = [];
        $resolvedDraftOverride = $draftOverrideValues;
        if ($config->draftsEnabled() && $ownerKeyForDrivers !== null) {
            $draftData = $this->loadDraftState(
                form: $form,
                config: $config,
                ownerKey: $ownerKeyForDrivers,
                subjectId: $subjectId,
                tenantId: $tenantId,
                activeDraftId: $activeDraftId,
                hasExplicitOverride: $draftOverrideValues !== null,
            );
            $availableDrafts = $draftData['availableDrafts'];
            if ($resolvedDraftOverride === null && $draftData['overrideValues'] !== null) {
                $resolvedDraftOverride = $draftData['overrideValues'];
            }
        }

        // Initial values priority: explicit draft/restored override -> bound model (or clone source) -> defaults -> beforeFill/afterFill.
        $defaults = $this->extractDefaultsFromNodes($nodes, $authContext);
        $cloneSource = $subject === null ? $form->getCloneSource() : null;
        $modelData = $subject !== null
            ? $this->hydrateRecordStateFromNodes($nodes, $subject, $authContext)
            : ($cloneSource !== null
                ? $this->hydrateCloneStateFromNodes(
                    nodes: $nodes,
                    source: $cloneSource['record'],
                    config: $config,
                    context: $authContext,
                    except: $cloneSource['except'],
                    includeSensitive: $cloneSource['includeSensitive'],
                )
                : []);
        $modelData = $form->beforeFill($modelData);

        if ($grantedInvitation !== null && $grantedInvitationGate->getPrefillMap() !== []) {
            $invitationManager = $this->container->make(InvitationManager::class);
            $modelData = $invitationManager->applyPrefill(
                input: $modelData,
                invitation: $grantedInvitation,
                prefillMap: $grantedInvitationGate->getPrefillMap(),
                lockPrefilled: $grantedInvitationGate->shouldLockPrefilled(),
            );
        }

        $initialValues = $this->mergeArraysRecursive($defaults, $modelData);
        if ($resolvedDraftOverride !== null) {
            $initialValues = $this->mergeArraysRecursive($initialValues, $resolvedDraftOverride);
        }

        if ($grantedInvitation !== null && $grantedInvitationGate->shouldLockPrefilled() && $grantedInvitationGate->getPrefillMap() !== []) {
            $invitationManager = $this->container->make(InvitationManager::class);
            $initialValues = $invitationManager->applyPrefill(
                input: $initialValues,
                invitation: $grantedInvitation,
                prefillMap: $grantedInvitationGate->getPrefillMap(),
                lockPrefilled: true,
            );
        }

        $initialValues = $form->afterFill($initialValues);

        // Strip feature-pruned and unauthorized keys before serializeNodes() invokes OptionProvider::resolveSelected().
        $this->stripPrunedValuesWithNodes($rawNodes, $initialValues, $featureGate, $featureScope);
        $this->stripUnauthorizedValuesFromNodes($nodes, $authContext, $initialValues);

        // Collect capability allowlists and fail-closed field editability, then serialize nodes.
        $allowlists = CapabilityAllowlistCollector::collect($nodes, $authContext);
        /** @var array<string, mixed> $readOnlyValues */
        $readOnlyValues = [];
        /** @var array<string, string> $deprecatedFields */
        $deprecatedFields = [];
        /** @var list<string> $unauthorizedPaths */
        $unauthorizedPaths = $featurePrunedPaths;

        /** @var list<string> $lockedPrefillPaths */
        $lockedPrefillPaths = ($grantedInvitation !== null && $grantedInvitationGate->shouldLockPrefilled())
            ? array_values($grantedInvitationGate->getPrefillMap())
            : [];

        $serializedSchema = $this->serializeNodes(
            nodes: $nodes,
            authContext: $authContext,
            config: $config,
            formId: $formId,
            routePrefix: $routePrefix,
            ownerKey: $tokenOwnerKey,
            subjectId: $subjectId,
            tenantId: $tenantId,
            initialValues: $initialValues,
            modelData: $modelData,
            displayPrefix: null,
            trackingPrefix: null,
            uploadTrackingPrefix: null,
            unauthorizedPrefix: null,
            recordUnauthorized: true,
            repeaterPath: null,
            repeaterDataKey: null,
            repeaterTypeKey: null,
            repeaterBlockType: null,
            repeaterFramePrefixes: [],
            inBlockBuilder: false,
            ancestorCannotSee: false,
            ancestorCannotEdit: false,
            fieldEditability: $allowlists['fieldEditability'],
            readOnlyValues: $readOnlyValues,
            deprecatedFields: $deprecatedFields,
            unauthorizedPaths: $unauthorizedPaths,
            issuedAt: $now,
            ttlMinutes: $ttlMinutes,
            compiledFormulaAsts: $compiledFormulaAsts,
            inheritedPiiCategories: [],
            tokenIdempotencyKey: $tokenIdempotencyKey,
            lockedPrefillPaths: $lockedPrefillPaths,
        );

        $serializedSchema = $this->pruneStepJumpTargets($serializedSchema);

        if ($unauthorizedPaths !== []) {
            /** @var array<string, mixed> $cleanedInitialValues */
            $cleanedInitialValues = PathResolver::forgetAtPaths($initialValues, $unauthorizedPaths);
            $initialValues = $cleanedInitialValues;
            foreach ($unauthorizedPaths as $path) {
                unset($readOnlyValues[$path]);
            }
        }

        $this->stripPrunedValuesWithNodes($rawNodes, $initialValues, $featureGate, $featureScope);
        $this->stripUnauthorizedRepeaterChildValues($nodes, $authContext, $initialValues, null);

        if ($subjectId !== null && $this->container->bound(PrivacyDefaultsResolver::class) && $this->container->bound(MaskTokenService::class)) {
            $this->maskValuesForNodes(
                nodes: $nodes,
                values: $initialValues,
                formDefaults: $config->getPrivacyDefaults(),
                formId: $formId,
                subjectType: $subjectType,
                subjectId: $subjectId,
                submissionId: null,
                tenantId: $tenantId,
                ownerKey: $tokenOwnerKey,
                expiresAt: $now + ($ttlMinutes * 60),
                onlyIfInSource: $modelData,
                readOnlyValues: $readOnlyValues,
            );
        }

        // Server-side autosave pending restore.
        $pendingRestore = null;
        if ($config->autosaveEnabled() && $ownerKeyForDrivers !== null) {
            $pendingRestore = $this->loadPendingAutosave(
                form: $form,
                config: $config,
                ownerKey: $ownerKeyForDrivers,
                subject: $subject,
                subjectId: $subjectId,
                tenantId: $tenantId,
                rawNodes: $rawNodes,
                nodes: $nodes,
                authContext: $authContext,
                featureGate: $featureGate,
                featureScope: $featureScope,
            );
        }

        $actionArea = $form->actions();
        if ($featureGate !== null) {
            $allowedActions = [];
            foreach ($actionArea->getActions() as $action) {
                if ($featureGate->allows($action->getFeatureFlag(), $action->isFeatureFlagNegated(), $featureScope)) {
                    $allowedActions[] = $action;
                }
            }
            $actionArea = (clone $actionArea)->actions($allowedActions);
        }

        $actions = $actionArea->toArray($authContext);
        if ($config->getActionPosition() !== null) {
            $actions['position'] = $config->getActionPosition()->value;
        }

        $optimisticLockHash = ($subject !== null && $subject->exists && $config->usesOptimisticLock())
            ? OptimisticLockGuard::computeHash($subject, $config->getOptimisticLockColumn())
            : null;

        $tokenMeta = [];
        $tokenExpiresAt = $now + ($ttlMinutes * 60);
        if ($guestLinkMeta !== null) {
            $tokenMeta['linkId'] = $guestLinkMeta['linkId'];
            $tokenMeta['singleUse'] = $guestLinkMeta['singleUse'];
            $tokenMeta['guestExpiresAt'] = $guestLinkMeta['expiresAt'];
            if ($guestLinkMeta['guestContext'] !== []) {
                $tokenMeta['guestContext'] = $guestLinkMeta['guestContext'];
            }
            $tokenExpiresAt = min($tokenExpiresAt, $guestLinkMeta['expiresAt']);
        }
        if ($handoffMeta !== null) {
            $tokenMeta['handoffId'] = $handoffMeta['id'];
            $tokenMeta['handoffDraftId'] = $handoffMeta['draftId'];
            $tokenMeta['handoffFromOwnerKey'] = $handoffMeta['fromOwnerKey'];
            $tokenMeta['handoffStage'] = $handoffMeta['stage'];
            if ($handoffMeta['subjectId'] !== null && $handoffMeta['subjectId'] !== '') {
                $tokenMeta['handoffSubjectId'] = $handoffMeta['subjectId'];
            }
        }
        if ($activeDraftId !== null && $activeDraftId !== '') {
            $tokenMeta['activeDraftId'] = $activeDraftId;
        }

        $tokenTz = null;
        $tokenVars = null;
        $tokenVarsHash = null;
        $contextDefs = $config->getContextVariables();
        $userExposure = $config->getExposeUser();
        $resolvedVariables = null;

        if ($contextDefs !== [] || $userExposure !== []) {
            $variableResolver = $this->container->bound(ContextVariableResolver::class)
                ? $this->container->make(ContextVariableResolver::class)
                : new ContextVariableResolver;
            $rawAllowlist = $this->container->bound('config')
                ? $this->container->make('config')->get('form-builder.logic.context_variables.expose_user_allowlist', [])
                : [];
            $globalAllowlist = [];
            if (is_array($rawAllowlist)) {
                foreach ($rawAllowlist as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        $globalAllowlist[] = trim($item);
                    }
                }
            }

            $viewer = $request?->user();
            $resolvedVariables = $variableResolver->resolveAll(
                formKey: $formId,
                contextDefinitions: $contextDefs,
                userExposure: $userExposure,
                request: $request,
                user: $viewer instanceof Authenticatable ? $viewer : null,
                globalUserAllowlist: $globalAllowlist,
            );
            $tokenTz = $config->getTimezone();
            $tokenVars = [
                'context' => $resolvedVariables['context'],
                'user' => $resolvedVariables['user'],
            ];
            $tokenVarsHash = ContextVariableResolver::hashVariables($tokenVars);
        }

        $offlineConfig = $config->getOfflineConfig();
        $offlineUntilTs = null;
        $offlineMulti = false;
        if ($offlineConfig !== null && $offlineConfig->enabled) {
            $offlineUntilTs = $now + ($offlineConfig->windowHours * 3600);
            $offlineMulti = $offlineConfig->multiSubmitMax !== null;
        }

        $contextToken = ContextSigner::issue(new ContextTokenPayload(
            v: 1,
            purpose: 'form',
            formClass: $form::class,
            formId: $formId,
            version: $driverVersion,
            subjectType: $subjectType,
            subjectId: $subjectId,
            tenantId: $tenantId,
            ownerKey: $tokenOwnerKey,
            idempotencyKey: $tokenIdempotencyKey,
            optimisticLockHash: $optimisticLockHash,
            allowedProviders: $allowlists['allowedProviders'],
            allowedUploads: $allowlists['allowedUploads'],
            issuedAt: $now,
            expiresAt: $tokenExpiresAt,
            meta: $tokenMeta,
            allowedLookups: $allowlists['allowedLookups'],
            allowedCreateForms: $allowlists['allowedCreateForms'],
            tz: $tokenTz,
            authHash: $authHash,
            invitationId: $invitationId,
            vars: $tokenVars,
            varsHash: $tokenVarsHash,
            offlineUntil: $offlineUntilTs,
            offlineMulti: $offlineMulti,
        ));

        $payload = [
            'id' => $formId,
            'version' => $driverVersion,
            'schemaFormat' => 1,
            'schemaHash' => $hashes['schemaHash'],
            'structureHash' => $hashes['structureHash'],
            'contextRefreshEndpoint' => $this->resolveContextRefreshEndpoint($routePrefix, $formId),
            'contextToken' => $contextToken,
            'errorBag' => $form->errorBag(),
            'mode' => $config->getMode()->value,
            'endpoint' => [
                'url' => $config->getEndpointUrl(),
                'method' => $config->getEndpointMethod(),
            ],
            'ui' => [
                'theme' => $config->getTheme()->value,
                'density' => $config->getDensity()->value,
                'columns' => $config->getColumns(),
                'gap' => $config->getGap(),
                'labelPosition' => $config->getLabelPosition()->value,
                'showProgress' => $config->showsProgress(),
                'dirtyGuard' => $config->hasDirtyGuard(),
                'clearWhenHidden' => $config->getClearWhenHidden()->value,
                'timezone' => $config->getTimezone(),
                'wizardNavigation' => $config->getWizardNavigation()->value,
                'errorDisplay' => $config->getErrorDisplay(),
                'modal' => $config->getModal(),
                'shortcuts' => $config->getShortcuts(),
                'layout' => $config->getLayout()->value,
                'splitPreview' => $config->getSplitPreview(),
                'outlineSidebar' => $config->getOutlineSidebar(),
                'filter' => $config->getFilter(),
                'bulkEdit' => $config->getBulkEdit(),
                'conversational' => $config->getConversational(),
                'history' => $config->getHistoryConfig(),
            ],
            'validation' => [
                'mode' => $config->getValidationMode()->value,
                'usePrecognition' => $config->usesPrecognition(),
                'endpoint' => $config->getValidateEndpoint(),
                'debounceMs' => $config->getValidationDebounceMs(),
                'softMode' => $config->getSoftValidationMode()->value,
                'validationMode' => $config->getNativeConstraintsMode()->value,
            ],
            'autosave' => [
                'enabled' => $config->autosaveEnabled(),
                'driver' => $config->getAutosaveDriver(),
                'debounceMs' => $config->getAutosaveDebounceMs(),
                'endpoint' => $this->routeUrl($routePrefix, "{$formId}/autosave"),
                'ttlHours' => $config->getAutosaveTtlHours(),
                'storageScope' => TenantContext::browserStorageScope($tenantId),
                'subjectKey' => $subjectId !== null ? (string) $subjectId : null,
                'offlineQueue' => $config->hasOfflineQueue(),
                'crossTabSync' => $config->hasCrossTabSync(),
                'pendingRestore' => $pendingRestore,
            ],
            'drafts' => [
                'enabled' => $config->draftsEnabled(),
                'activeDraftId' => $activeDraftId,
                'endpoint' => $this->routeUrl($routePrefix, "{$formId}/drafts"),
                'availableDrafts' => $availableDrafts,
            ],
            'templates' => [
                'enabled' => $config->templatesEnabled(),
                'allowShared' => $config->templatesAllowShared(),
                'endpoint' => $config->templatesEnabled() ? $this->routeUrl($routePrefix, "{$formId}/templates") : null,
            ],
            'revisions' => [
                'enabled' => $config->revisionsEnabled(),
                'endpoint' => $config->revisionsEnabled() ? $this->routeUrl($routePrefix, "{$formId}/revisions") : null,
            ],
            'initialValues' => $initialValues === [] ? new stdClass : $initialValues,
            'readOnlyValues' => $readOnlyValues === [] ? new stdClass : $readOnlyValues,
            'deprecatedFields' => $deprecatedFields === [] ? new stdClass : $deprecatedFields,
            'computedVariables' => $computedVariables,
            'schema' => $serializedSchema,
            'actions' => $actions,
        ];

        $sensitivePaths = $this->collectEffectiveSensitivePaths($rawNodes, $config);

        $engineVersion = $this->resolveEngineVersion();
        $engineLocale = $this->container->bound('translator')
            ? (string) $this->container->make('translator')->getLocale()
            : 'en';
        $payload['engine'] = [
            'version' => $engineVersion,
            'timezone' => $config->getTimezone(),
            'locale' => $engineLocale !== '' ? $engineLocale : 'en',
            'serverNow' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.v\Z'),
            'normalizeStrings' => true,
        ];

        if ($resolvedVariables !== null) {
            $payload['variables'] = [
                'context' => $resolvedVariables['context'] === [] ? new stdClass : $resolvedVariables['context'],
                'user' => $resolvedVariables['user'],
            ];
        }

        $clientLookupTables = [];
        foreach ($config->getLookupTables() as $tableName => $table) {
            if (! $table->isServerOnly()) {
                $clientLookupTables[$tableName] = $table->toSchemaArray();
            }
        }
        if ($clientLookupTables !== []) {
            $payload['lookupTables'] = $clientLookupTables;
        }

        $collectedServerConditions = $this->collectVisibleServerConditions($config, $nodes, $authContext);
        if ($collectedServerConditions !== []) {
            $payload['serverConditions'] = $this->evaluateInitialServerConditions(
                formId: $formId,
                definitions: $collectedServerConditions,
                initialValues: $initialValues,
                resolvedVariables: $resolvedVariables,
                request: $request,
                subject: $subject,
                tenantId: $tenantId,
                ownerKey: $tokenOwnerKey,
            );
            $payload['serverConditionsEndpoint'] = $this->routeUrl($routePrefix, "{$formId}/conditions/evaluate");
        }

        $dependencyGraph = $this->collectEvaluationDependencies($nodes);
        if ($dependencyGraph !== []) {
            $payload['evaluationOrder'] = (new DependencyGraphCompiler)->compile($dependencyGraph);
        }

        $guestResumeConfig = $config->getGuestResumeConfig();
        if ($guestResumeConfig !== null) {
            $boundResume = null;
            if ($request !== null && $request->hasSession() && $this->container->bound(GuestResumeService::class)) {
                $resolvedBound = $this->container->make(GuestResumeService::class)->resolveBoundResume(
                    formKey: $formId,
                    session: $request->session(),
                    tenantId: $tenantId !== null ? (string) $tenantId : null,
                );
                if ($resolvedBound !== null && ! $resolvedBound['superseded'] && $resolvedBound['resume']->isActive()) {
                    $boundResume = [
                        'maskedEmail' => GuestResumeService::maskEmail($resolvedBound['resume']->email),
                        'expiresAt' => $resolvedBound['resume']->expires_at->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z'),
                    ];
                }
            }

            $payload['guestResume'] = $guestResumeConfig->toSchemaArray(
                endpoint: $this->routeUrl($routePrefix, "{$formId}/resume-links"),
                resendEndpoint: $this->routeUrl($routePrefix, "{$formId}/resume-links/resend"),
                bound: $boundResume,
            );
        }

        if ($request !== null) {
            $payload['session'] = $this->serializeSessionSchema(
                config: $config,
                routePrefix: $routePrefix,
                formId: $formId,
                request: $request,
                authHash: $authHash,
                sensitivePaths: $sensitivePaths,
            );
        }

        if (DevToolsGate::isInspectorEnabled($this->container)) {
            $payload['dev'] = [
                'inspectorEnabled' => true,
                'showPii' => $this->readConfigBool('form-builder.dev.inspector_show_pii', false),
                'redactedPaths' => $sensitivePaths,
                'fakeDataEndpoint' => $this->routeUrl($routePrefix, "{$formId}/dev/fake-data"),
            ];
        }

        $botPayload = $this->serializeBotDetection(
            form: $form,
            config: $config,
            request: $request,
            routePrefix: $routePrefix,
            formId: $formId,
            tenantId: $tenantId,
            idempotencyKey: $tokenIdempotencyKey,
            ttlSeconds: max(1, $tokenExpiresAt - $now),
            endpoint: 'submit',
        );
        if ($botPayload !== null) {
            $payload['botDetection'] = $botPayload;
        }

        $spamPayload = $this->serializeSpamConfig($formId, $config);
        if ($spamPayload !== null) {
            $payload['spam'] = $spamPayload;
        }

        if ($this->isTelemetryEnabledForForm($config)) {
            $payload['telemetry'] = [
                'enabled' => true,
                'endpoint' => $this->routeUrl($routePrefix, "{$formId}/telemetry"),
            ];
        }

        if ($config->isPdfExportEnabled()) {
            $payload['pdf'] = [
                'enabled' => true,
                'endpoint' => $this->routeUrl($routePrefix, "{$formId}/pdf"),
            ];
        }

        $availabilityConfig = $config->getAvailabilityConfig();
        if ($availabilityConfig !== null && ($availabilityConfig->hasWindow() || $availabilityConfig->hasQuota())) {
            $availabilityGuard = $this->container->bound(AvailabilityGuard::class)
                ? $this->container->make(AvailabilityGuard::class)
                : (! $availabilityConfig->hasQuota() ? new AvailabilityGuard : null);

            if ($availabilityGuard !== null) {
                $payload['availability'] = $availabilityGuard->evaluate(
                    formKey: $formId,
                    config: $availabilityConfig,
                    tenantId: $tenantId,
                    actorKey: $ownerKeyForDrivers ?? $tokenOwnerKey,
                )->toArray();
            }
        }

        if ($config->reviewsEnabled()) {
            $reviewTarget = $activeDraftId !== null && $activeDraftId !== ''
                ? ['type' => 'draft', 'id' => $activeDraftId]
                : ($subjectId !== null ? ['type' => 'record', 'id' => (string) $subjectId] : null);

            $groupedComments = [];
            if ($reviewTarget !== null && $this->container->bound(ReviewCommentStore::class)) {
                $groupedComments = $this->container->make(ReviewCommentStore::class)->listGrouped(
                    formKey: $formId,
                    targetType: $reviewTarget['type'],
                    targetId: $reviewTarget['id'],
                    tenantId: $tenantId,
                );
                $unauthorizedReviewPaths = $this->getUnauthorizedPathsWithEffective($effective, $authContext);
                $groupedComments = self::filterReviewCommentsByPaths($groupedComments, $unauthorizedReviewPaths);
            }

            $serializedReviews = DraftReviewSerializer::serialize(
                groupedComments: $groupedComments,
                enabled: true,
                canReview: $config->canReview($authContext),
                endpoint: $this->routeUrl($routePrefix, "{$formId}/reviews"),
                lockApprovedOnChangesRequested: $config->locksApprovedOnChangesRequested(),
                targetType: $reviewTarget['type'] ?? null,
                targetId: $reviewTarget['id'] ?? null,
            );

            $payload['reviews'] = $serializedReviews['reviews'];
            $payload['reviewComments'] = $serializedReviews['reviewComments'] === []
                ? new stdClass
                : $serializedReviews['reviewComments'];
        }

        if ($config->presenceEnabled() && $this->readConfigBool('form-builder.presence.enabled', false)) {
            $presenceAuthorizer = $this->container->bound(PresenceChannelAuthorizer::class)
                ? $this->container->make(PresenceChannelAuthorizer::class)
                : new PresenceChannelAuthorizer;
            $presencePrefix = $this->readConfigString('form-builder.presence.channel_prefix', 'form-builder.presence');
            $user = $request?->user();
            $rawUserId = $user?->getAuthIdentifier();
            $currentUserId = is_int($rawUserId) || is_string($rawUserId) ? $rawUserId : null;

            $payload['presence'] = [
                'enabled' => true,
                'channel' => $presenceAuthorizer->channelName($presencePrefix, $formId, $tenantId, $subjectId),
                'softLock' => $config->presenceSoftLockEnabled(),
                'currentUserId' => $currentUserId,
            ];
        }

        $partialConfig = $config->getPartialCaptureConfig();
        if ($partialConfig !== null && $partialConfig->enabled) {
            $payload['partialCapture'] = $partialConfig->toClientArray(
                $this->routeUrl($routePrefix, "{$formId}/partial"),
            );
        }

        if ($config->handoffEnabled()) {
            $handoffEndpoint = $activeDraftId !== null && $activeDraftId !== ''
                ? $this->routeUrl($routePrefix, "{$formId}/drafts/{$activeDraftId}/handoff")
                : null;

            $payload['handoff'] = [
                'enabled' => true,
                'stage' => $handoffMeta['stage'] ?? null,
                'endpoint' => $handoffEndpoint,
            ];
        }

        if ($config->getMode() === FormMode::Comparison) {
            $comparisonOriginal = $form->originalValues();
            $comparisonProposed = $form->proposedValues();
            $this->stripPrunedValuesWithNodes($rawNodes, $comparisonOriginal, $featureGate, $featureScope);
            $this->stripUnauthorizedValuesFromNodes($nodes, $authContext, $comparisonOriginal);
            $this->stripPrunedValuesWithNodes($rawNodes, $comparisonProposed, $featureGate, $featureScope);
            $this->stripUnauthorizedValuesFromNodes($nodes, $authContext, $comparisonProposed);

            $maskingActive = $this->container->bound(PrivacyDefaultsResolver::class) && $this->container->bound(MaskTokenService::class);
            $sensitiveComparisonPaths = $this->collectEffectiveSensitivePaths(
                $rawNodes,
                $config,
                includePasswords: true,
                includeMasked: ! $maskingActive,
            );
            if ($sensitiveComparisonPaths !== []) {
                /** @var array<string, mixed> $redactedOriginal */
                $redactedOriginal = PathResolver::forgetAtPaths($comparisonOriginal, $sensitiveComparisonPaths);
                $comparisonOriginal = $redactedOriginal;
                /** @var array<string, mixed> $redactedProposed */
                $redactedProposed = PathResolver::forgetAtPaths($comparisonProposed, $sensitiveComparisonPaths);
                $comparisonProposed = $redactedProposed;
            }

            if ($maskingActive) {
                $this->maskValuesForNodes(
                    nodes: $nodes,
                    values: $comparisonOriginal,
                    formDefaults: $config->getPrivacyDefaults(),
                    formId: $formId,
                    subjectType: $subjectType,
                    subjectId: $subjectId,
                    submissionId: null,
                    tenantId: $tenantId,
                    ownerKey: $tokenOwnerKey,
                    expiresAt: $tokenExpiresAt,
                );
                $this->maskValuesForNodes(
                    nodes: $nodes,
                    values: $comparisonProposed,
                    formDefaults: $config->getPrivacyDefaults(),
                    formId: $formId,
                    subjectType: $subjectType,
                    subjectId: $subjectId,
                    submissionId: null,
                    tenantId: $tenantId,
                    ownerKey: $tokenOwnerKey,
                    expiresAt: $tokenExpiresAt,
                );
            }

            $payload['originalValues'] = $comparisonOriginal === [] ? new stdClass : $comparisonOriginal;
            $payload['proposedValues'] = $comparisonProposed === [] ? new stdClass : $comparisonProposed;
        }

        $quizConfig = $config->getQuizConfig();
        if ($quizConfig !== null) {
            $quizPayload = [
                'attemptsAllowed' => $quizConfig->attempts,
                'feedback' => $quizConfig->feedback->value,
                'passMark' => $quizConfig->passMark,
                'showPoints' => $quizConfig->showPoints,
                'resultView' => $quizConfig->resultView->value,
                'startAttemptEndpoint' => $this->routeUrl($routePrefix, "{$formId}/quiz/attempts"),
                'checkEndpoint' => $this->routeUrl($routePrefix, "{$formId}/quiz/check"),
                'resultEndpoint' => $this->routeUrl($routePrefix, "{$formId}/quiz/attempts/{attemptId}/result"),
            ];

            $activeAttempt = $this->resolveActiveQuizAttempt($request, $formId, $tenantId);
            if ($activeAttempt instanceof FormQuizAttempt) {
                $quizPayload['attemptId'] = $activeAttempt->id;
                $quizPayload['attemptNumber'] = $activeAttempt->attempt_number;
                $quizPayload['resultEndpoint'] = $this->routeUrl($routePrefix, "{$formId}/quiz/attempts/{$activeAttempt->id}/result");

                /** @var array<string, array<string, mixed>> $lockedResults */
                $lockedResults = [];
                foreach ($activeAttempt->locked_answers ?? [] as $questionPath => $entry) {
                    $lockedResults[$questionPath] = $entry['result'];
                }
                $quizPayload['locked'] = $lockedResults === [] ? new stdClass : $lockedResults;
            }

            $payload['quiz'] = $quizPayload;
        }

        $timerConfig = $config->getTimerConfig();
        if ($timerConfig !== null) {
            $payload['timers'] = [
                'durationSeconds' => $timerConfig->durationSeconds,
                'startOn' => $timerConfig->startOn->value,
                'onExpire' => $timerConfig->onExpire->value,
                'warnAt' => $timerConfig->warnAt,
                'essential' => $timerConfig->essential,
                'graceSeconds' => $timerConfig->graceSeconds(),
                'extendable' => $timerConfig->extendable !== null ? [
                    'times' => $timerConfig->extendable->times,
                    'addMinutes' => $timerConfig->extendable->minutes,
                    'promptSeconds' => $timerConfig->extendable->resolvedPromptSeconds($timerConfig->defaultExtendPromptSeconds()),
                ] : null,
                'adjustable' => $timerConfig->adjustable !== null ? [
                    'maxMultiplier' => $timerConfig->adjustable->maxMultiplier,
                ] : null,
                'pausable' => [
                    'allowed' => $timerConfig->pausable->enabled,
                    'maxPauses' => $timerConfig->pausable->maxPauses,
                    'maxTotalSeconds' => $timerConfig->pausable->maxTotalSeconds,
                ],
                'endpoint' => $this->routeUrl($routePrefix, "{$formId}/timer"),
            ];
        }

        $randomizationConfig = $config->getRandomizationConfig();
        if ($randomizationConfig !== null) {
            $payload['randomization'] = $randomizationConfig->toPublicArray();
        }

        $branding = $this->resolveBranding($form, $tenantId);
        if ($branding !== null) {
            $payload['ui']['branding'] = $branding;
        }

        if ($config->getMode() === FormMode::TaskList) {
            $taskResolver = $this->container->bound(TaskStatusResolver::class)
                ? $this->container->make(TaskStatusResolver::class)
                : new TaskStatusResolver;
            $payload['taskList'] = $taskResolver->buildSchemaPayload($form, $initialValues, [], $authContext);
        }

        if ($offlineConfig !== null && $offlineConfig->enabled && $offlineUntilTs !== null) {
            $offlinePayload = $offlineConfig->toArray();
            $offlinePayload['offlineUntil'] ??= CarbonImmutable::createFromTimestampUTC($offlineUntilTs)->toIso8601ZuluString();
            $payload['offline'] = $offlinePayload;
        }

        $i18nPayload = $this->serializeI18nSchema($config, $request, $routePrefix, $formId, $engineLocale);
        if ($i18nPayload !== null) {
            $payload['i18n'] = $i18nPayload;
        }

        $printPayload = $this->serializeBlankPrintSchema(
            form: $form,
            config: $config,
            expiresAt: $tokenExpiresAt,
            tenantId: $tenantId,
            locale: $i18nPayload['locale'] ?? ($engineLocale !== '' ? $engineLocale : 'en'),
        );
        if ($printPayload !== null) {
            $payload['print'] = $printPayload;
        }

        if ($encryptHistory && $request !== null && $this->container->bound(InertiaHistoryEncryptor::class)) {
            $this->container->make(InertiaHistoryEncryptor::class)->encryptForNodes($nodes, $request, $authContext);
        }

        return $payload;
    }

    /**
     * Resolve raw schema nodes, feature-pruned effective nodes, cloned config with overrides,
     * effective driver version, and cache fingerprint through a single authoritative path.
     *
     * @param  array<string, mixed>  $context
     * @return array{
     *     rawNodes: list<NodeContract>,
     *     nodes: list<NodeContract>,
     *     config: FormConfig,
     *     version: int,
     *     driverFingerprint: string,
     *     prunedPaths: list<string>,
     *     featureGate: FeatureFlagGate|null,
     *     featureScope: mixed,
     * }
     */
    public function resolveEffectiveSchema(
        AbstractForm $form,
        ?Request $request = null,
        array $context = [],
        int|string|null $tenantId = null,
        bool $resolveTenant = true,
    ): array {
        $resolvedRequest = $this->resolveEffectiveRequest($request, $context);
        $baseConfig = $form->getConfig();

        if ($tenantId === null && $resolveTenant) {
            $tenantId = $this->resolveTenantContext()->resolve($resolvedRequest);
        }

        [$rawNodes, $driverVersion, $driverFingerprint, $configOverrides] = $this->resolveSchemaSource($form, $baseConfig, $tenantId);
        $config = $this->applyConfigOverrides($baseConfig, $configOverrides);

        $featureGate = $this->container->bound(FeatureFlagGate::class)
            ? $this->container->make(FeatureFlagGate::class)
            : null;
        $featureScope = ($context['user'] ?? null) ?? $resolvedRequest?->user() ?? $tenantId;
        $prunedPaths = [];
        $nodes = $featureGate !== null
            ? $this->pruneFeatureGatedNodes($rawNodes, $featureGate, $featureScope, null, $prunedPaths, true)
            : $rawNodes;
        $nodes = $this->expandCompanionNodes($nodes);

        return [
            'rawNodes' => $rawNodes,
            'nodes' => $nodes,
            'config' => $config,
            'version' => $driverVersion,
            'driverFingerprint' => $driverFingerprint,
            'prunedPaths' => $prunedPaths,
            'featureGate' => $featureGate,
            'featureScope' => $featureScope,
        ];
    }

    /**
     * Strip feature-pruned fields and block entries from a payload using the raw unpruned schema nodes.
     *
     * @param  list<NodeContract>  $rawNodes
     * @param  array<string, mixed>  $values
     */
    public function stripPrunedValuesWithNodes(
        array $rawNodes,
        array &$values,
        ?FeatureFlagGate $featureGate,
        mixed $featureScope,
    ): void {
        if ($featureGate === null) {
            return;
        }

        $this->stripPrunedFeatureValues($rawNodes, $featureGate, $featureScope, $values, null);
    }

    /**
     * Collect security-flagged dot paths from an already resolved schema node list.
     *
     * @param  list<NodeContract>  $nodes
     * @param  callable(FieldContract): bool  $predicate
     * @return list<string>
     */
    public function collectSecurityPathsFromNodes(array $nodes, callable $predicate): array
    {
        $paths = [];
        $this->walkSecurityPaths($this->expandCompanionNodes($nodes), null, $predicate, $paths);

        return array_values(array_unique($paths));
    }

    /**
     * Collect effective sensitive/redacted/encrypted/masked paths resolving container inheritance and PrivacyDefaultsResolver.
     *
     * @param  list<NodeContract>  $nodes
     * @return list<string>
     */
    public function collectEffectiveSensitivePaths(
        array $nodes,
        FormConfig $config,
        bool $includePasswords = false,
        bool $includeMasked = true,
    ): array {
        $expandedNodes = $this->expandCompanionNodes($nodes);

        if (! $this->container->bound(PrivacyDefaultsResolver::class)) {
            return $this->collectSecurityPathsFromNodes(
                $expandedNodes,
                static fn (FieldContract $field): bool => ($includePasswords && $field instanceof PasswordInput)
                    || $field->isRedacted()
                    || $field->isEncrypted()
                    || $field->isSensitive()
                    || ($includeMasked && self::isPrivacyMaskedField($field)),
            );
        }

        $resolver = $this->container->make(PrivacyDefaultsResolver::class);
        $paths = [];
        foreach (PrivacySchemaWalker::walk($expandedNodes, $resolver, $config->getPrivacyDefaults()) as $entry) {
            $field = $entry['field'];
            $resolved = $entry['resolved'];
            if ($includePasswords && $field instanceof PasswordInput) {
                $paths[] = $entry['path'];

                continue;
            }

            if (! $includeMasked && $resolved['masked'] !== null && ! $field->isRedacted() && ! $resolved['encrypted'] && ! $resolved['sensitive']) {
                // Skip fields whose redaction is only derived from masking so callers can emit masked placeholders.
                continue;
            }

            if (
                $resolved['redacted']
                || $resolved['encrypted']
                || $resolved['sensitive']
                || ($includeMasked && $resolved['masked'] !== null)
            ) {
                $paths[] = $entry['path'];
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Recursively mask values for all fields whose effective privacy resolves to a MaskStrategy
     * (including Repeater items, pivotSchema, and BlockBuilder items).
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $formDefaults
     * @param  array<string, mixed>|null  $onlyIfInSource
     * @param  array<string, mixed>|null  $readOnlyValues
     */
    public function maskValuesForNodes(
        array $nodes,
        array &$values,
        array $formDefaults,
        string $formId,
        ?string $subjectType,
        int|string|null $subjectId,
        ?string $submissionId,
        int|string|null $tenantId,
        string $ownerKey,
        int $expiresAt,
        ?array $onlyIfInSource = null,
        ?array &$readOnlyValues = null,
    ): void {
        if (! $this->container->bound(PrivacyDefaultsResolver::class) || ! $this->container->bound(MaskTokenService::class)) {
            return;
        }

        $resolver = $this->container->make(PrivacyDefaultsResolver::class);
        $maskTokens = $this->container->make(MaskTokenService::class);

        $this->applyRecursiveMasks(
            nodes: $nodes,
            values: $values,
            resolver: $resolver,
            maskTokens: $maskTokens,
            formDefaults: $formDefaults,
            formId: $formId,
            subjectType: $subjectType,
            subjectId: $subjectId,
            submissionId: $submissionId,
            tenantId: $tenantId,
            ownerKey: $ownerKey,
            expiresAt: $expiresAt,
            prefix: null,
            inheritedPiiCategories: [],
            onlyIfInSource: $onlyIfInSource,
            readOnlyValues: $readOnlyValues,
        );
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $formDefaults
     * @param  list<PiiCategoryContract>  $inheritedPiiCategories
     * @param  array<string, mixed>|null  $onlyIfInSource
     * @param  array<string, mixed>|null  $readOnlyValues
     */
    private function applyRecursiveMasks(
        array $nodes,
        array &$values,
        PrivacyDefaultsResolver $resolver,
        MaskTokenService $maskTokens,
        array $formDefaults,
        string $formId,
        ?string $subjectType,
        int|string|null $subjectId,
        ?string $submissionId,
        int|string|null $tenantId,
        string $ownerKey,
        int $expiresAt,
        ?string $prefix,
        array $inheritedPiiCategories,
        ?array $onlyIfInSource,
        ?array &$readOnlyValues,
    ): void {
        foreach ($nodes as $node) {
            $nextPiiCategories = $inheritedPiiCategories;
            if ($node instanceof AbstractContainer) {
                if ($node->isNotPii()) {
                    $nextPiiCategories = [];
                } elseif ($node->getPiiCategories() !== []) {
                    $nextPiiCategories = $node->getPiiCategories();
                }
            }

            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $rows = PathResolver::get($values, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                $blocksByType = [];
                foreach ($node->getBlocks() as $block) {
                    $blocksByType[$block->getType()] = $block;
                }

                foreach ($rows as $rowIndex => $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $rowType = $row[$typeKey] ?? null;
                    if (! is_string($rowType) || ! isset($blocksByType[$rowType])) {
                        continue;
                    }

                    $this->applyRecursiveMasks(
                        nodes: $blocksByType[$rowType]->getSchema(),
                        values: $values,
                        resolver: $resolver,
                        maskTokens: $maskTokens,
                        formDefaults: $formDefaults,
                        formId: $formId,
                        subjectType: $subjectType,
                        subjectId: $subjectId,
                        submissionId: $submissionId,
                        tenantId: $tenantId,
                        ownerKey: $ownerKey,
                        expiresAt: $expiresAt,
                        prefix: "{$containerPath}.{$rowIndex}.{$dataKey}",
                        inheritedPiiCategories: $nextPiiCategories,
                        onlyIfInSource: $onlyIfInSource,
                        readOnlyValues: $readOnlyValues,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $rows = PathResolver::get($values, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $children = [...$node->getChildren(), ...$node->getPivotSchema()];
                foreach ($rows as $rowIndex => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    $this->applyRecursiveMasks(
                        nodes: $children,
                        values: $values,
                        resolver: $resolver,
                        maskTokens: $maskTokens,
                        formDefaults: $formDefaults,
                        formId: $formId,
                        subjectType: $subjectType,
                        subjectId: $subjectId,
                        submissionId: $submissionId,
                        tenantId: $tenantId,
                        ownerKey: $ownerKey,
                        expiresAt: $expiresAt,
                        prefix: "{$containerPath}.{$rowIndex}",
                        inheritedPiiCategories: $nextPiiCategories,
                        onlyIfInSource: $onlyIfInSource,
                        readOnlyValues: $readOnlyValues,
                    );
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->applyRecursiveMasks(
                    nodes: $node->getChildren(),
                    values: $values,
                    resolver: $resolver,
                    maskTokens: $maskTokens,
                    formDefaults: $formDefaults,
                    formId: $formId,
                    subjectType: $subjectType,
                    subjectId: $subjectId,
                    submissionId: $submissionId,
                    tenantId: $tenantId,
                    ownerKey: $ownerKey,
                    expiresAt: $expiresAt,
                    prefix: $nextPrefix,
                    inheritedPiiCategories: $nextPiiCategories,
                    onlyIfInSource: $onlyIfInSource,
                    readOnlyValues: $readOnlyValues,
                );

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $fieldPath = $this->joinPath($prefix, $node->getName());
            if (! PathResolver::exists($values, $fieldPath)) {
                continue;
            }

            if ($onlyIfInSource !== null && ! PathResolver::exists($onlyIfInSource, $fieldPath)) {
                continue;
            }

            $rawValue = PathResolver::get($values, $fieldPath);
            if ($rawValue === null || $rawValue === '' || MaskedValue::isMaskedPayload($rawValue)) {
                continue;
            }

            $effectivePrivacy = $resolver->resolve(
                field: $node,
                formDefaults: $formDefaults,
                inheritedCategories: $inheritedPiiCategories,
            );
            $maskStrategy = $effectivePrivacy['masked'];
            if ($maskStrategy instanceof MaskStrategy) {
                $display = self::applyMaskForField($maskStrategy, $node, $rawValue);
                $maskToken = $maskTokens->issue(
                    tenantId: $tenantId,
                    formKey: $formId,
                    fieldPath: $fieldPath,
                    subjectType: $subjectType,
                    subjectId: $subjectId,
                    submissionId: $submissionId,
                    viewerKey: $ownerKey,
                    value: $rawValue,
                    expiresAt: $expiresAt,
                );
                $maskedPayload = (new MaskedValue($maskToken, $display))->toArray();
                PathResolver::set($values, $fieldPath, $maskedPayload);
                if ($readOnlyValues !== null && array_key_exists($fieldPath, $readOnlyValues)) {
                    $readOnlyValues[$fieldPath] = $maskedPayload;
                }
            } elseif ($node instanceof MatrixField && $node->getExpandableDetailSchema() !== [] && is_array($rawValue)) {
                $detailInherited = $node->isNotPii()
                    ? []
                    : ($node->getPiiCategories() !== [] ? $node->getPiiCategories() : $inheritedPiiCategories);

                foreach ($rawValue as $rowIndex => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    $this->applyRecursiveMasks(
                        nodes: $node->getExpandableDetailSchema(),
                        values: $values,
                        resolver: $resolver,
                        maskTokens: $maskTokens,
                        formDefaults: $formDefaults,
                        formId: $formId,
                        subjectType: $subjectType,
                        subjectId: $subjectId,
                        submissionId: $submissionId,
                        tenantId: $tenantId,
                        ownerKey: $ownerKey,
                        expiresAt: $expiresAt,
                        prefix: "{$fieldPath}.{$rowIndex}",
                        inheritedPiiCategories: $detailInherited,
                        onlyIfInSource: $onlyIfInSource,
                        readOnlyValues: $readOnlyValues,
                    );
                }
            }
        }
    }

    private static function applyMaskForField(MaskStrategy $strategy, FieldContract $field, mixed $value): string
    {
        if ($field instanceof FileUpload) {
            $meta = self::extractFileMaskMeta($value);

            return $strategy->apply(
                $value,
                isFile: true,
                mimeType: $meta['mimeType'],
                sizeBytes: $meta['sizeBytes'],
            );
        }

        return $strategy->apply($value);
    }

    /**
     * @return array{mimeType: string|null, sizeBytes: int|null}
     */
    private static function extractFileMaskMeta(mixed $value): array
    {
        if (! is_array($value)) {
            return ['mimeType' => null, 'sizeBytes' => null];
        }

        $target = array_is_list($value) && count($value) === 1 && is_array($value[0])
            ? $value[0]
            : $value;

        $mime = null;
        foreach (['mime', 'mime_type', 'mimeType', 'content_type'] as $key) {
            if (isset($target[$key]) && is_string($target[$key]) && trim($target[$key]) !== '') {
                $mime = trim($target[$key]);
                break;
            }
        }

        $size = null;
        foreach (['size', 'size_bytes', 'sizeBytes'] as $key) {
            if (isset($target[$key]) && is_int($target[$key]) && $target[$key] >= 0) {
                $size = $target[$key];
                break;
            }
        }

        return ['mimeType' => $mime, 'sizeBytes' => $size];
    }

    /**
     * Hydrate model values from an already resolved schema node list.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function hydrateRecordStateFromNodes(array $nodes, Model $record, array $context = []): array
    {
        $state = [];
        $this->collectModelValues($nodes, $record, $context, null, $state);

        return $state;
    }

    /**
     * Extract default values from an already resolved schema node list.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function extractDefaultsFromNodes(array $nodes, array $context = []): array
    {
        $defaults = [];
        $this->collectDefaults($nodes, $context, null, $defaults);

        return $defaults;
    }

    /**
     * Strip unauthorized (`canSee(false)`) and feature-pruned fields and nested repeater/block child values in place.
     *
     * @param  array<string, mixed>  $values
     */
    public function stripUnauthorizedValues(AbstractForm $form, array &$values, ?Request $request = null): void
    {
        $authContext = [
            'user' => $request?->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        $effective = $this->resolveEffectiveSchema($form, $request, $authContext);
        $this->stripUnauthorizedValuesWithEffective($effective, $authContext, $values);
    }

    /**
     * Strip unauthorized and feature-pruned fields using a pre-resolved effective schema.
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
     * @param  array<string, mixed>  $values
     */
    public function stripUnauthorizedValuesWithEffective(array $effective, array $authContext, array &$values): void
    {
        $this->stripPrunedValuesWithNodes($effective['rawNodes'], $values, $effective['featureGate'], $effective['featureScope']);
        $this->stripUnauthorizedValuesFromNodes($effective['nodes'], $authContext, $values);
    }

    /**
     * Collect unauthorized (`canSee(false)`) and feature-pruned exact and wildcard dot paths for pruning flat diff maps.
     *
     * @return list<string>
     */
    public function getUnauthorizedPaths(AbstractForm $form, ?Request $request = null): array
    {
        $authContext = [
            'user' => $request?->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        $effective = $this->resolveEffectiveSchema($form, $request, $authContext);

        return $this->getUnauthorizedPathsWithEffective($effective, $authContext);
    }

    /**
     * Collect unauthorized (`canSee(false)`) and feature-pruned exact and wildcard dot paths
     * from a pre-resolved effective schema.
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
     * @return list<string>
     */
    public function getUnauthorizedPathsWithEffective(array $effective, array $authContext): array
    {
        $paths = $effective['prunedPaths'];
        $this->collectUnauthorizedPathPatterns($effective['nodes'], $authContext, null, $paths);

        return array_values(array_unique($paths));
    }

    /**
     * Filter grouped review comments against unauthorized or feature-pruned exact/wildcard dot paths.
     *
     * @template TComment
     *
     * @param  array<string, list<TComment>>  $groupedComments
     * @param  list<string>  $blockedPaths
     * @return array<string, list<TComment>>
     */
    public static function filterReviewCommentsByPaths(array $groupedComments, array $blockedPaths): array
    {
        if ($groupedComments === [] || $blockedPaths === []) {
            return $groupedComments;
        }

        $patterns = [];
        foreach ($blockedPaths as $blockedPath) {
            $trimmed = trim($blockedPath);
            if ($trimmed !== '') {
                $patterns[] = explode('.', $trimmed);
            }
        }

        if ($patterns === []) {
            return $groupedComments;
        }

        $filtered = [];
        foreach ($groupedComments as $fieldPath => $comments) {
            $trimmedField = trim((string) $fieldPath);
            if ($trimmedField === '') {
                continue;
            }

            $fieldSegments = explode('.', $trimmedField);
            $blocked = false;

            foreach ($patterns as $patternSegments) {
                $patternCount = count($patternSegments);
                if (count($fieldSegments) < $patternCount) {
                    continue;
                }

                $matched = true;
                for ($i = 0; $i < $patternCount; $i++) {
                    if ($patternSegments[$i] !== '*' && $patternSegments[$i] !== $fieldSegments[$i]) {
                        $matched = false;
                        break;
                    }
                }

                if ($matched) {
                    $blocked = true;
                    break;
                }
            }

            if (! $blocked) {
                $filtered[$trimmedField] = $comments;
            }
        }

        return $filtered;
    }

    /**
     * Collect paths of visible nodes that are (or contain) a BlockBuilder,
     * so callers can filter `old`/`new` change arrays per block type without
     * losing or cross-contaminating fields across sibling block types.
     *
     * @return list<string>
     */
    public function getBlockBuilderPaths(AbstractForm $form, ?Request $request = null): array
    {
        $authContext = [
            'user' => $request?->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        $effective = $this->resolveEffectiveSchema($form, $request, $authContext);
        $paths = [];
        $this->collectBlockBuilderPaths($effective['nodes'], $authContext, null, $paths);

        return array_values(array_unique($paths));
    }

    /**
     * Strip unauthorized fields and disallowed BlockBuilder entries from a single
     * change value (`old` or `new`) at `$path`.
     */
    public function stripUnauthorizedValueAtPath(
        AbstractForm $form,
        string $path,
        mixed $value,
        ?Request $request = null,
    ): mixed {
        if (! is_array($value)) {
            return $value;
        }

        $wrapper = [];
        PathResolver::set($wrapper, $path, $value);
        $this->stripUnauthorizedValues($form, $wrapper, $request);

        return PathResolver::get($wrapper, $path, []);
    }

    /**
     * Hydrate initial create-mode values by cloning a source Eloquent model without binding it to the form.
     *
     * @param  array<string, mixed>  $context
     * @param  list<string>  $except
     * @return array<string, mixed>
     */
    public function hydrateCloneState(
        AbstractForm $form,
        Model $source,
        array $context = [],
        array $except = [],
        bool $includeSensitive = false,
    ): array {
        $effective = $this->resolveEffectiveSchema($form, null, $context);

        return $this->hydrateCloneStateFromNodes(
            nodes: $effective['nodes'],
            source: $source,
            config: $effective['config'],
            context: $context,
            except: $except,
            includeSensitive: $includeSensitive,
        );
    }

    /**
     * Extract default values from visible/authorized schema fields.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function extractDefaults(AbstractForm $form, array $context = []): array
    {
        $effective = $this->resolveEffectiveSchema($form, null, $context);

        return $this->extractDefaultsFromNodes($effective['nodes'], $context);
    }

    /**
     * Hydrate initial field state from a bound Eloquent model.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function hydrateRecordState(AbstractForm $form, Model $record, array $context = []): array
    {
        $effective = $this->resolveEffectiveSchema($form, null, $context);

        return $this->hydrateRecordStateFromNodes($effective['nodes'], $record, $context);
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $context
     * @param  list<string>  $except
     * @return array<string, mixed>
     */
    private function hydrateCloneStateFromNodes(
        array $nodes,
        Model $source,
        FormConfig $config,
        array $context = [],
        array $except = [],
        bool $includeSensitive = false,
    ): array {
        $state = $this->hydrateRecordStateFromNodes($nodes, $source, $context);

        if ($except !== []) {
            /** @var array<string, mixed> $state */
            $state = PathResolver::forgetAtPaths($state, $except);
        }

        // Always strip passwords and unmasked masked-field plaintext when cloning into create mode.
        $pathsToStrip = $includeSensitive
            ? $this->collectEffectiveMaskedAndPasswordPaths($nodes, $config)
            : $this->collectEffectiveSensitivePaths($nodes, $config, includePasswords: true);
        if ($pathsToStrip !== []) {
            /** @var array<string, mixed> $state */
            $state = PathResolver::forgetAtPaths($state, $pathsToStrip);
        }

        $this->stripRepeaterPrimaryKeys($nodes, $source, $state, null);

        return $state;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return list<string>
     */
    private function collectEffectiveMaskedAndPasswordPaths(array $nodes, FormConfig $config): array
    {
        if (! $this->container->bound(PrivacyDefaultsResolver::class)) {
            return $this->collectSecurityPathsFromNodes(
                $nodes,
                static fn (FieldContract $field): bool => $field instanceof PasswordInput
                    || self::isPrivacyMaskedField($field),
            );
        }

        $resolver = $this->container->make(PrivacyDefaultsResolver::class);
        $paths = [];
        foreach (PrivacySchemaWalker::walk($nodes, $resolver, $config->getPrivacyDefaults()) as $entry) {
            if ($entry['field'] instanceof PasswordInput || $entry['resolved']['masked'] !== null) {
                $paths[] = $entry['path'];
            }
        }

        return array_values(array_unique($paths));
    }

    private static function isPrivacyMaskedField(FieldContract $field): bool
    {
        return $field instanceof AbstractField
            && $field->hasExplicitPrivacyAttribute('masked')
            && ! $field->isMaskingExplicitlyDisabled();
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, mixed>  $initialValues
     * @param  array<string, mixed>  $modelData
     * @param  list<string>  $repeaterFramePrefixes
     * @param  array<string, bool>  $fieldEditability
     * @param  array<string, mixed>  $readOnlyValues
     * @param  array<string, string>  $deprecatedFields
     * @param  list<string>  $unauthorizedPaths
     * @param  array<string, array{expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}>|null  $compiledFormulaAsts
     * @param  list<PiiCategoryContract>  $inheritedPiiCategories
     * @param  list<string>  $lockedPrefillPaths
     * @return list<array<string, mixed>>
     */
    private function serializeNodes(
        array $nodes,
        array $authContext,
        FormConfig $config,
        string $formId,
        string $routePrefix,
        string $ownerKey,
        int|string|null $subjectId,
        int|string|null $tenantId,
        array &$initialValues,
        array $modelData,
        ?string $displayPrefix,
        ?string $trackingPrefix,
        ?string $uploadTrackingPrefix,
        ?string $unauthorizedPrefix,
        bool $recordUnauthorized,
        ?string $repeaterPath,
        ?string $repeaterDataKey,
        ?string $repeaterTypeKey,
        ?string $repeaterBlockType,
        array $repeaterFramePrefixes,
        bool $inBlockBuilder,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        array $fieldEditability,
        array &$readOnlyValues,
        array &$deprecatedFields,
        array &$unauthorizedPaths,
        int $issuedAt,
        int $ttlMinutes,
        ?array $compiledFormulaAsts = null,
        array $inheritedPiiCategories = [],
        string $tokenIdempotencyKey = '',
        array $lockedPrefillPaths = [],
    ): array {
        $serialized = [];

        foreach ($nodes as $node) {
            if (self::implicitOtherNodes()->offsetExists($node)) {
                continue;
            }

            $canSee = ! $ancestorCannotSee && $this->nodeCanBeSeen($node, $authContext);

            if (! $canSee) {
                if ($recordUnauthorized) {
                    $this->recordUnauthorizedPaths($node, $unauthorizedPrefix, $unauthorizedPaths);
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $containerCanEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($node, $authContext);
                $nextPiiCategories = $inheritedPiiCategories;
                if ($node instanceof AbstractContainer) {
                    if ($node->isNotPii()) {
                        $nextPiiCategories = [];
                    } elseif ($node->getPiiCategories() !== []) {
                        $nextPiiCategories = $node->getPiiCategories();
                    }
                }

                if ($node instanceof BlockBuilder) {
                    $containerDisplayPath = $this->joinPath($displayPrefix, $node->getName());
                    $containerTrackingPath = $this->joinPath($trackingPrefix, $node->getName());
                    $containerUploadTrackingPath = $this->joinPath($uploadTrackingPrefix, $node->getName());
                    $typeKey = $node->getTypeKey();
                    $dataKey = $node->getDataKey();

                    $allowedBlocks = [];
                    foreach ($node->getBlocks() as $block) {
                        if ($block->canBeSeen($authContext)) {
                            $allowedBlocks[$block->getType()] = $block;
                        }
                    }

                    $existingItems = PathResolver::get($initialValues, $containerTrackingPath);
                    if (is_array($existingItems)) {
                        $filteredItems = [];
                        foreach ($existingItems as $item) {
                            if (! is_array($item)) {
                                continue;
                            }

                            $itemType = $item[$typeKey] ?? null;
                            if (! is_string($itemType) || ! isset($allowedBlocks[$itemType])) {
                                continue;
                            }

                            $filteredItems[] = $item;
                        }

                        PathResolver::set($initialValues, $containerTrackingPath, $filteredItems);
                    }

                    $serializedBlocks = [];
                    foreach ($allowedBlocks as $blockType => $block) {
                        $blockTrackingPrefix = "{$containerTrackingPath}.{$blockType}.{$dataKey}";
                        $blockUploadPrefix = "{$containerUploadTrackingPath}.{$blockType}.{$dataKey}";
                        $blockChildren = $this->serializeNodes(
                            nodes: $block->getSchema(),
                            authContext: $authContext,
                            config: $config,
                            formId: $formId,
                            routePrefix: $routePrefix,
                            ownerKey: $ownerKey,
                            subjectId: $subjectId,
                            tenantId: $tenantId,
                            initialValues: $initialValues,
                            modelData: $modelData,
                            displayPrefix: null,
                            trackingPrefix: $blockTrackingPrefix,
                            uploadTrackingPrefix: $blockUploadPrefix,
                            unauthorizedPrefix: null,
                            recordUnauthorized: false,
                            repeaterPath: $containerTrackingPath,
                            repeaterDataKey: $dataKey,
                            repeaterTypeKey: $typeKey,
                            repeaterBlockType: $blockType,
                            repeaterFramePrefixes: [...$repeaterFramePrefixes, $containerTrackingPath],
                            inBlockBuilder: true,
                            ancestorCannotSee: false,
                            ancestorCannotEdit: ! $containerCanEdit,
                            fieldEditability: $fieldEditability,
                            readOnlyValues: $readOnlyValues,
                            deprecatedFields: $deprecatedFields,
                            unauthorizedPaths: $unauthorizedPaths,
                            issuedAt: $issuedAt,
                            ttlMinutes: $ttlMinutes,
                            compiledFormulaAsts: $compiledFormulaAsts,
                            inheritedPiiCategories: $nextPiiCategories,
                            tokenIdempotencyKey: $tokenIdempotencyKey,
                            lockedPrefillPaths: $lockedPrefillPaths,
                        );

                        $serializedBlocks[] = [
                            'type' => $block->getType(),
                            'label' => $block->getLabel(),
                            'description' => $block->getDescription(),
                            'icon' => $block->getIcon(),
                            'maxInstances' => $block->getMaxInstances(),
                            'conditions' => [
                                'visible' => $block->getVisibleCondition()?->toArray(),
                            ],
                            'children' => $blockChildren,
                        ];
                    }

                    $containerContext = [
                        ...$authContext,
                        'path' => $containerDisplayPath,
                        'formId' => $formId,
                        'routePrefix' => $routePrefix,
                    ];

                    $serializedContainer = $node->toArray($containerContext, []);
                    $serializedContainer['path'] = $containerDisplayPath;
                    if (! isset($serializedContainer['props']) || ! is_array($serializedContainer['props'])) {
                        $serializedContainer['props'] = [];
                    }
                    $serializedContainer['props']['blocks'] = $serializedBlocks;
                    if (! $containerCanEdit) {
                        $serializedContainer['readonly'] = true;
                    }

                    $serialized[] = $this->normalizeEmptyProps($serializedContainer);

                    continue;
                }

                $isRepeater = $node instanceof Repeater;

                if ($isRepeater) {
                    $containerDisplayPath = $this->joinPath($displayPrefix, $node->getName());
                    $containerTrackingPath = $this->joinPath($trackingPrefix, $node->getName());
                    $containerUploadTrackingPath = $this->joinPath($uploadTrackingPrefix, $node->getName());
                    $containerUnauthorizedPrefix = $this->joinPath($unauthorizedPrefix, $node->getName()).'.*';

                    $children = $this->serializeNodes(
                        nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                        authContext: $authContext,
                        config: $config,
                        formId: $formId,
                        routePrefix: $routePrefix,
                        ownerKey: $ownerKey,
                        subjectId: $subjectId,
                        tenantId: $tenantId,
                        initialValues: $initialValues,
                        modelData: $modelData,
                        displayPrefix: null,
                        trackingPrefix: $containerTrackingPath,
                        uploadTrackingPrefix: $containerUploadTrackingPath,
                        unauthorizedPrefix: $containerUnauthorizedPrefix,
                        recordUnauthorized: $recordUnauthorized,
                        repeaterPath: $containerTrackingPath,
                        repeaterDataKey: null,
                        repeaterTypeKey: null,
                        repeaterBlockType: null,
                        repeaterFramePrefixes: [...$repeaterFramePrefixes, $containerTrackingPath],
                        inBlockBuilder: $inBlockBuilder,
                        ancestorCannotSee: false,
                        ancestorCannotEdit: ! $containerCanEdit,
                        fieldEditability: $fieldEditability,
                        readOnlyValues: $readOnlyValues,
                        deprecatedFields: $deprecatedFields,
                        unauthorizedPaths: $unauthorizedPaths,
                        issuedAt: $issuedAt,
                        ttlMinutes: $ttlMinutes,
                        compiledFormulaAsts: $compiledFormulaAsts,
                        inheritedPiiCategories: $nextPiiCategories,
                        tokenIdempotencyKey: $tokenIdempotencyKey,
                        lockedPrefillPaths: $lockedPrefillPaths,
                    );

                    $containerContext = [
                        ...$authContext,
                        'path' => $containerDisplayPath,
                        'formId' => $formId,
                        'routePrefix' => $routePrefix,
                    ];

                    $serializedContainer = $node->toArray($containerContext, $children);

                    $serializedContainer['path'] = $containerDisplayPath;
                    if (! $containerCanEdit) {
                        $serializedContainer['readonly'] = true;
                    }
                    $countFrom = $node->getCountFrom();
                    if ($countFrom !== null) {
                        $serializedContainer['countFrom'] = $countFrom;
                    }

                    $serialized[] = $this->normalizeEmptyProps($serializedContainer);

                    continue;
                }

                $groupPrefix = $node->getPrefix();
                $nextDisplayPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($displayPrefix, $groupPrefix)
                    : $displayPrefix;
                $nextTrackingPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($trackingPrefix, $groupPrefix)
                    : $trackingPrefix;
                $nextUploadTrackingPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($uploadTrackingPrefix, $groupPrefix)
                    : $uploadTrackingPrefix;
                $nextUnauthorizedPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($unauthorizedPrefix, $groupPrefix)
                    : $unauthorizedPrefix;

                $children = $this->serializeNodes(
                    nodes: $node->getChildren(),
                    authContext: $authContext,
                    config: $config,
                    formId: $formId,
                    routePrefix: $routePrefix,
                    ownerKey: $ownerKey,
                    subjectId: $subjectId,
                    tenantId: $tenantId,
                    initialValues: $initialValues,
                    modelData: $modelData,
                    displayPrefix: $nextDisplayPrefix,
                    trackingPrefix: $nextTrackingPrefix,
                    uploadTrackingPrefix: $nextUploadTrackingPrefix,
                    unauthorizedPrefix: $nextUnauthorizedPrefix,
                    recordUnauthorized: $recordUnauthorized,
                    repeaterPath: $repeaterPath,
                    repeaterDataKey: $repeaterDataKey,
                    repeaterTypeKey: $repeaterTypeKey,
                    repeaterBlockType: $repeaterBlockType,
                    repeaterFramePrefixes: $repeaterFramePrefixes,
                    inBlockBuilder: $inBlockBuilder,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: ! $containerCanEdit,
                    fieldEditability: $fieldEditability,
                    readOnlyValues: $readOnlyValues,
                    deprecatedFields: $deprecatedFields,
                    unauthorizedPaths: $unauthorizedPaths,
                    issuedAt: $issuedAt,
                    ttlMinutes: $ttlMinutes,
                    compiledFormulaAsts: $compiledFormulaAsts,
                    inheritedPiiCategories: $nextPiiCategories,
                    tokenIdempotencyKey: $tokenIdempotencyKey,
                    lockedPrefillPaths: $lockedPrefillPaths,
                );

                $containerContext = [
                    ...$authContext,
                    'formId' => $formId,
                    'routePrefix' => $routePrefix,
                ];

                $serializedContainer = $node instanceof AbstractContainer
                    ? $node->toArray($containerContext, $children)
                    : $node->toArray($containerContext);

                if ($groupPrefix !== null && $groupPrefix !== '') {
                    $serializedContainer['path'] = $nextDisplayPrefix;
                }

                if (! $containerCanEdit) {
                    $serializedContainer['readonly'] = true;
                }

                $serialized[] = $this->normalizeEmptyProps($serializedContainer);

                continue;
            }

            if ($node instanceof AbstractDisplayElement) {
                $displayPath = $this->joinPath($displayPrefix, $node->getName());
                $serializedDisplay = $node->toArray([
                    ...$authContext,
                    'path' => $displayPath,
                ]);

                $serialized[] = $this->normalizeEmptyProps($serializedDisplay);

                continue;
            }

            if ($node instanceof FieldContract) {
                $fieldCanEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($node, $authContext);
                $displayPath = $this->joinPath($displayPrefix, $node->getName());
                $trackingPath = $this->joinPath($trackingPrefix, $node->getName());
                if ($lockedPrefillPaths !== [] && in_array($trackingPath, $lockedPrefillPaths, true)) {
                    $fieldCanEdit = false;
                }

                $localeHeader = ($authContext['request'] ?? null) instanceof Request
                    ? $authContext['request']->header('X-Form-Locale')
                    : null;
                $resolvedLocale = is_string($localeHeader) && preg_match('/\A[A-Za-z]{2,8}(?:[_-][A-Za-z0-9]{1,8}){0,3}\z/', trim($localeHeader)) === 1
                    ? trim($localeHeader)
                    : (app()->bound('translator') ? app()->getLocale() : 'en');

                $fieldContext = [
                    ...$authContext,
                    'path' => $displayPath,
                    'formId' => $formId,
                    'routePrefix' => $routePrefix,
                    'locale' => $resolvedLocale,
                    'inRowScope' => $repeaterFramePrefixes !== [],
                ];

                if ($node instanceof MorphToSelect && $fieldCanEdit) {
                    $fieldContext['remoteEndpoint'] = $this->routeUrl($routePrefix, "{$formId}/fields/{$trackingPath}/options");
                }

                if ($node instanceof AbstractOptionField && $node->getOptionProvider() !== null) {
                    $provider = $node->getOptionProvider();
                    $fieldContext['remoteEndpoint'] = $this->routeUrl($routePrefix, "{$formId}/fields/{$trackingPath}/options");

                    $selectedValues = $repeaterPath !== null
                        ? $this->collectRepeaterFieldValues(
                            initialValues: $initialValues,
                            repeaterPath: $repeaterPath,
                            fieldName: $displayPath,
                            repeaterDataKey: $repeaterDataKey,
                            repeaterTypeKey: $repeaterTypeKey,
                            repeaterBlockType: $repeaterBlockType,
                        )
                        : $this->normalizeOptionValues(PathResolver::get($initialValues, $trackingPath));

                    if ($selectedValues !== []) {
                        $providerInstance = $provider instanceof OptionProviderContract
                            ? $provider
                            : $this->resolveOptionProvider($provider);

                        $user = $authContext['user'] ?? null;
                        $optionContext = new OptionContext(
                            formId: $formId,
                            fieldPath: $trackingPath,
                            ownerKey: $ownerKey,
                            subjectId: $subjectId,
                            dependencies: $initialValues,
                            tenantId: $tenantId,
                            user: $user instanceof Authenticatable ? $user : null,
                            meta: [],
                        );

                        $fieldContext['hydratedSelected'] = $providerInstance->resolveSelected($selectedValues, $optionContext);
                    }
                }

                if ($node instanceof RichText && $node->getMentionsProvider() !== null) {
                    $mentionsProviderClass = CapabilityAllowlistCollector::resolveMentionsProviderClass($node, throwOnInvalid: true);
                    if ($mentionsProviderClass !== null && $fieldCanEdit) {
                        $mentionsKey = "{$trackingPath}.__mentions";
                        $fieldContext['mentionsEndpoint'] = $this->routeUrl(
                            $routePrefix,
                            "{$formId}/fields/".rawurlencode($mentionsKey).'/options',
                        );
                    }
                }

                $uploadTrackingPath = null;
                if ($node instanceof FileUpload) {
                    $uploadTrackingPath = $this->joinPath($uploadTrackingPrefix, $node->getName());
                    $fieldContext['uploadEndpoint'] = $this->routeUrl($routePrefix, "{$formId}/uploads/temp");
                }

                $serializedField = $node->toArray($fieldContext);
                $serializedField['path'] = $displayPath;

                // Belt-and-suspenders security lock: never serialize quiz answer keys, penalties, feedback, explanations, or graders.
                $this->stripQuizSecrets($serializedField);

                if ($node instanceof AbstractOptionField && $node->hasCapacity() && $this->container->bound(CapacityService::class)) {
                    try {
                        $capService = $this->container->make(CapacityService::class);
                        $threshold = $capService->showRemainingBelow($node);
                        $snapshots = $capService->snapshotField(
                            field: $node,
                            formKey: $formId,
                            fieldPath: $trackingPath,
                            tenantId: $tenantId !== null ? (string) $tenantId : null,
                            state: $initialValues,
                            context: $authContext,
                        );
                        $publicSnapshots = [];
                        foreach ($snapshots as $optKey => $snap) {
                            $publicSnapshots[(string) $optKey] = [
                                'state' => $snap->state->value,
                                'remaining' => ($snap->remaining !== null && $snap->remaining <= $threshold)
                                    ? $snap->remaining
                                    : null,
                            ];
                        }
                        $poolKey = $capService->poolKeyForField(
                            field: $node,
                            formKey: $formId,
                            fieldPath: $trackingPath,
                            tenantId: $tenantId !== null ? (string) $tenantId : null,
                        );
                        $broadcastEnabled = $this->readConfigBool('form-builder.capacity.broadcast', false);
                        $broadcastChannel = $broadcastEnabled
                            ? CapacityChanged::channelName($poolKey->key, $poolKey->tenantId)
                            : null;
                        $holdMinutes = $node->getHoldMinutes();
                        $serializedField['capacity'] = [
                            'endpoint' => $this->routeUrl($routePrefix, "{$formId}/capacity"),
                            'holdsEndpoint' => $this->routeUrl($routePrefix, "{$formId}/capacity/holds"),
                            'whenFull' => $node->getWhenFullBehavior()->value,
                            'poll' => $this->readConfigBool('form-builder.capacity.poll', true),
                            'pollSeconds' => $this->readConfigPositiveInt('form-builder.capacity.poll_seconds', 30),
                            'broadcastChannel' => $broadcastChannel,
                            'holdOnSelect' => $holdMinutes !== null ? ['minutes' => $holdMinutes] : null,
                            'snapshots' => $publicSnapshots === [] ? new stdClass : $publicSnapshots,
                            'options' => $publicSnapshots === [] ? new stdClass : $publicSnapshots,
                        ];
                    } catch (Throwable) {
                        // Schema serialization remains resilient if capacity tables are not yet migrated.
                    }
                }

                if ($uploadTrackingPath !== null && $inBlockBuilder) {
                    if (! isset($serializedField['props']) || ! is_array($serializedField['props'])) {
                        $serializedField['props'] = [];
                    }

                    $serializedField['props']['uploadFieldPath'] = $uploadTrackingPath;
                }

                if ($node instanceof FileUpload) {
                    $scanSchema = $this->serializeFileScanSchema($node, $config, $routePrefix, $formId);
                    if ($scanSchema !== null) {
                        if (! isset($serializedField['props']) || ! is_array($serializedField['props'])) {
                            $serializedField['props'] = [];
                        }

                        $serializedField['props']['scanning'] = $scanSchema;
                    }
                }

                if (! $node instanceof Calculated) {
                    $serializedField['formula'] = $this->serializeFieldFormula($node, $trackingPath, $compiledFormulaAsts, $repeaterFramePrefixes !== []);
                    if ($serializedField['formula'] !== null) {
                        $serializedField['readonly'] = true;
                    }
                }

                if ($node instanceof AbstractField && ! $node instanceof Calculated) {
                    $nativeCompiler = $this->container->bound(NativeConstraintCompiler::class)
                        ? $this->container->make(NativeConstraintCompiler::class)
                        : new NativeConstraintCompiler;
                    $nativeAttrs = $nativeCompiler->compile(
                        field: $node,
                        state: $initialValues,
                        mode: $node->getNativeConstraintModeOverride() ?? $config->getNativeConstraintsMode(),
                        autocompleteHeuristics: $config->usesAutocompleteHeuristics(),
                        timezone: $config->getTimezone(),
                        explicit: $node->getNativeConstraints(),
                        except: $node->getNativeConstraintsExcept(),
                        hasDynamicRequired: $node->getRequiredCondition() !== null,
                        isMultipleFile: $node instanceof FileUpload && $node->isMultiple(),
                    );
                    if ($nativeAttrs !== []) {
                        $serializedField['native'] = $nativeAttrs;
                    }
                }

                $serializedField['defaultFrom'] = $this->serializeFieldDefaultFrom($node, $trackingPath, $compiledFormulaAsts, $repeaterFramePrefixes !== []);

                $serializedField['lookup'] = $this->serializeFieldLookup(
                    node: $node,
                    fieldCanEdit: $fieldCanEdit,
                    trackingPath: $trackingPath,
                    formId: $formId,
                    routePrefix: $routePrefix,
                    repeaterFramePrefixes: $repeaterFramePrefixes,
                    fieldEditability: $fieldEditability,
                );

                $serializedField['createOptionForm'] = $this->serializeCreateOptionForm(
                    node: $node,
                    fieldCanEdit: $fieldCanEdit,
                    trackingPath: $trackingPath,
                    formId: $formId,
                    routePrefix: $routePrefix,
                    ownerKey: $ownerKey,
                    tenantId: $tenantId,
                    issuedAt: $issuedAt,
                    ttlMinutes: $ttlMinutes,
                );

                $aiForm = $authContext['form'] ?? null;
                if ($aiForm instanceof AbstractForm) {
                    $aiMeta = $this->serializeFieldAi(
                        node: $node,
                        form: $aiForm,
                        fieldCanEdit: $fieldCanEdit,
                        trackingPath: $trackingPath,
                        formId: $formId,
                        routePrefix: $routePrefix,
                        tenantId: $tenantId,
                    );
                    if ($aiMeta !== null) {
                        $serializedField['ai'] = $aiMeta;
                    }
                }

                if (! $fieldCanEdit) {
                    $serializedField['readonly'] = true;
                    if ($repeaterPath === null) {
                        if (PathResolver::exists($modelData, $trackingPath)) {
                            $authoritative = PathResolver::get($modelData, $trackingPath);
                            PathResolver::set($initialValues, $trackingPath, $authoritative);
                            $readOnlyValues[$trackingPath] = $authoritative;
                        } elseif (PathResolver::exists($initialValues, $trackingPath)) {
                            $readOnlyValues[$trackingPath] = PathResolver::get($initialValues, $trackingPath);
                        }
                    }
                }

                if (($serializedField['clearWhenHidden'] ?? null) === null) {
                    $serializedField['clearWhenHidden'] = $config->getClearWhenHidden()->value;
                }

                if ($node instanceof AbstractField && $node->getDeprecated() !== null) {
                    $deprecatedFields[$trackingPath] = $node->getDeprecated();
                }

                if ($node instanceof AbstractField) {
                    $softValidationMode = $node->getSoftValidationMode();
                    if ($softValidationMode !== null) {
                        $serializedField['softValidationMode'] = $softValidationMode->value;
                    }

                    $fieldVerified = false;
                    $verificationConfig = method_exists($node, 'getVerificationConfig')
                        ? $node->getVerificationConfig()
                        : null;
                    if ($verificationConfig instanceof FieldVerificationConfig) {
                        $codeLength = $verificationConfig->codeLength
                            ?? $this->readConfigPositiveInt('form-builder.verification.code_length', 6);
                        $preverified = null;
                        $rawRequest = $authContext['request'] ?? null;
                        $currentValue = $repeaterPath === null ? PathResolver::get($initialValues, $trackingPath) : null;
                        if (
                            $rawRequest instanceof Request
                            && $rawRequest->hasSession()
                            && is_string($currentValue)
                            && trim($currentValue) !== ''
                            && $tokenIdempotencyKey !== ''
                            && $this->container->bound(VerificationService::class)
                        ) {
                            $preverified = $this->container->make(VerificationService::class)->findPreverified(
                                formKey: $formId,
                                tenantId: $tenantId,
                                templatePath: $trackingPath,
                                field: $node,
                                channel: $verificationConfig->channel,
                                value: $currentValue,
                                sessionId: $rawRequest->session()->getId(),
                                idempotencyKey: $tokenIdempotencyKey,
                            );
                            $fieldVerified = $preverified !== null;
                        }

                        $serializedField['verification'] = $verificationConfig->toSchemaArray(
                            resolvedCodeLength: $codeLength,
                            sendEndpoint: $this->routeUrl($routePrefix, "{$formId}/fields/{$trackingPath}/verification/send"),
                            confirmEndpoint: $this->routeUrl($routePrefix, "{$formId}/fields/{$trackingPath}/verification/confirm"),
                            preverified: $preverified,
                        );
                    }

                    $moderationConfig = method_exists($node, 'getModerationConfig')
                        ? $node->getModerationConfig()
                        : null;
                    if ($moderationConfig instanceof FieldModerationConfig && ! $moderationConfig->disabled && $moderationConfig->live) {
                        $serializedField['moderation'] = ['live' => true];
                    }

                    $duplicateCheck = method_exists($node, 'getDuplicateCheck')
                        ? $node->getDuplicateCheck()
                        : null;
                    if ($duplicateCheck instanceof DuplicateCheck && $this->container->bound(DuplicateDetectionService::class)) {
                        $user = $authContext['user'] ?? null;
                        $exposeDup = $this->container->make(DuplicateDetectionService::class)->shouldExposeLiveCheck(
                            check: $duplicateCheck,
                            user: $user instanceof Authenticatable ? $user : null,
                            fieldVerified: $fieldVerified,
                        );
                        if ($exposeDup) {
                            $serializedField['duplicateCheck'] = ['live' => true];
                        }
                    }

                    if ($this->container->bound(PrivacyDefaultsResolver::class)) {
                        $effectivePrivacy = $this->container->make(PrivacyDefaultsResolver::class)->resolve(
                            field: $node,
                            formDefaults: $config->getPrivacyDefaults(),
                            inheritedCategories: $inheritedPiiCategories,
                        );

                        if ($effectivePrivacy['excludeFromAutosave']) {
                            $serializedField['excludeFromAutosave'] = true;
                        }

                        if ($effectivePrivacy['sensitive']) {
                            if (! isset($serializedField['props']) || ! is_array($serializedField['props'])) {
                                $serializedField['props'] = [];
                            }
                            $serializedField['props']['sensitive'] = true;
                        }

                        $maskStrategy = $effectivePrivacy['masked'];
                        if ($subjectId !== null && $maskStrategy instanceof MaskStrategy && $this->container->bound(MaskTokenService::class)) {
                            $subjectRecord = $authContext['record'] ?? null;
                            $subjectType = $subjectRecord instanceof Model ? $subjectRecord::class : null;
                            $viewerUser = $authContext['user'] ?? null;
                            $canReveal = $effectivePrivacy['revealable']
                                && $this->container->bound(RevealService::class)
                                && $this->container->make(RevealService::class)->canReveal(
                                    viewer: $viewerUser instanceof Authenticatable ? $viewerUser : null,
                                    subject: $subjectRecord,
                                    fieldPath: $trackingPath,
                                    categories: $effectivePrivacy['categories'],
                                    ability: $effectivePrivacy['revealAbility'],
                                    canSee: true,
                                );
                            $reasonMode = $effectivePrivacy['revealReason']->value;
                            $reasonRequired = $effectivePrivacy['revealReason'] === RevealReason::Required;
                            $reasonMinLength = $this->readConfigPositiveInt('form-builder.privacy.masking.reason_min_length', 10);
                            $maxExtensions = $this->readConfigPositiveInt('form-builder.privacy.masking.max_extensions', 3);

                            if ($repeaterPath === null) {
                                if (PathResolver::exists($modelData, $trackingPath)) {
                                    $rawStored = PathResolver::get($modelData, $trackingPath);
                                    if ($rawStored !== null && $rawStored !== '' && ! MaskedValue::isMaskedPayload($rawStored)) {
                                        $maskToken = $this->container->make(MaskTokenService::class)->issue(
                                            tenantId: $tenantId,
                                            formKey: $formId,
                                            fieldPath: $trackingPath,
                                            subjectType: $subjectType,
                                            subjectId: $subjectId,
                                            submissionId: null,
                                            viewerKey: $ownerKey,
                                            value: $rawStored,
                                            expiresAt: $issuedAt + ($ttlMinutes * 60),
                                        );
                                        $display = self::applyMaskForField($maskStrategy, $node, $rawStored);
                                        $maskedPayload = (new MaskedValue($maskToken, $display))->toArray();
                                        PathResolver::set($initialValues, $trackingPath, $maskedPayload);
                                        if (array_key_exists($trackingPath, $readOnlyValues)) {
                                            $readOnlyValues[$trackingPath] = $maskedPayload;
                                        }

                                        $serializedField['masked'] = [
                                            'display' => $display,
                                            'maskToken' => $maskToken,
                                            'revealable' => $canReveal,
                                            'reasonMode' => $reasonMode,
                                            'reasonRequired' => $reasonRequired,
                                            'remaskAfterSeconds' => $effectivePrivacy['remaskAfter'],
                                            'hasValue' => true,
                                            'reasonMinLength' => $reasonMinLength,
                                            'maxExtensions' => $maxExtensions,
                                            'revealEndpoint' => $canReveal
                                                ? $this->routeUrl($routePrefix, "{$formId}/fields/{$trackingPath}/reveal")
                                                : null,
                                        ];
                                    }
                                }
                            } else {
                                $serializedField['masked'] = [
                                    'display' => null,
                                    'maskToken' => null,
                                    'revealable' => $canReveal,
                                    'reasonMode' => $reasonMode,
                                    'reasonRequired' => $reasonRequired,
                                    'remaskAfterSeconds' => $effectivePrivacy['remaskAfter'],
                                    'hasValue' => false,
                                    'reasonMinLength' => $reasonMinLength,
                                    'maxExtensions' => $maxExtensions,
                                    'revealEndpoint' => null,
                                    'revealEndpointTemplate' => $canReveal
                                        ? $this->routeUrl($routePrefix, "{$formId}/fields/{path}/reveal")
                                        : null,
                                ];
                            }
                        }
                    }
                }

                $serialized[] = $this->normalizeEmptyProps($serializedField);
            }
        }

        return $serialized;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $defaults
     */
    private function collectDefaults(array $nodes, array $context, ?string $prefix, array &$defaults): void
    {
        foreach ($nodes as $node) {
            if (! $this->nodeCanBeSeen($node, $context)) {
                continue;
            }

            if ($node instanceof BlockBuilder) {
                $path = $this->joinPath($prefix, $node->getName());
                if (! PathResolver::exists($defaults, $path)) {
                    PathResolver::set($defaults, $path, []);
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $path = $this->joinPath($prefix, $node->getName());
                if (! PathResolver::exists($defaults, $path)) {
                    PathResolver::set($defaults, $path, []);
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectDefaults($node->getChildren(), $context, $nextPrefix, $defaults);

                continue;
            }

            if ($node instanceof AbstractField && $node->hasDefault()) {
                $path = $this->joinPath($prefix, $node->getName());
                $defaultValue = $node->getDefault();
                if ($defaultValue instanceof \Closure) {
                    $defaultValue = $defaultValue($context);
                }

                PathResolver::set($defaults, $path, $defaultValue);
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  Model|array<int|string, mixed>  $source
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $state
     */
    private function collectModelValues(
        array $nodes,
        Model|array $source,
        array $context,
        ?string $prefix,
        array &$state,
        ?Model $jsonCastModel = null,
        ?string $jsonCastColumn = null,
    ): void {
        foreach ($nodes as $node) {
            if (! $this->nodeCanBeSeen($node, $context)) {
                continue;
            }

            if ($node instanceof BlockBuilder) {
                $path = $this->joinPath($prefix, $node->getName());
                $attribute = $this->readAttribute($source, $node->getName());
                if (! $attribute['exists'] || ! is_array($attribute['value'])) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                $nextCastModel = $source instanceof Model ? $source : $jsonCastModel;
                $nextCastColumn = $source instanceof Model ? $node->getName() : $jsonCastColumn;
                $hydratedItems = [];
                foreach ($attribute['value'] as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $blockType = $item[$typeKey] ?? null;
                    if (! is_string($blockType)) {
                        continue;
                    }

                    $block = $node->getBlock($blockType);
                    if ($block === null || ! $block->canBeSeen($context)) {
                        continue;
                    }

                    $rawData = $item[$dataKey] ?? [];
                    if (! is_array($rawData)) {
                        $rawData = [];
                    }

                    /** @var array<string, mixed> $rawData */
                    $hydratedData = [];
                    $this->collectModelValues($block->getSchema(), $rawData, $context, null, $hydratedData, $nextCastModel, $nextCastColumn);

                    $hydratedItems[] = [
                        $typeKey => $blockType,
                        $dataKey => $hydratedData,
                    ];
                }

                PathResolver::set($state, $path, $hydratedItems);

                continue;
            }

            if ($node instanceof Repeater) {
                $path = $this->joinPath($prefix, $node->getName());
                $rows = $this->readRepeaterRowsFromSource($source, $node);
                if ($rows === null) {
                    continue;
                }

                $keyName = $this->resolveRepeaterKeyName($node, $source);
                $hydratedRows = [];
                $isJsonRepeater = $node->getRelationship() === null;
                $fallbackCastModel = $isJsonRepeater ? ($source instanceof Model ? $source : $jsonCastModel) : null;
                $fallbackCastColumn = $isJsonRepeater ? ($source instanceof Model ? $node->getName() : $jsonCastColumn) : null;

                foreach ($rows as $rowEntry) {
                    $row = $rowEntry['data'];
                    $pivotModel = $rowEntry['pivotModel'];
                    $relatedModel = $rowEntry['relatedModel'];
                    $hydratedRow = [];

                    if ($pivotModel !== null && $relatedModel !== null && is_array($row)) {
                        $this->collectModelValues($node->getChildren(), $relatedModel, $context, null, $hydratedRow);
                        $this->collectModelValues($node->getPivotSchema(), $pivotModel, $context, null, $hydratedRow);
                    } elseif ($pivotModel !== null) {
                        $this->collectModelValues($node->getChildren(), $row, $context, null, $hydratedRow, $fallbackCastModel, $fallbackCastColumn);
                        $this->collectModelValues($node->getPivotSchema(), $pivotModel, $context, null, $hydratedRow);
                    } else {
                        $repeaterNodes = [...$node->getChildren(), ...$node->getPivotSchema()];
                        $this->collectModelValues($repeaterNodes, $row, $context, null, $hydratedRow, $fallbackCastModel, $fallbackCastColumn);
                    }

                    if ($keyName !== null && ! array_key_exists($keyName, $hydratedRow)) {
                        $rawKey = $row instanceof Model
                            ? ['exists' => true, 'value' => $row->getKey()]
                            : $this->readAttribute($row, $keyName);
                        if (
                            $rawKey['exists']
                            && (is_int($rawKey['value']) || is_string($rawKey['value']))
                            && $rawKey['value'] !== ''
                        ) {
                            $hydratedRow[$keyName] = $rawKey['value'];
                        }
                    }

                    $hydratedRows[] = $hydratedRow;
                }

                PathResolver::set($state, $path, $hydratedRows);

                continue;
            }

            if ($node instanceof Group) {
                $groupPrefix = $node->getPrefix();
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $nextSource = $source;
                $nextCastModel = $jsonCastModel;
                $nextCastColumn = $jsonCastColumn;
                $relationship = $node->getRelationship();
                if ($relationship !== null && $source instanceof Model) {
                    $related = $source->getRelationValue($relationship);
                    if ($related instanceof Model) {
                        $nextSource = $related;
                        $nextCastModel = null;
                        $nextCastColumn = null;
                    } elseif (is_array($related)) {
                        $nextSource = $related;
                        $nextCastModel = null;
                        $nextCastColumn = null;
                    } else {
                        continue;
                    }
                } elseif ($groupPrefix !== null && $groupPrefix !== '') {
                    $nested = $this->readAttribute($source, $groupPrefix);
                    if ($nested['exists']) {
                        if ($nested['value'] === null) {
                            continue;
                        }

                        if ($nested['value'] instanceof Model || is_array($nested['value'])) {
                            $nextSource = $nested['value'];
                            if (is_array($nested['value'])) {
                                $nextCastModel = $source instanceof Model ? $source : $jsonCastModel;
                                $nextCastColumn = $source instanceof Model ? $groupPrefix : $jsonCastColumn;
                            } else {
                                $nextCastModel = null;
                                $nextCastColumn = null;
                            }
                        }
                    }
                }

                $this->collectModelValues($node->getChildren(), $nextSource, $context, $nextPrefix, $state, $nextCastModel, $nextCastColumn);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $this->collectModelValues($node->getChildren(), $source, $context, $prefix, $state, $jsonCastModel, $jsonCastColumn);

                continue;
            }

            if (! $node instanceof FieldContract || $node instanceof PasswordInput) {
                continue;
            }

            $path = $this->joinPath($prefix, $node->getName());

            if ($node instanceof DateRangePicker && $node->getMappedKeys() !== null) {
                $mapped = $node->getMappedKeys();
                $startAttr = $this->readAttribute($source, $mapped['start']);
                $endAttr = $this->readAttribute($source, $mapped['end']);

                if ($startAttr['exists'] || $endAttr['exists']) {
                    $startVal = $startAttr['value'];
                    $endVal = $endAttr['value'];
                    $value = ($startVal === null && $endVal === null)
                        ? null
                        : ['start' => $startVal, 'end' => $endVal];

                    $value = $this->applyFieldHydration($node, $value, $source, $jsonCastModel, $jsonCastColumn);
                    PathResolver::set($state, $path, $value);
                }

                continue;
            }

            if ($node instanceof AbstractOptionField && $node->getRelationship() !== null && $source instanceof Model) {
                $related = $source->getRelationValue($node->getRelationship());
                if ($related instanceof Collection) {
                    $keys = $related
                        ->map(static fn (mixed $item): mixed => $item instanceof Model ? $item->getKey() : $item)
                        ->values()
                        ->all();
                    $value = $this->applyFieldHydration($node, $keys, $source, $jsonCastModel, $jsonCastColumn);
                    PathResolver::set($state, $path, $value);
                } elseif ($related instanceof Model) {
                    $value = $this->applyFieldHydration($node, $related->getKey(), $source, $jsonCastModel, $jsonCastColumn);
                    PathResolver::set($state, $path, $value);
                }

                continue;
            }

            $attribute = $this->readAttribute($source, $node->getName());
            if (! $attribute['exists']) {
                continue;
            }

            $castModel = $source instanceof Model ? $source : $jsonCastModel;
            $castAttribute = $source instanceof Model ? $node->getName() : $jsonCastColumn;
            $value = $this->applyFieldHydration($node, $attribute['value'], $source, $castModel, $castAttribute);
            PathResolver::set($state, $path, $value);
        }
    }

    /**
     * @param  Model|array<int|string, mixed>  $source
     * @return array{exists: bool, value: mixed}
     */
    private function readAttribute(Model|array $source, string $key): array
    {
        if (is_array($source)) {
            if (! array_key_exists($key, $source)) {
                return ['exists' => false, 'value' => null];
            }

            return ['exists' => true, 'value' => $source[$key]];
        }

        if (
            array_key_exists($key, $source->getAttributes())
            || $source->hasGetMutator($key)
            || $source->hasAttributeMutator($key)
            || $source->relationLoaded($key)
        ) {
            return ['exists' => true, 'value' => $source->getAttribute($key)];
        }

        return ['exists' => false, 'value' => null];
    }

    /**
     * @param  Model|array<int|string, mixed>  $source
     * @return list<array{data: Model|array<int|string, mixed>, relatedModel: ?Model, pivotModel: ?Model}>|null
     */
    private function readRepeaterRowsFromSource(Model|array $source, Repeater $repeater): ?array
    {
        $relationship = $repeater->getRelationship();
        if ($relationship !== null && $source instanceof Model) {
            $related = $source->getRelationValue($relationship);
            if ($related instanceof Collection) {
                $pivotFieldNames = $this->collectPivotFieldNames($repeater->getPivotSchema());
                $rows = [];
                foreach ($related as $item) {
                    if ($item instanceof Model) {
                        $pivot = $item->getRelationValue('pivot');
                        if ($pivot instanceof Model) {
                            $rowData = $item->attributesToArray();
                            $itemKeyName = $item->getKeyName();
                            $itemKey = $item->getKey();
                            if ((is_int($itemKey) || is_string($itemKey)) && $itemKey !== '' && ! array_key_exists($itemKeyName, $rowData)) {
                                $rowData[$itemKeyName] = $itemKey;
                            }

                            foreach ($pivot->attributesToArray() as $pivotKey => $pivotValue) {
                                if ($pivotKey === $itemKeyName) {
                                    continue;
                                }

                                if ($pivotFieldNames !== [] && isset($pivotFieldNames[$pivotKey])) {
                                    $rowData[$pivotKey] = $pivotValue;
                                } elseif ($pivotFieldNames === [] && ! array_key_exists($pivotKey, $rowData)) {
                                    $rowData[$pivotKey] = $pivotValue;
                                }
                            }

                            $rows[] = [
                                'data' => $rowData,
                                'relatedModel' => $item,
                                'pivotModel' => $pivot,
                            ];
                        } else {
                            $rows[] = [
                                'data' => $item,
                                'relatedModel' => $item,
                                'pivotModel' => null,
                            ];
                        }
                    } elseif (is_array($item)) {
                        $rows[] = [
                            'data' => $item,
                            'relatedModel' => null,
                            'pivotModel' => null,
                        ];
                    }
                }

                return $rows;
            }
        }

        $attribute = $this->readAttribute($source, $repeater->getName());
        if (! $attribute['exists'] || ! is_array($attribute['value'])) {
            return null;
        }

        $rows = [];
        foreach ($attribute['value'] as $item) {
            if ($item instanceof Model || is_array($item)) {
                $rows[] = [
                    'data' => $item,
                    'relatedModel' => $item instanceof Model ? $item : null,
                    'pivotModel' => null,
                ];
            }
        }

        return $rows;
    }

    /**
     * @param  Model|array<int|string, mixed>  $source
     */
    private function applyFieldHydration(
        FieldContract $field,
        mixed $value,
        Model|array $source,
        ?Model $castModel = null,
        ?string $castAttribute = null,
    ): mixed {
        $value = $this->decryptModelValue($field, $value, $castModel, $castAttribute);

        $cast = $field->getCast();
        if ($cast !== null) {
            $value = $cast->toFrontend($value);
        } elseif ($field instanceof DatePicker || $field instanceof DateTimePicker) {
            if ($value instanceof DateTimeInterface) {
                $value = $value->format($field->getFormat());
            }
        } elseif ($field instanceof DateRangePicker && is_array($value)) {
            $format = $field->getFormat();
            foreach (['start', 'end'] as $bound) {
                if (array_key_exists($bound, $value) && $value[$bound] instanceof DateTimeInterface) {
                    $value[$bound] = $value[$bound]->format($format);
                }
            }
        }

        if ($field instanceof AbstractField) {
            $callback = $field->getHydrateCallback();
            if ($callback !== null) {
                $value = $callback($value, $source);
            }
        }

        return $value;
    }

    private function decryptModelValue(
        FieldContract $field,
        mixed $value,
        ?Model $castModel,
        ?string $castAttribute,
    ): mixed {
        if (! $this->shouldEncryptFieldOnModel($field) || ! is_string($value) || $value === '') {
            return $value;
        }

        if ($castModel !== null && $castAttribute !== null && FieldEncryption::hasNativeEncryptedCast($castModel, $castAttribute)) {
            return $value;
        }

        try {
            $decrypted = Crypt::decryptString($value);
        } catch (DecryptException) {
            return $value;
        }

        if (str_starts_with($decrypted, EloquentPersister::JSON_ENCRYPTION_PREFIX)) {
            $json = substr($decrypted, strlen(EloquentPersister::JSON_ENCRYPTION_PREFIX));

            try {
                return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return $decrypted;
            }
        }

        return $decrypted;
    }

    private function shouldEncryptFieldOnModel(FieldContract $field): bool
    {
        if (! $field->isEncrypted()) {
            return false;
        }

        if (method_exists($field, 'shouldEncryptOnModel') && $field->shouldEncryptOnModel()) {
            return true;
        }

        if (! $this->container->bound('config')) {
            return false;
        }

        return $this->container->make('config')->get('form-builder.security.encrypt_eloquent_attributes', false) === true;
    }

    /**
     * @param  list<string>  $unauthorizedPaths
     */
    private function recordUnauthorizedPaths(NodeContract $node, ?string $trackingPrefix, array &$unauthorizedPaths): void
    {
        if ($node instanceof BlockBuilder) {
            $unauthorizedPaths[] = $this->joinPath($trackingPrefix, $node->getName());

            return;
        }

        if ($node instanceof Repeater) {
            $unauthorizedPaths[] = $this->joinPath($trackingPrefix, $node->getName());

            return;
        }

        if ($node instanceof Group) {
            $nextPrefix = $node->getPrefix() !== null && $node->getPrefix() !== ''
                ? $this->joinPath($trackingPrefix, $node->getPrefix())
                : $trackingPrefix;

            foreach ($node->getChildren() as $child) {
                $this->recordUnauthorizedPaths($child, $nextPrefix, $unauthorizedPaths);
            }

            return;
        }

        if ($node instanceof ContainerContract) {
            foreach ($node->getChildren() as $child) {
                $this->recordUnauthorizedPaths($child, $trackingPrefix, $unauthorizedPaths);
            }

            return;
        }

        if ($node instanceof FieldContract) {
            $unauthorizedPaths[] = $this->joinPath($trackingPrefix, $node->getName());
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return array<string, true>
     */
    private function collectPivotFieldNames(array $nodes): array
    {
        $names = [];
        foreach ($nodes as $node) {
            if ($node instanceof Group && $node->getPrefix() !== null && $node->getPrefix() !== '') {
                $names[$node->getPrefix()] = true;

                continue;
            }

            if ($node instanceof ContainerContract) {
                foreach ($this->collectPivotFieldNames($node->getChildren()) as $childName => $present) {
                    $names[$childName] = $present;
                }

                continue;
            }

            if ($node instanceof FieldContract && $node->getName() !== '') {
                $names[$node->getName()] = true;
            }
        }

        return $names;
    }

    /**
     * @param  Model|array<int|string, mixed>  $source
     */
    private function resolveRepeaterKeyName(Repeater $repeater, Model|array $source): ?string
    {
        $relationship = $repeater->getRelationship();
        if ($relationship === null) {
            return null;
        }

        if ($source instanceof Model && method_exists($source, $relationship)) {
            $relation = $source->{$relationship}();
            if ($relation instanceof Relation) {
                return $relation->getRelated()->getKeyName();
            }
        }

        return 'id';
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, mixed>  $data
     */
    private function stripUnauthorizedValuesFromNodes(array $nodes, array $authContext, array &$data): void
    {
        $unauthorizedPaths = [];
        $this->collectUnauthorizedNodePaths($nodes, $authContext, null, $unauthorizedPaths);

        if ($unauthorizedPaths !== []) {
            /** @var array<string, mixed> $cleaned */
            $cleaned = PathResolver::forgetAtPaths($data, $unauthorizedPaths);
            $data = $cleaned;
        }

        $this->stripUnauthorizedRepeaterChildValues($nodes, $authContext, $data, null);
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $paths
     */
    private function collectUnauthorizedPathPatterns(
        array $nodes,
        array $authContext,
        ?string $prefix,
        array &$paths,
    ): void {
        foreach ($nodes as $node) {
            if (! $this->nodeCanBeSeen($node, $authContext)) {
                $this->recordUnauthorizedPaths($node, $prefix, $paths);

                continue;
            }

            if ($node instanceof BlockBuilder) {
                $blockPrefix = $this->joinPath($prefix, $node->getName()).'.*.'.$node->getDataKey();
                foreach ($node->getBlocks() as $block) {
                    if ($block->canBeSeen($authContext)) {
                        $this->collectUnauthorizedPathPatterns($block->getSchema(), $authContext, $blockPrefix, $paths);
                    }
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $repeaterPrefix = $this->joinPath($prefix, $node->getName()).'.*';
                $this->collectUnauthorizedPathPatterns([...$node->getChildren(), ...$node->getPivotSchema()], $authContext, $repeaterPrefix, $paths);

                continue;
            }

            if ($node instanceof MatrixField && $node->getExpandableDetailSchema() !== []) {
                $matrixPrefix = $this->joinPath($prefix, $node->getName()).'.*';
                $this->collectUnauthorizedPathPatterns($node->getExpandableDetailSchema(), $authContext, $matrixPrefix, $paths);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectUnauthorizedPathPatterns($node->getChildren(), $authContext, $nextPrefix, $paths);
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $paths
     */
    private function collectBlockBuilderPaths(
        array $nodes,
        array $authContext,
        ?string $prefix,
        array &$paths,
    ): bool {
        $containsBlockBuilder = false;

        foreach ($nodes as $node) {
            if (! $this->nodeCanBeSeen($node, $authContext)) {
                continue;
            }

            if ($node instanceof BlockBuilder) {
                $paths[] = $this->joinPath($prefix, $node->getName());
                $containsBlockBuilder = true;

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $childNodes = [...$node->getChildren(), ...$node->getPivotSchema()];
                if ($this->collectBlockBuilderPaths($childNodes, $authContext, "{$containerPath}.*", $paths)) {
                    $paths[] = $containerPath;
                    $containsBlockBuilder = true;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                if ($this->collectBlockBuilderPaths($node->getChildren(), $authContext, $nextPrefix, $paths)) {
                    if ($nextPrefix !== null && $nextPrefix !== '' && $groupPrefix !== null && $groupPrefix !== '') {
                        $paths[] = $nextPrefix;
                    }
                    $containsBlockBuilder = true;
                }
            }
        }

        return $containsBlockBuilder;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     */
    private function stripRepeaterPrimaryKeys(
        array $nodes,
        Model $source,
        array &$state,
        ?string $prefix,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $items = PathResolver::get($state, $containerPath);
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
                    $this->stripRepeaterPrimaryKeys($block->getSchema(), $source, $itemData, null);
                    $item[$dataKey] = $itemData;
                    $items[$index] = $item;
                }

                PathResolver::set($state, $containerPath, $items);

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $rows = PathResolver::get($state, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $keyName = $this->resolveRepeaterKeyName($node, $source) ?? 'id';
                $childNodes = [...$node->getChildren(), ...$node->getPivotSchema()];

                foreach ($rows as $index => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    unset($row['id'], $row[$keyName]);
                    /** @var array<string, mixed> $row */
                    $this->stripRepeaterPrimaryKeys($childNodes, $source, $row, null);
                    $rows[$index] = $row;
                }

                PathResolver::set($state, $containerPath, $rows);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->stripRepeaterPrimaryKeys($node->getChildren(), $source, $state, $nextPrefix);
            }
        }
    }

    /**
     * Recursively collect unauthorized leaf/container paths within a node subtree,
     * respecting `Group::getPrefix()` and handling `canSee(false)` on fields and containers.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $paths
     */
    private function collectUnauthorizedNodePaths(
        array $nodes,
        array $authContext,
        ?string $prefix,
        array &$paths,
    ): void {
        foreach ($nodes as $node) {
            if (! $this->nodeCanBeSeen($node, $authContext)) {
                $this->recordUnauthorizedPaths($node, $prefix, $paths);

                continue;
            }

            if ($node instanceof BlockBuilder) {
                // Visible BlockBuilder items are stripped per block type by stripUnauthorizedRepeaterChildValues().
                continue;
            }

            if ($node instanceof Repeater) {
                // Visible repeater rows are stripped recursively by stripUnauthorizedRepeaterChildValues().
                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectUnauthorizedNodePaths($node->getChildren(), $authContext, $nextPrefix, $paths);
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, mixed>  $data
     */
    private function stripUnauthorizedRepeaterChildValues(
        array $nodes,
        array $authContext,
        array &$data,
        ?string $prefix,
    ): void {
        foreach ($nodes as $node) {
            if (! $this->nodeCanBeSeen($node, $authContext)) {
                continue;
            }

            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $items = PathResolver::get($data, $containerPath);
                if (! is_array($items)) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                $allowedBlocks = [];
                $unauthorizedByType = [];
                foreach ($node->getBlocks() as $block) {
                    if (! $block->canBeSeen($authContext)) {
                        continue;
                    }

                    $blockType = $block->getType();
                    $allowedBlocks[$blockType] = $block;
                    $blockUnauthorized = [];
                    $this->collectUnauthorizedNodePaths($block->getSchema(), $authContext, null, $blockUnauthorized);
                    $unauthorizedByType[$blockType] = $blockUnauthorized;
                }

                $filteredItems = [];
                foreach ($items as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $itemType = $item[$typeKey] ?? null;
                    if (! is_string($itemType) || ! isset($allowedBlocks[$itemType])) {
                        continue;
                    }

                    $rawItemData = $item[$dataKey] ?? [];
                    /** @var array<string, mixed> $itemData */
                    $itemData = is_array($rawItemData) ? $rawItemData : [];

                    $childUnauthorized = $unauthorizedByType[$itemType];
                    if ($childUnauthorized !== []) {
                        /** @var array<string, mixed> $itemData */
                        $itemData = PathResolver::forgetAtPaths($itemData, $childUnauthorized);
                    }

                    $this->stripUnauthorizedRepeaterChildValues($allowedBlocks[$itemType]->getSchema(), $authContext, $itemData, null);
                    $item[$dataKey] = $itemData;
                    $filteredItems[] = $item;
                }

                PathResolver::set($data, $containerPath, $filteredItems);

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $rows = PathResolver::get($data, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $repeaterNodes = [...$node->getChildren(), ...$node->getPivotSchema()];
                $childUnauthorized = [];
                $this->collectUnauthorizedNodePaths($repeaterNodes, $authContext, null, $childUnauthorized);

                foreach ($rows as $index => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $rowData */
                    $rowData = $row;
                    if ($childUnauthorized !== []) {
                        /** @var array<string, mixed> $rowData */
                        $rowData = PathResolver::forgetAtPaths($rowData, $childUnauthorized);
                    }

                    $this->stripUnauthorizedRepeaterChildValues($repeaterNodes, $authContext, $rowData, null);
                    $rows[$index] = $rowData;
                }

                PathResolver::set($data, $containerPath, $rows);

                continue;
            }

            if ($node instanceof MatrixField && $node->getExpandableDetailSchema() !== []) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $rows = PathResolver::get($data, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $detailNodes = $node->getExpandableDetailSchema();
                $childUnauthorized = [];
                $this->collectUnauthorizedNodePaths($detailNodes, $authContext, null, $childUnauthorized);

                if ($childUnauthorized === []) {
                    continue;
                }

                foreach ($rows as $index => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $rowData */
                    $rowData = PathResolver::forgetAtPaths($row, $childUnauthorized);
                    $rows[$index] = $rowData;
                }

                PathResolver::set($data, $containerPath, $rows);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->stripUnauthorizedRepeaterChildValues($node->getChildren(), $authContext, $data, $nextPrefix);
            }
        }
    }

    /**
     * @return array{availableDrafts: list<array<string, mixed>>, overrideValues: array<string, mixed>|null}
     */
    private function loadDraftState(
        AbstractForm $form,
        FormConfig $config,
        string $ownerKey,
        int|string|null $subjectId,
        int|string|null $tenantId,
        ?string $activeDraftId,
        bool $hasExplicitOverride,
    ): array {
        if (! class_exists(DraftManager::class) || ! $this->container->bound(DraftManager::class)) {
            return ['availableDrafts' => [], 'overrideValues' => null];
        }

        $manager = $this->container->make(DraftManager::class);

        $driver = $manager->driver($config->getDraftDriver());
        $draftKey = new DraftKey(
            formKey: $form->id(),
            ownerKey: $ownerKey,
            subjectId: $subjectId,
            tenantId: $tenantId,
        );

        $availableDrafts = [];
        foreach ($driver->list($draftKey) as $record) {
            if (! $record instanceof DraftRecord) {
                continue;
            }

            $availableDrafts[] = [
                'id' => $record->id,
                'label' => $record->label,
                'version' => $record->version,
                'lastActiveStep' => $record->lastActiveStep,
                'updatedAt' => $this->formatTimestamp($record->updatedAt),
            ];
        }

        $overrideValues = null;
        if ($activeDraftId !== null && ! $hasExplicitOverride) {
            $activeDraft = $driver->find($draftKey, $activeDraftId);
            if ($activeDraft !== null) {
                $overrideValues = $form->hydrateDraftPayload(
                    $activeDraft->payload,
                    $activeDraft->version,
                    FieldEncryption::scopeContext($draftKey->scopeHash()),
                );
            }
        }

        return [
            'availableDrafts' => $availableDrafts,
            'overrideValues' => $overrideValues,
        ];
    }

    /**
     * @param  list<NodeContract>  $rawNodes
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return array{savedAt: string|null, lastActiveStep: string|null, version: int, values: array<string, mixed>|stdClass}|null
     */
    private function loadPendingAutosave(
        AbstractForm $form,
        FormConfig $config,
        string $ownerKey,
        ?Model $subject,
        int|string|null $subjectId,
        int|string|null $tenantId,
        array $rawNodes,
        array $nodes,
        array $authContext,
        ?FeatureFlagGate $featureGate = null,
        mixed $featureScope = null,
    ): ?array {
        if (in_array($config->getAutosaveDriver(), self::CLIENT_ONLY_AUTOSAVE_DRIVERS, true)) {
            return null;
        }

        if (! class_exists(AutosaveManager::class) || ! $this->container->bound(AutosaveManager::class)) {
            return null;
        }

        $manager = $this->container->make(AutosaveManager::class);

        $driver = $manager->driver($config->getAutosaveDriver());
        $autosaveKey = new AutosaveKey(
            formKey: $form->id(),
            ownerKey: $ownerKey,
            subjectId: $subjectId,
            tenantId: $tenantId,
        );

        $record = $driver->find($autosaveKey);
        if ($record === null) {
            return null;
        }

        if (! $this->isAutosaveNewerThanModel($record->savedAt, $subject)) {
            return null;
        }

        $values = $form->hydrateDraftPayload(
            $record->payload,
            $record->version,
            FieldEncryption::scopeContext($autosaveKey->scopeHash()),
        );
        $this->stripPrunedValuesWithNodes($rawNodes, $values, $featureGate, $featureScope);
        $this->stripUnauthorizedValuesFromNodes($nodes, $authContext, $values);

        return [
            'savedAt' => $this->formatTimestamp($record->savedAt),
            'lastActiveStep' => $record->lastActiveStep,
            'version' => $record->version,
            'values' => $values === [] ? new stdClass : $values,
        ];
    }

    private function isAutosaveNewerThanModel(DateTimeInterface|string|null $savedAt, ?Model $subject): bool
    {
        if ($subject === null) {
            return true;
        }

        $modelUpdatedAt = $subject->getAttribute('updated_at');
        if (! $modelUpdatedAt instanceof DateTimeInterface && ! is_string($modelUpdatedAt)) {
            return true;
        }

        if ($savedAt === null) {
            return false;
        }

        try {
            $savedCarbon = $savedAt instanceof DateTimeInterface
                ? CarbonImmutable::instance($savedAt)
                : CarbonImmutable::parse($savedAt);
            $modelCarbon = $modelUpdatedAt instanceof DateTimeInterface
                ? CarbonImmutable::instance($modelUpdatedAt)
                : CarbonImmutable::parse($modelUpdatedAt);

            return $savedCarbon->greaterThan($modelCarbon);
        } catch (Throwable) {
            return false;
        }
    }

    private function formatTimestamp(DateTimeInterface|string|null $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $initialValues
     * @return list<int|string>
     */
    private function collectRepeaterFieldValues(
        array $initialValues,
        ?string $repeaterPath,
        string $fieldName,
        ?string $repeaterDataKey = null,
        ?string $repeaterTypeKey = null,
        ?string $repeaterBlockType = null,
    ): array {
        if ($repeaterPath === null || $repeaterPath === '') {
            return [];
        }

        $rows = PathResolver::get($initialValues, $repeaterPath);
        if (! is_array($rows)) {
            return [];
        }

        $values = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            if ($repeaterDataKey !== null) {
                if ($repeaterTypeKey !== null && $repeaterBlockType !== null && ($row[$repeaterTypeKey] ?? null) !== $repeaterBlockType) {
                    continue;
                }

                $targetRow = $row[$repeaterDataKey] ?? null;
                if (! is_array($targetRow)) {
                    continue;
                }

                $raw = PathResolver::get($targetRow, $fieldName);
            } else {
                $raw = PathResolver::get($row, $fieldName);
            }

            foreach ($this->normalizeOptionValues($raw) as $val) {
                if (! in_array($val, $values, true)) {
                    $values[] = $val;
                }
            }
        }

        return $values;
    }

    /**
     * @return list<int|string>
     */
    private function normalizeOptionValues(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        if (is_int($raw) || is_string($raw)) {
            return [$raw];
        }

        if (! is_array($raw)) {
            return [];
        }

        $values = [];
        foreach ($raw as $item) {
            if ((is_int($item) || is_string($item)) && $item !== '') {
                $values[] = $item;
            }
        }

        return $values;
    }

    /**
     * @param  class-string<OptionProviderContract>  $providerClass
     */
    private function resolveOptionProvider(string $providerClass): OptionProviderContract
    {
        $instance = $this->container->make($providerClass);
        if (! $instance instanceof OptionProviderContract) {
            throw new InvalidArgumentException("Option provider [{$providerClass}] must implement ".OptionProviderContract::class.'.');
        }

        return $instance;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function normalizeEmptyProps(array $node): array
    {
        if (array_key_exists('props', $node) && is_array($node['props']) && $node['props'] === []) {
            $node['props'] = new stdClass;
        }

        return $node;
    }

    /**
     * Deep-merge associative arrays while replacing indexed lists.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $overlay
     * @return array<string, mixed>
     */
    public function mergeArraysRecursive(array $base, array $overlay): array
    {
        foreach ($overlay as $key => $value) {
            if (
                is_array($value)
                && isset($base[$key])
                && is_array($base[$key])
                && ! array_is_list($value)
                && ! array_is_list($base[$key])
            ) {
                /** @var array<string, mixed> $baseChild */
                $baseChild = $base[$key];
                /** @var array<string, mixed> $overlayChild */
                $overlayChild = $value;
                $base[$key] = $this->mergeArraysRecursive($baseChild, $overlayChild);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function nodeCanBeSeen(NodeContract $node, array $context): bool
    {
        return CapabilityAllowlistCollector::nodeCanBeSeen($node, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function nodeCanBeEdited(NodeContract $node, array $context): bool
    {
        return CapabilityAllowlistCollector::nodeCanBeEdited($node, $context);
    }

    /**
     * Compute runtime wire drift SHA-256 hashes (`schemaHash` and `structureHash`)
     * without issuing a context token or running side effects.
     *
     * Distinct from the immutable archive snapshot hash stored by `SchemaArchiveContract`.
     *
     * @see SchemaArchiveContract::hash()
     * @see SchemaArchiveContract::ensure()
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
     * }|null  $preResolvedEffective
     * @return array{schemaHash: string, structureHash: string}
     */
    public function computeHashes(AbstractForm $form, ?Request $request = null, ?array $preResolvedEffective = null): array
    {
        $effective = $preResolvedEffective ?? $this->resolveEffectiveSchema($form, $request, [
            'user' => $request?->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ]);

        $blueprint = $this->resolveCompiledBlueprint(
            $form,
            $effective['config'],
            $effective['rawNodes'],
            $effective['version'],
            $effective['driverFingerprint'],
        );
        $computedVariables = $blueprint !== null
            ? $blueprint->computedVariables
            : $this->serializeComputedVariables($effective['config']);

        $hashes = $this->resolveHashesFromEffective($effective['rawNodes'], $computedVariables, $blueprint);

        return [
            'schemaHash' => $hashes['schemaHash'],
            'structureHash' => $hashes['structureHash'],
        ];
    }

    /**
     * Fast path returning only the runtime wire drift canonical `schemaHash` without computing `structureHash`.
     *
     * Distinct from the immutable archive snapshot hash stored by `SchemaArchiveContract`.
     *
     * @see SchemaArchiveContract::hash()
     * @see SchemaArchiveContract::ensure()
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
     * }|null  $preResolvedEffective
     */
    public function computeSchemaHash(AbstractForm $form, ?Request $request = null, ?array $preResolvedEffective = null): string
    {
        $effective = $preResolvedEffective ?? $this->resolveEffectiveSchema($form, $request, [
            'user' => $request?->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ]);

        $blueprint = $this->resolveCompiledBlueprint(
            $form,
            $effective['config'],
            $effective['rawNodes'],
            $effective['version'],
            $effective['driverFingerprint'],
        );
        if ($blueprint !== null) {
            return $blueprint->schemaHash;
        }

        $computedVariables = $this->serializeComputedVariables($effective['config']);
        /** @var array<string, array{expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}> $formulaAsts */
        $formulaAsts = [];
        /** @var array<string, array<string, mixed>> $conditionAsts */
        $conditionAsts = [];
        $staticNodes = $this->compileStaticNodes($effective['rawNodes'], null, $formulaAsts, $conditionAsts);

        return SchemaHasher::hashCanonical(
            nodes: $staticNodes,
            computedVariables: $computedVariables,
            formulaAsts: $formulaAsts,
            conditionAsts: $conditionAsts,
        );
    }

    /**
     * @param  list<NodeContract>  $rawNodes
     * @param  list<array{name: string, expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}>  $computedVariables
     * @return array{
     *     schemaHash: string,
     *     structureHash: string,
     *     formulaAsts: array<string, array{expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}>,
     * }
     */
    private function resolveHashesFromEffective(
        array $rawNodes,
        array $computedVariables,
        ?CompiledSchemaBlueprint $blueprint,
    ): array {
        if ($blueprint !== null) {
            return [
                'schemaHash' => $blueprint->schemaHash,
                'structureHash' => $blueprint->structureHash,
                'formulaAsts' => $blueprint->formulaAsts,
            ];
        }

        /** @var array<string, array{expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}> $formulaAsts */
        $formulaAsts = [];
        /** @var array<string, array<string, mixed>> $conditionAsts */
        $conditionAsts = [];
        $staticNodes = $this->compileStaticNodes($rawNodes, null, $formulaAsts, $conditionAsts);

        return [
            'schemaHash' => SchemaHasher::hashCanonical(
                nodes: $staticNodes,
                computedVariables: $computedVariables,
                formulaAsts: $formulaAsts,
                conditionAsts: $conditionAsts,
            ),
            'structureHash' => SchemaHasher::hashStructure($staticNodes),
            'formulaAsts' => $formulaAsts,
        ];
    }

    private function resolveContextRefreshEndpoint(string $routePrefix, string $formId): string
    {
        if (
            $this->container->bound('router')
            && $this->container->bound('url')
            && $this->container->make('router')->has('form-builder.context.refresh')
        ) {
            $url = $this->container->make('url')->route('form-builder.context.refresh', ['formKey' => $formId], false);
            if ($url !== '') {
                return $url;
            }
        }

        return $this->routeUrl($routePrefix, "{$formId}/context/refresh");
    }

    private function routeUrl(string $routePrefix, string $suffix): string
    {
        $prefix = trim($routePrefix, '/');
        $path = ltrim($suffix, '/');

        return $prefix === '' ? "/{$path}" : "/{$prefix}/{$path}";
    }

    private function joinPath(?string $prefix, string $segment): string
    {
        return CapabilityAllowlistCollector::joinPath($prefix, $segment);
    }

    /**
     * Parse and topologically sort FormConfig::getComputedVariables().
     *
     * @return list<array{name: string, expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}>
     */
    private function serializeComputedVariables(FormConfig $config): array
    {
        $rawVariables = $config->getComputedVariables();
        if ($rawVariables === []) {
            return [];
        }

        /** @var array<string, array{name: string, expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}> $parsed */
        $parsed = [];
        foreach ($rawVariables as $name => $expression) {
            $ast = $this->parseFormulaExpression($expression);
            $parsed[$name] = [
                'name' => $name,
                'expression' => $expression,
                'ast' => $ast->toArray(),
                'dependencies' => $ast->getDependencies(),
            ];
        }

        /** @var array<string, 0|1|2> $visitState */
        $visitState = [];
        /** @var list<string> $stack */
        $stack = [];
        /** @var list<array{name: string, expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}> $sorted */
        $sorted = [];

        foreach (array_keys($parsed) as $name) {
            $this->visitComputedVariable($name, $parsed, $visitState, $stack, $sorted);
        }

        return $sorted;
    }

    /**
     * @param  array<string, array{name: string, expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}>  $parsed
     * @param  array<string, 0|1|2>  $visitState
     * @param  list<string>  $stack
     * @param  list<array{name: string, expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}>  $sorted
     */
    private function visitComputedVariable(
        string $name,
        array $parsed,
        array &$visitState,
        array &$stack,
        array &$sorted,
    ): void {
        $state = $visitState[$name] ?? 0;
        if ($state === 2) {
            return;
        }

        if ($state === 1) {
            $cycleStart = array_search($name, $stack, true);
            $cycle = $cycleStart !== false
                ? [...array_slice($stack, $cycleStart), $name]
                : [$name, $name];

            throw FormulaException::circularVariable($name, $cycle);
        }

        $visitState[$name] = 1;
        $stack[] = $name;

        foreach ($parsed[$name]['dependencies']['variables'] as $dependency) {
            if ($dependency === $name) {
                throw FormulaException::circularVariable($name, [$name, $name]);
            }

            if (! array_key_exists($dependency, $parsed)) {
                continue;
            }

            $this->visitComputedVariable($dependency, $parsed, $visitState, $stack, $sorted);
        }

        array_pop($stack);
        $visitState[$name] = 2;
        $sorted[] = $parsed[$name];
    }

    /**
     * @param  array<string, array{expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}>|null  $compiledFormulaAsts
     * @return array{expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}|null
     */
    private function serializeFieldFormula(FieldContract $node, string $trackingPath = '', ?array $compiledFormulaAsts = null, bool $inRowScope = false): ?array
    {
        if (! $node instanceof AbstractField) {
            return null;
        }

        $expression = $node->getFormula();
        if ($expression === null) {
            return null;
        }

        if ($compiledFormulaAsts !== null && isset($compiledFormulaAsts[$trackingPath]) && $compiledFormulaAsts[$trackingPath]['expression'] === $expression) {
            return $compiledFormulaAsts[$trackingPath];
        }

        $ast = $this->parseFormulaExpression(
            $expression,
            allowServerOnly: $node instanceof Calculated && $node->isServerOnly(),
            inRowScope: $inRowScope,
        );

        return [
            'expression' => $expression,
            'ast' => $ast->toArray(),
            'dependencies' => $ast->getDependencies(),
        ];
    }

    /**
     * @param  array<string, array{expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}>|null  $compiledFormulaAsts
     * @return array{kind: 'field', source: string, map: array<int|string, mixed>|stdClass|null, fallback: mixed, showResetAction: bool}|array{kind: 'formula', expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}, showResetAction: bool}|null
     */
    private function serializeFieldDefaultFrom(FieldContract $node, string $trackingPath = '', ?array $compiledFormulaAsts = null, bool $inRowScope = false): ?array
    {
        if (! $node instanceof AbstractField) {
            return null;
        }

        $defaultFrom = $node->getDefaultFrom();
        if ($defaultFrom === null) {
            return null;
        }

        if ($defaultFrom['kind'] === 'formula') {
            $cacheKey = "{$trackingPath}.__defaultFrom";
            if ($compiledFormulaAsts !== null && isset($compiledFormulaAsts[$cacheKey]) && $compiledFormulaAsts[$cacheKey]['expression'] === $defaultFrom['expression']) {
                $compiled = $compiledFormulaAsts[$cacheKey];

                return [
                    'kind' => 'formula',
                    'expression' => $compiled['expression'],
                    'ast' => $compiled['ast'],
                    'dependencies' => $compiled['dependencies'],
                    'showResetAction' => $defaultFrom['showResetAction'],
                ];
            }

            $ast = $this->parseFormulaExpression($defaultFrom['expression'], inRowScope: $inRowScope);

            return [
                'kind' => 'formula',
                'expression' => $defaultFrom['expression'],
                'ast' => $ast->toArray(),
                'dependencies' => $ast->getDependencies(),
                'showResetAction' => $defaultFrom['showResetAction'],
            ];
        }

        return [
            'kind' => 'field',
            'source' => $defaultFrom['source'],
            'map' => $defaultFrom['map'] === [] ? new stdClass : $defaultFrom['map'],
            'fallback' => $defaultFrom['fallback'],
            'showResetAction' => $defaultFrom['showResetAction'],
        ];
    }

    /**
     * Resolve raw schema nodes, effective version, driver fingerprint, and config overrides
     * without recursing through PhpSchemaDriver.
     *
     * @return array{0: list<NodeContract>, 1: int, 2: string, 3: array<string, mixed>|null}
     */
    private function resolveSchemaSource(AbstractForm $form, FormConfig $config, int|string|null $tenantId): array
    {
        $driverOverride = $config->getSchemaDriver();
        $defaultDriver = $this->readConfigString('form-builder.schema.driver', 'php');
        $effectiveDriver = ($driverOverride !== null && $driverOverride !== '') ? $driverOverride : $defaultDriver;

        if ($effectiveDriver !== 'php' && $this->container->bound(SchemaDefinitionResolver::class)) {
            $resolved = $this->container->make(SchemaDefinitionResolver::class)->resolve(
                form: $form,
                tenantId: $tenantId,
                driverOverride: $driverOverride,
            );

            return [
                $resolved['nodes'],
                $resolved['version'],
                $resolved['driverFingerprint'],
                $resolved['configOverrides'],
            ];
        }

        $nodes = $form->resolvedSchema();
        $fingerprint = (new PhpSchemaDriver)->fingerprint($form, $tenantId);

        return [$nodes, $form->version(), $fingerprint, null];
    }

    /**
     * Apply an explicit allowlist of safe FormConfig overrides onto a cloned FormConfig.
     *
     * @param  array<string, mixed>|null  $overrides
     */
    private function applyConfigOverrides(FormConfig $config, ?array $overrides): FormConfig
    {
        if ($overrides === null || $overrides === []) {
            return $config;
        }

        $cloned = clone $config;

        foreach ($overrides as $key => $value) {
            match ($key) {
                'columns' => is_int($value) ? $cloned->columns($value) : null,
                'gap' => is_int($value) ? $cloned->gap($value) : null,
                'density' => is_string($value) && Density::tryFrom($value) !== null ? $cloned->density(Density::from($value)) : null,
                'theme' => is_string($value) && ThemePreset::tryFrom($value) !== null ? $cloned->theme(ThemePreset::from($value)) : null,
                'labelPosition' => is_string($value) && LabelPosition::tryFrom($value) !== null ? $cloned->labelPosition(LabelPosition::from($value)) : null,
                'showProgress' => is_bool($value) ? $cloned->showProgress($value) : null,
                'dirtyGuard' => is_bool($value) ? $cloned->dirtyGuard($value) : null,
                'validationMode' => is_string($value) && ValidationMode::tryFrom($value) !== null ? $cloned->validation(ValidationMode::from($value)) : null,
                'clearWhenHidden' => is_string($value) && ClearWhenHidden::tryFrom($value) !== null ? $cloned->clearWhenHidden(ClearWhenHidden::from($value)) : null,
                'mode' => is_string($value) && FormMode::tryFrom($value) !== null ? $cloned->mode(FormMode::from($value)) : null,
                'layout' => is_string($value) && FormLayout::tryFrom($value) !== null ? $cloned->layout(FormLayout::from($value)) : null,
                default => null,
            };
        }

        return $cloned;
    }

    /**
     * Resolve or compile the static, user-independent CompiledSchemaBlueprint when caching is active.
     *
     * @param  list<NodeContract>  $rawNodes
     */
    private function resolveCompiledBlueprint(
        AbstractForm $form,
        FormConfig $config,
        array $rawNodes,
        int $version,
        string $driverFingerprint,
    ): ?CompiledSchemaBlueprint {
        $cache = $this->container->bound(SchemaCache::class)
            ? $this->container->make(SchemaCache::class)
            : null;
        $formOverride = $config->getCacheableOverride();
        $enabled = $formOverride ?? ($cache?->isEnabled() ?? false);

        if (! $enabled || $cache === null) {
            return null;
        }

        $forceEnabled = $formOverride === true && ! $cache->isEnabled();
        $locale = $this->resolveLocale();

        return $cache->remember(
            formClass: $form::class,
            version: $version,
            locale: $locale,
            driverFingerprint: $driverFingerprint,
            compiler: function () use ($form, $config, $rawNodes, $version, $locale, $driverFingerprint): CompiledSchemaBlueprint {
                $computedVariables = $this->serializeComputedVariables($config);
                /** @var array<string, array{expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}> $formulaAsts */
                $formulaAsts = [];
                /** @var array<string, array<string, mixed>> $conditionAsts */
                $conditionAsts = [];
                $staticNodes = $this->compileStaticNodes($rawNodes, null, $formulaAsts, $conditionAsts);

                return new CompiledSchemaBlueprint(
                    nodes: $staticNodes,
                    computedVariables: $computedVariables,
                    formulaAsts: $formulaAsts,
                    conditionAsts: $conditionAsts,
                    driverFingerprint: $driverFingerprint,
                    formClass: $form::class,
                    formKey: $form->id(),
                    version: $version,
                    locale: $locale,
                    schemaHash: CompiledSchemaBlueprint::computeSchemaHash(
                        nodes: $staticNodes,
                        computedVariables: $computedVariables,
                        formulaAsts: $formulaAsts,
                        conditionAsts: $conditionAsts,
                    ),
                    structureHash: SchemaHasher::hashStructure($staticNodes),
                );
            },
            forceEnabled: $forceEnabled,
        );
    }

    /**
     * Extract strictly static node metadata and precompiled ASTs safe for cross-user caching.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, array{expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}>  $formulaAsts
     * @param  array<string, array<string, mixed>>  $conditionAsts
     * @return list<array<string, mixed>>
     */
    private function compileStaticNodes(
        array $nodes,
        ?string $trackingPrefix,
        array &$formulaAsts,
        array &$conditionAsts,
        bool $inRowScope = false,
    ): array {
        $compiled = [];

        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($trackingPrefix, $node->getName());
                $dataKey = $node->getDataKey();
                $compiledBlocks = [];

                foreach ($node->getBlocks() as $block) {
                    $blockPrefix = "{$containerPath}.{$block->getType()}.{$dataKey}";
                    $visible = $block->getVisibleCondition()?->toArray();
                    if ($visible !== null) {
                        $conditionAsts["{$containerPath}.__block:{$block->getType()}"] = ['visible' => $visible];
                    }

                    $compiledBlocks[] = [
                        'type' => $block->getType(),
                        'label' => $block->getLabel(),
                        'description' => $block->getDescription(),
                        'icon' => $block->getIcon(),
                        'maxInstances' => $block->getMaxInstances(),
                        'conditions' => ['visible' => $visible],
                        'children' => $this->compileStaticNodes($block->getSchema(), $blockPrefix, $formulaAsts, $conditionAsts, true),
                    ];
                }

                $compiled[] = [
                    'nodeType' => 'container',
                    'component' => $node->getComponent(),
                    'name' => $node->getName(),
                    'path' => $containerPath,
                    'blocks' => $compiledBlocks,
                ];

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $this->joinPath($trackingPrefix, $node->getName());
                $compiled[] = [
                    'nodeType' => 'container',
                    'component' => $node->getComponent(),
                    'name' => $node->getName(),
                    'path' => $containerPath,
                    'children' => $this->compileStaticNodes([...$node->getChildren(), ...$node->getPivotSchema()], $containerPath, $formulaAsts, $conditionAsts, true),
                ];

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($trackingPrefix, $groupPrefix)
                    : $trackingPrefix;
                $containerPath = $groupPrefix !== null && $groupPrefix !== ''
                    ? $nextPrefix
                    : $this->joinPath($trackingPrefix, $node->getName());

                $compiled[] = [
                    'nodeType' => 'container',
                    'component' => $node instanceof AbstractContainer ? $node->getComponent() : 'container',
                    'name' => $node->getName(),
                    'path' => $containerPath,
                    'children' => $this->compileStaticNodes($node->getChildren(), $nextPrefix, $formulaAsts, $conditionAsts, $inRowScope),
                ];

                continue;
            }

            if ($node instanceof AbstractDisplayElement) {
                $displayPath = $this->joinPath($trackingPrefix, $node->getName());
                $compiled[] = [
                    'nodeType' => 'display',
                    'component' => $node->getComponent(),
                    'name' => $node->getName(),
                    'path' => $displayPath,
                ];

                continue;
            }

            if ($node instanceof FieldContract) {
                $fieldPath = $this->joinPath($trackingPrefix, $node->getName());

                if ($node instanceof AbstractField) {
                    if (! ($node instanceof Calculated && $node->isServerOnly())) {
                        $formula = $this->serializeFieldFormula($node, $fieldPath, inRowScope: $inRowScope);
                        if ($formula !== null) {
                            $formulaAsts[$fieldPath] = $formula;
                        }
                    }

                    $defaultFrom = $this->serializeFieldDefaultFrom($node, $fieldPath, inRowScope: $inRowScope);
                    if ($defaultFrom !== null && $defaultFrom['kind'] === 'formula') {
                        $formulaAsts["{$fieldPath}.__defaultFrom"] = [
                            'expression' => $defaultFrom['expression'],
                            'ast' => $defaultFrom['ast'],
                            'dependencies' => $defaultFrom['dependencies'],
                        ];
                    }

                    $conditionsMethod = new \ReflectionMethod($node, 'serializeConditions');
                    $conditions = $conditionsMethod->invoke($node);
                    if (
                        is_array($conditions)
                        && (
                            ($conditions['visible'] ?? null) !== null
                            || ($conditions['disabled'] ?? null) !== null
                            || ($conditions['readonly'] ?? null) !== null
                            || ($conditions['required'] ?? null) !== null
                        )
                    ) {
                        /** @var array<string, mixed> $conditions */
                        $conditionAsts[$fieldPath] = $conditions;
                    }
                }

                $compiledNode = [
                    'nodeType' => 'field',
                    'component' => $node->getComponent(),
                    'name' => $node->getName(),
                    'path' => $fieldPath,
                ];

                if ($node instanceof MatrixField && $node->getExpandableDetailSchema() !== []) {
                    $compiledNode['props'] = [
                        'expandableDetailSchema' => $this->compileStaticNodes(
                            $node->getExpandableDetailSchema(),
                            $fieldPath,
                            $formulaAsts,
                            $conditionAsts,
                            true,
                        ),
                    ];
                }

                $compiled[] = $compiledNode;
            }
        }

        return $compiled;
    }

    /**
     * Immutably prune nodes, containers, and blocks failing FeatureFlagGate checks and record flat paths.
     * BlockBuilder child paths are intentionally excluded from `$prunedPaths` to avoid sibling collisions;
     * callers strip BlockBuilder payloads per block type via stripPrunedValuesWithNodes().
     *
     * @param  list<NodeContract>  $nodes
     * @param  list<string>  $prunedPaths
     * @return list<NodeContract>
     */
    private function pruneFeatureGatedNodes(
        array $nodes,
        FeatureFlagGate $gate,
        mixed $scope,
        ?string $prefix,
        array &$prunedPaths,
        bool $recordPrunedPaths = true,
    ): array {
        $kept = [];

        foreach ($nodes as $node) {
            if (! $this->nodePassesFeatureFlag($node, $gate, $scope)) {
                if ($recordPrunedPaths) {
                    $this->recordUnauthorizedPaths($node, $prefix, $prunedPaths);
                }

                continue;
            }

            if ($node instanceof BlockBuilder) {
                /** @var list<BlockContract> $keptBlocks */
                $keptBlocks = [];

                foreach ($node->getBlocks() as $block) {
                    if (! $this->blockPassesFeatureFlag($block, $gate, $scope)) {
                        continue;
                    }

                    $blockChildren = $this->pruneFeatureGatedNodes($block->getSchema(), $gate, $scope, null, $prunedPaths, false);
                    $keptBlocks[] = $block instanceof Block
                        ? $block->withSchema($blockChildren)
                        : $this->wrapPrunedBlock($block, $blockChildren);
                }

                $clone = clone $node;
                $clone->blocks($keptBlocks);
                $kept[] = $clone;

                continue;
            }

            if ($node instanceof Repeater) {
                $repeaterPrefix = $recordPrunedPaths ? $this->joinPath($prefix, $node->getName()).'.*' : null;
                $prunedChildren = $this->pruneFeatureGatedNodes($node->getChildren(), $gate, $scope, $repeaterPrefix, $prunedPaths, $recordPrunedPaths);
                $prunedPivot = $this->pruneFeatureGatedNodes($node->getPivotSchema(), $gate, $scope, $repeaterPrefix, $prunedPaths, $recordPrunedPaths);
                $clone = $node->withChildren($prunedChildren);
                $clone->pivotSchema($prunedPivot);
                $kept[] = $clone;

                continue;
            }

            if ($node instanceof MatrixField && $node->getExpandableDetailSchema() !== []) {
                $matrixPrefix = $recordPrunedPaths ? $this->joinPath($prefix, $node->getName()).'.*' : null;
                $prunedDetailNodes = $this->pruneFeatureGatedNodes($node->getExpandableDetailSchema(), $gate, $scope, $matrixPrefix, $prunedPaths, $recordPrunedPaths);
                /** @var list<FieldContract> $prunedDetails */
                $prunedDetails = array_values(array_filter(
                    $prunedDetailNodes,
                    static fn (NodeContract $detail): bool => $detail instanceof FieldContract,
                ));
                $kept[] = $node->withExpandableDetailSchema($prunedDetails);

                continue;
            }

            if ($node instanceof AbstractContainer) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $recordPrunedPaths && $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $kept[] = $node->withChildren(
                    $this->pruneFeatureGatedNodes($node->getChildren(), $gate, $scope, $nextPrefix, $prunedPaths, $recordPrunedPaths),
                );

                continue;
            }

            $kept[] = $node;
        }

        return $kept;
    }

    /**
     * Wrap custom BlockContract implementations so pruned child schemas are never leaked.
     *
     * @param  list<NodeContract>  $schema
     */
    private function wrapPrunedBlock(BlockContract $block, array $schema): BlockContract
    {
        return new readonly class($block, $schema) implements BlockContract
        {
            /**
             * @param  list<NodeContract>  $prunedSchema
             */
            public function __construct(
                private BlockContract $inner,
                private array $prunedSchema,
            ) {}

            public function getType(): string
            {
                return $this->inner->getType();
            }

            public function getLabel(): string
            {
                return $this->inner->getLabel();
            }

            public function getDescription(): ?string
            {
                return $this->inner->getDescription();
            }

            public function getIcon(): ?string
            {
                return $this->inner->getIcon();
            }

            public function getMaxInstances(): ?int
            {
                return $this->inner->getMaxInstances();
            }

            public function getVisibleCondition(): ?Condition
            {
                return $this->inner->getVisibleCondition();
            }

            /**
             * @param  array<string, mixed>  $context
             */
            public function canBeSeen(array $context = []): bool
            {
                return $this->inner->canBeSeen($context);
            }

            /**
             * @return list<NodeContract>
             */
            public function getSchema(): array
            {
                return $this->prunedSchema;
            }
        };
    }

    /**
     * Recursively strip values for feature-gated nodes, blocks, and block children per block type.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $values
     */
    private function stripPrunedFeatureValues(
        array $nodes,
        FeatureFlagGate $gate,
        mixed $scope,
        array &$values,
        ?string $prefix,
    ): void {
        $directPaths = [];

        foreach ($nodes as $node) {
            if (! $this->nodePassesFeatureFlag($node, $gate, $scope)) {
                $this->recordUnauthorizedPaths($node, $prefix, $directPaths);

                continue;
            }

            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $items = PathResolver::get($values, $containerPath);
                if (! is_array($items)) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                $filteredItems = [];

                foreach ($items as $item) {
                    if (! is_array($item)) {
                        // Preserve invalid items so FormValidator can report structural errors.
                        $filteredItems[] = $item;

                        continue;
                    }

                    $itemType = $item[$typeKey] ?? null;
                    if (! is_string($itemType)) {
                        $filteredItems[] = $item;

                        continue;
                    }

                    $block = $node->getBlock($itemType);
                    if ($block === null) {
                        // Preserve unknown block types so FormValidator reports block_invalid_type.
                        $filteredItems[] = $item;

                        continue;
                    }

                    if (! $this->blockPassesFeatureFlag($block, $gate, $scope)) {
                        continue;
                    }

                    $rawItemData = $item[$dataKey] ?? [];
                    /** @var array<string, mixed> $itemData */
                    $itemData = is_array($rawItemData) ? $rawItemData : [];
                    $this->stripPrunedFeatureValues($block->getSchema(), $gate, $scope, $itemData, null);
                    $item[$dataKey] = $itemData;
                    $filteredItems[] = $item;
                }

                PathResolver::set($values, $containerPath, $filteredItems);

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $rows = PathResolver::get($values, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $repeaterNodes = [...$node->getChildren(), ...$node->getPivotSchema()];
                foreach ($rows as $index => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $rowData */
                    $rowData = $row;
                    $this->stripPrunedFeatureValues($repeaterNodes, $gate, $scope, $rowData, null);
                    $rows[$index] = $rowData;
                }

                PathResolver::set($values, $containerPath, $rows);

                continue;
            }

            if ($node instanceof MatrixField && $node->getExpandableDetailSchema() !== []) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $rows = PathResolver::get($values, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $detailNodes = $node->getExpandableDetailSchema();
                foreach ($rows as $index => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $rowData */
                    $rowData = $row;
                    $this->stripPrunedFeatureValues($detailNodes, $gate, $scope, $rowData, null);
                    $rows[$index] = $rowData;
                }

                PathResolver::set($values, $containerPath, $rows);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->stripPrunedFeatureValues($node->getChildren(), $gate, $scope, $values, $nextPrefix);
            }
        }

        if ($directPaths !== []) {
            /** @var array<string, mixed> $cleaned */
            $cleaned = PathResolver::forgetAtPaths($values, $directPaths);
            $values = $cleaned;
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  callable(FieldContract): bool  $predicate
     * @param  list<string>  $paths
     */
    private function walkSecurityPaths(array $nodes, ?string $prefix, callable $predicate, array &$paths): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $nextPrefix = $this->joinPath($prefix, $node->getName()).'.*.'.$node->getDataKey();
                foreach ($node->getBlocks() as $block) {
                    $this->walkSecurityPaths($block->getSchema(), $nextPrefix, $predicate, $paths);
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $nextPrefix = $this->joinPath($prefix, $node->getName()).'.*';
                $this->walkSecurityPaths([...$node->getChildren(), ...$node->getPivotSchema()], $nextPrefix, $predicate, $paths);

                continue;
            }

            if ($node instanceof MatrixField) {
                if ($predicate($node)) {
                    $paths[] = $this->joinPath($prefix, $node->getName());
                }

                if ($node->getExpandableDetailSchema() !== []) {
                    $nextPrefix = $this->joinPath($prefix, $node->getName()).'.*';
                    $this->walkSecurityPaths($node->getExpandableDetailSchema(), $nextPrefix, $predicate, $paths);
                }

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

    private function nodePassesFeatureFlag(NodeContract $node, FeatureFlagGate $gate, mixed $scope): bool
    {
        if (! method_exists($node, 'getFeatureFlag')) {
            return true;
        }

        $flag = $node->getFeatureFlag();
        if ($flag === null || $flag === []) {
            return true;
        }

        $negated = method_exists($node, 'isFeatureFlagNegated') && $node->isFeatureFlagNegated() === true;

        return $gate->allows($flag, $negated, $scope);
    }

    private function blockPassesFeatureFlag(BlockContract $block, FeatureFlagGate $gate, mixed $scope): bool
    {
        if (! method_exists($block, 'getFeatureFlag')) {
            return true;
        }

        $flag = $block->getFeatureFlag();
        if ($flag === null || $flag === []) {
            return true;
        }

        $negated = method_exists($block, 'isFeatureFlagNegated') && $block->isFeatureFlagNegated() === true;

        return $gate->allows($flag, $negated, $scope);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function serializeBotDetection(
        AbstractForm $form,
        FormConfig $config,
        ?Request $request,
        string $routePrefix,
        string $formId,
        int|string|null $tenantId,
        string $idempotencyKey,
        int $ttlSeconds,
        string $endpoint,
    ): ?array {
        if ($request === null || $config->isBotDetectionDisabled() || ! $this->container->bound(BotDetectionGuard::class)) {
            return null;
        }

        $guard = $this->container->make(BotDetectionGuard::class);
        $stack = $guard->resolveStackForConfig($config);

        if (! $stack instanceof BotDetectionStack) {
            return null;
        }

        $user = $request->user();
        $context = new BotDetectionContext(
            formKey: $formId,
            formClass: $form::class,
            endpoint: $endpoint,
            expectedAction: null,
            tenantId: $tenantId,
            user: $user instanceof Authenticatable ? $user : null,
            request: $request,
            contextFingerprint: hash('sha256', $idempotencyKey),
            contextTtlSeconds: max(1, $ttlSeconds),
        );

        return $guard->serializeClientConfig(
            stack: $stack,
            context: $context,
            verifyEndpoint: $this->routeUrl($routePrefix, "{$formId}/bot/verify"),
        );
    }

    /**
     * @param  list<string>  $sensitivePaths
     * @return array<string, mixed>
     */
    private function serializeSessionSchema(
        FormConfig $config,
        string $routePrefix,
        string $formId,
        Request $request,
        ?string $authHash,
        array $sensitivePaths,
    ): array {
        $lifetimeMinutes = $this->readConfigPositiveInt('session.lifetime', 120);
        $idleTimeoutSeconds = $lifetimeMinutes * 60;
        $idleWarningSeconds = $this->readConfigPositiveInt('form-builder.session_recovery.idle_warning_seconds', 120);
        $reauthMode = $this->readConfigString('form-builder.session_recovery.reauth_mode', 'popup');
        if (! in_array($reauthMode, ['popup', 'modal', 'redirect', 'none'], true)) {
            $reauthMode = 'popup';
        }

        return [
            'expiresAt' => $request->hasSession()
                ? CarbonImmutable::now('UTC')->addMinutes($lifetimeMinutes)->toIso8601ZuluString()
                : null,
            'idleWarningSeconds' => min($idleWarningSeconds, $idleTimeoutSeconds),
            'idleTimeoutSeconds' => $idleTimeoutSeconds,
            'keepaliveEndpoint' => $this->routeUrl($routePrefix, "{$formId}/session/keepalive"),
            'csrfEndpoint' => $this->routeUrl($routePrefix, "{$formId}/session/csrf"),
            'reauthMode' => $reauthMode,
            'reauthStartUrl' => $this->routeUrl($routePrefix, 'reauth/start'),
            'authHash' => $authHash,
            'guest' => $request->user() === null,
            'draftsEnabled' => $config->draftsEnabled(),
            'sensitivePaths' => $sensitivePaths,
        ];
    }

    /**
     * @return array{
     *     drivers: list<string>,
     *     honeypot: array{fieldName: string, tokenField: string, token: string}|null,
     *     captcha: array{provider: string, siteKey: string, version?: 'v2'|'v3', action?: string}|null
     * }|null
     */
    private function serializeSpamConfig(string $formId, FormConfig $config): ?array
    {
        if (! $this->container->bound(SpamGuard::class)) {
            return null;
        }

        $guard = $this->container->make(SpamGuard::class);
        $drivers = $guard->resolveEffectiveDrivers($config);

        if ($drivers === []) {
            return null;
        }

        return $guard->serializeClientConfig(
            formKey: $formId,
            drivers: $drivers,
            overrides: $config->getSpamOverrides(),
        );
    }

    private function isTelemetryEnabledForForm(FormConfig $config): bool
    {
        $formOverride = $config->getTelemetryEnabledOverride();
        $driverName = $config->getTelemetryDriver();
        $globalDriver = $this->readConfigString('form-builder.telemetry.driver', 'null');
        $effectiveDriver = ($driverName !== null && $driverName !== '') ? $driverName : $globalDriver;

        return $formOverride ?? ($effectiveDriver !== 'null');
    }

    private function readConfigString(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }

    private function resolveLocale(): string
    {
        if ($this->container instanceof Application) {
            return $this->container->getLocale();
        }

        return $this->readConfigString('app.locale', 'en');
    }

    /**
     * @param  list<string>  $repeaterFramePrefixes
     * @param  array<string, bool>  $fieldEditability
     * @return array{endpoint: string, trigger: string, buttonLabel: string, mapsTo: list<string>, dependsOn: list<string>, overwriteDirty: bool, debounceMs: int, minChars: int}|null
     */
    private function serializeFieldLookup(
        FieldContract $node,
        bool $fieldCanEdit,
        string $trackingPath,
        string $formId,
        string $routePrefix,
        array $repeaterFramePrefixes,
        array $fieldEditability,
    ): ?array {
        if (! $node instanceof AbstractField || ! $fieldCanEdit) {
            return null;
        }

        $lookup = $node->getLookup();
        if ($lookup === null) {
            return null;
        }

        $capability = CapabilityAllowlistCollector::resolveLookupCapability($node, $repeaterFramePrefixes, $fieldEditability);
        if ($capability === null) {
            return null;
        }

        $rawButtonLabel = $lookup['buttonLabel'];
        $buttonLabel = $rawButtonLabel !== null && $rawButtonLabel !== ''
            ? $this->resolveFieldLocalizedString($node, $rawButtonLabel)
            : 'Lookup';

        return [
            'endpoint' => $this->routeUrl($routePrefix, "{$formId}/fields/{$trackingPath}/lookup"),
            'trigger' => $lookup['trigger']->value,
            'buttonLabel' => $buttonLabel,
            'mapsTo' => $capability['mapsTo'],
            'dependsOn' => $lookup['dependsOn'],
            'overwriteDirty' => $lookup['overwriteDirty'],
            'debounceMs' => $lookup['debounceMs'],
            'minChars' => $lookup['minChars'],
        ];
    }

    /**
     * @return array{formId: string, endpoint: string, schemaToken: string, buttonLabel: string, modalTitle: string, prefillField: string|null, modalSize: string, modalMode: string}|null
     */
    private function serializeCreateOptionForm(
        FieldContract $node,
        bool $fieldCanEdit,
        string $trackingPath,
        string $formId,
        string $routePrefix,
        string $ownerKey,
        int|string|null $tenantId,
        int $issuedAt,
        int $ttlMinutes,
    ): ?array {
        if (! $node instanceof AbstractOptionField || ! $fieldCanEdit) {
            return null;
        }

        $createConfig = $node->getCreateOptionForm();
        if ($createConfig === null) {
            return null;
        }

        $childFormClass = $createConfig['formClass'];
        $childForm = $this->container->make($childFormClass);
        if (! $childForm instanceof AbstractForm) {
            throw new InvalidArgumentException("Create option form [{$childFormClass}] must extend ".AbstractForm::class.'.');
        }

        $childFormId = $childForm->id();
        $childVersion = $this->resolveChildFormVersion($childForm, $tenantId);

        $schemaToken = ContextSigner::issue(new ContextTokenPayload(
            v: 1,
            purpose: 'schema_load',
            formClass: $childFormClass,
            formId: $childFormId,
            version: $childVersion,
            subjectType: null,
            subjectId: null,
            tenantId: $tenantId,
            ownerKey: $ownerKey,
            idempotencyKey: (string) Str::uuid(),
            optimisticLockHash: null,
            allowedProviders: [],
            allowedUploads: [],
            issuedAt: $issuedAt,
            expiresAt: $issuedAt + ($ttlMinutes * 60),
            meta: [
                'createOptionForm' => true,
                'parentFormId' => $formId,
                'parentFieldPath' => $trackingPath,
            ],
        ));

        $rawButtonLabel = $createConfig['buttonLabel'];
        $buttonLabel = $rawButtonLabel !== null && $rawButtonLabel !== ''
            ? $this->resolveFieldLocalizedString($node, $rawButtonLabel)
            : '+ Create new';

        $rawModalTitle = $createConfig['modalTitle'];
        $modalTitle = $rawModalTitle !== null && $rawModalTitle !== ''
            ? $this->resolveFieldLocalizedString($node, $rawModalTitle)
            : 'Create new';

        $modalSize = $createConfig['modalSize'] ?? $childForm->getConfig()->getModal()['size'];
        $modalMode = $createConfig['modalMode'] ?? 'modal';

        return [
            'formId' => $childFormId,
            'endpoint' => $this->routeUrl($routePrefix, "{$childFormId}/schema"),
            'schemaToken' => $schemaToken,
            'buttonLabel' => $buttonLabel,
            'modalTitle' => $modalTitle,
            'prefillField' => $createConfig['prefillField'],
            'modalSize' => $modalSize,
            'modalMode' => $modalMode,
        ];
    }

    /**
     * Prune Step jump rules targeting steps omitted from the serialized schema (e.g. canSee(false)).
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return list<array<string, mixed>>
     */
    private function pruneStepJumpTargets(array $nodes): array
    {
        /** @var array<string, true> $visibleStepNames */
        $visibleStepNames = [];
        $this->collectSerializedStepNames($nodes, $visibleStepNames);

        if ($visibleStepNames === []) {
            return $nodes;
        }

        return $this->filterSerializedStepJumpRules($nodes, $visibleStepNames);
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  array<string, true>  $visibleStepNames
     */
    private function collectSerializedStepNames(array $nodes, array &$visibleStepNames): void
    {
        foreach ($nodes as $node) {
            if (($node['nodeType'] ?? null) !== 'container') {
                continue;
            }

            $component = $node['component'] ?? null;
            if ($component === 'repeater' || $component === 'table_repeater' || $component === 'block_builder') {
                continue;
            }

            if ($component === 'step') {
                $name = $node['name'] ?? null;
                if (is_string($name) && $name !== '') {
                    $visibleStepNames[$name] = true;
                }

                continue;
            }

            $children = $node['children'] ?? null;
            if (is_array($children)) {
                /** @var list<array<string, mixed>> $children */
                $this->collectSerializedStepNames($children, $visibleStepNames);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  array<string, true>  $visibleStepNames
     * @return list<array<string, mixed>>
     */
    private function filterSerializedStepJumpRules(array $nodes, array $visibleStepNames): array
    {
        $filtered = [];

        foreach ($nodes as $node) {
            if (($node['nodeType'] ?? null) === 'container') {
                $component = $node['component'] ?? null;

                if ($component === 'step') {
                    if (
                        isset($node['props'])
                        && is_array($node['props'])
                        && isset($node['props']['jumpRules'])
                        && is_array($node['props']['jumpRules'])
                    ) {
                        $keptRules = [];
                        foreach ($node['props']['jumpRules'] as $rule) {
                            if (! is_array($rule)) {
                                continue;
                            }

                            $ruleType = $rule['type'] ?? null;
                            if ($ruleType === 'end_early') {
                                $keptRules[] = $rule;

                                continue;
                            }

                            if ($ruleType === 'jump') {
                                $target = $rule['target'] ?? null;
                                if (is_string($target) && isset($visibleStepNames[$target])) {
                                    $keptRules[] = $rule;
                                }
                            }
                        }

                        $node['props']['jumpRules'] = $keptRules;
                    }
                } elseif (
                    $component !== 'repeater'
                    && $component !== 'table_repeater'
                    && $component !== 'block_builder'
                    && isset($node['children'])
                    && is_array($node['children'])
                ) {
                    /** @var list<array<string, mixed>> $children */
                    $children = $node['children'];
                    $node['children'] = $this->filterSerializedStepJumpRules($children, $visibleStepNames);
                }
            }

            $filtered[] = $node;
        }

        return $filtered;
    }

    private function resolveFieldLocalizedString(AbstractField $field, string $value): string
    {
        if (! $field->shouldTranslateLabel() || $value === '' || ! $this->container->bound('translator')) {
            return $value;
        }

        $translator = $this->container->make('translator');
        $translated = $translator->get($value, [], $field->getLocale());

        return is_string($translated) ? $translated : $value;
    }

    private function resolveEngineVersion(): int
    {
        if (! $this->container->bound('config')) {
            return Engine::VERSION;
        }

        $raw = $this->container->make('config')->get('form-builder.logic.engine_version', Engine::VERSION);

        return is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : Engine::VERSION);
    }

    private function parseFormulaExpression(string $expression, bool $allowServerOnly = false, bool $inRowScope = false): FormulaAst
    {
        $parser = $this->resolveFormulaParser();
        if ($this->resolveEngineVersion() >= 2) {
            $registry = $this->container->bound(FunctionRegistry::class)
                ? $this->container->make(FunctionRegistry::class)
                : null;

            return $parser->parseV2(
                expression: $expression,
                registry: $registry,
                allowServerOnly: $allowServerOnly,
                inRowScope: $inRowScope,
            );
        }

        return $parser->parse($expression);
    }

    private function resolveFormulaParser(): FormulaParser
    {
        if ($this->formulaParser !== null) {
            return $this->formulaParser;
        }

        if ($this->container->bound(FormulaParser::class)) {
            return $this->container->make(FormulaParser::class);
        }

        return new FormulaParser;
    }

    /**
     * Resolve a child create-option form's version without eagerly invoking schema() on the PHP driver.
     */
    private function resolveChildFormVersion(AbstractForm $childForm, int|string|null $tenantId): int
    {
        $driverOverride = $childForm->getConfig()->getSchemaDriver();
        $defaultDriver = $this->readConfigString('form-builder.schema.driver', 'php');
        $effectiveDriver = ($driverOverride !== null && $driverOverride !== '') ? $driverOverride : $defaultDriver;

        if ($effectiveDriver !== 'php' && $this->container->bound(SchemaDefinitionResolver::class)) {
            return $this->container->make(SchemaDefinitionResolver::class)->resolve(
                form: $childForm,
                tenantId: $tenantId,
                driverOverride: $driverOverride,
            )['version'];
        }

        return $childForm->version();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function resolveEffectiveRequest(?Request $request, array $context): ?Request
    {
        if ($request !== null) {
            return $request;
        }

        if (($context['request'] ?? null) instanceof Request) {
            return $context['request'];
        }

        if ($this->container->bound('request')) {
            return $this->container->make('request');
        }

        return null;
    }

    private function resolveTenantContext(): TenantContext
    {
        if ($this->container->bound(TenantContext::class)) {
            return $this->container->make(TenantContext::class);
        }

        return new TenantContext($this->container);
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

    /**
     * @return array{
     *     enabled: true,
     *     statusEndpoint: string,
     *     rescanEndpoint: string,
     *     pollInitialMs: int,
     *     pollMaxMs: int,
     *     timeoutSeconds: int,
     * }|null
     */
    private function serializeFileScanSchema(
        FileUpload $field,
        FormConfig $config,
        string $routePrefix,
        string $formId,
    ): ?array {
        $overrides = $field->getScanOverrides();
        $formScanConfig = $config->getFileScanningConfig();
        $enabled = array_key_exists('enabled', $overrides)
            ? (bool) $overrides['enabled']
            : ($formScanConfig !== null && $formScanConfig->enabled !== null
                ? $formScanConfig->enabled
                : $this->readConfigBool('form-builder.file_scanning.enabled', false));

        if (! $enabled) {
            return null;
        }

        return [
            'enabled' => true,
            'statusEndpoint' => $this->routeUrl($routePrefix, "{$formId}/uploads/temp/{token}/status"),
            'rescanEndpoint' => $this->routeUrl($routePrefix, "{$formId}/uploads/temp/{token}/rescan"),
            'pollInitialMs' => $this->readConfigPositiveInt('form-builder.uploads.status_poll.initial_ms', 1000),
            'pollMaxMs' => $this->readConfigPositiveInt('form-builder.uploads.status_poll.max_ms', 5000),
            'timeoutSeconds' => $this->readConfigPositiveInt('form-builder.uploads.status_poll.timeout_seconds', 300),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveBranding(AbstractForm $form, int|string|null $tenantId): ?array
    {
        $resolver = null;
        if ($this->container->bound(BrandingResolverContract::class)) {
            $resolver = $this->container->make(BrandingResolverContract::class);
        } elseif ($this->container->bound(BrandingResolver::class)) {
            $resolver = $this->container->make(BrandingResolver::class);
        }

        if (! $resolver instanceof BrandingResolverContract) {
            return null;
        }

        return $resolver->resolve($form, $tenantId);
    }

    /**
     * @return array{
     *     enabled: true,
     *     blankUrl: string|null,
     *     public: bool,
     * }|null
     */
    private function serializeBlankPrintSchema(
        AbstractForm $form,
        FormConfig $config,
        int $expiresAt,
        int|string|null $tenantId,
        string $locale,
    ): ?array {
        if (! $config->isBlankPrintable()) {
            return null;
        }

        $isPublic = $config->isBlankPrintablePublic();
        $blankUrl = null;

        if (
            $this->readConfigBool('form-builder.print.blank.enabled', true)
            && $this->container->bound('router')
            && $this->container->bound('url')
            && $this->container->make('router')->has('form-builder.print.blank')
        ) {
            $safeLocale = null;
            if ($locale !== '') {
                try {
                    $safeLocale = LangFilesTranslationStore::assertValidLocale(str_replace('_', '-', $locale));
                } catch (InvalidArgumentException) {
                    $safeLocale = null;
                }
            }

            try {
                $renderer = $this->container->bound(BlankPrintRenderer::class)
                    ? $this->container->make(BlankPrintRenderer::class)
                    : new BlankPrintRenderer(serializer: $this, container: $this->container);

                $blankUrl = $renderer->signedUrl(
                    form: $form,
                    expires: CarbonImmutable::createFromTimestampUTC($expiresAt),
                    format: 'html',
                    guest: $isPublic,
                    locale: $safeLocale,
                    tenantId: $tenantId,
                );
            } catch (Throwable) {
                $blankUrl = null;
            }
        }

        return [
            'enabled' => true,
            'blankUrl' => $blankUrl,
            'public' => $isPublic,
        ];
    }

    /**
     * Serialize respondent locale metadata matching resources/js/types/ux.ts `I18nSchema`.
     *
     * @return array{
     *     locale: string,
     *     dir: 'ltr'|'rtl',
     *     available: list<array{code: string, endonym: string}>,
     *     switcher: bool,
     *     endpoint: string,
     * }|null
     */
    private function serializeI18nSchema(
        FormConfig $config,
        ?Request $request,
        string $routePrefix,
        string $formId,
        string $engineLocale,
    ): ?array {
        $configuredLocales = $config->getAvailableLocales();
        if ($configuredLocales === []) {
            return null;
        }

        $validatedLocales = [];
        foreach ($configuredLocales as $candidate) {
            try {
                $safe = LangFilesTranslationStore::assertValidLocale(str_replace('_', '-', $candidate));
                if (! in_array($safe, $validatedLocales, true)) {
                    $validatedLocales[] = $safe;
                }
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        if ($validatedLocales === []) {
            return null;
        }

        $activeLocale = null;
        if ($request !== null && $request->hasSession()) {
            $sessionLocale = $request->session()->get('form_builder.locale');
            if (is_string($sessionLocale) && in_array($sessionLocale, $validatedLocales, true)) {
                $activeLocale = $sessionLocale;
            }
        }

        $normalizedEngineLocale = str_replace('_', '-', $engineLocale);
        if ($activeLocale === null && $normalizedEngineLocale !== '' && in_array($normalizedEngineLocale, $validatedLocales, true)) {
            $activeLocale = $normalizedEngineLocale;
        }

        $activeLocale ??= $validatedLocales[0];
        $dir = (new TranslationOverlayBuilder(container: $this->container))->isRtl($activeLocale) ? 'rtl' : 'ltr';

        $available = array_map(
            static fn (string $code): array => [
                'code' => $code,
                'endonym' => self::resolveLocaleEndonym($code),
            ],
            $validatedLocales,
        );

        return [
            'locale' => $activeLocale,
            'dir' => $dir,
            'available' => $available,
            'switcher' => count($available) > 1,
            'endpoint' => $this->routeUrl($routePrefix, "{$formId}/i18n/{locale}"),
        ];
    }

    private static function resolveLocaleEndonym(string $code): string
    {
        $normalized = strtolower(str_replace('_', '-', trim($code)));
        $base = explode('-', $normalized)[0];

        return match ($normalized) {
            'zh-hans', 'zh-cn', 'zh-sg' => '简体中文',
            'zh-hant', 'zh-tw', 'zh-hk' => '繁體中文',
            'pt-br' => 'Português (Brasil)',
            default => match ($base) {
                'ar' => 'العربية',
                'de' => 'Deutsch',
                'en' => 'English',
                'es' => 'Español',
                'fa' => 'فارسی',
                'fr' => 'Français',
                'he' => 'עברית',
                'hi' => 'हिन्दी',
                'it' => 'Italiano',
                'ja' => '日本語',
                'ko' => '한국어',
                'nl' => 'Nederlands',
                'pl' => 'Polski',
                'pt' => 'Português',
                'ru' => 'Русский',
                'sv' => 'Svenska',
                'tr' => 'Türkçe',
                'uk' => 'Українська',
                'ur' => 'اردو',
                'zh' => '中文',
                default => $code,
            },
        };
    }

    /**
     * Serialize additive opt-in Wave 4F AI metadata (`suggest` / `extract`) without leaking
     * server-only instructions or target field specs.
     *
     * @return array<string, mixed>|null
     */
    private function serializeFieldAi(
        FieldContract $node,
        AbstractForm $form,
        bool $fieldCanEdit,
        string $trackingPath,
        string $formId,
        string $routePrefix,
        int|string|null $tenantId,
    ): ?array {
        if (! $fieldCanEdit) {
            return null;
        }

        $rawSuggest = $node instanceof AbstractOptionField ? $node->getAiSuggestConfig() : null;
        $rawExtract = $node instanceof FileUpload ? $node->getAiExtractConfig() : null;
        if ($rawSuggest === null && $rawExtract === null) {
            return null;
        }

        $tenantKey = $tenantId !== null ? (string) $tenantId : null;
        $allowed = $this->container->bound(AiAccessGate::class)
            ? $this->container->make(AiAccessGate::class)->isAllowed($tenantKey, $form)
            : ($this->readConfigBool('form-builder.ai.enabled', false) && $form->getConfig()->isAiEnabled() !== false);

        if (! $allowed) {
            return null;
        }

        /** @var array<string, mixed> $ai */
        $ai = [];

        if ($rawSuggest !== null) {
            $sources = $rawSuggest['sourcePaths'];
            $ai['suggest'] = [
                'endpoint' => $this->routeUrl($routePrefix, "{$formId}/fields/".rawurlencode($trackingPath).'/ai/classify'),
                'source' => count($sources) === 1 ? $sources[0] : $sources,
                'trigger' => AiTrigger::ActionButton->value,
                'minConfidence' => $rawSuggest['minConfidence'] ?? $this->readConfigFloat('form-builder.ai.classification.min_confidence', 0.5),
                'maxSuggestions' => $rawSuggest['maxSuggestions'] ?? $this->readConfigPositiveInt('form-builder.ai.classification.max_suggestions', 3),
            ];
        }

        if ($rawExtract !== null) {
            $extract = [
                'consentRequired' => $rawExtract['consentRequired'] ?? $this->readConfigBool('form-builder.ai.extraction.require_consent', true),
                'maxBytes' => $rawExtract['maxBytes'] ?? $this->readConfigPositiveInt('form-builder.ai.extraction.max_bytes', 10 * 1024 * 1024),
                'mimes' => $rawExtract['mimes'] ?? $this->readConfigStringList(
                    'form-builder.ai.extraction.mimes',
                    ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'],
                ),
            ];

            if ($rawExtract['disclosureText'] !== null) {
                $extract['disclosureText'] = $rawExtract['disclosureText'];
            }
            if ($rawExtract['noticeUrl'] !== null) {
                $extract['noticeUrl'] = $rawExtract['noticeUrl'];
            }
            if ($rawExtract['providerName'] !== null) {
                $extract['providerName'] = $rawExtract['providerName'];
            }

            $ai['extract'] = $extract;
        }

        return $ai;
    }

    private function readConfigFloat(string $key, float $default): float
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_numeric($value) && is_finite((float) $value)
            ? (float) $value
            : $default;
    }

    /**
     * @param  list<string>  $default
     * @return list<string>
     */
    private function readConfigStringList(string $key, array $default): array
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);
        if (! is_array($value)) {
            return $default;
        }

        $list = [];
        foreach ($value as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $list[] = trim($entry);
            }
        }

        return $list !== [] ? $list : $default;
    }

    private function readConfigPositiveInt(string $key, int $default): int
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_int($value) && $value > 0
            ? $value
            : (is_numeric($value) && (int) $value > 0 ? (int) $value : $default);
    }

    /**
     * Collect visible ServerConditionDefinition instances declared on form config or visible nodes.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return array<string, ServerConditionDefinition>
     */
    private function collectVisibleServerConditions(FormConfig $config, array $nodes, array $authContext): array
    {
        /** @var array<string, ServerConditionDefinition> $definitions */
        $definitions = [];
        /** @var array<string, true> $visiblePaths */
        $visiblePaths = [];

        $walk = function (array $items, bool $ancestorCanSee, ?string $prefix) use (&$walk, $authContext, &$definitions, &$visiblePaths): void {
            foreach ($items as $node) {
                $canSee = $ancestorCanSee && CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext);
                if (! $canSee) {
                    continue;
                }

                if ($node instanceof BlockBuilder) {
                    $containerPath = $this->joinPath($prefix, $node->getName());
                    $visiblePaths[$containerPath] = true;
                    $this->extractNodeServerConditions($node, $definitions);
                    foreach ($node->getBlocks() as $block) {
                        $walk(
                            $block->getSchema(),
                            $block->canBeSeen($authContext),
                            "{$containerPath}.{$block->getType()}.{$node->getDataKey()}",
                        );
                    }

                    continue;
                }

                if ($node instanceof Repeater) {
                    $containerPath = $this->joinPath($prefix, $node->getName());
                    $visiblePaths[$containerPath] = true;
                    $this->extractNodeServerConditions($node, $definitions);
                    $walk([...$node->getChildren(), ...$node->getPivotSchema()], true, $containerPath);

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
                    $this->extractNodeServerConditions($node, $definitions);
                    $walk($node->getChildren(), true, $nextPrefix);

                    continue;
                }

                if ($node instanceof AbstractField || $node instanceof AbstractDisplayElement) {
                    $path = $this->joinPath($prefix, $node->getName());
                    if ($path !== '') {
                        $visiblePaths[$path] = true;
                    }
                    foreach ($node->getServerConditions() as $def) {
                        $definitions[$def->key] = $def;
                    }
                }
            }
        };

        $walk($nodes, true, null);

        foreach ($config->getServerConditions() as $key => $def) {
            if ($def->targetPath !== null && ! $this->isServerConditionTargetVisible($def->targetPath, $visiblePaths)) {
                continue;
            }
            $resolvedKey = $key !== '' ? $key : $def->key;
            if (! array_key_exists($resolvedKey, $definitions)) {
                $definitions[$resolvedKey] = $def;
            }
        }

        return $definitions;
    }

    /**
     * Evaluate initial server conditions (both unscoped and repeater-scoped) for schema hydration.
     *
     * @param  array<string, ServerConditionDefinition>  $definitions
     * @param  array<string, mixed>  $initialValues
     * @param  array{context: array<string, mixed>, user: array<string, mixed>, perRequest?: array<string, list<string>>}|null  $resolvedVariables
     * @return array<string, array{dependsOn: list<string>, debounceMs: int, pending: string, scope: string|null, value?: bool, values?: array<string, bool>|stdClass}>
     */
    private function evaluateInitialServerConditions(
        string $formId,
        array $definitions,
        array $initialValues,
        ?array $resolvedVariables,
        ?Request $request,
        ?Model $subject,
        int|string|null $tenantId,
        string $ownerKey,
    ): array {
        $evaluator = $this->container->bound(ServerConditionEvaluator::class)
            ? $this->container->make(ServerConditionEvaluator::class)
            : new ServerConditionEvaluator(container: $this->container);
        $rawUser = $request?->user();
        $viewer = $rawUser instanceof Authenticatable ? $rawUser : null;
        $guestKey = $viewer === null ? $ownerKey : null;

        /** @var array<string, mixed> $contextVars */
        $contextVars = $resolvedVariables['context'] ?? [];
        /** @var array<string, mixed> $userVars */
        $userVars = $resolvedVariables['user'] ?? ['authenticated' => $viewer !== null];
        if (! array_key_exists('authenticated', $userVars)) {
            $userVars['authenticated'] = $viewer !== null;
        }
        $variables = ['context' => $contextVars, 'user' => $userVars];

        /** @var array<string, array{dependsOn: list<string>, debounceMs: int, pending: string, scope: string|null, value?: bool, values?: array<string, bool>}> $specs */
        $specs = [];

        foreach ($definitions as $condKey => $definition) {
            if ($definition->scope !== null) {
                $scopeBase = rtrim(str_replace('.*', '', $definition->scope), '.');
                $rows = $scopeBase !== '' ? PathResolver::get($initialValues, $scopeBase) : null;
                /** @var array<string, bool> $scopedValues */
                $scopedValues = [];

                if (is_array($rows)) {
                    foreach ($rows as $index => $row) {
                        if (! is_int($index) || ! is_array($row)) {
                            continue;
                        }

                        $rowScope = "{$scopeBase}.{$index}";
                        /** @var array<string, mixed> $rowData */
                        $rowData = $row;
                        $extracted = $this->extractServerConditionInputs(
                            definition: $definition,
                            values: $initialValues,
                            variables: $variables,
                            scope: $rowScope,
                            row: $rowData,
                        );

                        $scopedValues[$rowScope] = $evaluator->evaluate(
                            formKey: $formId,
                            definition: $definition,
                            declaredValues: $extracted['declaredValues'],
                            scope: $rowScope,
                            scopeRow: $extracted['scopeRow'],
                            user: $viewer,
                            tenantId: $tenantId,
                            subject: $subject,
                            variables: $variables,
                            guestKey: $guestKey,
                            bypassCache: false,
                        );
                    }
                }

                $specs[$condKey] = $definition->toSchemaArray(values: $scopedValues);

                continue;
            }

            $extracted = $this->extractServerConditionInputs(
                definition: $definition,
                values: $initialValues,
                variables: $variables,
                scope: null,
                row: null,
            );

            $value = $evaluator->evaluate(
                formKey: $formId,
                definition: $definition,
                declaredValues: $extracted['declaredValues'],
                scope: null,
                scopeRow: null,
                user: $viewer,
                tenantId: $tenantId,
                subject: $subject,
                variables: $variables,
                guestKey: $guestKey,
                bypassCache: false,
            );

            $specs[$condKey] = $definition->toSchemaArray(value: $value);
        }

        return $specs;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array{context: array<string, mixed>, user: array<string, mixed>}  $variables
     * @param  array<string, mixed>|null  $row
     * @return array{declaredValues: array<string, mixed>, scopeRow: array<string, mixed>|null}
     */
    private function extractServerConditionInputs(
        ServerConditionDefinition $definition,
        array $values,
        array $variables,
        ?string $scope,
        ?array $row,
    ): array {
        /** @var array<string, mixed> $declared */
        $declared = [];
        /** @var array<string, mixed> $scopeRow */
        $scopeRow = [];

        foreach ($definition->dependsOn as $dep) {
            if (str_starts_with($dep, '$context.')) {
                $declared[$dep] = PathResolver::get($variables['context'], substr($dep, 9));

                continue;
            }

            if (str_starts_with($dep, '$user.')) {
                $declared[$dep] = PathResolver::get($variables['user'], substr($dep, 6));

                continue;
            }

            if (str_starts_with($dep, '$.') && $scope !== null) {
                $relPath = substr($dep, 2);
                $raw = $row !== null
                    ? PathResolver::get($row, $relPath)
                    : PathResolver::get($values, "{$scope}.{$relPath}");
                $normalized = Values::normalize($raw);
                $declared[$dep] = $normalized;
                $scopeRow[$relPath] = $normalized;

                continue;
            }

            $declared[$dep] = Values::normalize(PathResolver::get($values, $dep));
        }

        return [
            'declaredValues' => $declared,
            'scopeRow' => $scopeRow !== [] ? $scopeRow : null,
        ];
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
     * @param  array<string, ServerConditionDefinition>  $definitions
     */
    private function extractNodeServerConditions(object $node, array &$definitions): void
    {
        if (! method_exists($node, 'getServerConditions')) {
            return;
        }

        $nodeDefs = $node->getServerConditions();
        if (! is_array($nodeDefs)) {
            return;
        }

        foreach ($nodeDefs as $def) {
            if ($def instanceof ServerConditionDefinition) {
                $definitions[$def->key] = $def;
            }
        }
    }

    /**
     * Build a template-path dependency graph for visibility conditions and Calculated fields.
     *
     * @param  list<NodeContract>  $nodes
     * @return array<string, list<string>>
     */
    private function collectEvaluationDependencies(array $nodes): array
    {
        $graph = [];

        $walk = static function (array $items, ?string $prefix, bool $inRowScope) use (&$walk, &$graph): void {
            foreach ($items as $node) {
                if ($node instanceof Repeater) {
                    $repeaterPath = $prefix !== null && $prefix !== '' ? "{$prefix}.{$node->getName()}" : $node->getName();
                    $walk([...$node->getChildren(), ...$node->getPivotSchema()], "{$repeaterPath}.*", true);

                    continue;
                }

                if ($node instanceof ContainerContract) {
                    $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                    $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                        ? ($prefix !== null && $prefix !== '' ? "{$prefix}.{$groupPrefix}" : $groupPrefix)
                        : $prefix;
                    $walk($node->getChildren(), $nextPrefix, $inRowScope);

                    continue;
                }

                if ($node instanceof AbstractField || $node instanceof AbstractDisplayElement) {
                    $path = $prefix !== null && $prefix !== '' ? "{$prefix}.{$node->getName()}" : $node->getName();
                    $deps = [];

                    $vis = $node->getVisibleCondition();
                    if ($vis instanceof Condition) {
                        $deps = [...$deps, ...$vis->getDependencies()];
                    }

                    if ($node instanceof Calculated) {
                        $deps = [...$deps, ...$node->getDependsOn($inRowScope)];
                    }

                    if ($deps !== []) {
                        $graph[$path] = array_values(array_unique($deps));
                    }
                }
            }
        };

        $walk($nodes, null, false);

        return $graph;
    }

    private function readConfigBool(string $key, bool $default): bool
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_bool($value) ? $value : $default;
    }

    /**
     * @return array{ownerKey: string, linkId: string, singleUse: bool, expiresAt: int, guestContext: array<string, mixed>}|null
     */
    private function resolveGuestLinkAttribute(?Request $request): ?array
    {
        if ($request === null) {
            return null;
        }

        $raw = $request->attributes->get(ContextSigner::GUEST_LINK_ATTRIBUTE);
        if (
            ! is_array($raw)
            || ! isset($raw['ownerKey'], $raw['linkId'], $raw['expiresAt'])
            || ! is_string($raw['ownerKey'])
            || ! is_string($raw['linkId'])
            || ! is_int($raw['expiresAt'])
        ) {
            return null;
        }

        /** @var array<string, mixed> $guestContext */
        $guestContext = [];
        if (isset($raw['guestContext']) && is_array($raw['guestContext'])) {
            foreach ($raw['guestContext'] as $k => $v) {
                if (is_string($k)) {
                    $guestContext[$k] = $v;
                }
            }
        }

        return [
            'ownerKey' => $raw['ownerKey'],
            'linkId' => $raw['linkId'],
            'singleUse' => ($raw['singleUse'] ?? false) === true,
            'expiresAt' => $raw['expiresAt'],
            'guestContext' => $guestContext,
        ];
    }

    /**
     * Validate a server-supplied owner key override for stateless cookieless embed rendering.
     */
    private function validateOwnerKeyOverride(string $override): string
    {
        if (! str_starts_with($override, ContextSigner::EMBED_OWNER_PREFIX)) {
            throw new InvalidArgumentException('SchemaSerializer ownerKeyOverride must start with the embed: prefix.');
        }

        $suffix = substr($override, strlen(ContextSigner::EMBED_OWNER_PREFIX));
        if ($suffix === '' || preg_match('/\A[A-Za-z0-9:_-]{1,128}\z/', $suffix) !== 1) {
            throw new InvalidArgumentException('SchemaSerializer ownerKeyOverride contains an invalid identifier.');
        }

        return $override;
    }

    /**
     * @return array{id: string, draftId: string, stage: string|null, fromOwnerKey: string, subjectId: string|null}|null
     */
    private function resolveHandoffAttribute(?Request $request): ?array
    {
        if ($request === null) {
            return null;
        }

        $raw = $request->attributes->get(DraftHandoffController::HANDOFF_ATTRIBUTE);
        if (
            ! is_array($raw)
            || ! isset($raw['id'], $raw['draftId'], $raw['fromOwnerKey'])
            || ! is_string($raw['id'])
            || ! is_string($raw['draftId'])
            || ! is_string($raw['fromOwnerKey'])
        ) {
            return null;
        }

        $stage = isset($raw['stage']) && is_string($raw['stage']) && trim($raw['stage']) !== ''
            ? trim($raw['stage'])
            : null;
        $subjectId = isset($raw['subjectId']) && is_string($raw['subjectId']) && trim($raw['subjectId']) !== ''
            ? trim($raw['subjectId'])
            : null;

        return [
            'id' => $raw['id'],
            'draftId' => $raw['draftId'],
            'stage' => $stage,
            'fromOwnerKey' => $raw['fromOwnerKey'],
            'subjectId' => $subjectId,
        ];
    }

    /**
     * @param  array<string, mixed>  $serializedField
     */
    private function stripQuizSecrets(array &$serializedField): void
    {
        $forbiddenKeys = [
            'correct',
            'correctAnswer',
            'correct_answer',
            'penalty',
            'feedback',
            'explanation',
            'grader',
            'questionGrader',
            'answerKey',
            'scoreFormula',
        ];

        foreach ($forbiddenKeys as $key) {
            unset($serializedField[$key]);
        }

        if (isset($serializedField['props']) && is_array($serializedField['props'])) {
            foreach ($forbiddenKeys as $key) {
                unset($serializedField['props'][$key]);
            }
        }

        if (isset($serializedField['quiz']) && is_array($serializedField['quiz'])) {
            foreach ($forbiddenKeys as $key) {
                unset($serializedField['quiz'][$key]);
            }
        }

        if (isset($serializedField['options']) && is_array($serializedField['options'])) {
            foreach ($serializedField['options'] as $idx => $option) {
                if (! is_array($option)) {
                    continue;
                }
                unset($option['correct'], $option['penalty'], $option['feedback'], $option['explanation']);
                $serializedField['options'][$idx] = $option;
            }
        }
    }

    /**
     * Expand E09 companion `allowOther` and `npsFollowUp` fields into effective node lists idempotently.
     *
     * @param  list<NodeContract>  $nodes
     * @return list<NodeContract>
     */
    private function expandCompanionNodes(array $nodes, ?string $prefix = null): array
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
                $expandedChildren = $this->expandCompanionNodes($node->getChildren(), null);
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
                    ? $this->joinPath($prefix, $containerPrefix)
                    : $prefix;
                $expandedChildren = $this->expandCompanionNodes($node->getChildren(), $nextPrefix);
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
                            ? $this->joinPath($prefix, $node->getName())
                            : $node->getPath();
                        $isMulti = $node instanceof CheckboxGroup
                            || $node instanceof MultiSelect
                            || ($node instanceof TreeSelect && $node->isMultiple())
                            || ($node instanceof Combobox && $node->isMultiple());
                        $companion->visibleWhen(
                            $isMulti
                                ? Condition::contains($sourcePath, $spec['value'])
                                : Condition::equals($sourcePath, $spec['value']),
                        );
                    }
                    self::implicitOtherNodes()[$companion] = true;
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
     * @return WeakMap<NodeContract, true>
     */
    private static function implicitOtherNodes(): WeakMap
    {
        if (self::$implicitOtherNodes === null) {
            self::$implicitOtherNodes = new WeakMap;
        }

        return self::$implicitOtherNodes;
    }

    private function resolveActiveQuizAttempt(?Request $request, string $formId, int|string|null $tenantId): ?FormQuizAttempt
    {
        if ($request === null) {
            return null;
        }

        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload || $context->attemptId === null || $context->attemptId === '') {
            return null;
        }

        $normalizedTenant = TenantContext::normalize($tenantId ?? $context->tenantId);

        try {
            $query = FormQuizAttempt::query()
                ->whereKey($context->attemptId)
                ->where('form_key', $formId);
            if ($normalizedTenant !== null) {
                $query->where('tenant_id', $normalizedTenant);
            } else {
                $query->whereNull('tenant_id');
            }

            return $query->first();
        } catch (Throwable) {
            return null;
        }
    }
}
