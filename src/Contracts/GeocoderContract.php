<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Geocode\GeocodeContext;
use Eidos\Forms\Geocode\GeocodeResult;

interface GeocoderContract
{
    /**
     * @return list<GeocodeResult>
     */
    public function forward(string $query, GeocodeContext $context): array;

    public function reverse(float $lat, float $lng, GeocodeContext $context): ?GeocodeResult;
}
