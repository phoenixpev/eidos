<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum AddressPart: string
{
    case Line1 = 'line1';
    case Line2 = 'line2';
    case Line3 = 'line3';
    case Locality = 'locality';
    case DependentLocality = 'dependent_locality';
    case AdministrativeArea = 'administrative_area';
    case PostalCode = 'postal_code';
    case CountryCode = 'country_code';
    case Organization = 'organization';
    case Formatted = 'formatted';
    case Latitude = 'latitude';
    case Longitude = 'longitude';
    case ProviderRef = 'provider_ref';
}
