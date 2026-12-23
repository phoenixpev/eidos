<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Moderation;

use Eidos\Forms\Contracts\ModeratorContract;
use Eidos\Forms\Moderation\ModerationCategory;
use Eidos\Forms\Moderation\ModerationFlag;
use Eidos\Forms\Moderation\ModerationInput;
use Eidos\Forms\Moderation\ModerationResult;

final class PiiModerator implements ModeratorContract
{
    /** @var list<string> */
    public const DEFAULT_DETECTORS = ['email', 'phone', 'card', 'iban', 'uk_nino', 'us_ssn'];

    /** @var array<string, int> */
    private const IBAN_LENGTHS = [
        'AD' => 24,
        'AE' => 23,
        'AL' => 28,
        'AT' => 20,
        'AZ' => 28,
        'BA' => 20,
        'BE' => 16,
        'BG' => 22,
        'BH' => 22,
        'BR' => 29,
        'BY' => 28,
        'CH' => 21,
        'CR' => 22,
        'CY' => 28,
        'CZ' => 24,
        'DE' => 22,
        'DK' => 18,
        'DO' => 28,
        'EE' => 20,
        'ES' => 24,
        'FI' => 18,
        'FO' => 18,
        'FR' => 27,
        'GB' => 22,
        'GE' => 22,
        'GI' => 23,
        'GL' => 18,
        'GR' => 27,
        'GT' => 28,
        'HR' => 21,
        'HU' => 28,
        'IE' => 22,
        'IL' => 23,
        'IQ' => 23,
        'IS' => 26,
        'IT' => 27,
        'JO' => 30,
        'KW' => 30,
        'KZ' => 20,
        'LB' => 28,
        'LC' => 32,
        'LI' => 21,
        'LT' => 20,
        'LU' => 20,
        'LV' => 21,
        'MC' => 27,
        'MD' => 24,
        'ME' => 22,
        'MK' => 19,
        'MR' => 27,
        'MT' => 31,
        'MU' => 30,
        'NL' => 18,
        'NO' => 15,
        'PK' => 24,
        'PL' => 28,
        'PS' => 29,
        'PT' => 25,
        'QA' => 29,
        'RO' => 24,
        'RS' => 22,
        'SA' => 24,
        'SC' => 31,
        'SE' => 24,
        'SI' => 19,
        'SK' => 24,
        'SM' => 27,
        'TN' => 24,
        'TR' => 26,
        'UA' => 29,
        'VG' => 24,
        'XK' => 20,
    ];

    /** @var list<string> */
    private readonly array $detectors;

    /**
     * @param  list<string>|null  $detectors
     */
    public function __construct(?array $detectors = null)
    {
        $source = $detectors ?? self::DEFAULT_DETECTORS;
        $normalized = [];
        foreach ($source as $detector) {
            $name = strtolower(trim($detector));
            if ($name !== '' && ! in_array($name, $normalized, true)) {
                $normalized[] = $name;
            }
        }

        $this->detectors = $normalized;
    }

    public function name(): string
    {
        return 'pii';
    }

    public function isRemote(): bool
    {
        return false;
    }

