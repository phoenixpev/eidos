<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum ResumableTransport: string
{
    case Auto = 'auto';
    case Tus = 'tus';
    case S3Multipart = 's3_multipart';
}
