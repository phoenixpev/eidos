<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Pdf;

use Eidos\Forms\Contracts\PdfDriverContract;
use Eidos\Forms\Exceptions\PdfDriverNotConfiguredException;

final class NullPdfDriver implements PdfDriverContract
{
    public function render(string $html, PdfOptions $options): string
    {
        throw new PdfDriverNotConfiguredException(
            'PDF export is not configured. Set [form-builder.pdf.driver] in config/form-builder.php to one of: dompdf, browsershot, gotenberg.',
        );
    }
}
