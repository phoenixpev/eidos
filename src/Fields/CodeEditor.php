<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Contracts\ContextualNormalizesWireValue;
use Eidos\Forms\Enums\CodeLanguage;
use Eidos\Forms\Support\NormalizationContext;
use Eidos\Forms\Support\WireNormalizationFailure;
use Eidos\Forms\Validation\Rules\ValidJson;
use Eidos\Forms\Validation\Rules\ValidXml;
use Eidos\Forms\Validation\Rules\ValidYaml;
use JsonException;

class CodeEditor extends AbstractField implements ContextualNormalizesWireValue
{
    protected CodeLanguage $language = CodeLanguage::PlainText;

    protected bool $lineNumbers = true;

    protected int $minLines = 4;

    protected int $maxLines = 24;

    protected int $tabSize = 2;

    protected bool $indentWithTab = false;

    protected int $maxBytes = 65_536;

    /** @var int<1, 512> */
    protected int $jsonMaxDepth = 32;

    /** @var array<string, mixed>|null */
    protected ?array $jsonStructure = null;

    protected bool $storeDecoded = false;

    public function getComponent(): string
    {
        return 'code';
    }

    public function language(CodeLanguage|string $language): static
    {
        $this->language = is_string($language)
            ? CodeLanguage::from($language)
            : $language;

        if ($this->language === CodeLanguage::Yaml) {
            ValidYaml::assertDependencyAvailable();
        }

        return $this;
    }

    public function getLanguage(): CodeLanguage
    {
        return $this->language;
    }

    public function lineNumbers(bool $show = true): static
    {
        $this->lineNumbers = $show;

        return $this;
    }

    public function minLines(int $lines): static
    {
        $this->minLines = max(1, $lines);

        return $this;
    }

    public function maxLines(int $lines): static
    {
        $this->maxLines = max($this->minLines, $lines);

        return $this;
    }

    public function tabSize(int $size): static
    {
        $this->tabSize = max(1, min(16, $size));

        return $this;
    }

    public function indentWithTab(bool $enabled = true): static
    {
        $this->indentWithTab = $enabled;

        return $this;
    }

    public function maxBytes(int $bytes): static
    {
        $this->maxBytes = max(1, $bytes);

        return $this;
    }

    public function jsonMaxDepth(int $depth): static
    {
        $this->jsonMaxDepth = max(1, min(512, $depth));

        return $this;
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    public function jsonStructure(array $rules): static
    {
        $this->jsonStructure = $rules;

        return $this;
    }

    public function storeDecoded(bool $decoded = true): static
    {
        $this->storeDecoded = $decoded;

        return $this;
    }

    public function normalizeWireValueWithContext(mixed $wire, NormalizationContext $context): mixed
    {
        if ($wire === null || $wire === '') {
            return null;
        }

        if ($this->storeDecoded && $this->language === CodeLanguage::Json) {
            if (is_array($wire)) {
                try {
                    $encoded = json_encode($wire, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR, $this->jsonMaxDepth);
                } catch (JsonException $exception) {
                    return new WireNormalizationFailure(
                        'form-builder::validation.code.invalid_json',
                        ['error' => $exception->getMessage()],
                        original: $wire,
                    );
                }

                if (strlen($encoded) > $this->maxBytes) {
                    return new WireNormalizationFailure(
                        'form-builder::validation.code.max_bytes',
                        ['max' => $this->maxBytes],
                        original: $wire,
                    );
                }

                return $wire;
            }
            if (! is_string($wire)) {
                return new WireNormalizationFailure('form-builder::validation.code.invalid_json', original: $wire);
            }
            if (strlen($wire) > $this->maxBytes) {
                return new WireNormalizationFailure(
                    'form-builder::validation.code.max_bytes',
                    ['max' => $this->maxBytes],
                    original: $wire,
                );
            }

            try {
                return json_decode($wire, true, $this->jsonMaxDepth, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                return new WireNormalizationFailure(
                    'form-builder::validation.code.invalid_json',
                    ['error' => $exception->getMessage()],
                    original: $wire,
                );
            }
        }

        return is_string($wire) ? $wire : new WireNormalizationFailure('form-builder::validation.code.invalid', original: $wire);
    }

    public function toWireValue(mixed $canonical, NormalizationContext $context): mixed
    {
        if ($canonical === null || $canonical === '') {
            return null;
        }

        if ($this->storeDecoded && $this->language === CodeLanguage::Json && is_array($canonical)) {
            try {
                return json_encode($canonical, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return null;
            }
        }

        return is_string($canonical) ? $canonical : null;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $rules = parent::getRules($state);
        if ($this->shouldPrependNullable($rules, $state)) {
            array_unshift($rules, 'nullable');
        }

        match ($this->language) {
            CodeLanguage::Json => $rules[] = new ValidJson($this->jsonMaxDepth, $this->jsonStructure, $this->maxBytes),
            CodeLanguage::Yaml => $rules[] = new ValidYaml($this->maxBytes),
            CodeLanguage::Xml => $rules[] = new ValidXml($this->maxBytes),
            default => $rules[] = static function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value !== null && ! is_string($value)) {
                    $fail('The :attribute must be a string.');
                }
            },
        };

        if ($this->language !== CodeLanguage::Json && $this->language !== CodeLanguage::Yaml && $this->language !== CodeLanguage::Xml) {
            $maxBytes = $this->maxBytes;
            $rules[] = static function (string $attribute, mixed $value, \Closure $fail) use ($maxBytes): void {
                if (is_string($value) && strlen($value) > $maxBytes) {
                    $fail("The content exceeds the maximum size of {$maxBytes} bytes.");
                }
            };
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'code' => [
                'language' => $this->language->value,
                'lineNumbers' => $this->lineNumbers,
                'minLines' => $this->minLines,
                'maxLines' => $this->maxLines,
                'tabSize' => $this->tabSize,
                'indentWithTab' => $this->indentWithTab,
                'maxBytes' => $this->maxBytes,
                'storeDecoded' => $this->storeDecoded,
            ],
        ];
    }
}
