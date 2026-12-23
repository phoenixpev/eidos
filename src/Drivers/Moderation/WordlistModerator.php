<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Moderation;

use Eidos\Forms\Contracts\ModeratorContract;
use Eidos\Forms\Moderation\ModerationCategory;
use Eidos\Forms\Moderation\ModerationFlag;
use Eidos\Forms\Moderation\ModerationInput;
use Eidos\Forms\Moderation\ModerationResult;
use Illuminate\Support\Str;
use Normalizer;

final class WordlistModerator implements ModeratorContract
{
    public const DEFAULT_MAX_CHARS = 100_000;

    /** @var array<int|string, string> */
    private const LEET_MAP = [
        '0' => 'o',
        '1' => 'i',
        '3' => 'e',
        '4' => 'a',
        '5' => 's',
        '7' => 't',
        '@' => 'a',
        '$' => 's',
    ];

    private readonly string $basePath;

    /** @var list<string> */
    private readonly array $allowList;

    private readonly string $fallbackLocale;

    private readonly int $maxChars;

    /**
     * @var array<string, array{
     *     mtime: int|false,
     *     single: array<string, array{term: string, severity: float, category: ModerationCategory}>,
     *     multi: array<string, list<array{tokens: list<string>, term: string, severity: float, category: ModerationCategory}>>,
     * }>
     */
    private array $listCache = [];

    /**
     * @var array{
     *     single: array<string, true>,
     *     multi: array<string, list<list<string>>>,
     * }
     */
    private array $normalizedAllow;

    /**
     * @param  list<string>  $allow
     */
    public function __construct(
        ?string $path = null,
        array $allow = [],
        string $fallbackLocale = 'en',
        int $maxChars = self::DEFAULT_MAX_CHARS,
    ) {
        $this->basePath = $path !== null && trim($path) !== ''
            ? rtrim(trim($path), '/\\')
            : dirname(__DIR__, 3).DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'moderation'.DIRECTORY_SEPARATOR.'wordlists';
        $this->allowList = $allow;
        $this->fallbackLocale = $this->sanitizeLocale($fallbackLocale) ?? 'en';
        $this->maxChars = max(1, $maxChars);
        $this->normalizedAllow = $this->compileAllowList($this->allowList);
    }

    public function name(): string
    {
        return 'wordlist';
    }

    public function isRemote(): bool
    {
        return false;
    }

    public function moderate(ModerationInput $input): ModerationResult
    {
        $startedAt = hrtime(true);
        $text = mb_check_encoding($input->text, 'UTF-8')
            ? $input->text
            : (string) mb_convert_encoding($input->text, 'UTF-8', 'UTF-8');

        if ($text === '') {
            return ModerationResult::clean();
        }

        if (mb_strlen($text, 'UTF-8') > $this->maxChars) {
            $text = mb_substr($text, 0, $this->maxChars, 'UTF-8');
        }

        $wordlist = $this->loadWordlist($input->locale);
        if ($wordlist['single'] === [] && $wordlist['multi'] === []) {
            return ModerationResult::clean();
        }

        $normalized = $this->normalizeWithOffsetMap($text);
        $tokens = $this->tokenize($normalized['chars']);
        if ($tokens === []) {
            return ModerationResult::clean();
        }

        $allowedRanges = $this->collectAllowedTokenRanges($tokens);
        $allowedCategories = [];
        foreach ($input->categories as $category) {
            $allowedCategories[$category->value] = true;
        }

        /** @var array<string, array{category: ModerationCategory, maxScore: float, terms: list<string>, spans: list<array{0: int, 1: int}>}> $grouped */
        $grouped = [];
        $tokenCount = count($tokens);

        for ($i = 0; $i < $tokenCount; $i++) {
            $currentToken = $tokens[$i]['token'];

            // Multi-word phrases checked first so longer matches take precedence over individual tokens.
            $multiCandidates = $wordlist['multi'][$currentToken] ?? [];
            foreach ($multiCandidates as $entry) {
                $phraseLength = count($entry['tokens']);
                if ($i + $phraseLength > $tokenCount) {
                    continue;
                }

                $matches = true;
                for ($offset = 1; $offset < $phraseLength; $offset++) {
                    if ($tokens[$i + $offset]['token'] !== $entry['tokens'][$offset]) {
                        $matches = false;
                        break;
                    }
                }

                if (! $matches) {
                    continue;
                }

                $endIdx = $i + $phraseLength - 1;
                if ($this->isTokenRangeAllowed($i, $endIdx, $allowedRanges)) {
                    continue;
                }

                if ($allowedCategories !== [] && ! isset($allowedCategories[$entry['category']->value])) {
                    continue;
                }

                $span = $this->tokenRangeToOriginalSpan($tokens, $normalized['offsets'], $i, $endIdx);
                $this->recordMatch($grouped, $entry['category'], $entry['severity'], $entry['term'], $span);
            }

            if (isset($wordlist['single'][$currentToken]) && ! $this->isTokenRangeAllowed($i, $i, $allowedRanges)) {
                $entry = $wordlist['single'][$currentToken];
                if ($allowedCategories !== [] && ! isset($allowedCategories[$entry['category']->value])) {
                    continue;
                }

                $span = $this->tokenRangeToOriginalSpan($tokens, $normalized['offsets'], $i, $i);
                $this->recordMatch($grouped, $entry['category'], $entry['severity'], $entry['term'], $span);
            }
        }

        $flags = [];
        foreach ($grouped as $bucket) {
            $flags[] = new ModerationFlag(
                category: $bucket['category'],
                score: $bucket['maxScore'],
                moderator: $this->name(),
                label: implode(', ', $bucket['terms']),
                spans: $bucket['spans'],
            );
        }

        $latencyMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        return new ModerationResult(flags: $flags, latencyMs: max(0, $latencyMs));
    }

