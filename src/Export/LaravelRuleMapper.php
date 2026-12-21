<?php

declare(strict_types=1);

namespace Eidos\Forms\Export;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Validation\Rule as LegacyRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rules\Enum as EnumRule;
use Illuminate\Validation\Rules\In as InRule;
use Illuminate\Validation\Rules\RequiredIf;
use ReflectionClass;
use Stringable;

/**
 * @phpstan-type RuleMapperState array{
 *     required: bool,
 *     conditionallyRequired: bool,
 *     nullable: bool,
 *     hasCustomRules: bool,
 *     types: list<string>,
 *     format: string|null,
 *     pattern: string|null,
 *     enum: list<string|int>|null,
 *     min: int|float|null,
 *     max: int|float|null,
 *     gt: int|float|null,
 *     lt: int|float|null,
 *     multipleOf: int|float|null,
 *     uniqueItems: bool,
 *     explicitDateFormat: bool,
 *     rawInValues: list<string>|null,
 * }
 */
final class LaravelRuleMapper
{
    public const MAX_REGEX_LENGTH = 256;

    /** @var list<string> */
    private const SYMMETRIC_DELIMITERS = ['/', '#', '~', '%', '!', '@', ';', ',', '`', '|'];

    /** @var list<string> */
    private const PCRE_ONLY_ESCAPES = [
        'A', 'Z', 'z', 'G', 'K', 'Q', 'E', 'X', 'R', 'h', 'H', 'v',
        'p', 'P', 'g', 'k', 'C', 'N', 'O', 'o',
    ];

    /** @var list<string> */
    private const PCRE_ONLY_CHAR_CLASS_ESCAPES = [
        'p', 'P', 'h', 'H', 'v', 'Q', 'E', 'R', 'X', 'o',
    ];

    /**
     * Map a list of Laravel validation rules onto Draft 2020-12 JSON Schema keywords.
     *
     * @param  list<mixed>  $rules
     * @return array{
     *     schema: array<string, mixed>,
     *     required: bool,
     *     conditionallyRequired: bool,
     *     nullable: bool,
     *     types: list<string>,
     *     hasCustomRules: bool,
     * }
     */
    public function map(array $rules, ?string $expectedType = null): array
    {
        $state = [
            'required' => false,
            'conditionallyRequired' => false,
            'nullable' => false,
            'hasCustomRules' => false,
            'types' => [],
            'format' => null,
            'pattern' => null,
            'enum' => null,
            'min' => null,
            'max' => null,
            'gt' => null,
            'lt' => null,
            'multipleOf' => null,
            'uniqueItems' => false,
            'explicitDateFormat' => false,
            'rawInValues' => null,
        ];

        foreach ($rules as $rule) {
            if (is_string($rule)) {
                $this->applyStringRule($rule, $state);

                continue;
            }

            if ($rule instanceof InRule) {
                $this->applyInRuleObject($rule, $state);

                continue;
            }

            if ($rule instanceof EnumRule) {
                $this->applyEnumRuleObject($rule, $state);

                continue;
            }

            if ($rule instanceof RequiredIf) {
                $state['conditionallyRequired'] = true;

                continue;
            }

            if ($rule instanceof Closure || $rule instanceof ValidationRule || $rule instanceof LegacyRule) {
                $state['hasCustomRules'] = true;

                continue;
            }

            if ($rule instanceof Stringable) {
                $asString = trim((string) $rule);
                if ($asString !== '') {
                    $this->applyStringRule($asString, $state);
                } else {
                    $state['hasCustomRules'] = true;
                }

                continue;
            }

            $state['hasCustomRules'] = true;
        }

        $effectiveType = $this->resolveEffectiveType($expectedType, $state['types']);
        $schema = $this->buildSchema($effectiveType, $state);

        return [
            'schema' => $schema,
            'required' => $state['required'],
            'conditionallyRequired' => $state['conditionallyRequired'],
            'nullable' => $state['nullable'],
            'types' => $state['types'],
            'hasCustomRules' => $state['hasCustomRules'],
        ];
    }

