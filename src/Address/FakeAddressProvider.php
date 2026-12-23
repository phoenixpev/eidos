<?php

declare(strict_types=1);

namespace Eidos\Forms\Address;

use Eidos\Forms\Contracts\AddressProviderContract;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Support\FormErrorCode;

final class FakeAddressProvider implements AddressProviderContract
{
    /** @var array<string, Address> */
    private array $addresses = [];

    /** @var list<AddressSuggestion> */
    private array $suggestions = [];

    /** @var array<string, list<AddressSuggestion>> */
    private array $containers = [];

    /** @var list<array{method: string, text: string, id?: string}> */
    public array $recorded = [];

    /**
     * @param  array<string, Address|AddressSuggestion|array<string, mixed>>  $fixtures
     */
    public function __construct(array $fixtures = [])
    {
        foreach ($fixtures as $id => $fixture) {
            if ($fixture instanceof Address) {
                $this->addresses[$id] = $fixture;
                $label = $fixture->formatted ?? trim(implode(', ', array_filter([
                    $fixture->line1,
                    $fixture->locality,
                    $fixture->postalCode,
                ])));
                $this->suggestions[] = AddressSuggestion::make(
                    id: $id,
                    label: $label !== '' ? $label : $id,
                    description: $fixture->countryCode,
                    type: 'address',
                    countryCode: $fixture->countryCode,
                );
            } elseif ($fixture instanceof AddressSuggestion) {
                $this->suggestions[] = $fixture;
            } elseif (is_array($fixture)) {
                $address = Address::make(
                    line1: isset($fixture['line1']) && is_string($fixture['line1']) ? $fixture['line1'] : null,
                    line2: isset($fixture['line2']) && is_string($fixture['line2']) ? $fixture['line2'] : null,
                    line3: isset($fixture['line3']) && is_string($fixture['line3']) ? $fixture['line3'] : null,
                    locality: isset($fixture['locality']) && is_string($fixture['locality']) ? $fixture['locality'] : null,
                    dependentLocality: isset($fixture['dependentLocality']) && is_string($fixture['dependentLocality']) ? $fixture['dependentLocality'] : null,
                    administrativeArea: isset($fixture['administrativeArea']) && is_string($fixture['administrativeArea']) ? $fixture['administrativeArea'] : null,
                    postalCode: isset($fixture['postalCode']) && is_string($fixture['postalCode']) ? $fixture['postalCode'] : null,
                    countryCode: isset($fixture['countryCode']) && is_string($fixture['countryCode']) ? $fixture['countryCode'] : null,
                    organization: isset($fixture['organization']) && is_string($fixture['organization']) ? $fixture['organization'] : null,
                    formatted: isset($fixture['formatted']) && is_string($fixture['formatted']) ? $fixture['formatted'] : null,
                    latitude: isset($fixture['latitude']) && is_numeric($fixture['latitude']) ? (float) $fixture['latitude'] : null,
                    longitude: isset($fixture['longitude']) && is_numeric($fixture['longitude']) ? (float) $fixture['longitude'] : null,
                    provider: 'fake',
                    providerRef: $id,
                );
                $this->addresses[$id] = $address;
                $this->suggestions[] = AddressSuggestion::make(
                    id: $id,
                    label: $address->formatted ?? ($address->line1 ?? $id),
                    description: $address->locality,
                    type: 'address',
                    countryCode: $address->countryCode,
                );
            }
        }
    }

    /**
     * @param  list<AddressSuggestion>  $children
     */
    public function withContainer(string $containerId, string $label, array $children): self
    {
        $this->suggestions[] = AddressSuggestion::make($containerId, $label, type: 'container');
        $this->containers[$containerId] = $children;

        return $this;
    }

    public function suggest(AddressQuery $query): AddressSuggestionCollection
    {
        $this->recorded[] = ['method' => 'suggest', 'text' => $query->text];

        $needle = mb_strtolower($query->text, 'UTF-8');
        $matches = [];
        foreach ($this->suggestions as $suggestion) {
            if ($suggestion->countryCode !== null && ! $query->allowsCountry($suggestion->countryCode)) {
                continue;
            }

            if ($needle === '') {
                $matches[] = $suggestion;

                continue;
            }

            $haystack = mb_strtolower($suggestion->label.' '.($suggestion->description ?? '').' '.$suggestion->id, 'UTF-8');
            if (str_contains($haystack, $needle)) {
                $matches[] = $suggestion;
            }
        }

        return AddressSuggestionCollection::make($matches);
    }

    public function expand(string $containerId, AddressQuery $query): AddressSuggestionCollection
    {
        $this->recorded[] = ['method' => 'expand', 'text' => $query->text, 'id' => $containerId];

        $children = $this->containers[$containerId] ?? [];
        $filtered = [];
        foreach ($children as $child) {
            if ($child->countryCode === null || $query->allowsCountry($child->countryCode)) {
                $filtered[] = $child;
            }
        }

        return AddressSuggestionCollection::make($filtered);
    }

    public function retrieve(string $suggestionId, AddressQuery $query): Address
    {
        $this->recorded[] = ['method' => 'retrieve', 'text' => $query->text, 'id' => $suggestionId];

        $address = $this->addresses[$suggestionId] ?? null;
        if ($address === null || ! $query->allowsCountry($address->countryCode)) {
            throw new FormBuilderException(
                'Address not found.',
                FormErrorCode::AddressNotFound->value,
                404,
            );
        }

        return $address;
    }
}
