<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Drivers;

use Eidos\Forms\Exceptions\InvalidDestinationConfigException;
use Eidos\Forms\Support\FormErrorCode;

final class TeamsAdaptiveCardBuilder
{
    public const DEFAULT_MAX_BODY_BYTES = 27_648;

    public const DEFAULT_CARD_VERSION = '1.4';

    /**
     * Build a Microsoft Teams Workflows Adaptive Card v1.4 message payload.
     *
     * @param  array<array-key, scalar|null>  $facts
     * @return array<string, mixed>
     *
     * @throws InvalidDestinationConfigException
     */
    public function build(
        string $title,
        array $facts = [],
        ?string $linkLabel = null,
        ?string $linkUrl = null,
        int $maxBodyBytes = self::DEFAULT_MAX_BODY_BYTES,
        string $cardVersion = self::DEFAULT_CARD_VERSION,
    ): array {
        $encoded = $this->buildEncoded($title, $facts, $linkLabel, $linkUrl, $maxBodyBytes, $cardVersion);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * Build and JSON-encode the Adaptive Card message, trimming facts cleanly to stay within `$maxBodyBytes`.
     *
     * @param  array<array-key, scalar|null>  $facts
     *
     * @throws InvalidDestinationConfigException
     */
    public function buildEncoded(
        string $title,
        array $facts = [],
        ?string $linkLabel = null,
        ?string $linkUrl = null,
        int $maxBodyBytes = self::DEFAULT_MAX_BODY_BYTES,
        string $cardVersion = self::DEFAULT_CARD_VERSION,
    ): string {
        $factItems = [];
        foreach ($facts as $label => $rawValue) {
            $valueString = match (true) {
                $rawValue === null => '',
                is_bool($rawValue) => $rawValue ? 'true' : 'false',
                default => (string) $rawValue,
            };

            $factItems[] = [
                'title' => self::escapeMarkdown((string) $label),
                'value' => self::escapeMarkdown($valueString !== '' ? $valueString : '—'),
            ];
        }

        $safeTitle = self::escapeMarkdown($title);
        $safeLinkUrl = $this->sanitizeLinkUrl($linkUrl);
        $safeLinkLabel = $linkLabel !== null && trim($linkLabel) !== '' ? trim($linkLabel) : null;

        $dropped = 0;
        while (true) {
            $payload = $this->assemblePayload($safeTitle, $factItems, $dropped, $safeLinkLabel, $safeLinkUrl, $cardVersion);
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            if (strlen($encoded) <= $maxBodyBytes) {
                return $encoded;
            }

            if ($factItems === []) {
                throw new InvalidDestinationConfigException(
                    "Teams Adaptive Card payload exceeds the maximum allowed size of {$maxBodyBytes} bytes.",
                    errorCode: FormErrorCode::TeamsPayloadTooLarge->value,
                );
            }

            array_pop($factItems);
            $dropped++;
        }
    }

    /**
     * Escape Adaptive Card markdown control characters in user-supplied text.
     */
    public static function escapeMarkdown(string $text): string
    {
        return str_replace(
            ['\\', '*', '_', '[', ']', '(', ')', '`', '~', '<', '>', '#', '|'],
            ['\\\\', '\\*', '\\_', '\\[', '\\]', '\\(', '\\)', '\\`', '\\~', '\\<', '\\>', '\\#', '\\|'],
            $text,
        );
    }

    /**
     * @param  list<array{title: string, value: string}>  $factItems
     * @return array<string, mixed>
     */
    private function assemblePayload(
        string $safeTitle,
        array $factItems,
        int $dropped,
        ?string $linkLabel,
        ?string $linkUrl,
        string $cardVersion,
    ): array {
        $body = [
            [
                'type' => 'TextBlock',
                'text' => $safeTitle,
                'weight' => 'Bolder',
                'size' => 'Medium',
                'wrap' => true,
            ],
        ];

        if ($factItems !== []) {
            $body[] = [
                'type' => 'FactSet',
                'facts' => $factItems,
            ];
        }

        if ($dropped > 0) {
            $body[] = [
                'type' => 'TextBlock',
                'text' => "+{$dropped} more fields, open the submission to view",
                'isSubtle' => true,
                'wrap' => true,
            ];
        }

        $card = [
            '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
            'type' => 'AdaptiveCard',
            'version' => $cardVersion,
            'body' => $body,
        ];

        if ($linkUrl !== null && $linkLabel !== null) {
            $card['actions'] = [
                [
                    'type' => 'Action.OpenUrl',
                    'title' => $linkLabel,
                    'url' => $linkUrl,
                ],
            ];
        }

        return [
            'type' => 'message',
            'attachments' => [
                [
                    'contentType' => 'application/vnd.microsoft.card.adaptive',
                    'contentUrl' => null,
                    'content' => $card,
                ],
            ],
        ];
    }

    private function sanitizeLinkUrl(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }

        $trimmed = trim($url);
        if (preg_match('/[\x00-\x20\x7F]/', $trimmed) === 1) {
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