    public function moderate(ModerationInput $input): ModerationResult
    {
        $startedAt = hrtime(true);

        if ($input->categories !== [] && ! in_array(ModerationCategory::Pii, $input->categories, true)) {
            return ModerationResult::clean();
        }

        $text = mb_check_encoding($input->text, 'UTF-8')
            ? $input->text
            : (string) mb_convert_encoding($input->text, 'UTF-8', 'UTF-8');

        if ($text === '') {
            return ModerationResult::clean();
        }

        $flags = [];
        /** @var list<array{0: int, 1: int}> $reservedForPhoneExclusion */
        $reservedForPhoneExclusion = [];

        if ($this->isEnabled('email')) {
            $spans = $this->detectEmails($text);
            if ($spans !== []) {
                $flags[] = new ModerationFlag(ModerationCategory::Pii, 1.0, $this->name(), 'email', $spans);
            }
        }

        if ($this->isEnabled('card')) {
            $spans = $this->detectCards($text);
            if ($spans !== []) {
                $flags[] = new ModerationFlag(ModerationCategory::Pii, 1.0, $this->name(), 'card', $spans);
                $reservedForPhoneExclusion = [...$reservedForPhoneExclusion, ...$spans];
            }
        }

        if ($this->isEnabled('iban')) {
            $spans = $this->detectIbans($text);
            if ($spans !== []) {
                $flags[] = new ModerationFlag(ModerationCategory::Pii, 1.0, $this->name(), 'iban', $spans);
                $reservedForPhoneExclusion = [...$reservedForPhoneExclusion, ...$spans];
            }
        }

        if ($this->isEnabled('uk_nino')) {
            $spans = $this->detectUkNinos($text);
            if ($spans !== []) {
                $flags[] = new ModerationFlag(ModerationCategory::Pii, 0.9, $this->name(), 'uk_nino', $spans);
            }
        }

        if ($this->isEnabled('us_ssn')) {
            $spans = $this->detectUsSsns($text);
            if ($spans !== []) {
                $flags[] = new ModerationFlag(ModerationCategory::Pii, 0.9, $this->name(), 'us_ssn', $spans);
                $reservedForPhoneExclusion = [...$reservedForPhoneExclusion, ...$spans];
            }
        }

        if ($this->isEnabled('ipv4')) {
            $spans = $this->detectIpv4($text);
            if ($spans !== []) {
                $flags[] = new ModerationFlag(ModerationCategory::Pii, 0.5, $this->name(), 'ipv4', $spans);
            }
        }

        if ($this->isEnabled('phone')) {
            $phoneDetection = $this->detectPhones($text, $input->locale, $reservedForPhoneExclusion);
            if ($phoneDetection['spans'] !== []) {
                $flags[] = new ModerationFlag(
                    ModerationCategory::Pii,
                    $phoneDetection['score'],
                    $this->name(),
                    'phone',
                    $phoneDetection['spans'],
                );
            }
        }

        $latencyMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        return new ModerationResult(flags: $flags, latencyMs: max(0, $latencyMs));
    }

