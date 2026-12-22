<?php

declare(strict_types=1);

namespace Eidos\Forms\Choice;

use Eidos\Forms\Fields\AbstractOptionField;

/**
 * Helper for migrating legacy draft payloads created before allowOther() companion paths were enabled.
 */
final class ChoiceMigration
{
    /**
     * Move unknown option value(s) from $fieldPath into the companion $otherPath and substitute $sentinel.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string|int>  $knownValues
     * @return array<string, mixed>
     */
    public static function moveUnknownToOther(
        array $data,
        string $fieldPath,
        array $knownValues,
        string $sentinel = AbstractOptionField::DEFAULT_OTHER_SENTINEL,
        ?string $otherPath = null,
    ): array {
        if (! array_key_exists($fieldPath, $data)) {
            return $data;
        }

        $targetOtherPath = $otherPath !== null && trim($otherPath) !== ''
            ? trim($otherPath)
            : "{$fieldPath}_other";

        $value = $data[$fieldPath];
        if ($value === null || $value === '') {
            return $data;
        }

        // Handle Wave 4A inline { value, other } shape transparently as well.
        if (is_array($value) && ! array_is_list($value) && array_key_exists('value', $value)) {
            $inlineValue = $value['value'];
            $inlineOther = is_string($value['other'] ?? null) ? trim($value['other']) : null;
            if ($inlineValue === $sentinel || self::isUnknownScalar($inlineValue, $knownValues)) {
                $data[$fieldPath] = $sentinel;
                $data[$targetOtherPath] = ($inlineOther !== null && $inlineOther !== '')
                    ? $inlineOther
                    : (is_string($inlineValue) && $inlineValue !== $sentinel ? trim($inlineValue) : ($data[$targetOtherPath] ?? null));
            } else {
                $data[$fieldPath] = $inlineValue;
            }

            return $data;
        }

        if (is_array($value) && array_is_list($value)) {
            $kept = [];
            $unknowns = [];

            foreach ($value as $entry) {
                if ($entry === $sentinel) {
                    if (! in_array($sentinel, $kept, true)) {
                        $kept[] = $sentinel;
                    }

                    continue;
                }

                if (self::isUnknownScalar($entry, $knownValues)) {
                    $text = trim((string) $entry);
                    if ($text !== '') {
                        $unknowns[] = $text;
                    }
                    if (! in_array($sentinel, $kept, true)) {
                        $kept[] = $sentinel;
                    }

                    continue;
                }

                $kept[] = $entry;
            }

            $data[$fieldPath] = $kept;
            if ($unknowns !== []) {
                $existing = isset($data[$targetOtherPath]) && is_string($data[$targetOtherPath]) && trim($data[$targetOtherPath]) !== ''
                    ? trim($data[$targetOtherPath])
                    : null;
                $joined = implode(', ', $unknowns);
                $data[$targetOtherPath] = $existing !== null ? "{$existing}, {$joined}" : $joined;
            }

            return $data;
        }

        if (self::isUnknownScalar($value, $knownValues) && $value !== $sentinel) {
            $text = trim((string) $value);
            if ($text !== '') {
                $data[$fieldPath] = $sentinel;
                $data[$targetOtherPath] = $text;
            }
        }

        return $data;
    }

    /**
     * @param  list<string|int>  $knownValues
     */
    private static function isUnknownScalar(mixed $value, array $knownValues): bool
    {
        if (! is_string($value) && ! is_int($value)) {
            return false;
        }

        foreach ($knownValues as $known) {
            if ($known === $value || (string) $known === (string) $value) {
                return false;
            }
        }

        return true;
    }
}
