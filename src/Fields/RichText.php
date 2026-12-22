<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Closure;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Contracts\ProvidesFakeData;
use Eidos\Forms\Contracts\ProvidesJsonSchema;
use Eidos\Forms\Contracts\ProvidesLintChecks;
use Eidos\Forms\Fields\Traits\HasModeration;
use Eidos\Forms\Support\HtmlSanitizer;
use InvalidArgumentException;
use stdClass;

class RichText extends AbstractField implements ProvidesFakeData, ProvidesJsonSchema, ProvidesLintChecks
{
    use HasModeration;

    /** @var list<string> */
    protected array $toolbar = [
        'bold',
        'italic',
        'underline',
        'strike',
        'heading',
        'ul',
        'ol',
        'blockquote',
        'code',
        'link',
    ];

    /** @var list<string>|null */
    protected ?array $allowedTags = null;

    protected bool $allowImages = true;

    protected int $maxImageWidth = 1200;

    protected int $minImageWidth = 120;

    protected OptionProviderContract|string|null $mentionsProvider = null;

    protected string $mentionsTrigger = '@';

    protected int $mentionsMinChars = 1;

    protected int $mentionsDebounceMs = 200;

    private ?HtmlSanitizer $htmlSanitizer = null;

    /** @var array<string, true> */
    private array $sanitizedHtmlHashes = [];

    public function getComponent(): string
    {
        return 'rich-text';
    }

    /**
     * @param  array<string>  $toolbar
     */
    public function toolbar(array $toolbar): static
    {
        $this->toolbar = array_values($toolbar);

        return $this;
    }

    /**
     * @param  array<string>|null  $tags
     */
    public function allowedTags(?array $tags): static
    {
        $this->allowedTags = $tags !== null ? array_values($tags) : null;

        return $this;
    }

    /**
     * @return list<string>|null
     */
    public function getAllowedTags(): ?array
    {
        return $this->allowedTags;
    }

    public function allowImages(bool $allow = true): static
    {
        $this->allowImages = $allow;

        return $this;
    }

    public function maxImageWidth(int $max = 1200): static
    {
        $this->maxImageWidth = max(1, $max);

        return $this;
    }

    public function minImageWidth(int $min = 120): static
    {
        $this->minImageWidth = max(1, $min);

        return $this;
    }

    public function mentions(
        OptionProviderContract|string $provider,
        string $trigger = '@',
        int $minChars = 1,
        int $debounceMs = 200,
    ): static {
        if (trim($trigger) === '') {
            throw new InvalidArgumentException('RichText mentions trigger must be a non-empty string.');
        }

        $this->mentionsProvider = $provider;
        $this->mentionsTrigger = $trigger;
        $this->mentionsMinChars = max(0, $minChars);
        $this->mentionsDebounceMs = max(0, $debounceMs);

        return $this;
    }

    public function getMentionsProvider(): OptionProviderContract|string|null
    {
        return $this->mentionsProvider;
    }

    public function getMentionsTrigger(): string
    {
        return $this->mentionsTrigger;
    }

    public function getMentionsMinChars(): int
    {
        return $this->mentionsMinChars;
    }

    public function getMentionsDebounceMs(): int
    {
        return $this->mentionsDebounceMs;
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

            if (strlen($value) > HtmlSanitizer::MAX_INPUT_BYTES || HtmlSanitizer::exceedsMaxNestingDepth($value)) {
                return $value;
            }

            return $this->sanitizeHtml($value);
        };