    private function isEnabled(string $detector): bool
    {
        return in_array($detector, $this->detectors, true);
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private function detectEmails(string $text): array
    {
        $pattern = '/\b[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,63}\b/u';
        $matches = $this->matchAllWithOffsets($pattern, $text);
        $spans = [];
        $cursorByte = 0;
        $cursorChar = 0;

        foreach ($matches as [$value, $byteOffset]) {
            if (filter_var($value, FILTER_VALIDATE_EMAIL) !== false) {
                $spans[] = $this->byteToCodePointSpan($text, $byteOffset, $value, $cursorByte, $cursorChar);
            }
        }

        return $spans;
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private function detectCards(string $text): array
    {
        $pattern = '/(?<!\d)\d(?:[ \-]?\d){12,18}(?!\d)/u';
        $matches = $this->matchAllWithOffsets($pattern, $text);
        $spans = [];
        $cursorByte = 0;
        $cursorChar = 0;

        foreach ($matches as [$value, $byteOffset]) {
            $digits = preg_replace('/\D+/', '', $value) ?? '';
            if ($this->passesLuhn($digits)) {
                $spans[] = $this->byteToCodePointSpan($text, $byteOffset, $value, $cursorByte, $cursorChar);
            }
        }

        return $spans;
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private function detectIbans(string $text): array
    {
        $pattern = '/(?<![A-Za-z0-9])[A-Za-z]{2}\d{2}(?:[ ]?[A-Za-z0-9]{4}){2,7}(?:[ ]?[A-Za-z0-9]{1,4})?(?![A-Za-z0-9])/u';
        $matches = $this->matchAllWithOffsets($pattern, $text);
        $spans = [];
        $cursorByte = 0;
        $cursorChar = 0;

        foreach ($matches as [$value, $byteOffset]) {
            if ($this->isValidIban($value)) {
                $spans[] = $this->byteToCodePointSpan($text, $byteOffset, $value, $cursorByte, $cursorChar);
            }
        }

        return $spans;
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private function detectUkNinos(string $text): array
    {
        $pattern = '/(?<![A-Za-z0-9])(?!BG|GB|NK|KN|TN|NT|ZZ)[A-CEGHJ-PR-TW-Z][A-CEGHJ-NPR-TW-Z](?:[ ]?\d{2}){3}[ ]?[A-D](?![A-Za-z0-9])/iu';
        $matches = $this->matchAllWithOffsets($pattern, $text);
        $spans = [];
        $cursorByte = 0;
        $cursorChar = 0;

        foreach ($matches as [$value, $byteOffset]) {
            $spans[] = $this->byteToCodePointSpan($text, $byteOffset, $value, $cursorByte, $cursorChar);
        }

        return $spans;
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private function detectUsSsns(string $text): array
    {
        $pattern = '/(?<![\dA-Za-z])(?!000|666|9\d{2})\d{3}([ \-]?)(?!00)\d{2}\1(?!0000)\d{4}(?![\dA-Za-z])/u';
        $matches = $this->matchAllWithOffsets($pattern, $text);
        $spans = [];
        $cursorByte = 0;
        $cursorChar = 0;

        foreach ($matches as [$value, $byteOffset]) {
            $spans[] = $this->byteToCodePointSpan($text, $byteOffset, $value, $cursorByte, $cursorChar);
        }

        return $spans;
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private function detectIpv4(string $text): array
    {
        $pattern = '/(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}(?![\d.])/u';
        $matches = $this->matchAllWithOffsets($pattern, $text);
        $spans = [];
        $cursorByte = 0;
        $cursorChar = 0;

        foreach ($matches as [$value, $byteOffset]) {
            if (filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $spans[] = $this->byteToCodePointSpan($text, $byteOffset, $value, $cursorByte, $cursorChar);
            }
        }

        return $spans;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $excludedSpans
     * @return array{spans: list<array{0: int, 1: int}>, score: float}
     */
    private function detectPhones(string $text, ?string $locale, array $excludedSpans): array
    {
        $libPhoneSpans = $this->detectPhonesWithLibphonenumber($text, $locale, $excludedSpans);
        if ($libPhoneSpans !== null) {
            return [
                'spans' => $libPhoneSpans,
                'score' => 0.9,
            ];
        }

        $pattern = '/(?<!\w)(?:\+\d{9,15}|(?:\+?\d{1,3}[\s.\-]?)?(?:\(\d{1,5}\)[\s.\-]?|\d{1,5}[\s.\-])(?:\d[\s.\-]?){5,12}\d)(?!\w)/u';
        $matches = $this->matchAllWithOffsets($pattern, $text);
        $spans = [];
        $cursorByte = 0;
        $cursorChar = 0;

        foreach ($matches as [$value, $byteOffset]) {
            $digits = preg_replace('/\D+/', '', $value) ?? '';
            $digitCount = strlen($digits);
            if ($digitCount < 9 || $digitCount > 15) {
                continue;
            }

            $span = $this->byteToCodePointSpan($text, $byteOffset, $value, $cursorByte, $cursorChar);
            if ($this->overlapsAny($span, $excludedSpans)) {
                continue;
            }

            $spans[] = $span;
        }

        return [
            'spans' => $spans,
            'score' => 0.6,
        ];
    }

    /**
     * @param  list<array{0: int, 1: int}>  $excludedSpans
     * @return list<array{0: int, 1: int}>|null
     */
    private function detectPhonesWithLibphonenumber(string $text, ?string $locale, array $excludedSpans): ?array
    {
        $utilClass = 'libphonenumber\\PhoneNumberUtil';
        if (! class_exists($utilClass) || ! is_callable([$utilClass, 'getInstance'])) {
            return null;
        }

        $util = call_user_func([$utilClass, 'getInstance']);
        if (! is_object($util) || ! method_exists($util, 'findNumbers')) {
            return null;
        }

        $region = $this->regionFromLocale($locale);
        $matches = $util->findNumbers($text, $region);
        if (! is_iterable($matches)) {
            return [];
        }

        $spans = [];
        $cursorByte = 0;
        $cursorChar = 0;
        foreach ($matches as $match) {
            if (! is_object($match) || ! method_exists($match, 'start') || ! method_exists($match, 'rawString')) {
                continue;
            }

            $byteStart = $match->start();
            $raw = $match->rawString();
            if (! is_int($byteStart) || ! is_string($raw) || $raw === '') {
                continue;
            }

            $span = $this->byteToCodePointSpan($text, $byteStart, $raw, $cursorByte, $cursorChar);
            if (! $this->overlapsAny($span, $excludedSpans)) {
                $spans[] = $span;
            }
        }

        return $spans;
    }

    private function regionFromLocale(?string $locale): ?string
    {
        if ($locale === null || trim($locale) === '') {
            return null;
        }

        $normalized = str_replace('_', '-', trim($locale));
        $parts = explode('-', $normalized);
        if (count($parts) >= 2 && strlen($parts[1]) === 2 && ctype_alpha($parts[1])) {
            return strtoupper($parts[1]);
        }

        return null;
    }

    private function passesLuhn(string $digits): bool
    {
        $length = strlen($digits);
        if ($length < 13 || $length > 19 || ! ctype_digit($digits)) {
            return false;
        }

        $sum = 0;
        $double = false;

        for ($i = $length - 1; $i >= 0; $i--) {
            $digit = (int) $digits[$i];
            if ($double) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }

            $sum += $digit;
            $double = ! $double;
        }

        return $sum > 0 && ($sum % 10) === 0;
    }

    private function isValidIban(string $candidate): bool
    {
        $clean = strtoupper(str_replace(' ', '', trim($candidate)));
        $length = strlen($clean);
        if ($length < 15 || $length > 34) {
            return false;
        }

        $country = substr($clean, 0, 2);
        if (! isset(self::IBAN_LENGTHS[$country]) || self::IBAN_LENGTHS[$country] !== $length) {
            return false;
        }

        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]+\z/', $clean) !== 1) {
            return false;
        }

        $rearranged = substr($clean, 4).substr($clean, 0, 4);
        $remainder = 0;
        $rearrangedLength = strlen($rearranged);

        for ($i = 0; $i < $rearrangedLength; $i++) {
            $ch = $rearranged[$i];
            if (ctype_digit($ch)) {
                $remainder = ($remainder * 10 + (int) $ch) % 97;
            } else {
                $numeric = ord($ch) - 55;
                $remainder = ($remainder * 100 + $numeric) % 97;
            }
        }

        return $remainder === 1;
    }

    /**
     * @return list<array{0: string, 1: int}>
     */
    private function matchAllWithOffsets(string $pattern, string $text): array
    {
        $rawMatches = [];
        $count = preg_match_all($pattern, $text, $rawMatches, PREG_OFFSET_CAPTURE);
        if ($count === false || $count === 0) {
            return [];
        }

        $results = [];
        foreach ($rawMatches[0] as $entry) {
            $results[] = [$entry[0], $entry[1]];
        }

        return $results;
    }

    /**
     * Convert a UTF-8 byte offset and matched substring into a code-point [start, length] span
     * using a monotonic cursor so scanning all matches runs in O(N).
     *
     * @return array{0: int, 1: int}
     */
    private function byteToCodePointSpan(
        string $text,
        int $byteOffset,
        string $matched,
        int &$cursorByte = 0,
        int &$cursorChar = 0,
    ): array {
        if ($byteOffset < $cursorByte) {
            $cursorByte = 0;
            $cursorChar = 0;
        }

        if ($byteOffset > $cursorByte) {
            $cursorChar += mb_strlen(substr($text, $cursorByte, $byteOffset - $cursorByte), 'UTF-8');
            $cursorByte = $byteOffset;
        }

        $length = mb_strlen($matched, 'UTF-8');

        return [$cursorChar, $length];
    }

    /**
     * @param  array{0: int, 1: int}  $candidate
     * @param  list<array{0: int, 1: int}>  $existing
     */
    private function overlapsAny(array $candidate, array $existing): bool
    {
        $candStart = $candidate[0];
        $candEnd = $candStart + $candidate[1];

        foreach ($existing as $span) {
            $spanStart = $span[0];
            $spanEnd = $spanStart + $span[1];

            if ($candStart < $spanEnd && $spanStart < $candEnd) {
                return true;
            }
        }

        return false;
    }
}
