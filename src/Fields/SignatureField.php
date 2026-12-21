<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Closure;
use DOMAttr;
use DOMCdataSection;
use DOMComment;
use DOMDocument;
use DOMElement;
use DOMEntityReference;
use DOMProcessingInstruction;
use DOMText;
use Eidos\Forms\Contracts\ProvidesFakeData;
use Eidos\Forms\Contracts\ProvidesJsonSchema;
use Eidos\Forms\Contracts\ProvidesLintChecks;
use Eidos\Forms\Support\HtmlSanitizer;
use InvalidArgumentException;
use stdClass;

class SignatureField extends AbstractField implements ProvidesFakeData, ProvidesJsonSchema, ProvidesLintChecks
{
    /** @var list<string> */
    private const array ALLOWED_FORMATS = ['png', 'svg'];

    private const int MAX_DECODED_BYTES = 524_288;

    private const int MAX_BASE64_LENGTH = 700_000;

    private const int MAX_SVG_DEPTH = 32;

    private const string PNG_MAGIC_BYTES = "\x89PNG\r\n\x1a\n";

    private const string SVG_NAMESPACE = 'http://www.w3.org/2000/svg';

    private const string FAKE_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private const string SAFE_COLOR_PATTERN = '/^(?:none|currentColor|transparent|#[0-9a-fA-F]{3,8}|[a-zA-Z]{3,24}|rgba?\([\d.,\s%]+\)|hsla?\([\d.,\s%]+\))\z/i';

    private const string SAFE_PROP_COLOR_PATTERN = '/^(?:none|transparent|#[0-9a-f]{3,4}|#[0-9a-f]{6}|#[0-9a-f]{8}|rgba?\(\s*\d{1,3}(?:\.\d+)?%?(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%?(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%?(?:\s*(?:,|\/)\s*(?:0|1|0?\.\d+|\d{1,3}%))?\s*\)|hsla?\(\s*-?\d+(?:\.\d+)?(?:deg|rad|grad|turn)?(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%(?:\s*(?:,|\/)\s*(?:0|1|0?\.\d+|\d{1,3}%))?\s*\)|oklch\(\s*\d+(?:\.\d+)?%?\s+\d+(?:\.\d+)?\s+-?\d+(?:\.\d+)?(?:deg|rad|grad|turn)?(?:\s*\/\s*(?:0|1|0?\.\d+|\d{1,3}%))?\s*\))\z/i';

