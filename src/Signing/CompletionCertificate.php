<?php

declare(strict_types=1);

namespace Eidos\Forms\Signing;

use Carbon\CarbonImmutable;
use Eidos\Forms\Drivers\Pdf\PdfManager;
use Eidos\Forms\Drivers\Pdf\PdfOptions;
use Eidos\Forms\Events\Signing\CompletionCertificateGenerated;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Models\FormGeneratedDocument;
use Eidos\Forms\Models\FormSigningEnvelope;
use Eidos\Forms\Models\FormSigningEvent;
use Eidos\Forms\Models\FormSigningSigner;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Support\Redactor;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Generates and stores a tamper-evident completion certificate PDF for a completed signing envelope.
 */
final class CompletionCertificate
{
    private readonly Container $container;

    private readonly ConfigRepository $config;

    public function __construct(
        private readonly PdfManager $pdfs,
        private readonly SigningAuditLog $auditLog,
        ?ConfigRepository $config = null,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
        $this->config = $config ?? $this->container->make(ConfigRepository::class);
    }

    public function generate(
        FormSigningEnvelope $envelope,
        FormSubmission $submission,
        ?string $label = null,
        ?string $submissionTimezone = null,
    ): FormGeneratedDocument {
        $envelope->loadMissing(['signers', 'finalDocument', 'frozenDocument']);

        $events = FormSigningEvent::query()
            ->withoutTenantScope()
            ->where('envelope_id', $envelope->id)
            ->orderBy('id')
            ->get();

        $verification = $this->auditLog->verify($envelope);
        $tz = $submissionTimezone !== null && trim($submissionTimezone) !== '' ? trim($submissionTimezone) : 'UTC';
        $recordIpMode = $this->recordIpMode();

        $signerRows = [];
        foreach ($envelope->signers as $signer) {
            $signerRows[] = [
                'role' => $signer->role,
                'name' => $this->safeStringAttribute($signer, 'name'),
                'maskedEmail' => $signer->maskedRecipient(),
                'status' => $signer->status,
                'viewedAtUtc' => $signer->viewed_at?->setTimezone('UTC')->format('Y-m-d H:i:s \U\T\C'),
                'viewedAtLocal' => $signer->viewed_at?->setTimezone($tz)->format('Y-m-d H:i:s T'),
                'signedAtUtc' => $signer->signed_at?->setTimezone('UTC')->format('Y-m-d H:i:s \U\T\C'),
                'signedAtLocal' => $signer->signed_at?->setTimezone($tz)->format('Y-m-d H:i:s T'),
                'ip' => $recordIpMode === 'none' ? null : $this->safeStringAttribute($signer, 'ip'),
                'userAgent' => $signer->user_agent,
                'consentText' => $signer->consent_text,
            ];
        }

        $eventRows = [];
        foreach ($events as $event) {
            $eventRows[] = [
                'id' => $event->id,
                'type' => $event->type,
                'actorLabel' => $event->actor_label ?? 'system',
                'createdAtUtc' => $event->created_at?->setTimezone('UTC')->format('Y-m-d H:i:s \U\T\C') ?? '',
                'prevHash' => $event->prev_hash ?? 'GENESIS',
                'hash' => $event->hash,
            ];
        }

        $envelopeLabel = $label !== null && trim($label) !== '' ? trim($label) : $envelope->baseEnvelopeKey();
        $finalSha256 = $envelope->finalDocument !== null
            ? $envelope->finalDocument->sha256
            : ($envelope->frozenDocument !== null ? $envelope->frozenDocument->sha256 : null);
        $completedAt = ($envelope->completed_at ?? CarbonImmutable::now('UTC'))->setTimezone('UTC');

        $viewData = [
            'envelopeId' => $envelope->id,
            'envelopeKey' => $envelope->baseEnvelopeKey(),
            'envelopeLabel' => $envelopeLabel,
            'submissionReference' => $submission->reference,
            'contentHash' => $envelope->content_hash,
            'finalDocumentSha256' => $finalSha256,
            'completedAtUtc' => $completedAt->format('Y-m-d H:i:s \U\T\C'),
            'completedAtLocal' => $completedAt->setTimezone($tz)->format('Y-m-d H:i:s T'),
            'recordIpMode' => $recordIpMode,
            'chainValid' => $verification['valid'],
            'chainEventCount' => $verification['eventCount'],
            'signers' => $signerRows,
            'events' => $eventRows,
        ];

        $html = $this->renderView($viewData);
        $configuredDriver = $this->config->get('form-builder.signing.certificate.pdf_driver');
        $driverName = is_string($configuredDriver) && trim($configuredDriver) !== '' ? trim($configuredDriver) : null;
        $pdfDriver = $this->pdfs->driver($driverName);

        $filename = 'certificate-'.$submission->reference.'-'.$envelope->baseEnvelopeKey().'.pdf';
        $options = PdfOptions::fromConfig([
            'title' => "Certificate of Completion — {$envelopeLabel}",
            'filename' => $filename,
        ]);

        $pdfBytes = $pdfDriver->render($html, $options);
        if ($pdfBytes === '') {
            throw new FormBuilderException('Completion certificate PDF driver returned empty output.', 'certificate_render_failed', 500);
        }

        $disk = $this->outputDisk();
        $tenantSegment = $submission->tenant_id !== null && preg_match('/\A[A-Za-z0-9][A-Za-z0-9:.-]{0,63}\z/', $submission->tenant_id) === 1 && ! str_contains($submission->tenant_id, '..')
            ? $submission->tenant_id
            : 'global';
        $path = "form-builder/certificates/{$tenantSegment}/{$submission->reference}/{$envelope->id}.pdf";
        $sha256 = hash('sha256', $pdfBytes);
        $sizeBytes = strlen($pdfBytes);
        $now = CarbonImmutable::now('UTC');

        Storage::disk($disk)->put($path, $pdfBytes, ['visibility' => 'private']);

        $revision = $this->nextCertificateRevision($submission->id);

        $document = new FormGeneratedDocument;
        $document->fill([
            'tenant_id' => $envelope->tenant_id,
            'submission_id' => $submission->id,
            'envelope_id' => $envelope->id,
            'template_key' => FormGeneratedDocument::CERTIFICATE_TEMPLATE_KEY,
            'kind' => FormGeneratedDocument::KIND_CERTIFICATE,
            'revision' => $revision,
            'format' => 'pdf',
            'disk' => $disk,
            'path' => $path,
            'filename' => $filename,
            'mime' => 'application/pdf',
            'size_bytes' => $sizeBytes,
            'sha256' => $sha256,
            'schema_hash' => $submission->schema_hash !== '' ? $submission->schema_hash : null,
            'status' => FormGeneratedDocument::STATUS_COMPLETED,
            'attempts' => 1,
            'generated_at' => $now,
        ]);
        $document->save();

        $envelope->certificate_document_id = $document->id;
        $envelope->save();

        $this->auditLog->append(
            envelope: $envelope,
            type: FormSigningEvent::TYPE_CERTIFICATE_GENERATED,
            actorLabel: 'system',
            meta: [
                'document_id' => $document->id,
                'sha256' => $sha256,
                'size_bytes' => $sizeBytes,
            ],
        );

        Event::dispatch(new CompletionCertificateGenerated(
            envelopeId: $envelope->id,
            documentId: $document->id,
            sha256: $sha256,
            sizeBytes: $sizeBytes,
            tenantId: $envelope->tenant_id,
        ));

        return $document;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function renderView(array $data): string
    {
        $viewName = $this->config->get('form-builder.signing.certificate.view', 'form-builder::signing.certificate');
        if (is_string($viewName) && trim($viewName) !== '' && $this->container->bound('view')) {
            /** @var ViewFactory $views */
            $views = $this->container->make('view');
            if ($views->exists($viewName)) {
                return $views->make($viewName, $data)->render();
            }
        }

        $bladePath = dirname(__DIR__, 2).'/resources/views/signing/certificate.blade.php';
        if (is_file($bladePath) && $this->container->bound('view')) {
            /** @var ViewFactory $views */
            $views = $this->container->make('view');

            return $views->file($bladePath, $data)->render();
        }

        return $this->renderFallbackHtml($data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function renderFallbackHtml(array $data): string
    {
        $e = static fn (mixed $value): string => htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Certificate of Completion</title></head><body>'
            .'<h1>Certificate of Completion</h1>'
            .'<p>Envelope: '.$e($data['envelopeLabel'] ?? '').' ('.$e($data['envelopeId'] ?? '').')</p>'
            .'<p>Content Hash: '.$e($data['contentHash'] ?? '').'</p>'
            .'<p>Chain Verified: '.(($data['chainValid'] ?? false) ? 'Yes' : 'No').'</p>'
            .'</body></html>';
    }

    private function safeStringAttribute(FormSigningSigner $signer, string $attribute): ?string
    {
        try {
            $value = $signer->getAttribute($attribute);

            return is_string($value) && $value !== '' ? $value : null;
        } catch (Throwable) {
            return Redactor::MASK;
        }
    }

    private function nextCertificateRevision(string $submissionId): int
    {
        $max = FormGeneratedDocument::query()
            ->withoutTenantScope()
            ->where('submission_id', $submissionId)
            ->where('template_key', FormGeneratedDocument::CERTIFICATE_TEMPLATE_KEY)
            ->max('revision');

        return is_numeric($max) ? ((int) $max) + 1 : 1;
    }

    private function outputDisk(): string
    {
        $disk = $this->config->get('form-builder.documents.output_disk', 'local');

        return is_string($disk) && trim($disk) !== '' ? trim($disk) : 'local';
    }

    private function recordIpMode(): string
    {
        $raw = $this->config->get('form-builder.signing.record_ip', 'encrypted');
        if ($raw === false) {
            return 'none';
        }
        if ($raw === true) {
            return 'encrypted';
        }
        $mode = is_string($raw) ? strtolower(trim($raw)) : 'encrypted';

        return in_array($mode, ['encrypted', 'hash', 'none'], true) ? $mode : 'encrypted';
    }
}
