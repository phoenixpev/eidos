<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Drivers\Pdf\PdfOptions;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Security\SpamGuard;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FeatureFlagGate;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class PdfExportController
{
    /** @var list<string> */
    private const ALLOWED_OPTION_KEYS = ['paper', 'orientation', 'title', 'filename'];

    public function __construct(
        private readonly Container $container,
        private readonly ValidatorFactory $validatorFactory,
        private readonly SchemaSerializer $serializer,
        private readonly SpamGuard $spamGuard,
    ) {}

    public function __invoke(Request $request, string $formKey): Response
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.errors.invalid_context_token',
                    'The form context token is invalid or has expired.',
                ),
            ], InvalidContextTokenException::STATUS_CODE);
        }

        [$context, $form] = $resolved;
        $config = $form->getConfig();

        if (! $config->isPdfExportEnabled()) {
            return new JsonResponse([
                'error' => 'pdf_export_disabled',
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.errors.pdf_export_disabled',
                    'PDF export is not enabled for this form.',
                ),
            ], 403);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'values' => ['sometimes', 'array'],
            'options' => ['sometimes', 'array'],
            'options.paper' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9\-]+$/'],
            'options.orientation' => ['sometimes', 'nullable', 'string', 'in:portrait,landscape'],
            'options.title' => ['sometimes', 'nullable', 'string', 'max:200'],
            'options.filename' => ['sometimes', 'nullable', 'string', 'max:180'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $pdfOptions = $this->extractSafeOptions($request);
        $authContext = [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];
        $effective = $this->serializer->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $authContext,
            tenantId: $context->tenantId,
            resolveTenant: false,
        );
        $effectiveConfig = $effective['config'];
        $serialized = $this->serializer->serialize(
            $form,
            $request,
            encryptHistory: false,
            preResolvedEffective: $effective,
        );
        $values = $this->resolveSanitizedValues($form, $request, $serialized, $effective, $authContext);
        $driverName = $this->resolveDriverName($effectiveConfig->getPdfDriver());

        try {
            $bytes = $form->toPdf(
                values: $values,
                options: $pdfOptions,
                request: $request,
                preSerialized: $serialized,
                preResolvedEffective: $effective,
            );
        } catch (FormBuilderException $exception) {
            $statusCode = $exception->statusCode >= 400 && $exception->statusCode <= 599
                ? $exception->statusCode
                : 500;

            $this->logRenderFailure(
                level: $statusCode >= 500 ? 'error' : 'warning',
                formId: $form->id(),
                tenantId: $context->tenantId,
                driverName: $driverName,
                errorCode: $exception->errorCode,
                statusCode: $statusCode,
                exception: $exception,
            );

            return new JsonResponse([
                'error' => $exception->errorCode,
                'message' => $this->clientSafePdfErrorMessage($exception->errorCode),
            ], $statusCode);
        } catch (Throwable $exception) {
            $this->logRenderFailure(
                level: 'error',
                formId: $form->id(),
                tenantId: $context->tenantId,
                driverName: $driverName,
                errorCode: 'pdf_render_failed',
                statusCode: 500,
                exception: $exception,
            );

            return new JsonResponse([
                'error' => 'pdf_render_failed',
                'message' => $this->clientSafePdfErrorMessage('pdf_render_failed'),
            ], 500);
        }

        $resolvedOptions = PdfOptions::fromConfig([...$effectiveConfig->getPdfOptions(), ...$pdfOptions]);

        return new Response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$resolvedOptions->sanitizedFilename().'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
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

    /**
     * @return array<string, mixed>
     */
    private function extractSafeOptions(Request $request): array
    {
        $rawOptions = $request->input('options');
        if (! is_array($rawOptions)) {
            return [];
        }

        $safe = [];
        foreach (self::ALLOWED_OPTION_KEYS as $key) {
            if (! array_key_exists($key, $rawOptions)) {
                continue;
            }

            $value = $rawOptions[$key];
            if (is_string($value) && trim($value) !== '') {
                $safe[$key] = trim($value);
            }
        }

        return $safe;
    }

    /**
     * @param  array<string, mixed>  $serialized
     * @param  array{
     *     rawNodes: list<NodeContract>,
     *     nodes: list<NodeContract>,
     *     config: FormConfig,
     *     version: int,
     *     driverFingerprint: string,
     *     prunedPaths: list<string>,
     *     featureGate: FeatureFlagGate|null,
     *     featureScope: mixed,
     * }  $effective
     * @param  array<string, mixed>  $authContext
     * @return array<string, mixed>
     */
    private function resolveSanitizedValues(
        AbstractForm $form,
        Request $request,
        array $serialized,
        array $effective,
        array $authContext,
    ): array {
        $config = $effective['config'];
        $internalKeys = array_values(array_unique([
            ...AbstractForm::INTERNAL_KEYS,
            ...$this->spamGuard->internalKeys($config->getSpamOverrides()),
        ]));

        $hasExplicitValues = $request->has('values');
        $rawValues = $hasExplicitValues
            ? $request->input('values')
            : $request->except([...$internalKeys, 'options']);

        /** @var array<string, mixed> $submittedValues */
        $submittedValues = [];
        if (is_array($rawValues)) {
            foreach ($rawValues as $key => $value) {
                if (is_string($key) && ! in_array($key, $internalKeys, true)) {
                    $submittedValues[$key] = $value;
                }
            }
        }

        $record = $form->getRecord();
        if ($record === null) {
            $this->serializer->stripUnauthorizedValuesWithEffective($effective, $authContext, $submittedValues);

            return $submittedValues;
        }

        $recordState = $this->serializer->hydrateRecordStateFromNodes($effective['nodes'], $record, $authContext);

        if (! $hasExplicitValues) {
            return $recordState;
        }

        $this->serializer->stripUnauthorizedValuesWithEffective($effective, $authContext, $submittedValues);

        $merged = $this->serializer->mergeArraysRecursive($recordState, $submittedValues);

        $readOnlyValues = $serialized['readOnlyValues'] ?? [];
        if (is_array($readOnlyValues)) {
            foreach ($readOnlyValues as $path => $authoritativeValue) {
                if (is_string($path) && $path !== '') {
                    PathResolver::set($merged, $path, $authoritativeValue);
                }
            }
        }

        $this->serializer->stripUnauthorizedValuesWithEffective($effective, $authContext, $merged);

        return $merged;
    }

    private function clientSafePdfErrorMessage(string $errorCode): string
    {
        return match ($errorCode) {
            'pdf_driver_not_configured' => $this->translatedMessage(
                'form-builder::form-builder.errors.pdf_driver_not_configured',
                'PDF export driver is not configured.',
            ),
            'pdf_too_large' => $this->translatedMessage(
                'form-builder::form-builder.errors.pdf_too_large',
                'The generated PDF exceeds the maximum allowed size.',
            ),
            default => $this->translatedMessage(
                'form-builder::form-builder.errors.pdf_render_failed',
                'The PDF could not be generated. Please try again.',
            ),
        };
    }

    private function logRenderFailure(
        string $level,
        string $formId,
        int|string|null $tenantId,
        string $driverName,
        string $errorCode,
        int $statusCode,
        Throwable $exception,
    ): void {
        try {
            if (! $this->container->bound('log')) {
                return;
            }

            $previous = $exception->getPrevious();
            $context = [
                'form_id' => $formId,
                'tenant_id_hash' => $tenantId !== null && (string) $tenantId !== ''
                    ? hash('sha256', (string) $tenantId)
                    : null,
                'driver' => $driverName,
                'error_code' => $errorCode,
                'status_code' => $statusCode,
                'exception' => $exception::class,
                'previous' => $previous !== null ? $previous::class : null,
            ];

            if ($exception instanceof FormBuilderException && array_key_exists('status', $exception->context())) {
                $context['upstream_status'] = $exception->context()['status'];
            }

            if ($level === 'error') {
                Log::error('PDF export failed.', $context);
            } else {
                Log::warning('PDF export failed.', $context);
            }
        } catch (Throwable) {
            // Logging failure must never break HTTP error mapping.
        }
    }

    private function resolveDriverName(?string $formDriver): string
    {
        if ($formDriver !== null && $formDriver !== '') {
            return $formDriver;
        }

        if ($this->container->bound('config')) {
            $configured = $this->container->make('config')->get('form-builder.pdf.driver', 'null');
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return 'null';
    }

    private function translatedMessage(string $key, string $fallback): string
    {
        $translated = trans($key);

        return is_string($translated) && $translated !== $key ? $translated : $fallback;
    }
}
