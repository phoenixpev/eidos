<?php

declare(strict_types=1);

namespace Eidos\Forms\Print;

use InvalidArgumentException;

final readonly class BlankOptions
{
    public const string MODE_WRITE_IN = 'write_in';

    public const string MODE_LIST_ALL = 'list_all';

    public const string MODE_LIST_TOP = 'list_top';

    private function __construct(
        public string $mode,
        public int $limit = 10,
    ) {}

    public static function writeIn(): self
    {
        return new self(self::MODE_WRITE_IN, 0);
    }

    public static function listAll(): self
    {
        return new self(self::MODE_LIST_ALL, 500);
    }

    public static function listTop(int $limit = 10): self
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('BlankOptions::listTop() limit must be at least 1.');
        }

        return new self(self::MODE_LIST_TOP, min(500, $limit));
    }

    public static function fromMode(string $mode, int $limit = 10): self
    {
        return match (strtolower(trim($mode))) {
            self::MODE_LIST_ALL => self::listAll(),
            self::MODE_LIST_TOP => self::listTop(max(1, $limit)),
            default => self::writeIn(),
        };
    }
}
