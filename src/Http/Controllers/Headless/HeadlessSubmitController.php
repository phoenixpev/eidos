<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Headless;

use Eidos\Forms\Events\Observability\SubmissionFailed;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\FormClosedException;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Exceptions\OptimisticLockException;
use Eidos\Forms\Exceptions\QuotaExceededException;
use Eidos\Forms\Headless\HeadlessErrorResponse;
use Eidos\Forms\Headless\HeadlessLinks;
use Eidos\Forms\Headless\HeadlessRequestGuard;
use Eidos\Forms\Headless\HeadlessSchemaFormat;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Observability\AttachFormBuilderContext;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormBuilderContext;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class HeadlessSubmitController
{
    public function __construct(
        private readonly HeadlessRequestGuard $guard,
        private readonly Container $container,
    ) {}

    public function __invoke(Request $request, string $formKey): JsonResponse
    {
        $prepared = $this->guard->prepare(
            request: $request,
            formKey: $formKey,
            requireContextToken: true,
            checkPayloadSize: true,
        );

        if ($prepared instanceof JsonResponse) {
            return $prepared;
        }

        $form = $prepared['form'];
        $headlessConfig = $prepared['headlessConfig'];
        $schemaFormat = $prepared['schemaFormat'];
        $context = $prepared['context'];
        $user = $prepared['user'];

        if (! $context instanceof ContextTokenPayload) {
            return HeadlessErrorResponse::make(
                FormErrorCode::InvalidContextToken,
                'A valid X-Form-Context header is required.',
                403,
                schemaFormat: $schemaFormat,
            );
        }

        $idempotencyError = $this->guard->validateIdempotencyKey($request, $schemaFormat);
        if ($idempotencyError !== null) {
            return $idempotencyError;
        }

        $decoded = $this->guard->decodeJsonObject($request, $schemaFormat);
        if ($decoded instanceof JsonResponse) {
            return $decoded;
        }

        $rawValues = $decoded['values'] ?? null;
        if (! is_array($rawValues)) {
            return HeadlessErrorResponse::make(
                FormErrorCode::InvalidPayload,
                'The values field must be a JSON object.',
                422,
                schemaFormat: $schemaFormat,
            );
        }

        $botFailure = $this->guard->enforceGuestBotDetection($request, $form, $headlessConfig, $context, $schemaFormat);
        if ($botFailure !== null) {
            return $botFailure;
        }

        $submitValues = $this->normalizeAssoc($rawValues);

        if (isset($decoded['acknowledgedWarnings']) && is_array($decoded['acknowledgedWarnings'])) {
            $submitValues['acknowledged_warnings'] = array_values(array_filter(
                $decoded['acknowledgedWarnings'],
                static fn (mixed $item): bool => is_string($item) && $item !== '',
            ));
        }

        if (array_key_exists('_fb_conflict_resolution', $decoded)) {
            $submitValues['_fb_conflict_resolution'] = $decoded['_fb_conflict_resolution'];
        }

        // Preserve client Idempotency-Key when supplied.
        $clientIdempotencyKey = $request->header('Idempotency-Key');
        $effectiveToken = $this->buildSubmitToken($request, $context, $headlessConfig->guest && $user === null, $clientIdempotencyKey);

        $subRequest = Request::create(
            uri: $request->getRequestUri(),
            method: 'POST',
            parameters: $submitValues,
            cookies: $request->cookies->all(),
            files: [],
            server: $request->server->all(),
            content: json_encode($submitValues, JSON_THROW_ON_ERROR),
        );
        $subRequest->headers->replace($request->headers->all());
        $subRequest->headers->set('Accept', 'application/json');
        $subRequest->headers->set('Content-Type', 'application/json');
        $subRequest->headers->set(HeadlessRequestGuard::LEGACY_CONTEXT_HEADER, $effectiveToken['token']);
        $subRequest->attributes->replace($request->attributes->all());
        $subRequest->setUserResolver($request->getUserResolver());
        if ($effectiveToken['ephemeralSession'] !== null) {
            $subRequest->setLaravelSession($effectiveToken['ephemeralSession']);
        } elseif ($request->hasSession()) {
            $subRequest->setLaravelSession($request->session());
        }

        try {
            $result = $form->submit($subRequest);
        } catch (FormValidationException $exception) {
            $this->dispatchSubmissionFailed($form->id(), $form->version(), 'validation', $exception::class);

            return HeadlessErrorResponse::make(
                FormErrorCode::ValidationFailed,
                $exception->getMessage() !== '' ? $exception->getMessage() : 'The given data was invalid.',
                422,
                [
                    'errors' => $exception->errors(),
                    'warnings' => $exception->warnings,
                ],
                schemaFormat: $schemaFormat,
            );
        } catch (ValidationException $exception) {
            $this->dispatchSubmissionFailed($form->id(), $form->version(), 'validation', $exception::class);

            return HeadlessErrorResponse::make(
                FormErrorCode::ValidationFailed,
                'The given data was invalid.',
                422,
                ['errors' => $exception->errors()],
                schemaFormat: $schemaFormat,
            );
        } catch (OptimisticLockException $exception) {
            $this->dispatchSubmissionFailed($form->id(), $form->version(), 'transaction', $exception::class);

            return HeadlessErrorResponse::make(
                FormErrorCode::OptimisticLockConflict,
                $exception->getMessage() !== '' ? $exception->getMessage() : 'The record was modified by another request.',
                409,
                schemaFormat: $schemaFormat,
            );
        } catch (QuotaExceededException $exception) {
            $this->dispatchSubmissionFailed($form->id(), $form->version(), 'transaction', $exception::class);

            return HeadlessErrorResponse::make(
                FormErrorCode::QuotaExceeded,
                $exception->getMessage() !== '' ? $exception->getMessage() : 'Submission quota has been exceeded.',
                409,
                schemaFormat: $schemaFormat,
            );
        } catch (FormClosedException $exception) {
            $this->dispatchSubmissionFailed($form->id(), $form->version(), 'pipeline', $exception::class);

            return HeadlessErrorResponse::make(
                FormErrorCode::FormClosed,
                $exception->getMessage() !== '' ? $exception->getMessage() : 'This form is currently closed.',
                410,
                schemaFormat: $schemaFormat,
            );
        } catch (FormBuilderException $exception) {
            $this->dispatchSubmissionFailed($form->id(), $form->version(), 'pipeline', $exception::class);

            return HeadlessErrorResponse::make(
                $exception->errorCode,
                $exception->getMessage(),
                $exception->statusCode,
                $exception->details,
                schemaFormat: $schemaFormat,
            );
        } catch (Throwable $exception) {
            $this->dispatchSubmissionFailed($form->id(), $form->version(), 'pipeline', $exception::class);

            return HeadlessErrorResponse::make(
                FormErrorCode::ServerError,
                'An unexpected server error occurred while processing the submission.',
                500,
                schemaFormat: $schemaFormat,
            );
        }

        $config = $this->guard->resolveConfig();
        $replayed = $result instanceof Response && $result->headers->get('Idempotency-Replayed') === 'true';
        $headers = [
            HeadlessSchemaFormat::HEADER => (string) $schemaFormat,
            'Cache-Control' => 'no-store',
        ];
        if ($replayed) {
            $headers['Idempotency-Replayed'] = 'true';
        }

        if ($result instanceof JsonResponse) {
            $data = $result->getData(true);
            $receipt = is_array($data) && is_array($data['receipt'] ?? null) ? $data['receipt'] : null;
            $isQueuedReceipt = $result->getStatusCode() === 200
                && $receipt !== null
                && in_array($receipt['status'] ?? null, ['queued', 'pending'], true);

            if ($result->getStatusCode() === 202 || $isQueuedReceipt) {
                $submissionId = match (true) {
                    is_array($data) && is_string($data['submissionId'] ?? null) && $data['submissionId'] !== '' => $data['submissionId'],
                    is_array($data) && is_string($data['id'] ?? null) && $data['id'] !== '' => $data['id'],
                    $receipt !== null && is_string($receipt['submissionId'] ?? null) && $receipt['submissionId'] !== '' => $receipt['submissionId'],
                    default => '',
                };
                $statusUrl = $submissionId !== ''
                    ? HeadlessLinks::statusUrl($formKey, $submissionId, $config)
                    : (is_array($data) && is_string($data['statusUrl'] ?? null) ? $data['statusUrl'] : '');

                return new JsonResponse([
                    'status' => 'queued',
                    'statusUrl' => $statusUrl,
                ], 202, $headers);
            }
        }

        $body = [
            'status' => 'completed',
            'result' => $this->resolveCustomResult($form, $result),
        ];

        $storedSubmission = $form->lastStoredSubmission();
        if ($storedSubmission instanceof FormSubmission) {
            $body['submission'] = [
                'id' => $storedSubmission->id,
                'reference' => $storedSubmission->reference,
            ];
            AttachFormBuilderContext::recordSubmissionReference($storedSubmission->reference);
        }

        if ($result instanceof RedirectResponse) {
            $body['next'] = [
                'type' => 'redirect',
                'url' => $result->getTargetUrl(),
            ];
        } elseif ($result instanceof JsonResponse) {
            $data = $result->getData(true);
            if (is_array($data)) {
                if (isset($data['receipt']) && is_array($data['receipt'])) {
                    $body['receipt'] = $data['receipt'];
                }
                if (isset($data['rehydrate']) && is_array($data['rehydrate'])) {
                    $body['next'] = [
                        'type' => 'rehydrate',
                        'values' => $data['rehydrate'],
                    ];
                } elseif (isset($data['redirect']) && is_string($data['redirect'])) {
                    $body['next'] = [
                        'type' => 'redirect',
                        'url' => $data['redirect'],
                    ];
                }
            }
        }

        return new JsonResponse($body, 201, $headers);
    }

    /**
     * @return array{token: string, ephemeralSession: Store|null}
     */
    private function buildSubmitToken(
        Request $request,
        ContextTokenPayload $context,
        bool $isStatelessGuest,
        ?string $clientIdempotencyKey,
    ): array {
        $idempotencyKey = is_string($clientIdempotencyKey) && trim($clientIdempotencyKey) !== ''
            ? trim($clientIdempotencyKey)
            : $context->idempotencyKey;

        $ephemeralSession = null;
        $ownerKey = $context->ownerKey;

        if ($isStatelessGuest && str_starts_with($context->ownerKey, HeadlessRequestGuard::GUEST_OWNER_PREFIX)) {
            $config = $this->guard->resolveConfig();
            $rawAppKey = $config?->get('app.key', '');
            $appKey = is_string($rawAppKey) ? $rawAppKey : '';
            $rawSessionId = $context->tokenId !== null && $context->tokenId !== '' ? $context->tokenId : bin2hex(random_bytes(16));
            $normalizedSessionId = substr(hash('sha256', $rawSessionId), 0, 40);

            if ($appKey !== '') {
                $ephemeralSession = new Store('fb_headless_ephemeral', new ArraySessionHandler(1), $normalizedSessionId);
                $ownerKey = 'guest:'.hash_hmac('sha256', $ephemeralSession->getId(), $appKey);
            }
        }

        if ($ownerKey === $context->ownerKey && $idempotencyKey === $context->idempotencyKey) {
            $rawToken = $request->header(HeadlessRequestGuard::CONTEXT_HEADER)
                ?? $request->header(HeadlessRequestGuard::LEGACY_CONTEXT_HEADER)
                ?? '';

            return ['token' => trim($rawToken), 'ephemeralSession' => null];
        }

        $reissued = new ContextTokenPayload(
            v: 1,
            purpose: 'form',
            formClass: $context->formClass,
            formId: $context->formId,
            version: $context->version,
            subjectType: $context->subjectType,
            subjectId: $context->subjectId,
            tenantId: $context->tenantId,
            ownerKey: $ownerKey,
            idempotencyKey: $idempotencyKey,
            optimisticLockHash: $context->optimisticLockHash,
            allowedProviders: $context->allowedProviders,
            allowedUploads: $context->allowedUploads,
            issuedAt: $context->issuedAt,
            expiresAt: $context->expiresAt,
            meta: $context->meta,
            allowedLookups: $context->allowedLookups,
            allowedCreateForms: $context->allowedCreateForms,
            tokenId: $context->tokenId,
            schemaHash: $context->schemaHash,
            tz: $context->tz,
            submissionId: $context->submissionId,
            editGrant: $context->editGrant,
            offlineUntil: $context->offlineUntil,
            offlineMulti: $context->offlineMulti,
            authHash: $context->authHash,
            invitationId: $context->invitationId,
            locked: $context->locked,
            seed: $context->seed,
            attemptId: $context->attemptId,
            vars: $context->vars,
            varsHash: $context->varsHash,
            envelopeId: $context->envelopeId,
            signerId: $context->signerId,
            contentHash: $context->contentHash,
            experiments: $context->experiments,
        );

        return [
            'token' => ContextSigner::issue($reissued),
            'ephemeralSession' => $ephemeralSession,
        ];
    }

    /**
     * @return array<array-key, mixed>|object
     */
    private function resolveCustomResult(object $form, mixed $result): array|object
    {
        if (method_exists($form, 'headlessResponse')) {
            $reflection = new \ReflectionMethod($form, 'headlessResponse');
            $custom = $reflection->getNumberOfRequiredParameters() <= 1
                ? $form->headlessResponse($result)
                : null;
            if (is_array($custom)) {
                return $custom === [] ? new stdClass : $custom;
            }
        }

        if ($result instanceof JsonResponse) {
            $data = $result->getData(true);
            if (is_array($data)) {
                $payload = $data['result'] ?? $data;
                if (is_array($payload) && $payload !== []) {
                    return $payload;
                }
            }
        }

        return new stdClass;
    }

    /**
     * @param  'validation'|'transaction'|'pipeline'|'destination'  $stage
     * @param  class-string<Throwable>  $exceptionClass
     */
    private function dispatchSubmissionFailed(string $formKey, int $version, string $stage, string $exceptionClass): void
    {
        if (! $this->container->bound('events')) {
            return;
        }

        $this->container->make('events')->dispatch(new SubmissionFailed(
            formKey: $formKey,
            version: $version,
            transport: FormBuilderContext::TRANSPORT_HEADLESS,
            stage: $stage,
            exceptionClass: $exceptionClass,
        ));
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalizeAssoc(array $input): array
    {
        /** @var array<string, mixed> $out */
        $out = [];
        foreach ($input as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