    /**
     * Normalize text via NFKC, case-fold, diacritic strip, leet folding, and run collapse (<= 2),
     * preserving an exact UTF-8 code point offset map back to the original string.
     *
     * @return array{chars: list<string>, offsets: list<array{0: int, 1: int}>}
     */
    private function normalizeWithOffsetMap(string $text): array
    {
        $rawChars = mb_str_split($text, 1, 'UTF-8');
        /** @var list<string> $intermediateChars */
        $intermediateChars = [];
        /** @var list<array{0: int, 1: int}> $intermediateOffsets */
        $intermediateOffsets = [];
        $hasNormalizer = class_exists(Normalizer::class);

        foreach ($rawChars as $origIndex => $rawChar) {
            if ($intermediateOffsets !== [] && preg_match('/^\p{M}$/u', $rawChar) === 1) {
                $lastIdx = count($intermediateOffsets) - 1;
                $intermediateOffsets[$lastIdx][1] = $origIndex + 1;

                continue;
            }

            $working = $rawChar;
            if ($hasNormalizer) {
                $nfkc = Normalizer::normalize($working, Normalizer::FORM_KC);
                if (is_string($nfkc)) {
                    $working = $nfkc;
                }
            }

            $working = mb_strtolower($working, 'UTF-8');

            if ($hasNormalizer) {
                $nfkd = Normalizer::normalize($working, Normalizer::FORM_KD);
                if (is_string($nfkd)) {
                    $stripped = preg_replace('/\p{M}+/u', '', $nfkd);
                    $working = is_string($stripped) ? $stripped : $nfkd;
                }
            } else {
                $ascii = Str::ascii($working);
                if ($ascii !== '') {
                    $working = mb_strtolower($ascii, 'UTF-8');
                }
            }

            $working = strtr($working, self::LEET_MAP);

            foreach (mb_str_split($working, 1, 'UTF-8') as $emittedChar) {
                $intermediateChars[] = $emittedChar;
                $intermediateOffsets[] = [$origIndex, $origIndex + 1];
            }
        }

        // Collapse runs of more than 2 identical normalized characters down to 2, extending original span end.
        $collapsedChars = [];
        $collapsedOffsets = [];
        $previousChar = null;
        $runLength = 0;

        foreach ($intermediateChars as $idx => $char) {
            $offset = $intermediateOffsets[$idx];

            if ($previousChar === $char) {
                $runLength++;
                if ($runLength > 2) {
                    $lastKept = count($collapsedOffsets) - 1;
                    if ($offset[1] > $collapsedOffsets[$lastKept][1]) {
                        $collapsedOffsets[$lastKept][1] = $offset[1];
                    }

                    continue;
                }
            } else {
                $previousChar = $char;
                $runLength = 1;
            }

            $collapsedChars[] = $char;
            $collapsedOffsets[] = $offset;
        }

        return [
            'chars' => $collapsedChars,
            'offsets' => $collapsedOffsets,
        ];
    }

