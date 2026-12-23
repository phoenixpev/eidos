<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Contracts\ContextualNormalizesWireValue;
use Eidos\Forms\Contracts\ProvidesLintChecks;
use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Support\NormalizationContext;
use Eidos\Forms\Support\WireNormalizationFailure;
use Eidos\Forms\Validation\Rules\Coordinates;
use stdClass;

class LocationPicker extends AbstractField implements ContextualNormalizesWireValue, ProvidesLintChecks
{
    /** @var array{0: float, 1: float} */
    protected array $center = [51.5074, -0.1278];

    protected int $zoom = 13;

    protected int $minZoom = 2;

    protected int $maxZoom = 19;

    /** @var array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}}|null */
    protected ?array $bounds = null;

    protected int $precision = 6;

    protected bool $allowGeolocation = true;

    protected bool $searchable = false;

    protected bool $reverseGeocode = false;

    protected string $tilesKey = 'default';

    protected ?string $geocoderDriver = null;

    protected string $height = '20rem';

    public function __construct(string $name)
    {
        parent::__construct($name);
        $this->pii(PiiCategory::PreciseLocation);
    }

    public function getComponent(): string
    {
        return 'location';
    }

    /**
     * @param  array{0: int|float, 1: int|float}  $center
     */
    public function center(array $center): static
    {
        $this->center = [(float) $center[0], (float) $center[1]];

        return $this;
    }

    public function zoom(int $zoom): static
    {
        $this->zoom = max(0, min(24, $zoom));

        return $this;
    }

    public function minZoom(int $minZoom): static
    {
        $this->minZoom = max(0, min(24, $minZoom));

        return $this;
    }

    public function maxZoom(int $maxZoom): static
    {
        $this->maxZoom = max(0, min(24, $maxZoom));

        return $this;
    }

    /**
     * @param  array{0: array{0: int|float, 1: int|float}, 1: array{0: int|float, 1: int|float}}  $bounds
     */
    public function bounds(array $bounds): static
    {
        $this->bounds = [
            [(float) $bounds[0][0], (float) $bounds[0][1]],
            [(float) $bounds[1][0], (float) $bounds[1][1]],
        ];

        return $this;
    }

    /**
     * @return array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}}|null
     */
    public function getBounds(): ?array
    {
        return $this->bounds;
    }

    public function precision(int $precision): static
    {
        $this->precision = max(0, min(10, $precision));

        return $this;
    }

    public function allowGeolocation(bool $allow = true): static
    {
        $this->allowGeolocation = $allow;

        return $this;
    }

    public function searchable(bool $searchable = true): static
    {
        $this->searchable = $searchable;

        return $this;
    }

    public function isSearchable(): bool
    {
        return $this->searchable;
    }

    public function reverseGeocode(bool $enable = true): static
    {
        $this->reverseGeocode = $enable;

        return $this;
    }

    public function shouldReverseGeocode(): bool
    {
        return $this->reverseGeocode;
    }

    public function tiles(string $key): static
    {
        $this->tilesKey = trim($key) !== '' ? trim($key) : 'default';

        return $this;
    }

    public function geocoder(string $driver): static
    {
        $this->geocoderDriver = trim($driver) !== '' ? trim($driver) : null;

        return $this;
    }

    public function getGeocoderDriver(): ?string
    {
        return $this->geocoderDriver;
    }

    public function height(string $height): static
    {
        $this->height = $height;

        return $this;
    }

    public function normalizeWireValueWithContext(mixed $wire, NormalizationContext $context): mixed
    {
        if ($wire === null || $wire === '') {
            return null;
        }

        if (! is_array($wire) || ! array_key_exists('lat', $wire) || ! array_key_exists('lng', $wire)) {
            return new WireNormalizationFailure('form-builder::validation.location.invalid', original: $wire);
        }

        $rawLat = $wire['lat'];
        $rawLng = $wire['lng'];
        if ($rawLat === null && $rawLng === null) {
            return null;
        }

        if (! is_numeric($rawLat) || ! is_numeric($rawLng)) {
            return new WireNormalizationFailure('form-builder::validation.location.invalid', original: $wire);
        }

        $lat = round((float) $rawLat, $this->precision);
        $lng = round((float) $rawLng, $this->precision);

        $normalized = [
            'lat' => $lat,
            'lng' => $lng,
        ];

        if (isset($wire['accuracy']) && is_numeric($wire['accuracy']) && is_finite((float) $wire['accuracy'])) {
            $normalized['accuracy'] = round(max(0.0, (float) $wire['accuracy']), 2);
        }

        if (isset($wire['label']) && is_string($wire['label'])) {
            $label = mb_substr(trim($wire['label']), 0, 300, 'UTF-8');
            if ($label !== '') {
                $normalized['label'] = $label;
            }
        }

        return $normalized;
    }

