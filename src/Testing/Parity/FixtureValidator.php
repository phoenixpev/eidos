<?php

declare(strict_types=1);

namespace Eidos\Forms\Testing\Parity;

use Eidos\Forms\Engine\Engine;
use InvalidArgumentException;

/**
 * Hand-written structural validator for `fb-parity/1` fixture files (E10 §8).
 */
final class FixtureValidator
{
    /** @var list<string> */
    private const VALID_KINDS = ['condition', 'formula', 'normalize', 'canonical_number', 'unit_convert', 'recurrence_summary'];

    private const EMAIL_PATTERN = '/[A-Za-z0-9._%+\-]+@([A-Za-z0-9.\-]+\.[A-Za-z]{2,})/';

    /**
     * Validate a decoded parity fixture file and return validation error messages (empty if valid).
     *
     * @param  array<mixed, mixed>  $data
     * @param  array<string, true>  $seenIds
     * @return list<string>
     */
    public function validate(array $data, array &$seenIds = [], string $fileLabel = '<fixture>'): array
    {
        $errors = [];

        if (($data['format'] ?? null) !== 'fb-parity/1') {
            $errors[] = "{$fileLabel}: [format] must be 'fb-parity/1'.";
        }

        if (! isset($data['suite']) || ! is_string($data['suite']) || $data['suite'] === '') {
            $errors[] = "{$fileLabel}: [suite] must be a non-empty string.";
        }

        if (! isset($data['engineVersion']) || ! is_int($data['engineVersion']) || $data['engineVersion'] < 1) {
            $errors[] = "{$fileLabel}: [engineVersion] must be a positive integer.";
        }

        $cases = $data['cases'] ?? null;
        if (! is_array($cases) || ! array_is_list($cases)) {
            $errors[] = "{$fileLabel}: [cases] must be a JSON array.";

            return $errors;
        }

        foreach ($cases as $index => $case) {
            $prefix = "{$fileLabel}#{$index}";
            if (! is_array($case)) {
                $errors[] = "{$prefix}: case must be an object.";

                continue;
            }

            $id = $case['id'] ?? null;
            if (! is_string($id) || $id === '') {
                $errors[] = "{$prefix}: [id] must be a non-empty string.";
            } else {
                $prefix = "{$fileLabel}:{$id}";
                if (isset($seenIds[$id])) {
                    $errors[] = "{$prefix}: duplicate case id [{$id}].";
                }
                $seenIds[$id] = true;
            }

            $kind = $case['kind'] ?? null;
            if (! is_string($kind) || ! in_array($kind, self::VALID_KINDS, true)) {
                $errors[] = "{$prefix}: [kind] must be one of ".implode(', ', self::VALID_KINDS).'.';

                continue;
            }

            if ($kind !== 'unit_convert' && $kind !== 'recurrence_summary' && (! array_key_exists('state', $case) || ! is_array($case['state']))) {
                $errors[] = "{$prefix}: [state] must be an object.";
            }

            $this->validateByKind($kind, $case, $prefix, $errors);
            $this->checkNoRealEmails($case, $prefix, $errors);
        }

        return $errors;
    }

    /**
     * @param  array<mixed, mixed>  $data
     * @param  array<string, true>  $seenIds
     */
    public function assertValid(array $data, array &$seenIds = [], string $fileLabel = '<fixture>'): void
    {
        $errors = $this->validate($data, $seenIds, $fileLabel);
        if ($errors !== []) {
            throw new InvalidArgumentException(implode("\n", $errors));
        }
    }

    /**
     * @param  array<mixed, mixed>  $case
     * @param  list<string>  $errors
     */
    private function validateByKind(string $kind, array $case, string $prefix, array &$errors): void
    {
        if ($kind === 'condition') {
            if (! isset($case['ast']) || ! is_array($case['ast'])) {
                $errors[] = "{$prefix}: condition case requires object [ast].";
            }
            if (! array_key_exists('expect', $case) || ! is_bool($case['expect'])) {
                $errors[] = "{$prefix}: condition case requires boolean [expect].";
            }

            return;
        }

        if ($kind === 'formula') {
            if (! isset($case['expression']) || ! is_string($case['expression'])) {
                $errors[] = "{$prefix}: formula case requires string [expression].";
            }
            $hasExpect = array_key_exists('expect', $case);
            $hasError = array_key_exists('expectError', $case);
            if ($hasExpect === $hasError) {
                $errors[] = "{$prefix}: formula case must specify exactly one of [expect] or [expectError].";
            }
            if ($hasError) {
                $code = $case['expectError'];
                if (! is_string($code) || ! in_array($code, Engine::FORMULA_ERROR_CODES, true)) {
                    $errors[] = "{$prefix}: invalid [expectError] code.";
                }
            }
            if (array_key_exists('expectCanonical', $case) && ! is_string($case['expectCanonical'])) {
                $errors[] = "{$prefix}: [expectCanonical] must be a string.";
            }

            return;
        }

        if ($kind === 'normalize') {
            if (! array_key_exists('input', $case)) {
                $errors[] = "{$prefix}: normalize case requires [input].";
            }
            if (! array_key_exists('expect', $case)) {
                $errors[] = "{$prefix}: normalize case requires [expect].";
            }

            return;
        }

        if ($kind === 'unit_convert') {
            if (! isset($case['value']) || (! is_int($case['value']) && ! is_float($case['value']))) {
                $errors[] = "{$prefix}: unit_convert case requires numeric [value].";
            }
            if (! isset($case['from']) || ! is_string($case['from']) || $case['from'] === '') {
                $errors[] = "{$prefix}: unit_convert case requires non-empty string [from].";
            }
            if (! isset($case['to']) || ! is_string($case['to']) || $case['to'] === '') {
                $errors[] = "{$prefix}: unit_convert case requires non-empty string [to].";
            }
            if (! array_key_exists('expect', $case) || (! is_int($case['expect']) && ! is_float($case['expect']))) {
                $errors[] = "{$prefix}: unit_convert case requires numeric [expect].";
            }

            return;
        }

        if ($kind === 'recurrence_summary') {
            if (! isset($case['rrule']) || ! is_string($case['rrule']) || $case['rrule'] === '') {
                $errors[] = "{$prefix}: recurrence_summary case requires non-empty string [rrule].";
            }
            if (! array_key_exists('expect', $case) || ! is_string($case['expect'])) {
                $errors[] = "{$prefix}: recurrence_summary case requires string [expect].";
            }

            return;
        }

        // canonical_number
        if (! array_key_exists('input', $case) || (! is_int($case['input']) && ! is_float($case['input']))) {
            $errors[] = "{$prefix}: canonical_number case requires numeric [input].";
        }
        if (! array_key_exists('expect', $case) || ! is_string($case['expect'])) {
            $errors[] = "{$prefix}: canonical_number case requires string [expect].";
        }
    }

    /**
     * Reject email-like strings outside `@example.*` domains (E10 §8).
     *
     * @param  list<string>  $errors
     */
    private function checkNoRealEmails(mixed $value, string $prefix, array &$errors): void
    {
        if (is_string($value)) {
            if (preg_match_all(self::EMAIL_PATTERN, $value, $matches) > 0) {
                foreach ($matches[1] as $domain) {
                    $lower = strtolower($domain);
                    if (! str_starts_with($lower, 'example.') && $lower !== 'example.com' && $lower !== 'example.org' && $lower !== 'example.net') {
                        $errors[] = "{$prefix}: email-like string outside @example.* domain found.";
                    }
                }
            }

            return;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                $this->checkNoRealEmails($item, $prefix, $errors);
            }
        }
    }
}
