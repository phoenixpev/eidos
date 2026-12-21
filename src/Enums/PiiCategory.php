<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum PiiCategory: string
{
    case Name = 'name';
    case Email = 'email';
    case Phone = 'phone';
    case PostalAddress = 'postal_address';
    case PreciseLocation = 'precise_location';
    case GovernmentId = 'government_id';
    case Financial = 'financial';
    case Health = 'health';
    case Biometric = 'biometric';
    case Credential = 'credential';
    case FreeText = 'free_text';
    case Other = 'other';
}
