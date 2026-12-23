<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Contracts\TelemetryDriverContract;
use Eidos\Forms\Drivers\Telemetry\DatabaseTelemetryDriver;
use Eidos\Forms\Drivers\Telemetry\TelemetryEvent;
use Eidos\Forms\Drivers\Telemetry\TelemetryManager;
use Eidos\Forms\Enums\TelemetryEventType;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use UnexpectedValueException;

final class TelemetryController
{
    public const MAX_BATCH_SIZE = 50;

    private const SAFE_IDENTIFIER_REGEX = '/\A[A-Za-z0-9_.\-*]+\z/';

    /** @var list<string> */
    private const ALLOWED_KEYS = [
        'event_type',
        'step_name',
        'field_path',
        'rule_name',
        'duration_ms',
    ];

    /** @var list<string> */
    private const TRANSPORT_KEYS = [
        'contextToken',
        '_contextToken',
        '_token',
    ];

    public function __construct(
        private readonly TelemetryManager $telemetryManager,
        private readonly Container $container,
        private readonly ValidatorFactory $validatorFactory,
        private readonly ?ConfigRepository $config = null,
    ) {}

    public function __invoke(Request $request, string $formKey): Response
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'message' => 'The form context token is invalid or has expired.',
            ], InvalidContextTokenException::STATUS_CODE);
        }

        [$context, $form] = $resolved;

        $payload = $request->all();
        foreach (self::TRANSPORT_KEYS as $transportKey) {
            unset($payload[$transportKey]);
        }

        $validatedEvents = array_key_exists('events', $payload)
            ? $this->validateBatchPayload($payload)
            : $this->validateSinglePayload($payload);

        if ($validatedEvents instanceof JsonResponse) {
            return $validatedEvents;
        }

        $formConfig = $form->getConfig();
        $formOverride = $formConfig->getTelemetryEnabledOverride();
        $driverName = $formConfig->getTelemetryDriver();

        $globalDriver = $this->readConfigString('form-builder.telemetry.driver', 'null');
        $effectiveDriver = ($driverName !== null && $driverName !== '') ? $driverName : $globalDriver;

        $enabled = $formOverride ?? ($effectiveDriver !== 'null');
        if (! $enabled) {
            return new Response('', 204);
        }

        $sessionHash = null;
        $appKey = $this->readAppKey();
        if ($appKey !== '' && $request->hasSession()) {
            $sessionId = $request->session()->getId();
            if ($sessionId !== '') {
                $sessionHash = TelemetryEvent::hashSession($sessionId, $appKey);
            }
        }

        $normalizedTenantId = TenantContext::normalize($context->tenantId);
        $events = [];

        foreach ($validatedEvents as $validated) {
            $rawEventType = is_string($validated['event_type'] ?? null) ? $validated['event_type'] : '';
            $eventType = TelemetryEventType::from($rawEventType);

            $durationRaw = $validated['duration_ms'] ?? null;
            $durationMs = is_int($durationRaw) ? $durationRaw : (is_numeric($durationRaw) ? (int) $durationRaw : null);

            $events[] = new TelemetryEvent(
                formKey: $form->id(),
                eventType: $eventType,
                formVersion: $context->version,
                tenantId: $normalizedTenantId,
                stepName: is_string($validated['step_name'] ?? null) ? $validated['step_name'] : null,
                fieldPath: is_string($validated['field_path'] ?? null) ? $validated['field_path'] : null,
                ruleName: is_string($validated['rule_name'] ?? null) ? $validated['rule_name'] : null,
                durationMs: $durationMs,
                sessionHash: $sessionHash,
            );
        }

        try {
            $driver = $this->telemetryManager->driver($driverName);
            if (! $driver instanceof TelemetryDriverContract) {
                throw new UnexpectedValueException('Configured telemetry driver must implement '.TelemetryDriverContract::class.'.');
            }

            if ($driver instanceof DatabaseTelemetryDriver) {
                $driver->recordMany($events);
            } else {
                foreach ($events as $event) {
                    $driver->record($event);
                }
            }
        } catch (Throwable $exception) {
            $this->logStorageFailure($form->id(), $normalizedTenantId, $effectiveDriver, count($events), $exception);
        }

        return new Response('', 204);
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @return list<array<string, mixed>>|JsonResponse
     */
    private function validateBatchPayload(array $payload): array|JsonResponse
    {
        $unexpectedTopLevel = [];
        foreach (array_keys($payload) as $key) {
            $keyStr = (string) $key;
            if ($keyStr !== 'events') {
                $unexpectedTopLevel[$keyStr] = ["Unexpected telemetry field [{$keyStr}] is not allowed."];
            }
        }

        if ($unexpectedTopLevel !== []) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $unexpectedTopLevel,
            ], 422);
        }

        $envelopeValidator = $this->validatorFactory->make($payload, [
            'events' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_BATCH_SIZE],
            'events.*' => ['required', 'array'],
        ]);

        if ($envelopeValidator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $envelopeValidator->errors()->toArray(),
            ], 422);
        }

        /** @var list<array<array-key, mixed>> $rawEvents */
        $rawEvents = $payload['events'];
        /** @var array<string, list<string>> $errors */
        $errors = [];

        foreach ($rawEvents as $index => $eventPayload) {
            foreach (array_keys($eventPayload) as $key) {
                $keyStr = (string) $key;
                if (! in_array($keyStr, self::ALLOWED_KEYS, true)) {
                    $errors["events.{$index}.{$keyStr}"][] = "Unexpected telemetry field [{$keyStr}] is not allowed.";
                }
            }
        }

        if ($errors !== []) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $errors,
            ], 422);
        }

        /** @var list<array<string, mixed>> $validatedEvents */
        $validatedEvents = [];
        foreach ($rawEvents as $index => $eventPayload) {
            $validator = $this->validatorFactory->make($eventPayload, $this->eventRules(), $this->eventMessages());
            if ($validator->fails()) {
                foreach ($validator->errors()->toArray() as $field => $messages) {
                    $errors["events.{$index}.{$field}"] = $messages;
                }

                continue;
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();
            $validatedEvents[] = $validated;
        }

        if ($errors !== []) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $errors,
            ], 422);
        }

        return $validatedEvents;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @return list<array<string, mixed>>|JsonResponse
     */
    private function validateSinglePayload(array $payload): array|JsonResponse
    {
        $unexpectedKeys = [];
        foreach (array_keys($payload) as $key) {
            $keyStr = (string) $key;
            if (! in_array($keyStr, self::ALLOWED_KEYS, true)) {
                $unexpectedKeys[$keyStr] = ["Unexpected telemetry field [{$keyStr}] is not allowed."];
            }
        }

        if ($unexpectedKeys !== []) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $unexpectedKeys,
            ], 422);
        }

        $validator = $this->validatorFactory->make($payload, $this->eventRules(), $this->eventMessages());
        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        /** @var array<string, mixed> $validated */
        $validated = $validator->validated();

        return [$validated];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function eventRules(): array
    {
        return [
            'event_type' => [
                'required',
                'string',
                Rule::enum(TelemetryEventType::class),
                Rule::notIn([
                    TelemetryEventType::FormSubmitted->value,
                    TelemetryEventType::SubmitSucceeded->value,
                ]),
            ],
            'step_name' => ['nullable', 'string', 'max:'.TelemetryEvent::MAX_STEP_NAME_LENGTH, 'regex:'.self::SAFE_IDENTIFIER_REGEX],
            'field_path' => ['nullable', 'string', 'max:'.TelemetryEvent::MAX_FIELD_PATH_LENGTH, 'regex:'.self::SAFE_IDENTIFIER_REGEX],
            'rule_name' => ['nullable', 'string', 'max:'.TelemetryEvent::MAX_RULE_NAME_LENGTH, 'regex:'.self::SAFE_IDENTIFIER_REGEX],
            'duration_ms' => ['nullable', 'integer', 'min:0', 'max:'.TelemetryEvent::MAX_DURATION_MS],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function eventMessages(): array
    {
        return [
            'event_type.not_in' => 'Server-side submission telemetry events cannot be submitted by clients.',
        ];
    }

    private function logStorageFailure(
        string $formId,
        ?string $tenantId,
        string $driverName,
        int $eventCount,
        Throwable $exception,
    ): void {
        try {
            if (! $this->container->bound('log')) {
                return;
            }

            Log::warning('Failed to persist form telemetry batch.', [
                'form_id' => $formId,
                'tenant_id_hash' => $tenantId !== null && $tenantId !== ''
                    ? hash('sha256', $tenantId)
                    : null,
                'driver' => $driverName,
                'event_count' => $eventCount,
                'exception' => $exception::class,
            ]);
        } catch (Throwable) {
            // Telemetry failures must never fail client beacon requests.
        }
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

    private function readConfigString(string $key, string $default): string
    {
        $config = $this->resolveConfig();
        $value = $config?->get($key, $default);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    private function readAppKey(): string
    {
        $config = $this->resolveConfig();
        $value = $config?->get('app.key', '');

        return is_string($value) ? $value : '';
    }

    private function resolveConfig(): ?ConfigRepository
    {
        if ($this->config !== null) {
            return $this->config;
        }

        if (! $this->container->bound('config')) {
            return null;
        }

        return $this->container->make('config');
    }
}
