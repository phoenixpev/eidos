<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

final readonly class StoredResponse
{
    /**
     * @param  array<string, mixed>  $body
     */
    public function __construct(
        public int $status,
        public array $body,
        public ?string $submissionId = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function replayBody(): array
    {
        return [
            ...$this->body,
            'replayed' => true,
        ];
    }

    /**
     * @return array{status: int, body: array<string, mixed>, submission_id: string|null}
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'body' => $this->body,
            'submission_id' => $this->submissionId,
        ];
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $status = $data['status'] ?? 200;
        $body = $data['body'] ?? [];
        $submissionId = $data['submission_id'] ?? null;

        /** @var array<string, mixed> $normalizedBody */
        $normalizedBody = is_array($body) ? $body : [];

        return new self(
            status: is_int($status) ? $status : 200,
            body: $normalizedBody,
            submissionId: is_string($submissionId) && $submissionId !== '' ? $submissionId : null,
        );
    }
}
