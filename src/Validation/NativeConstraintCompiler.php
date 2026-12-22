<?php

declare(strict_types=1);

namespace Eidos\Forms\Validation;

use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\ProvidesNativeConstraints;
use Eidos\Forms\Engine\Dates;
use Eidos\Forms\Engine\PortableRegex;
use Eidos\Forms\Exceptions\InvalidConditionException;
use Eidos\Forms\Logic\NativeConstraintMode;
use Illuminate\Validation\Rules\Email;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Rules\RequiredIf;
use ReflectionObject;

/**
 * Compiles Laravel validation rules into HTML constraint attributes (E10 §6).
 * Precedence: explicit field config > ProvidesNativeConstraints > rule mapping > name heuristics.
 * `except` removes keys last.
 */
final class NativeConstraintCompiler
{
    private const UUID_PATTERN = '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$';

    private const ULID_PATTERN = '^[0-7][0-9A-HJKMNP-TV-Z]{25}$';

    /** @var array<string, string> */
    private const AUTOCOMPLETE_HEURISTICS = [
        'email' => 'email',
        'first_name' => 'given-name',
        'given_name' => 'given-name',
        'last_name' => 'family-name',
        'family_name' => 'family-name',
        'surname' => 'family-name',
        'name' => 'name',
        'full_name' => 'name',
        'phone' => 'tel',
        'tel' => 'tel',
        'mobile' => 'tel',
        'postcode' => 'postal-code',
        'postal_code' => 'postal-code',
        'zip' => 'postal-code',
        'zip_code' => 'postal-code',
        'address_line_1' => 'address-line1',
        'line_1' => 'address-line1',
        'street' => 'address-line1',
        'address_line_2' => 'address-line2',
        'line_2' => 'address-line2',
        'city' => 'address-level2',
        'town' => 'address-level2',
        'county' => 'address-level1',
        'state' => 'address-level1',
        'region' => 'address-level1',
        'country' => 'country',
        'company' => 'organization',
        'organization' => 'organization',
        'organisation' => 'organization',
        'username' => 'username',
        'otp' => 'one-time-code',
        'one_time_code' => 'one-time-code',
        'dob' => 'bday',
        'birthday' => 'bday',
        'date_of_birth' => 'bday',
    ];

