<?php

declare(strict_types=1);

namespace Eidos\Forms\DataProviders;

use Eidos\Forms\Address\AddressQuery;
use Eidos\Forms\Contracts\AddressProviderContract;
use Eidos\Forms\Contracts\LookupProviderContract;
use Eidos\Forms\Enums\AddressPart;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Support\FormErrorCode;

/**
 * Adapts an AddressProviderContract to the locked LookupProviderContract.
 */
final class AddressLookupProvider implements LookupProviderContract
{
    /**
     * @param  array<string, AddressPart>  $partMap
     * @param  list<string>  $countries
     */
    public function __construct(
        private readonly AddressProviderContract $provider,
        private readonly array $partMap = [],
        private readonly array $countries = [],
        private readonly string $locale = 'en',
    ) {}

    public function lookup(mixed $value, LookupContext $context): LookupResult
    {
        if (! is_string($value) || trim($value) === '') {
            return LookupResult::notFound();
        }

        $biasCountry = $context->dependency('country');
        $sessionToken = $context->meta['sessionToken'] ?? null;

        $optionContext = new OptionContext(
            formId: $context->formId,
            fieldPath: $context->fieldPath,
            ownerKey: $context->ownerKey,
            subjectId: $context->subjectId,
            dependencies: $context->dependencies,
            tenantId: $context->tenantId,
            user: $context->user,
            meta: $context->meta,
            locale: $this->locale,
        );

        $query = new AddressQuery(
            text: '',
            sessionToken: is_string($sessionToken) ? $sessionToken : null,
            countries: $this->countries,
            biasCountry: is_string($biasCountry) ? $biasCountry : null,
            locale: $this->locale,
            context: $optionContext,
        );

        try {
            $address = $this->provider->retrieve(trim($value), $query);
        } catch (FormBuilderException $exception) {
            if ($exception->errorCode === FormErrorCode::AddressNotFound->value) {
                return LookupResult::notFound('Address not found.');
            }

            throw $exception;
        }

        $map = $this->partMap !== [] ? $this->partMap : self::defaultPartMap();
        $values = [];
        foreach ($map as $targetPath => $part) {
            if ($context->mapsTo !== [] && ! in_array($targetPath, $context->mapsTo, true)) {
                continue;
            }
            $values[$targetPath] = $address->part($part);
        }

        return LookupResult::found($values, [
            'address' => $address->toArray(),
            'provider' => $address->provider,
        ]);
    }

    /**
     * @return array<string, AddressPart>
     */
    public static function defaultPartMap(): array
    {
        return [
            'line_1' => AddressPart::Line1,
            'line_2' => AddressPart::Line2,
            'city' => AddressPart::Locality,
            'region' => AddressPart::AdministrativeArea,
            'postcode' => AddressPart::PostalCode,
            'country' => AddressPart::CountryCode,
        ];
    }
}
