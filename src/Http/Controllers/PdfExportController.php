<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Drivers\Pdf\PdfOptions;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Security\SpamGuard;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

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
                'message' => 'The form context token is invalid or has expired.',
                'code' => InvalidContextTokenException::ERROR_CODE,
            ], InvalidContextTokenException::STATUS_CODE);
        }

        [, $form] = $resolved;
        $config = $form->getConfig();

        if (! $config->isPdfExportEnabled()) {
            return new JsonResponse([
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.errors.pdf_export_disabled',
                    'PDF export is not enabled for this form.',
                ),
                'code' => 'pdf_export_disabled',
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
        $values = $this->resolveSanitizedValues($form, $request);

        try {
            $bytes = $form->toPdf(
                values: $values,
                options: $pdfOptions,
                request: $request,
            );
        } catch (FormBuilderException $exception) {
            return new JsonResponse([
                'message' => $exception->getMessage(),
                'code' => $exception->errorCode,
            ], $exception->statusCode);
        }

        $resolvedOptions = PdfOptions::fromConfig([...$config->getPdfOptions(), ...$pdfOptions]);

        return new Response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$resolvedOptions->sanitizedFilename().'"',
            'X-Content-Type-Options' => 'nosniff',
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
     * @return array<string, mixed>
     */
    private function resolveSanitizedValues(AbstractForm $form, Request $request): array
    {
        $config = $form->getConfig();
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
            $this->serializer->stripUnauthorizedValues($form, $submittedValues, $request);

            return $submittedValues;
        }

        $authContext = [
            'user' => $request->user(),
            'record' => $record,
            'form' => $form,
            'request' => $request,
        ];

        $recordState = $this->serializer->hydrateRecordState($form, $record, $authContext);

        if (! $hasExplicitValues) {
            return $recordState;
        }

        $this->serializer->stripUnauthorizedValues($form, $submittedValues, $request);

        /** @var array<string, mixed> $merged */
        $merged = array_replace_recursive($recordState, $submittedValues);

        $serialized = $this->serializer->serialize($form, $request, encryptHistory: false);
        $readOnlyValues = $serialized['readOnlyValues'] ?? [];
        if (is_array($readOnlyValues)) {
            foreach ($readOnlyValues as $path => $authoritativeValue) {
                if (is_string($path) && $path !== '') {
                    PathResolver::set($merged, $path, $authoritativeValue);
                }
            }
        }

        $this->serializer->stripUnauthorizedValues($form, $merged, $request);

        return $merged;
    }

    private function translatedMessage(string $key, string $fallback): string
    {
        $translated = trans($key);

        return is_string($translated) && $translated !== $key ? $translated : $fallback;
    }
}