    /**
     * Compile HTML constraint hints for a field.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, string|int|float|bool>  $explicit  Explicit field attributes (`type`, `autocomplete`, `maxlength`, `enterkeyhint`, etc.).
     * @param  list<string>  $except  Attribute names to strip last.
     * @return array<string, string|int|float|bool>
     */
    public function compile(
        FieldContract $field,
        array $state = [],
        NativeConstraintMode $mode = NativeConstraintMode::Hints,
        bool $autocompleteHeuristics = true,
        string $timezone = 'UTC',
        ?int $nowMs = null,
        array $explicit = [],
        array $except = [],
        bool $hasDynamicRequired = false,
        bool $isMultipleFile = false,
    ): array {
        if ($mode === NativeConstraintMode::Off) {
            $minimal = [];
            foreach (['type', 'autocomplete', 'enterkeyhint'] as $key) {
                if (array_key_exists($key, $explicit)) {
                    $minimal[$key] = $explicit[$key];
                }
            }

            foreach ($except as $removed) {
                unset($minimal[$removed]);
            }

            return $minimal;
        }

        $effectiveNowMs = $nowMs ?? (int) round(microtime(true) * 1000.0);
        $component = $field->getComponent();
        $rules = $field->getRules($state);

        $isStringContext = in_array($component, ['text', 'textarea', 'password'], true);
        $isNumericContext = $component === 'number';
        $isDateContext = in_array($component, ['date', 'datetime'], true);
        $isFileContext = $component === 'file';
        $isPasswordContext = $component === 'password';
        $isConfirmed = false;
        $hasFileArrayRule = false;
        $acceptParts = [];

        foreach ($rules as $rule) {
            if (! is_string($rule)) {
                continue;
            }
            $name = strtolower(explode(':', $rule, 2)[0]);
            if ($name === 'string') {
                $isStringContext = true;
            } elseif ($name === 'numeric' || $name === 'integer') {
                $isNumericContext = true;
            } elseif ($name === 'confirmed') {
                $isConfirmed = true;
            } elseif ($name === 'array') {
                $hasFileArrayRule = true;
            }
        }

        /** @var array<string, string|int|float|bool> $fromRules */
        $fromRules = [];
        /** @var array<string, string|int|float|bool> $fromContracts */
        $fromContracts = [];

        foreach ($rules as $rule) {
            if ($rule instanceof ProvidesNativeConstraints) {
                foreach ($rule->nativeConstraints($field) as $k => $v) {
                    $fromContracts[$k] = $v;
                }

                continue;
            }

            if ($rule instanceof RequiredIf) {
                if ($rule->condition === true && ! $hasDynamicRequired) {
                    $fromRules['required'] = true;
                }

                continue;
            }

            if ($rule instanceof Email && $component === 'text' && ! isset($explicit['type'])) {
                $fromRules['type'] = 'email';
                $fromRules['inputmode'] = 'email';
                $fromRules['spellcheck'] = false;
                $fromRules['autocomplete'] ??= 'email';

                continue;
            }

            if ($rule instanceof Password && $isPasswordContext) {
                $applied = $this->extractPasswordMinLength($rule);
                if ($applied !== null) {
                    $fromRules['minlength'] = $applied;
                }

                continue;
            }

            if ($rule instanceof File && $isFileContext) {
                $this->applyFileRuleObject($rule, $fromRules, $acceptParts);

                continue;
            }

            if (! is_string($rule)) {
                continue;
            }

            $parts = explode(':', $rule, 2);
            $name = strtolower(trim($parts[0]));
            $param = isset($parts[1]) ? trim($parts[1]) : '';

            $this->applyStringRule(
                name: $name,
                param: $param,
                component: $component,
                hasDynamicRequired: $hasDynamicRequired,
                isStringContext: $isStringContext,
                isNumericContext: $isNumericContext,
                isDateContext: $isDateContext,
                isFileContext: $isFileContext,
                isMultipleFile: $isMultipleFile,
                hasFileArrayRule: $hasFileArrayRule,
                hasExplicitType: isset($explicit['type']),
                timezone: $timezone,
                nowMs: $effectiveNowMs,
                attrs: $fromRules,
                acceptParts: $acceptParts,
            );
        }

        if ($acceptParts !== [] && $isFileContext) {
            $fromRules['accept'] = implode(',', array_values(array_unique($acceptParts)));
        }

        if ($isPasswordContext && ! isset($fromRules['autocomplete'])) {
            $fromRules['autocomplete'] = $isConfirmed ? 'new-password' : 'current-password';
        }

        // Layer 4: name heuristics (lowest precedence).
        $fromHeuristics = [];
        if ($autocompleteHeuristics) {
            $guess = $this->guessAutocomplete($field->getPath());
            if ($guess !== null) {
                $fromHeuristics['autocomplete'] = $guess;
            }
        }

        // Precedence: explicit > ProvidesNativeConstraints > rule mapping > heuristics.
        $merged = array_merge($fromHeuristics, $fromRules, $fromContracts, $explicit);

        if ($hasDynamicRequired) {
            unset($merged['required']);
        }

        foreach ($except as $removed) {
            unset($merged[$removed]);
        }

        ksort($merged);

        return $merged;
    }

