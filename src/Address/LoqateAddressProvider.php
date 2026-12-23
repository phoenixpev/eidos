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

final class LoqateAddressProvider implements AddressProviderContract
{
    public const string ID_PATTERN = '/\A[A-Za-z0-9._|-]+\z/';

    public function __construct(
        #[SensitiveParameter]
        private readonly string $apiKey,
        private readonly string $baseUrl = 'https://api.addressy.com',
        private readonly string $findPath = '/Capture/Interactive/Find/v1.10/json3.ws',
        private readonly string $retrievePath = '/Capture/Interactive/Retrieve/v1.2/json3.ws',
        private readonly int $timeoutSeconds = 4,
        private readonly int $maxSuggestions = 8,
    ) {}

    public function suggest(AddressQuery $query): AddressSuggestionCollection
    {
        return $this->find($query, null);
    }

    public function expand(string $containerId, AddressQuery $query): AddressSuggestionCollection
    {
        if (! $this->isValidLoqateId($containerId)) {
            throw new FormBuilderException(
                'Address not found.',
                FormErrorCode::AddressNotFound->value,
                404,
            );
        }

        return $this->find($query, $containerId);
    }

    public function retrieve(string $suggestionId, AddressQuery $query): Address
    {
        if (! $this->isValidLoqateId($suggestionId)) {
            throw new FormBuilderException(
                'Address not found.',
                FormErrorCode::AddressNotFound->value,
                404,
            );
        }

        if ($this->apiKey === '') {
            throw new FormBuilderException(
                'Address search is unavailable.',
                FormErrorCode::AddressProviderUnavailable->value,
                503,
            );
        }

        $url = rtrim($this->baseUrl, '/').'/'.ltrim($this->retrievePath, '/');

        try {
            $response = Http::timeout($this->timeoutSeconds)
                ->get($url, [
                    'Key' => $this->apiKey,
                    'Id' => $suggestionId,
                ]);
        } catch (ConnectionException $exception) {
            Log::warning('Address lookup provider request failed.', [
                'provider' => 'loqate',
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

        if (! $response->successful()) {
            Log::warning('Address lookup provider returned error.', [
                'provider' => 'loqate',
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
        $items = is_array($data) && isset($data['Items']) && is_array($data['Items']) ? $data['Items'] : [];
        $first = $items[0] ?? null;

        if (! is_array($first) || isset($first['Error'])) {
            throw new FormBuilderException(
                'Address not found.',
                FormErrorCode::AddressNotFound->value,
                404,
            );
        }

        $countryCode = $this->stringOrNull($first, 'CountryIso2');
        $address = Address::make(
            line1: $this->stringOrNull($first, 'Line1'),
            line2: $this->stringOrNull($first, 'Line2'),
            line3: $this->stringOrNull($first, 'Line3'),
            locality: $this->stringOrNull($first, 'City'),
            dependentLocality: $this->stringOrNull($first, 'SubBuilding'),
            administrativeArea: $this->stringOrNull($first, 'Province') ?? $this->stringOrNull($first, 'ProvinceName'),
            postalCode: $this->stringOrNull($first, 'PostalCode'),
            countryCode: $countryCode,
            organization: $this->stringOrNull($first, 'Company'),
            formatted: $this->stringOrNull($first, 'Label'),
            provider: 'loqate',
            providerRef: $this->stringOrNull($first, 'Id') ?? $suggestionId,
        );

        if (! $query->allowsCountry($address->countryCode)) {
            throw new FormBuilderException(
                'Address not found.',
                FormErrorCode::AddressNotFound->value,
                404,
            );
        }

        return $address;
    }

    private function find(AddressQuery $query, ?string $containerId): AddressSuggestionCollection
    {
        if ($this->apiKey === '') {
            throw new FormBuilderException(
                'Address search is unavailable.',
                FormErrorCode::AddressProviderUnavailable->value,
                503,
            );
        }

        $params = [
            'Key' => $this->apiKey,
            'Text' => $query->text,
            'Language' => $query->locale,
            'Limit' => $this->maxSuggestions,
        ];

        if ($containerId !== null) {
            $params['Container'] = $containerId;
        }

        if ($query->countries !== []) {
            $params['Countries'] = implode(',', $query->countries);
        } elseif ($query->biasCountry !== null && preg_match('/\A[A-Za-z]{2}\z/', $query->biasCountry) === 1) {
            $params['Countries'] = strtoupper($query->biasCountry);
        }

        $url = rtrim($this->baseUrl, '/').'/'.ltrim($this->findPath, '/');

        $operation = $containerId !== null ? 'expand' : 'suggest';

        try {
            $response = Http::timeout($this->timeoutSeconds)->get($url, $params);
        } catch (ConnectionException $exception) {
            Log::warning('Address lookup provider request failed.', [
                'provider' => 'loqate',
                'operation' => $operation,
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
                'provider' => 'loqate',
                'operation' => $operation,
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
        $rawItems = is_array($data) && isset($data['Items']) && is_array($data['Items']) ? $data['Items'] : [];

        $suggestions = [];
        foreach ($rawItems as $item) {
            if (! is_array($item) || isset($item['Error'])) {
                continue;
            }

            $id = $this->stringOrNull($item, 'Id');
            if ($id === null || ! $this->isValidLoqateId($id)) {
                continue;
            }

            $rawType = $this->stringOrNull($item, 'Type') ?? 'Address';
            $type = strcasecmp($rawType, 'Address') === 0 ? 'address' : 'container';
            $label = $this->stringOrNull($item, 'Text') ?? $id;
            $description = $this->stringOrNull($item, 'Description');

            $suggestions[] = AddressSuggestion::make(
                id: $id,
                label: $label,
                description: $description,
                type: $type,
            );

            if (count($suggestions) >= $this->maxSuggestions) {
                break;
            }
        }

        return AddressSuggestionCollection::make($suggestions);
    }

    private function isValidLoqateId(string $value): bool
    {
        if ($value === '' || str_contains($value, '..')) {
            return false;
        }

        return preg_match(self::ID_PATTERN, $value) === 1;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function stringOrNull(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
