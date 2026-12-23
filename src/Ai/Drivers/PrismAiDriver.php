<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai\Drivers;

use Eidos\Forms\Ai\Exceptions\AiUnavailableException;
use Eidos\Forms\Contracts\AiDriverContract;
use Throwable;

/**
 * Optional fallback adapter for `prism-php/prism` (Laravel 11.17+ / Laravel 12).
 *
 * Uses dynamic `class_exists` guards so hosts without `prism-php/prism`
 * suffer zero runtime or PHPStan class.notFound errors.
 */
final class PrismAiDriver implements AiDriverContract
{
    /** @var list<string> */
    private const array PRISM_CLASSES = [
        'Prism\\Prism\\Prism',
        'EchoLabs\\Prism\\Prism',
    ];

    public function __construct(
        private readonly ?string $provider = null,
        private readonly ?string $model = null,
    ) {}

    /**
     * @return list<string>
     */
    public function capabilities(): array
    {
        if ($this->resolvePrismClass() === null) {
            return [];
        }

        return ['classify', 'extract', 'scaffold'];
    }

    public function classify(array $request): array
    {
        $prismClass = $this->requirePrismClass();
        $system = ($request['instructions'] ?? null) !== null && $request['instructions'] !== ''
            ? 'Classify the user input into the provided candidate values. '.$request['instructions']
            : 'Classify the user input into the provided candidate values. Return JSON {"suggestions":[{"value":...,"confidence":0..1}]}.';
        $userPrompt = json_encode([
            'text' => $request['text'],
            'candidates' => $request['candidates'],
            'maxSuggestions' => $request['maxSuggestions'],
            'locale' => $request['locale'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        try {
            $decoded = $this->generateJson($prismClass, $system, $userPrompt, $request['timeoutSeconds']);
            /** @var list<array{value: int|string, confidence: float}> $suggestions */
            $suggestions = [];
            if (is_array($decoded['suggestions'] ?? null)) {
                foreach ($decoded['suggestions'] as $item) {
                    if (! is_array($item) || ! isset($item['value'], $item['confidence'])) {
                        continue;
                    }
                    if (! is_int($item['value']) && ! is_string($item['value'])) {
                        continue;
                    }
                    if (! is_numeric($item['confidence'])) {
                        continue;
                    }
                    $suggestions[] = [
                        'value' => $item['value'],
                        'confidence' => (float) $item['confidence'],
                    ];
                }
            }

            return ['suggestions' => $suggestions, 'model' => $this->model];
        } catch (Throwable $exception) {
            throw AiUnavailableException::fromProviderThrowable($exception, [$request['text']]);
        }
    }

    public function extract(array $request): array
    {
        $prismClass = $this->requirePrismClass();
        $system = 'Extract requested fields from the document. Return JSON {"values":{"field":{"value":...,"confidence":0..1}}}.';
        $userPrompt = json_encode([
            'fields' => $request['fields'],
            'locale' => $request['locale'],
            'mime' => $request['mime'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        try {
            $decoded = $this->generateJson($prismClass, $system, $userPrompt, $request['timeoutSeconds']);
            /** @var array<string, array{value: mixed, confidence: float}> $values */
            $values = [];
            if (is_array($decoded['values'] ?? null)) {
                foreach ($decoded['values'] as $key => $entry) {
                    if (! is_string($key) || ! is_array($entry) || ! array_key_exists('value', $entry)) {
                        continue;
                    }
                    $values[$key] = [
                        'value' => $entry['value'],
                        'confidence' => is_numeric($entry['confidence'] ?? null) ? (float) $entry['confidence'] : 0.0,
                    ];
                }
            }

            return ['values' => $values, 'model' => $this->model];
        } catch (Throwable $exception) {
            throw AiUnavailableException::fromProviderThrowable($exception);
        }
    }

    public function scaffold(array $request): array
    {
        $prismClass = $this->requirePrismClass();
        $system = 'Generate a strict JSON form blueprint matching allowed components and rules. Return JSON only.';
        $userPrompt = json_encode([
            'prompt' => $request['prompt'],
            'allowedComponents' => $request['allowedComponents'],
            'allowedRules' => $request['allowedRules'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        try {
            $decoded = $this->generateJson($prismClass, $system, $userPrompt, $request['timeoutSeconds']);

            return ['blueprint' => $decoded, 'model' => $this->model];
        } catch (Throwable $exception) {
            throw AiUnavailableException::fromProviderThrowable($exception, [$request['prompt']]);
        }
    }

    private function resolvePrismClass(): ?string
    {
        foreach ($this->prismClassCandidates() as $candidate) {
            if (class_exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function prismClassCandidates(): array
    {
        return self::PRISM_CLASSES;
    }

    private function requirePrismClass(): string
    {
        $resolved = $this->resolvePrismClass();
        if ($resolved === null) {
            throw new AiUnavailableException(
                'The [prism] driver requires the optional [prism-php/prism] package (composer require prism-php/prism).',
            );
        }

        return $resolved;
    }

    /**
     * @return array<string, mixed>
     */
    private function generateJson(string $prismClass, string $system, string $userPrompt, int $timeoutSeconds): array
    {
        if (! is_callable([$prismClass, 'text'])) {
            throw new AiUnavailableException('Incompatible prism-php/prism installation.');
        }

        $builder = call_user_func([$prismClass, 'text']);
        if (! is_object($builder)) {
            throw new AiUnavailableException('Incompatible prism-php/prism text builder.');
        }

        if ($this->provider !== null && $this->provider !== '' && is_callable([$builder, 'using'])) {
            $builder = call_user_func([$builder, 'using'], $this->provider, $this->model ?? '');
        }
        if (is_object($builder) && is_callable([$builder, 'withSystemPrompt'])) {
            $builder = call_user_func([$builder, 'withSystemPrompt'], $system);
        }
        if (is_object($builder) && is_callable([$builder, 'withPrompt'])) {
            $builder = call_user_func([$builder, 'withPrompt'], $userPrompt);
        }
        if (is_object($builder) && is_callable([$builder, 'withClientOptions'])) {
            $builder = call_user_func([$builder, 'withClientOptions'], ['timeout' => max(1, $timeoutSeconds)]);
        }

        if (! is_object($builder) || ! is_callable([$builder, 'asText'])) {
            throw new AiUnavailableException('Incompatible prism-php/prism builder execution API.');
        }

        $response = call_user_func([$builder, 'asText']);
        $rawText = is_object($response) && property_exists($response, 'text') && is_string($response->text)
            ? $response->text
            : '';

        $decoded = json_decode($rawText, true);

        return is_array($decoded) ? $decoded : [];
    }
}
