<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Dsr;

enum VerificationMethod: string
{
    case AuthenticatedAccount = 'authenticated_account';
    case EmailLink = 'email_link';
    case DocumentCheck = 'document_check';
    case Other = 'other';
}
