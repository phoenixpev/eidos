<?php

declare(strict_types=1);

namespace Eidos\Forms\Address;

use Eidos\Forms\Contracts\AddressProviderContract;
use Illuminate\Support\Manager;

final class AddressProviderManager extends Manager
{
    private ?FakeAddressProvider $fakeInstance = null;

    private bool $faking = false;

    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.address_lookup.default', 'null');

        return is_string($driver) && trim($driver) !== '' ? trim($driver) : 'null';
    }

    /**
     * @param  string|null  $driver
     */
    public function driver($driver = null): AddressProviderContract
    {
        if ($this->faking && $this->fakeInstance !== null) {
            return $this->fakeInstance;
        }

        /** @var AddressProviderContract $resolved */
        $resolved = parent::driver($driver);

        return $resolved;
    }

    /**
     * @param  array<string, Address|AddressSuggestion|array<string, mixed>>  $addresses
     */
    public function fake(array $addresses = []): FakeAddressProvider
    {
        $fake = new FakeAddressProvider($addresses);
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

    public function createGooglePlacesDriver(): AddressProviderContract
    {
        $raw = $this->config->get('form-builder.address_lookup.drivers.google_places', []);
        /** @var array<string, mixed> $cfg */
        $cfg = is_array($raw) ? $raw : [];

        $timeout = $this->positiveInt($this->config->get('form-builder.address_lookup.timeout_seconds'), 4);
        $maxSuggestions = $this->positiveInt($this->config->get('form-builder.address_lookup.max_suggestions'), 8);
        $key = isset($cfg['key']) && is_string($cfg['key']) ? trim($cfg['key']) : '';
        $language = isset($cfg['language']) && is_string($cfg['language']) && trim($cfg['language']) !== ''
            ? trim($cfg['language'])
            : null;

        return new GooglePlacesAddressProvider(
            apiKey: $key,
            language: $language,
            timeoutSeconds: $timeout,
            maxSuggestions: $maxSuggestions,
        );
    }

    public function createLoqateDriver(): AddressProviderContract
    {
        $raw = $this->config->get('form-builder.address_lookup.drivers.loqate', []);
        /** @var array<string, mixed> $cfg */
        $cfg = is_array($raw) ? $raw : [];

        $timeout = $this->positiveInt($this->config->get('form-builder.address_lookup.timeout_seconds'), 4);
        $maxSuggestions = $this->positiveInt($this->config->get('form-builder.address_lookup.max_suggestions'), 8);

        return new LoqateAddressProvider(
            apiKey: isset($cfg['key']) && is_string($cfg['key']) ? trim($cfg['key']) : '',
            baseUrl: isset($cfg['base_url']) && is_string($cfg['base_url']) && trim($cfg['base_url']) !== ''
                ? rtrim(trim($cfg['base_url']), '/')
                : 'https://api.addressy.com',
            findPath: isset($cfg['find_path']) && is_string($cfg['find_path']) && trim($cfg['find_path']) !== ''
                ? trim($cfg['find_path'])
                : '/Capture/Interactive/Find/v1.10/json3.ws',
            retrievePath: isset($cfg['retrieve_path']) && is_string($cfg['retrieve_path']) && trim($cfg['retrieve_path']) !== ''
                ? trim($cfg['retrieve_path'])
                : '/Capture/Interactive/Retrieve/v1.2/json3.ws',
            timeoutSeconds: $timeout,
            maxSuggestions: $maxSuggestions,
        );
    }

    public function createNullDriver(): AddressProviderContract
    {
        return new NullAddressProvider;
    }

    public function createFakeDriver(): AddressProviderContract
    {
        return $this->fakeInstance ?? new FakeAddressProvider;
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