    /**
     * @param  array<string, string|int|float|bool>  $attrs
     * @param  list<string>  $acceptParts
     */
    private function applyStringRule(
        string $name,
        string $param,
        string $component,
        bool $hasDynamicRequired,
        bool $isStringContext,
        bool $isNumericContext,
        bool $isDateContext,
        bool $isFileContext,
        bool $isMultipleFile,
        bool $hasFileArrayRule,
        bool $hasExplicitType,
        string $timezone,
        int $nowMs,
        array &$attrs,
        array &$acceptParts,
    ): void {
        switch ($name) {
            case 'required':
            case 'accepted':
                if (! $hasDynamicRequired) {
                    $attrs['required'] = true;
                }

                return;

            case 'integer':
                $attrs['step'] ??= 1;
                $attrs['inputmode'] = 'numeric';

                return;

            case 'numeric':
                $attrs['step'] ??= 'any';
                $attrs['inputmode'] = 'decimal';

                return;

            case 'decimal':
                $decArgs = array_values(array_filter(explode(',', $param), static fn (string $s): bool => $s !== ''));
                $maxDec = 0;
                foreach ($decArgs as $arg) {
                    if (ctype_digit($arg)) {
                        $maxDec = max($maxDec, (int) $arg);
                    }
                }
                $attrs['step'] = $maxDec > 0 ? (float) (10 ** (-$maxDec)) : 1;
                $attrs['inputmode'] = 'decimal';

                return;

            case 'min':
                if (! is_numeric($param)) {
                    return;
                }
                if ($isNumericContext) {
                    $attrs['min'] = $this->parseNumber($param);
                } elseif ($isStringContext) {
                    $attrs['minlength'] = (int) $param;
                }

                return;

            case 'max':
                if (! is_numeric($param)) {
                    return;
                }
                if ($isFileContext && $hasFileArrayRule && $isMultipleFile) {
                    $attrs['maxFiles'] = (int) $param;
                } elseif ($isFileContext) {
                    $attrs['maxFileSizeKb'] = (int) $param;
                } elseif ($isNumericContext) {
                    $attrs['max'] = $this->parseNumber($param);
                } elseif ($isStringContext) {
                    $attrs['maxlength'] = (int) $param;
                }

                return;

            case 'between':
                $bounds = explode(',', $param);
                if (count($bounds) !== 2 || ! is_numeric($bounds[0]) || ! is_numeric($bounds[1])) {
                    return;
                }
                if ($isNumericContext) {
                    $attrs['min'] = $this->parseNumber($bounds[0]);
                    $attrs['max'] = $this->parseNumber($bounds[1]);
                } elseif ($isStringContext) {
                    $attrs['minlength'] = (int) $bounds[0];
                    $attrs['maxlength'] = (int) $bounds[1];
                }

                return;

            case 'size':
                if (! is_numeric($param)) {
                    return;
                }
                if ($isNumericContext) {
                    $val = $this->parseNumber($param);
                    $attrs['min'] = $val;
                    $attrs['max'] = $val;
                } elseif ($isStringContext) {
                    $len = (int) $param;
                    $attrs['minlength'] = $len;
                    $attrs['maxlength'] = $len;
                }

                return;

            case 'digits':
                if (ctype_digit($param)) {
                    $n = (int) $param;
                    $attrs['inputmode'] = 'numeric';
                    $attrs['pattern'] = "[0-9]{{$n}}";
                    $attrs['minlength'] = $n;
                    $attrs['maxlength'] = $n;
                }

                return;

            case 'digits_between':
                $bounds = explode(',', $param);
                if (count($bounds) === 2 && ctype_digit($bounds[0]) && ctype_digit($bounds[1])) {
                    $a = (int) $bounds[0];
                    $b = (int) $bounds[1];
                    $attrs['inputmode'] = 'numeric';
                    $attrs['pattern'] = "[0-9]{{$a},{$b}}";
                    $attrs['minlength'] = $a;
                    $attrs['maxlength'] = $b;
                }

                return;

            case 'email':
                if ($component === 'text' && ! $hasExplicitType) {
                    $attrs['type'] = 'email';
                    $attrs['inputmode'] = 'email';
                    $attrs['spellcheck'] = false;
                    $attrs['autocomplete'] ??= 'email';
                }

                return;

            case 'url':
            case 'active_url':
                if ($component === 'text' && ! $hasExplicitType) {
                    $attrs['type'] = 'url';
                    $attrs['inputmode'] = 'url';
                }

                return;

            case 'alpha':
                $attrs['pattern'] = strtolower($param) === 'ascii' ? '[a-zA-Z]+' : '[\p{L}\p{M}]+';

                return;

            case 'alpha_num':
                $attrs['pattern'] = strtolower($param) === 'ascii' ? '[a-zA-Z0-9]+' : '[\p{L}\p{M}\p{N}]+';

                return;

            case 'alpha_dash':
                $attrs['pattern'] = strtolower($param) === 'ascii' ? '[a-zA-Z0-9_\-]+' : '[\p{L}\p{M}\p{N}_\-]+';

                return;

            case 'regex':
                $compiled = $this->compileAnchoredRegexPattern($param);
                if ($compiled !== null) {
                    $attrs['pattern'] = $compiled;
                }

                return;

            case 'uuid':
                $attrs['pattern'] = self::UUID_PATTERN;
                $attrs['maxlength'] = 36;
                $attrs['spellcheck'] = false;

                return;

            case 'ulid':
                $attrs['pattern'] = self::ULID_PATTERN;
                $attrs['maxlength'] = 26;
                $attrs['spellcheck'] = false;

                return;

            case 'after':
                if ($isDateContext) {
                    $date = $this->resolveDateRuleOperand($param, $timezone, $nowMs, +1);
                    if ($date !== null) {
                        $attrs['min'] = $date;
                    }
                }

                return;

            case 'after_or_equal':
                if ($isDateContext) {
                    $date = $this->resolveDateRuleOperand($param, $timezone, $nowMs, 0);
                    if ($date !== null) {
                        $attrs['min'] = $date;
                    }
                }

                return;

            case 'before':
                if ($isDateContext) {
                    $date = $this->resolveDateRuleOperand($param, $timezone, $nowMs, -1);
                    if ($date !== null) {
                        $attrs['max'] = $date;
                    }
                }

                return;

            case 'before_or_equal':
                if ($isDateContext) {
                    $date = $this->resolveDateRuleOperand($param, $timezone, $nowMs, 0);
                    if ($date !== null) {
                        $attrs['max'] = $date;
                    }
                }

                return;

            case 'mimes':
            case 'extensions':
                if ($isFileContext && $param !== '') {
                    foreach (explode(',', $param) as $ext) {
                        $cleaned = ltrim(strtolower(trim($ext)), '.');
                        if ($cleaned !== '') {
                            $acceptParts[] = '.'.$cleaned;
                        }
                    }
                }

                return;

            case 'mimetypes':
                if ($isFileContext && $param !== '') {
                    foreach (explode(',', $param) as $mime) {
                        $cleaned = trim($mime);
                        if ($cleaned !== '') {
                            $acceptParts[] = $cleaned;
                        }
                    }
                }

                return;

            case 'image':
                if ($isFileContext) {
                    $acceptParts[] = 'image/*';
                }

                return;
        }
    }

