<?php

declare(strict_types=1);

namespace Eidos\Forms\I18n;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use Throwable;

/**
 * Hardened XLIFF 1.2 encoder/decoder.
 *
 * Rejects UTF-16/UTF-32 BOMs, NUL bytes, non-UTF-8 encodings, and DOCTYPE/ENTITY declarations
 * before parsing with libxml (`LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOBLANKS`).
 */
final class XliffCodec
{
    private const int MAX_BYTES = 10_485_760;

    /**
     * @param  list<array{id: string, source: string, target: string, state: string, sourceHash: string, note: string|null}>  $units
     */
    public function encode(string $sourceLocale, string $targetLocale, string $original, array $units): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $xliff = $dom->createElement('xliff');
        $xliff->setAttribute('version', '1.2');
        $xliff->setAttribute('xmlns', 'urn:oasis:names:tc:xliff:document:1.2');
        $dom->appendChild($xliff);

        $file = $dom->createElement('file');
        $file->setAttribute('source-language', $sourceLocale);
        $file->setAttribute('target-language', $targetLocale);
        $file->setAttribute('datatype', 'plaintext');
        $file->setAttribute('original', $original);
        $xliff->appendChild($file);

        $body = $dom->createElement('body');
        $file->appendChild($body);

        foreach ($units as $unit) {
            $transUnit = $dom->createElement('trans-unit');
            $transUnit->setAttribute('id', $unit['id']);
            $transUnit->setAttribute('extradata', $unit['sourceHash']);

            $source = $dom->createElement('source');
            $source->appendChild($dom->createTextNode($unit['source']));
            $transUnit->appendChild($source);

            $target = $dom->createElement('target');
            $target->setAttribute('state', $unit['state']);
            $target->appendChild($dom->createTextNode($unit['target']));
            $transUnit->appendChild($target);

            if ($unit['note'] !== null && $unit['note'] !== '') {
                $note = $dom->createElement('note');
                $note->appendChild($dom->createTextNode($unit['note']));
                $transUnit->appendChild($note);
            }

            $body->appendChild($transUnit);
        }

        $xml = $dom->saveXML();
        if (! is_string($xml)) {
            throw new InvalidArgumentException('Failed to serialize XLIFF 1.2 document.');
        }

        return $xml;
    }

    /**
     * @return array{
     *     sourceLocale: string|null,
     *     targetLocale: string|null,
     *     original: string|null,
     *     units: list<array{id: string, source: string, target: string, state: string, sourceHash: string|null, note: string|null}>,
     * }
     *
     * @throws InvalidArgumentException
     */
    public function decode(string $xml): array
    {
        $this->assertSafeXml($xml);

        $previousUseErrors = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;

            $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOBLANKS);
            if (! $loaded) {
                throw new InvalidArgumentException('Invalid XLIFF 1.2 XML syntax.');
            }

            if ($dom->doctype !== null) {
                throw new InvalidArgumentException('DOCTYPE declarations are forbidden in XLIFF imports.');
            }

            $root = $dom->documentElement;
            if (! $root instanceof DOMElement || strtolower($root->localName) !== 'xliff') {
                throw new InvalidArgumentException('Root element must be <xliff>.');
            }

            $sourceLocale = null;
            $targetLocale = null;
            $original = null;
            $files = $dom->getElementsByTagName('file');
            if ($files->length > 0) {
                $firstFile = $files->item(0);
                if ($firstFile instanceof DOMElement) {
                    $src = $firstFile->getAttribute('source-language');
                    $tgt = $firstFile->getAttribute('target-language');
                    $orig = $firstFile->getAttribute('original');
                    $sourceLocale = $src !== '' ? $src : null;
                    $targetLocale = $tgt !== '' ? $tgt : null;
                    $original = $orig !== '' ? $orig : null;
                }
            }

            $units = [];
            $transUnits = $dom->getElementsByTagName('trans-unit');
            foreach ($transUnits as $node) {
                if (! $node instanceof DOMElement) {
                    continue;
                }

                $id = trim($node->getAttribute('id'));
                if ($id === '') {
                    continue;
                }

                $sourceHash = trim($node->getAttribute('extradata'));
                $sourceNodes = $node->getElementsByTagName('source');
                $targetNodes = $node->getElementsByTagName('target');
                $noteNodes = $node->getElementsByTagName('note');

                $sourceText = $sourceNodes->length > 0 ? (string) $sourceNodes->item(0)?->textContent : '';
                $targetElement = $targetNodes->length > 0 ? $targetNodes->item(0) : null;
                $targetText = $targetElement !== null ? (string) $targetElement->textContent : '';
                $state = $targetElement instanceof DOMElement ? trim($targetElement->getAttribute('state')) : '';
                $noteText = $noteNodes->length > 0 ? (string) $noteNodes->item(0)?->textContent : null;

                $units[] = [
                    'id' => $id,
                    'source' => $sourceText,
                    'target' => $targetText,
                    'state' => $state !== '' ? $state : ($targetText !== '' ? 'translated' : 'needs-translation'),
                    'sourceHash' => $sourceHash !== '' ? $sourceHash : null,
                    'note' => $noteText !== '' ? $noteText : null,
                ];
            }

            return [
                'sourceLocale' => $sourceLocale,
                'targetLocale' => $targetLocale,
                'original' => $original,
                'units' => $units,
            ];
        } catch (Throwable $exception) {
            if ($exception instanceof InvalidArgumentException) {
                throw $exception;
            }

            throw new InvalidArgumentException('Failed to parse XLIFF 1.2 document.', previous: $exception);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousUseErrors);
        }
    }

    private function assertSafeXml(string $xml): void
    {
        if ($xml === '' || strlen($xml) > self::MAX_BYTES) {
            throw new InvalidArgumentException('XLIFF document is empty or exceeds the maximum size limit.');
        }

        // Reject UTF-16 / UTF-32 BOMs and embedded NUL bytes that could bypass DOCTYPE/ENTITY inspection.
        if (
            str_starts_with($xml, "\xFE\xFF")
            || str_starts_with($xml, "\xFF\xFE")
            || str_starts_with($xml, "\x00\x00\xFE\xFF")
            || str_starts_with($xml, "\xFF\xFE\x00\x00")
            || str_contains($xml, "\x00")
        ) {
            throw new InvalidArgumentException('XLIFF imports must be UTF-8 encoded without NUL bytes or UTF-16/UTF-32 BOMs.');
        }

        if (! mb_check_encoding($xml, 'UTF-8')) {
            throw new InvalidArgumentException('XLIFF imports must be valid UTF-8.');
        }

        if (preg_match('/<\?xml\b[^>]*\bencoding\s*=\s*["\']([^"\']+)["\']/i', $xml, $matches) === 1) {
            if (strtoupper(trim($matches[1])) !== 'UTF-8') {
                throw new InvalidArgumentException('Only UTF-8 XML encoding declarations are permitted in XLIFF imports.');
            }
        }

        if (preg_match('/<\s*!\s*(?:DOCTYPE|ENTITY)\b/i', $xml) === 1) {
            throw new InvalidArgumentException('DOCTYPE and ENTITY declarations are forbidden in XLIFF imports.');
        }
    }
}
