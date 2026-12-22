<?php

declare(strict_types=1);

namespace Eidos\Forms\Phone;

use Eidos\Forms\Enums\PhoneDisplayFormat;
use Eidos\Forms\Enums\PhoneNumberType;

/**
 * Zero-dependency ITU-T E.164 phone parser, validator, and formatter.
 *
 * Automatically delegates to `libphonenumber\PhoneNumberUtil` when
 * `giggsey/libphonenumber-for-php` is installed, without requiring it.
 */
final class PhoneNumberNormalizer
{
    private const MAX_E164_DIGITS = 15;

    private const MIN_STRICT_DIGITS = 7;

    private const MIN_LENIENT_DIGITS = 4;

    private const MAX_EXTENSION_DIGITS = 10;

    /**
     * Country calling codes mapped to default ISO 3166-1 alpha-2 region.
     * Checked longest-prefix-first (3 -> 2 -> 1 digits).
     *
     * @var array<string, string>
     */
    private const CALLING_CODE_TO_REGION = [
        '1' => 'US',
        '7' => 'RU',
        '20' => 'EG',
        '27' => 'ZA',
        '30' => 'GR',
        '31' => 'NL',
        '32' => 'BE',
        '33' => 'FR',
        '34' => 'ES',
        '36' => 'HU',
        '39' => 'IT',
        '40' => 'RO',
        '41' => 'CH',
        '43' => 'AT',
        '44' => 'GB',
        '45' => 'DK',
        '46' => 'SE',
        '47' => 'NO',
        '48' => 'PL',
        '49' => 'DE',
        '51' => 'PE',
        '52' => 'MX',
        '53' => 'CU',
        '54' => 'AR',
        '55' => 'BR',
        '56' => 'CL',
        '57' => 'CO',
        '58' => 'VE',
        '60' => 'MY',
        '61' => 'AU',
        '62' => 'ID',
        '63' => 'PH',
        '64' => 'NZ',
        '65' => 'SG',
        '66' => 'TH',
        '81' => 'JP',
        '82' => 'KR',
        '84' => 'VN',
        '86' => 'CN',
        '90' => 'TR',
        '91' => 'IN',
        '92' => 'PK',
        '93' => 'AF',
        '94' => 'LK',
        '95' => 'MM',
        '98' => 'IR',
        '212' => 'MA',
        '213' => 'DZ',
        '216' => 'TN',
        '218' => 'LY',
        '234' => 'NG',
        '254' => 'KE',
        '351' => 'PT',
        '352' => 'LU',
        '353' => 'IE',
        '354' => 'IS',
        '356' => 'MT',
        '357' => 'CY',
        '358' => 'FI',
        '359' => 'BG',
        '370' => 'LT',
        '371' => 'LV',
        '372' => 'EE',
        '380' => 'UA',
        '385' => 'HR',
        '386' => 'SI',
        '420' => 'CZ',
        '421' => 'SK',
        '852' => 'HK',
        '853' => 'MO',
        '855' => 'KH',
        '856' => 'LA',
        '880' => 'BD',
        '886' => 'TW',
        '966' => 'SA',
        '971' => 'AE',
        '972' => 'IL',
        '974' => 'QA',
        '977' => 'NP',
    ];

