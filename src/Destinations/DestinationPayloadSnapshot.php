<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

use Carbon\CarbonImmutable;
use stdClass;

final readonly class DestinationPayloadSnapshot
{
    public const PAYLOAD_VERSION = '2026-12-01';

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array{field: string, index: int, disk: string, path: string, name: string, mime: string, size: int}>  $files
     * @param  list<string>  $excludedFields
     * @param  array{from: string|null, to: string|null, actor: string|null}|null  $transition
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public DestinationEvent $event,
        public string $formKey,
        public ?int $formVersion,
        public ?string $schemaHash,
        public array $data,
        public ?string $tenantId = null,
        public ?string $submissionId = null,
        public ?string $submissionReference = null,
        public ?string $submissionStatus = null,
        public ?CarbonImmutable $submittedAt = null,
        public ?string $locale = null,
        public string $subjectRef = '',
        public string $subjectRevision = '0',
        public array $files = [],
        public array $excludedFields = [],
        public ?array $transition = null,
        public array $meta = [],
        public ?CarbonImmutable $occurredAt = null,
        public string $triggeredBy = 'system',
        public ?string $deliveryId = null,
    ) {}

    public function withDeliveryId(string $deliveryId): self
    {
        return new self(
            event: $this->event,
            formKey: $this->formKey,
            formVersion: $this->formVersion,
            schemaHash: $this->schemaHash,
            data: $this->data,
            tenantId: $this->tenantId,
            submissionId: $this->submissionId,
            submissionReference: $this->submissionReference,
            submissionStatus: $this->submissionStatus,
            submittedAt: $this->submittedAt,
            locale: $this->locale,
            subjectRef: $this->subjectRef,
            subjectRevision: $this->subjectRevision,
            files: $this->files,
            excludedFields: $this->excludedFields,
            transition: $this->transition,
            meta: $this->meta,
            occurredAt: $this->occurredAt,
            triggeredBy: $this->triggeredBy,
            deliveryId: $deliveryId,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $excludedFields
     * @param  list<array{field: string, index: int, disk: string, path: string, name: string, mime: string, size: int}>|null  $files
     */
    public function withFilteredData(array $data, array $excludedFields, ?array $files = null): self
    {
        return new self(
            event: $this->event,
            formKey: $this->formKey,
            formVersion: $this->formVersion,
            schemaHash: $this->schemaHash,
            data: $data,
            tenantId: $this->tenantId,
            submissionId: $this->submissionId,
            submissionReference: $this->submissionReference,
            submissionStatus: $this->submissionStatus,
            submittedAt: $this->submittedAt,
            locale: $this->locale,
            subjectRef: $this->subjectRef,
            subjectRevision: $this->subjectRevision,
            files: $files ?? $this->files,
            excludedFields: $excludedFields,
            transition: $this->transition,
            meta: $this->meta,
            occurredAt: $this->occurredAt,
            triggeredBy: $this->triggeredBy,
            deliveryId: $this->deliveryId,
        );
    }

    /**
     * Resolve dot-accessible metadata allowed in `Map::meta()`.
     */
    public function metaValue(string $key): mixed
    {
        return match ($key) {
            'submission.id' => $this->submissionId,
            'submission.reference' => $this->submissionReference,
            'submission.submitted_at' => $this->submittedAt?->toIso8601String(),
            'submission.status' => $this->submissionStatus,
            'form.key' => $this->formKey,
            'form.version' => $this->formVersion,
            'form.schema_hash' => $this->schemaHash,
            'tenant_id' => $this->tenantId,
            'delivery.id' => $this->deliveryId,
            'locale' => $this->locale,
            'event' => $this->event->value,
            default => $this->meta[$key] ?? null,
        };
    }

    /**
     * Collect all string values of length >= $minLength from submitted data for provider error scrubbing.
     *
     * @return list<string>
     */
    public function submittedStringsForScrubbing(int $minLength = 4): array
    {
        /** @var array<string, true> $collected */
        $collected = [];
        $this->collectStrings($this->data, $minLength, $collected);

        return array_keys($collected);
    }

    /**
     * Build the canonical E03 webhook payload envelope (`payload_version` 2026-12-01).
     *
     * @param  list<array{field: string, index: int, name: string, mime: string, size: int, url: string, url_expires_at: string}>  $resolvedFiles
     * @return array<string, mixed>
     */
    public function toWebhookEnvelope(string $deliveryId, array $resolvedFiles = []): array
    {
        $occurredAt = ($this->occurredAt ?? CarbonImmutable::now('UTC'))->toIso8601ZuluString();

        $envelope = [
            'id' => $deliveryId,
            'event' => $this->event->value,
            'payload_version' => self::PAYLOAD_VERSION,
            'occurred_at' => $occurredAt,
            'tenant_id' => $this->tenantId,
            'form' => [
                'key' => $this->formKey,
                'version' => $this->formVersion,
                'schema_hash' => $this->schemaHash,
            ],
            'submission' => $this->submissionId !== null || $this->submissionReference !== null
                ? [
                    'id' => $this->submissionId,
                    'reference' => $this->submissionReference,
                    'status' => $this->submissionStatus,
                    'submitted_at' => $this->submittedAt?->toIso8601ZuluString(),
                    'locale' => $this->locale,
                ]
                : null,
        ];

        if ($this->event === DestinationEvent::SubmissionErased) {
            return $envelope;
        }

        if ($this->event === DestinationEvent::SubmissionStatusChanged && $this->transition !== null) {
            $envelope['transition'] = $this->transition;
        }

        $envelope['data'] = $this->data === [] ? new stdClass : $this->data;
        $envelope['files'] = $resolvedFiles;
        $envelope['excluded_fields'] = array_values(array_unique($this->excludedFields));

        return $envelope;
    }

    /**
     * @param  array<string, true>  $collected
     */
    private function collectStrings(mixed $value, int $minLength, array &$collected): void
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            if (mb_strlen($trimmed, 'UTF-8') >= $minLength) {
                $collected[$trimmed] = true;
            }

            return;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                $this->collectStrings($item, $minLength, $collected);
            }
        }
    }
}
