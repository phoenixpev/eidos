<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Collaboration\DraftHandoffStore;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Drivers\Draft\DraftPayload;
use Eidos\Forms\Drivers\Draft\DraftRecord;
use Eidos\Forms\Events\DraftRestored;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class DraftController
{
    public function __construct(
        private readonly DraftManager $drafts,
        private readonly Container $container,
        private readonly ValidatorFactory $validatorFactory,
    ) {}

    public function index(Request $request, string $formKey): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        $driver = $this->resolveDriver($form);
        $key = $this->buildDraftKey($context);

        $summaries = $driver->list($key)
            ->map(static fn (DraftRecord $record): array => $record->toSummary())
            ->values()
            ->all();

        return new JsonResponse(['data' => $summaries], 200);
    }

    public function store(Request $request, string $formKey): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;

        if ($this->isResumeSessionSuperseded($request, $formKey, $context->tenantId)) {
            return $this->resumeSessionSupersededResponse();
        }

        $draftDriverName = $form->getConfig()->getDraftDriver();
        $draftIdRules = ['nullable', 'string', 'max:120'];
        if ($draftDriverName === 'database') {
            $draftIdRules[] = 'uuid';
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'draftId' => $draftIdRules,
            'label' => ['nullable', 'string', 'max:255'],
            'lastActiveStep' => ['nullable', 'string', 'max:120'],
            'values' => ['present', 'array'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $validated = $validator->validated();
        $draftId = isset($validated['draftId']) && is_string($validated['draftId']) && $validated['draftId'] !== ''
            ? $validated['draftId']
            : null;
        $label = isset($validated['label']) && is_string($validated['label']) ? $validated['label'] : null;
        $lastActiveStep = isset($validated['lastActiveStep']) && is_string($validated['lastActiveStep'])
            ? $validated['lastActiveStep']
            : null;

        /** @var array<string, mixed> $values */
        $values = [];
        if (isset($validated['values']) && is_array($validated['values'])) {
            foreach ($validated['values'] as $valKey => $val) {
                if (is_string($valKey)) {
                    $values[$valKey] = $val;
                }
            }
        }

        $driver = $this->resolveDriver($form);
        $key = $this->buildDraftKey($context);
        $existing = $draftId !== null ? $driver->find($key, $draftId) : null;
        $isNew = $existing === null;

        $withoutExcluded = PathResolver::forgetAtPaths($values, $form->getExcludedFromDraftPaths());
        $strippedValues = FieldEncryption::stripMarkers($withoutExcluded);
        /** @var array<string, mixed> $cleanValues */
        $cleanValues = [];
        if (is_array($strippedValues)) {
            foreach ($strippedValues as $valKey => $val) {
                if (is_string($valKey)) {
                    $cleanValues[$valKey] = $val;
                }
            }
        }

        $encryptionContext = FieldEncryption::scopeContext($key->scopeHash());
        $encryptedValues = FieldEncryption::encryptPayload($cleanValues, $form->getEncryptedPaths(), $encryptionContext);

        $record = $driver->save($key, new DraftPayload(
            payload: $encryptedValues,
            version: $form->version(),
            draftId: $draftId,
            label: $label,
            schemaHash: null,
            lastActiveStep: $lastActiveStep,
            expiresAt: CarbonImmutable::now('UTC')->addDays($form->getConfig()->getDraftTtlDays()),
        ));

        $handoffId = isset($context->meta['handoffId']) && is_string($context->meta['handoffId']) && trim($context->meta['handoffId']) !== ''
            ? trim($context->meta['handoffId'])
            : null;
        if ($handoffId !== null && $this->container->bound(DraftHandoffStore::class)) {
            try {
                $this->container->make(DraftHandoffStore::class)->markClaimed($handoffId, $context->tenantId);
            } catch (Throwable $exception) {
                try {
                    if ($this->container->bound('log')) {
                        Log::warning('Failed to mark draft handoff claimed on draft save.', [
                            'form_key' => $context->formId,
                            'exception' => $exception::class,
                        ]);
                    }
                } catch (Throwable) {
                    // Logging failures must never fail draft persistence.
                }
            }
        }

        $this->touchBoundResumeDraftActivity($request, $formKey, $context->tenantId, $record->id);

        return new JsonResponse(['draft' => $record->toApiArray($cleanValues)], $isNew ? 201 : 200);
    }

    public function show(Request $request, string $formKey, string $draftId): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        if ($this->isResumeSessionSuperseded($request, $formKey, $context->tenantId)) {
            return $this->resumeSessionSupersededResponse();
        }

        if ($form->getConfig()->getDraftDriver() === 'database' && ! Str::isUuid($draftId)) {
            return $this->notFoundResponse();
        }

        $driver = $this->resolveDriver($form);
        $key = $this->buildDraftKey($context);

        $record = $driver->find($key, $draftId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        $encryptionContext = FieldEncryption::scopeContext($key->scopeHash());
        $hydratedPayload = $form->hydrateDraftPayload($record->payload, $record->version, $encryptionContext);
        $serializer = $this->container->make(SchemaSerializer::class);
        $serializer->stripUnauthorizedValues($form, $hydratedPayload, $request);

        $this->dispatchEvent(new DraftRestored(
            formId: $context->formId,
            draftId: $record->id,
            ownerKey: $context->ownerKey,
            subjectId: $context->subjectId,
            fromVersion: $record->version,
            toVersion: $form->version(),
            tenantId: $context->tenantId,
        ));

        return new JsonResponse(['draft' => $record->toApiArray($hydratedPayload)], 200);
    }

    public function destroy(Request $request, string $formKey, string $draftId): Response
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        if ($this->isResumeSessionSuperseded($request, $formKey, $context->tenantId)) {
            return $this->resumeSessionSupersededResponse();
        }

        if ($form->getConfig()->getDraftDriver() === 'database' && ! Str::isUuid($draftId)) {
            return $this->notFoundResponse();
        }

        $driver = $this->resolveDriver($form);
        $key = $this->buildDraftKey($context);

        if ($driver->find($key, $draftId) === null) {
            return $this->notFoundResponse();
        }

        $driver->delete($key, $draftId);

        return new Response('', 204);
    }

    /**
     * @return array{0: ContextTokenPayload, 1: AbstractForm}|null
     */
    private function resolveContextAndForm(Request $request): ?array
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload) {
            return null;
        }

        $form = $request->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);
        if (! $form instanceof AbstractForm) {
            $resolved = $this->container->make($context->formClass);
            if (! $resolved instanceof AbstractForm) {
                return null;
            }

            $form = $resolved;
        }

        return [$context, $form];
    }

    private function resolveDriver(AbstractForm $form): DraftDriverContract
    {
        /** @var DraftDriverContract $driver */
        $driver = $this->drafts->driver($form->getConfig()->getDraftDriver());

        return $driver;
    }

    private function buildDraftKey(ContextTokenPayload $context): DraftKey
    {
        return new DraftKey(
            formKey: $context->formId,
            ownerKey: $context->ownerKey,
            subjectId: $context->subjectId,
            tenantId: $context->tenantId,
        );
    }

    private function dispatchEvent(object $event): void
    {
        if (! $this->container->bound('events')) {
            return;
        }

        $dispatcher = $this->container->make('events');
        $dispatcher->dispatch($event);
    }

    private function invalidContextResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => InvalidContextTokenException::ERROR_CODE,
            'message' => 'The form context token is invalid or has expired.',
        ], InvalidContextTokenException::STATUS_CODE);
    }

    private function isResumeSessionSuperseded(Request $request, string $formKey, int|string|null $tenantId): bool
    {
        if (! $request->hasSession() || ! $this->container->bound(GuestResumeService::class)) {
            return false;
        }

        return $this->container->make(GuestResumeService::class)->isSessionSuperseded(
            formKey: $formKey,
            session: $request->session(),
            tenantId: $tenantId,
        );
    }

    private function touchBoundResumeDraftActivity(
        Request $request,
        string $formKey,
        int|string|null $tenantId,
        string $draftId,
    ): void {
        if (! $request->hasSession() || ! $this->container->bound(GuestResumeService::class)) {
            return;
        }

        try {
            $bound = $this->container->make(GuestResumeService::class)->resolveBoundResume(
                formKey: $formKey,
                session: $request->session(),
                tenantId: $tenantId,
            );
            if ($bound === null || $bound['superseded'] || ! $bound['resume']->isActive()) {
                return;
            }

            $table = $this->container->bound('config')
                ? (string) $this->container->make('config')->get('form-builder.drafts.table', 'form_drafts')
                : 'form_drafts';
            DB::table($table)
                ->where('id', $draftId)
                ->update(['last_activity_at' => CarbonImmutable::now('UTC')]);
        } catch (Throwable) {
            // Activity timestamp updates must never fail draft persistence.
        }
    }

    private function resumeSessionSupersededResponse(): JsonResponse
    {
        $translated = trans('form-builder::form-builder.resume.superseded');

        return new JsonResponse([
            'error' => FormErrorCode::ResumeSessionSuperseded->value,
            'code' => FormErrorCode::ResumeSessionSuperseded->value,
            'message' => is_string($translated) && $translated !== 'form-builder::form-builder.resume.superseded'
                ? $translated
                : 'This form session has been superseded by a newer resume link.',
        ], Response::HTTP_CONFLICT);
    }

    private function notFoundResponse(): JsonResponse
    {
        $translated = trans('form-builder::form-builder.errors.draft_not_found');

        return new JsonResponse([
            'error' => 'draft_not_found',
            'message' => is_string($translated) ? $translated : 'The requested draft could not be found.',
        ], 404);
    }
}