    /** @var array<string, string> */
    private const REGION_TO_CALLING_CODE = [
        'US' => '1', 'CA' => '1', 'RU' => '7', 'KZ' => '7',
        'EG' => '20', 'ZA' => '27', 'GR' => '30', 'NL' => '31',
        'BE' => '32', 'FR' => '33', 'ES' => '34', 'HU' => '36',
        'IT' => '39', 'RO' => '40', 'CH' => '41', 'AT' => '43',
        'GB' => '44', 'UK' => '44', 'GG' => '44', 'JE' => '44', 'IM' => '44',
        'DK' => '45', 'SE' => '46', 'NO' => '47', 'PL' => '48', 'DE' => '49',
        'PE' => '51', 'MX' => '52', 'CU' => '53', 'AR' => '54', 'BR' => '55',
        'CL' => '56', 'CO' => '57', 'VE' => '58', 'MY' => '60', 'AU' => '61',
        'ID' => '62', 'PH' => '63', 'NZ' => '64', 'SG' => '65', 'TH' => '66',
        'JP' => '81', 'KR' => '82', 'VN' => '84', 'CN' => '86', 'TR' => '90',
        'IN' => '91', 'PK' => '92', 'AF' => '93', 'LK' => '94', 'MM' => '95',
        'IR' => '98', 'MA' => '212', 'DZ' => '213', 'TN' => '216', 'LY' => '218',
        'NG' => '234', 'KE' => '254', 'PT' => '351', 'LU' => '352', 'IE' => '353',
        'IS' => '354', 'MT' => '356', 'CY' => '357', 'FI' => '358', 'BG' => '359',
        'LT' => '370', 'LV' => '371', 'EE' => '372', 'UA' => '380', 'HR' => '385',
        'SI' => '386', 'CZ' => '420', 'SK' => '421', 'HK' => '852', 'MO' => '853',
        'KH' => '855', 'LA' => '856', 'BD' => '880', 'TW' => '886', 'SA' => '966',
        'AE' => '971', 'IL' => '972', 'QA' => '974', 'NP' => '977',
    ];

    /** @var list<string> */
    private const CANADA_AREA_CODES = [
        '204', '226', '236', '249', '250', '263', '289', '306', '343', '354',
        '365', '367', '368', '382', '387', '403', '416', '418', '428', '431',
        '437', '438', '450', '468', '474', '506', '514', '519', '548', '579',
        '581', '584', '587', '604', '613', '639', '647', '672', '683', '705',
        '709', '742', '753', '778', '780', '782', '807', '819', '825', '867',
        '873', '879', '902', '905', '942',
    ];

    /** @var list<string> */
    private const NANP_IDD_REGIONS = ['US', 'CA'];

    /** @var array<string, list<int>> */
    private const REGION_NATIONAL_LENGTHS = [
        'US' => [10],
        'CA' => [10],
        'GB' => [9, 10],
        'IE' => [7, 8, 9, 10],
        'FR' => [9],
        'DE' => [6, 7, 8, 9, 10, 11, 12],
        'ES' => [9],
        'IT' => [6, 7, 8, 9, 10, 11],
        'NL' => [9],
        'BE' => [8, 9],
        'CH' => [9],
        'AT' => [4, 5, 6, 7, 8, 9, 10, 11, 12, 13],
        'AU' => [9],
        'NZ' => [8, 9, 10],
        'JP' => [9, 10],
        'IN' => [10],
        'BR' => [10, 11],
        'MX' => [10],
        'SG' => [8],
        'HK' => [8],
        'ZA' => [9],
        'SE' => [7, 8, 9, 10],
        'NO' => [8],
        'DK' => [8],
        'FI' => [5, 6, 7, 8, 9, 10, 11, 12],
        'PL' => [9],
        'PT' => [9],
        'CN' => [11],
    ];

    /**
     * @return array{
     *     e164: string,
     *     region: string|null,
     *     callingCode: string,
     *     nationalNumber: string,
     *     type: PhoneNumberType,
     *     extension: string|null,
     *     valid: bool,
     *     possible: bool,
     * }|null
     */
    public function parse(
        string $input,
        ?string $defaultCountry = null,
        bool $allowExtension = false,
    ): ?array {
        $trimmed = trim($input);
        if ($trimmed === '') {
            return null;
        }

        if ($this->hasLibphonenumber()) {
            $delegated = $this->parseWithLibphonenumber($trimmed, $defaultCountry, $allowExtension);
            if ($delegated !== null) {
                return $delegated;
            }

            return null;
        }

        return $this->parseBuiltIn($trimmed, $defaultCountry, $allowExtension);
    }

