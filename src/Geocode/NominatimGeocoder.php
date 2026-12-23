<?php

declare(strict_types=1);

namespace Eidos\Forms\Geocode;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Contracts\GeocoderContract;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * OSMF Nominatim geocoder enforcing global <= 1 req/s throttling via Cache::lock
 * and an identifying User-Agent header.
 */
final class NominatimGeocoder implements GeocoderContract
{
    public const string THROTTLE_LOCK_KEY = 'fb:geocoder:nominatim:lock';

    public const string LAST_REQUEST_CACHE_KEY = 'fb:geocoder:nominatim:last_request_at';

    private readonly Closure $clock;

    private readonly Closure $sleeper;

    /**
     * @param  (Closure(): float)|null  $clock
     * @param  (Closure(int): void)|null  $sleeper
     */
    public function __construct(
        private readonly string $baseUrl = 'https://nominatim.openstreetmap.org',
        private readonly string $userAgent = 'laravel-forms form-builder',
        private readonly ?string $email = null,
        private readonly int $timeoutSeconds = 4,
        ?Closure $clock = null,
        ?Closure $sleeper = null,
    ) {
        $this->clock = $clock ?? static fn (): float => (float) CarbonImmutable::now('UTC')->format('U.u');
        $this->sleeper = $sleeper ?? static function (int $microseconds): void {
            if ($microseconds > 0) {
                usleep($microseconds);
            }
        };
    }

    /**
     * @return list<GeocodeResult>
     */
    public function forward(string $query, GeocodeContext $context): array
    {
        $trimmed = mb_substr(trim($query), 0, GeocodeContext::MAX_QUERY_LENGTH, 'UTF-8');
        if ($trimmed === '') {
            return [];
        }

        $params = [
            'q' => $trimmed,
            'format' => 'jsonv2',
            'limit' => max(1, min(10, $context->limit)),
            'accept-language' => $context->locale,
        ];

        if ($this->email !== null && $this->email !== '') {
            $params['email'] = $this->email;
        }

        if ($context->bounds !== null) {
            $sw = $context->bounds[0];
            $ne = $context->bounds[1];
            $params['viewbox'] = sprintf('%F,%F,%F,%F', $sw[1], $ne[0], $ne[1], $sw[0]);
            $params['bounded'] = '1';
        }

        $url = rtrim($this->baseUrl, '/').'/search';
        $response = $this->throttledGet($url, $params, 'forward');
        $data = $response->json();

        if (! is_array($data)) {
            return [];
        }

        $results = [];
        foreach ($data as $item) {
            if (! is_array($item) || ! isset($item['lat'], $item['lon']) || ! is_numeric($item['lat']) || ! is_numeric($item['lon'])) {
                continue;
            }

            $lat = (float) $item['lat'];
            $lng = (float) $item['lon'];
            if (! $context->withinBounds($lat, $lng)) {
                continue;
            }

            $label = isset($item['display_name']) && is_string($item['display_name'])
                ? mb_substr(trim($item['display_name']), 0, 300, 'UTF-8')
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
        $params = [
            'lat' => sprintf('%F', $lat),
            'lon' => sprintf('%F', $lng),
            'format' => 'jsonv2',
            'accept-language' => $context->locale,
        ];

        if ($this->email !== null && $this->email !== '') {
            $params['email'] = $this->email;
        }

        $url = rtrim($this->baseUrl, '/').'/reverse';
        $response = $this->throttledGet($url, $params, 'reverse');
        $data = $response->json();

        if (! is_array($data) || isset($data['error'])) {
            return null;
        }

        $label = isset($data['display_name']) && is_string($data['display_name'])
            ? mb_substr(trim($data['display_name']), 0, 300, 'UTF-8')
            : '';

        if ($label === '') {
            return null;
        }

        return GeocodeResult::make($lat, $lng, $label);
    }

    /**
     * @param  array<string, int|string>  $params
     */
    private function throttledGet(string $url, array $params, string $operation): Response
    {
        $agent = trim($this->userAgent);
        if ($agent === '') {
            $agent = 'laravel-forms form-builder';
        }
        if ($this->email !== null && $this->email !== '' && ! str_contains($agent, $this->email)) {
            $agent .= " ({$this->email})";
        }

        $lock = Cache::lock(self::THROTTLE_LOCK_KEY, 10);

        try {
            return $lock->block(5, function () use ($url, $params, $agent, $operation): Response {
                $now = (float) ($this->clock)();
                $lastRaw = Cache::get(self::LAST_REQUEST_CACHE_KEY);
                $lastAt = is_float($lastRaw) || is_int($lastRaw) || is_numeric($lastRaw) ? (float) $lastRaw : null;

                if ($lastAt !== null) {
                    $elapsed = $now - $lastAt;
                    if ($elapsed >= 0.0 && $elapsed < 1.0) {
                        $waitMicroseconds = (int) ceil((1.0 - $elapsed) * 1_000_000);
                        ($this->sleeper)($waitMicroseconds);
                        $now = (float) ($this->clock)();
                    }
                }

                Cache::put(self::LAST_REQUEST_CACHE_KEY, $now, 60);

                try {
                    $response = Http::withHeaders([
                        'User-Agent' => $agent,
                    ])
                        ->timeout($this->timeoutSeconds)
                        ->get($url, $params);
                } catch (ConnectionException $exception) {
                    Log::warning('Geocoder request failed.', [
                        'provider' => 'nominatim',
                        'operation' => $operation,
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
                        'provider' => 'nominatim',
                        'operation' => $operation,
                        'http_status' => $response->status(),
                        'error_class' => null,
                    ]);

                    throw new FormBuilderException(
                        'Geocoder is unavailable.',
                        FormErrorCode::GeocoderUnavailable->value,
                        503,
                    );
                }

                return $response;
            });
        } catch (LockTimeoutException $exception) {
            Log::warning('Geocoder throttle lock timed out.', [
                'provider' => 'nominatim',
                'operation' => $operation,
                'http_status' => null,
                'error_class' => $exception::class,
            ]);

            throw new FormBuilderException(
                'Geocoder is unavailable.',
                FormErrorCode::GeocoderUnavailable->value,
                503,
                previous: $exception,
            );
        }
    }
}