    /**
     * @param  list<string>  $chars
     * @return list<array{token: string, start: int, end: int}>
     */
    private function tokenize(array $chars): array
    {
        $tokens = [];
        $length = count($chars);
        $index = 0;

        while ($index < $length) {
            if (preg_match('/[\p{L}\p{N}_]/u', $chars[$index]) !== 1) {
                $index++;

                continue;
            }

            $start = $index;
            $token = '';
            while ($index < $length && preg_match('/[\p{L}\p{N}_]/u', $chars[$index]) === 1) {
                $token .= $chars[$index];
                $index++;
            }

            $tokens[] = [
                'token' => $token,
                'start' => $start,
                'end' => $index - 1,
            ];
        }

        return $tokens;
    }

    /**
     * @param  list<string>  $allow
     * @return array{single: array<string, true>, multi: array<string, list<list<string>>>}
     */
    private function compileAllowList(array $allow): array
    {
        $single = [];
        $multi = [];

        foreach ($allow as $entry) {
            if (trim($entry) === '') {
                continue;
            }

            $normalized = $this->normalizeWithOffsetMap($entry);
            $tokens = array_map(
                static fn (array $item): string => $item['token'],
                $this->tokenize($normalized['chars']),
            );
            if ($tokens === []) {
                continue;
            }

            if (count($tokens) === 1) {
                $single[$tokens[0]] = true;
            } else {
                $multi[$tokens[0]][] = $tokens;
            }
        }

        return [
            'single' => $single,
            'multi' => $multi,
        ];
    }

    /**
     * @param  list<array{token: string, start: int, end: int}>  $tokens
     * @return list<array{0: int, 1: int}>
     */
    private function collectAllowedTokenRanges(array $tokens): array
    {
        if ($this->normalizedAllow['single'] === [] && $this->normalizedAllow['multi'] === []) {
            return [];
        }

        $ranges = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $word = $tokens[$i]['token'];
            if (isset($this->normalizedAllow['single'][$word])) {
                $ranges[] = [$i, $i];
            }

            foreach ($this->normalizedAllow['multi'][$word] ?? [] as $phraseTokens) {
                $phraseLength = count($phraseTokens);
                if ($i + $phraseLength > $count) {
                    continue;
                }

                $matches = true;
                for ($offset = 1; $offset < $phraseLength; $offset++) {
                    if ($tokens[$i + $offset]['token'] !== $phraseTokens[$offset]) {
                        $matches = false;
                        break;
                    }
                }

                if ($matches) {
                    $ranges[] = [$i, $i + $phraseLength - 1];
                }
            }
        }

