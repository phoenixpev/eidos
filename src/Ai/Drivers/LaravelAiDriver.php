<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai\Drivers;

use Eidos\Forms\Ai\Exceptions\AiUnavailableException;
use Eidos\Forms\Contracts\AiDriverContract;
use Illuminate\Foundation\Application;
use Throwable;

/**
 * Optional adapter for `laravel/ai` (Laravel 12+ ONLY).
 *
 * Uses dynamic `function_exists` / `class_exists` guards so hosts without `laravel/ai`
 * suffer zero runtime or PHPStan class.notFound errors.
 */
final class LaravelAiDriver implements AiDriverContract
{
    private const string AGENT_FUNCTION = 'Laravel\\Ai\\agent';

    public function __construct(
        private readonly ?string $provider = null,
        private readonly ?string $model = null,
    ) {}

    /**
     * @return list<string>
     */
    public function capabilities(): array
    {
        if (! $this->isSupported()) {
            return [];
        }

        return ['classify', 'extract', 'scaffold'];
    }

    public function classify(array $request): array
    {
        $this->assertAvailable();

        $systemInstructions = ($request['instructions'] ?? null) !== null && $request['instructions'] !== ''
            ? 'Classify the user input into the provided candidate option values. '.$request['instructions']
            : 'Classify the user input into the provided candidate option values. Return JSON {"suggestions":[{"value":...,"confidence":0..1}]}.';

        try {
            $agent = $this->createAgent($systemInstructions);
            $prompt = json_encode([
                'text' => $request['text'],
                'candidates' => $request['candidates'],
                'maxSuggestions' => $request['maxSuggestions'],
                'locale' => $request['locale'],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            $response = $this->invokeAgent($agent, $prompt, $this->extractTimeoutSeconds($request));
            $decoded = $this->decodeStructuredOutput($response);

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

            return [
                'suggestions' => $suggestions,
                'model' => $this->model,
            ];
        } catch (Throwable $exception) {
            throw AiUnavailableException::fromProviderThrowable($exception, [$request['text']]);
        }
    }

    public function extract(array $request): array
    {
        $this->assertAvailable();

        $systemInstructions = 'Extract requested fields from the attached document. Return JSON {"values":{"field":{"value":...,"confidence":0..1}}}.';

        try {
            $agent = $this->createAgent($systemInstructions);
            $prompt = json_encode([
                'fields' => $request['fields'],
                'locale' => $request['locale'],
                'mime' => $request['mime'],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            $response = $this->invokeAgent($agent, $prompt, $this->extractTimeoutSeconds($request));
            $decoded = $this->decodeStructuredOutput($response);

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

            return [
                'values' => $values,
                'model' => $this->model,
            ];
        } catch (Throwable $exception) {
            throw AiUnavailableException::fromProviderThrowable($exception);
        }
    }

    public function scaffold(array $request): array
    {
        $this->assertAvailable();

        $systemInstructions = 'Generate a strict JSON form blueprint matching allowed components and rules. Return JSON only.';

        try {
            $agent = $this->createAgent($systemInstructions);
            $prompt = json_encode([
                'prompt' => $request['prompt'],
                'allowedComponents' => $request['allowedComponents'],
                'allowedRules' => $request['allowedRules'],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            $response = $this->invokeAgent($agent, $prompt, $this->extractTimeoutSeconds($request));
            $decoded = $this->decodeStructuredOutput($response);

            return [
                'blueprint' => $decoded,
                'model' => $this->model,
            ];
        } catch (Throwable $exception) {
            throw AiUnavailableException::fromProviderThrowable($exception, [$request['prompt']]);
        }
    }

    private function isSupported(): bool
    {
        if ($this->isUnsupportedLaravelVersion()) {
            return false;
        }

        return function_exists(self::AGENT_FUNCTION);
    }

    private function assertAvailable(): void
    {
        if ($this->isUnsupportedLaravelVersion()) {
            throw new AiUnavailableException(
                'The [laravel_ai] driver requires Laravel 12+. On Laravel 11 hosts, install prism-php/prism and use the [prism] driver instead.',
            );
        }

        if (! function_exists(self::AGENT_FUNCTION)) {
            throw new AiUnavailableException(
                'The [laravel_ai] driver requires the optional [laravel/ai] package (composer require laravel/ai).',
            );
        }
    }

    private function isUnsupportedLaravelVersion(): bool
    {
        if (! class_exists(Application::class)) {
            return false;
        }

        $version = self::constantValue(Application::class.'::VERSION');

        return is_string($version) && version_compare($version, '12.0.0', '<');
    }

    private function createAgent(string $systemInstructions): mixed
    {
        $agentFn = self::agentFunctionName();
        if (! is_callable($agentFn)) {
            throw new AiUnavailableException(
                'The [laravel_ai] driver requires the optional [laravel/ai] package (composer require laravel/ai).',
            );
        }

        return call_user_func_array($agentFn, [$systemInstructions]);
    }

    private static function constantValue(string $name): mixed
    {
        return defined($name) ? constant($name) : null;
    }

    private static function agentFunctionName(): string
    {
        return self::AGENT_FUNCTION;
    }

    private function invokeAgent(mixed $agent, string $prompt, ?int $timeoutSeconds = null): mixed
    {
        if (! is_object($agent) || ! is_callable([$agent, 'prompt'])) {
            throw new AiUnavailableException('Incompatible laravel/ai agent response.');
        }

        $options = [];
        if ($this->provider !== null && $this->provider !== '') {
            $options['provider'] = $this->provider;
        }
        if ($this->model !== null && $this->model !== '') {
            $options['model'] = $this->model;
        }
        if ($timeoutSeconds !== null && $timeoutSeconds > 0) {
            $options['timeout'] = $timeoutSeconds;
        }

        return call_user_func([$agent, 'prompt'], $prompt, $options);
    }

    /**
     * @param  array<string, mixed>  $request
     */
    private function extractTimeoutSeconds(array $request): ?int
    {
        $raw = $request['timeoutSeconds'] ?? null;
        if (is_int($raw) && $raw > 0) {
            return $raw;
        }

        return is_numeric($raw) && (int) $raw > 0 ? (int) $raw : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeStructuredOutput(mixed $response): array
    {
        if (is_array($response)) {
            /** @var array<string, mixed> $response */
            return $response;
        }

        if (is_object($response) && method_exists($response, 'toArray')) {
            $arr = $response->toArray();
            if (is_array($arr)) {
                /** @var array<string, mixed> $arr */
                return $arr;
            }
        }

        if (is_string($response) || (is_object($response) && method_exists($response, '__toString'))) {
            $decoded = json_decode((string) $response, true);
            if (is_array($decoded)) {
                /** @var array<string, mixed> $decoded */
                return $decoded;
            }
        }

        return [];
    }
}
