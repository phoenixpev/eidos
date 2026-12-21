<?php

declare(strict_types=1);

use Eidos\Forms\Export\LaravelRuleMapper;
use Eidos\Forms\Tests\Fixtures\Enums\ProjectStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

enum TestIntStatus: int
{
    case Pending = 1;
    case Approved = 2;
    case Rejected = 3;
}

enum TestUnitStatus
{
    case Open;
    case Closed;
}

it('maps core scalar, format, bound, and enum Laravel rules to Draft 2020-12 keywords', function (): void {
    $mapper = new LaravelRuleMapper;

    $email = $mapper->map(['required', 'string', 'email', 'min:5', 'max:120']);
    expect($email['required'])->toBeTrue();
    expect($email['conditionallyRequired'])->toBeFalse();
    expect($email['nullable'])->toBeFalse();
    expect($email['hasCustomRules'])->toBeFalse();
    expect($email['schema'])->toBe([
        'type' => 'string',
        'format' => 'email',
        'minLength' => 5,
        'maxLength' => 120,
    ]);

    $number = $mapper->map(['nullable', 'numeric', 'integer', 'min:1', 'max:10', 'gt:0', 'lt:11', 'multiple_of:2']);
    expect($number['nullable'])->toBeTrue();
    expect($number['required'])->toBeFalse();
    expect($number['hasCustomRules'])->toBeFalse();
    expect($number['schema'])->toBe([
        'type' => 'integer',
        'minimum' => 1,
        'maximum' => 10,
        'exclusiveMinimum' => 0,
        'exclusiveMaximum' => 11,
        'multipleOf' => 2,
    ]);

    $tightened = $mapper->map(['integer', 'between:2,20', 'min:5', 'max:15']);
    expect($tightened['schema'])->toBe([
        'type' => 'integer',
        'minimum' => 5,
        'maximum' => 15,
    ]);

    $array = $mapper->map(['array', 'distinct', 'size:3'], 'array');
    expect($array['schema'])->toBe([
        'type' => 'array',
        'minItems' => 3,
        'maxItems' => 3,
        'uniqueItems' => true,
    ]);

    $rawIn = $mapper->map(['integer', 'in:1,2,3']);
    expect($rawIn['schema'])->toBe([
        'type' => 'integer',
        'enum' => [1, 2, 3],
    ]);

    $ruleIn = $mapper->map([Rule::in([10, 20, 'custom'])]);
    expect($ruleIn['schema'])->toBe([
        'enum' => [10, 20, 'custom'],
        'type' => ['integer', 'string'],
    ]);

    $enumRule = $mapper->map([Rule::enum(ProjectStatus::class)->except([ProjectStatus::Archived])]);
    expect($enumRule['schema'])->toBe([
        'enum' => ['draft', 'active'],
        'type' => 'string',
    ]);

    $enumOnly = $mapper->map([
        Rule::enum(TestIntStatus::class)
            ->only([TestIntStatus::Approved])
            ->except([TestIntStatus::Approved]),
    ]);
    expect($enumOnly['schema'])->toBe([
        'enum' => [2],
        'type' => 'integer',
    ]);

    $unitEnum = $mapper->map([Rule::enum(TestUnitStatus::class)]);
    expect($unitEnum['hasCustomRules'])->toBeTrue();
    expect($unitEnum['schema'])->toBe([]);
});

it('maps formats, digits, ascii rules, and date_format cleanly', function (): void {
    $mapper = new LaravelRuleMapper;

    expect($mapper->map(['url'])['schema'])->toBe(['type' => 'string', 'format' => 'uri']);
    expect($mapper->map(['uuid'])['schema'])->toBe(['type' => 'string', 'format' => 'uuid']);
    expect($mapper->map(['ipv4'])['schema'])->toBe(['type' => 'string', 'format' => 'ipv4']);
    expect($mapper->map(['ipv6'])['schema'])->toBe(['type' => 'string', 'format' => 'ipv6']);
    expect($mapper->map(['ip'])['schema'])->toBe(['type' => 'string']);
    expect($mapper->map(['ulid'])['schema'])->toBe([
        'type' => 'string',
        'pattern' => '^[0-7][0-9A-HJKMNP-TV-Z]{25}$',
    ]);
    expect($mapper->map(['digits:4'])['schema'])->toBe(['pattern' => '^\d{4}$']);
    expect($mapper->map(['digits_between:2,6'])['schema'])->toBe(['pattern' => '^\d{2,6}$']);
    expect($mapper->map(['alpha_dash:ascii'])['schema'])->toBe([
        'type' => 'string',
        'pattern' => '^[A-Za-z0-9_-]+$',
    ]);

    $unicodeAlpha = $mapper->map(['alpha']);
    expect($unicodeAlpha['hasCustomRules'])->toBeTrue();
    expect($unicodeAlpha['schema'])->toBe(['type' => 'string']);

    expect($mapper->map(['date_format:Y-m-d'])['schema'])->toBe(['type' => 'string', 'format' => 'date']);
    expect($mapper->map(['date_format:H:i:s'])['schema'])->toBe(['type' => 'string', 'format' => 'time']);
    expect($mapper->map(['date_format:H:i'])['schema'])->toBe(['type' => 'string', 'pattern' => '^\d{2}:\d{2}$']);
    expect($mapper->map(['date_format:Y-m-d\TH:i:sP'])['schema'])->toBe(['type' => 'string', 'format' => 'date-time']);

    $customDate = $mapper->map(['date_format:d/m/Y']);
    expect($customDate['hasCustomRules'])->toBeTrue();
    expect($customDate['schema'])->toBe(['type' => 'string']);
});