    public function toWireValue(mixed $canonical, NormalizationContext $context): mixed
    {
        return is_array($canonical) ? $canonical : null;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $rules = parent::getRules($state);
        if ($this->shouldPrependNullable($rules, $state)) {
            array_unshift($rules, 'nullable');
        }

        $rules[] = new Coordinates($this->bounds);

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>
     */
    public function lintIssues(string $path, array $context = []): array
    {
        $issues = [];
        try {
            if (function_exists('app') && function_exists('config') && app()->environment('production')) {
                $tiles = config("form-builder.location.tiles.{$this->tilesKey}", []);
                $url = is_array($tiles) && isset($tiles['url']) && is_string($tiles['url']) ? $tiles['url'] : '';
                if (str_contains($url, 'tile.openstreetmap.org')) {
                    $issues[] = [
                        'rule' => 'location_osm_tiles_in_production',
                        'severity' => 'warning',
                        'path' => $path,
                        'message' => "LocationPicker [{$path}] uses tile.openstreetmap.org in production; configure a production tile provider.",
                        'meta' => new stdClass,
                    ];
                }
            }
        } catch (\Throwable) {
            // Skip environment lookup outside Laravel container.
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        $formKey = isset($context['formId']) && is_string($context['formId']) ? $context['formId'] : '';
        $fieldPath = isset($context['path']) && is_string($context['path']) ? $context['path'] : $this->getPath();
        $prefix = '_form-builder';
        $hasContextPrefix = isset($context['routePrefix']) && is_string($context['routePrefix']) && trim($context['routePrefix'], '/') !== '';
        if ($hasContextPrefix) {
            $prefix = trim($context['routePrefix'], '/');
        }
        $tileConfig = [
            'type' => 'raster',
            'url' => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
            'attribution' => '&copy; OpenStreetMap contributors',
            'maxZoom' => $this->maxZoom,
        ];

        try {
            if (function_exists('config')) {
                if (! $hasContextPrefix) {
                    $configuredPrefix = config('form-builder.route_prefix', '_form-builder');
                    if (is_string($configuredPrefix) && trim($configuredPrefix, '/') !== '') {
                        $prefix = trim($configuredPrefix, '/');
                    }
                }
                $configuredTiles = config("form-builder.location.tiles.{$this->tilesKey}");
                if (is_array($configuredTiles)) {
                    $tileConfig = [
                        'type' => isset($configuredTiles['type']) && $configuredTiles['type'] === 'vector' ? 'vector' : 'raster',
                        'url' => isset($configuredTiles['url']) && is_string($configuredTiles['url']) ? $configuredTiles['url'] : null,
                        'styleUrl' => isset($configuredTiles['style_url']) && is_string($configuredTiles['style_url']) ? $configuredTiles['style_url'] : null,
                        'attribution' => isset($configuredTiles['attribution']) && is_string($configuredTiles['attribution']) ? $configuredTiles['attribution'] : '&copy; OpenStreetMap contributors',
                        'maxZoom' => isset($configuredTiles['max_zoom']) && is_numeric($configuredTiles['max_zoom']) ? (int) $configuredTiles['max_zoom'] : $this->maxZoom,
                    ];
                }
            }
        } catch (\Throwable) {
            // Fall back cleanly outside Laravel container.
        }

        $baseUrl = $formKey !== '' && $fieldPath !== ''
            ? "/{$prefix}/".rawurlencode($formKey).'/fields/'.rawurlencode($fieldPath)
            : '';

        return [
            'location' => [
                'center' => $this->center,
                'zoom' => $this->zoom,
                'minZoom' => $this->minZoom,
                'maxZoom' => $this->maxZoom,
                'bounds' => $this->bounds,
                'precision' => $this->precision,
                'allowGeolocation' => $this->allowGeolocation,
                'searchable' => $this->searchable,
                'reverseGeocode' => $this->reverseGeocode,
                'tiles' => $tileConfig,
                'geocodeEndpoint' => $this->searchable && $baseUrl !== '' ? "{$baseUrl}/geocode" : null,
                'reverseEndpoint' => $this->reverseGeocode && $baseUrl !== '' ? "{$baseUrl}/reverse-geocode" : null,
                'height' => $this->height,
            ],
        ];
    }
}
