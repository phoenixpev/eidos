<?php

declare(strict_types=1);

namespace Eidos\Forms\Geocode;

use Eidos\Forms\Contracts\GeocoderContract;

final class NullGeocoder implements GeocoderContract
{
    /**
     * @return list<GeocodeResult>
     */
    public function forward(string $query, GeocodeContext $context): array
    {
        return [];
    }

    public function reverse(float $lat, float $lng, GeocodeContext $context): ?GeocodeResult
    {
        return null;
    }
}
