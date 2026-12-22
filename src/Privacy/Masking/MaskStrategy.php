<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Masking;

use Closure;
use InvalidArgumentException;

final class MaskStrategy
{
    public const KIND_LAST = 'last';

    public const KIND_FIRST = 'first';

    public const KIND_EMAIL = 'email';

    public const KIND_FULL = 'full';

    public const KIND_DATE = 'date';

    public const KIND_CUSTOM = 'custom';

    private const BULLETS_FOUR = '••••';

    private const BULLETS_EIGHT = '••••••••';

    /** @var array<string, Closure(mixed): string> */
    private static array $customStrategies = [];

    /** @var (Closure(mixed): string)|null */
    private readonly ?Closure $customFormatter;

    /**
     * @param  (Closure(mixed): string)|null  $customFormatter
     */
    private function __construct(
        public readonly string $kind,
        public readonly int $count = 4,
        public readonly ?string $customName = null,
        ?Closure $customFormatter = null,
    ) {
        $this->customFormatter = $customFormatter;
    }

    public static function last(int $n = 4): self
    {
        return new self(self::KIND_LAST, max(0, $n));
    }

    public static function first(int $n = 1): self
    {
        return new self(self::KIND_FIRST, max(0, $n));
    }

    public static function email(): self
    {
        return new self(self::KIND_EMAIL, 0);
    }

    public static function full(): self
    {
        return new self(self::KIND_FULL, 0);
    }

    public static function date(): self
    {
        return new self(self::KIND_DATE, 0);
    }

    /**
     * @param  Closure(mixed): string  $formatter
     */
    public static function custom(Closure $formatter, ?string $name = null): self
    {
        return new self(self::KIND_CUSTOM, 0, $name, $formatter);
    }

    /**
     * Register a named custom mask strategy reusable from config or fluent calls.
     *
     * @param  Closure(mixed): string  $formatter
     */
    public static function register(string $name, Closure $formatter): void
    {
        $normalized = strtolower(trim($name));
        if ($normalized === '') {
            throw new InvalidArgumentException('Custom mask strategy name must not be empty.');
        }

        self::$customStrategies[$normalized] = $formatter;
    }

    public static function flushCustomStrategies(): void
    {
        self::$customStrategies = [];
    }

    public static function fromString(string $spec): self
    {
        $normalized = strtolower(trim($spec));

        if ($normalized === self::KIND_FULL) {
            return self::full();
        }
        if ($normalized === self::KIND_EMAIL) {
            return self::email();
        }
        if ($normalized === self::KIND_DATE) {
            return self::date();
        }
        if (preg_match('/^last(\d+)$/', $normalized, $matches) === 1) {
            return self::last((int) $matches[1]);
        }
        if ($normalized === self::KIND_LAST) {
            return self::last(4);
        }
        if (preg_match('/^first(\d+)$/', $normalized, $matches) === 1) {
            return self::first((int) $matches[1]);
        }
        if ($normalized === self::KIND_FIRST) {
            return self::first(1);
        }
        $custom = self::$customStrategies[$normalized] ?? null;
        if ($custom !== null) {
            return self::custom($custom, $normalized);
        }

        throw new InvalidArgumentException("Unknown mask strategy [{$spec}].");
    }

    public function apply(
        mixed $value,
        bool $isFile = false,
        ?string $mimeType = null,
        ?int $sizeBytes = null,
    ): string {
        if ($isFile) {
            return $this->formatHiddenFile($mimeType, $sizeBytes);
        }

        if ($this->kind === self::KIND_CUSTOM && $this->customFormatter !== null) {
            return ($this->customFormatter)($value);
        }

        if ($this->kind === self::KIND_FULL) {
            return self::BULLETS_EIGHT;
        }

        if (! is_scalar($value)) {
            return self::BULLETS_EIGHT;
        }

        $str = (string) $value;
        $len = mb_strlen($str, 'UTF-8');

        if ($len === 0) {
            return '';
        }

        return match ($this->kind) {
            self::KIND_LAST => $this->applyLast($str, $len),
            self::KIND_FIRST => $this->applyFirst($str, $len),
            self::KIND_EMAIL => $this->applyEmail($str),
            self::KIND_DATE => $this->applyDate($str),
            default => self::BULLETS_EIGHT,
        };
    }

    public function describe(): string
    {
        return match ($this->kind) {
            self::KIND_LAST => "last{$this->count}",
            self::KIND_FIRST => "first{$this->count}",
            self::KIND_CUSTOM => $this->customName !== null ? "custom:{$this->customName}" : 'custom',
            default => $this->kind,
        };
    }

    private function applyLast(string $str, int $len): string
    {
        $visible = min($this->count, (int) floor($len / 3));
        if ($visible <= 0) {
            return self::BULLETS_EIGHT;
        }

        return self::BULLETS_FOUR.' '.mb_substr($str, -$visible, null, 'UTF-8');
    }

    private function applyFirst(string $str, int $len): string
    {
        $visible = min($this->count, max(1, (int) floor($len / 3)));
        if ($len <= 1 || $visible <= 0) {
            return self::BULLETS_EIGHT;
        }

        return mb_substr($str, 0, $visible, 'UTF-8').' '.self::BULLETS_FOUR;
    }

    private function applyEmail(string $str): string
    {
        $trimmed = trim($str);
        $atPos = mb_strpos($trimmed, '@', 0, 'UTF-8');
        if ($atPos === false || $atPos === 0) {
            return self::BULLETS_EIGHT;
        }

        $firstChar = mb_substr($trimmed, 0, 1, 'UTF-8');
        $domain = mb_substr($trimmed, $atPos + 1, null, 'UTF-8');

        return "{$firstChar}•••@{$domain}";
    }

    private function applyDate(string $str): string
    {
        if (preg_match('/(\d{4})/', $str, $matches) === 1) {
            return "••/••/{$matches[1]}";
        }

        return self::BULLETS_EIGHT;
    }

    private function formatHiddenFile(?string $mimeType, ?int $sizeBytes): string
    {
        $meta = [];
        if ($mimeType !== null && trim($mimeType) !== '') {
            $ext = strtoupper(trim(substr($mimeType, strrpos($mimeType, '/') !== false ? strrpos($mimeType, '/') + 1 : 0)));
            if ($ext !== '') {
                $meta[] = $ext;
            }
        }
        if ($sizeBytes !== null && $sizeBytes >= 0) {
            $meta[] = $this->formatBytes($sizeBytes);
        }

        return $meta === []
            ? 'Hidden file'
            : 'Hidden file ('.implode(', ', $meta).')';
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1).' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 1).' KB';
        }

        return "{$bytes} B";
    }
}
