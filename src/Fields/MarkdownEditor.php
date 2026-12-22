<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Closure;
use Eidos\Forms\Contracts\ProvidesFakeData;
use Eidos\Forms\Contracts\ProvidesJsonSchema;
use Eidos\Forms\Contracts\ProvidesLintChecks;
use Eidos\Forms\Fields\Traits\HasModeration;
use Eidos\Forms\Support\HtmlSanitizer;
use InvalidArgumentException;
use stdClass;

class MarkdownEditor extends AbstractField implements ProvidesFakeData, ProvidesJsonSchema, ProvidesLintChecks
{
    use HasModeration;

    /** @var list<string> */
    private const array ALLOWED_PREVIEW_MODES = ['tab', 'split'];

    protected string $previewMode = 'tab';

    /** @var list<string> */
    protected array $toolbar = [
        'bold',
        'italic',
        'strike',
        'heading',
        'ul',
        'ol',
        'blockquote',
        'code',
        'codeblock',
        'link',
        'image',
        'hr',
    ];

    protected ?int $maxLength = null;

    protected int $rows = 8;

    protected bool $allowHtml = false;

    private ?HtmlSanitizer $htmlSanitizer = null;

    /** @var array<string, true> */
    private array $sanitizedMarkdownHashes = [];

    public function getComponent(): string
    {
        return 'markdown';
    }

    public function previewMode(string $mode = 'tab'): static
    {
        if (! in_array($mode, self::ALLOWED_PREVIEW_MODES, true)) {
            throw new InvalidArgumentException("Invalid previewMode [{$mode}]. Expected 'tab' or 'split'.");
        }

        $this->previewMode = $mode;

        return $this;
    }

    /**
     * @param  array<string>  $toolbar
     */
    public function toolbar(array $toolbar): static
    {
        $this->toolbar = array_values($toolbar);

        return $this;
    }

    public function maxLength(?int $max): static
    {
        $this->maxLength = $max !== null ? max(0, $max) : null;

        return $this;
    }

    public function rows(int $rows = 8): static
    {
        $this->rows = max(1, $rows);

        return $this;
    }

    public function allowHtml(bool $allow = true): static
    {
        $this->allowHtml = $allow;

        return $this;
    }

    /**
     * @return list<string|callable>
     */
    public function getSanitizers(): array
    {
        $sanitizers = parent::getSanitizers();

        $sanitizers[] = function (mixed $value): mixed {
            if (! is_string($value)) {
                return $value;
            }

            if (strlen($value) > HtmlSanitizer::MAX_INPUT_BYTES) {
                return $value;
            }

            return $this->sanitizeMarkdown($value);
        };

        return $sanitizers;
    }

    public function getDehydrateCallback(): ?Closure
    {
        $custom = parent::getDehydrateCallback();

        return function (mixed $value, array $state = []) use ($custom): mixed {
            if (is_string($value)) {
                $value = $this->sanitizeMarkdown($value);
            }

            return $custom !== null ? $custom($value, $state) : $value;
        };
    }

    private function sanitizeMarkdown(string $value): string
    {
        $scope = $this->allowHtml ? '1' : '0';
        $inputKey = hash('sha256', $scope."\x1E".$value);

        if (isset($this->sanitizedMarkdownHashes[$inputKey])) {
            return $value;
        }

        $sanitizer = $this->htmlSanitizer ??= new HtmlSanitizer;
        $clean = $this->allowHtml
            ? $sanitizer->sanitizeMarkdownHtml($value)
            : $sanitizer->stripHtmlForMarkdown($value);

        if (count($this->sanitizedMarkdownHashes) >= 64) {
            $this->sanitizedMarkdownHashes = [];
        }

        $cleanKey = hash('sha256', $scope."\x1E".$clean);
        $this->sanitizedMarkdownHashes[$cleanKey] = true;

        return $clean;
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

        if (! in_array('string', $rules, true)) {
            $rules[] = 'string';
        }

        if ($this->maxLength !== null) {
            $rules[] = "max:{$this->maxLength}";
        }

        $rules[] = static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && strlen($value) > HtmlSanitizer::MAX_INPUT_BYTES) {
                $fail("The {$attribute} field must not exceed ".HtmlSanitizer::MAX_INPUT_BYTES.' bytes.');
            }
        };

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    public function toJsonSchemaProperty(): array
    {
        $schema = [
            'type' => 'string',
            'contentMediaType' => 'text/markdown',
        ];

        if ($this->maxLength !== null) {
            $schema['maxLength'] = $this->maxLength;
        }

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function generateFakeValue(int $seed, array $context = []): mixed
    {
        $sample = "# Sample Heading\n\nSome **bold** text.";

        if ($this->maxLength !== null && mb_strlen($sample) > $this->maxLength) {
            return mb_substr($sample, 0, $this->maxLength);
        }

        return $sample;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array{
     *     rule: string,
     *     severity: 'error'|'warning',
     *     path: string|null,
     *     message: string,
     *     meta: array<string, mixed>|stdClass,
     * }>
     */
    public function lintIssues(string $path, array $context = []): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'previewMode' => $this->previewMode,
            'toolbar' => $this->toolbar,
            'maxLength' => $this->maxLength,
            'rows' => $this->rows,
            'allowHtml' => $this->allowHtml,
        ];
    }
}
