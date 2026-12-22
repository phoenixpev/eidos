<?php

declare(strict_types=1);

namespace Eidos\Forms\Address;

use Eidos\Forms\DataProviders\OptionContext;

final readonly class AddressQuery
{
    public const int MAX_TEXT_LENGTH = 200;

    /** @var list<string> */
    public array $countries;

    public string $text;

    /**
     * @param  list<string>  $countries
     * @param  list<string>  $types
     */
    public function __construct(
        string $text,
        public ?string $sessionToken = null,
        array $countries = [],
        public ?string $biasCountry = null,
        public string $locale = 'en',
        public ?OptionContext $context = null,
        public array $types = ['address'],
    ) {
        $cleaned = preg_replace('/[\x00-\x1F\x7F]/', '', $text) ?? $text;
        $this->text = mb_substr(trim($cleaned), 0, self::MAX_TEXT_LENGTH, 'UTF-8');

        $normalized = [];
        foreach ($countries as $country) {
            if (preg_match('/\A[A-Za-z]{2}\z/', $country) === 1) {
                $upper = strtoupper($country);
                if (! in_array($upper, $normalized, true)) {
                    $normalized[] = $upper;
                }
            }
        }
        $this->countries = $normalized;
    }

    public function allowsCountry(?string $countryCode): bool
    {
        if ($this->countries === []) {
            return true;
        }

        if ($countryCode === null || trim($countryCode) === '') {
            return false;
        }

        return in_array(strtoupper(trim($countryCode)), $this->countries, true);
    }
}
