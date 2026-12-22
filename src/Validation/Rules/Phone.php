<?php

declare(strict_types=1);

namespace Eidos\Forms\Validation\Rules;

use Closure;
use Eidos\Forms\Enums\PhoneNumberType;
use Eidos\Forms\Phone\PhoneNumberNormalizer;
use Illuminate\Contracts\Validation\ValidationRule;

final readonly class Phone implements ValidationRule
{
    /**
     * @param  list<string>|null  $countries
     * @param  list<string>|null  $excludeCountries
     * @param  list<PhoneNumberType>|null  $types
     */
    public function __construct(
        public ?array $countries = null,
        public ?array $excludeCountries = null,
        public ?array $types = null,
        public bool $strict = true,
        public ?string $defaultCountry = null,
        public bool $allowExtension = false,
        private PhoneNumberNormalizer $normalizer = new PhoneNumberNormalizer,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $input = null;
        $country = $this->defaultCountry;

        if (is_string($value)) {
            $input = $value;
        } elseif (is_array($value)) {
            $rawInput = $value['input'] ?? null;
            if ($rawInput === null || $rawInput === '') {
                return;
            }
            if (! is_string($rawInput)) {
                $fail($this->message('form-builder::validation.phone.invalid', 'Enter a valid phone number.'));

                return;
            }
            $input = $rawInput;
            $rawCountry = $value['country'] ?? null;
            if (is_string($rawCountry) && PhoneNumberNormalizer::isIsoAlpha2($rawCountry)) {
                $country = strtoupper($rawCountry);
            }
        } else {
            $fail($this->message('form-builder::validation.phone.invalid', 'Enter a valid phone number.'));

            return;
        }

        $parsed = $this->normalizer->parse($input, $country, $this->allowExtension);
        if ($parsed === null) {
            $fail($this->message('form-builder::validation.phone.invalid', 'Enter a valid phone number.'));

            return;
        }

        $isOk = $this->strict ? $parsed['valid'] : $parsed['possible'];
        if (! $isOk) {
            $fail($this->message('form-builder::validation.phone.invalid', 'Enter a valid phone number.'));

            return;
        }

        $region = $parsed['region'];
        if ($this->countries !== null && $this->countries !== []) {
            $allowed = array_map(static fn (string $c): string => strtoupper(trim($c)), $this->countries);
            if ($region === null || ! in_array($region, $allowed, true)) {
                $fail($this->message(
                    'form-builder::validation.phone.country_not_allowed',
                    'Phone numbers from :country are not accepted.',
                    ['country' => $region ?? 'this country'],
                ));

                return;
            }
        } elseif ($this->excludeCountries !== null && $this->excludeCountries !== []) {
            $excluded = array_map(static fn (string $c): string => strtoupper(trim($c)), $this->excludeCountries);
            if ($region !== null && in_array($region, $excluded, true)) {
                $fail($this->message(
                    'form-builder::validation.phone.country_not_allowed',
                    'Phone numbers from :country are not accepted.',
                    ['country' => $region],
                ));

                return;
            }
        }

        if ($this->types !== null && $this->types !== []) {
            $matches = false;
            foreach ($this->types as $allowedType) {
                if (
                    $parsed['type'] === $allowedType
                    || $parsed['type'] === PhoneNumberType::FixedLineOrMobile && ($allowedType === PhoneNumberType::Mobile || $allowedType === PhoneNumberType::FixedLine)
                    || $allowedType === PhoneNumberType::FixedLineOrMobile && ($parsed['type'] === PhoneNumberType::Mobile || $parsed['type'] === PhoneNumberType::FixedLine)
                ) {
                    $matches = true;

                    break;
                }
            }

            if (! $matches) {
                $labels = implode(', ', array_map(
                    static fn (PhoneNumberType $t): string => str_replace('_', ' ', $t->value),
                    $this->types,
                ));
                $fail($this->message(
                    'form-builder::validation.phone.type_not_allowed',
                    'Enter a :types number.',
                    ['types' => $labels],
                ));
            }
        }
    }

    /**
     * @param  array<string, int|float|string>  $replace
     */
    private function message(string $key, string $fallback, array $replace = []): string
    {
        try {
            if (function_exists('trans')) {
                $translated = trans($key, $replace);
                if (is_string($translated) && $translated !== '' && $translated !== $key) {
                    return $translated;
                }
            }
        } catch (\Throwable) {
            // Fall back cleanly outside Laravel translator context.
        }

        $message = $fallback;
        foreach ($replace as $name => $val) {
            $message = str_replace(':'.$name, (string) $val, $message);
        }

        return $message;
    }
}
