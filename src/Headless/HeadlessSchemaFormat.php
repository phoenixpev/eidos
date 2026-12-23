<?php

declare(strict_types=1);

namespace Eidos\Forms\Headless;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Request;

final class HeadlessSchemaFormat
{
    public const CURRENT = 1;

    public const HEADER = 'X-Form-Builder-Schema-Format';

    /**
     * Negotiate `X-Form-Builder-Schema-Format` against supported formats.
     * Returns null when the client requests an unsupported or malformed format version.
     */
    public static function negotiate(Request $request, ?ConfigRepository $config = null): ?int
    {
        $supported = self::supportedFormats($config);
        $rawHeader = $request->header(self::HEADER);

        if ($rawHeader === null || trim($rawHeader) === '') {
            return $supported[0] ?? self::CURRENT;
        }

        $trimmed = trim($rawHeader);
        if (ctype_digit($trimmed) === false) {
            return null;
        }

        $requested = (int) $trimmed;

        return in_array($requested, $supported, true) ? $requested : null;
    }

    /**
     * @return list<int>
     */
    public static function supportedFormats(?ConfigRepository $config = null): array
    {
        $raw = $config?->get('form-builder.headless.supported_schema_formats', [self::CURRENT]);
        if (! is_array($raw) || $raw === []) {
            return [self::CURRENT];
        }

        /** @var list<int> $formats */
        $formats = [];
        foreach ($raw as $entry) {
            if (is_int($entry) && $entry >= 1) {
                $formats[] = $entry;
            }
        }

        return $formats !== [] ? $formats : [self::CURRENT];
    }
}