        return $sanitizers;
    }

    public function getDehydrateCallback(): ?Closure
    {
        $custom = parent::getDehydrateCallback();

        return function (mixed $value, array $state = []) use ($custom): mixed {
            if (is_string($value)) {
                $value = $this->sanitizeHtml($value);
            }

            return $custom !== null ? $custom($value, $state) : $value;
        };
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

        $rules[] = static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }

            if (strlen($value) > HtmlSanitizer::MAX_INPUT_BYTES) {
                $fail("The {$attribute} field must not exceed ".HtmlSanitizer::MAX_INPUT_BYTES.' bytes.');

                return;
            }

            if (HtmlSanitizer::exceedsMaxNestingDepth($value)) {
                $fail("The {$attribute} field must not exceed ".HtmlSanitizer::MAX_RAW_NESTING_DEPTH.' levels of nested HTML tags.');
            }
        };

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    public function toJsonSchemaProperty(): array
    {
        return [
            'type' => 'string',
            'contentMediaType' => 'text/html',
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function generateFakeValue(int $seed, array $context = []): mixed
    {
        $sample = '<p>Sample rich text content.</p>';

        if ($this->effectiveAllowedTags() !== null) {
            return $this->sanitizeHtml($sample);
        }

        return $sample;
    }

    /**
     * Resolve effective allowlisted tags, removing `img` whenever `allowImages` is false.
     *
     * @return list<string>|null
     */
    protected function effectiveAllowedTags(): ?array
    {
        if ($this->allowImages) {
            return $this->allowedTags;
        }

        $base = $this->allowedTags ?? HtmlSanitizer::defaultAllowedTagNames();

        return array_values(array_filter(
            $base,
            static fn (string $tag): bool => strtolower(trim($tag)) !== 'img',
        ));
    }

    private function sanitizeHtml(string $html): string
    {
        $effectiveTags = $this->effectiveAllowedTags();
        $scope = $effectiveTags === null ? '*' : implode("\0", $effectiveTags);
        $inputKey = hash('sha256', $scope."\x1E".$html);

        if (isset($this->sanitizedHtmlHashes[$inputKey])) {
            return $html;
        }

        $clean = ($this->htmlSanitizer ??= new HtmlSanitizer)->sanitize($html, $effectiveTags);

        if (count($this->sanitizedHtmlHashes) >= 64) {
            $this->sanitizedHtmlHashes = [];
        }

        $cleanKey = hash('sha256', $scope."\x1E".$clean);
        $this->sanitizedHtmlHashes[$cleanKey] = true;

        return $clean;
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
        $issues = [];

        if ($this->minImageWidth > $this->maxImageWidth) {
            $issues[] = [
                'rule' => 'richtext_invalid_image_width_bounds',
                'severity' => 'warning',
                'path' => $path,
                'message' => "RichText field [{$path}] has minImageWidth ({$this->minImageWidth}) greater than maxImageWidth ({$this->maxImageWidth}).",
                'meta' => [
                    'minImageWidth' => $this->minImageWidth,
                    'maxImageWidth' => $this->maxImageWidth,
                ],
            ];
        }

        if (is_string($this->mentionsProvider)) {
            if (! class_exists($this->mentionsProvider) || ! is_a($this->mentionsProvider, OptionProviderContract::class, true)) {
                $issues[] = [
                    'rule' => 'richtext_unknown_mention_provider',
                    'severity' => 'warning',
                    'path' => $path,
                    'message' => "RichText field [{$path}] references unknown or invalid mention provider [{$this->mentionsProvider}].",
                    'meta' => [
                        'provider' => $this->mentionsProvider,
                    ],
                ];
            }
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        $mentions = null;
        if ($this->mentionsProvider !== null) {
            $endpoint = isset($context['mentionsEndpoint']) && is_string($context['mentionsEndpoint'])
                ? $context['mentionsEndpoint']
                : '';

            $mentions = [
                'endpoint' => $endpoint,
                'trigger' => $this->mentionsTrigger,
                'minChars' => $this->mentionsMinChars,
                'debounceMs' => $this->mentionsDebounceMs,
            ];
        }

        return [
            'toolbar' => $this->toolbar,
            'allowedTags' => $this->allowedTags,
            'allowImages' => $this->allowImages,
            'maxImageWidth' => $this->maxImageWidth,
            'minImageWidth' => $this->minImageWidth,
            'mentions' => $mentions,
        ];
    }
}
