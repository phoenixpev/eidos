<?php

declare(strict_types=1);

namespace Eidos\Forms\Validation\Rules;

use Closure;
use DOMDocument;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * XXE-hardened XML validator rejecting DOCTYPE and ENTITY declarations
 * before parsing with `LIBXML_NONET` only.
 */
final readonly class ValidXml implements ValidationRule
{
    public function __construct(
        public ?int $maxBytes = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value)) {
            $fail($this->message('form-builder::validation.code.invalid_xml', 'Enter valid XML.'));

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

        if (str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8')) {
            $fail($this->message('form-builder::validation.code.invalid_xml', 'Enter valid XML.'));

            return;
        }

        // Security lock: reject DOCTYPE / ENTITY declarations before invoking libxml.
        if (preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i', $value) === 1) {
            $fail($this->message('form-builder::validation.code.invalid_xml_entity', 'XML DOCTYPE and ENTITY declarations are not allowed.'));

            return;
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $dom = new DOMDocument;
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;
            $loaded = $dom->loadXML($value, LIBXML_NONET);
            $errors = libxml_get_errors();
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previous);
        }

        if (! $loaded || $errors !== []) {
            $fail($this->message('form-builder::validation.code.invalid_xml', 'Enter valid XML.'));

            return;
        }

        if ($dom->doctype !== null) {
            $fail($this->message('form-builder::validation.code.invalid_xml_entity', 'XML DOCTYPE and ENTITY declarations are not allowed.'));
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