    public function format(string $e164, PhoneDisplayFormat $format = PhoneDisplayFormat::International): string
    {
        if ($this->hasLibphonenumber()) {
            $delegated = $this->formatWithLibphonenumber($e164, $format);
            if ($delegated !== null) {
                return $delegated;
            }
        }

        $parsed = $this->parseBuiltIn($e164, null, false);
        if ($parsed === null) {
            return $e164;
        }

        $cc = $parsed['callingCode'];
        $nsn = $parsed['nationalNumber'];
        $region = $parsed['region'];

        if ($cc === '1' && strlen($nsn) === 10) {
            $area = substr($nsn, 0, 3);
            $prefix = substr($nsn, 3, 3);
            $line = substr($nsn, 6, 4);

            return $format === PhoneDisplayFormat::National
                ? "({$area}) {$prefix}-{$line}"
                : "+1 {$area} {$prefix} {$line}";
        }

        if ($region === 'GB' && strlen($nsn) === 10) {
            if (str_starts_with($nsn, '7')) {
                $formattedNsn = substr($nsn, 0, 4).' '.substr($nsn, 4);
            } elseif (str_starts_with($nsn, '2')) {
                $formattedNsn = substr($nsn, 0, 2).' '.substr($nsn, 2, 4).' '.substr($nsn, 6);
            } else {
                $formattedNsn = substr($nsn, 0, 4).' '.substr($nsn, 4, 3).' '.substr($nsn, 7);
            }

            return $format === PhoneDisplayFormat::National
                ? '0'.$formattedNsn
                : "+44 {$formattedNsn}";
        }

        if ($region === 'FR' && strlen($nsn) === 9) {
            $grouped = $nsn[0].' '.implode(' ', str_split(substr($nsn, 1), 2));

            return $format === PhoneDisplayFormat::National
                ? '0'.$grouped
                : "+33 {$grouped}";
        }

        if ($format === PhoneDisplayFormat::National) {
            $needsTrunkZero = in_array($region, ['GB', 'IE', 'FR', 'DE', 'AU', 'NZ', 'JP', 'NL', 'BE', 'CH', 'AT', 'ZA', 'SE', 'FI'], true);

            return ($needsTrunkZero ? '0' : '').$nsn;
        }

        $chunks = str_split($nsn, strlen($nsn) > 8 ? 4 : 3);

        return "+{$cc} ".implode(' ', $chunks);
    }

