<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

/**
 * Deterministic SSR-safe DOM ID generator matching TS `engine/id.ts` 1:1.
 *
 * Slug rule: lowercase -> replace runs of characters outside `[a-z0-9_-]`
 * (including `.` and whitespace) with `-` -> collapse repeated `-` -> trim `-`.
 */
final class IdHelper
{
    public static function slug(string $value): string
    {
        $lower = strtolower($value);
        $replaced = preg_replace('/[^a-z0-9_-]+/', '-', $lower) ?? '';
        $collapsed = preg_replace('/-+/', '-', $replaced) ?? '';

        return trim($collapsed, '-');
    }

    public static function make(string $formId, string $path): string
    {
        $formSlug = self::slug($formId) ?: 'form';
        $pathSlug = self::slug($path) ?: 'field';

        return "fb-{$formSlug}-{$pathSlug}";
    }

    public static function hintId(string $formId, string $path): string
    {
        return self::make($formId, $path).'-hint';
    }

    public static function errorId(string $formId, string $path): string
    {
        return self::make($formId, $path).'-error';
    }

    public static function labelId(string $formId, string $path): string
    {
        return self::make($formId, $path).'-label';
    }
}
