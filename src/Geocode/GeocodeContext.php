<?php

declare(strict_types=1);

namespace Eidos\Forms\Geocode;

final readonly class GeocodeContext
{
    public const int MAX_QUERY_LENGTH = 200;

    /**
     * @param  array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}}|null  $bounds  SW [lat, lng], NE [lat, lng]
     */
    public function __construct(
        public ?array $bounds = null,
        public string $locale = 'en',
        public int $limit = 5,
        public int|string|null $tenantId = null,
        public ?string $formKey = null,
        public ?string $fieldPath = null,
    ) {}

    public function withinBounds(float $lat, float $lng): bool
    {
        if ($this->bounds === null) {
            return true;
        }

        $sw = $this->bounds[0];
        $ne = $this->bounds[1];
        $minLat = min($sw[0], $ne[0]);
        $maxLat = max($sw[0], $ne[0]);
        $minLng = min($sw[1], $ne[1]);
        $maxLng = max($sw[1], $ne[1]);

        return $lat >= $minLat && $lat <= $maxLat && $lng >= $minLng && $lng <= $maxLng;
    }
}
