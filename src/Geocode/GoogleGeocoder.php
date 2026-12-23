<?php

declare(strict_types=1);

namespace Eidos\Forms\Geocode;

use Eidos\Forms\Contracts\GeocoderContract;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;

final class GoogleGeocoder implements GeocoderContract
{
    private const string GEOCODE_URL = 'https://maps.googleapis.com/maps/api/geocode/json';

    public function __construct(
        #[SensitiveParameter]
        private readonly string $apiKey,
        private readonly int $timeoutSeconds = 4,
    ) {}

    /**
     * @return list<GeocodeResult>
     */
    public function forward(string $query, GeocodeContext $context): array
    {
        if ($this->apiKey === '') {
            throw new FormBuilderException(
                'Geocoder is unavailable.',
                FormErrorCode::GeocoderUnavailable->value,
                503,
            );
        }

        $trimmed = mb_substr(trim($query), 0, GeocodeContext::MAX_QUERY_LENGTH, 'UTF-8');
        if ($trimmed === '') {
            return [];
        }

        $params = [
            'address' => $trimmed,
            'key' => $this->apiKey,
            'language' => $context->locale,
        ];

        if ($context->bounds !== null) {
            $sw = $context->bounds[0];
            $ne = $context->bounds[1];
            $params['bounds'] = sprintf('%F,%F|%F,%F', $sw[0], $sw[1], $ne[0], $ne[1]);
        }

        try {
            $response = Http::timeout($this->timeoutSeconds)->get(self::GEOCODE_URL, $params);
        } catch (ConnectionException $exception) {
            Log::warning('Geocoder request failed.', [
                'provider' => 'google',
                'operation' => 'forward',
                'http_status' => null,
                'error_class' => $exception::class,
            ]);

            throw new FormBuilderException(
                'Geocoder is unavailable.',
                FormErrorCode::GeocoderUnavailable->value,
                503,
            );
        }

        if (! $response->successful()) {
            Log::warning('Geocoder returned error.', [
                'provider' => 'google',
                'operation' => 'forward',
                'http_status' => $response->status(),
                'error_class' => null,
            ]);

            throw new FormBuilderException(
                'Geocoder is unavailable.',
                FormErrorCode::GeocoderUnavailable->value,
                503,
            );
        }

        $data = $response->json();
        $rawResults = is_array($data) && isset($data['results']) && is_array($data['results']) ? $data['results'] : [];

        $results = [];
        foreach ($rawResults as $item) {
            if (! is_array($item)) {
                continue;
            }

            $location = isset($item['geometry']) && is_array($item['geometry']) && isset($item['geometry']['location']) && is_array($item['geometry']['location'])
                ? $item['geometry']['location']
                : null;
            if ($location === null || ! isset($location['lat'], $location['lng']) || ! is_numeric($location['lat']) || ! is_numeric($location['lng'])) {
                continue;
            }

            $lat = (float) $location['lat'];
            $lng = (float) $location['lng'];
            if (! $context->withinBounds($lat, $lng)) {
                continue;
            }

            $label = isset($item['formatted_address']) && is_string($item['formatted_address'])
                ? mb_substr(trim($item['formatted_address']), 0, 300, 'UTF-8')
                : sprintf('%.6F, %.6F', $lat, $lng);

            $results[] = GeocodeResult::make($lat, $lng, $label);
            if (count($results) >= max(1, $context->limit)) {
                break;
            }
        }

        return $results;
    }

    public function reverse(float $lat, float $lng, GeocodeContext $context): ?GeocodeResult
    {
        if ($this->apiKey === '') {
            throw new FormBuilderException(
                'Geocoder is unavailable.',
                FormErrorCode::GeocoderUnavailable->value,
                503,
            );
        }

        try {
            $response = Http::timeout($this->timeoutSeconds)->get(self::GEOCODE_URL, [
                'latlng' => sprintf('%F,%F', $lat, $lng),
                'key' => $this->apiKey,
                'language' => $context->locale,
            ]);
        } catch (ConnectionException $exception) {
            Log::warning('Geocoder request failed.', [
                'provider' => 'google',
                'operation' => 'reverse',
                'http_status' => null,
                'error_class' => $exception::class,
            ]);

            throw new FormBuilderException(
                'Geocoder is unavailable.',
                FormErrorCode::GeocoderUnavailable->value,
                503,
            );
        }

        if (! $response->successful()) {
            Log::warning('Geocoder returned error.', [
                'provider' => 'google',
                'operation' => 'reverse',
                'http_status' => $response->status(),
                'error_class' => null,
            ]);

            throw new FormBuilderException(
                'Geocoder is unavailable.',
                FormErrorCode::GeocoderUnavailable->value,
                503,
            );
        }

        $data = $response->json();
        $first = is_array($data) && isset($data['results']) && is_array($data['results']) ? ($data['results'][0] ?? null) : null;
        if (! is_array($first)) {
            return null;
        }

        $label = isset($first['formatted_address']) && is_string($first['formatted_address'])
            ? mb_substr(trim($first['formatted_address']), 0, 300, 'UTF-8')
            : '';

        if ($label === '') {
            return null;
        }

        return GeocodeResult::make($lat, $lng, $label);
    }
}
