<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Contracts\TelemetryDriverContract;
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
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use UnexpectedValueException;

final class TelemetryController
{
    /** @var list<string> */
    private const ALLOWED_KEYS = [
        'event_type',
        'step_name',
        'field_path',
        'rule_name',
        'duration_ms',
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
                'message' => 'The form context token is invalid or has expired.',
                'code' => InvalidContextTokenException::ERROR_CODE,
            ], InvalidContextTokenException::STATUS_CODE);
        }

        [$context, $form] = $resolved;
        $payload = $request->all();

        $unexpectedKeys = [];
        foreach (array_keys($payload) as $key) {
            $keyStr = (string) $key;
            if (! in_array($keyStr, self::ALLOWED_KEYS, true)) {
                $unexpectedKeys[] = $keyStr;
            }
        }

        if ($unexpectedKeys !== []) {
            $errors = [];
            foreach ($unexpectedKeys as $unexpectedKey) {
                $errors[$unexpectedKey] = ["Unexpected telemetry field [{$unexpectedKey}] is not allowed."];
            }

            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $errors,
            ], 422);
        }

        $validator = $this->validatorFactory->make($payload, [
            'event_type' => ['required', 'string', Rule::enum(TelemetryEventType::class)],
            'step_name' => ['nullable', 'string', 'max:'.TelemetryEvent::MAX_STEP_NAME_LENGTH],
            'field_path' => ['nullable', 'string', 'max:'.TelemetryEvent::MAX_FIELD_PATH_LENGTH],
            'rule_name' => ['nullable', 'string', 'max:'.TelemetryEvent::MAX_RULE_NAME_LENGTH],
            'duration_ms' => ['nullable', 'integer', 'min:0', 'max:'.TelemetryEvent::MAX_DURATION_MS],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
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

        $validated = $validator->validated();
        $rawEventType = is_string($validated['event_type'] ?? null) ? $validated['event_type'] : '';
        $eventType = TelemetryEventType::from($rawEventType);

        $sessionHash = null;
        if ($request->hasSession()) {
            $sessionId = $request->session()->getId();
            if ($sessionId !== '') {
                $sessionHash = TelemetryEvent::hashSession($sessionId, $this->readAppKey());
            }
        }

        $durationRaw = $validated['duration_ms'] ?? null;
        $durationMs = is_int($durationRaw) ? $durationRaw : (is_numeric($durationRaw) ? (int) $durationRaw : null);

        $event = new TelemetryEvent(
            formKey: $form->id(),
            eventType: $eventType,
            formVersion: $form->version(),
            tenantId: TenantContext::normalize($context->tenantId),
            stepName: is_string($validated['step_name'] ?? null) ? $validated['step_name'] : null,
            fieldPath: is_string($validated['field_path'] ?? null) ? $validated['field_path'] : null,
            ruleName: is_string($validated['rule_name'] ?? null) ? $validated['rule_name'] : null,
            durationMs: $durationMs,
            sessionHash: $sessionHash,
        );

        $driver = $this->telemetryManager->driver($driverName);
        if (! $driver instanceof TelemetryDriverContract) {
            throw new UnexpectedValueException('Configured telemetry driver must implement '.TelemetryDriverContract::class.'.');
        }

        $driver->record($event);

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