    public static function isIsoAlpha2(?string $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z]{2}\z/', $value) === 1;
    }

    public static function normalizeRegion(?string $value): ?string
    {
        if (! self::isIsoAlpha2($value)) {
            return null;
        }

        return strtoupper((string) $value);
    }

    /**
     * @return array{
     *     e164: string,
     *     region: string|null,
     *     callingCode: string,
     *     nationalNumber: string,
     *     type: PhoneNumberType,
     *     extension: string|null,
     *     valid: bool,
     *     possible: bool,
     * }|null
     */
    private function parseBuiltIn(string $input, ?string $defaultCountry, bool $allowExtension): ?array
    {
        $extension = null;
        $main = $input;

        if (preg_match('/(?:;ext=|(?:\s*(?:ext\.?|x|#)\s*))([0-9]+)\s*\z/i', $main, $matches, PREG_OFFSET_CAPTURE) === 1) {
            $extDigits = $matches[1][0];
            if (! $allowExtension || strlen($extDigits) > self::MAX_EXTENSION_DIGITS) {
                return null;
            }
            $extension = $extDigits;
            $main = trim(substr($main, 0, $matches[0][1]));
        }

        // Reject alphabetic characters (other than optional already-stripped ext) and invalid symbols.
        if ($main === '' || preg_match('/\A[+0-9\s().\/-]+\z/', $main) !== 1) {
            return null;
        }

        $normalizedCountry = self::normalizeRegion($defaultCountry);
        $hasPlus = str_starts_with($main, '+');
        $digitsOnly = preg_replace('/\D+/', '', $main) ?? '';

        if ($digitsOnly === '') {
            return null;
        }

        $callingCode = null;
        $nationalNumber = '';
        $region = null;

        if ($hasPlus) {
            if (substr_count($main, '+') > 1) {
                return null;
            }
            [$callingCode, $nationalNumber, $region] = $this->splitInternationalDigits($digitsOnly);
        } elseif (str_starts_with($digitsOnly, '00') && strlen($digitsOnly) > 4) {
            [$callingCode, $nationalNumber, $region] = $this->splitInternationalDigits(substr($digitsOnly, 2));
        } elseif ($normalizedCountry !== null && in_array($normalizedCountry, self::NANP_IDD_REGIONS, true) && str_starts_with($digitsOnly, '011') && strlen($digitsOnly) > 5) {
            [$callingCode, $nationalNumber, $region] = $this->splitInternationalDigits(substr($digitsOnly, 3));
        } else {
            if ($normalizedCountry === null || ! isset(self::REGION_TO_CALLING_CODE[$normalizedCountry])) {
                return null;
            }

            $callingCode = self::REGION_TO_CALLING_CODE[$normalizedCountry];
            $region = $normalizedCountry;
            $nationalNumber = $digitsOnly;

            // Strip national trunk prefix `0` (except Italy landlines which keep leading `0`).
            if ($region !== 'IT' && str_starts_with($nationalNumber, '0')) {
                $nationalNumber = ltrim($nationalNumber, '0');
            }

            // Allow callers to pass full country code + national number without `+` (e.g. "447911123456").
            $expectedLengths = self::REGION_NATIONAL_LENGTHS[$region] ?? null;
            if (
                $expectedLengths !== null
                && str_starts_with($digitsOnly, $callingCode)
                && ! in_array(strlen($nationalNumber), $expectedLengths, true)
            ) {
                $stripped = substr($digitsOnly, strlen($callingCode));
                if ($region !== 'IT' && str_starts_with($stripped, '0')) {
                    $stripped = ltrim($stripped, '0');
                }
                if (in_array(strlen($stripped), $expectedLengths, true)) {
                    $nationalNumber = $stripped;
                }
            }
        }

        if ($callingCode === null || $nationalNumber === '') {
            return null;
        }

        $totalDigits = strlen($callingCode) + strlen($nationalNumber);
        if ($totalDigits > self::MAX_E164_DIGITS) {
            return null;
        }

        if ($callingCode === '1') {
            $region = $this->resolveNanpRegion($nationalNumber);
        }

        $possible = $totalDigits >= self::MIN_LENIENT_DIGITS && $totalDigits <= self::MAX_E164_DIGITS;
        $valid = $this->isValidNationalNumber($region, $nationalNumber, $totalDigits);

        return [
            'e164' => '+'.$callingCode.$nationalNumber,
            'region' => $region,
            'callingCode' => $callingCode,
            'nationalNumber' => $nationalNumber,
            'type' => $this->detectType($region, $nationalNumber),
            'extension' => $extension,
            'valid' => $valid,
            'possible' => $possible,
        ];
    }

    /**
     * @return array{0: string|null, 1: string, 2: string|null}
     */
    private function splitInternationalDigits(string $digits): array
    {
        foreach ([3, 2, 1] as $length) {
            if (strlen($digits) <= $length) {
                continue;
            }

            $prefix = substr($digits, 0, $length);
            if (isset(self::CALLING_CODE_TO_REGION[$prefix])) {
                $region = self::CALLING_CODE_TO_REGION[$prefix];
                $nsn = substr($digits, $length);

                // Strip redundant trunk zero often pasted after country code (e.g. +44 07911...).
                if ($region !== 'IT' && str_starts_with($nsn, '0')) {
                    $nsn = ltrim($nsn, '0');
                }

                return [$prefix, $nsn, $region];
            }
        }

        return [null, '', null];
    }

    private function resolveNanpRegion(string $nationalNumber): string
    {
        if (strlen($nationalNumber) >= 3) {
            $areaCode = substr($nationalNumber, 0, 3);
            if (in_array($areaCode, self::CANADA_AREA_CODES, true)) {
                return 'CA';
            }
        }

        return 'US';
    }

    private function isValidNationalNumber(?string $region, string $nationalNumber, int $totalDigits): bool
    {
        if ($region !== null && isset(self::REGION_NATIONAL_LENGTHS[$region])) {
            $allowed = self::REGION_NATIONAL_LENGTHS[$region];
            if (! in_array(strlen($nationalNumber), $allowed, true)) {
                return false;
            }

            if (($region === 'US' || $region === 'CA') && strlen($nationalNumber) === 10) {
                // NANP NXX rules: area code and central office code start with [2-9].
                return preg_match('/\A[2-9]\d{2}[2-9]\d{6}\z/', $nationalNumber) === 1;
            }

            return true;
        }

        return $totalDigits >= self::MIN_STRICT_DIGITS && $totalDigits <= self::MAX_E164_DIGITS;
    }

    private function detectType(?string $region, string $nsn): PhoneNumberType
    {
        return match ($region) {
            'GB' => match (true) {
                str_starts_with($nsn, '7') && ! str_starts_with($nsn, '70') && ! str_starts_with($nsn, '76') => PhoneNumberType::Mobile,
                str_starts_with($nsn, '70') => PhoneNumberType::PersonalNumber,
                str_starts_with($nsn, '76') => PhoneNumberType::Pager,
                str_starts_with($nsn, '80') => PhoneNumberType::TollFree,
                str_starts_with($nsn, '9') => PhoneNumberType::PremiumRate,
                str_starts_with($nsn, '1'), str_starts_with($nsn, '2') => PhoneNumberType::FixedLine,
                str_starts_with($nsn, '3') => PhoneNumberType::Uan,
                str_starts_with($nsn, '55'), str_starts_with($nsn, '56') => PhoneNumberType::Voip,
                default => PhoneNumberType::Unknown,
            },
            'US', 'CA' => match (true) {
                preg_match('/\A(800|833|844|855|866|877|888)/', $nsn) === 1 => PhoneNumberType::TollFree,
                str_starts_with($nsn, '900') => PhoneNumberType::PremiumRate,
                default => PhoneNumberType::FixedLineOrMobile,
            },
            'IE' => match (true) {
                preg_match('/\A8[35-9]/', $nsn) === 1 => PhoneNumberType::Mobile,
                str_starts_with($nsn, '1800') => PhoneNumberType::TollFree,
                str_starts_with($nsn, '15') => PhoneNumberType::PremiumRate,
                default => PhoneNumberType::FixedLine,
            },
            'FR' => match (true) {
                preg_match('/\A[67]/', $nsn) === 1 => PhoneNumberType::Mobile,
                str_starts_with($nsn, '80') => PhoneNumberType::TollFree,
                str_starts_with($nsn, '89') => PhoneNumberType::PremiumRate,
                str_starts_with($nsn, '9') => PhoneNumberType::Voip,
                preg_match('/\A[1-5]/', $nsn) === 1 => PhoneNumberType::FixedLine,
                default => PhoneNumberType::Unknown,
            },
            'DE' => match (true) {
                preg_match('/\A1[5-7]/', $nsn) === 1 => PhoneNumberType::Mobile,
                str_starts_with($nsn, '800') => PhoneNumberType::TollFree,
                str_starts_with($nsn, '900') => PhoneNumberType::PremiumRate,
                default => PhoneNumberType::FixedLine,
            },
            'AU' => match (true) {
                str_starts_with($nsn, '4') => PhoneNumberType::Mobile,
                str_starts_with($nsn, '1800') => PhoneNumberType::TollFree,
                str_starts_with($nsn, '190') => PhoneNumberType::PremiumRate,
                default => PhoneNumberType::FixedLine,
            },
            default => PhoneNumberType::Unknown,
        };
    }

    private function hasLibphonenumber(): bool
    {
        return class_exists('libphonenumber\\PhoneNumberUtil');
    }

    /**
     * @return array{
     *     e164: string,
     *     region: string|null,
     *     callingCode: string,
     *     nationalNumber: string,
     *     type: PhoneNumberType,
     *     extension: string|null,
     *     valid: bool,
     *     possible: bool,
     * }|null
     */
    private function parseWithLibphonenumber(string $input, ?string $defaultCountry, bool $allowExtension): ?array
    {
        $utilClass = 'libphonenumber\\PhoneNumberUtil';
        $formatClass = 'libphonenumber\\PhoneNumberFormat';
        $typeClass = 'libphonenumber\\PhoneNumberType';

        if (! is_callable([$utilClass, 'getInstance'])) {
            return null;
        }

        try {
            $util = $utilClass::getInstance();
            $region = str_starts_with($input, '+') ? null : self::normalizeRegion($defaultCountry);
            $number = $util->parse($input, $region);

            $extension = null;
            if (method_exists($number, 'getExtension')) {
                $rawExt = $number->getExtension();
                if (is_string($rawExt) && $rawExt !== '') {
                    if (! $allowExtension || strlen($rawExt) > self::MAX_EXTENSION_DIGITS) {
                        return null;
                    }
                    $extension = $rawExt;
                }
            }

            $e164Const = defined("{$formatClass}::E164") ? constant("{$formatClass}::E164") : 0;
            $e164 = (string) $util->format($number, $e164Const);
            $detectedRegion = $util->getRegionCodeForNumber($number);
            $callingCode = (string) $number->getCountryCode();
            $nationalNumber = (string) $number->getNationalNumber();
            $valid = (bool) $util->isValidNumber($number);
            $possible = (bool) $util->isPossibleNumber($number);
            $rawType = $util->getNumberType($number);

            return [
                'e164' => $e164,
                'region' => is_string($detectedRegion) && $detectedRegion !== '' ? $detectedRegion : null,
                'callingCode' => $callingCode,
                'nationalNumber' => $nationalNumber,
                'type' => $this->mapLibphonenumberType($rawType, $typeClass),
                'extension' => $extension,
                'valid' => $valid,
                'possible' => $possible,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    private function formatWithLibphonenumber(string $e164, PhoneDisplayFormat $format): ?string
    {
        $utilClass = 'libphonenumber\\PhoneNumberUtil';
        $formatClass = 'libphonenumber\\PhoneNumberFormat';

        if (! is_callable([$utilClass, 'getInstance'])) {
            return null;
        }

        try {
            $util = $utilClass::getInstance();
            $number = $util->parse($e164, null);
            $constName = $format === PhoneDisplayFormat::National ? 'NATIONAL' : 'INTERNATIONAL';
            $formatConst = defined("{$formatClass}::{$constName}") ? constant("{$formatClass}::{$constName}") : 1;

            return (string) $util->format($number, $formatConst);
        } catch (\Throwable) {
            return null;
        }
    }

    private function mapLibphonenumberType(mixed $rawType, string $typeClass): PhoneNumberType
    {
        if ($rawType instanceof \UnitEnum) {
            $name = strtoupper($rawType->name);
        } else {
            $map = [
                'FIXED_LINE' => PhoneNumberType::FixedLine,
                'MOBILE' => PhoneNumberType::Mobile,
                'FIXED_LINE_OR_MOBILE' => PhoneNumberType::FixedLineOrMobile,
                'TOLL_FREE' => PhoneNumberType::TollFree,
                'PREMIUM_RATE' => PhoneNumberType::PremiumRate,
                'SHARED_COST' => PhoneNumberType::SharedCost,
                'VOIP' => PhoneNumberType::Voip,
                'PERSONAL_NUMBER' => PhoneNumberType::PersonalNumber,
                'PAGER' => PhoneNumberType::Pager,
                'UAN' => PhoneNumberType::Uan,
                'VOICEMAIL' => PhoneNumberType::Voicemail,
            ];

            foreach ($map as $const => $enumCase) {
                if (defined("{$typeClass}::{$const}") && constant("{$typeClass}::{$const}") === $rawType) {
                    return $enumCase;
                }
            }

            return PhoneNumberType::Unknown;
        }

        return match ($name) {
            'FIXED_LINE' => PhoneNumberType::FixedLine,
            'MOBILE' => PhoneNumberType::Mobile,
            'FIXED_LINE_OR_MOBILE' => PhoneNumberType::FixedLineOrMobile,
            'TOLL_FREE' => PhoneNumberType::TollFree,
            'PREMIUM_RATE' => PhoneNumberType::PremiumRate,
            'SHARED_COST' => PhoneNumberType::SharedCost,
            'VOIP' => PhoneNumberType::Voip,
            'PERSONAL_NUMBER' => PhoneNumberType::PersonalNumber,
            'PAGER' => PhoneNumberType::Pager,
            'UAN' => PhoneNumberType::Uan,
            'VOICEMAIL' => PhoneNumberType::Voicemail,
            default => PhoneNumberType::Unknown,
        };
    }
}
