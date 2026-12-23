<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy;

enum SpecialCategoryCondition: string
{
    case ExplicitConsent = 'explicit_consent';
    case Employment = 'employment';
    case VitalInterests = 'vital_interests';
    case NotForProfit = 'not_for_profit';
    case MadePublic = 'made_public';
    case LegalClaims = 'legal_claims';
    case SubstantialPublicInterest = 'substantial_public_interest';
    case HealthCare = 'health_care';
    case PublicHealth = 'public_health';
    case Archiving = 'archiving';
}
