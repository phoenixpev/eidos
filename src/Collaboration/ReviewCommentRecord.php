<?php

declare(strict_types=1);

namespace Eidos\Forms\Collaboration;

final readonly class ReviewCommentRecord
{
    public function __construct(
        public string $id,
        public ?string $tenantId,
        public string $formKey,
        public string $targetType,
        public string $targetId,
        public string $fieldPath,
        public string $authorKey,
        public string $authorName,
        public string $status,
        public string $body,
        public ?string $resolvedBy,
        public ?string $resolvedAt,
        public string $createdAt,
        public string $updatedAt,
    ) {}

    /**
     * Serialize the comment for HTTP/Inertia responses (Spec §3.6 ReviewCommentItem).
     *
     * @return array{
     *     id: string,
     *     fieldPath: string,
     *     authorName: string,
     *     status: string,
     *     body: string,
     *     createdAt: string,
     *     resolvedAt: string|null,
     * }
     */
    public function toClientArray(): array
    {
        return [
            'id' => $this->id,
            'fieldPath' => $this->fieldPath,
            'authorName' => $this->authorName,
            'status' => $this->status,
            'body' => $this->body,
            'createdAt' => $this->createdAt,
            'resolvedAt' => $this->resolvedAt,
        ];
    }

    /**
     * @return array{
     *     id: string,
     *     tenantId: string|null,
     *     formKey: string,
     *     targetType: string,
     *     targetId: string,
     *     fieldPath: string,
     *     authorKey: string,
     *     authorName: string,
     *     status: string,
     *     body: string,
     *     resolvedBy: string|null,
     *     resolvedAt: string|null,
     *     createdAt: string,
     *     updatedAt: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'formKey' => $this->formKey,
            'targetType' => $this->targetType,
            'targetId' => $this->targetId,
            'fieldPath' => $this->fieldPath,
            'authorKey' => $this->authorKey,
            'authorName' => $this->authorName,
            'status' => $this->status,
            'body' => $this->body,
            'resolvedBy' => $this->resolvedBy,
            'resolvedAt' => $this->resolvedAt,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
