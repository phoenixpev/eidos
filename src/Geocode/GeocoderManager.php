<?php

declare(strict_types=1);

namespace Eidos\Forms\Geocode;

use Eidos\Forms\Contracts\GeocoderContract;
use Illuminate\Support\Manager;

final class GeocoderManager extends Manager
{
    private ?FakeGeocoder $fakeInstance = null;

    private bool $faking = false;

    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.location.geocoder.default', 'null');

        return is_string($driver) && trim($driver) !== '' ? trim($driver) : 'null';
    }

    /**
     * @param  string|null  $driver
     */
    public function driver($driver = null): GeocoderContract
    {
        if ($this->faking && $this->fakeInstance !== null) {
            return $this->fakeInstance;
        }

        /** @var GeocoderContract $resolved */
        $resolved = parent::driver($driver);

        return $resolved;
    }

    /**
     * @param  list<GeocodeResult>|array<string, list<GeocodeResult>>  $forwardFixtures
     */
    public function fake(array $forwardFixtures = [], ?GeocodeResult $reverseFixture = null): FakeGeocoder
    {
        $fake = new FakeGeocoder($forwardFixtures, $reverseFixture);
        $this->fakeInstance = $fake;
        $this->faking = true;
        $this->drivers['fake'] = $fake;

        return $fake;
    }

    public function isFaking(): bool
    {
        return $this->faking;
    }

    public function clearFake(): void
    {
        $this->faking = false;
        $this->fakeInstance = null;
        $this->forgetDrivers();
    }

    public function createGoogleDriver(): GeocoderContract
    {
        $raw = $this->config->get('form-builder.location.geocoder.drivers.google', []);
        /** @var array<string, mixed> $cfg */
        $cfg = is_array($raw) ? $raw : [];

        return new GoogleGeocoder(
            apiKey: isset($cfg['key']) && is_string($cfg['key']) ? trim($cfg['key']) : '',
            timeoutSeconds: $this->positiveInt($this->config->get('form-builder.location.geocoder.timeout_seconds'), 4),
        );
    }

    public function createNominatimDriver(): GeocoderContract
    {
        $raw = $this->config->get('form-builder.location.geocoder.drivers.nominatim', []);
        /** @var array<string, mixed> $cfg */
        $cfg = is_array($raw) ? $raw : [];

        $appName = $this->config->get('app.name', 'laravel-forms');
        $defaultAgent = (is_string($appName) && trim($appName) !== '' ? trim($appName) : 'laravel-forms').' form-builder';

        return new NominatimGeocoder(
            baseUrl: isset($cfg['base_url']) && is_string($cfg['base_url']) && trim($cfg['base_url']) !== ''
                ? rtrim(trim($cfg['base_url']), '/')
                : 'https://nominatim.openstreetmap.org',
            userAgent: isset($cfg['user_agent']) && is_string($cfg['user_agent']) && trim($cfg['user_agent']) !== ''
                ? trim($cfg['user_agent'])
                : $defaultAgent,
            email: isset($cfg['email']) && is_string($cfg['email']) && trim($cfg['email']) !== ''
                ? trim($cfg['email'])
                : null,
            timeoutSeconds: $this->positiveInt($this->config->get('form-builder.location.geocoder.timeout_seconds'), 4),
        );
    }

    public function createNullDriver(): GeocoderContract
    {
        return new NullGeocoder;
    }

    public function createFakeDriver(): GeocoderContract
    {
        return $this->fakeInstance ?? new FakeGeocoder;
    }

    private function positiveInt(mixed $value, int $default): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        return $default;
    }
}
