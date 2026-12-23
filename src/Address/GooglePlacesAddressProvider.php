<?php

declare(strict_types=1);

namespace Eidos\Forms\Address;

use Eidos\Forms\Contracts\AddressProviderContract;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;

final class GooglePlacesAddressProvider implements AddressProviderContract
{
    public const string PLACE_ID_PATTERN = '/\A[A-Za-z0-9_-]+\z/';

    private const string AUTOCOMPLETE_URL = 'https://places.googleapis.com/v1/places:autocomplete';

    private const string PLACE_DETAILS_BASE_URL = 'https://places.googleapis.com/v1/places/';

    private const string DETAILS_FIELD_MASK = 'addressComponents,formattedAddress,location,id';

    /** @var list<string> */
    private const array ROUTE_FIRST_COUNTRIES = ['DE', 'AT', 'CH', 'NL', 'BE', 'ES', 'IT', 'PT', 'PL', 'SE', 'NO', 'DK', 'FI', 'CZ', 'BR', 'AR', 'MX'];

    /** @var list<string> */
    private const array SHORT_REGION_COUNTRIES = ['US', 'CA', 'AU'];

    public function __construct(
        #[SensitiveParameter]
        private readonly string $apiKey,
        private readonly ?string $language = null,
        private readonly int $timeoutSeconds = 4,
        private readonly int $maxSuggestions = 8,
    ) {}

    public function suggest(AddressQuery $query): AddressSuggestionCollection
    {
        if ($this->apiKey === '') {
            throw new FormBuilderException(
                'Address lookup provider is unavailable.',
                FormErrorCode::AddressProviderUnavailable->value,
                503,
            );
        }

        if ($query->text === '') {
            return AddressSuggestionCollection::empty();
        }

        $body = [
            'input' => $query->text,
            'languageCode' => $this->language ?? $query->locale,
        ];

        $regionCodes = $query->countries;
        if ($regionCodes === [] && $query->biasCountry !== null && preg_match('/\A[A-Za-z]{2}\z/', $query->biasCountry) === 1) {
            $body['regionCode'] = strtoupper($query->biasCountry);
        } elseif ($regionCodes !== []) {
            $body['includedRegionCodes'] = array_slice($regionCodes, 0, 15);
        }

        if ($query->sessionToken !== null && $query->sessionToken !== '') {
            $body['sessionToken'] = $query->sessionToken;
        }

        if (in_array('address', $query->types, true) && ! in_array('establishment', $query->types, true)) {
            $body['includedPrimaryTypes'] = ['street_address', 'subpremise', 'premise', 'route'];
        }

        try {
            $response = Http::withHeaders([
                'X-Goog-Api-Key' => $this->apiKey,
                'Content-Type' => 'application/json',
            ])
                ->timeout($this->timeoutSeconds)
                ->post(self::AUTOCOMPLETE_URL, $body);
        } catch (ConnectionException $exception) {
            Log::warning('Address lookup provider request failed.', [
                'provider' => 'google_places',
                'operation' => 'suggest',
                'http_status' => null,
                'error_class' => $exception::class,
            ]);

            throw new FormBuilderException(
                'Address search is unavailable.',
                FormErrorCode::AddressProviderUnavailable->value,
                503,
            );
        }

        if (! $response->successful()) {
            Log::warning('Address lookup provider returned error.', [
                'provider' => 'google_places',
                'operation' => 'suggest',
                'http_status' => $response->status(),
                'error_class' => null,
            ]);

            throw new FormBuilderException(
                'Address search is unavailable.',
                FormErrorCode::AddressProviderUnavailable->value,
                503,
            );
        }

        $json = $response->json();
        $rawSuggestions = is_array($json) && isset($json['suggestions']) && is_array($json['suggestions'])
            ? $json['suggestions']
            : [];

        $items = [];
        foreach ($rawSuggestions as $entry) {
            if (! is_array($entry) || ! isset($entry['placePrediction']) || ! is_array($entry['placePrediction'])) {
                continue;
            }

            $prediction = $entry['placePrediction'];
            $placeId = isset($prediction['placeId']) && is_string($prediction['placeId'])
                ? $prediction['placeId']
                : '';

            if ($placeId === '' || preg_match(self::PLACE_ID_PATTERN, $placeId) !== 1) {
                continue;
            }

            $label = $this->extractPredictionText($prediction, 'mainText')
                ?? $this->extractPredictionText($prediction, 'text')
                ?? $placeId;
            $description = $this->extractPredictionText($prediction, 'secondaryText');

            $items[] = AddressSuggestion::make(
                id: $placeId,
                label: $label,
                description: $description,
                type: 'address',
            );

            if (count($items) >= $this->maxSuggestions) {
                break;
            }
        }

        return AddressSuggestionCollection::make($items);
    }

