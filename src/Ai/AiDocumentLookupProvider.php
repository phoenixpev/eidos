<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai;

use Eidos\Forms\Ai\Exceptions\AiCapabilityUnsupportedException;
use Eidos\Forms\Ai\Exceptions\AiRequestException;
use Eidos\Forms\Ai\Exceptions\AiUnavailableException;
use Eidos\Forms\Contracts\AiDriverContract;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\LookupProviderContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\DataProviders\LookupContext;
use Eidos\Forms\DataProviders\LookupResult;
use Eidos\Forms\Enums\ScanStatus;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Events\DevTools\AiExtractionCompleted;
use Eidos\Forms\Events\DevTools\AiRequestBlocked;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Persistence\TempUploadStore;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\Sanitizer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Throwable;

/**
 * F10c document-to-form autofill provider backed by AiManager.
 *
 * Always emits `meta.requiresConfirmation = true` so clients never auto-apply
 * AI-extracted values without explicit human review and confirmation.
 */
final class AiDocumentLookupProvider implements LookupProviderContract
{
    public function __construct(
        private readonly AiManager $aiManager,
        private readonly AiAccessGate $accessGate,
        private readonly AiSourcePolicy $sourcePolicy,
        private readonly AiRunRecorder $runRecorder,
        private readonly TempUploadStore $tempUploads,
        private readonly FormBuilderRegistry $registry,
        private readonly ValidatorFactory $validatorFactory,
        private readonly ?ConfigRepository $config = null,
        private readonly ?EventDispatcher $events = null,
    ) {}

