<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Pdf;

use Eidos\Forms\Contracts\PdfDriverContract;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\PdfDriverNotConfiguredException;

final class BrowsershotPdfDriver implements PdfDriverContract
{
    public function __construct(
        private readonly ?string $nodeBinary = null,
        private readonly ?string $npmBinary = null,
        private readonly ?string $chromePath = null,
        private readonly bool $noSandbox = false,
        private readonly int $timeoutSeconds = 30,
        private readonly int $maxPdfBytes = 20_971_520,
        private readonly string $browsershotClass = 'Spatie\\Browsershot\\Browsershot',
    ) {}

    public function render(string $html, PdfOptions $options): string
    {
        if (! class_exists($this->browsershotClass)) {
            throw new PdfDriverNotConfiguredException(
                'The [spatie/browsershot] package is not installed. Install it or change [form-builder.pdf.driver] in config/form-builder.php.',
            );
        }

        $shot = $this->invoke($this->browsershotClass, 'html', [$html]);
        if (! is_object($shot)) {
            throw new FormBuilderException('PDF driver failed to initialize a Browsershot instance.', 'pdf_render_failed');
        }

        $shot = $this->applyFluent($shot, 'format', [$this->formatPaper($options->paper)]);
        $shot = $this->applyFluent($shot, 'showBackground');

        if ($options->isLandscape()) {
            $shot = $this->applyFluent($shot, 'landscape');
        }

        $margins = $options->normalizedMargins();
        $shot = $this->applyFluent($shot, 'margins', [
            $margins['top'],
            $margins['right'],
            $margins['bottom'],
            $margins['left'],
            'mm',
        ]);

        if ($this->nodeBinary !== null && $this->nodeBinary !== '') {
            $shot = $this->applyFluent($shot, 'setNodeBinary', [$this->nodeBinary]);
        }

        if ($this->npmBinary !== null && $this->npmBinary !== '') {
            $shot = $this->applyFluent($shot, 'setNpmBinary', [$this->npmBinary]);
        }

        if ($this->chromePath !== null && $this->chromePath !== '') {
            $shot = $this->applyFluent($shot, 'setChromePath', [$this->chromePath]);
        }

        if ($this->noSandbox) {
            $shot = $this->applyFluent($shot, 'noSandbox');
        }

        $shot = $this->applyFluent($shot, 'timeout', [max(1, min(300, $this->timeoutSeconds))]);

        $hasHeader = $options->headerHtml !== null && $options->headerHtml !== '';
        $hasFooter = $options->footerHtml !== null && $options->footerHtml !== '';
        if ($hasHeader || $hasFooter) {
            $shot = $this->applyFluent($shot, 'showBrowserHeaderAndFooter');
            $shot = $this->applyFluent($shot, 'headerHtml', [$options->headerHtml ?? '<span></span>']);
            $shot = $this->applyFluent($shot, 'footerHtml', [$options->footerHtml ?? '<span></span>']);
        }

        $output = $this->invoke($shot, 'pdf');
        if (! is_string($output) || $output === '') {
            throw new FormBuilderException('PDF rendering returned an empty document.', 'pdf_render_failed');
        }

        $maxPdfBytes = max(1, $this->maxPdfBytes);
        if (strlen($output) > $maxPdfBytes) {
            throw new FormBuilderException('Generated PDF exceeds the maximum allowed size.', 'pdf_too_large', 413);
        }

        if (! str_starts_with($output, '%PDF-')) {
            throw new FormBuilderException('PDF rendering returned an invalid PDF document.', 'pdf_render_failed', 502);
        }

        return $output;
    }

    /**
     * @param  list<mixed>  $arguments
     */
    private function applyFluent(object $target, string $method, array $arguments = []): object
    {
        $result = $this->invoke($target, $method, $arguments);

        return is_object($result) ? $result : $target;
    }

    /**
     * @param  list<mixed>  $arguments
     */
    private function invoke(object|string $target, string $method, array $arguments = []): mixed
    {
        $callback = [$target, $method];
        if (! is_callable($callback)) {
            throw new FormBuilderException(
                "PDF driver method [{$method}] is not available on the installed Browsershot package.",
                'pdf_render_failed',
            );
        }

        return $callback(...$arguments);
    }

    private function formatPaper(string $paper): string
    {
        return match (strtolower($paper)) {
            'a0', 'a1', 'a2', 'a3', 'a4', 'a5', 'a6' => strtoupper($paper),
            'letter' => 'Letter',
            'legal' => 'Legal',
            'tabloid' => 'Tabloid',
            'ledger' => 'Ledger',
            default => $paper,
        };
    }
}
