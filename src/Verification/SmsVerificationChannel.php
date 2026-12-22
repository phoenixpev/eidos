<?php

declare(strict_types=1);

namespace Eidos\Forms\Verification;

use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\VerificationChannelContract;
use Eidos\Forms\Drivers\Sms\SmsManager;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

final class SmsVerificationChannel implements VerificationChannelContract
{
    /**
     * Longest-prefix-first ITU-T E.164 calling code to ISO 3166-1 alpha-2 candidates.
     * Used when optional giggsey/libphonenumber-for-php is not installed.
     *
     * @var array<int|string, list<string>>
     */
    private const array CALLING_CODE_MAP = [
        '353' => ['IE'],
        '351' => ['PT'],
        '352' => ['LU'],
        '358' => ['FI'],
        '359' => ['BG'],
        '370' => ['LT'],
        '371' => ['LV'],
        '372' => ['EE'],
        '380' => ['UA'],
        '385' => ['HR'],
        '386' => ['SI'],
        '420' => ['CZ'],
        '421' => ['SK'],
        '852' => ['HK'],
        '853' => ['MO'],
        '886' => ['TW'],
        '971' => ['AE'],
        '972' => ['IL'],
        '966' => ['SA'],
        '234' => ['NG'],
        '254' => ['KE'],
        '27' => ['ZA'],
        '30' => ['GR'],
        '31' => ['NL'],
        '32' => ['BE'],
        '33' => ['FR'],
        '34' => ['ES'],
        '36' => ['HU'],
        '39' => ['IT'],
        '40' => ['RO'],
        '41' => ['CH'],
        '43' => ['AT'],
        '44' => ['GB', 'GG', 'JE', 'IM'],
        '45' => ['DK'],
        '46' => ['SE'],
        '47' => ['NO'],
        '48' => ['PL'],
        '49' => ['DE'],
        '51' => ['PE'],
        '52' => ['MX'],
        '54' => ['AR'],
        '55' => ['BR'],
        '56' => ['CL'],
        '57' => ['CO'],
        '60' => ['MY'],
        '61' => ['AU'],
        '62' => ['ID'],
        '63' => ['PH'],
        '64' => ['NZ'],
        '65' => ['SG'],
        '66' => ['TH'],
        '81' => ['JP'],
        '82' => ['KR'],
        '84' => ['VN'],
        '86' => ['CN'],
        '90' => ['TR'],
        '91' => ['IN'],
        '92' => ['PK'],
        '1' => ['US', 'CA'],
    ];

    /**
     * Common premium-rate / shared-cost E.164 prefixes blocked to resist SMS pumping.
     *
     * @var list<string>
     */
    private const array BLOCKED_PREMIUM_PREFIXES = [
        '+1900',
        '+1976',
        '+449',
        '+4484',
        '+4487',
        '+4480',
        '+35315',
    ];

    public function __construct(
        private readonly SmsManager $smsManager,
        private readonly ?ConfigRepository $config = null,
    ) {}

    public function name(): string
    {
        return VerificationChannel::Sms->value;
    }

    public function normalize(string $value, FieldContract $field): string
    {
        $stripped = preg_replace('/[\s().-]+/', '', trim($value));
        $clean = is_string($stripped) ? $stripped : trim($value);

        if (str_starts_with($clean, '00')) {
            $clean = '+'.substr($clean, 2);
        }

        return $clean;
    }

    public function mask(string $normalized): string
    {
        return self::maskNumber($normalized);
    }

    public function validateTarget(string $normalized, FieldContract $field): ?string
    {
        if (preg_match('/^\+[1-9]\d{6,14}$/', $normalized) !== 1) {
            return 'Please provide a valid phone number in international format.';
        }

        foreach (self::BLOCKED_PREMIUM_PREFIXES as $prefix) {
            if (str_starts_with($normalized, $prefix)) {
                return 'This phone number type cannot be used for SMS verification.';
            }
        }

        $fieldAllowed = $this->extractFieldAllowedCountries($field);
        $allowedCountries = $this->effectiveAllowedCountries($fieldAllowed);

        // Mandatory non-empty intersection to prevent unguarded SMS pumping.
        if ($allowedCountries === []) {
            return 'SMS verification is not permitted for this destination country.';
        }

        $candidates = $this->detectCountryCodes($normalized);
        if ($candidates === [] || array_intersect($candidates, $allowedCountries) === []) {
            return 'SMS verification is not permitted for this destination country.';
        }

        return null;
    }

    public function send(VerificationMessage $message): void
    {
        $appName = $this->config?->get('app.name', 'this application');
        $resolvedApp = is_string($appName) && trim($appName) !== '' ? trim($appName) : 'this application';

        $body = "{$message->code} is your verification code for {$resolvedApp}.";
        $webOtp = $this->config?->get('form-builder.verification.sms.webotp', true) === true;

        if ($webOtp && $message->host !== null && trim($message->host) !== '') {
            $body .= "\n\n@".trim($message->host).' #'.$message->code;
        }

        $this->smsManager->sender()->send(new SmsMessage(
            to: $message->target,
            body: $body,
            idempotencyKey: $message->idempotencyKey,
            meta: [
                'form_key' => $message->formKey,
                'field_path' => $message->fieldPath,
                'tenant_id' => $message->tenantId,
            ],
        ));
    }

    /**
     * Compute the effective SMS country allowlist as the intersection of global and field allowlists.
     *
     * @param  list<string>|null  $fieldAllowed
     * @return list<string>
     */
    public function effectiveAllowedCountries(?array $fieldAllowed = null): array
    {
        $rawGlobal = $this->config?->get('form-builder.verification.sms.allowed_countries', []);
        $global = $this->normalizeCountryList(is_array($rawGlobal) ? $rawGlobal : []);
        $field = $fieldAllowed !== null ? $this->normalizeCountryList($fieldAllowed) : [];

        if ($global !== [] && $field !== []) {
            return array_values(array_intersect($global, $field));
        }

        if ($global !== []) {
            return $global;
        }

        return $field;
    }

    public static function maskNumber(string $normalized): string
    {
        $digits = preg_replace('/\D+/', '', $normalized);
        $cleanDigits = is_string($digits) ? $digits : '';

        if (strlen($cleanDigits) < 4) {
            return '••••';
        }

        return '•••• ••• '.substr($cleanDigits, -4);
    }

    /**
     * @return list<string>|null
     */
    private function extractFieldAllowedCountries(FieldContract $field): ?array
    {
        if (! method_exists($field, 'getVerificationConfig')) {
            return null;
        }

        $config = $field->getVerificationConfig();
        if (! $config instanceof FieldVerificationConfig) {
            return null;
        }

        return $config->allowedCountries;
    }

    /**
     * @param  array<array-key, mixed>  $countries
     * @return list<string>
     */
    private function normalizeCountryList(array $countries): array
    {
        $normalized = [];
        foreach ($countries as $country) {
            if (! is_string($country)) {
                continue;
            }

            $code = strtoupper(trim($country));
            if ($code !== '' && ! in_array($code, $normalized, true)) {
                $normalized[] = $code;
            }
        }

        return $normalized;
    }

    /**
     * @return list<string>
     */
    private function detectCountryCodes(string $e164): array
    {
        $digits = ltrim($e164, '+');

        foreach (self::CALLING_CODE_MAP as $prefix => $countries) {
            if (str_starts_with($digits, (string) $prefix)) {
                return $countries;
            }
        }

        return [];
    }
}