    /**
     * Translate a PCRE pattern (delimited or raw) into a safe ECMA-262 regex string for JSON Schema.
     * Returns null when the pattern exceeds MAX_REGEX_LENGTH, uses incompatible modifiers,
     * contains PCRE-only constructs (lookbehinds, recursion, atomic groups, possessive quantifiers, etc.),
     * or fails syntax compilation.
     */
    public function translateRegexToEcma262(string $pcrePattern): ?string
    {
        if ($pcrePattern === '') {
            return null;
        }

        $parsed = $this->parseDelimitedPattern($pcrePattern);
        if ($parsed !== null) {
            return $this->translateParsedRegex($pcrePattern, $parsed);
        }

        if (strlen($pcrePattern) > self::MAX_REGEX_LENGTH || ! $this->isSafeEcma262Body($pcrePattern)) {
            return null;
        }

        if (! $this->isValidRawPattern($pcrePattern)) {
            return null;
        }

        return $pcrePattern;
    }

    /**
     * @param  array{body: string, modifiers: string}  $parsed
     */
    private function translateParsedRegex(string $pcrePattern, array $parsed): ?string
    {
        if ($parsed['modifiers'] !== '' && $parsed['modifiers'] !== 'u') {
            return null;
        }

        $body = $parsed['body'];
        if ($body === '' || strlen($body) > self::MAX_REGEX_LENGTH) {
            return null;
        }

        if (! $this->isSafeEcma262Body($body)) {
            return null;
        }

        if (@preg_match($pcrePattern, '') === false) {
            return null;
        }

        return $body;
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function applyStringRule(string $rule, array &$state): void
    {
        $trimmed = trim($rule);
        if ($trimmed === '') {
            return;
        }

        $parts = explode(':', $trimmed, 2);
        $name = strtolower(trim($parts[0]));
        $param = $parts[1] ?? null;

        match ($name) {
            'required' => $state['required'] = true,
            'required_if',
            'required_if_accepted',
            'required_if_declined',
            'required_unless',
            'required_with',
            'required_with_all',
            'required_without',
            'required_without_all',
            'accepted_if',
            'declined_if' => $state['conditionallyRequired'] = true,
            'accepted', 'declined' => $this->markRequiredCustom($state),
            'nullable' => $state['nullable'] = true,
            'bail', 'sometimes', 'present', 'filled' => null,
            'string', 'json' => $this->addType($state, 'string'),
            'integer', 'int' => $this->addType($state, 'integer'),
            'numeric' => $this->addType($state, 'number'),
            'decimal' => $this->applyDecimalRule($state),
            'boolean', 'bool' => $this->addType($state, 'boolean'),
            'array', 'list' => $this->addType($state, 'array'),
            'distinct' => $this->applyDistinctRule($state),
            'email' => $this->applyFormatRule($state, 'email'),
            'url', 'active_url' => $this->applyFormatRule($state, 'uri'),
            'uuid' => $this->applyFormatRule($state, 'uuid'),
            'ipv4' => $this->applyFormatRule($state, 'ipv4'),
            'ipv6' => $this->applyFormatRule($state, 'ipv6'),
            'ip' => $this->addType($state, 'string'),
            'ulid' => $this->applyUlidRule($state),
            'date' => $this->applyDateRule($state),
            'date_format' => $this->applyDateFormatRule($param, $state),
            'min' => $this->applyNumericBound($param, $state, 'min'),
            'max' => $this->applyNumericBound($param, $state, 'max'),
            'gte' => $this->applyFieldOrNumericBound($param, $state, 'min'),
            'lte' => $this->applyFieldOrNumericBound($param, $state, 'max'),
            'gt' => $this->applyFieldOrNumericBound($param, $state, 'gt'),
            'lt' => $this->applyFieldOrNumericBound($param, $state, 'lt'),
            'size' => $this->applySizeRule($param, $state),
            'between' => $this->applyBetweenRule($param, $state),
            'multiple_of' => $this->applyMultipleOfRule($param, $state),
            'regex' => $this->applyRegexRule($param, $state),
            'digits' => $this->applyDigitsRule($param, $state),
            'digits_between' => $this->applyDigitsBetweenRule($param, $state),
            'alpha' => $this->applyAsciiPatternRule($param, '^[A-Za-z]+$', $state),
            'alpha_num' => $this->applyAsciiPatternRule($param, '^[A-Za-z0-9]+$', $state),
            'alpha_dash' => $this->applyAsciiPatternRule($param, '^[A-Za-z0-9_-]+$', $state),
            'ascii' => $this->applyAsciiOnlyRule($state),
            'in' => $this->applyRawInRule($param, $state),
            default => $state['hasCustomRules'] = true,
        };
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function markRequiredCustom(array &$state): void
    {
        $state['required'] = true;
        $state['hasCustomRules'] = true;
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function addType(array &$state, string $type): void
    {
        if (! in_array($type, $state['types'], true)) {
            $state['types'][] = $type;
        }
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function applyDecimalRule(array &$state): void
    {
        $this->addType($state, 'number');
        $state['hasCustomRules'] = true;
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function applyDistinctRule(array &$state): void
    {
        $this->addType($state, 'array');
        $state['uniqueItems'] = true;
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function applyFormatRule(array &$state, string $format): void
    {
        $this->addType($state, 'string');
        $state['format'] = $format;
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function applyUlidRule(array &$state): void
    {
        $this->addType($state, 'string');
        $this->setPattern($state, '^[0-7][0-9A-HJKMNP-TV-Z]{25}$');
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function applyDateRule(array &$state): void
    {
        $this->addType($state, 'string');
        if (! $state['explicitDateFormat'] && $state['format'] === null) {
            $state['format'] = 'date';
        }
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function applyDateFormatRule(?string $param, array &$state): void
    {
        $this->addType($state, 'string');
        $state['explicitDateFormat'] = true;

        $format = $param !== null ? trim($param) : '';
        if ($format === 'Y-m-d') {
            $state['format'] = 'date';

            return;
        }

        if ($format === 'H:i:s') {
            $state['format'] = 'time';

            return;
        }

        if ($format === 'H:i') {
            $state['format'] = null;
            $this->setPattern($state, '^\d{2}:\d{2}$');

            return;
        }

        if ($format === 'Y-m-d\TH:i') {
            $state['format'] = null;
            $this->setPattern($state, '^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$');

            return;
        }

        if (in_array($format, [DateTimeInterface::ATOM, 'c', 'Y-m-d\TH:i:sP', 'Y-m-d\TH:i:sp', 'Y-m-d\TH:i:s\Z'], true)) {
            $state['format'] = 'date-time';

            return;
        }

        $state['format'] = null;
        $state['hasCustomRules'] = true;
    }

    /**
     * @param  RuleMapperState  $state
     * @param  'min'|'max'|'gt'|'lt'  $bound
     */
    private function applyNumericBound(?string $param, array &$state, string $bound): void
    {
        if ($param === null || ! is_numeric(trim($param))) {
            $state['hasCustomRules'] = true;

            return;
        }

        $value = $this->parseNumber(trim($param));
        $current = $state[$bound];

        if ($current === null) {
            $state[$bound] = $value;

            return;
        }

        $state[$bound] = in_array($bound, ['min', 'gt'], true)
            ? max($current, $value)
            : min($current, $value);
    }

    /**
     * @param  RuleMapperState  $state
     * @param  'min'|'max'|'gt'|'lt'  $bound
     */
    private function applyFieldOrNumericBound(?string $param, array &$state, string $bound): void
    {
        if ($param === null || ! is_numeric(trim($param))) {
            $state['hasCustomRules'] = true;

            return;
        }

        $this->applyNumericBound($param, $state, $bound);
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function applySizeRule(?string $param, array &$state): void
    {
        if ($param === null || ! is_numeric(trim($param))) {
            $state['hasCustomRules'] = true;

            return;
        }

        $this->applyNumericBound($param, $state, 'min');
        $this->applyNumericBound($param, $state, 'max');
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function applyBetweenRule(?string $param, array &$state): void
    {
        if ($param === null) {
            $state['hasCustomRules'] = true;

            return;
        }

        $bounds = array_map('trim', explode(',', $param));
        if (count($bounds) !== 2 || ! is_numeric($bounds[0]) || ! is_numeric($bounds[1])) {
            $state['hasCustomRules'] = true;

            return;
        }

        $this->applyNumericBound($bounds[0], $state, 'min');
        $this->applyNumericBound($bounds[1], $state, 'max');
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function applyMultipleOfRule(?string $param, array &$state): void
    {
        if ($param === null || ! is_numeric(trim($param))) {
            $state['hasCustomRules'] = true;

            return;
        }

        $value = $this->parseNumber(trim($param));
        if ($value <= 0) {
            $state['hasCustomRules'] = true;

            return;
        }

        $state['multipleOf'] = $value;
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function applyRegexRule(?string $param, array &$state): void
    {
        $this->addType($state, 'string');

        if ($param === null || $param === '') {
            $state['hasCustomRules'] = true;

            return;
        }

        $parsed = $this->parseDelimitedPattern($param);
        if ($parsed === null) {
            $state['hasCustomRules'] = true;

            return;
        }

        $ecma = $this->translateParsedRegex($param, $parsed);
        if ($ecma === null) {
            $state['hasCustomRules'] = true;

            return;
        }

        $this->setPattern($state, $ecma);
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function applyDigitsRule(?string $param, array &$state): void
    {
        $trimmed = $param !== null ? trim($param) : '';
        if (preg_match('/^\d+$/', $trimmed) !== 1) {
            $state['hasCustomRules'] = true;

            return;
        }

        $this->setPattern($state, '^\d{'.$trimmed.'}$');
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function applyDigitsBetweenRule(?string $param, array &$state): void
    {
        if ($param === null) {
            $state['hasCustomRules'] = true;

            return;
        }

        $bounds = array_map('trim', explode(',', $param));
        if (
            count($bounds) !== 2
            || preg_match('/^\d+$/', $bounds[0]) !== 1
            || preg_match('/^\d+$/', $bounds[1]) !== 1
            || (int) $bounds[1] < (int) $bounds[0]
        ) {
            $state['hasCustomRules'] = true;

            return;
        }

        $this->setPattern($state, '^\d{'.$bounds[0].','.$bounds[1].'}$');
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function applyAsciiPatternRule(?string $param, string $pattern, array &$state): void
    {
        $this->addType($state, 'string');

        if ($param !== null && strtolower(trim($param)) === 'ascii') {
            $this->setPattern($state, $pattern);

            return;
        }

        $state['hasCustomRules'] = true;
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function applyAsciiOnlyRule(array &$state): void
    {
        $this->addType($state, 'string');
        $this->setPattern($state, '^[\x00-\x7F]*$');
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function applyRawInRule(?string $param, array &$state): void
    {
        if ($param === null || $param === '') {
            $state['hasCustomRules'] = true;

            return;
        }

        $parsed = str_getcsv($param, ',', '"', '');
        $values = [];
        foreach ($parsed as $item) {
            if (is_string($item)) {
                $values[] = $item;
            }
        }

        if ($values === []) {
            $state['hasCustomRules'] = true;

            return;
        }

        $state['rawInValues'] = $state['rawInValues'] === null
            ? $values
            : array_values(array_intersect($state['rawInValues'], $values));
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function applyInRuleObject(InRule $rule, array &$state): void
    {
        $rawValues = $this->readProperty($rule, 'values');
        if (! is_array($rawValues)) {
            $this->applyRawInRule(substr((string) $rule, 3), $state);

            return;
        }

        $values = [];
        foreach ($rawValues as $value) {
            if ($value instanceof BackedEnum) {
                $values[] = $value->value;

                continue;
            }

            if (is_string($value) || is_int($value)) {
                $values[] = $value;
            } else {
                $state['hasCustomRules'] = true;
            }
        }

        if ($values !== []) {
            $this->mergeEnumValues($state, $this->dedupeValues($values));
        }
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function applyEnumRuleObject(EnumRule $rule, array &$state): void
    {
        $enumClass = $this->readProperty($rule, 'type');
        if (! is_string($enumClass) || ! enum_exists($enumClass) || ! is_subclass_of($enumClass, BackedEnum::class)) {
            $state['hasCustomRules'] = true;

            return;
        }

        $only = $this->readProperty($rule, 'only');
        $except = $this->readProperty($rule, 'except');

        if (is_array($only) && $only !== []) {
            $cases = $only;
            $hasOnly = true;
        } else {
            $cases = $enumClass::cases();
            $hasOnly = false;
        }

        $values = [];
        foreach ($cases as $case) {
            if (! $case instanceof BackedEnum) {
                continue;
            }

            if (! $hasOnly && is_array($except) && $except !== [] && in_array($case, $except, true)) {
                continue;
            }

            $values[] = $case->value;
        }

        if ($values !== []) {
            $this->mergeEnumValues($state, $this->dedupeValues($values));
        }
    }

    /**
     * @param  RuleMapperState  $state
     * @param  list<string|int>  $incoming
     */
    private function mergeEnumValues(array &$state, array $incoming): void
    {
        if ($state['enum'] === null) {
            $state['enum'] = $incoming;

            return;
        }

        $intersected = [];
        foreach ($state['enum'] as $existing) {
            if (in_array($existing, $incoming, true)) {
                $intersected[] = $existing;
            }
        }

        $state['enum'] = $intersected;
    }

    /**
     * @param  RuleMapperState  $state
     */
    private function setPattern(array &$state, string $pattern): void
    {
        if ($state['pattern'] === null) {
            $state['pattern'] = $pattern;

            return;
        }

        if ($state['pattern'] !== $pattern) {
            $state['hasCustomRules'] = true;
        }
    }

    /**
     * @param  list<string>  $ruleTypes
     */
    private function resolveEffectiveType(?string $expectedType, array $ruleTypes): ?string
    {
        if ($expectedType === 'integer') {
            return 'integer';
        }

        if ($expectedType === 'number') {
            return in_array('integer', $ruleTypes, true) ? 'integer' : 'number';
        }

        if ($expectedType !== null) {
            return $expectedType;
        }

        foreach (['integer', 'number', 'array', 'object', 'boolean', 'string'] as $candidate) {
            if (in_array($candidate, $ruleTypes, true)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  RuleMapperState  $state
     * @return array<string, mixed>
     */
    private function buildSchema(?string $effectiveType, array &$state): array
    {
        $schema = [];

        if ($effectiveType !== null) {
            $schema['type'] = $effectiveType;
        }

        if ($state['rawInValues'] !== null) {
            $coerced = $this->coerceRawInValues($state['rawInValues'], $effectiveType);
            $this->mergeEnumValues($state, $coerced);
        }

        if ($state['enum'] !== null && $state['enum'] !== []) {
            $schema['enum'] = $state['enum'];
            if ($effectiveType === null) {
                $inferred = $this->inferScalarTypes($state['enum']);
                if ($inferred !== null) {
                    $schema['type'] = $inferred;
                }
            }
        }

        if ($state['format'] !== null && ($effectiveType === null || $effectiveType === 'string')) {
            $schema['format'] = $state['format'];
        }

        if ($state['pattern'] !== null) {
            if ($effectiveType === null || $effectiveType === 'string') {
                $schema['pattern'] = $state['pattern'];
            } else {
                $state['hasCustomRules'] = true;
            }
        }

        if ($effectiveType === 'string') {
            if ($state['min'] !== null) {
                $schema['minLength'] = max(0, (int) $state['min']);
            }
            if ($state['max'] !== null) {
                $schema['maxLength'] = max(0, (int) $state['max']);
            }
            if ($state['gt'] !== null || $state['lt'] !== null || $state['multipleOf'] !== null || $state['uniqueItems']) {
                $state['hasCustomRules'] = true;
            }
        } elseif ($effectiveType === 'integer' || $effectiveType === 'number') {
            if ($state['min'] !== null) {
                $schema['minimum'] = $state['min'];
            }
            if ($state['max'] !== null) {
                $schema['maximum'] = $state['max'];
            }
            if ($state['gt'] !== null) {
                $schema['exclusiveMinimum'] = $state['gt'];
            }
            if ($state['lt'] !== null) {
                $schema['exclusiveMaximum'] = $state['lt'];
            }
            if ($state['multipleOf'] !== null) {
                $schema['multipleOf'] = $state['multipleOf'];
            }
            if ($state['uniqueItems']) {
                $state['hasCustomRules'] = true;
            }
        } elseif ($effectiveType === 'array') {
            if ($state['min'] !== null) {
                $schema['minItems'] = max(0, (int) $state['min']);
            }
            if ($state['max'] !== null) {
                $schema['maxItems'] = max(0, (int) $state['max']);
            }
            if ($state['uniqueItems']) {
                $schema['uniqueItems'] = true;
            }
            if ($state['gt'] !== null || $state['lt'] !== null || $state['multipleOf'] !== null) {
                $state['hasCustomRules'] = true;
            }
        } elseif ($effectiveType === null) {
            if ($state['multipleOf'] !== null) {
                $schema['multipleOf'] = $state['multipleOf'];
            }
            if ($state['min'] !== null || $state['max'] !== null || $state['gt'] !== null || $state['lt'] !== null || $state['uniqueItems']) {
                $state['hasCustomRules'] = true;
            }
        } elseif (
            $state['min'] !== null
            || $state['max'] !== null
            || $state['gt'] !== null
            || $state['lt'] !== null
            || $state['multipleOf'] !== null
            || $state['uniqueItems']
        ) {
            $state['hasCustomRules'] = true;
        }

        return $schema;
    }

    /**
     * @param  list<string>  $values
     * @return list<string|int>
     */
    private function coerceRawInValues(array $values, ?string $effectiveType): array
    {
        if ($effectiveType === 'integer') {
            $coerced = [];
            foreach ($values as $value) {
                $coerced[] = preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : $value;
            }

            return $this->dedupeValues($coerced);
        }

        return $this->dedupeValues($values);
    }

    /**
     * @param  list<string|int>  $values
     * @return list<string|int>
     */
    private function dedupeValues(array $values): array
    {
        $unique = [];
        foreach ($values as $value) {
            if (! in_array($value, $unique, true)) {
                $unique[] = $value;
            }
        }

        return $unique;
    }

    /**
     * @param  list<string|int>  $values
     * @return string|list<string>|null
     */
    private function inferScalarTypes(array $values): string|array|null
    {
        $types = [];
        foreach ($values as $value) {
            $type = is_int($value) ? 'integer' : 'string';
            if (! in_array($type, $types, true)) {
                $types[] = $type;
            }
        }

        if ($types === []) {
            return null;
        }

        return count($types) === 1 ? $types[0] : $types;
    }

    private function parseNumber(string $value): int|float
    {
        return str_contains($value, '.') || str_contains($value, 'e') || str_contains($value, 'E')
            ? (float) $value
            : (int) $value;
    }

    /**
     * @return array{body: string, modifiers: string}|null
     */
    private function parseDelimitedPattern(string $pattern): ?array
    {
        $length = strlen($pattern);
        if ($length < 2) {
            return null;
        }

        $open = $pattern[0];
        $close = match (true) {
            $open === '{' => '}',
            $open === '<' => '>',
            in_array($open, self::SYMMETRIC_DELIMITERS, true) => $open,
            default => null,
        };
        if ($close === null) {
            return null;
        }

        $closePos = $this->findClosingDelimiter($pattern, $open, $close);
        if ($closePos === null) {
            return null;
        }

        $modifiers = substr($pattern, $closePos + 1);
        if (preg_match('/^[a-zA-Z]*$/', $modifiers) !== 1) {
            return null;
        }

        $rawBody = substr($pattern, 1, $closePos - 1);
        $body = $open === $close
            ? $this->unescapeDelimiter($rawBody, $close)
            : $rawBody;

        return [
            'body' => $body,
            'modifiers' => $modifiers,
        ];
    }

    private function findClosingDelimiter(string $pattern, string $open, string $close): ?int
    {
        $length = strlen($pattern);
        $paired = $open !== $close;
        $depth = $paired ? 1 : 0;
        $inCharClass = false;
        $classStart = -1;

        for ($i = 1; $i < $length; $i++) {
            $ch = $pattern[$i];
            if ($ch === '\\') {
                $i++;

                continue;
            }

            if ($paired) {
                if ($inCharClass) {
                    $isLeadingClose = $i === $classStart + 1
                        || ($i === $classStart + 2 && $pattern[$classStart + 1] === '^');

                    if ($ch === ']' && ! $isLeadingClose) {
                        $inCharClass = false;
                    }

                    continue;
                }

                if ($ch === '[') {
                    $inCharClass = true;
                    $classStart = $i;

                    continue;
                }

                if ($ch === $open) {
                    $depth++;

                    continue;
                }
            }

            if ($ch === $close) {
                if (! $paired) {
                    return $i;
                }

                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    private function unescapeDelimiter(string $body, string $delimiter): string
    {
        $result = '';
        $length = strlen($body);

        for ($i = 0; $i < $length; $i++) {
            $ch = $body[$i];
            if ($ch === '\\' && $i + 1 < $length) {
                $next = $body[$i + 1];
                if ($next === $delimiter) {
                    $result .= $delimiter;
                    $i++;

                    continue;
                }

                $result .= $ch.$next;
                $i++;

                continue;
            }

            $result .= $ch;
        }

        return $result;
    }

    private function isValidRawPattern(string $pattern): bool
    {
        if (str_contains($pattern, "\0")) {
            return false;
        }

        foreach (["\x01", '~', '#', '/'] as $delimiter) {
            if (! str_contains($pattern, $delimiter)) {
                return @preg_match($delimiter.$pattern.$delimiter, '') !== false;
            }
        }

        return @preg_match('/'.str_replace('/', '\/', $pattern).'/', '') !== false;
    }

    private function isSafeEcma262Body(string $body): bool
    {
        $inCharClass = false;
        $classStart = -1;
        $length = strlen($body);

        for ($i = 0; $i < $length; $i++) {
            $ch = $body[$i];

            if ($ch === '\\') {
                if ($i + 1 >= $length) {
                    return false;
                }

                $next = $body[$i + 1];
                if ($inCharClass) {
                    if (in_array($next, self::PCRE_ONLY_CHAR_CLASS_ESCAPES, true)) {
                        return false;
                    }
                } elseif (in_array($next, self::PCRE_ONLY_ESCAPES, true)) {
                    return false;
                }

                if ($next === 'x' && ($body[$i + 2] ?? '') === '{') {
                    return false;
                }

                $i++;

                continue;
            }

            if ($inCharClass) {
                if ($ch === '[' && ($body[$i + 1] ?? '') === ':') {
                    return false;
                }

                $isLeadingClose = $i === $classStart + 1
                    || ($i === $classStart + 2 && $body[$classStart + 1] === '^');

                if ($ch === ']' && ! $isLeadingClose) {
                    $inCharClass = false;
                }

                continue;
            }

            if ($ch === '[') {
                $inCharClass = true;
                $classStart = $i;

                continue;
            }

            if ($ch === '(') {
                $next = $body[$i + 1] ?? '';
                if ($next === '*') {
                    return false;
                }

                if ($next === '?') {
                    $after = $body[$i + 2] ?? '';
                    if (! in_array($after, [':', '=', '!'], true)) {
                        return false;
                    }
                }

                continue;
            }

            if (in_array($ch, ['*', '+', '?'], true) && ($body[$i + 1] ?? '') === '+') {
                return false;
            }

            if ($ch === '}' && ($body[$i + 1] ?? '') === '+') {
                if (preg_match('/\{\d+(?:,\d*)?\}\+$/', substr($body, 0, $i + 2)) === 1) {
                    return false;
                }
            }
        }

        return ! $inCharClass;
    }

    private function readProperty(object $target, string $property): mixed
    {
        $reflection = new ReflectionClass($target);
        while ($reflection !== false) {
            if ($reflection->hasProperty($property)) {
                return $reflection->getProperty($property)->getValue($target);
            }

            $reflection = $reflection->getParentClass();
        }

        return null;
    }
}
