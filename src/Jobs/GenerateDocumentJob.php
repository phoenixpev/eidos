<?php

declare(strict_types=1);

namespace Eidos\Forms\Jobs;

use Eidos\Forms\Documents\DocumentGenerator;
use Eidos\Forms\Events\Documents\DocumentGenerationFailed;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormGeneratedDocument;
use Eidos\Forms\Models\FormSubmission;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queued job that renders, optionally converts, and stores a single document revision.
 *
 * Carries identifiers only (zero PII in queue payload). Re-checks submission existence
 * and non-erasure (`anonymised_at === null`) before rendering.
 */
final class GenerateDocumentJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public int $timeout = 60;

    public function __construct(
        public readonly string $documentId,
        public readonly string $submissionId,
        public readonly string $templateKey,
        public readonly int $revision,
        public readonly ?string $tenantId = null,
        public readonly ?string $envelopeId = null,
    ) {
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configuredTimeout = $container->make('config')->get('form-builder.documents.timeout_seconds', 60);
            if (is_numeric($configuredTimeout) && (int) $configuredTimeout > 0) {
                $this->timeout = (int) $configuredTimeout;
            }
        }
    }

    public function handle(
        DocumentGenerator $generator,
        FormBuilderRegistry $registry,
        ConfigRepository $config,
    ): void {
        if ($config->get('form-builder.documents.enabled', false) !== true) {
            Log::warning('form_builder.documents.job_skipped_disabled', [
                'document_id' => $this->documentId,
                'submission_id' => $this->submissionId,
                'template_key' => $this->templateKey,
                'revision' => $this->revision,
            ]);

            return;
        }

        $configuredTimeout = $config->get('form-builder.documents.timeout_seconds', 60);
        if (is_numeric($configuredTimeout) && (int) $configuredTimeout > 0) {
            $this->timeout = (int) $configuredTimeout;
        }

        $document = FormGeneratedDocument::query()
            ->forTenant($this->tenantId)
            ->whereKey($this->documentId)
            ->first();

        if (! $document instanceof FormGeneratedDocument) {
            return;
        }

        if ($document->status === FormGeneratedDocument::STATUS_COMPLETED) {
            return;
        }

        $submission = FormSubmission::query()
            ->forTenant($this->tenantId)
            ->whereKey($this->submissionId)
            ->first();

        if (! $submission instanceof FormSubmission || $submission->trashed() || $submission->anonymised_at !== null) {
            $document->status = FormGeneratedDocument::STATUS_FAILED;
            $document->error = 'submission_unavailable';
            $document->save();

            return;
        }

        $form = $this->resolveForm($submission, $registry);
        if (! $form instanceof AbstractForm) {
            $document->status = FormGeneratedDocument::STATUS_FAILED;
            $document->error = 'form_definition_unavailable';
            $document->save();

            return;
        }

        $template = $generator->resolveTemplate($form, $this->templateKey);
        if ($template === null) {
            $document->status = FormGeneratedDocument::STATUS_FAILED;
            $document->error = 'document_template_not_found';
            $document->save();

            return;
        }

        $generator->generateForRecord($document, $form, $submission, $template);
    }

    public function failed(Throwable $exception): void
    {
        $document = FormGeneratedDocument::query()
            ->withoutTenantScope()
            ->whereKey($this->documentId)
            ->first();

        if ($document instanceof FormGeneratedDocument && $document->status !== FormGeneratedDocument::STATUS_COMPLETED) {
            $document->status = FormGeneratedDocument::STATUS_FAILED;
            $document->error = 'document_job_failed: '.$exception::class;
            $document->save();

            Event::dispatch(new DocumentGenerationFailed(
                documentId: $document->id,
                submissionId: $this->submissionId,
                templateKey: $this->templateKey,
                revision: $this->revision,
                format: $document->format,
                attempts: $document->attempts,
                errorCode: 'document_job_failed',
                envelopeId: $this->envelopeId,
                tenantId: $this->tenantId,
            ));
        }

        Log::error('form_builder.documents.job_failed', [
            'document_id' => $this->documentId,
            'submission_id' => $this->submissionId,
            'template_key' => $this->templateKey,
            'revision' => $this->revision,
            'exception' => $exception::class,
        ]);
    }

    private function resolveForm(FormSubmission $submission, FormBuilderRegistry $registry): ?AbstractForm
    {
        try {
            if ($submission->form_class !== null && $submission->form_class !== '') {
                return $submission->form();
            }

            if ($registry->hasForm($submission->form_key)) {
                return $registry->resolve($submission->form_key);
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }
}
