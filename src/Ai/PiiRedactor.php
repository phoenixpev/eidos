<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai;

use Eidos\Forms\Contracts\PiiRedactorContract;

/**
 * Best-effort structured PII redactor applied ONLY when `ai.pii_policy` explicitly selects `'redact'`.
 *
 * Note: regex redaction cannot reliably strip free-text names, addresses, or contextual
 * identifiers from LLM prompts; `ai.pii_policy.default` stays `'block'` for that reason.
 */
final class PiiRedactor implements PiiRedactorContract
{
    /**
     * @param  list<string>  $categories
     */
    public function redact(string $text, array $categories = []): string
    {
        if ($text === '') {
            return '';
        }

        $applyAll = $categories === [];
        $normalized = array_fill_keys(array_map('strtolower', $categories), true);
        $redacted = $text;

        if ($applyAll || isset($normalized['email'])) {
            $redacted = preg_replace(
                '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/',
                '[REDACTED_EMAIL]',
                $redacted,
            ) ?? $redacted;
        }

        if ($applyAll || isset($normalized['financial'])) {
            // IBAN-like strings.
            $redacted = preg_replace(
                '/\b[A-Z]{2}\d{2}(?:\s?[A-Z0-9]{4}){3,7}(?:\s?[A-Z0-9]{1,4})?\b/i',
                '[REDACTED_IBAN]',
                $redacted,
            ) ?? $redacted;

            // Card-like digit runs (13-19 digits allowing spaces/hyphens).
            $redacted = preg_replace(
                '/\b(?:\d[\s\-]?){12,18}\d\b/',
                '[REDACTED_CARD]',
                $redacted,
            ) ?? $redacted;
        }

        if ($applyAll || isset($normalized['government_id'])) {
            // SSN / national-ID style patterns (e.g. 123-45-6789).
            $redacted = preg_replace(
                '/\b\d{3}-\d{2}-\d{4}\b/',
                '[REDACTED_ID]',
                $redacted,
            ) ?? $redacted;
        }

        if ($applyAll || isset($normalized['phone'])) {
            $redacted = preg_replace(
                '/(?<!\w)(?:\+?\d{1,3}[\s.\-]?)?(?:\(\d{2,4}\)|\d{2,4})[\s.\-]?\d{3,4}[\s.\-]?\d{3,4}(?!\w)/',
                '[REDACTED_PHONE]',
                $redacted,
            ) ?? $redacted;
        }

        if ($applyAll || isset($normalized['credential'])) {
            $redacted = preg_replace(
                '/\b(Bearer|Basic)\s+[A-Za-z0-9\-._~+\/]+=*/i',
                '$1 [REDACTED_CREDENTIAL]',
                $redacted,
            ) ?? $redacted;
        }

        return $redacted;
    }
}
