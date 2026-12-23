<?php

declare(strict_types=1);

namespace Eidos\Forms\Engine;

use Carbon\CarbonInterface;

final class Engine
{
    public const VERSION = 2;

    public const LOCALE_DATA_PATH = 'resources/engine/locale-data.json';

    public const MAX_CONDITION_DEPTH = 32;

    public const MAX_CONDITION_NODES = 1000;

    public const MAX_REGEX_PATTERN_LENGTH = 512;

    public const MAX_REGEX_SUBJECT_LENGTH = 10000;

    public const MAX_FORMULA_LENGTH = 2000;

    public const MAX_FORMULA_PARSE_DEPTH = 64;

    public const MAX_FORMULA_NODES = 1000;

    public const MAX_LOOKUP_ENTRIES = 1000;

    public const NODE_NAME_PATTERN = '/^[A-Za-z][A-Za-z0-9_-]*\z/';

    /** @var list<string> */
    public const RESERVED_NAMESPACES = [
        'context',
        'user',
        'index',
        'submission',
        'quiz',
        'score',
    ];

    /** @var list<string> */
    public const SERVER_ONLY_NAMESPACES = [
        'submission',
        'quiz',
    ];

    /** @var list<string> */
    public const CONDITION_CANONICAL_KEY_ORDER = [
        'op',
        'field',
        'cmp',
        'value',
        'valueField',
        'ci',
        'flags',
        'where',
        'rules',
        'rule',
        'key',
    ];

    /** @var list<string> */
    public const FORMULA_ERROR_CODES = [
        'E_ARITY',
        'E_DEPTH',
        'E_FORMAT',
        'E_PARSE',
        'E_SCOPE',
        'E_SERVER_ONLY',
        'E_TABLE_ORDER',
        'E_UNKNOWN_FUNCTION',
        'E_UNKNOWN_REFERENCE',
        'E_UNKNOWN_TABLE',
        'E_WILDCARD_CONTEXT',
    ];

    /** @var list<string> */
    public const QUANTIFIER_OPS = ['all', 'any', 'count', 'none'];

    /** @var list<string> */
    public const COMBINATOR_OPS = ['and', 'const', 'not', 'or', 'server'];

    /**
     * Build the top-level `engine` schema block emitted by SchemaSerializer.
     *
     * @return array{version: int, timezone: string, locale: string, serverNow: string, normalizeStrings: bool}
     */
    public static function schemaBlock(
        string $timezone,
        string $locale,
        CarbonInterface $serverNow,
        bool $normalizeStrings = true,
        ?LocaleData $localeData = null,
    ): array {
        $resolvedLocale = ($localeData ?? LocaleData::default())->resolveTag($locale);
        $utc = $serverNow->toDateTimeImmutable()->setTimezone(new \DateTimeZone('UTC'));

        return [
            'version' => self::VERSION,
            'timezone' => $timezone !== '' ? $timezone : 'UTC',
            'locale' => $resolvedLocale,
            'serverNow' => $utc->format('Y-m-d\TH:i:s.v\Z'),
            'normalizeStrings' => $normalizeStrings,
        ];
    }

    public static function packageRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    public static function localeDataPath(): string
    {
        return self::packageRoot().'/'.self::LOCALE_DATA_PATH;
    }
}
