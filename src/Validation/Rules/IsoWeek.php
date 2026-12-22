<?php

declare(strict_types=1);

namespace Eidos\Forms\Validation\Rules;

use Closure;
use Eidos\Forms\Support\CalendarUnitFormatter;
use Illuminate\Contracts\Validation\ValidationRule;

final readonly class IsoWeek implements ValidationRule
{
    public function __construct(
        public ?string $minWeek = null,
        public ?string $maxWeek = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! CalendarUnitFormatter::isValidIsoWeek($value)) {
            $fail($this->message(
                'form-builder::validation.week.invalid',
                'Enter a valid ISO week.',
            ));

            return;
        }

        if ($this->minWeek !== null && strcmp($value, $this->minWeek) < 0) {
            $fail($this->message(
                'form-builder::validation.week.min',
                'The :attribute must not be before :min.',
                ['min' => $this->minWeek],
            ));
        }

        if ($this->maxWeek !== null && strcmp($value, $this->maxWeek) > 0) {
            $fail($this->message(
                'form-builder::validation.week.max',
                'The :attribute must not be after :max.',
                ['max' => $this->maxWeek],
            ));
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
