<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Contracts\AutosaveDriverContract;
use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Autosave\AutosavePayload;
use Eidos\Forms\Drivers\Autosave\NullAutosaveDriver;
use Eidos\Forms\Drivers\Autosave\PassthroughClientAutosaveDriver;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class AutosaveController
{
    public function __construct(
        private readonly AutosaveManager $autosaves,
        private readonly Container $container,
        private readonly ValidatorFactory $validatorFactory,
    ) {}

    public function store(Request $request, string $formKey): Response
    {
        if ($request->hasSession()) {
            $session = $request->session();
            if ($session instanceof Store) {
                // Keep flash data from a concurrent 302 submit intact for the follow-up GET.
                $session->reflash();
            }
        }

        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        if ($this->isResumeSessionSuperseded($request, $formKey, $context->tenantId)) {
            return $this->resumeSessionSupersededResponse();
        }

        $driver = $this->resolveDriver($form);

        if ($driver instanceof NullAutosaveDriver || $driver instanceof PassthroughClientAutosaveDriver) {
            return new Response('', 204);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'lastActiveStep' => ['nullable', 'string', 'max:120'],
            'clientTabId' => ['nullable', 'string', 'max:120'],
            'values' => ['present', 'array'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $validated = $validator->validated();
        $lastActiveStep = isset($validated['lastActiveStep']) && is_string($validated['lastActiveStep'])
            ? $validated['lastActiveStep']
            : null;
        $clientTabId = isset($validated['clientTabId']) && is_string($validated['clientTabId'])
            ? $validated['clientTabId']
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

        $withoutExcluded = PathResolver::forgetAtPaths($values, $form->getExcludedFromAutosavePaths());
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

        $autosaveKey = $this->buildAutosaveKey($context);
        $encryptionContext = FieldEncryption::scopeContext($autosaveKey->scopeHash());
        $encryptedValues = FieldEncryption::encryptPayload($cleanValues, $form->getEncryptedPaths(), $encryptionContext);

        $record = $driver->save($autosaveKey, new AutosavePayload(
            payload: $encryptedValues,
            version: $form->version(),
            lastActiveStep: $lastActiveStep,
            clientTabId: $clientTabId,
            expiresAt: CarbonImmutable::now('UTC')->addHours($form->getConfig()->getAutosaveTtlHours()),
        ));

        if ($record === null) {
            return new Response('', 204);
        }

        $this->touchBoundResumeDraftActivity($request, $formKey, $context->tenantId);

        return new JsonResponse([
            'savedAt' => $record->savedAt->setTimezone('UTC')->format(DateTimeInterface::ATOM),
            'version' => $record->version,
        ], 200);
    }

    public function destroy(Request $request, string $formKey): Response
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        if ($this->isResumeSessionSuperseded($request, $formKey, $context->tenantId)) {
            return $this->resumeSessionSupersededResponse();
        }

        $driver = $this->resolveDriver($form);

        $driver->delete($this->buildAutosaveKey($context));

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

    private function resolveDriver(AbstractForm $form): AutosaveDriverContract
    {
        /** @var AutosaveDriverContract $driver */
        $driver = $this->autosaves->driver($form->getConfig()->getAutosaveDriver());

        return $driver;
    }

    private function buildAutosaveKey(ContextTokenPayload $context): AutosaveKey
    {
        return new AutosaveKey(
            formKey: $context->formId,
            ownerKey: $context->ownerKey,
            subjectId: $context->subjectId,
            tenantId: $context->tenantId,
        );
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

    private function touchBoundResumeDraftActivity(Request $request, string $formKey, int|string|null $tenantId): void
    {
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
                ->where('id', $bound['resume']->draft_id)
                ->update(['last_activity_at' => CarbonImmutable::now('UTC')]);
        } catch (Throwable) {
            // Activity timestamp updates must never fail autosave persistence.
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

    private function invalidContextResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => InvalidContextTokenException::ERROR_CODE,
            'message' => 'The form context token is invalid or has expired.',
        ], InvalidContextTokenException::STATUS_CODE);
    }
}
