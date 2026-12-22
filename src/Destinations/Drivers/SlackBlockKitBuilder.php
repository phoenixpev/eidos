<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Drivers;

final class SlackBlockKitBuilder
{
    public const MAX_HEADER_LENGTH = 150;

    public const MAX_FIELDS_PER_SECTION = 10;

    public const MAX_FIELD_TEXT_LENGTH = 2000;

    public const MAX_FALLBACK_LENGTH = 3000;

    /**
     * Build a Slack Block Kit message payload with strict mrkdwn escaping and section chunking.
     *
     * @param  array<array-key, scalar|null>  $fields
     * @return array{text: string, blocks: list<array<string, mixed>>}
     */
    public function build(
        string $title,
        array $fields = [],
        ?string $linkLabel = null,
        ?string $linkUrl = null,
        ?string $fallbackText = null,
    ): array {
        $plainTitle = SlackMrkdwnEscaper::plainText($title, self::MAX_HEADER_LENGTH);
        $blocks = [];

        if ($plainTitle !== '') {
            $blocks[] = [
                'type' => 'header',
                'text' => [
                    'type' => 'plain_text',
                    'text' => $plainTitle,
                    'emoji' => true,
                ],
            ];
        }

        $sectionFields = [];
        foreach ($fields as $label => $rawValue) {
            $valueString = match (true) {
                $rawValue === null => '',
                is_bool($rawValue) => $rawValue ? 'true' : 'false',
                default => (string) $rawValue,
            };

            $safeLabel = SlackMrkdwnEscaper::escapeAndTruncate((string) $label, 120);
            $safeValue = SlackMrkdwnEscaper::escapeAndTruncate($valueString !== '' ? $valueString : '—', self::MAX_FIELD_TEXT_LENGTH - 130);

            $sectionFields[] = [
                'type' => 'mrkdwn',
                'text' => "*{$safeLabel}*\n{$safeValue}",
            ];
        }

        if ($sectionFields !== []) {
            foreach (array_chunk($sectionFields, self::MAX_FIELDS_PER_SECTION) as $chunk) {
                $blocks[] = [
                    'type' => 'section',
                    'fields' => $chunk,
                ];
            }
        }

        $safeLinkUrl = $this->sanitizeLinkUrl($linkUrl);
        if ($safeLinkUrl !== null && $linkLabel !== null && trim($linkLabel) !== '') {
            $safeLinkLabel = SlackMrkdwnEscaper::escapeAndTruncate(trim($linkLabel), 150);
            $blocks[] = [
                'type' => 'context',
                'elements' => [
                    [
                        'type' => 'mrkdwn',
                        'text' => "<{$safeLinkUrl}|{$safeLinkLabel}>",
                    ],
                ],
            ];
        }

        $rawFallback = $fallbackText !== null && trim($fallbackText) !== ''
            ? $fallbackText
            : ($plainTitle !== '' ? $plainTitle : 'New form notification');

        return [
            'text' => SlackMrkdwnEscaper::escapeAndTruncate($rawFallback, self::MAX_FALLBACK_LENGTH),
            'blocks' => $blocks,
        ];
    }

    private function sanitizeLinkUrl(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }

        $trimmed = trim($url);
        if (preg_match('/[\x00-\x20\x7F<>|]/', $trimmed) === 1) {
            return null;
        }

        $scheme = parse_url($trimmed, PHP_URL_SCHEME);
        if (! is_string($scheme)) {
            return null;
        }

        $lower = strtolower($scheme);
        if ($lower !== 'https' && $lower !== 'http') {
            return null;
        }

        return $trimmed;
    }
}
