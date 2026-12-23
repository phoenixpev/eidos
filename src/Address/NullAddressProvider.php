<?php

declare(strict_types=1);

namespace Eidos\Forms\Address;

use Eidos\Forms\Contracts\AddressProviderContract;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Support\FormErrorCode;

final class NullAddressProvider implements AddressProviderContract
{
    public function suggest(AddressQuery $query): AddressSuggestionCollection
    {
        return AddressSuggestionCollection::empty();
    }

    public function expand(string $containerId, AddressQuery $query): AddressSuggestionCollection
    {
        return AddressSuggestionCollection::empty();
    }

    public function retrieve(string $suggestionId, AddressQuery $query): Address
    {
        throw new FormBuilderException(
            'Address not found.',
            FormErrorCode::AddressNotFound->value,
            404,
        );
    }
}
