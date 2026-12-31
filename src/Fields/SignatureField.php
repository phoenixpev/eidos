<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Closure;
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

    /** @var list<string> */
    private const array DRAWABLE_SVG_TAGS = ['path', 'polyline', 'line', 'circle', 'rect'];

    /** @var list<string> */
    private const array ALLOWED_PAYLOAD_KEYS = ['format', 'dataUrl', 'strokesCount', 'signedAt', 'typedName', 'consentText'];

    protected string $outputFormat = 'png';

    protected ?string $penColor = null;

    protected ?string $backgroundColor = null;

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

    public function penColor(?string $color = null): static
    {
        $this->penColor = $color;

        return $this;
    }

    public function backgroundColor(?string $color = null): static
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

            foreach (array_keys($value) as $key) {
                if (! is_string($key) || ! in_array($key, self::ALLOWED_PAYLOAD_KEYS, true)) {
                    $keyLabel = is_string($key) ? $key : (string) $key;
                    $fail($this->invalidSignatureMessage("The {$attribute} field contains unexpected key [{$keyLabel}]."));

                    return;
                }
            }

            $format = $value['format'] ?? null;
            if (! is_string($format) || $format !== $this->outputFormat) {
                $fail($this->invalidSignatureMessage("The {$attribute} field format must match [{$this->outputFormat}]."));

                return;
            }

            $dataUrl = $value['dataUrl'] ?? null;
            if (! is_string($dataUrl) || $dataUrl === '') {
                $fail($this->invalidSignatureMessage("The {$attribute} field dataUrl must be a non-empty base64 data URL."));
            } else {
                $this->validateDataUrl($attribute, $format, $dataUrl, $fail);
            }

            $strokesCount = $value['strokesCount'] ?? null;
            $hasValidStrokesCount = array_key_exists('strokesCount', $value) && is_int($strokesCount) && $strokesCount >= 0;
            if (! $hasValidStrokesCount) {
                $fail($this->invalidSignatureMessage("The {$attribute} field strokesCount must be a non-negative integer."));
            }

            $signedAt = $value['signedAt'] ?? null;
            if (! is_string($signedAt) || ! $this->isValidIsoTimestamp($signedAt)) {
                $fail($this->invalidSignatureMessage("The {$attribute} field signedAt must be a valid ISO-8601 timestamp."));
            }

            $typedName = $value['typedName'] ?? null;
            $hasTypedName = is_string($typedName) && trim($typedName) !== '';

            if ($hasValidStrokesCount && $strokesCount === 0 && ! $hasTypedName) {
                $fail($this->invalidSignatureMessage("The {$attribute} field must contain at least one stroke or a typed signer name."));
            }

            if ($this->requireTypedName) {
                if (! $hasTypedName) {
                    $fail($this->invalidSignatureMessage("The {$attribute} field requires a typed signer name."));
                }
            } elseif (array_key_exists('typedName', $value) && $typedName !== null && ! is_string($typedName)) {
                $fail($this->invalidSignatureMessage("The {$attribute} field typedName must be a string or null."));
            }

            if (array_key_exists('consentText', $value) && $value['consentText'] !== null && ! is_string($value['consentText'])) {
                $fail($this->invalidSignatureMessage("The {$attribute} field consentText must be a string or null."));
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
            $strokeColor = $this->penColor !== null && HtmlSanitizer::isValidSvgColor($this->penColor)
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

        if ($this->penColor !== null && ! HtmlSanitizer::isValidSvgColor($this->penColor, allowNamedColors: false)) {
            $issues[] = [
                'rule' => 'signature_invalid_pen_color',
                'severity' => 'warning',
                'path' => $path,
                'message' => "Signature field [{$path}] has an unrecognized penColor [{$this->penColor}].",
                'meta' => ['penColor' => $this->penColor],
            ];
        }

        if ($this->backgroundColor !== null && ! HtmlSanitizer::isValidSvgColor($this->backgroundColor, allowNamedColors: false)) {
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
        $props = [
            'outputFormat' => $this->outputFormat,
        ];

        if ($this->penColor !== null) {
            $props['penColor'] = $this->penColor;
        }

        if ($this->backgroundColor !== null) {
            $props['backgroundColor'] = $this->backgroundColor;
        }

        $props['width'] = $this->width;
        $props['height'] = $this->height;
        $props['consentText'] = $this->consentText;
        $props['requireTypedName'] = $this->requireTypedName;

        return $props;
    }

    private function validateDataUrl(string $attribute, string $format, string $dataUrl, Closure $fail): void
    {
        $pattern = $format === 'png'
            ? '/^data:image\/png;base64,([A-Za-z0-9+\/]+={0,2})\z/i'
            : '/^data:image\/svg\+xml;base64,([A-Za-z0-9+\/]+={0,2})\z/i';

        if (preg_match($pattern, $dataUrl, $matches) !== 1) {
            $fail($this->invalidSignatureMessage("The {$attribute} field dataUrl must be a valid base64 {$format} data URL."));

            return;
        }

        $base64 = $matches[1];
        if (strlen($base64) > self::MAX_BASE64_LENGTH) {
            $fail($this->invalidSignatureMessage("The {$attribute} field signature exceeds the 512 KB limit."));

            return;
        }

        $decoded = base64_decode($base64, true);
        if (! is_string($decoded) || $decoded === '') {
            $fail($this->invalidSignatureMessage("The {$attribute} field dataUrl contains invalid base64 data."));

            return;
        }

        if (strlen($decoded) > self::MAX_DECODED_BYTES) {
            $fail($this->invalidSignatureMessage("The {$attribute} field signature exceeds the 512 KB limit."));

            return;
        }

        if ($format === 'png') {
            if (! str_starts_with($decoded, self::PNG_MAGIC_BYTES)) {
                $fail($this->invalidSignatureMessage("The {$attribute} field PNG signature has invalid PNG magic bytes."));
            }

            return;
        }

        $svgError = $this->validateRawSignatureSvg($decoded);
        if ($svgError !== null) {
            $fail($this->invalidSignatureMessage("The {$attribute} field SVG signature is invalid: {$svgError}"));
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

        $drawableCount = 0;
        $treeError = $this->validateSvgElement($root, 0, isRoot: true, drawableCount: $drawableCount);
        if ($treeError !== null) {
            return $treeError;
        }

        if ($drawableCount === 0) {
            return 'SVG must contain at least one drawable vector element.';
        }

        try {
            (new HtmlSanitizer)->sanitizeSignatureSvg($svg);
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage();
        }

        return null;
    }

    private function validateSvgElement(DOMElement $element, int $depth, bool $isRoot, int &$drawableCount): ?string
    {
        if ($depth > self::MAX_SVG_DEPTH) {
            return 'SVG nesting depth exceeds maximum allowed.';
        }

        $tag = $element->localName;
        if (
            $tag === null
            || ! array_key_exists($tag, HtmlSanitizer::ALLOWED_SVG_TAGS)
            || $element->prefix !== ''
            || ($tag === 'svg' && ! $isRoot)
            || ($element->namespaceURI !== null && $element->namespaceURI !== '' && $element->namespaceURI !== self::SVG_NAMESPACE)
        ) {
            return "disallowed SVG element <{$tag}>.";
        }

        $allowedAttrs = HtmlSanitizer::ALLOWED_SVG_TAGS[$tag];

        foreach ($element->attributes as $attr) {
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

        if (in_array($tag, self::DRAWABLE_SVG_TAGS, true) && $this->isDrawableSvgElement($tag, $element)) {
            $drawableCount++;
        }

        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $childError = $this->validateSvgElement($child, $depth + 1, isRoot: false, drawableCount: $drawableCount);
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

    private function isDrawableSvgElement(string $tag, DOMElement $element): bool
    {
        return match ($tag) {
            'path' => $element->hasAttribute('d') && trim($element->getAttribute('d')) !== '',
            'polyline' => $element->hasAttribute('points') && trim($element->getAttribute('points')) !== '',
            'line' => $element->hasAttribute('x1') && $element->hasAttribute('y1') && $element->hasAttribute('x2') && $element->hasAttribute('y2'),
            'circle' => $element->hasAttribute('r') && is_numeric(trim($element->getAttribute('r'))) && (float) trim($element->getAttribute('r')) > 0.0,
            'rect' => $element->hasAttribute('width')
                && is_numeric(trim($element->getAttribute('width')))
                && (float) trim($element->getAttribute('width')) > 0.0
                && $element->hasAttribute('height')
                && is_numeric(trim($element->getAttribute('height')))
                && (float) trim($element->getAttribute('height')) > 0.0,
            default => false,
        };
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
            'aria-label' => $trimmed !== '' && mb_strlen($trimmed) <= 256 && preg_match('/\p{C}/u', $trimmed) !== 1,
            'd' => preg_match('/^[MmLlHhVvCcSsQqTtAaZz0-9eE.,+\-\s]*\z/', $value) === 1,
            'points' => preg_match('/^[0-9eE.,+\-\s]*\z/', $value) === 1,
            'viewBox' => preg_match('/^\s*-?\d+(?:\.\d+)?[\s,]+-?\d+(?:\.\d+)?[\s,]+\d+(?:\.\d+)?[\s,]+\d+(?:\.\d+)?\s*\z/', $value) === 1,
            'width', 'height', 'stroke-width' => preg_match('/^\d+(?:\.\d+)?(?:px)?\z/i', $trimmed) === 1,
            'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry' => preg_match('/^-?\d+(?:\.\d+)?\z/', $trimmed) === 1,
            'opacity', 'stroke-opacity', 'fill-opacity' => is_numeric($trimmed) && is_finite((float) $trimmed) && (float) $trimmed >= 0.0 && (float) $trimmed <= 1.0,
            'stroke-linecap' => in_array($trimmed, ['butt', 'round', 'square'], true),
            'stroke-linejoin' => in_array($trimmed, ['miter', 'round', 'bevel', 'arcs', 'miter-clip'], true),
            'fill', 'stroke' => HtmlSanitizer::isValidSvgColor($value),
            default => false,
        };
    }

    private function invalidSignatureMessage(string $fallback): string
    {
        $key = 'form-builder::form-builder.errors.invalid_signature';
        $translated = trans($key);

        return is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : $fallback;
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
