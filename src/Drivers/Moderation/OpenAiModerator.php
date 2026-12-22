<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Moderation;

use Eidos\Forms\Contracts\ModeratorContract;
use Eidos\Forms\Moderation\ModerationCategory;
use Eidos\Forms\Moderation\ModerationFlag;
use Eidos\Forms\Moderation\ModerationInput;
use Eidos\Forms\Moderation\ModerationResult;
use Eidos\Forms\Support\DevToolsGate;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

final class OpenAiModerator implements ModeratorContract
{
    public const DEFAULT_MODEL = 'omni-moderation-latest';

    public const DEFAULT_URL = 'https://api.openai.com/v1/moderations';

    public const DEFAULT_TIMEOUT_MS = 3000;

    public const DEFAULT_MAX_CHARS = 10000;

    private const CIRCUIT_COOLDOWN_SECONDS = 30;

    private readonly string $model;

    private readonly string $url;

    private readonly int $timeoutMs;

    private readonly int $maxChars;

    public function __construct(
        private readonly ?string $apiKey = null,
        string $model = self::DEFAULT_MODEL,
        string $url = self::DEFAULT_URL,
        int $timeoutMs = self::DEFAULT_TIMEOUT_MS,
        int $maxChars = self::DEFAULT_MAX_CHARS,
    ) {
        $this->model = trim($model) !== '' ? trim($model) : self::DEFAULT_MODEL;
        $this->url = trim($url) !== '' ? trim($url) : self::DEFAULT_URL;
        $this->timeoutMs = max(100, $timeoutMs);
        $this->maxChars = max(1, $maxChars);
    }

    public function name(): string
    {
        return 'openai';
    }

    public function isRemote(): bool
    {
        return true;
    }

    public function moderate(ModerationInput $input): ModerationResult
    {
        $apiKey = $this->apiKey !== null ? trim($this->apiKey) : '';
        if ($apiKey === '') {
            return ModerationResult::failed('missing_api_key');
        }

        if (! $this->isAllowedUrl($this->url)) {
            return ModerationResult::failed('invalid_url');
        }

        if ($this->isCircuitOpen()) {
            return ModerationResult::failed('circuit_open');
        }

        $truncated = mb_substr($input->text, 0, $this->maxChars, 'UTF-8');
        if ($truncated === '') {
            return ModerationResult::clean();
        }

        $timeoutSeconds = $this->timeoutMs / 1000;
        $connectTimeoutSeconds = min(2.0, $timeoutSeconds);
        $startedAt = hrtime(true);

        try {
            $response = Http::withToken($apiKey)
                ->acceptJson()
                ->asJson()
                ->timeout($timeoutSeconds)
                ->connectTimeout($connectTimeoutSeconds)
                ->withoutRedirecting()
                ->post($this->url, [
                    'model' => $this->model,
                    'input' => $truncated,
                ]);
        } catch (ConnectionException $exception) {
            $this->tripCircuit();
            $latencyMs = $this->elapsedMs($startedAt);
            $reason = str_contains(strtolower($exception->getMessage()), 'timed out') ? 'timeout' : 'connection_error';

            return ModerationResult::failed($reason, $latencyMs);
        } catch (Throwable) {
            $this->tripCircuit();

            return ModerationResult::failed('request_failed', $this->elapsedMs($startedAt));
        }

        $latencyMs = $this->elapsedMs($startedAt);

        if (! $response->successful()) {
            $status = $response->status();
            if ($status === 429 || $status >= 500) {
                $this->tripCircuit();
            }

            return ModerationResult::failed('http_'.$status, $latencyMs);
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            return ModerationResult::failed('invalid_response', $latencyMs);
        }

        $results = $payload['results'] ?? null;
        if (! is_array($results) || ! isset($results[0]) || ! is_array($results[0])) {
            return ModerationResult::failed('invalid_response', $latencyMs);
        }

        $first = $results[0];
        $categories = is_array($first['categories'] ?? null) ? $first['categories'] : [];
        $scores = is_array($first['category_scores'] ?? null) ? $first['category_scores'] : [];

        return new ModerationResult(
            flags: $this->mapFlags($categories, $scores, $input->categories),
            latencyMs: $latencyMs,
        );
    }

