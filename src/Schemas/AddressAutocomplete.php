<?php

declare(strict_types=1);

namespace Eidos\Forms\Schemas;

use Closure;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Enums\AddressPart;
use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AddressSearch;
use Eidos\Forms\Fields\HiddenInput;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Layouts\AbstractContainer;

final class AddressAutocomplete extends AbstractContainer
{
    protected ?string $prefix = null;

    protected ?string $relationship = null;

    protected ?string $provider = null;

    /** @var list<string> */
    protected array $countries = [];

    protected ?string $countryFrom = null;

    /** @var list<string> */
    protected array $types = ['address'];

    protected bool $withCoordinates = false;

    protected bool $withProviderReference = false;

    /** @var array<string, AddressPart> */
    protected array $partMap = [];

    protected bool $overwriteDirty = false;

    protected string $manualEntryLabel = 'Enter address manually';

    protected bool $collapseUntilSelected = false;

    /** @var array<string, list<Closure(AbstractField): mixed>> */
    protected array $fieldModifiers = [];

    private function __construct(string $name = 'address')
    {
        $this->name = $name;
        $this->pii(PiiCategory::PostalAddress);
    }

    public static function make(string $name = 'address'): self
    {
        return new self($name);
    }

    public function getComponent(): string
    {
        return 'group';
    }

    public function prefix(?string $prefix): static
    {
        $this->prefix = $prefix !== null && trim($prefix) !== '' ? trim($prefix) : null;

        return $this;
    }

    public function getPrefix(): ?string
    {
        return $this->prefix;
    }

    public function relationship(?string $relationship): static
    {
        $this->relationship = $relationship !== null && trim($relationship) !== '' ? trim($relationship) : null;

        return $this;
    }

    public function getRelationship(): ?string
    {
        return $this->relationship;
    }

    public function provider(string $provider): static
    {
        $this->provider = trim($provider);

        return $this;
    }

    /**
     * @param  list<string>  $countries
     */
    public function countries(array $countries): static
    {
        $normalized = [];
        foreach ($countries as $code) {
            if (preg_match('/\A[A-Za-z]{2}\z/', $code) === 1) {
                $upper = strtoupper($code);
                if (! in_array($upper, $normalized, true)) {
                    $normalized[] = $upper;
                }
            }
        }
        $this->countries = $normalized;

        return $this;
    }

    public function countryFrom(string $path): static
    {
        $this->countryFrom = $path;

        return $this;
    }

    /**
     * @param  list<string>  $types
     */
    public function types(array $types): static
    {
        $this->types = array_values(array_unique($types));

        return $this;
    }

    public function withCoordinates(bool $include = true): static
    {
        $this->withCoordinates = $include;

        return $this;
    }

    public function withProviderReference(bool $include = true): static
    {
        $this->withProviderReference = $include;

        return $this;
    }

    /**
     * @param  array<string, AddressPart>  $map
     */
    public function mapTo(array $map): static
    {
        $this->partMap = $map;

        return $this;
    }

    public function overwriteDirty(bool $overwrite = true): static
    {
        $this->overwriteDirty = $overwrite;

        return $this;
    }

    public function manualEntryLabel(string $label): static
    {
        $this->manualEntryLabel = $label;

        return $this;
    }

    public function collapseUntilSelected(bool $collapse = true): static
    {
        $this->collapseUntilSelected = $collapse;

        return $this;
    }

    /**
     * @param  Closure(AbstractField): mixed  $modifier
     */
    public function modifyField(string $fieldName, Closure $modifier): static
    {
        $this->fieldModifiers[$fieldName][] = $modifier;

        return $this;
    }

    /**
     * @return list<NodeContract>
     */
    public function getChildren(): array
    {
        $map = $this->effectivePartMap();
        $targets = [];
        foreach ($map as $fieldName => $part) {
            $fullPath = $this->prefix !== null && $this->prefix !== ''
                ? "{$this->prefix}.{$fieldName}"
                : $fieldName;
            $targets[$fullPath] = $part->value;
        }

        $search = AddressSearch::make('search')
            ->label('Search address')
            ->provider($this->provider)
            ->countries($this->countries)
            ->countryFrom($this->countryFrom)
            ->types($this->types)
            ->partMap($map)
            ->targets($targets)
            ->overwriteDirty($this->overwriteDirty)
            ->manualEntryLabel($this->manualEntryLabel)
            ->collapseUntilSelected($this->collapseUntilSelected);

        $countryOptions = [];
        foreach ($this->countries as $iso) {
            $countryOptions[$iso] = $iso;
        }

        $fields = [
            'search' => $search,
            'line_1' => TextInput::make('line_1')->label('Address line 1')->autocomplete('address-line1')->pii(PiiCategory::PostalAddress),
            'line_2' => TextInput::make('line_2')->label('Address line 2')->autocomplete('address-line2')->pii(PiiCategory::PostalAddress),
            'city' => TextInput::make('city')->label('City')->autocomplete('address-level2')->pii(PiiCategory::PostalAddress),
            'region' => TextInput::make('region')->label('County / State')->autocomplete('address-level1')->pii(PiiCategory::PostalAddress),
            'postcode' => TextInput::make('postcode')->label('Postcode')->autocomplete('postal-code')->pii(PiiCategory::PostalAddress),
            'country' => Select::make('country')->label('Country')->options($countryOptions)->pii(PiiCategory::PostalAddress),
        ];

        if ($this->withCoordinates) {
            $fields['latitude'] = HiddenInput::make('latitude')->pii(PiiCategory::PreciseLocation);
            $fields['longitude'] = HiddenInput::make('longitude')->pii(PiiCategory::PreciseLocation);
        }

        if ($this->withProviderReference) {
            $fields['provider_ref'] = HiddenInput::make('provider_ref')->pii(PiiCategory::PostalAddress);
        }

        $children = [];
        foreach ($fields as $key => $field) {
            foreach ($this->fieldModifiers[$key] ?? [] as $modifier) {
                $modifier($field);
            }
            $children[] = $field;
        }

        return $children;
    }

    /**
     * @return array<string, AddressPart>
     */
    public function effectivePartMap(): array
    {
        $map = $this->partMap !== [] ? $this->partMap : [
            'line_1' => AddressPart::Line1,
            'line_2' => AddressPart::Line2,
            'city' => AddressPart::Locality,
            'region' => AddressPart::AdministrativeArea,
            'postcode' => AddressPart::PostalCode,
            'country' => AddressPart::CountryCode,
        ];

        if ($this->withCoordinates) {
            $map['latitude'] ??= AddressPart::Latitude;
            $map['longitude'] ??= AddressPart::Longitude;
        }

        if ($this->withProviderReference) {
            $map['provider_ref'] ??= AddressPart::ProviderRef;
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    protected function containerProps(): array
    {
        return [
            'addressAutocomplete' => true,
            'collapseUntilSelected' => $this->collapseUntilSelected,
            'manualEntryLabel' => $this->manualEntryLabel,
        ];
    }
}
