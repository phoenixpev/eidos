<?php

declare(strict_types=1);

namespace Eidos\Forms\Validation;

use Eidos\Forms\Contracts\FieldContract;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Translation\Translator;

/**
 * Resolves validation messages using 4-level precedence:
 * 1. Field `validationMessages()`
 * 2. Form `messages()`
 * 3. `lang/{locale}/forms.php` (`forms.{formId}.fields.{path}.messages.{rule}`)
 * 4. Laravel `validation.php` (fallback when omitted from custom messages)
 */
final class MessageResolver
{
    public function __construct(
        private readonly ?Translator $translator = null,
    ) {}

    /**
     * @param array<string, FieldContract> $fields Map of concrete/wildcard path => FieldContract.
     * @param array<string, string> $formMessages
     * @return array<string, string>
     */
    public function resolveMessages(string $formId, array $fields, array $formMessages = []): array
    {
        $messages = [];
        $translator = $this->resolveTranslator();

        // Level 3: lang/{locale}/forms.php
        if ($translator !== null) {
            foreach (array_keys($fields) as $path) {
                foreach ($this->translateFieldMessages($translator, $formId, $path) as $rule => $message) {
                    $messages["{$path}.{$rule}"] = $message;
                }
            }
        }

        // Level 2: form-level messages()
        foreach ($formMessages as $key => $message) {
            $messages[$key] = $message;
        }

        // Level 1: field-level validationMessages()
        foreach ($fields as $path => $field) {
            foreach ($field->getValidationMessages() as $key => $message) {
                $fullKey = str_starts_with($key, "{$path}.") ? $key : "{$path}.{$key}";
                $messages[$fullKey] = $message;
            }
        }

        return $messages;
    }

    /**
     * @param array<string, FieldContract> $fields
     * @return array<string, string>
     */
    public function resolveAttributes(array $fields): array
    {
        $attributes = [];

        foreach ($fields as $path => $field) {
            $attribute = $field->getValidationAttribute();
            if ($attribute !== null && $attribute !== '') {
                $attributes[$path] = $attribute;
            }
        }

        return $attributes;
    }

    /**
     * @return array<string, string>
     */
    private function translateFieldMessages(Translator $translator, string $formId, string $path): array
    {
        $langKey = "forms.{$formId}.fields.{$path}.messages";
        if (! $translator->has($langKey)) {
            return [];
        }

        $translated = $translator->get($langKey);
        if (! is_array($translated)) {
            return [];
        }

        $resolved = [];
        foreach ($translated as $rule => $message) {
            if (is_string($rule) && is_string($message)) {
                $resolved[$rule] = $message;
            }
        }

        return $resolved;
    }

    private function resolveTranslator(): ?Translator
    {
        if ($this->translator !== null) {
            return $this->translator;
        }

        $container = IlluminateContainer::getInstance();
        if (! $container->bound('translator')) {
            return null;
        }

        $translator = $container->make('translator');

        return $translator instanceof Translator ? $translator : null;
    }
}
