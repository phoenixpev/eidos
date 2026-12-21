<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Persistence\PartialSubmissionStore;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextTokenPayload;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PartialSubmissionController
{
    public function __construct(
        private readonly PartialSubmissionStore $partials,
        private readonly Container $container,
        private readonly ValidatorFactory $validatorFactory,
    ) {}

    public function store(Request $request, string $formKey): Response
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        $partialConfig = $form->getConfig()->getPartialCaptureConfig();
        if ($partialConfig === null || ! $partialConfig->enabled) {
            $key = 'form-builder::form-builder.errors.partial_capture_disabled';
            $translated = trans($key);
            $message = is_string($translated) && $translated !== $key
                ? $translated
                : 'Partial submission capture is not enabled for this form.';

            return new JsonResponse([
                'error' => 'partial_capture_disabled',
                'message' => $message,
            ], 403);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'values' => ['present', 'array'],
            'lastStep' => ['nullable', 'string', 'max:120'],
            'last_step' => ['nullable', 'string', 'max:120'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $validated = $validator->validated();

        /** @var array<string, mixed> $values */
        $values = [];
        if (isset($validated['values']) && is_array($validated['values'])) {
            foreach ($validated['values'] as $valKey => $val) {
                if (is_string($valKey)) {
                    $values[$valKey] = $val;
                }
            }
        }

        $lastStep = null;
        if (isset($validated['lastStep']) && is_string($validated['lastStep']) && trim($validated['lastStep']) !== '') {
            $lastStep = trim($validated['lastStep']);
        } elseif (isset($validated['last_step']) && is_string($validated['last_step']) && trim($validated['last_step']) !== '') {
            $lastStep = trim($validated['last_step']);
        }

        $authContext = [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        $effective = $this->container->make(SchemaSerializer::class)->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $authContext,
            tenantId: $context->tenantId,
            resolveTenant: false,
        );

        $sessionHash = $this->resolveSessionHash($request);

        $this->partials->upsert(
            formKey: $context->formId,
            ownerKey: $context->ownerKey,
            values: $values,
            config: $partialConfig,
            nodes: $effective['rawNodes'],
            formVersion: $form->version(),
            lastStep: $lastStep,
            tenantId: $context->tenantId,
            sessionHash: $sessionHash,
        );

        return new Response('', 204);
    }

    private function resolveSessionHash(Request $request): ?string
    {
        if (! $request->hasSession()) {
            return null;
        }

        $sessionId = $request->session()->getId();
        if ($sessionId === '') {
            return null;
        }

        if (! $this->container->bound('config')) {
            return null;
        }

        $appKey = $this->container->make('config')->get('app.key');
        if (! is_string($appKey) || $appKey === '') {
            return null;
        }

        return hash_hmac('sha256', $sessionId, $appKey);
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

    private function invalidContextResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => InvalidContextTokenException::ERROR_CODE,
            'message' => 'The form context token is invalid or has expired.',
        ], InvalidContextTokenException::STATUS_CODE);
    }
}
