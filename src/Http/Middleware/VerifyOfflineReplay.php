<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Middleware;

use Closure;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Offline\OfflineSubmissionService;
use Eidos\Forms\Persistence\StoredResponse;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class VerifyOfflineReplay
{
    public const string OFFLINE_KEY_ATTRIBUTE = 'form_builder_offline_idempotency_key';

    public const string OFFLINE_VERSION_ATTRIBUTE = 'form_builder_offline_token_version';

    public const string OFFLINE_MIGRATED_VALUES_ATTRIBUTE = 'form_builder_offline_migrated_values';

    public const string OFFLINE_SOURCE_ATTRIBUTE = 'form_builder_offline_source';

    public const string OFFLINE_ALREADY_CLAIMED_ATTRIBUTE = 'form_builder_offline_already_claimed';

    public const string OFFLINE_CLIENT_CAPTURED_AT_ATTRIBUTE = 'form_builder_offline_client_captured_at';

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

    /**
     * Enforce E03 F3 offline replay verification steps 1–5 and durable idempotency completion/release.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $formKeyParam = ''): Response
    {
        $routeFormKey = $request->route('formKey');
        $formKey = $formKeyParam !== ''
            ? $formKeyParam
            : (is_string($routeFormKey) ? $routeFormKey : '');

        if ($formKey === '') {
            return $this->errorResponse(
                FormErrorCode::InvalidContextToken->value,
                'Unable to resolve form key for offline replay.',
                Response::HTTP_FORBIDDEN,
            );
        }

        try {
            $payload = $this->service->verifyGraceToken($request, $formKey);
            $form = $this->service->resolveFormForPayload($payload);
            $settings = $this->service->resolveOfflineSettings($form);

            $idempotencyKey = $this->extractString($request, 'idempotencyKey', $payload->idempotencyKey);
            $clientItemId = $this->extractOptionalString($request, 'clientItemId');
            $clientCapturedAt = $this->extractOptionalString($request, 'clientCapturedAt');
            $rawValues = $this->extractValues($request);
            $fileHashes = $this->extractFileHashes($request);

            // Step 2: Claim durable idempotency (wraps multi-submit quota check in tokenId lock).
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
        } catch (FormBuilderException $exception) {
            return $this->errorResponse($exception->errorCode, $exception->getMessage(), $exception->statusCode, $exception->details);
        }

        try {
            // Step 3: Availability & quota check (tokenIssuedAt vs receipt time).
            $this->service->checkAvailability($form, $payload, $settings['availability']);

            // Step 4: Strictly use signed contextToken.version (never trust body formVersion).
            $migratedValues = $this->service->migrateValuesFromTokenVersion($form, $payload, $rawValues);

            // Step 5: Optimistic lock check with canSee-filtered conflict details.
            $user = $request->user() instanceof Authenticatable ? $request->user() : null;
            $this->service->checkOptimisticLock($form, $payload, $migratedValues, $user);
        } catch (FormBuilderException $exception) {
            $this->service->release($idemKey);

            return $this->errorResponse($exception->errorCode, $exception->getMessage(), $exception->statusCode, $exception->details);
        } catch (Throwable $exception) {
            $this->service->release($idemKey);

            throw $exception;
        }

        $request->attributes->set(VerifyFormContextToken::CONTEXT_ATTRIBUTE, $payload);
        $request->attributes->set(VerifyBotDetection::OFFLINE_REPLAY_ATTRIBUTE, true);
        $request->attributes->set(self::OFFLINE_KEY_ATTRIBUTE, $idemKey);
        $request->attributes->set(self::OFFLINE_VERSION_ATTRIBUTE, $payload->version);
        $request->attributes->set(self::OFFLINE_MIGRATED_VALUES_ATTRIBUTE, $migratedValues);
        $request->attributes->set(self::OFFLINE_SOURCE_ATTRIBUTE, 'offline_replay');
        $request->attributes->set(self::OFFLINE_ALREADY_CLAIMED_ATTRIBUTE, true);
        $request->attributes->set(self::OFFLINE_CLIENT_CAPTURED_AT_ATTRIBUTE, $idemKey->clientCapturedAt);

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $this->service->release($idemKey);

            throw $exception;
        }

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

            return $response;
        }

        // Release claim on errors/rejections so the client can fix validation or retry 5xx cleanly.
        $this->service->release($idemKey);
        $this->dispatchRejectionIfJson($payload, $response);

        return $response;
    }

    private function dispatchRejectionIfJson(ContextTokenPayload $payload, Response $response): void
    {
        $body = $this->decodeResponseBody($response);
        $code = is_string($body['code'] ?? null) && $body['code'] !== ''
            ? $body['code']
            : 'http_'.$response->getStatusCode();

        $this->service->dispatchRejected(
            formKey: $payload->formId,
            errorCode: $code,
            ownerKey: $payload->ownerKey,
            tenantId: $payload->tenantId,
            httpStatus: $response->getStatusCode(),
        );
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
