<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class PdfDriverNotConfiguredException extends FormBuilderException
{
    public const ERROR_CODE = 'pdf_driver_not_configured';

    public const STATUS_CODE = 500;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'PDF export driver is not configured. Set [form-builder.pdf.driver] in config/form-builder.php to a supported driver (dompdf, browsershot, or gotenberg).',
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, self::ERROR_CODE, self::STATUS_CODE, $context, $previous);
    }
}
