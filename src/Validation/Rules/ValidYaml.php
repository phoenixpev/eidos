<?php

declare(strict_types=1);

namespace Eidos\Forms\Validation\Rules;

use Closure;
use Eidos\Forms\Exceptions\MissingFieldDependencyException;
use Illuminate\Contracts\Validation\ValidationRule;
use Throwable;

/**
 * Safe YAML validator requiring optional `symfony/yaml`.
 *
 * Explicitly forbids `PARSE_OBJECT`, `PARSE_CUSTOM_TAGS`, and `PARSE_CONSTANT` flags.
 */
final readonly class ValidYaml implements ValidationRule
{
    private const int MAX_ANCHORS = 10;

    private const int MAX_ALIASES = 20;

    public function __construct(
        public ?int $maxBytes = null,
    ) {}

    public static function assertDependencyAvailable(): void
    {
        if (! class_exists('Symfony\\Component\\Yaml\\Yaml')) {
            throw MissingFieldDependencyException::forPackage(
                subject: 'CodeEditor (YAML)',
                package: 'symfony/yaml',
                reason: 'Install symfony/yaml to enable YAML validation.',
            );
        }
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        self::assertDependencyAvailable();

        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value)) {
            $fail($this->message('form-builder::validation.code.invalid_yaml', 'Enter valid YAML.'));

            return;
        }

        if ($this->maxBytes !== null && strlen($value) > $this->maxBytes) {
            $fail($this->message(
                'form-builder::validation.code.max_bytes',
                'The content exceeds the maximum size of :max bytes.',
                ['max' => $this->maxBytes],
            ));

            return;
        }

        if (preg_match('/!(?:!)?(?:php\/object|php\/const|php\/enum|php\/global)\b/i', $value) === 1) {
            $fail($this->message('form-builder::validation.code.invalid_yaml', 'Unsafe YAML tags are not allowed.'));

            return;
        }

        $anchorCount = preg_match_all('/(?:^|[\s,\[\{:])&[^\s,\[\]{}]+/m', $value);
        $aliasCount = preg_match_all('/(?:^|[\s,\[\{:])\*[^\s,\[\]{}]+/m', $value);
        if (
            $anchorCount === false
            || $aliasCount === false
            || $anchorCount > self::MAX_ANCHORS
            || $aliasCount > self::MAX_ALIASES
        ) {
            $fail($this->message('form-builder::validation.code.invalid_yaml', 'YAML exceeds the maximum allowed anchors or aliases.'));

            return;
        }

        $yamlClass = 'Symfony\\Component\\Yaml\\Yaml';

        try {
            // Flags = 0 forbids PARSE_OBJECT, PARSE_CUSTOM_TAGS, and PARSE_CONSTANT.
            $yamlClass::parse($value, 0);
        } catch (Throwable) {
            $fail($this->message('form-builder::validation.code.invalid_yaml', 'Enter valid YAML.'));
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
        } catch (Throwable) {
            // Fall back cleanly outside Laravel translator context.
        }

        $message = $fallback;
        foreach ($replace as $name => $val) {
            $message = str_replace(':'.$name, (string) $val, $message);
        }

        return $message;
    }
}
