<?php

declare(strict_types=1);

namespace Eidos\Forms\I18n;

use InvalidArgumentException;
use JsonException;

final class JsonTranslationCodec
{
    /**
     * @param  list<array{id: string, source: string, target: string, state: string, sourceHash: string, note: string|null}>  $units
     */
    public function encode(string $sourceLocale, string $targetLocale, string $formKey, array $units): string
    {
        $entries = [];
        $sourceHashes = [];
        $sources = [];

        foreach ($units as $unit) {
            $entries[$unit['id']] = $unit['target'];
            $sourceHashes[$unit['id']] = $unit['sourceHash'];
            $sources[$unit['id']] = $unit['source'];
        }

        $payload = [
            '_meta' => [
                'formKey' => $formKey,
                'sourceLocale' => $sourceLocale,
                'targetLocale' => $targetLocale,
                'sourceHashes' => $sourceHashes,
                'sources' => $sources,
            ],
            ...$entries,
        ];

        return json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * @return array{
     *     sourceLocale: string|null,
     *     targetLocale: string|null,
     *     formKey: string|null,
     *     units: list<array{id: string, source: string, target: string, state: string, sourceHash: string|null, note: string|null}>,
     * }
     */
    public function decode(string $json): array
    {
        try {
            $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Invalid JSON translation file.', previous: $exception);
        }

        if (! is_array($decoded)) {
            throw new InvalidArgumentException('JSON translation file must contain a JSON object.');
        }

        $meta = isset($decoded['_meta']) && is_array($decoded['_meta']) ? $decoded['_meta'] : [];
        $sourceHashes = isset($meta['sourceHashes']) && is_array($meta['sourceHashes']) ? $meta['sourceHashes'] : [];
        $sources = isset($meta['sources']) && is_array($meta['sources']) ? $meta['sources'] : [];

        $units = [];
        foreach ($decoded as $key => $value) {
            if (! is_string($key) || $key === '_meta' || ! is_string($value)) {
                continue;
            }

            $source = isset($sources[$key]) && is_string($sources[$key]) ? $sources[$key] : '';
            $sourceHash = isset($sourceHashes[$key]) && is_string($sourceHashes[$key]) ? $sourceHashes[$key] : null;

            $units[] = [
                'id' => $key,
                'source' => $source,
                'target' => $value,
                'state' => $value !== '' ? 'translated' : 'needs-translation',
                'sourceHash' => $sourceHash,
                'note' => null,
            ];
        }

        return [
            'sourceLocale' => isset($meta['sourceLocale']) && is_string($meta['sourceLocale']) ? $meta['sourceLocale'] : null,
            'targetLocale' => isset($meta['targetLocale']) && is_string($meta['targetLocale']) ? $meta['targetLocale'] : null,
            'formKey' => isset($meta['formKey']) && is_string($meta['formKey']) ? $meta['formKey'] : null,
            'units' => $units,
        ];
    }
}
