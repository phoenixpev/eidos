<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Address\Address;
use Eidos\Forms\Address\AddressQuery;
use Eidos\Forms\Address\AddressSuggestionCollection;

interface AddressProviderContract
{
    public function suggest(AddressQuery $query): AddressSuggestionCollection;

    public function expand(string $containerId, AddressQuery $query): AddressSuggestionCollection;

    public function retrieve(string $suggestionId, AddressQuery $query): Address;
}
