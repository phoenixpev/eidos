<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Http\Middleware\VerifyBotDetection;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Http\Middleware\VerifyOfflineReplay;
use Eidos\Forms\Offline\OfflineSubmissionService;
use Eidos\Forms\Persistence\IdempotencyKey;
use Eidos\Forms\Persistence\StoredResponse;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class OfflineSubmissionController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly OfflineSubmissionService $service,
    ) {}

    public function __invoke(Request $request, string $formKey): Response
    {
        $alreadyClaimed = $request->attributes->get(VerifyOfflineReplay::OFFLINE_ALREADY_CLAIMED_ATTRIBUTE) === true;

        try {
            if ($alreadyClaimed) {
                $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
                $idemKeyAttr = $request->attributes->get(VerifyOfflineReplay::OFFLINE_KEY_ATTRIBUTE);
                $migratedAttr = $request->attributes->get(VerifyOfflineReplay::OFFLINE_MIGRATED_VALUES_ATTRIBUTE);

                if (
                    ! $context instanceof ContextTokenPayload
                    || ! $idemKeyAttr instanceof IdempotencyKey
                    || ! is_array($migratedAttr)
                ) {
                    return $this->errorResponse(
                        FormErrorCode::InvalidContextToken->value,
                        'Offline replay verification context is missing.',
                        Response::HTTP_FORBIDDEN,
                    );
                }

                $payload = $context;
                $idemKey = $idemKeyAttr;
                /** @var array<string, mixed> $migratedValues */
                $migratedValues = $migratedAttr;
                $form = $this->service->resolveFormForPayload($payload, requireRegistry: true);
            } else {
                $payload = $this->service->verifyGraceToken($request, $formKey, requireRegistry: true);
                $form = $this->service->resolveFormForPayload($payload, requireRegistry: true);
                $settings = $this->service->resolveOfflineSettings($form);

                $rawValues = $this->extractValues($request);
                $idempotencyKey = $this->extractString($request, 'idempotencyKey', $payload->idempotencyKey);
                $clientItemId = $this->extractOptionalString($request, 'clientItemId');
                $clientCapturedAt = $this->extractOptionalString($request, 'clientCapturedAt');
                $fileHashes = $this->extractFileHashes($request);

                $claimed = $this->service->claimIdempotency(
                    payload: $payload,
                    idempotencyKey: $idempotencyKey,
                    values: $rawValues,
                    maxQueued: $settings['max_queued'],
                    clientItemId: $clientItemId,
                    clientCapturedAt: $clientCapturedAt,
                    fileHashes: $fileHashes,
                );

                $idemKey = $claimed['key'];
                $claim = $claimed['claim'];

                if ($claim->isCompleted() && $claim->response !== null) {
                    $this->service->dispatchReplayed(
                        payload: $payload,
                        submissionId: $claim->submissionId,
                        reference: is_string($claim->response->body['reference'] ?? null) ? $claim->response->body['reference'] : null,
                        clientCapturedAt: $idemKey->clientCapturedAt,
                        idempotentReplay: true,
                    );

                    return new JsonResponse(
                        $claim->response->replayBody(),
                        Response::HTTP_OK,
                        self::SECURITY_HEADERS,
                    );
                }

                if ($claim->isInProgress()) {
                    return $this->errorResponse(
                        FormErrorCode::IdempotencyInProgress->value,
                        'This offline submission is already being processed.',
                        Response::HTTP_CONFLICT,
                    );
                }

                if ($claim->isMismatch()) {
                    return $this->errorResponse(
                        FormErrorCode::IdempotencyPayloadMismatch->value,
                        'This idempotency key was already used with a different payload.',
                        Response::HTTP_CONFLICT,
                    );
                }

                try {
                    $this->service->checkAvailability($form, $payload, $settings['availability']);
                    $migratedValues = $this->service->migrateValuesFromTokenVersion($form, $payload, $rawValues);
                    $user = $request->user() instanceof Authenticatable ? $request->user() : null;
                    $this->service->checkOptimisticLock($form, $payload, $migratedValues, $user);
                } catch (FormBuilderException $exception) {
                    $this->service->release($idemKey);

                    return $this->errorResponse($exception->errorCode, $exception->getMessage(), $exception->statusCode, $exception->details);
                } catch (Throwable $exception) {
                    $this->service->release($idemKey);

                    throw $exception;
                }
            }
        } catch (FormBuilderException $exception) {
            return $this->errorResponse($exception->errorCode, $exception->getMessage(), $exception->statusCode, $exception->details);
        }

        // Build an isolated execution request using migrated values and a short-lived internal
        // token derived strictly from the verified signed payload (never trusting body formVersion).
        $executionToken = $this->service->mintInternalExecutionToken($payload, $idemKey->key);
        $executionRequest = $this->buildExecutionRequest($request, $migratedValues, $executionToken, $payload, $idemKey);

        try {
            $result = $form->submit($executionRequest);
            $response = $this->normalizeSubmissionResponse($result);
        } catch (ValidationException $exception) {
            if (! $alreadyClaimed) {
                $this->service->release($idemKey);
                $this->service->dispatchRejected(
                    formKey: $payload->formId,
                    errorCode: FormErrorCode::ValidationFailed->value,
                    ownerKey: $payload->ownerKey,
                    tenantId: $payload->tenantId,
                    httpStatus: Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => $exception->getMessage(),
                'errors' => $exception->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
        } catch (FormBuilderException $exception) {
            if (! $alreadyClaimed) {
                $this->service->release($idemKey);
                $this->service->dispatchRejected(
                    formKey: $payload->formId,
                    errorCode: $exception->errorCode,
                    ownerKey: $payload->ownerKey,
                    tenantId: $payload->tenantId,
                    httpStatus: $exception->statusCode,
                );
            }

            return $this->errorResponse($exception->errorCode, $exception->getMessage(), $exception->statusCode, $exception->details);
        } catch (Throwable $exception) {
            if (! $alreadyClaimed) {
                $this->service->release($idemKey);
            }

            throw $exception;
        }

        if (! $alreadyClaimed) {
            $status = $response->getStatusCode();
            if ($status >= 200 && $status < 300) {
                $body = $this->decodeResponseBody($response);
                $submissionId = is_string($body['submissionId'] ?? null) && $body['submissionId'] !== ''
                    ? $body['submissionId']
                    : null;
                $reference = is_string($body['reference'] ?? null) && $body['reference'] !== ''
                    ? $body['reference']
                    : null;

                $this->service->complete(
                    $idemKey,
                    new StoredResponse(status: $status, body: $body, submissionId: $submissionId),
                    $submissionId,
                );

                $this->service->dispatchReplayed(
                    payload: $payload,
                    submissionId: $submissionId,
                    reference: $reference,
                    clientCapturedAt: $idemKey->clientCapturedAt,
                    idempotentReplay: false,
                );
            } else {
                $this->service->release($idemKey);
            }
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $migratedValues
     */
    private function buildExecutionRequest(
        Request $original,
        array $migratedValues,
        string $executionToken,
        ContextTokenPayload $payload,
        IdempotencyKey $idemKey,
    ): Request {
        $body = $migratedValues;
        $body['contextToken'] = $executionToken;

        $jsonContent = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $server = $original->server->all();
        $server['CONTENT_TYPE'] = 'application/json';
        $server['HTTP_ACCEPT'] = 'application/json';
        $server['HTTP_X_FORM_CONTEXT_TOKEN'] = $executionToken;
        $server['HTTP_X_FORM_BUILDER_OFFLINE_REPLAY'] = '1';

        $cloned = Request::create(
            uri: $original->getUri(),
            method: 'POST',
            parameters: [],
            cookies: $original->cookies->all(),
            files: [],
            server: $server,
            content: $jsonContent,
        );

        $cloned->setUserResolver($original->getUserResolver());
        if ($original->hasSession()) {
            $cloned->setLaravelSession($original->session());
        }

        $cloned->attributes->set(VerifyFormContextToken::CONTEXT_ATTRIBUTE, $payload);
        $cloned->attributes->set(VerifyBotDetection::OFFLINE_REPLAY_ATTRIBUTE, true);
        $cloned->attributes->set(VerifyOfflineReplay::OFFLINE_KEY_ATTRIBUTE, $idemKey);
        $cloned->attributes->set(VerifyOfflineReplay::OFFLINE_VERSION_ATTRIBUTE, $payload->version);
        $cloned->attributes->set(VerifyOfflineReplay::OFFLINE_SOURCE_ATTRIBUTE, 'offline_replay');
        $cloned->attributes->set(VerifyOfflineReplay::OFFLINE_ALREADY_CLAIMED_ATTRIBUTE, true);
        $cloned->attributes->set(VerifyOfflineReplay::OFFLINE_CLIENT_CAPTURED_AT_ATTRIBUTE, $idemKey->clientCapturedAt);

        return $cloned;
    }

    private function normalizeSubmissionResponse(mixed $result): Response
    {
        if ($result instanceof Response) {
            foreach (self::SECURITY_HEADERS as $header => $value) {
                $result->headers->set($header, $value);
            }

            return $result;
        }

        if (is_array($result)) {
            $status = isset($result['status']) && $result['status'] === 'queued'
                ? Response::HTTP_ACCEPTED
                : Response::HTTP_CREATED;

            return new JsonResponse([
                'status' => 'completed',
                ...$result,
            ], $status, self::SECURITY_HEADERS);
        }

        return new JsonResponse([
            'status' => 'completed',
        ], Response::HTTP_CREATED, self::SECURITY_HEADERS);
    }

    /**
     * @return array<string, mixed>
     */
    private function extractValues(Request $request): array
    {
        $raw = $request->isJson()
            ? $request->json('values', [])
            : $request->input('values', []);

        if (! is_array($raw)) {
            return [];
        }

        /** @var array<string, mixed> $normalized */
        $normalized = [];
        foreach ($raw as $key => $value) {
            if (is_string($key)) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }

    /**
     * @return list<string>
     */
    private function extractFileHashes(Request $request): array
    {
        $raw = $request->isJson()
            ? $request->json('fileHashes', [])
            : $request->input('fileHashes', []);

        if (! is_array($raw)) {
            return [];
        }

        $hashes = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $hashes[] = strtolower(trim($entry));
            }
        }

        return $hashes;
    }

    private function extractString(Request $request, string $field, string $default): string
    {
        $raw = $request->isJson()
            ? $request->json($field)
            : $request->input($field);

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : $default;
    }

    private function extractOptionalString(Request $request, string $field): ?string
    {
        $raw = $request->isJson()
            ? $request->json($field)
            : $request->input($field);

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeResponseBody(Response $response): array
    {
        $content = $response->getContent();
        if (! is_string($content) || $content === '') {
            return [];
        }

        $decoded = json_decode($content, true);
        if (! is_array($decoded)) {
            return [];
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function errorResponse(string $code, string $message, int $status, array $details = []): JsonResponse
    {
        $body = [
            'error' => $code,
            'code' => $code,
            'message' => $message,
        ];

        if ($details !== []) {
            $body['details'] = $details;
        }

        return new JsonResponse($body, $status, self::SECURITY_HEADERS);
    }
}
