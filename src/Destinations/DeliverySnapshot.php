<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

final readonly class DeliverySnapshot
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $meta
     * @param  list<array{field: string, index: int, disk: string, path: string, name: string, mime: string, size: int}>  $files
     */
    public function __construct(
        public string $method,
        public string $target,
        public string $body,
        public array $headers = [],
        public array $meta = [],
        public array $files = [],
        public string $contentType = 'application/json',
    ) {}

    public function bodySha256(): string
    {
        return hash('sha256', $this->body);
    }

    public function bodyBytes(): int
    {
        return strlen($this->body);
    }

    /**
     * Decode the JSON body as an associative array, returning an empty array when non-JSON.
     *
     * @return array<string, mixed>
     */
    public function decodedBody(): array
    {
        if ($this->body === '') {
            return [];
        }

        $decoded = json_decode($this->body, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array<string, string>
     */
    public function redactedHeaders(): array
    {
        $redacted = [];

        foreach ($this->headers as $name => $value) {
            $lower = strtolower($name);
            if (in_array($lower, [
                'authorization',
                'proxy-authorization',
                'x-form-builder-signature',
                'x-api-key',
                'cookie',
                'set-cookie',
            ], true)) {
                $redacted[$name] = '[REDACTED]';

                continue;
            }

            $redacted[$name] = $value;
        }

        return $redacted;
    }

    /**
     * @return array{method: string, target: string, content_type: string, headers: array<string, string>, meta: array<string, mixed>, files: list<array{field: string, index: int, disk: string, path: string, name: string, mime: string, size: int}>}
     */
    public function toStorageMeta(): array
    {
        return [
            'method' => $this->method,
            'target' => $this->target,
            'content_type' => $this->contentType,
            'headers' => $this->redactedHeaders(),
            'meta' => $this->meta,
            'files' => $this->files,
        ];
    }
}
