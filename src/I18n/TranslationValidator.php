<?php

declare(strict_types=1);

namespace Eidos\Forms\I18n;

/**
 * Validates imported translation entries for placeholder parity, plural segment count,
 * HTML tag parity, unknown keys, and stale source hashes.
 */
final class TranslationValidator
{
    /**
     * @param  array<string, array{source: string, sourceHash: string, note: string, isConsent: bool}>  $knownEntries
     * @return array{errors: list<string>, warnings: list<string>}
     */
    public function validateEntry(
        string $key,
        string $target,
        array $knownEntries,
        ?string $exportedSourceHash = null,
    ): array {
        $errors = [];
        $warnings = [];

        if (! isset($knownEntries[$key])) {
            $errors[] = "Unknown translation key [{$key}].";

            return ['errors' => $errors, 'warnings' => $warnings];
        }

        $source = $knownEntries[$key]['source'];
        $currentHash = $knownEntries[$key]['sourceHash'];

        if ($exportedSourceHash !== null && ! hash_equals($currentHash, $exportedSourceHash)) {
            $warnings[] = "Stale source string for key [{$key}].";
        }

        $sourcePlaceholders = $this->extractPlaceholders($source);
        $targetPlaceholders = $this->extractPlaceholders($target);
        if ($sourcePlaceholders !== $targetPlaceholders) {
            $errors[] = "Placeholder mismatch for key [{$key}].";
        }

        $sourcePlurals = $this->countPipePluralSegments($source);
        $targetPlurals = $this->countPipePluralSegments($target);
        if ($sourcePlurals > 1 || $targetPlurals > 1) {
            if ($sourcePlurals !== $targetPlurals) {
                $errors[] = "Plural segment count mismatch for key [{$key}] (expected {$sourcePlurals}, got {$targetPlurals}).";
            }
        }

        $sourceTags = $this->extractHtmlTags($source);
        $targetTags = $this->extractHtmlTags($target);
        if ($sourceTags !== $targetTags) {
            $errors[] = "Disallowed or mismatched HTML tags in key [{$key}].";
        }

        return [
            'errors' => $errors,
            'warnings' => $warnings,
        ];
    }

    /**
     * @return list<string>
     */
    private function extractPlaceholders(string $text): array
    {
        $tokens = [];

        // Answer Piping placeholders: {{ ... }}
        if (preg_match_all('/\{\{\s*([^}]+?)\s*\}\}/', $text, $piped) > 0) {
            foreach ($piped[1] as $expr) {
                $target = trim(explode('|', $expr)[0]);
                if ($target !== '') {
                    $tokens[] = 'pipe:'.$target;
                }
            }
        }

        // Brace plural/interpolation tokens: {count}, {0}
        $withoutPiped = preg_replace('/\{\{[^}]+\}\}/', '', $text) ?? $text;
        if (preg_match_all('/\{([A-Za-z0-9_]+)\}/', $withoutPiped, $braces) > 0) {
            foreach ($braces[1] as $name) {
                $tokens[] = 'brace:'.$name;
            }
        }

        // Laravel :placeholder tokens (ignore URLs/timestamps like 12:30 or https://).
        if (preg_match_all('/(?<![A-Za-z0-9_\/]):([A-Za-z][A-Za-z0-9_]*)\b/', $withoutPiped, $laravel) > 0) {
            foreach ($laravel[1] as $name) {
                $tokens[] = 'colon:'.$name;
            }
        }

        sort($tokens, SORT_STRING);

        return array_values(array_unique($tokens));
    }

    private function countPipePluralSegments(string $text): int
    {
        // Ignore `|` inside `{{ ... }}` piping expressions.
        $withoutPiped = preg_replace('/\{\{[^}]+\}\}/', '', $text) ?? $text;
        $withoutEscaped = str_replace('\|', '', $withoutPiped);

        if (! str_contains($withoutEscaped, '|')) {
            return 1;
        }

        return substr_count($withoutEscaped, '|') + 1;
    }

    /**
     * @return list<string>
     */
    private function extractHtmlTags(string $text): array
    {
        if (! str_contains($text, '<')) {
            return [];
        }

        if (preg_match_all('/<\/?\s*([A-Za-z][A-Za-z0-9-]*)\b[^>]*>/s', $text, $matches) === 0) {
            return [];
        }

        $tags = [];
        foreach ($matches[0] as $fullTag) {
            $normalized = strtolower(preg_replace('/\s+/', ' ', trim($fullTag)) ?? trim($fullTag));
            $tags[] = $normalized;
        }

        sort($tags, SORT_STRING);

        return $tags;
    }
}
