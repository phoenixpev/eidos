<?php

declare(strict_types=1);

namespace Eidos\Forms\Geocode;

use Eidos\Forms\Contracts\GeocoderContract;

final class FakeGeocoder implements GeocoderContract
{
    /** @var list<GeocodeResult> */
    private array $defaultResults = [];

    /** @var array<string, list<GeocodeResult>> */
    private array $byQuery = [];

    /** @var list<array{method: string, query?: string, lat?: float, lng?: float}> */
    public array $recorded = [];

    /**
     * @param  list<GeocodeResult>|array<string, list<GeocodeResult>>  $forwardFixtures
     */
    public function __construct(
        array $forwardFixtures = [],
        private ?GeocodeResult $reverseFixture = null,
    ) {
        if (array_is_list($forwardFixtures)) {
            foreach ($forwardFixtures as $item) {
                if ($item instanceof GeocodeResult) {
                    $this->defaultResults[] = $item;
                }
            }
        } else {
            foreach ($forwardFixtures as $query => $results) {
                if (is_string($query) && is_array($results)) {
                    $this->byQuery[mb_strtolower($query, 'UTF-8')] = $results;
                }
            }
        }
    }

    public function reverseReturns(?GeocodeResult $result): self
    {
        $this->reverseFixture = $result;

        return $this;
    }

    /**
     * @return list<GeocodeResult>
     */
    public function forward(string $query, GeocodeContext $context): array
    {
        $this->recorded[] = ['method' => 'forward', 'query' => $query];

        $key = mb_strtolower(trim($query), 'UTF-8');
        $candidates = $this->byQuery[$key] ?? $this->defaultResults;

        $filtered = [];
        foreach ($candidates as $result) {
            if ($context->withinBounds($result->lat, $result->lng)) {
                $filtered[] = $result;
            }
            if (count($filtered) >= max(1, $context->limit)) {
                break;
            }
        }

        return $filtered;
    }

    public function reverse(float $lat, float $lng, GeocodeContext $context): ?GeocodeResult
    {
        $this->recorded[] = ['method' => 'reverse', 'lat' => $lat, 'lng' => $lng];

        return $this->reverseFixture;
    }
}
