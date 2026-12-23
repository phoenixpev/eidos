<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Privacy\Sensitivity;
use Illuminate\Container\Container as IlluminateContainer;

enum PiiCategory: string implements PiiCategoryContract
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
    case OnlineIdentifier = 'online_identifier';
    case Demographic = 'demographic';
    case DateOfBirth = 'date_of_birth';
    case CriminalRecord = 'criminal_record';
    case Genetic = 'genetic';
    case RacialEthnicOrigin = 'racial_ethnic_origin';
    case PoliticalOpinion = 'political_opinion';
    case ReligiousBelief = 'religious_belief';
    case TradeUnion = 'trade_union';
    case SexLifeOrientation = 'sex_life_orientation';

    public function key(): string
    {
        return $this->value;
    }

    public function sensitivity(): Sensitivity
    {
        return match ($this) {
            self::Name,
            self::Email,
            self::Phone,
            self::PostalAddress,
            self::OnlineIdentifier,
            self::Demographic,
            self::FreeText,
            self::Other => Sensitivity::Standard,
            self::DateOfBirth,
            self::PreciseLocation,
            self::GovernmentId,
            self::Financial,
            self::Credential => Sensitivity::Sensitive,
            self::CriminalRecord,
            self::Health,
            self::Biometric,
            self::Genetic,
            self::RacialEthnicOrigin,
            self::PoliticalOpinion,
            self::ReligiousBelief,
            self::TradeUnion,
            self::SexLifeOrientation => Sensitivity::Special,
        };
    }

    public function label(): string
    {
        $translationKey = "form-builder::privacy.categories.{$this->value}";
        $container = IlluminateContainer::getInstance();

        if ($container->bound('translator')) {
            $translated = $container->make('translator')->get($translationKey);
            if (is_string($translated) && $translated !== '' && $translated !== $translationKey) {
                return $translated;
            }
        }

        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
