<?php

declare(strict_types=1);

namespace Eidos\Forms\Geocode;

use Eidos\Forms\Address\Address;

final class GeocodeResult
{
    public function __construct(
        public float $lat,
        public float $lng,
        public string $label,
        public ?Address $address = null,
    ) {}

    public static function make(float $lat, float $lng, string $label, ?Address $address = null): self
    {
        return new self(lat: $lat, lng: $lng, label: $label, address: $address);
    }

    /**
     * @return array{lat: float, lng: float, label: string, address?: array<string, mixed>}
     */
    public function toArray(): array
    {
        $payload = [
            'lat' => $this->lat,
            'lng' => $this->lng,
            'label' => $this->label,
        ];

        if ($this->address !== null) {
            $payload['address'] = $this->address->toArray();
        }

        return $payload;
    }
}
