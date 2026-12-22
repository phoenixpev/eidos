<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * In-memory PSR-7 stream sink bounded to a fixed maximum byte length.
 *
 * Keeps Guzzle on CurlHandler (preserving CURLOPT_RESOLVE and CURLOPT_PROXY)
 * while returning 0 from write() once the cap is exceeded so libcurl aborts immediately.
 */
final class CappedBufferStream implements StreamInterface
{
    private string $buffer = '';

    private int $length = 0;

    private int $position = 0;

    private bool $closed = false;

    private bool $overflowed = false;

    private readonly int $maxBytes;

    public function __construct(int $maxBytes)
    {
        $this->maxBytes = max(1, $maxBytes);
    }

    public function __toString(): string
    {
        if ($this->closed) {
            return '';
        }

        return $this->buffer;
    }

    public function close(): void
    {
        $this->closed = true;
        $this->buffer = '';
        $this->length = 0;
        $this->position = 0;
    }

    /**
     * @return resource|null
     */
    public function detach()
    {
        $this->close();

        return null;
    }

    public function getSize(): ?int
    {
        return $this->closed ? null : $this->length;
    }

    public function tell(): int
    {
        if ($this->closed) {
            throw new RuntimeException('Cannot determine position of a closed stream.');
        }

        return $this->position;
    }

    public function eof(): bool
    {
        return $this->closed || $this->position >= $this->length;
    }

    public function isSeekable(): bool
    {
        return ! $this->closed;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        if ($this->closed) {
            throw new RuntimeException('Cannot seek within a closed stream.');
        }

        $target = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => $this->length + $offset,
            default => throw new RuntimeException("Invalid seek whence [{$whence}]."),
        };

        if ($target < 0) {
            throw new RuntimeException('Cannot seek to a negative stream offset.');
        }

        $this->position = $target;
    }

    public function rewind(): void
    {
        $this->seek(0);
    }

    public function isWritable(): bool
    {
        return ! $this->closed;
    }

    public function hasOverflowed(): bool
    {
        return $this->overflowed;
    }

    public function write(string $string): int
    {
        if ($this->closed) {
            throw new RuntimeException('Cannot write to a closed stream.');
        }

        $chunkLength = strlen($string);
        if ($chunkLength === 0) {
            return 0;
        }

        $newLength = max($this->length, $this->position + $chunkLength);
        if ($newLength > $this->maxBytes) {
            // Returning 0 triggers CURLE_WRITE_ERROR so libcurl aborts immediately without buffering more bytes.
            $this->overflowed = true;

            return 0;
        }

        if ($this->position === $this->length) {
            $this->buffer .= $string;
            $this->length += $chunkLength;
            $this->position = $this->length;

            return $chunkLength;
        }

        if ($this->position > $this->length) {
            $this->buffer .= str_repeat("\0", $this->position - $this->length).$string;
        } else {
            $this->buffer = substr_replace($this->buffer, $string, $this->position, $chunkLength);
        }

        $this->length = strlen($this->buffer);
        $this->position += $chunkLength;

        return $chunkLength;
    }

    public function isReadable(): bool
    {
        return ! $this->closed;
    }

    public function read(int $length): string
    {
        if ($this->closed) {
            throw new RuntimeException('Cannot read from a closed stream.');
        }

        if ($length <= 0 || $this->position >= $this->length) {
            return '';
        }

        $chunk = substr($this->buffer, $this->position, $length);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        if ($this->closed) {
            throw new RuntimeException('Cannot read from a closed stream.');
        }

        if ($this->position >= $this->length) {
            return '';
        }

        $contents = substr($this->buffer, $this->position);
        $this->position = $this->length;

        return $contents;
    }

    /**
     * @return mixed
     */
    public function getMetadata(?string $key = null)
    {
        $metadata = [
            'eof' => $this->eof(),
            'seekable' => $this->isSeekable(),
            'unread_bytes' => max(0, $this->length - $this->position),
        ];

        if ($key === null) {
            return $metadata;
        }

        return $metadata[$key] ?? null;
    }
}
