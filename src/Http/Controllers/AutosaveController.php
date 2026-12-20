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
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FieldEncryption;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AutosaveController
{
    public function __construct(
        private readonly AutosaveManager $autosaves,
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

        $cleanValues = $this->stripPaths($values, $form->getExcludedFromAutosavePaths());
        $encryptedValues = FieldEncryption::encryptPayload($cleanValues, $form->getEncryptedPaths());

        $record = $driver->save($this->buildAutosaveKey($context), new AutosavePayload(
            payload: $encryptedValues,
            version: $form->version(),
            lastActiveStep: $lastActiveStep,
            clientTabId: $clientTabId,
            expiresAt: CarbonImmutable::now('UTC')->addHours($form->getConfig()->getAutosaveTtlHours()),
        ));

        if ($record === null) {
            return new Response('', 204);
        }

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

    private function invalidContextResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => InvalidContextTokenException::ERROR_CODE,
            'message' => 'The form context token is invalid or has expired.',
        ], InvalidContextTokenException::STATUS_CODE);
    }
}
