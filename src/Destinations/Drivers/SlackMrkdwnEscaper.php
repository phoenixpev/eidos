<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Drivers;

final class SlackMrkdwnEscaper
{
    public static function escape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    /**
     * Safely escape Slack mrkdwn control characters and bound final length without splitting entities.
     */
    public static function escapeAndTruncate(string $text, int $maxLength = 2000): string
    {
        if ($maxLength <= 0) {
            return '';
        }

        $candidate = mb_strlen($text, 'UTF-8') > $maxLength
            ? mb_substr($text, 0, $maxLength, 'UTF-8')
            : $text;

        $escaped = self::escape($candidate);

        if (mb_strlen($escaped, 'UTF-8') <= $maxLength) {
            return $escaped;
        }

        $trimmed = mb_substr($escaped, 0, $maxLength, 'UTF-8');

        // Strip any dangling partial HTML entity produced by truncation.
        $cleaned = preg_replace('/&(?:a|am|amp|l|lt|g|gt)?$/', '', $trimmed);

        return is_string($cleaned) ? $cleaned : $trimmed;
    }

    public static function plainText(string $text, int $maxLength = 150): string
    {
        $singleLine = (string) preg_replace('/[\r\n\t]+/', ' ', $text);
        $trimmed = trim($singleLine);

        if (mb_strlen($trimmed, 'UTF-8') <= $maxLength) {
            return $trimmed;
        }

        if ($maxLength <= 1) {
            return mb_substr($trimmed, 0, max(0, $maxLength), 'UTF-8');
        }

        return mb_substr($trimmed, 0, $maxLength - 1, 'UTF-8').'…';
    }
}
