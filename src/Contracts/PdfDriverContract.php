<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Drivers\Pdf\PdfOptions;

interface PdfDriverContract
{
    /**
     * Render an HTML document into raw PDF bytes.
     */
    public function render(string $html, PdfOptions $options): string;
}
