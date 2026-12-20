<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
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
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FieldEncryption;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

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

        $validator = $this->validatorFactory->make($request->all(), [
            'draftId' => ['nullable', 'string', 'max:120'],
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

        $cleanValues = $this->stripPaths($values, $form->getExcludedFromDraftPaths());
        $encryptedValues = FieldEncryption::encryptPayload($cleanValues, $form->getEncryptedPaths());

        $record = $driver->save($key, new DraftPayload(
            payload: $encryptedValues,
            version: $form->version(),
            draftId: $draftId,
            label: $label,
            schemaHash: null,
            lastActiveStep: $lastActiveStep,
            expiresAt: CarbonImmutable::now('UTC')->addDays($form->getConfig()->getDraftTtlDays()),
        ));

        $responseDraft = $record->toArray();
        $responseDraft['payload'] = $cleanValues;

        return new JsonResponse(['draft' => $responseDraft], $isNew ? 201 : 200);
    }

    public function show(Request $request, string $formKey, string $draftId): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        $driver = $this->resolveDriver($form);
        $key = $this->buildDraftKey($context);

        $record = $driver->find($key, $draftId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        $hydratedPayload = $form->hydrateDraftPayload($record->payload, $record->version);

        $this->dispatchEvent(new DraftRestored(
            formId: $context->formId,
            draftId: $record->id,
            ownerKey: $context->ownerKey,
            subjectId: $context->subjectId,
            fromVersion: $record->version,
            toVersion: $form->version(),
        ));

        $responseDraft = $record->toArray();
        $responseDraft['payload'] = $hydratedPayload;

        return new JsonResponse(['draft' => $responseDraft], 200);
    }

    public function destroy(Request $request, string $formKey, string $draftId): Response
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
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

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $paths
     * @return array<string, mixed>
     */
    private function stripPaths(array $data, array $paths): array
    {
        foreach ($paths as $path) {
            if ($path === '') {
                continue;
            }

            /** @var array<string, mixed> $data */
            $data = $this->stripSegments($data, explode('.', $path));
        }

        return $data;
    }

    /**
     * @param  array<int|string, mixed>  $data
     * @param  list<string>  $segments
     * @return array<int|string, mixed>
     */
    private function stripSegments(array $data, array $segments): array
    {
        $segment = array_shift($segments);
        if ($segment === null) {
            return $data;
        }

        if ($segment === '*') {
            foreach ($data as $key => $value) {
                if ($segments === []) {
                    unset($data[$key]);
                } elseif (is_array($value)) {
                    $data[$key] = $this->stripSegments($value, $segments);
                }
            }

            return $data;
        }

        $matchedKey = null;
        if (array_key_exists($segment, $data)) {
            $matchedKey = $segment;
        } elseif (ctype_digit($segment) && array_key_exists((int) $segment, $data)) {
            $matchedKey = (int) $segment;
        }

        if ($matchedKey === null) {
            return $data;
        }

        if ($segments === []) {
            unset($data[$matchedKey]);
        } elseif (is_array($data[$matchedKey])) {
            $data[$matchedKey] = $this->stripSegments($data[$matchedKey], $segments);
        }

        return $data;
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

    private function notFoundResponse(): JsonResponse
    {
        $translated = trans('form-builder::form-builder.errors.draft_not_found');

        return new JsonResponse([
            'error' => 'draft_not_found',
            'message' => is_string($translated) ? $translated : 'The requested draft could not be found.',
        ], 404);
    }
}
