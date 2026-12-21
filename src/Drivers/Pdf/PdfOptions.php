<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Pdf;

use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;

final readonly class PdfOptions
{
    /**
     * @param  'portrait'|'landscape'  $orientation
     * @param  int|float|array{top?: int|float, right?: int|float, bottom?: int|float, left?: int|float}  $marginMm
     */
    public function __construct(
        public string $paper = 'a4',
        public string $orientation = 'portrait',
        public ?string $title = null,
        public int|float|array $marginMm = 12,
        public ?string $headerHtml = null,
        public ?string $footerHtml = null,
        public string $filename = 'form.pdf',
    ) {
        if ($this->paper === '' || preg_match('/^[A-Za-z0-9\-]+$/', $this->paper) !== 1) {
            throw new InvalidArgumentException("Invalid PDF paper size [{$this->paper}].");
        }

        self::assertValidOrientation($this->orientation);
        self::assertValidMargins($this->marginMm);

        if (trim($this->filename) === '') {
            throw new InvalidArgumentException('PDF filename must not be empty.');
        }
    }

    /**
     * Build PDF options from `config('form-builder.pdf')` with optional overrides.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function fromConfig(array $overrides = []): self
    {
        $defaults = self::readPdfConfig();

        $rawPaper = array_key_exists('paper', $overrides)
            ? $overrides['paper']
            : ($defaults['paper'] ?? 'a4');
        $paper = is_string($rawPaper) && preg_match('/^[A-Za-z0-9\-]+$/', trim($rawPaper)) === 1
            ? strtolower(trim($rawPaper))
            : 'a4';

        $rawOrientation = array_key_exists('orientation', $overrides)
            ? $overrides['orientation']
            : ($defaults['orientation'] ?? 'portrait');
        $orientation = is_string($rawOrientation) && strtolower(trim($rawOrientation)) === 'landscape'
            ? 'landscape'
            : 'portrait';

        $rawTitle = array_key_exists('title', $overrides)
            ? $overrides['title']
            : ($defaults['title'] ?? null);
        $title = is_string($rawTitle) ? $rawTitle : null;

        $rawMargin = array_key_exists('marginMm', $overrides)
            ? $overrides['marginMm']
            : (array_key_exists('margin_mm', $overrides)
                ? $overrides['margin_mm']
                : ($defaults['margin_mm'] ?? 12));
        $marginMm = self::normalizeMarginInput($rawMargin);

        $rawHeader = array_key_exists('headerHtml', $overrides)
            ? $overrides['headerHtml']
            : (array_key_exists('header_html', $overrides)
                ? $overrides['header_html']
                : ($defaults['header_html'] ?? null));
        $headerHtml = is_string($rawHeader) ? $rawHeader : null;

        $rawFooter = array_key_exists('footerHtml', $overrides)
            ? $overrides['footerHtml']
            : (array_key_exists('footer_html', $overrides)
                ? $overrides['footer_html']
                : ($defaults['footer_html'] ?? null));
        $footerHtml = is_string($rawFooter) ? $rawFooter : null;

        $rawFilename = array_key_exists('filename', $overrides)
            ? $overrides['filename']
            : ($defaults['filename'] ?? 'form.pdf');
        $filename = is_string($rawFilename) && trim($rawFilename) !== ''
            ? trim($rawFilename)
            : 'form.pdf';

        return new self(
            paper: $paper,
            orientation: $orientation,
            title: $title,
            marginMm: $marginMm,
            headerHtml: $headerHtml,
            footerHtml: $footerHtml,
            filename: $filename,
        );
    }

    public function isLandscape(): bool
    {
        return $this->orientation === 'landscape';
    }

    /**
     * @return array{top: float, right: float, bottom: float, left: float}
     */
    public function normalizedMargins(): array
    {
        if (is_array($this->marginMm)) {
            return [
                'top' => self::clampMargin($this->marginMm['top'] ?? 12),
                'right' => self::clampMargin($this->marginMm['right'] ?? 12),
                'bottom' => self::clampMargin($this->marginMm['bottom'] ?? 12),
                'left' => self::clampMargin($this->marginMm['left'] ?? 12),
            ];
        }

        $value = self::clampMargin($this->marginMm);

        return [
            'top' => $value,
            'right' => $value,
            'bottom' => $value,
            'left' => $value,
        ];
    }

    public function sanitizedFilename(): string
    {
        $stripped = preg_replace('/[\x00-\x1F\x7F\/\\\\":*?<>|]+/', '-', $this->filename);
        $clean = is_string($stripped) ? trim($stripped, ' .-') : '';

        if ($clean === '') {
            return 'form.pdf';
        }

        return str_ends_with(strtolower($clean), '.pdf') ? $clean : "{$clean}.pdf";
    }

    /**
     * @return array<string, mixed>
     */
    private static function readPdfConfig(): array
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return [];
        }

        $config = $container->make('config');
        if (! $config instanceof ConfigRepository) {
            return [];
        }

        $pdf = $config->get('form-builder.pdf', []);
        if (! is_array($pdf)) {
            return [];
        }

        /** @var array<string, mixed> $pdf */
        return $pdf;
    }

    /**
     * @return int|float|array{top?: int|float, right?: int|float, bottom?: int|float, left?: int|float}
     */
    private static function normalizeMarginInput(mixed $rawMargin): int|float|array
    {
        if (is_int($rawMargin) && $rawMargin >= 0) {
            return $rawMargin;
        }

        if (is_float($rawMargin) && is_finite($rawMargin) && $rawMargin >= 0.0) {
            return $rawMargin;
        }

        if (is_array($rawMargin)) {
            /** @var array{top?: int|float, right?: int|float, bottom?: int|float, left?: int|float} $normalized */
            $normalized = [];

            foreach (['top', 'right', 'bottom', 'left'] as $side) {
                $value = $rawMargin[$side] ?? null;
                if (is_int($value) && $value >= 0) {
                    $normalized[$side] = $value;
                } elseif (is_float($value) && is_finite($value) && $value >= 0.0) {
                    $normalized[$side] = $value;
                }
            }

            return $normalized;
        }

        return 12;
    }

    private static function assertValidOrientation(string $orientation): void
    {
        if (! in_array($orientation, ['portrait', 'landscape'], true)) {
            throw new InvalidArgumentException("Invalid PDF orientation [{$orientation}]. Expected 'portrait' or 'landscape'.");
        }
    }

    /**
     * @param  int|float|array<array-key, mixed>  $marginMm
     */
    private static function assertValidMargins(int|float|array $marginMm): void
    {
        if (is_array($marginMm)) {
            foreach ($marginMm as $side => $value) {
                if (! in_array($side, ['top', 'right', 'bottom', 'left'], true)) {
                    throw new InvalidArgumentException("Invalid PDF margin side [{$side}].");
                }

                if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || $value < 0) {
                    throw new InvalidArgumentException("PDF margin [{$side}] must be a non-negative finite number.");
                }
            }

            return;
        }

        if (! is_finite((float) $marginMm) || $marginMm < 0) {
            throw new InvalidArgumentException('PDF margin must be a non-negative finite number.');
        }
    }

    private static function clampMargin(int|float $value): float
    {
        $float = (float) $value;

        return is_finite($float) && $float >= 0.0 ? $float : 0.0;
    }
}
