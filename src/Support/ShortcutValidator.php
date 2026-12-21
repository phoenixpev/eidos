<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use InvalidArgumentException;

final class ShortcutValidator
{
    /** @var list<string> */
    private const array MODIFIER_ORDER = ['Mod', 'Ctrl', 'Meta', 'Alt', 'Shift'];

    /** @var array<string, string> */
    private const array MODIFIER_ALIASES = [
        'mod' => 'Mod',
        'ctrl' => 'Ctrl',
        'control' => 'Ctrl',
        'meta' => 'Meta',
        'alt' => 'Alt',
        'shift' => 'Shift',
    ];

    /** @var array<string, string> */
    private const array NAMED_KEYS = [
        'enter' => 'Enter',
        'escape' => 'Escape',
        'esc' => 'Escape',
        'tab' => 'Tab',
        'space' => 'Space',
        'backspace' => 'Backspace',
        'delete' => 'Delete',
        'del' => 'Delete',
        'insert' => 'Insert',
        'home' => 'Home',
        'end' => 'End',
        'pageup' => 'PageUp',
        'pagedown' => 'PageDown',
        'arrowup' => 'ArrowUp',
        'arrowdown' => 'ArrowDown',
        'arrowleft' => 'ArrowLeft',
        'arrowright' => 'ArrowRight',
        'plus' => 'Plus',
    ];

    /** @var list<string> */
    private const array RESERVED_WITH_PRIMARY_MOD = ['W', 'T', 'N', 'Q', 'R', 'L', 'Tab'];

    /** @var list<string> */
    private const array RESERVED_WITH_PRIMARY_MOD_AND_SHIFT = ['W', 'T', 'N', 'Q', 'R', 'Tab'];

    /**
     * Validate a keyboard shortcut combo, throwing InvalidArgumentException when invalid or unsafe.
     */
    public static function assertValid(string $shortcut): void
    {
        self::normalize($shortcut);
    }

    /**
     * Determine whether a keyboard shortcut combo is valid and safe to register.
     */
    public static function isValid(string $shortcut): bool
    {
        try {
            self::normalize($shortcut);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Validate and return the canonical casing and modifier order for a keyboard shortcut combo.
     */
    public static function normalize(string $shortcut): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $shortcut) === 1) {
            throw new InvalidArgumentException("Keyboard shortcut [{$shortcut}] cannot contain control characters.");
        }

        if (trim($shortcut) === '') {
            throw new InvalidArgumentException('Keyboard shortcut cannot be empty.');
        }

        $parts = array_map(trim(...), explode('+', $shortcut));

        foreach ($parts as $part) {
            if ($part === '') {
                throw new InvalidArgumentException("Invalid keyboard shortcut [{$shortcut}]: empty key segment.");
            }
        }

        $rawKey = array_pop($parts);
        $modifiers = self::parseModifiers($parts, $shortcut);

        if (array_key_exists(strtolower($rawKey), self::MODIFIER_ALIASES)) {
            throw new InvalidArgumentException("Keyboard shortcut [{$shortcut}] must include a non-modifier key.");
        }

        $key = self::normalizeKey($rawKey, $shortcut);

        $hasPrimaryModifier = isset($modifiers['Mod']) || isset($modifiers['Ctrl']) || isset($modifiers['Meta']);
        $hasAlt = isset($modifiers['Alt']);
        $hasShift = isset($modifiers['Shift']);

        if (! $hasPrimaryModifier && ! $hasAlt && ! self::isAllowlistedBareKey($key)) {
            throw new InvalidArgumentException(
                "Keyboard shortcut [{$shortcut}] must include a modifier (Mod, Ctrl, Meta, or Alt) unless it uses Escape or a function key (F1-F12) (WCAG 2.1.4).",
            );
        }

        $orderedModifiers = [];
        foreach (self::MODIFIER_ORDER as $modifier) {
            if (isset($modifiers[$modifier])) {
                $orderedModifiers[] = $modifier;
            }
        }

        $normalized = $orderedModifiers === [] ? $key : implode('+', [...$orderedModifiers, $key]);

        self::assertNotBrowserReserved($normalized, $key, $hasPrimaryModifier, $hasAlt, $hasShift);

        return $normalized;
    }

    /**
     * @param  list<string>  $rawModifiers
     * @return array<string, true>
     */
    private static function parseModifiers(array $rawModifiers, string $original): array
    {
        $modifiers = [];

        foreach ($rawModifiers as $rawModifier) {
            $lower = strtolower($rawModifier);

            if (! array_key_exists($lower, self::MODIFIER_ALIASES)) {
                throw new InvalidArgumentException("Invalid modifier [{$rawModifier}] in keyboard shortcut [{$original}].");
            }

            $canonical = self::MODIFIER_ALIASES[$lower];

            if (isset($modifiers[$canonical])) {
                throw new InvalidArgumentException("Duplicate modifier [{$canonical}] in keyboard shortcut [{$original}].");
            }

            $modifiers[$canonical] = true;
        }

        if (isset($modifiers['Mod']) && (isset($modifiers['Ctrl']) || isset($modifiers['Meta']))) {
            throw new InvalidArgumentException("Keyboard shortcut [{$original}] cannot combine [Mod] with [Ctrl] or [Meta].");
        }

        return $modifiers;
    }

    private static function normalizeKey(string $rawKey, string $original): string
    {
        $lower = strtolower($rawKey);

        if (array_key_exists($lower, self::NAMED_KEYS)) {
            return self::NAMED_KEYS[$lower];
        }

        if (preg_match('/^f([1-9]|1[0-2])$/', $lower, $matches) === 1) {
            return 'F'.$matches[1];
        }

        if (strlen($rawKey) === 1 && preg_match('/^[\x21-\x2A\x2C-\x7E]$/', $rawKey) === 1) {
            if ($rawKey >= 'a' && $rawKey <= 'z') {
                return strtoupper($rawKey);
            }

            return $rawKey;
        }

        throw new InvalidArgumentException("Invalid keyboard shortcut key [{$rawKey}] in [{$original}].");
    }

    private static function isAllowlistedBareKey(string $key): bool
    {
        return $key === 'Escape' || preg_match('/^F([1-9]|1[0-2])$/', $key) === 1;
    }

    private static function assertNotBrowserReserved(
        string $normalized,
        string $key,
        bool $hasPrimaryModifier,
        bool $hasAlt,
        bool $hasShift,
    ): void {
        if ($hasPrimaryModifier && ! $hasAlt) {
            if (! $hasShift && in_array($key, self::RESERVED_WITH_PRIMARY_MOD, true)) {
                throw new InvalidArgumentException("Keyboard shortcut [{$normalized}] is reserved by the browser.");
            }

            if ($hasShift && in_array($key, self::RESERVED_WITH_PRIMARY_MOD_AND_SHIFT, true)) {
                throw new InvalidArgumentException("Keyboard shortcut [{$normalized}] is reserved by the browser.");
            }
        }

        if ($hasPrimaryModifier && $hasAlt && $key === 'W') {
            throw new InvalidArgumentException("Keyboard shortcut [{$normalized}] is reserved by the browser or operating system.");
        }

        if ($hasAlt && ! $hasPrimaryModifier && ($key === 'Tab' || $key === 'F4')) {
            throw new InvalidArgumentException("Keyboard shortcut [{$normalized}] is reserved by the browser or operating system.");
        }
    }
}
