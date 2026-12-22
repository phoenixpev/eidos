<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Dsr;

final readonly class ErasurePlanItem
{
    /**
     * @param  'delete'|'anonymise'|'purge_fields'|'withheld'  $action
     * @param  list<string>  $fieldPaths
     * @param  list<string>  $holdIds
     */
    public function __construct(
        public string $resource,
        public string $recordId,
        public string $role,
        public string $action,
        public array $fieldPaths = [],
        public int $fileCount = 0,
        public int $fileBytes = 0,
        public array $holdIds = [],
        public ?string $reason = null,
        public ?string $tenantId = null,
        public ?string $formKey = null,
        public string $matchedBy = 'index',
        public ?string $submissionId = null,
    ) {}

    /**
     * @param  list<string>  $holdIds
     */
    public function withheldByHolds(array $holdIds): self
    {
        return new self(
            resource: $this->resource,
            recordId: $this->recordId,
            role: $this->role,
            action: 'withheld',
            fieldPaths: $this->fieldPaths,
            fileCount: $this->fileCount,
            fileBytes: $this->fileBytes,
            holdIds: $holdIds,
            reason: 'legal_hold',
            tenantId: $this->tenantId,
            formKey: $this->formKey,
            matchedBy: $this->matchedBy,
            submissionId: $this->submissionId,
        );
    }

    public function withSubmissionId(?string $submissionId): self
    {
        return new self(
            resource: $this->resource,
            recordId: $this->recordId,
            role: $this->role,
            action: $this->action,
            fieldPaths: $this->fieldPaths,
            fileCount: $this->fileCount,
            fileBytes: $this->fileBytes,
            holdIds: $this->holdIds,
            reason: $this->reason,
            tenantId: $this->tenantId,
            formKey: $this->formKey,
            matchedBy: $this->matchedBy,
            submissionId: $submissionId,
        );
    }

    /**
     * Return a deterministic, zero-PII representation used for dry-run hashing and storage.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $paths = $this->fieldPaths;
        sort($paths);
        $holds = $this->holdIds;
        sort($holds);

        return [
            'resource' => $this->resource,
            'record_id' => $this->recordId,
            'role' => $this->role,
            'action' => $this->action,
            'field_paths' => $paths,
            'file_count' => $this->fileCount,
            'file_bytes' => $this->fileBytes,
            'hold_ids' => $holds,
            'reason' => $this->reason,
            'tenant_id' => $this->tenantId,
            'form_key' => $this->formKey,
            'matched_by' => $this->matchedBy,
            'submission_id' => $this->submissionId,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $fieldPaths = [];
        if (isset($data['field_paths']) && is_array($data['field_paths'])) {
            foreach ($data['field_paths'] as $path) {
                if (is_string($path)) {
                    $fieldPaths[] = $path;
                }
            }
        }

        $holdIds = [];
        if (isset($data['hold_ids']) && is_array($data['hold_ids'])) {
            foreach ($data['hold_ids'] as $holdId) {
                if (is_string($holdId)) {
                    $holdIds[] = $holdId;
                }
            }
        }

        $action = isset($data['action']) && is_string($data['action']) ? $data['action'] : 'withheld';
        if (! in_array($action, ['delete', 'anonymise', 'purge_fields', 'withheld'], true)) {
            $action = 'withheld';
        }

        return new self(
            resource: isset($data['resource']) && is_string($data['resource']) ? $data['resource'] : '',
            recordId: isset($data['record_id']) && is_string($data['record_id']) ? $data['record_id'] : '',
            role: isset($data['role']) && is_string($data['role']) ? $data['role'] : 'subject',
            action: $action,
            fieldPaths: $fieldPaths,
            fileCount: isset($data['file_count']) && is_int($data['file_count']) ? $data['file_count'] : 0,
            fileBytes: isset($data['file_bytes']) && is_int($data['file_bytes']) ? $data['file_bytes'] : 0,
            holdIds: $holdIds,
            reason: isset($data['reason']) && is_string($data['reason']) ? $data['reason'] : null,
            tenantId: isset($data['tenant_id']) && is_string($data['tenant_id']) ? $data['tenant_id'] : null,
            formKey: isset($data['form_key']) && is_string($data['form_key']) ? $data['form_key'] : null,
            matchedBy: isset($data['matched_by']) && is_string($data['matched_by']) ? $data['matched_by'] : 'index',
            submissionId: isset($data['submission_id']) && is_string($data['submission_id']) ? $data['submission_id'] : null,
        );
    }
}
