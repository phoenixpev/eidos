<?php

declare(strict_types=1);

namespace Eidos\Forms\Validation\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final readonly class Coordinates implements ValidationRule
{
    /**
     * @param  array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}}|null  $bounds  SW [lat, lng], NE [lat, lng]
     */
    public function __construct(
        public ?array $bounds = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_array($value) || ! array_key_exists('lat', $value) || ! array_key_exists('lng', $value)) {
            $fail($this->message('form-builder::validation.location.invalid', 'Enter valid coordinates.'));

            return;
        }

        $rawLat = $value['lat'];
        $rawLng = $value['lng'];

        if ((! is_int($rawLat) && ! is_float($rawLat) && ! is_numeric($rawLat)) || (! is_int($rawLng) && ! is_float($rawLng) && ! is_numeric($rawLng))) {
            $fail($this->message('form-builder::validation.location.invalid', 'Enter valid coordinates.'));

            return;
        }

        $lat = (float) $rawLat;
        $lng = (float) $rawLng;

        if (! is_finite($lat) || ! is_finite($lng) || $lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0) {
            $fail($this->message('form-builder::validation.location.invalid', 'Enter valid coordinates.'));

            return;
        }

        if ($this->bounds !== null) {
            $sw = $this->bounds[0];
            $ne = $this->bounds[1];
            $minLat = min($sw[0], $ne[0]);
            $maxLat = max($sw[0], $ne[0]);
            $minLng = min($sw[1], $ne[1]);
            $maxLng = max($sw[1], $ne[1]);

            if ($lat < $minLat || $lat > $maxLat || $lng < $minLng || $lng > $maxLng) {
                $fail($this->message(
                    'form-builder::validation.location.out_of_bounds',
                    'The selected location is outside the allowed area.',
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
