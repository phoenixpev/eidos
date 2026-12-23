<?php

declare(strict_types=1);

namespace Eidos\Forms\Randomization;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * Deterministic server-only randomization using PHP's Xoshiro256StarStar PRNG (E09 §5).
 */
final class RandomizerService
{
    public function resolveSeed(
        RandomizationConfig $config,
        string $formKey,
        ?string $userMorph = null,
        string|int|null $userId = null,
        ?int $persistedSeed = null,
        ?int $attemptSeed = null,
        ?string $appKey = null,
    ): ?int {
        return match ($config->seedSource) {
            SeedSource::Disabled => null,
            SeedSource::Fixed => $config->fixedSeed,
            SeedSource::PerAttempt => $attemptSeed ?? $persistedSeed ?? random_int(1, 4_294_967_295),
            SeedSource::PerRespondent => $this->resolveRespondentSeed(
                $config,
                $formKey,
                $userMorph,
                $userId,
                $persistedSeed,
                $appKey,
            ),
        };
    }

    public function deriveAuthenticatedSeed(
        string $formKey,
        string $userMorph,
        string|int $userId,
        int $seedVersion,
        string $appKey,
    ): int {
        if ($appKey === '') {
            throw new \RuntimeException('Application key is required to derive authenticated randomization seeds.');
        }

        $digest = hash_hmac('sha256', "{$formKey}|{$userMorph}|{$userId}|{$seedVersion}", $appKey, true);
        /** @var array{1: int}|false $unpacked */
        $unpacked = unpack('N', substr($digest, 0, 4));
        if ($unpacked === false) {
            throw new \RuntimeException('Failed to unpack randomization seed.');
        }

        return $unpacked[1];
    }

    public function makeRandomizer(int $seed, string $nodePath, string $purpose): Randomizer
    {
        $binarySeed = hash('sha256', "{$seed}|{$nodePath}|{$purpose}", true);

        return new Randomizer(new Xoshiro256StarStar($binarySeed));
    }

    /**
     * Shuffle a list while preserving the exact authored index of every pinned index.
     *
     * @template T
     *
     * @param  list<T>  $items
     * @param  list<int>  $pinnedIndices
     * @return list<T>
     */
    public function shuffleWithPins(
        array $items,
        string $nodePath,
        string $purpose,
        int $seed,
        array $pinnedIndices = [],
    ): array {
        $count = count($items);
        if ($count <= 1) {
            return $items;
        }

        /** @var array<int, true> $pinnedMap */
        $pinnedMap = [];
        foreach ($pinnedIndices as $index) {
            if ($index >= 0 && $index < $count) {
                $pinnedMap[$index] = true;
            }
        }

        /** @var list<T> $unpinned */
        $unpinned = [];
        for ($i = 0; $i < $count; $i++) {
            if (! isset($pinnedMap[$i])) {
                $unpinned[] = $items[$i];
            }
        }

        if (count($unpinned) <= 1) {
            return $items;
        }

        $shuffled = $this->makeRandomizer($seed, $nodePath, $purpose)->shuffleArray($unpinned);

        $result = [];
        $cursor = 0;
        for ($i = 0; $i < $count; $i++) {
            if (isset($pinnedMap[$i])) {
                $result[] = $items[$i];
            } else {
                $result[] = $shuffled[$cursor];
                $cursor++;
            }
        }

        return $result;
    }

    /**
     * Deterministically pick `$count` distinct entries from `$items` using the `draw` purpose.
     *
     * @template T
     *
     * @param  list<T>  $items
     * @return list<T>
     */
    public function pick(
        array $items,
        int $count,
        string $nodePath,
        string $purpose,
        int $seed,
    ): array {
        if ($count <= 0 || $items === []) {
            return [];
        }

        if ($count >= count($items)) {
            return $items;
        }

        $pickedKeys = $this->makeRandomizer($seed, $nodePath, $purpose)->pickArrayKeys($items, $count);

        $picked = [];
        foreach ($pickedKeys as $key) {
            $picked[] = $items[$key];
        }

        return $picked;
    }

    private function resolveRespondentSeed(
        RandomizationConfig $config,
        string $formKey,
        ?string $userMorph,
        string|int|null $userId,
        ?int $persistedSeed,
        ?string $appKey,
    ): int {
        if ($userMorph !== null && $userMorph !== '' && $userId !== null && $userId !== '') {
            $resolvedKey = $appKey ?? '';
            if ($resolvedKey === '' && function_exists('config')) {
                $configured = config('app.key');
                $resolvedKey = is_string($configured) ? $configured : '';
            }

            return $this->deriveAuthenticatedSeed(
                $formKey,
                $userMorph,
                $userId,
                $config->seedVersion,
                $resolvedKey,
            );
        }

        return $persistedSeed ?? random_int(1, 4_294_967_295);
    }
}