    /**
     * Non-strict mapping of OpenAI omni-moderation-latest categories; unknown keys are ignored.
     *
     * @param  array<array-key, mixed>  $categories
     * @param  array<array-key, mixed>  $scores
     * @param  list<ModerationCategory>  $requestedCategories
     * @return list<ModerationFlag>
     */
    private function mapFlags(array $categories, array $scores, array $requestedCategories): array
    {
        $requested = [];
        foreach ($requestedCategories as $category) {
            $requested[$category->value] = true;
        }

        $keys = [];
        foreach (array_keys($categories) as $key) {
            if (is_string($key) && ! in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }
        foreach (array_keys($scores) as $key) {
            if (is_string($key) && ! in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        /** @var array<string, array{category: ModerationCategory, score: float, label: ?string}> $aggregated */
        $aggregated = [];
        $toxicityScore = 0.0;
        $hasToxicitySignal = false;

        foreach ($keys as $rawKey) {
            $mapped = $this->mapCategoryKey(strtolower(trim($rawKey)));
            if ($mapped === null) {
                continue;
            }

            [$category, $label] = $mapped;
            $rawScore = $scores[$rawKey] ?? null;
            $flaggedBool = ($categories[$rawKey] ?? false) === true;

            $score = 0.0;
            if ((is_int($rawScore) || is_float($rawScore)) && is_finite((float) $rawScore)) {
                $score = max(0.0, min(1.0, (float) $rawScore));
            } elseif ($flaggedBool) {
                $score = 1.0;
            }

            if ($category === ModerationCategory::Harassment || $category === ModerationCategory::Hate) {
                $hasToxicitySignal = true;
                if ($score > $toxicityScore) {
                    $toxicityScore = $score;
                }
            }

            if ($score <= 0.0 && ! $flaggedBool) {
                continue;
            }

            $bucketKey = $category->value;
            if (! isset($aggregated[$bucketKey]) || $score > $aggregated[$bucketKey]['score']) {
                $aggregated[$bucketKey] = [
                    'category' => $category,
                    'score' => $score,
                    'label' => $label,
                ];
            }
        }

        if ($hasToxicitySignal && $toxicityScore > 0.0) {
            $aggregated[ModerationCategory::Toxicity->value] = [
                'category' => ModerationCategory::Toxicity,
                'score' => $toxicityScore,
                'label' => null,
            ];
        }

        $flags = [];
        foreach ($aggregated as $entry) {
            if ($requested !== [] && ! isset($requested[$entry['category']->value])) {
                continue;
            }

            $flags[] = new ModerationFlag(
                category: $entry['category'],
                score: $entry['score'],
                moderator: $this->name(),
                label: $entry['label'],
            );
        }

        return $flags;
    }

    /**
     * @return array{0: ModerationCategory, 1: ?string}|null
     */
    private function mapCategoryKey(string $key): ?array
    {
        return match (true) {
            $key === 'harassment', $key === 'harassment/threatening' => [ModerationCategory::Harassment, null],
            $key === 'hate', $key === 'hate/threatening' => [ModerationCategory::Hate, null],
            str_starts_with($key, 'self-harm') => [ModerationCategory::SelfHarm, null],
            $key === 'sexual', $key === 'sexual/minors' => [ModerationCategory::Sexual, null],
            $key === 'violence', $key === 'violence/graphic' => [ModerationCategory::Violence, null],
            str_starts_with($key, 'illicit') => [ModerationCategory::Custom, 'illicit'],
            default => null,
        };
    }

    private function isAllowedUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = $parts['host'] ?? null;
        if (! is_string($host) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        if ($scheme === 'https') {
            return true;
        }

        if ($scheme === 'http') {
            $env = strtolower(DevToolsGate::currentEnvironment(IlluminateContainer::getInstance()));

            return in_array($env, ['local', 'testing'], true);
        }

        return false;
    }

    private function circuitCacheKey(): string
    {
        return 'fb:mod:openai:open:'.substr(hash('sha256', $this->url), 0, 12);
    }

    private function isCircuitOpen(): bool
    {
        $cache = $this->cacheRepository();
        if ($cache === null) {
            return false;
        }

        try {
            return $cache->get($this->circuitCacheKey()) === true;
        } catch (Throwable) {
            return false;
        }
    }

    private function tripCircuit(): void
    {
        $cache = $this->cacheRepository();
        if ($cache === null) {
            return;
        }

        try {
            $cache->put($this->circuitCacheKey(), true, self::CIRCUIT_COOLDOWN_SECONDS);
        } catch (Throwable) {
            // Cache outages must never break moderation error handling.
        }
    }

    private function cacheRepository(): ?CacheRepository
    {
        try {
            $container = IlluminateContainer::getInstance();
            if (! $container->bound('cache')) {
                return null;
            }

            return $container->make('cache')->store();
        } catch (Throwable) {
            return null;
        }
    }

    private function elapsedMs(int $startedAt): int
    {
        return max(0, (int) round((hrtime(true) - $startedAt) / 1_000_000));
    }
}
