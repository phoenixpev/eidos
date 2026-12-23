<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai\Drivers;

use Closure;
use Eidos\Forms\Contracts\AiDriverContract;
use RuntimeException;

final class FakeAiDriver implements AiDriverContract
{
    private bool $preventStray = false;

    /** @var list<array<string, mixed>> */
    private array $classified = [];

    /** @var list<array<string, mixed>> */
    private array $extracted = [];

    /** @var list<array<string, mixed>> */
    private array $scaffolded = [];

    /**
     * @param  array<string, mixed>  $responses
     */
    public function __construct(
        private array $responses = [],
    ) {}

    public function preventStrayRequests(bool $prevent = true): self
    {
        $this->preventStray = $prevent;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function capabilities(): array
    {
        return ['classify', 'extract', 'scaffold'];
    }

    public function classify(array $request): array
    {
        if (! array_key_exists('classify', $this->responses)) {
            if ($this->preventStray) {
                throw new RuntimeException('Unexpected AI classify request while preventStrayRequests() is enabled.');
            }

            $this->classified[] = $request;

            return ['suggestions' => [], 'model' => 'fake'];
        }

        $this->classified[] = $request;
        $raw = $this->responses['classify'];
        if ($raw instanceof Closure) {
            $raw = $raw($request);
        }

        if (is_array($raw) && isset($raw['suggestions']) && is_array($raw['suggestions'])) {
            /** @var list<array{value: int|string, confidence: float}> $suggestions */
            $suggestions = array_values($raw['suggestions']);

            return [
                'suggestions' => $suggestions,
                'model' => is_string($raw['model'] ?? null) ? $raw['model'] : 'fake',
            ];
        }

        /** @var list<array{value: int|string, confidence: float}> $list */
        $list = is_array($raw) ? array_values($raw) : [];

        return ['suggestions' => $list, 'model' => 'fake'];
    }

    public function extract(array $request): array
    {
        if (! array_key_exists('extract', $this->responses)) {
            if ($this->preventStray) {
                throw new RuntimeException('Unexpected AI extract request while preventStrayRequests() is enabled.');
            }

            $this->extracted[] = $request;

            return ['values' => [], 'model' => 'fake'];
        }

        $this->extracted[] = $request;
        $raw = $this->responses['extract'];
        if ($raw instanceof Closure) {
            $raw = $raw($request);
        }

        if (is_array($raw) && isset($raw['values']) && is_array($raw['values'])) {
            /** @var array<string, array{value: mixed, confidence: float}> $values */
            $values = $raw['values'];

            return [
                'values' => $values,
                'model' => is_string($raw['model'] ?? null) ? $raw['model'] : 'fake',
            ];
        }

        /** @var array<string, array{value: mixed, confidence: float}> $values */
        $values = is_array($raw) ? $raw : [];

        return ['values' => $values, 'model' => 'fake'];
    }

    public function scaffold(array $request): array
    {
        if (! array_key_exists('scaffold', $this->responses)) {
            if ($this->preventStray) {
                throw new RuntimeException('Unexpected AI scaffold request while preventStrayRequests() is enabled.');
            }

            $this->scaffolded[] = $request;

            return ['blueprint' => [], 'model' => 'fake'];
        }

        $this->scaffolded[] = $request;
        $raw = $this->responses['scaffold'];
        if ($raw instanceof Closure) {
            $raw = $raw($request);
        }

        if (is_array($raw) && isset($raw['blueprint']) && is_array($raw['blueprint'])) {
            /** @var array<string, mixed> $blueprint */
            $blueprint = $raw['blueprint'];

            return [
                'blueprint' => $blueprint,
                'model' => is_string($raw['model'] ?? null) ? $raw['model'] : 'fake',
            ];
        }

        /** @var array<string, mixed> $blueprint */
        $blueprint = is_array($raw) ? $raw : [];

        return ['blueprint' => $blueprint, 'model' => 'fake'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function classifiedRequests(): array
    {
        return $this->classified;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function extractedRequests(): array
    {
        return $this->extracted;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function scaffoldedRequests(): array
    {
        return $this->scaffolded;
    }

    public function sentCount(): int
    {
        return count($this->classified) + count($this->extracted) + count($this->scaffolded);
    }

    public function assertClassified(?Closure $callback = null): void
    {
        if ($this->classified === []) {
            throw new RuntimeException('Expected an AI classify request to be sent, but none were recorded.');
        }

        if ($callback !== null) {
            foreach ($this->classified as $request) {
                if ($callback($request) === true) {
                    return;
                }
            }

            throw new RuntimeException('No recorded AI classify request matched the given callback.');
        }
    }

    public function assertExtracted(?Closure $callback = null): void
    {
        if ($this->extracted === []) {
            throw new RuntimeException('Expected an AI extract request to be sent, but none were recorded.');
        }

        if ($callback !== null) {
            foreach ($this->extracted as $request) {
                if ($callback($request) === true) {
                    return;
                }
            }

            throw new RuntimeException('No recorded AI extract request matched the given callback.');
        }
    }

    public function assertNothingSent(): void
    {
        if ($this->sentCount() > 0) {
            throw new RuntimeException('Expected no AI requests to be sent, but '.$this->sentCount().' request(s) were recorded.');
        }
    }
}