    public function expand(string $containerId, AddressQuery $query): AddressSuggestionCollection
    {
        return AddressSuggestionCollection::empty();
    }

    public function retrieve(string $suggestionId, AddressQuery $query): Address
    {
        if (preg_match(self::PLACE_ID_PATTERN, $suggestionId) !== 1) {
            throw new FormBuilderException(
                'Address not found.',
                FormErrorCode::AddressNotFound->value,
                404,
            );
        }

        if ($this->apiKey === '') {
            throw new FormBuilderException(
                'Address lookup provider is unavailable.',
                FormErrorCode::AddressProviderUnavailable->value,
                503,
            );
        }

        $url = self::PLACE_DETAILS_BASE_URL.rawurlencode($suggestionId);
        $params = [];
        if ($query->sessionToken !== null && $query->sessionToken !== '') {
            $params['sessionToken'] = $query->sessionToken;
        }
        $language = $this->language ?? $query->locale;
        if ($language !== '') {
            $params['languageCode'] = $language;
        }

        try {
            $response = Http::withHeaders([
                'X-Goog-Api-Key' => $this->apiKey,
                'X-Goog-FieldMask' => self::DETAILS_FIELD_MASK,
            ])
                ->timeout($this->timeoutSeconds)
                ->get($url, $params);
        } catch (ConnectionException $exception) {
            Log::warning('Address lookup provider request failed.', [
                'provider' => 'google_places',
                'operation' => 'retrieve',
                'http_status' => null,
                'error_class' => $exception::class,
            ]);

            throw new FormBuilderException(
                'Address search is unavailable.',
                FormErrorCode::AddressProviderUnavailable->value,
                503,
            );
        }

        if ($response->status() === 404) {
            throw new FormBuilderException(
                'Address not found.',
                FormErrorCode::AddressNotFound->value,
                404,
            );
        }

        if (! $response->successful()) {
            Log::warning('Address lookup provider returned error.', [
                'provider' => 'google_places',
                'operation' => 'retrieve',
                'http_status' => $response->status(),
                'error_class' => null,
            ]);

            throw new FormBuilderException(
                'Address search is unavailable.',
                FormErrorCode::AddressProviderUnavailable->value,
                503,
            );
        }

        $data = $response->json();
        if (! is_array($data)) {
            throw new FormBuilderException(
                'Address not found.',
                FormErrorCode::AddressNotFound->value,
                404,
            );
        }

        $address = $this->mapPlaceDetails($data, $suggestionId);

        if (! $query->allowsCountry($address->countryCode)) {
            throw new FormBuilderException(
                'Address not found.',
                FormErrorCode::AddressNotFound->value,
                404,
            );
        }

        return $address;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function mapPlaceDetails(array $data, string $fallbackId): Address
    {
        $components = isset($data['addressComponents']) && is_array($data['addressComponents'])
            ? $data['addressComponents']
            : [];

        $byType = [];
        foreach ($components as $component) {
            if (! is_array($component) || ! isset($component['types']) || ! is_array($component['types'])) {
                continue;
            }

            $long = isset($component['longText']) && is_string($component['longText']) ? $component['longText'] : null;
            $short = isset($component['shortText']) && is_string($component['shortText']) ? $component['shortText'] : null;

            foreach ($component['types'] as $type) {
                if (is_string($type) && ! isset($byType[$type])) {
                    $byType[$type] = ['long' => $long, 'short' => $short];
                }
            }
        }

        $countryCode = isset($byType['country']['short']) && $byType['country']['short'] !== ''
            ? strtoupper($byType['country']['short'])
            : null;

        $streetNumber = $byType['street_number']['long'] ?? null;
        $route = $byType['route']['long'] ?? null;
        $line1 = $this->joinStreet($streetNumber, $route, $countryCode);

        $line2Parts = array_values(array_filter([
            $byType['subpremise']['long'] ?? null,
            $byType['premise']['long'] ?? null,
        ], static fn (?string $part): bool => $part !== null && $part !== ''));
        $line2 = $line2Parts !== [] ? implode(', ', $line2Parts) : null;

        $locality = $countryCode === 'GB'
            ? ($byType['postal_town']['long'] ?? $byType['locality']['long'] ?? $byType['sublocality_level_1']['long'] ?? null)
            : ($byType['locality']['long'] ?? $byType['postal_town']['long'] ?? $byType['sublocality_level_1']['long'] ?? null);

        $dependentLocality = $byType['sublocality']['long'] ?? $byType['neighborhood']['long'] ?? null;

        $administrativeArea = $countryCode !== null && in_array($countryCode, self::SHORT_REGION_COUNTRIES, true)
            ? ($byType['administrative_area_level_1']['short'] ?? $byType['administrative_area_level_1']['long'] ?? null)
            : ($byType['administrative_area_level_1']['long'] ?? $byType['administrative_area_level_1']['short'] ?? null);

        $postalCode = $byType['postal_code']['long'] ?? null;
        $postalSuffix = $byType['postal_code_suffix']['long'] ?? null;
        if ($countryCode === 'US' && $postalCode !== null && $postalSuffix !== null && $postalSuffix !== '') {
            $postalCode = "{$postalCode}-{$postalSuffix}";
        }

        $location = isset($data['location']) && is_array($data['location']) ? $data['location'] : [];
        $lat = isset($location['latitude']) && is_numeric($location['latitude']) ? (float) $location['latitude'] : null;
        $lng = isset($location['longitude']) && is_numeric($location['longitude']) ? (float) $location['longitude'] : null;

        $formatted = isset($data['formattedAddress']) && is_string($data['formattedAddress']) ? $data['formattedAddress'] : null;
        $providerRef = isset($data['id']) && is_string($data['id']) && $data['id'] !== '' ? $data['id'] : $fallbackId;

        return Address::make(
            line1: $line1,
            line2: $line2,
            locality: $locality,
            dependentLocality: $dependentLocality,
            administrativeArea: $administrativeArea,
            postalCode: $postalCode,
            countryCode: $countryCode,
            formatted: $formatted,
            latitude: $lat,
            longitude: $lng,
            provider: 'google_places',
            providerRef: $providerRef,
        );
    }

    private function joinStreet(?string $streetNumber, ?string $route, ?string $countryCode): ?string
    {
        if ($streetNumber === null && $route === null) {
            return null;
        }

        if ($streetNumber === null) {
            return $route;
        }

        if ($route === null) {
            return $streetNumber;
        }

        if ($countryCode !== null && in_array($countryCode, self::ROUTE_FIRST_COUNTRIES, true)) {
            return trim("{$route} {$streetNumber}");
        }

        return trim("{$streetNumber} {$route}");
    }

    /**
     * @param  array<string, mixed>  $prediction
     */
    private function extractPredictionText(array $prediction, string $key): ?string
    {
        $structured = isset($prediction['structuredFormat']) && is_array($prediction['structuredFormat'])
            ? $prediction['structuredFormat']
            : [];

        $source = match ($key) {
            'mainText', 'secondaryText' => $structured[$key] ?? null,
            default => $prediction[$key] ?? null,
        };

        if (is_array($source) && isset($source['text']) && is_string($source['text'])) {
            $trimmed = trim($source['text']);

            return $trimmed !== '' ? $trimmed : null;
        }

        return null;
    }
}