    /** @var array<string, list<string>> */
    private const array ALLOWED_SVG_TAGS = [
        'svg' => ['viewBox', 'width', 'height', 'xmlns', 'fill', 'stroke', 'role', 'aria-label'],
        'g' => ['fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity'],
        'path' => ['d', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity', 'stroke-opacity', 'fill-opacity'],
        'polyline' => ['points', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity'],
        'line' => ['x1', 'y1', 'x2', 'y2', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity'],
        'circle' => ['cx', 'cy', 'r', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity'],
        'rect' => ['x', 'y', 'width', 'height', 'rx', 'ry', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity'],
    ];

    protected string $outputFormat = 'png';

    protected string $penColor = '#0f172a';

    protected string $backgroundColor = '#ffffff';

    protected int $width = 480;

    protected int $height = 180;

    protected ?string $consentText = null;

    protected bool $requireTypedName = false;

    public function getComponent(): string
    {
        return 'signature';
    }

    public function outputFormat(string $format = 'png'): static
    {
        if (! in_array($format, self::ALLOWED_FORMATS, true)) {
            throw new InvalidArgumentException("Invalid signature outputFormat [{$format}]. Expected 'png' or 'svg'.");
        }

        $this->outputFormat = $format;

        return $this;
    }

    public function penColor(string $color = '#0f172a'): static
    {
        $this->penColor = $color;

        return $this;
    }

    public function backgroundColor(string $color = '#ffffff'): static
    {
        $this->backgroundColor = $color;

        return $this;
    }

    public function width(int $w = 480): static
    {
        $this->width = max(1, $w);

        return $this;
    }

    public function height(int $h = 180): static
    {
        $this->height = max(1, $h);

        return $this;
    }

    public function consentText(?string $text): static
    {
        $this->consentText = $text;

        return $this;
    }

    public function requireTypedName(bool $require = true): static
    {
        $this->requireTypedName = $require;

        return $this;
    }

    public function getDehydrateCallback(): ?Closure
    {
        $custom = parent::getDehydrateCallback();

        return static function (mixed $value, array $state = []) use ($custom): mixed {
            if (
                is_array($value)
                && ($value['format'] ?? null) === 'svg'
                && isset($value['dataUrl'])
                && is_string($value['dataUrl'])
                && preg_match('/^data:image\/svg\+xml;base64,([A-Za-z0-9+\/]+={0,2})\z/i', $value['dataUrl'], $matches) === 1
                && strlen($matches[1]) <= self::MAX_BASE64_LENGTH
            ) {
                $decoded = base64_decode($matches[1], true);
                if (is_string($decoded) && $decoded !== '' && strlen($decoded) <= self::MAX_DECODED_BYTES) {
                    try {
                        $cleanSvg = (new HtmlSanitizer)->sanitizeSignatureSvg($decoded);
                        $value['dataUrl'] = 'data:image/svg+xml;base64,'.base64_encode($cleanSvg);
                    } catch (InvalidArgumentException) {
                        // Leave payload unchanged when invalid so validation remains authoritative.
                    }
                }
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

        if (! in_array('array', $rules, true)) {
            $rules[] = 'array';
        }

        $rules[] = function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_array($value)) {
                return;
            }

            $format = $value['format'] ?? null;
            if (! is_string($format) || $format !== $this->outputFormat) {
                $fail("The {$attribute} field format must match [{$this->outputFormat}].");

                return;
            }

            $dataUrl = $value['dataUrl'] ?? null;
            if (! is_string($dataUrl) || $dataUrl === '') {
                $fail("The {$attribute} field dataUrl must be a non-empty base64 data URL.");
            } else {
                $this->validateDataUrl($attribute, $format, $dataUrl, $fail);
            }

            if (! array_key_exists('strokesCount', $value) || ! is_int($value['strokesCount']) || $value['strokesCount'] < 0) {
                $fail("The {$attribute} field strokesCount must be a non-negative integer.");
            }

            $signedAt = $value['signedAt'] ?? null;
            if (! is_string($signedAt) || ! $this->isValidIsoTimestamp($signedAt)) {
                $fail("The {$attribute} field signedAt must be a valid ISO-8601 timestamp.");
            }

            if ($this->requireTypedName) {
                $typedName = $value['typedName'] ?? null;
                if (! is_string($typedName) || trim($typedName) === '') {
                    $fail("The {$attribute} field requires a typed signer name.");
                }
            } elseif (array_key_exists('typedName', $value) && $value['typedName'] !== null && ! is_string($value['typedName'])) {
                $fail("The {$attribute} field typedName must be a string or null.");
            }

            if (array_key_exists('consentText', $value) && $value['consentText'] !== null && ! is_string($value['consentText'])) {
                $fail("The {$attribute} field consentText must be a string or null.");
            }
        };

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    public function toJsonSchemaProperty(): array
    {
        $required = ['format', 'dataUrl', 'strokesCount', 'signedAt'];
        if ($this->requireTypedName) {
            $required[] = 'typedName';
        }

        return [
            'type' => 'object',
            'properties' => [
                'format' => ['const' => $this->outputFormat],
                'dataUrl' => ['type' => 'string'],
                'strokesCount' => ['type' => 'integer', 'minimum' => 0],
                'signedAt' => ['type' => 'string', 'format' => 'date-time'],
                'typedName' => $this->requireTypedName
                    ? ['type' => 'string', 'minLength' => 1]
                    : ['type' => ['string', 'null']],
                'consentText' => ['type' => ['string', 'null']],
            ],
            'required' => $required,
            'additionalProperties' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function generateFakeValue(int $seed, array $context = []): mixed
    {
        if ($this->outputFormat === 'svg') {
            $strokeColor = preg_match(self::SAFE_COLOR_PATTERN, trim($this->penColor)) === 1
                ? trim($this->penColor)
                : '#0f172a';
            $svg = sprintf(
                '<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d"><path d="M20 120 L120 60 L220 110" fill="none" stroke="%s" stroke-width="2" /></svg>',
                $this->width,
                $this->height,
                $this->width,
                $this->height,
                $strokeColor,
            );
            $dataUrl = 'data:image/svg+xml;base64,'.base64_encode($svg);
        } else {
            $dataUrl = 'data:image/png;base64,'.self::FAKE_PNG_BASE64;
        }

        return [
            'format' => $this->outputFormat,
            'dataUrl' => $dataUrl,
            'strokesCount' => 1,
            'signedAt' => '2026-06-15T12:00:00Z',
            'typedName' => $this->requireTypedName ? 'Sample Signer' : null,
            'consentText' => $this->consentText,
        ];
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

        if (preg_match(self::SAFE_PROP_COLOR_PATTERN, trim($this->penColor)) !== 1) {
            $issues[] = [
                'rule' => 'signature_invalid_pen_color',
                'severity' => 'warning',
                'path' => $path,
                'message' => "Signature field [{$path}] has an unrecognized penColor [{$this->penColor}].",
                'meta' => ['penColor' => $this->penColor],
            ];
        }

        if (preg_match(self::SAFE_PROP_COLOR_PATTERN, trim($this->backgroundColor)) !== 1) {
            $issues[] = [
                'rule' => 'signature_invalid_background_color',
                'severity' => 'warning',
                'path' => $path,
                'message' => "Signature field [{$path}] has an unrecognized backgroundColor [{$this->backgroundColor}].",
                'meta' => ['backgroundColor' => $this->backgroundColor],
            ];
        }

        if ($this->width < 120 || $this->height < 60) {
            $issues[] = [
                'rule' => 'signature_small_dimensions',
                'severity' => 'warning',
                'path' => $path,
                'message' => "Signature field [{$path}] dimensions ({$this->width}x{$this->height}) are below recommended minimum (120x60).",
                'meta' => [
                    'width' => $this->width,
                    'height' => $this->height,
                ],
            ];
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'outputFormat' => $this->outputFormat,
            'penColor' => $this->penColor,
            'backgroundColor' => $this->backgroundColor,
            'width' => $this->width,
            'height' => $this->height,
            'consentText' => $this->consentText,
            'requireTypedName' => $this->requireTypedName,
        ];
    }

    private function validateDataUrl(string $attribute, string $format, string $dataUrl, Closure $fail): void
    {
        $pattern = $format === 'png'
            ? '/^data:image\/png;base64,([A-Za-z0-9+\/]+={0,2})\z/i'
            : '/^data:image\/svg\+xml;base64,([A-Za-z0-9+\/]+={0,2})\z/i';

        if (preg_match($pattern, $dataUrl, $matches) !== 1) {
            $fail("The {$attribute} field dataUrl must be a valid base64 {$format} data URL.");

            return;
        }

        $base64 = $matches[1];
        if (strlen($base64) > self::MAX_BASE64_LENGTH) {
            $fail("The {$attribute} field signature exceeds the 512 KB limit.");

            return;
        }

        $decoded = base64_decode($base64, true);
        if (! is_string($decoded) || $decoded === '') {
            $fail("The {$attribute} field dataUrl contains invalid base64 data.");

            return;
        }

        if (strlen($decoded) > self::MAX_DECODED_BYTES) {
            $fail("The {$attribute} field signature exceeds the 512 KB limit.");

            return;
        }

        if ($format === 'png') {
            if (! str_starts_with($decoded, self::PNG_MAGIC_BYTES)) {
                $fail("The {$attribute} field PNG signature has invalid PNG magic bytes.");
            }

            return;
        }

        $svgError = $this->validateRawSignatureSvg($decoded);
        if ($svgError !== null) {
            $fail("The {$attribute} field SVG signature is invalid: {$svgError}");
        }
    }

    private function validateRawSignatureSvg(string $svg): ?string
    {
        if (trim($svg) === '') {
            return 'payload must not be empty.';
        }

        if (str_contains($svg, "\0") || ! mb_check_encoding($svg, 'UTF-8')) {
            return 'payload contains invalid encoding.';
        }

        if (preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $svg) === 1) {
            return 'DOCTYPE and ENTITY declarations are not permitted.';
        }

        if (preg_match('/<\?\s*xml-stylesheet\b/i', $svg) === 1) {
            return 'xml-stylesheet processing instructions are not permitted.';
        }

        $previousErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $document = new DOMDocument('1.0', 'UTF-8');
            $loaded = $document->loadXML(trim($svg), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $errors = libxml_get_errors();
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previousErrors);
        }

        if (! $loaded || $errors !== [] || $document->doctype !== null) {
            return 'payload is not valid XML.';
        }

        $root = $document->documentElement;
        if (! $root instanceof DOMElement || $root->localName !== 'svg' || $root->prefix !== '') {
            return 'root element must be <svg>.';
        }

        $rootNamespace = $root->namespaceURI;
        if ($rootNamespace !== null && $rootNamespace !== '' && $rootNamespace !== self::SVG_NAMESPACE) {
            return 'root element uses an invalid XML namespace.';
        }

        $treeError = $this->validateSvgElement($root, 0, isRoot: true);
        if ($treeError !== null) {
            return $treeError;
        }

        try {
            (new HtmlSanitizer)->sanitizeSignatureSvg($svg);
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage();
        }

        return null;
    }

    private function validateSvgElement(DOMElement $element, int $depth, bool $isRoot): ?string
    {
        if ($depth > self::MAX_SVG_DEPTH) {
            return 'SVG nesting depth exceeds maximum allowed.';
        }

        $tag = $element->localName;
        if (
            ! array_key_exists($tag, self::ALLOWED_SVG_TAGS)
            || $element->prefix !== ''
            || ($tag === 'svg' && ! $isRoot)
            || ($element->namespaceURI !== null && $element->namespaceURI !== '' && $element->namespaceURI !== self::SVG_NAMESPACE)
        ) {
            return "disallowed SVG element <{$tag}>.";
        }

        $allowedAttrs = self::ALLOWED_SVG_TAGS[$tag];

        foreach ($element->attributes as $attr) {
            if (! $attr instanceof DOMAttr) {
                continue;
            }

            $attrName = $attr->nodeName;
            $lower = strtolower($attrName);

            if (
                str_starts_with($lower, 'on')
                || in_array($lower, ['href', 'xlink:href', 'style', 'src', 'srcdoc', 'formaction'], true)
                || str_starts_with($lower, 'xmlns:')
                || ! in_array($attrName, $allowedAttrs, true)
            ) {
                return "disallowed SVG attribute [{$attrName}].";
            }

            if (! $this->isValidSvgAttributeValue($attrName, $attr->value)) {
                return "invalid SVG attribute value for [{$attrName}].";
            }
        }

        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $childError = $this->validateSvgElement($child, $depth + 1, isRoot: false);
                if ($childError !== null) {
                    return $childError;
                }

                continue;
            }

            if ($child instanceof DOMProcessingInstruction || $child instanceof DOMEntityReference || $child instanceof DOMComment || $child instanceof DOMCdataSection) {
                return 'disallowed XML node inside signature SVG.';
            }

            if ($child instanceof DOMText && trim($child->nodeValue ?? '') !== '') {
                return 'unexpected text content inside signature SVG.';
            }
        }

        return null;
    }

    private function isValidSvgAttributeValue(string $name, string $value): bool
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return false;
        }

        if (preg_match('/(?:url|expression)\s*\(|(?:javascript|vbscript|data)\s*:/i', $value) === 1) {
            return false;
        }

        $trimmed = trim($value);

        return match ($name) {
            'xmlns' => $value === self::SVG_NAMESPACE,
            'role' => $trimmed === 'img',
            'aria-label' => $trimmed !== '' && mb_strlen($trimmed) <= 256,
            'd' => preg_match('/^[MmLlHhVvCcSsQqTtAaZz0-9eE.,+\-\s]*\z/', $value) === 1,
            'points' => preg_match('/^[0-9eE.,+\-\s]*\z/', $value) === 1,
            'viewBox' => preg_match('/^\s*-?\d+(?:\.\d+)?[\s,]+-?\d+(?:\.\d+)?[\s,]+\d+(?:\.\d+)?[\s,]+\d+(?:\.\d+)?\s*\z/', $value) === 1,
            'width', 'height', 'stroke-width' => preg_match('/^\d+(?:\.\d+)?(?:px)?\z/i', $trimmed) === 1,
            'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry' => preg_match('/^-?\d+(?:\.\d+)?\z/', $trimmed) === 1,
            'opacity', 'stroke-opacity', 'fill-opacity' => is_numeric($trimmed) && (float) $trimmed >= 0.0 && (float) $trimmed <= 1.0,
            'stroke-linecap' => in_array($trimmed, ['butt', 'round', 'square'], true),
            'stroke-linejoin' => in_array($trimmed, ['miter', 'round', 'bevel', 'arcs', 'miter-clip'], true),
            'fill', 'stroke' => $trimmed !== '' && preg_match(self::SAFE_COLOR_PATTERN, $trimmed) === 1,
            default => false,
        };
    }

    private function isValidIsoTimestamp(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,9})?(Z|([+\-])(\d{2}):(\d{2}))\z/', $value, $matches) !== 1) {
            return false;
        }

        if (! checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            return false;
        }

        if ((int) $matches[4] > 23 || (int) $matches[5] > 59 || (int) $matches[6] > 59) {
            return false;
        }

        if ($matches[7] !== 'Z') {
            if (! isset($matches[9], $matches[10])) {
                return false;
            }

            if ((int) $matches[9] > 23 || (int) $matches[10] > 59) {
                return false;
            }
        }

        return true;
    }
}