    private function compileAnchoredRegexPattern(string $rawRule): ?string
    {
        if (preg_match('/^\/(.*)\/([a-zA-Z]*)\z/s', $rawRule, $m) !== 1) {
            return null;
        }

        $body = $m[1];
        $flags = $m[2];

        // Only allow empty or 'u' flag per E10 §6.
        if ($flags !== '' && $flags !== 'u') {
            return null;
        }

        // Must be fully anchored with ^...$ (and not unescaped alternation escaping the anchor).
        if (! str_starts_with($body, '^') || ! str_ends_with($body, '$')) {
            return null;
        }

        $inner = substr($body, 1, -1);
        if ($inner === '' || $this->hasTopLevelAlternation($inner)) {
            return null;
        }

        try {
            return PortableRegex::compile($inner);
        } catch (InvalidConditionException) {
            return null;
        }
    }

    private function hasTopLevelAlternation(string $pattern): bool
    {
        $depth = 0;
        $inClass = false;
        $escaped = false;
        $len = strlen($pattern);

        for ($i = 0; $i < $len; $i++) {
            $ch = $pattern[$i];
            if ($escaped) {
                $escaped = false;

                continue;
            }
            if ($ch === '\\') {
                $escaped = true;

                continue;
            }
            if ($inClass) {
                if ($ch === ']') {
                    $inClass = false;
                }

                continue;
            }
            if ($ch === '[') {
                $inClass = true;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($ch === '|' && $depth === 0) {
                return true;
            }
        }

        return false;
    }

    private function resolveDateRuleOperand(string $param, string $timezone, int $nowMs, int $dayDelta): ?string
    {
        $lower = strtolower(trim($param));
        $baseDays = null;

        if ($lower === 'today') {
            $baseDays = Dates::epochMsToLocalDays($nowMs, $timezone);
        } elseif ($lower === 'tomorrow') {
            $baseDays = Dates::epochMsToLocalDays($nowMs, $timezone) + 1;
        } elseif ($lower === 'yesterday') {
            $baseDays = Dates::epochMsToLocalDays($nowMs, $timezone) - 1;
        } else {
            $parsed = Dates::parse($param, $timezone, $nowMs);
            if ($parsed !== null && $parsed['kind'] === 'date') {
                $baseDays = $parsed['days'];
            }
        }

        if ($baseDays === null) {
            return null;
        }

        return Dates::formatDateFromDays($baseDays + $dayDelta);
    }

    private function guessAutocomplete(string $path): ?string
    {
        $segments = explode('.', $path);
        $last = strtolower($segments[count($segments) - 1]);
        $token = self::AUTOCOMPLETE_HEURISTICS[$last] ?? null;
        if ($token === null) {
            return null;
        }

        $section = null;
        foreach (array_slice($segments, 0, -1) as $segment) {
            $lowerSeg = strtolower($segment);
            if ($lowerSeg === 'billing' || $lowerSeg === 'shipping') {
                $section = $lowerSeg;
            }
        }

        return $section !== null ? "{$section} {$token}" : $token;
    }

    private function extractPasswordMinLength(Password $rule): ?int
    {
        $ref = new ReflectionObject($rule);
        if (! $ref->hasProperty('min')) {
            return null;
        }
        $prop = $ref->getProperty('min');
        $min = $prop->getValue($rule);

        return is_int($min) && $min > 0 ? $min : null;
    }

    /**
     * @param  array<string, string|int|float|bool>  $attrs
     * @param  list<string>  $acceptParts
     */
    private function applyFileRuleObject(File $rule, array &$attrs, array &$acceptParts): void
    {
        $ref = new ReflectionObject($rule);

        if ($ref->hasProperty('allowedExtensions')) {
            $exts = $ref->getProperty('allowedExtensions')->getValue($rule);
            if (is_array($exts)) {
                foreach ($exts as $ext) {
                    if (is_string($ext) && $ext !== '') {
                        $acceptParts[] = '.'.ltrim(strtolower($ext), '.');
                    }
                }
            }
        }

        if ($ref->hasProperty('allowedMimetypes')) {
            $mimes = $ref->getProperty('allowedMimetypes')->getValue($rule);
            if (is_array($mimes)) {
                foreach ($mimes as $mime) {
                    if (is_string($mime) && $mime !== '') {
                        $trimmed = trim($mime);
                        if ($trimmed === '') {
                            continue;
                        }

                        $acceptParts[] = str_contains($trimmed, '/')
                            ? $trimmed
                            : '.'.ltrim(strtolower($trimmed), '.');
                    }
                }
            }
        }

        if ($ref->hasProperty('maximumFileSize')) {
            $maxKb = $ref->getProperty('maximumFileSize')->getValue($rule);
            if (is_int($maxKb) && $maxKb > 0) {
                $attrs['maxFileSizeKb'] = $maxKb;
            }
        }
    }

    private function parseNumber(string $value): int|float
    {
        return str_contains($value, '.') ? (float) $value : (int) $value;
    }
}