        return $ranges;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $allowedRanges
     */
    private function isTokenRangeAllowed(int $startIdx, int $endIdx, array $allowedRanges): bool
    {
        foreach ($allowedRanges as $range) {
            if ($range[0] <= $startIdx && $endIdx <= $range[1]) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{token: string, start: int, end: int}>  $tokens
     * @param  list<array{0: int, 1: int}>  $offsets
     * @return array{0: int, 1: int}
     */
    private function tokenRangeToOriginalSpan(array $tokens, array $offsets, int $startIdx, int $endIdx): array
    {
        $origStart = $offsets[$tokens[$startIdx]['start']][0];
        $origEnd = $offsets[$tokens[$endIdx]['end']][1];

        return [$origStart, max(1, $origEnd - $origStart)];
    }

    /**
     * @param  array<string, array{category: ModerationCategory, maxScore: float, terms: list<string>, spans: list<array{0: int, 1: int}>}>  $grouped
     * @param  array{0: int, 1: int}  $span
     */
    private function recordMatch(
        array &$grouped,
        ModerationCategory $category,
        float $severity,
        string $term,
        array $span,
    ): void {
        $key = $category->value;
        if (! isset($grouped[$key])) {
            $grouped[$key] = [
                'category' => $category,
                'maxScore' => $severity,
                'terms' => [$term],
                'spans' => [$span],
            ];

            return;
        }

        if ($severity > $grouped[$key]['maxScore']) {
            $grouped[$key]['maxScore'] = $severity;
        }

        if (! in_array($term, $grouped[$key]['terms'], true)) {
            $grouped[$key]['terms'][] = $term;
        }

        $grouped[$key]['spans'][] = $span;
    }

    /**
     * @return array{
     *     single: array<string, array{term: string, severity: float, category: ModerationCategory}>,
     *     multi: array<string, list<array{tokens: list<string>, term: string, severity: float, category: ModerationCategory}>>,
     * }
     */
    private function loadWordlist(?string $locale): array
    {
        $filePath = $this->resolveWordlistFile($locale);
        if ($filePath === null) {
            return ['single' => [], 'multi' => []];
        }

        $mtime = @filemtime($filePath);
        if (isset($this->listCache[$filePath]) && $this->listCache[$filePath]['mtime'] === $mtime) {
            return [
                'single' => $this->listCache[$filePath]['single'],
                'multi' => $this->listCache[$filePath]['multi'],
            ];
        }

        $lines = @file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return ['single' => [], 'multi' => []];
        }

        $single = [];
        $multi = [];

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $parts = explode('|', $line);
            $rawTerm = trim($parts[0]);
            if ($rawTerm === '') {
                continue;
            }

            $severity = 1.0;
            if (isset($parts[1]) && is_numeric(trim($parts[1]))) {
                $parsedSeverity = (float) trim($parts[1]);
                if (is_finite($parsedSeverity)) {
                    $severity = max(0.0, min(1.0, $parsedSeverity));
                }
            }

            $category = ModerationCategory::Profanity;
            if (isset($parts[2]) && trim($parts[2]) !== '') {
                $category = ModerationCategory::tryFrom(strtolower(trim($parts[2]))) ?? ModerationCategory::Profanity;
            }

            $normalized = $this->normalizeWithOffsetMap($rawTerm);
            $tokens = array_map(
                static fn (array $item): string => $item['token'],
                $this->tokenize($normalized['chars']),
            );
            if ($tokens === []) {
                continue;
            }

            $canonicalTerm = implode(' ', $tokens);

            if (count($tokens) === 1) {
                $single[$tokens[0]] = [
                    'term' => $canonicalTerm,
                    'severity' => $severity,
                    'category' => $category,
                ];
            } else {
                $multi[$tokens[0]][] = [
                    'tokens' => $tokens,
                    'term' => $canonicalTerm,
                    'severity' => $severity,
                    'category' => $category,
                ];
            }
        }

        $this->listCache[$filePath] = [
            'mtime' => $mtime,
            'single' => $single,
            'multi' => $multi,
        ];

        return ['single' => $single, 'multi' => $multi];
    }

    private function resolveWordlistFile(?string $locale): ?string
    {
        $candidates = [];
        $sanitized = $this->sanitizeLocale($locale);
        if ($sanitized !== null) {
            $candidates[] = $sanitized;
            $baseLang = explode('-', str_replace('_', '-', $sanitized))[0];
            if ($baseLang !== '' && $baseLang !== $sanitized) {
                $candidates[] = $baseLang;
            }
        }

        if (! in_array($this->fallbackLocale, $candidates, true)) {
            $candidates[] = $this->fallbackLocale;
        }

        foreach ($candidates as $candidate) {
            $path = $this->basePath.DIRECTORY_SEPARATOR.$candidate.'.txt';
            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return null;
    }

    private function sanitizeLocale(?string $locale): ?string
    {
        if ($locale === null) {
            return null;
        }

        $trimmed = trim(str_replace('_', '-', $locale));
        if ($trimmed === '' || preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $trimmed) !== 1) {
            return null;
        }

        return strtolower($trimmed);
    }
}
