<?php

declare(strict_types=1);

namespace Eidos\Forms\Notifications;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\PdfDriverContract;
use Eidos\Forms\Contracts\SchemaArchiveContract;
use Eidos\Forms\Drivers\Pdf\PdfManager;
use Eidos\Forms\Drivers\Pdf\PdfOptions;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Events\ReceiptPdfGenerated;
use Eidos\Forms\Export\FormHtmlRenderer;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use UnexpectedValueException;

/**
 * Generates submitter receipt PDFs using the submission's historical schema (when archived),
 * redacting `redacted()`/`sensitive()`/`PasswordInput` fields and omitting `encrypted()` fields
 * unless `receipts.pdf.include_encrypted` is enabled.
 */
final class ReceiptPdfRenderer
{
    private readonly Container $container;

    private readonly ConfigRepository $config;

    public function __construct(
        private readonly PdfManager $pdfs,
        private readonly FormHtmlRenderer $htmlRenderer,
        ?ConfigRepository $config = null,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
        $this->config = $config ?? $this->container->make(ConfigRepository::class);
    }

    /**
     * Render raw PDF bytes for a submission receipt.
     *
     * @param  array<string, mixed>  $options
     * @return array{bytes: string, filename: string, tooLarge: bool, maxBytes: int}
     */
    public function render(
        AbstractForm $form,
        FormSubmission $submission,
        ?string $filenamePattern = null,
        array $options = [],
    ): array {
        $includeEncrypted = $this->config->get('form-builder.receipts.pdf.include_encrypted', false) === true;
        $maxMbRaw = $this->config->get('form-builder.receipts.pdf.max_mb', 10);
        $maxMb = is_int($maxMbRaw) && $maxMbRaw > 0
            ? $maxMbRaw
            : (is_numeric($maxMbRaw) && (int) $maxMbRaw > 0 ? (int) $maxMbRaw : 10);
        $maxBytes = $maxMb * 1024 * 1024;

        $metadata = AnswerPipingRenderer::collectFieldMetadata($form, recipient: null);
        $values = $submission->values(viewer: null);
        $encryptedPaths = $metadata['encrypted'];
        $redactedPaths = $metadata['redacted'];

        $schemaNodes = $this->resolveSchemaNodes($form, $submission);
        if (! $includeEncrypted && $encryptedPaths !== []) {
            $values = PathResolver::forgetAtPaths($values, $encryptedPaths);
            $schemaNodes = $this->stripEncryptedNodes($schemaNodes, $encryptedPaths, '');
        }

        // Scrub any remaining encryption wrapper markers defensively before rendering.
        $cleaned = FieldEncryption::stripMarkers($values);
        /** @var array<string, mixed> $safeValues */
        $safeValues = is_array($cleaned) ? $cleaned : [];

        $formLabel = Str::headline($form->id());
        $submittedAt = $submission->submitted_at ?? CarbonImmutable::now('UTC');
        $timezone = $form->getConfig()->getTimezone();
        $submittedDisplay = $submittedAt->setTimezone($timezone)->format('Y-m-d H:i T');
        $generatedDisplay = CarbonImmutable::now('UTC')->setTimezone($timezone)->format('Y-m-d H:i T');

        $headerHtml = '<div style="font-size:9pt;color:#4b5563;width:100%;display:flex;justify-content:space-between;">'
            .'<span>'.htmlspecialchars($formLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</span>'
            .'<span>Ref: '.htmlspecialchars($submission->reference, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').' &middot; '
            .htmlspecialchars($submittedDisplay, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</span>'
            .'</div>';

        $footerHtml = '<div style="font-size:8pt;color:#6b7280;width:100%;text-align:center;">'
            .'Generated on '.htmlspecialchars($generatedDisplay, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            .'</div>';

        $filename = $this->resolveFilename($submission, $filenamePattern);
        $pdfOptions = PdfOptions::fromConfig([
            ...$form->getConfig()->getPdfOptions(),
            ...$options,
            'title' => "{$formLabel} ({$submission->reference})",
            'filename' => $filename,
            'headerHtml' => $headerHtml,
            'footerHtml' => $footerHtml,
        ]);

        $html = $this->htmlRenderer->render(
            nodes: $schemaNodes,
            values: $safeValues,
            title: "{$formLabel} ({$submission->reference})",
            redactedPaths: $redactedPaths,
            options: $pdfOptions,
        );

        $configuredDriver = $this->config->get('form-builder.receipts.pdf.driver');
        $driverName = is_string($configuredDriver) && trim($configuredDriver) !== ''
            ? trim($configuredDriver)
            : $form->getConfig()->getPdfDriver();

        $driver = $this->pdfs->driver($driverName);
        if (! $driver instanceof PdfDriverContract) {
            throw new UnexpectedValueException('Configured receipt PDF driver must implement '.PdfDriverContract::class.'.');
        }

        $bytes = $driver->render($html, $pdfOptions);
        $length = strlen($bytes);

        Event::dispatch(new ReceiptPdfGenerated(
            submissionId: $submission->id,
            reference: $submission->reference,
            formKey: $submission->form_key,
            bytesLength: $length,
            tenantId: $submission->tenant_id,
        ));

        return [
            'bytes' => $bytes,
            'filename' => $pdfOptions->sanitizedFilename(),
            'tooLarge' => $length > $maxBytes,
            'maxBytes' => $maxBytes,
        ];
    }

    public function resolveFilename(FormSubmission $submission, ?string $pattern = null): string
    {
        $template = $pattern !== null && trim($pattern) !== ''
            ? trim($pattern)
            : 'submission-{reference}.pdf';

        $replaced = str_replace('{reference}', $submission->reference, $template);
        $sanitized = preg_replace('/[^\x20-\x7E]+|[\/\\\\";:*?<>|]+/', '-', $replaced);
        $trimmed = is_string($sanitized) ? trim($sanitized, ' .-') : '';
        if ($trimmed === '') {
            return 'submission-'.$submission->reference.'.pdf';
        }

        return str_ends_with(strtolower($trimmed), '.pdf') ? $trimmed : $trimmed.'.pdf';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function resolveSchemaNodes(AbstractForm $form, FormSubmission $submission): array
    {
        if ($submission->schema_hash !== '' && $this->container->bound(SchemaArchiveContract::class)) {
            $archive = $this->container->make(SchemaArchiveContract::class);
            $archived = $archive->find($submission->schema_hash);
            $archivedNodes = $archived?->compiledSchema['nodes'] ?? null;
            if (is_array($archivedNodes)) {
                /** @var list<array<string, mixed>> $normalized */
                $normalized = [];
                foreach ($archivedNodes as $node) {
                    if (is_array($node)) {
                        /** @var array<string, mixed> $node */
                        $normalized[] = $node;
                    }
                }
                if ($normalized !== []) {
                    return $normalized;
                }
            }
        }

        $previousMode = $form->getConfig()->getMode();
        $form->mode(FormMode::View);

        try {
            $serializer = $this->container->make(SchemaSerializer::class);
            $serialized = $serializer->serialize($form, request: null, encryptHistory: false);
        } finally {
            $form->mode($previousMode);
        }

        $nodes = $serialized['schema'] ?? [];
        if (! is_array($nodes)) {
            return [];
        }

        /** @var list<array<string, mixed>> $normalized */
        $normalized = [];
        foreach ($nodes as $node) {
            if (is_array($node)) {
                /** @var array<string, mixed> $node */
                $normalized[] = $node;
            }
        }

        return $normalized;
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  list<string>  $encryptedPaths
     * @return list<array<string, mixed>>
     */
    private function stripEncryptedNodes(array $nodes, array $encryptedPaths, string $prefix): array
    {
        $filtered = [];

        foreach ($nodes as $node) {
            $nodeType = is_string($node['nodeType'] ?? null) ? $node['nodeType'] : 'field';
            $name = is_string($node['name'] ?? null) ? $node['name'] : '';
            $nodePath = is_string($node['path'] ?? null) && $node['path'] !== '' ? $node['path'] : $name;
            $effectivePath = $prefix !== '' && $nodePath !== '' ? $prefix.'.'.$nodePath : $nodePath;

            if ($nodeType === 'container') {
                $component = is_string($node['component'] ?? null) ? $node['component'] : '';
                if ($this->isEncryptedPath($effectivePath, $encryptedPaths)) {
                    continue;
                }

                $children = is_array($node['children'] ?? null) ? $node['children'] : [];
                /** @var list<array<string, mixed>> $typedChildren */
                $typedChildren = [];
                foreach ($children as $child) {
                    if (is_array($child)) {
                        /** @var array<string, mixed> $child */
                        $typedChildren[] = $child;
                    }
                }

                $nextPrefix = ($component === 'repeater' || $component === 'table_repeater') && $effectivePath !== ''
                    ? $effectivePath.'.*'
                    : $prefix;

                $node['children'] = $this->stripEncryptedNodes($typedChildren, $encryptedPaths, $nextPrefix);
                $filtered[] = $node;

                continue;
            }

            if ($nodeType === 'field') {
                $props = is_array($node['props'] ?? null) ? $node['props'] : [];
                if (
                    ($props['encrypted'] ?? false) === true
                    || ($node['encrypted'] ?? false) === true
                    || $this->isEncryptedPath($effectivePath, $encryptedPaths)
                    || $this->isEncryptedPath($nodePath, $encryptedPaths)
                ) {
                    continue;
                }
            }

            $filtered[] = $node;
        }

        return $filtered;
    }

    /**
     * @param  list<string>  $encryptedPaths
     */
    private function isEncryptedPath(string $path, array $encryptedPaths): bool
    {
        if ($path === '') {
            return false;
        }

        if (in_array($path, $encryptedPaths, true)) {
            return true;
        }

        $wildcard = preg_replace('/(?<=\.)\d+(?=\.|$)/', '*', $path);

        return is_string($wildcard) && in_array($wildcard, $encryptedPaths, true);
    }
}