it('flags conditional required rules, closures, custom rule objects, and non-matching pattern types', function (): void {
    $mapper = new LaravelRuleMapper;

    $reqIf = $mapper->map(['required_if:account_type,business', 'string']);
    expect($reqIf['required'])->toBeFalse();
    expect($reqIf['conditionallyRequired'])->toBeTrue();
    expect($reqIf['hasCustomRules'])->toBeFalse();

    $reqIfObj = $mapper->map([Rule::requiredIf(static fn (): bool => true), 'string']);
    expect($reqIfObj['required'])->toBeFalse();
    expect($reqIfObj['conditionallyRequired'])->toBeTrue();

    $closure = $mapper->map(['string', static function (string $attribute, mixed $value, Closure $fail): void {}]);
    expect($closure['hasCustomRules'])->toBeTrue();
    expect($closure['schema'])->toBe(['type' => 'string']);

    $customRule = new class implements ValidationRule
    {
        public function validate(string $attribute, mixed $value, Closure $fail): void {}
    };
    expect($mapper->map([$customRule])['hasCustomRules'])->toBeTrue();

    $accepted = $mapper->map(['accepted']);
    expect($accepted['required'])->toBeTrue();
    expect($accepted['hasCustomRules'])->toBeTrue();

    $digitsOnInt = $mapper->map(['integer', 'digits:4'], 'integer');
    expect($digitsOnInt['hasCustomRules'])->toBeTrue();
    expect($digitsOnInt['schema'])->toBe(['type' => 'integer']);

    $unique = $mapper->map([Rule::unique('users', 'email'), 'email']);
    expect($unique['hasCustomRules'])->toBeTrue();
    expect($unique['schema'])->toBe(['type' => 'string', 'format' => 'email']);
});