    public function lookup(mixed $value, LookupContext $context): LookupResult
    {
        $startNs = hrtime(true);
        $tenantId = $context->tenantId !== null ? (string) $context->tenantId : null;
        $formId = $context->formId;
        $fieldPath = $context->fieldPath;

        if ($formId === null || $formId === '' || $fieldPath === null || $fieldPath === '') {
            throw AiRequestException::make(FormErrorCode::AiNotPermitted, 'Form context is incomplete for AI extraction.', 403);
        }

        if (! $this->registry->hasForm($formId)) {
            throw AiRequestException::make(FormErrorCode::AiNotPermitted, 'Form is not available for AI extraction.', 403);
        }

        $form = $this->registry->resolve($formId);

        if (! $this->accessGate->isAllowed($tenantId, $form)) {
            $this->dispatchBlocked($formId, $fieldPath, FormErrorCode::AiNotPermitted, $tenantId);

            throw AiRequestException::make(FormErrorCode::AiNotPermitted, 'AI extraction is not enabled for this form or tenant.', 403);
        }

        if (! $this->aiManager->isConfigured()) {
            throw AiRequestException::make(FormErrorCode::AiNotConfigured, 'No AI driver is configured.', 404);
        }

        if (! is_string($value) || trim($value) === '') {
            throw AiRequestException::make(FormErrorCode::UploadInvalid, 'A valid temporary upload token is required.', 422);
        }

        $ownerKey = $context->ownerKey;
        if ($ownerKey === null || $ownerKey === '') {
            throw AiRequestException::make(FormErrorCode::UploadInvalid, 'A valid upload owner context is required.', 422);
        }

        // 1. Resolve temp upload strictly scoped to ownerKey, formId, fieldPath, and tenantId.
        $upload = $this->tempUploads->findRecord(
            token: trim($value),
            ownerKey: $ownerKey,
            formId: $formId,
            fieldPath: $fieldPath,
            tenantId: $context->tenantId,
        );

        if ($upload === null) {
            throw AiRequestException::make(
                FormErrorCode::UploadInvalid,
                'Temporary upload was not found, expired, or does not belong to this form context.',
                422,
            );
        }

        // 2. Validate size and MIME allowlist.
        $maxBytes = $this->readIntConfig('form-builder.ai.extraction.max_bytes', 10 * 1024 * 1024);
        if ($upload->size > $maxBytes) {
            throw AiRequestException::make(
                FormErrorCode::DocumentTooLarge,
                "Document exceeds maximum allowed size of {$maxBytes} bytes.",
                413,
                ['max_bytes' => $maxBytes, 'size' => $upload->size],
            );
        }

        $allowedMimes = $this->readStringListConfig(
            'form-builder.ai.extraction.mimes',
            ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'],
        );
        $detectedMime = $upload->detected_mime ?? $upload->client_mime ?? '';
        if ($detectedMime === '' || ! in_array($detectedMime, $allowedMimes, true)) {
            throw AiRequestException::make(
                FormErrorCode::UnsupportedDocumentType,
                "Document MIME type [{$detectedMime}] is not supported for AI extraction.",
                415,
                ['mime' => $detectedMime],
            );
        }

        // 3. Enforce clean malware scan when require_clean_scan is enabled.
        $requireCleanScan = $this->config?->get('form-builder.ai.extraction.require_clean_scan', true) === true;
        if ($requireCleanScan) {
            if (in_array($upload->status, [TempUploadStatus::Processing, TempUploadStatus::Uploaded, TempUploadStatus::Scanning], true)) {
                throw AiRequestException::make(
                    FormErrorCode::ScanPending,
                    'Document malware scan is still pending.',
                    409,
                );
            }

            if ($upload->status !== TempUploadStatus::Clean && $upload->scan_status !== ScanStatus::Clean->value) {
                throw AiRequestException::make(
                    FormErrorCode::ScanFailed,
                    'Document did not pass malware scanning.',
                    422,
                );
            }
        }

        // 4. Enforce explicit consent when required.
        $requireConsent = $this->config?->get('form-builder.ai.extraction.require_consent', true) === true;
        if ($requireConsent && ($context->meta['aiConsent'] ?? false) !== true) {
            throw AiRequestException::make(
                FormErrorCode::AiConsentRequired,
                'Explicit user consent is required before sending this document to an AI provider.',
                422,
            );
        }

        // 5. Filter target fields by canSee + canEdit and source/target PII policy.
        $fieldMap = $this->indexFields($form->resolvedSchema(), '');
        $sourceField = $fieldMap[$fieldPath] ?? null;
        $extractionSpec = $sourceField !== null ? $this->readExtractSpec($sourceField) : [];
        $authContext = [
            'user' => $context->user,
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => null,
        ];
        $formAllowCategories = $this->accessGate->allowedCategoriesForForm($form);

        /** @var array<string, array{label: string, type: string, enum?: list<string>, hint?: string}> $requestFields */
        $requestFields = [];
        /** @var list<string> $dropped */
        $dropped = [];

        foreach ($context->mapsTo as $targetPath) {
            $targetField = $fieldMap[$targetPath] ?? null;
            if (! $targetField instanceof FieldContract) {
                $dropped[] = $targetPath;

                continue;
            }

            if ($targetField instanceof AbstractField && (! $targetField->canBeSeen($authContext) || ! $targetField->canBeEdited($authContext))) {
                $dropped[] = $targetPath;

                continue;
            }

            if (! $this->sourcePolicy->allowsExtractionTarget($targetField, $formAllowCategories)) {
                $dropped[] = $targetPath;

                continue;
            }

            $specEntry = $extractionSpec[$targetPath] ?? [];
            $label = is_string($specEntry['label'] ?? null)
                ? $specEntry['label']
                : ($targetField instanceof AbstractField ? $targetField->getLabel() : $targetPath);
            $type = is_string($specEntry['type'] ?? null) ? $specEntry['type'] : 'string';

            $descriptor = [
                'label' => $label,
                'type' => $type,
            ];
            if (is_array($specEntry['enum'] ?? null)) {
                $descriptor['enum'] = array_values(array_filter($specEntry['enum'], 'is_string'));
            }
            if (is_string($specEntry['hint'] ?? null) && $specEntry['hint'] !== '') {
                $descriptor['hint'] = $specEntry['hint'];
            }

            $requestFields[$targetPath] = $descriptor;
        }

        // 6. Invoke AI driver.
        $driverName = $this->aiManager->getDefaultDriver();
        $driver = $this->aiManager->driver($driverName);
        if (! $driver instanceof AiDriverContract || ! in_array(AiCapability::Extract->value, $driver->capabilities(), true)) {
            throw AiRequestException::make(
                FormErrorCode::AiCapabilityUnsupported,
                "AI driver [{$driverName}] does not support document extraction.",
                501,
            );
        }

        $inputHash = hash('sha256', $formId.'|'.$fieldPath.'|'.($upload->checksum_sha256 ?? $upload->id));
        $locale = $this->defaultLocale();
        $timeoutSeconds = $this->readIntConfig('form-builder.ai.timeout_seconds', 10);

        try {
            $result = $driver->extract([
                'disk' => $upload->disk,
                'path' => $upload->path,
                'mime' => $detectedMime,
                'fields' => $requestFields,
                'locale' => $locale,
                'timeoutSeconds' => $timeoutSeconds,
            ]);
        } catch (AiCapabilityUnsupportedException $exception) {
            throw AiRequestException::make(FormErrorCode::AiCapabilityUnsupported, $exception->getMessage(), 501);
        } catch (AiUnavailableException $exception) {
            $this->runRecorder->record(
                formKey: $formId,
                fieldPath: $fieldPath,
                capability: AiCapability::Extract,
                driver: $driverName,
                model: null,
                status: $exception->timedOut ? 'timeout' : 'failed',
                inputHash: $inputHash,
                latencyMs: $this->elapsedMs($startNs),
                tenantId: $tenantId,
                errorCode: FormErrorCode::AiUnavailable->value,
                inputBytes: $upload->size,
                actor: $context->user,
            );

            throw AiRequestException::make(FormErrorCode::AiUnavailable, $exception->getMessage(), 503);
        } catch (Throwable $exception) {
            $wrapped = AiUnavailableException::fromProviderThrowable($exception);
            $this->runRecorder->record(
                formKey: $formId,
                fieldPath: $fieldPath,
                capability: AiCapability::Extract,
                driver: $driverName,
                model: null,
                status: 'failed',
                inputHash: $inputHash,
                latencyMs: $this->elapsedMs($startNs),
                tenantId: $tenantId,
                errorCode: FormErrorCode::AiUnavailable->value,
                inputBytes: $upload->size,
                actor: $context->user,
            );

            throw AiRequestException::make(FormErrorCode::AiUnavailable, $wrapped->getMessage(), 503);
        }

        // 7. Sanitize, coerce, and validate each proposed field in isolation (failures become warnings).
        /** @var array<string, mixed> $proposedValues */
        $proposedValues = [];
        /** @var array<string, float> $confidenceMap */
        $confidenceMap = [];
        /** @var array<string, list<string>> $warnings */
        $warnings = [];
        $confidenceSum = 0.0;

        foreach ($requestFields as $path => $descriptor) {
            if (! isset($result['values'][$path])) {
                continue;
            }

            $entry = $result['values'][$path];
            $val = $entry['value'];
            $conf = $entry['confidence'];
            $targetField = $fieldMap[$path];

            $sanitizers = $targetField->getSanitizers();
            if ($sanitizers !== []) {
                $val = (new Sanitizer)->sanitizeValue($val, $sanitizers);
            }

            $val = $this->coerceValue($val, $descriptor['type']);
            $fieldWarnings = [];

            if (isset($descriptor['enum']) && $val !== null && ! in_array((string) $val, $descriptor['enum'], true)) {
                $fieldWarnings[] = 'Extracted value is not one of the allowed options.';
            }

            $rules = $targetField->getRules([]);
            if ($rules !== []) {
                $validation = $this->validatorFactory->make(['value' => $val], ['value' => $rules]);
                if ($validation->fails()) {
                    foreach ($validation->errors()->get('value') as $message) {
                        $fieldWarnings[] = $message;
                    }
                }
            }

            $proposedValues[$path] = $val;
            $confidenceMap[$path] = $conf;
            $confidenceSum += $conf;

            if ($fieldWarnings !== []) {
                $warnings[$path] = $fieldWarnings;
            }
        }

        $proposedPaths = array_keys($proposedValues);
        $confidenceAvg = $proposedPaths !== [] ? $confidenceSum / count($proposedPaths) : null;

        // 8. Record audit row (NO proposed field values persisted unless store_payloads=true) and dispatch event.
        $runId = $this->runRecorder->record(
            formKey: $formId,
            fieldPath: $fieldPath,
            capability: AiCapability::Extract,
            driver: $driverName,
            model: $result['model'],
            status: 'succeeded',
            inputHash: $inputHash,
            latencyMs: $this->elapsedMs($startNs),
            tenantId: $tenantId,
            inputBytes: $upload->size,
            proposedPaths: $proposedPaths,
            confidenceAvg: $confidenceAvg,
            actor: $context->user,
            encryptedPayload: [
                'consent' => $requireConsent ? true : ($context->meta['aiConsent'] ?? false) === true,
                'proposedPaths' => $proposedPaths,
                'droppedPaths' => $dropped,
            ],
        );

        $this->events?->dispatch(new AiExtractionCompleted(
            runId: $runId,
            formKey: $formId,
            fieldPath: $fieldPath,
            proposedPaths: $proposedPaths,
            droppedPaths: $dropped,
            tenantId: $tenantId,
        ));

        return LookupResult::found(
            values: $proposedValues,
            meta: [
                'source' => 'ai',
                'runId' => $runId,
                'requiresConfirmation' => true,
                'confidence' => $confidenceMap,
                'warnings' => $warnings,
                'dropped' => $dropped,
            ],
        );
    }

