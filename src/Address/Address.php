<?php

declare(strict_types=1);

namespace Eidos\Forms\Address;

use Eidos\Forms\Enums\AddressPart;

final class Address
{
    public function __construct(
        public ?string $line1 = null,
        public ?string $line2 = null,
        public ?string $line3 = null,
        public ?string $locality = null,
        public ?string $dependentLocality = null,
        public ?string $administrativeArea = null,
        public ?string $postalCode = null,
        public ?string $countryCode = null,
        public ?string $organization = null,
        public ?string $formatted = null,
        public ?float $latitude = null,
        public ?float $longitude = null,
        public string $provider = '',
        public ?string $providerRef = null,
    ) {}

    public static function make(
        ?string $line1 = null,
        ?string $line2 = null,
        ?string $line3 = null,
        ?string $locality = null,
        ?string $dependentLocality = null,
        ?string $administrativeArea = null,
        ?string $postalCode = null,
        ?string $countryCode = null,
        ?string $organization = null,
        ?string $formatted = null,
        ?float $latitude = null,
        ?float $longitude = null,
        string $provider = '',
        ?string $providerRef = null,
    ): self {
        return new self(
            line1: $line1,
            line2: $line2,
            line3: $line3,
            locality: $locality,
            dependentLocality: $dependentLocality,
            administrativeArea: $administrativeArea,
            postalCode: $postalCode,
            countryCode: $countryCode !== null ? strtoupper($countryCode) : null,
            organization: $organization,
            formatted: $formatted,
            latitude: $latitude,
            longitude: $longitude,
            provider: $provider,
            providerRef: $providerRef,
        );
    }

    public function part(AddressPart $part): string|float|null
    {
        return match ($part) {
            AddressPart::Line1 => $this->line1,
            AddressPart::Line2 => $this->line2,
            AddressPart::Line3 => $this->line3,
            AddressPart::Locality => $this->locality,
            AddressPart::DependentLocality => $this->dependentLocality,
            AddressPart::AdministrativeArea => $this->administrativeArea,
            AddressPart::PostalCode => $this->postalCode,
            AddressPart::CountryCode => $this->countryCode,
            AddressPart::Organization => $this->organization,
            AddressPart::Formatted => $this->formatted,
            AddressPart::Latitude => $this->latitude,
            AddressPart::Longitude => $this->longitude,
            AddressPart::ProviderRef => $this->providerRef,
        };
    }

    /**
     * @return array{
     *     line1: string|null,
     *     line2: string|null,
     *     line3: string|null,
     *     locality: string|null,
     *     dependentLocality: string|null,
     *     administrativeArea: string|null,
     *     postalCode: string|null,
     *     countryCode: string|null,
     *     organization: string|null,
     *     formatted: string|null,
     *     latitude: float|null,
     *     longitude: float|null,
     *     provider: string,
     *     providerRef: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'line1' => $this->line1,
            'line2' => $this->line2,
            'line3' => $this->line3,
            'locality' => $this->locality,
            'dependentLocality' => $this->dependentLocality,
            'administrativeArea' => $this->administrativeArea,
            'postalCode' => $this->postalCode,
            'countryCode' => $this->countryCode,
            'organization' => $this->organization,
            'formatted' => $this->formatted,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'provider' => $this->provider,
            'providerRef' => $this->providerRef,
        ];
    }
}
