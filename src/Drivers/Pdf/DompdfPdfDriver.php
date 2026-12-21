<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Pdf;

use Eidos\Forms\Contracts\PdfDriverContract;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\PdfDriverNotConfiguredException;
use ReflectionClass;

final class DompdfPdfDriver implements PdfDriverContract
{
    public function __construct(
        private readonly bool $enableRemote = false,
        private readonly int $maxPdfBytes = 20_971_520,
        private readonly string $dompdfClass = 'Dompdf\\Dompdf',
        private readonly string $optionsClass = 'Dompdf\\Options',
    ) {}

    public function render(string $html, PdfOptions $options): string
    {
        if (! class_exists($this->dompdfClass) || ! class_exists($this->optionsClass)) {
            throw new PdfDriverNotConfiguredException(
                'The [dompdf/dompdf] package is not installed. Install it or change [form-builder.pdf.driver] in config/form-builder.php.',
            );
        }

        $dompdfOptions = (new ReflectionClass($this->optionsClass))->newInstance();
        $this->invoke($dompdfOptions, 'set', ['isRemoteEnabled', $this->enableRemote]);
        $this->invoke($dompdfOptions, 'set', ['isPhpEnabled', false]);

        if (! $this->enableRemote) {
            $this->invoke($dompdfOptions, 'set', ['chroot', [sys_get_temp_dir()]]);
            $this->invoke($dompdfOptions, 'set', ['allowedProtocols', ['data://' => ['rules' => []]]]);
        }

        $dompdf = (new ReflectionClass($this->dompdfClass))->newInstance($dompdfOptions);
        $this->invoke($dompdf, 'setPaper', [$options->paper, $options->orientation]);
        $this->invoke($dompdf, 'loadHtml', [$html, 'UTF-8']);
        $this->invoke($dompdf, 'render');

        $output = $this->invoke($dompdf, 'output');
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
    private function invoke(object $target, string $method, array $arguments = []): mixed
    {
        $callback = [$target, $method];
        if (! is_callable($callback)) {
            throw new FormBuilderException(
                "PDF driver method [{$method}] is not available on the installed Dompdf package.",
                'pdf_render_failed',
            );
        }

        return $callback(...$arguments);
    }
}