it('translates safe PCRE patterns to ECMA-262 and rejects unsafe, oversized, or PCRE-only patterns', function (): void {
    $mapper = new LaravelRuleMapper;

    // Safe patterns
    expect($mapper->translateRegexToEcma262('/^[a-z0-9-]+$/u'))->toBe('^[a-z0-9-]+$');
    expect($mapper->translateRegexToEcma262('/^https:\/\/example\.com\/.+$/u'))->toBe('^https://example\.com/.+$');
    expect($mapper->translateRegexToEcma262('#^[A-Z]{2}\d{4}$#'))->toBe('^[A-Z]{2}\d{4}$');
    expect($mapper->translateRegexToEcma262('{^(?:foo|bar)$}'))->toBe('^(?:foo|bar)$');
    expect($mapper->translateRegexToEcma262('^(?=.*[A-Z])(?!.*admin)[a-zA-Z0-9]+$'))->toBe('^(?=.*[A-Z])(?!.*admin)[a-zA-Z0-9]+$');
    expect($mapper->translateRegexToEcma262('/[a++(?<=]/u'))->toBe('[a++(?<=]');
    expect($mapper->translateRegexToEcma262('/^foo\(?<=bar$/u'))->toBe('^foo\(?<=bar$');
    expect($mapper->translateRegexToEcma262(str_repeat('a', LaravelRuleMapper::MAX_REGEX_LENGTH)))->toHaveLength(LaravelRuleMapper::MAX_REGEX_LENGTH);

    // Rejected patterns: length, modifiers, lookbehinds, recursion, atomic groups, possessive quantifiers, PCRE escapes/verbs
    expect($mapper->translateRegexToEcma262(''))->toBeNull();
    expect($mapper->translateRegexToEcma262(str_repeat('a', LaravelRuleMapper::MAX_REGEX_LENGTH + 1)))->toBeNull();
    expect($mapper->translateRegexToEcma262('/^foo$/i'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/^foo$/m'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/^foo$/s'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/(?<=foo)bar/'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/(?<!foo)bar/'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/(?R)/'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/(a(?1)?b)/'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/(?&sub)/'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/(?P<name>\w+)/'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/(?>foo|bar)/'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/^a++$/'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/^a*+$/'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/^a?+$/'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/^a{1,3}+$/'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/(*FAIL)/'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/\Afoo\Z/'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/\p{L}+/u'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/[[:alpha:]]+/'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/\x{1F600}/u'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/^foo\\\\(?<=bar)$/'))->toBeNull();

    $unsafeRule = $mapper->map(['regex:/(?<=foo)bar/']);
    expect($unsafeRule['schema'])->not->toHaveKey('pattern');
    expect($unsafeRule['hasCustomRules'])->toBeTrue();
});

it('handles date_format local datetime, unemitted constraints, octal escapes, angle delimiters, and malformed regex rules', function (): void {
    $mapper = new LaravelRuleMapper;

    // MEDIUM-5: Y-m-d\TH:i maps to pattern instead of RFC 3339 date-time format.
    $localDateTime = $mapper->map(['date_format:Y-m-d\TH:i']);
    expect($localDateTime['hasCustomRules'])->toBeFalse();
    expect($localDateTime['schema'])->toBe([
        'type' => 'string',
        'pattern' => '^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$',
    ]);

    // MEDIUM-6: any unemitted constraint marks hasCustomRules = true.
    expect($mapper->map(['string', 'gt:5'])['hasCustomRules'])->toBeTrue();
    expect($mapper->map(['string', 'lt:5'])['hasCustomRules'])->toBeTrue();
    expect($mapper->map(['string', 'multiple_of:2'])['hasCustomRules'])->toBeTrue();
    expect($mapper->map(['string', 'distinct'], 'string')['hasCustomRules'])->toBeTrue();
    expect($mapper->map(['integer', 'distinct'], 'integer')['hasCustomRules'])->toBeTrue();
    expect($mapper->map(['array', 'gt:1'])['hasCustomRules'])->toBeTrue();
    expect($mapper->map(['array', 'lt:10'])['hasCustomRules'])->toBeTrue();
    expect($mapper->map(['array', 'multiple_of:2'])['hasCustomRules'])->toBeTrue();
    expect($mapper->map(['boolean', 'min:1'])['hasCustomRules'])->toBeTrue();
    expect($mapper->map(['min:3'])['hasCustomRules'])->toBeTrue();
    $untypedMultiple = $mapper->map(['multiple_of:2']);
    expect($untypedMultiple['hasCustomRules'])->toBeFalse();
    expect($untypedMultiple['schema'])->toBe(['multipleOf' => 2]);

    // Security LOW: \o{...} PCRE-only octal escape rejected inside and outside character classes.
    expect($mapper->translateRegexToEcma262('/\o{101}/'))->toBeNull();
    expect($mapper->translateRegexToEcma262('/[\o{101}]/'))->toBeNull();

    // MEDIUM-4: oversized/disallowed-modifier/PCRE-only patterns rejected cleanly.
    expect($mapper->translateRegexToEcma262('/'.str_repeat('a', LaravelRuleMapper::MAX_REGEX_LENGTH + 1).'/i'))->toBeNull();
    expect($mapper->translateRegexToEcma262('//'))->toBeNull();

    // MEDIUM-7: angle delimiters supported, char-class-aware paired delimiters do not fall back to raw,
    // and applyRegexRule() requires a valid delimited pattern.
    expect($mapper->translateRegexToEcma262('<^[a-z]+$>u'))->toBe('^[a-z]+$');
    expect($mapper->translateRegexToEcma262('<^[a-z]+$>'))->toBe('^[a-z]+$');
    expect($mapper->translateRegexToEcma262('{[{}]}'))->toBe('[{}]');
    expect($mapper->translateRegexToEcma262('{[}]}'))->toBeNull();
    expect($mapper->translateRegexToEcma262('<[a>b]>'))->toBeNull();

    $validAngleRule = $mapper->map(['regex:<^[a-z]+$>u']);
    expect($validAngleRule['hasCustomRules'])->toBeFalse();
    expect($validAngleRule['schema'])->toBe(['type' => 'string', 'pattern' => '^[a-z]+$']);

    foreach (['regex:/unclosed', 'regex:^[a-z]+$', 'regex:{[}]}'] as $invalidRegexRule) {
        $mapped = $mapper->map([$invalidRegexRule]);
        expect($mapped['hasCustomRules'])->toBeTrue();
        expect($mapped['schema'])->not->toHaveKey('pattern');
    }
});
