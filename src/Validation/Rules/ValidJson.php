<?php

declare(strict_types=1);

namespace Eidos\Forms\Validation\Rules;

use Closure;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Contracts\Validation\ValidationRule;
use JsonException;

final readonly class ValidJson implements ValidationRule
{
    /**
     * @param  array<string, mixed>|null  $structure
     */
    public function __construct(
        public int $maxDepth = 32,
        public ?array $structure = null,
        public ?int $maxBytes = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $decoded = null;
        if (is_array($value)) {
            $maxDepth = max(1, $this->maxDepth);
            try {
                $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR, $maxDepth);
            } catch (JsonException $exception) {
                $fail($this->message(
                    'form-builder::validation.code.invalid_json',
                    'Invalid JSON: :error.',
                    ['error' => $exception->getMessage()],
                ));

                return;
            }

            if ($this->maxBytes !== null && strlen($encoded) > $this->maxBytes) {
                $fail($this->message(
                    'form-builder::validation.code.max_bytes',
                    'The content exceeds the maximum size of :max bytes.',
                    ['max' => $this->maxBytes],
                ));

                return;
            }

            $decoded = $value;
        } elseif (is_string($value)) {
            if ($this->maxBytes !== null && strlen($value) > $this->maxBytes) {
                $fail($this->message(
                    'form-builder::validation.code.max_bytes',
                    'The content exceeds the maximum size of :max bytes.',
                    ['max' => $this->maxBytes],
                ));

                return;
            }

            try {
                $decoded = json_decode($value, true, max(1, $this->maxDepth), JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                $fail($this->message(
                    'form-builder::validation.code.invalid_json',
                    'Invalid JSON: :error.',
                    ['error' => $exception->getMessage()],
                ));

                return;
            }
        } else {
            $fail($this->message(
                'form-builder::validation.code.invalid_json',
                'Invalid JSON: :error.',
                ['error' => 'Expected a JSON string'],
            ));

            return;
        }

        if ($this->structure !== null && $this->structure !== []) {
            if (! is_array($decoded)) {
                $fail($this->message(
                    'form-builder::validation.code.invalid_json_structure',
                    'The JSON value must be an object or array matching the required structure.',
                ));

                return;
            }

            $container = IlluminateContainer::getInstance();
            if (! $container->bound(ValidatorFactory::class)) {
                return;
            }

            $child = $container->make(ValidatorFactory::class)->make($decoded, $this->structure);
            if ($child->fails()) {
                foreach ($child->errors()->toArray() as $key => $messages) {
                    $first = $messages[0] ?? 'is invalid';
                    $fail("`{$key}`: {$first}");
                }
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