    private function coerceValue(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'number' => is_numeric($value) ? (float) $value : $value,
            'boolean' => is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $value,
            'string', 'date', 'enum' => is_scalar($value) ? (string) $value : $value,
            default => $value,
        };
    }

    /**
     * Read optional server-only extraction spec metadata without coupling to W3A FileUpload edits.
     *
     * @return array<string, array<string, mixed>>
     */
    private function readExtractSpec(FieldContract $field): array
    {
        if (! method_exists($field, 'getAiExtractConfig')) {
            return [];
        }

        $raw = $field->getAiExtractConfig();
        if (! is_array($raw) || ! isset($raw['into']) || ! is_array($raw['into'])) {
            return [];
        }

        $spec = [];
        foreach ($raw['into'] as $path => $entry) {
            if (! is_string($path)) {
                continue;
            }
            if (is_string($entry)) {
                $spec[$path] = ['label' => $entry, 'type' => 'string'];
            } elseif (is_array($entry)) {
                $spec[$path] = $entry;
            }
        }

        return $spec;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return array<string, FieldContract>
     */
    private function indexFields(array $nodes, string $prefix): array
    {
        $map = [];
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $childPrefix = match (true) {
                    $node instanceof Repeater => $this->joinPath($prefix, $node->getName()).'.*',
                    $node instanceof Group && $node->getPrefix() !== null && $node->getPrefix() !== '' => $this->joinPath($prefix, $node->getPrefix()),
                    default => $prefix,
                };
                foreach ($this->indexFields($node->getChildren(), $childPrefix) as $path => $field) {
                    $map[$path] = $field;
                }

                continue;
            }

            if ($node instanceof FieldContract) {
                $segment = $node->getPath() !== '' ? $node->getPath() : $node->getName();
                $map[$this->joinPath($prefix, $segment)] = $node;
            }
        }

        return $map;
    }

    private function dispatchBlocked(string $formKey, string $fieldPath, FormErrorCode $code, ?string $tenantId): void
    {
        $this->events?->dispatch(new AiRequestBlocked(
            formKey: $formKey,
            fieldPath: $fieldPath,
            reasonCode: $code->value,
            tenantId: $tenantId,
        ));
    }

    private function elapsedMs(int $startNs): int
    {
        return max(0, (int) round((hrtime(true) - $startNs) / 1_000_000));
    }

    private function readIntConfig(string $key, int $default): int
    {
        $raw = $this->config?->get($key, $default);

        return is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : $default);
    }

    /**
     * @param  list<string>  $default
     * @return list<string>
     */
    private function readStringListConfig(string $key, array $default): array
    {
        $raw = $this->config?->get($key, $default);
        if (! is_array($raw)) {
            return $default;
        }

        return array_values(array_filter($raw, 'is_string'));
    }

    private function defaultLocale(): string
    {
        $locale = $this->config?->get('app.locale', 'en');

        return is_string($locale) && $locale !== '' ? $locale : 'en';
    }

    private function joinPath(string $prefix, string $segment): string
    {
        if ($prefix === '') {
            return $segment;
        }

        if ($segment === '') {
            return $prefix;
        }

        return $prefix.'.'.$segment;
    }
}
