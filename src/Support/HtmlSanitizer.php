<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Dom\Element as Html5Element;
use Dom\HTMLDocument;
use Dom\Node as Html5Node;
use Dom\Text as Html5Text;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use InvalidArgumentException;

final class HtmlSanitizer
{
    public const int MAX_INPUT_BYTES = 2_000_000;

    public const int MAX_RAW_NESTING_DEPTH = 256;

    private const int MAX_URL_LENGTH = 2048;

    private const int MAX_DATA_IMAGE_LENGTH = 1_500_000;

    private const int MAX_DOM_DEPTH = 64;

    private const int MAX_SVG_DEPTH = 32;

    private const int MAX_SVG_BYTES = 524_288;

    private const int MAX_MARKDOWN_STRIP_PASSES = 16;

    private const int MAX_HTML_FRAGMENTS = 2_048;

    private const int MAX_PER_FRAGMENT_FALLBACK = 32;

    private const string SAFE_AUTOLINK_PATTERN = '/(*NO_START_OPT)\G<(https?:\/\/[^\s<>"\'`\\\\]+|mailto:[^\s<>"\'`@\\\\]+@[^\s<>"\'`\\\\]+)>/iA';

    private const string EMAIL_AUTOLINK_PATTERN = '/(*NO_START_OPT)\G<([A-Za-z0-9.!#$%&\'*+\/=?^_{|}~-]++@[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*)>/A';

    private const string HTML_TAG_PATTERN = '/(*NO_START_OPT)\G<(\/?)([A-Za-z][^\s\/><]*+)([\s\/>])/A';

    private const string COLON_SCHEME_PATTERN = '/(*NO_START_OPT)\G<[A-Za-z][A-Za-z0-9+.\-]*+:/A';

    private const string STANDARD_TAG_NAME_PATTERN = '/^[a-z][a-z0-9\-]*\z/';

    private const string SVG_NAMESPACE = 'http://www.w3.org/2000/svg';

    private const string XHTML_NAMESPACE = 'http://www.w3.org/1999/xhtml';

    private const string SAFE_SVG_COLOR_PATTERN = '/^(?:none|currentColor|transparent|#[0-9a-f]{3,4}|#[0-9a-f]{6}|#[0-9a-f]{8}|rgba?\(\s*\d{1,3}(?:\.\d+)?%?(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%?(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%?(?:\s*(?:,|\/)\s*(?:0|1|0?\.\d+|\d{1,3}%))?\s*\)|hsla?\(\s*-?\d+(?:\.\d+)?(?:deg|rad|grad|turn)?(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%(?:\s*(?:,|\/)\s*(?:0|1|0?\.\d+|\d{1,3}%))?\s*\)|oklch\(\s*\d+(?:\.\d+)?%?\s+\d+(?:\.\d+)?\s+-?\d+(?:\.\d+)?(?:deg|rad|grad|turn)?(?:\s*\/\s*(?:0|1|0?\.\d+|\d{1,3}%))?\s*\))\z/i';

    /** @var array<string, list<string>> */
    public const array ALLOWED_SVG_TAGS = [
        'svg' => ['viewBox', 'width', 'height', 'xmlns', 'fill', 'stroke', 'role', 'aria-label'],
        'g' => ['fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity', 'stroke-opacity', 'fill-opacity'],
        'path' => ['d', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity', 'stroke-opacity', 'fill-opacity'],
        'polyline' => ['points', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity', 'stroke-opacity', 'fill-opacity'],
        'line' => ['x1', 'y1', 'x2', 'y2', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity', 'stroke-opacity', 'fill-opacity'],
        'circle' => ['cx', 'cy', 'r', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity', 'stroke-opacity', 'fill-opacity'],
        'rect' => ['x', 'y', 'width', 'height', 'rx', 'ry', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity', 'stroke-opacity', 'fill-opacity'],
    ];

    /** @var list<string> */
    private const array DRAWABLE_SVG_TAGS = [
        'path',
        'polyline',
        'line',
        'circle',
        'rect',
    ];

    /** @var array<string, list<string>> */
    private const ALLOWED_TAGS = [
        'p' => [],
        'br' => [],
        'hr' => [],
        'strong' => [],
        'b' => [],
        'em' => [],
        'i' => [],
        'u' => [],
        's' => [],
        'code' => [],
        'pre' => [],
        'blockquote' => [],
        'ul' => [],
        'ol' => [],
        'li' => [],
        'h1' => [],
        'h2' => [],
        'h3' => [],
        'h4' => [],
        'h5' => [],
        'h6' => [],
        'a' => ['href', 'title', 'target', 'rel'],
        'img' => ['src', 'alt', 'title', 'width', 'height'],
        'span' => ['data-mention-id', 'data-mention-label', 'class'],
    ];

    /** @var list<string> */
    private const DROP_WITH_CONTENT_TAGS = [
        'script',
        'style',
        'iframe',
        'frame',
        'frameset',
        'object',
        'embed',
        'applet',
        'svg',
        'math',
        'form',
        'input',
        'button',
        'select',
        'option',
        'optgroup',
        'textarea',
        'title',
        'meta',
        'link',
        'base',
        'head',
        'template',
        'noscript',
        'noembed',
        'noframes',
        'xmp',
        'plaintext',
        'audio',
        'video',
        'source',
        'track',
        'canvas',
    ];

    /** @var list<string> */
    private const MARKDOWN_VOID_TAGS = [
        'embed',
        'input',
        'meta',
        'link',
        'base',
        'br',
        'hr',
        'img',
        'area',
        'col',
        'param',
        'source',
        'track',
        'wbr',
    ];

    /** @var array<string, true> */
    private const array HTML5_SCOPE_BARRIERS = [
        'table' => true,
        'td' => true,
        'th' => true,
        'caption' => true,
        'object' => true,
        'template' => true,
        'applet' => true,
        'marquee' => true,
    ];

    /** @var list<string> */
    private const ALLOWED_REL_TOKENS = [
        'nofollow',
        'noopener',
        'noreferrer',
        'ugc',
        'sponsored',
    ];

    /**
     * Return the master allowlist of safe rich-text HTML tag names.
     *
     * @return list<string>
     */
    public static function defaultAllowedTagNames(): array
    {
        return array_keys(self::ALLOWED_TAGS);
    }

    /**
     * Validate a color value for signature SVG attributes or styling props.
     */
    public static function isValidSvgColor(string $value, bool $allowNamedColors = true): bool
    {
        $trimmed = trim($value);
        if ($trimmed === '' || strlen($trimmed) > 64) {
            return false;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            return false;
        }

        if (preg_match('/(?:url|expression)\s*\(|(?:javascript|vbscript|data)\s*:/i', $trimmed) === 1) {
            return false;
        }

        if (preg_match(self::SAFE_SVG_COLOR_PATTERN, $trimmed) === 1) {
            return true;
        }

        return $allowNamedColors && preg_match('/^[a-zA-Z]{3,24}\z/', $trimmed) === 1;
    }

    /**
     * Sanitize rich-text HTML via strict DOM allowlist tree walking (never regex stripping).
     *
     * Caller-provided `$allowedTags` are strictly intersected with the master safe allowlist
     * so callers can narrow allowed tags but can never widen them to dangerous elements.
     *
     * @param  list<string>|null  $allowedTags
     *
     * @throws InvalidArgumentException
     */
    public function sanitize(string $html, ?array $allowedTags = null): string
    {
        if ($html === '') {
            return '';
        }

        if (strlen($html) > self::MAX_INPUT_BYTES) {
            throw new InvalidArgumentException('HTML payload exceeds the maximum allowed size.');
        }

        $cleanInput = str_replace("\0", '', $html);
        if (self::exceedsMaxNestingDepth($cleanInput)) {
            throw new InvalidArgumentException('HTML payload exceeds the maximum allowed nesting depth.');
        }

        $effectiveTags = $this->resolveEffectiveTags($allowedTags);

        if (class_exists(HTMLDocument::class)) {
            return $this->sanitizeWithHtml5Dom($cleanInput, $effectiveTags);
        }

        return $this->sanitizeWithLegacyDom($cleanInput, $effectiveTags);
    }

    /**
     * Validate and sanitize an SVG signature payload to a strict vector-shape allowlist.
     *
     * @throws InvalidArgumentException
     */
    public function sanitizeSignatureSvg(string $svg): string
    {
        if ($svg === '' || trim($svg) === '') {
            throw new InvalidArgumentException('Signature SVG payload must not be empty.');
        }

        if (strlen($svg) > self::MAX_SVG_BYTES) {
            throw new InvalidArgumentException('Signature SVG payload exceeds the 512 KB limit.');
        }

        if (str_contains($svg, "\0") || ! mb_check_encoding($svg, 'UTF-8')) {
            throw new InvalidArgumentException('Signature SVG payload contains invalid encoding.');
        }

        if (preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $svg) === 1) {
            throw new InvalidArgumentException('Signature SVG must not contain DOCTYPE or ENTITY declarations.');
        }

        if (preg_match('/<\?\s*xml-stylesheet\b/i', $svg) === 1) {
            throw new InvalidArgumentException('Signature SVG must not contain xml-stylesheet processing instructions.');
        }

        $trimmed = trim($svg);
        $previousErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $document = new DOMDocument('1.0', 'UTF-8');
            $loaded = $document->loadXML($trimmed, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $errors = libxml_get_errors();
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previousErrors);
        }

        if (! $loaded || $errors !== [] || $document->doctype !== null) {
            throw new InvalidArgumentException('Signature SVG payload is not valid XML.');
        }

        $root = $document->documentElement;
        if (! $root instanceof DOMElement || $root->localName !== 'svg' || $root->prefix !== '') {
            throw new InvalidArgumentException('Signature SVG root element must be <svg>.');
        }

        $rootNamespace = $root->namespaceURI;
        if ($rootNamespace !== null && $rootNamespace !== '' && $rootNamespace !== self::SVG_NAMESPACE) {
            throw new InvalidArgumentException('Signature SVG root element uses an invalid XML namespace.');
        }

        $cleanDocument = new DOMDocument('1.0', 'UTF-8');
        $drawableCount = 0;
        $cleanRoot = $this->rebuildCleanSvgElement($cleanDocument, $root, 0, isRoot: true, drawableCount: $drawableCount);
        if ($cleanRoot === null) {
            throw new InvalidArgumentException('Signature SVG root element must be <svg>.');
        }

        if ($drawableCount === 0) {
            throw new InvalidArgumentException('Signature SVG must contain at least one drawable vector element.');
        }

        $cleanDocument->appendChild($cleanRoot);

        $output = $cleanDocument->saveXML($cleanRoot);
        if (! is_string($output) || trim($output) === '') {
            throw new InvalidArgumentException('Failed to serialize sanitized signature SVG.');
        }

        return $output;
    }

    /**
     * Strip raw HTML tags and dangerous HTML blocks outside fenced code blocks and inline code spans
     * while preserving Markdown syntax such as blockquotes (`> quote`) and comparisons (`a < b`).
     *
     * @throws InvalidArgumentException
     */
    public function stripHtmlForMarkdown(string $markdown): string
    {
        if ($markdown === '') {
            return '';
        }

        if (strlen($markdown) > self::MAX_INPUT_BYTES) {
            throw new InvalidArgumentException('Markdown payload exceeds the maximum allowed size.');
        }

        $outputParts = [];
        foreach ($this->splitMarkdownFences($markdown) as $segment) {
            $outputParts[] = $segment['fenced']
                ? $segment['content']
                : $this->stripHtmlOutsideCodeSpans($segment['content']);
        }

        return implode("\n", $outputParts);
    }

    /**
     * Sanitize raw HTML segments outside fenced code blocks and inline code spans via `sanitize()`,
     * preserving safe allowlisted HTML and Markdown syntax while dropping dangerous elements and attributes.
     *
     * @throws InvalidArgumentException
     */
    public function sanitizeMarkdownHtml(string $markdown): string
    {
        if ($markdown === '') {
            return '';
        }

        if (strlen($markdown) > self::MAX_INPUT_BYTES) {
            throw new InvalidArgumentException('Markdown payload exceeds the maximum allowed size.');
        }

        $outputParts = [];
        foreach ($this->splitMarkdownFences($markdown) as $segment) {
            $outputParts[] = $segment['fenced']
                ? $segment['content']
                : $this->sanitizeHtmlOutsideCodeSpans($segment['content']);
        }

        return implode("\n", $outputParts);
    }

    /**
     * @return list<array{fenced: bool, content: string}>
     */
    private function splitMarkdownFences(string $markdown): array
    {
        $normalized = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $markdown);
        $lines = explode("\n", $normalized);

        $segments = [];
        $textBuffer = [];
        $inFence = false;
        $fenceChar = '';
        $fenceLength = 0;

        foreach ($lines as $line) {
            if (! $inFence) {
                if (
                    preg_match('/^ {0,3}(`{3,})[^`]*\z/', $line, $matches) === 1
                    || preg_match('/^ {0,3}(~{3,})/', $line, $matches) === 1
                ) {
                    if ($textBuffer !== []) {
                        $segments[] = ['fenced' => false, 'content' => implode("\n", $textBuffer)];
                        $textBuffer = [];
                    }

                    $inFence = true;
                    $fenceChar = $matches[1][0];
                    $fenceLength = strlen($matches[1]);
                    $segments[] = ['fenced' => true, 'content' => $line];

                    continue;
                }

                $textBuffer[] = $line;

                continue;
            }

            $segments[] = ['fenced' => true, 'content' => $line];
            $escapedFence = preg_quote($fenceChar, '/');
            if (preg_match('/^ {0,3}'.$escapedFence.'{'.$fenceLength.',}[ \t]*\z/', $line) === 1) {
                $inFence = false;
                $fenceChar = '';
                $fenceLength = 0;
            }
        }

        if ($textBuffer !== []) {
            $segments[] = ['fenced' => false, 'content' => implode("\n", $textBuffer)];
        }

        return $segments;
    }

    /**
     * @param  list<string>|null  $allowedTags
     * @return array<string, true>
     */
    private function resolveEffectiveTags(?array $allowedTags): array
    {
        if ($allowedTags === null) {
            return array_fill_keys(array_keys(self::ALLOWED_TAGS), true);
        }

        $effective = [];
        foreach ($allowedTags as $tag) {
            $normalized = strtolower(trim($tag));
            if (array_key_exists($normalized, self::ALLOWED_TAGS)) {
                $effective[$normalized] = true;
            }
        }

        return $effective;
    }

    /**
     * @param  array<string, true>  $effectiveTags
     */
    private function sanitizeWithHtml5Dom(string $html, array $effectiveTags): string
    {
        $wrapped = '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>'.$html.'</body></html>';
        $document = HTMLDocument::createFromString($wrapped, LIBXML_NOERROR);
        $body = $document->body;

        if ($body === null) {
            return '';
        }

        $this->sanitizeHtml5Children($body, $effectiveTags, 0);

        $output = '';
        foreach ($body->childNodes as $child) {
            $output .= $document->saveHtml($child);
        }

        return $output;
    }

    /**
     * @param  array<string, true>  $effectiveTags
     */
    private function sanitizeHtml5Children(Html5Node $parent, array $effectiveTags, int $depth): void
    {
        if ($depth > self::MAX_DOM_DEPTH) {
            $toRemove = [];
            foreach ($parent->childNodes as $child) {
                $toRemove[] = $child;
            }
            foreach ($toRemove as $child) {
                $parent->removeChild($child);
            }

            return;
        }

        $children = [];
        foreach ($parent->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child instanceof Html5Text) {
                continue;
            }

            if (! $child instanceof Html5Element) {
                $parent->removeChild($child);

                continue;
            }

            $tag = strtolower($child->tagName);
            $namespace = $child->namespaceURI;

            if (
                $this->isDropWithContentTag($tag)
                || ($namespace !== null && $namespace !== '' && $namespace !== self::XHTML_NAMESPACE)
            ) {
                $parent->removeChild($child);

                continue;
            }

            $this->sanitizeHtml5Children($child, $effectiveTags, $depth + 1);

            if (! isset($effectiveTags[$tag])) {
                $this->unwrapHtml5Node($parent, $child);

                continue;
            }

            $rawAttributes = [];
            foreach ($child->attributes as $attr) {
                $rawAttributes[strtolower($attr->name)] = $attr->value;
            }

            $sanitizedAttributes = $this->resolveElementAttributes($tag, $rawAttributes);
            if ($sanitizedAttributes === 'drop') {
                $parent->removeChild($child);

                continue;
            }

            if ($sanitizedAttributes === 'unwrap') {
                $this->unwrapHtml5Node($parent, $child);

                continue;
            }

            $attributeNames = [];
            foreach ($child->attributes as $attr) {
                $attributeNames[] = $attr->name;
            }
            foreach ($attributeNames as $attributeName) {
                $child->removeAttribute($attributeName);
            }

            foreach ($sanitizedAttributes as $name => $value) {
                $child->setAttribute($name, $value);
            }
        }
    }

    private function unwrapHtml5Node(Html5Node $parent, Html5Element $element): void
    {
        $nested = [];
        foreach ($element->childNodes as $child) {
            $nested[] = $child;
        }

        foreach ($nested as $child) {
            $parent->insertBefore($child, $element);
        }

        $parent->removeChild($element);
    }

    /**
     * @param  array<string, true>  $effectiveTags
     */
    private function sanitizeWithLegacyDom(string $html, array $effectiveTags): string
    {
        $wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>'.$html.'</body></html>';
        $previousErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $document = new DOMDocument('1.0', 'UTF-8');
            $document->loadHTML($wrapped, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previousErrors);
        }

        $body = $document->getElementsByTagName('body')->item(0);
        if (! $body instanceof DOMElement) {
            return '';
        }

        $this->sanitizeLegacyChildren($body, $effectiveTags, 0);

        $output = '';
        foreach ($body->childNodes as $child) {
            $chunk = $document->saveHTML($child);
            if (is_string($chunk)) {
                $output .= $chunk;
            }
        }

        return $output;
    }

    /**
     * @param  array<string, true>  $effectiveTags
     */
    private function sanitizeLegacyChildren(DOMNode $parent, array $effectiveTags, int $depth): void
    {
        if ($depth > self::MAX_DOM_DEPTH) {
            $toRemove = [];
            foreach ($parent->childNodes as $child) {
                $toRemove[] = $child;
            }
            foreach ($toRemove as $child) {
                $parent->removeChild($child);
            }

            return;
        }

        $children = [];
        foreach ($parent->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child instanceof DOMText) {
                continue;
            }

            if (! $child instanceof DOMElement) {
                $parent->removeChild($child);

                continue;
            }

            $tag = strtolower($child->tagName);
            $namespace = $child->namespaceURI;

            if (
                $this->isDropWithContentTag($tag)
                || ($namespace !== null && $namespace !== '' && $namespace !== self::XHTML_NAMESPACE)
            ) {
                $parent->removeChild($child);

                continue;
            }

            $this->sanitizeLegacyChildren($child, $effectiveTags, $depth + 1);

            if (! isset($effectiveTags[$tag])) {
                $this->unwrapLegacyNode($parent, $child);

                continue;
            }

            $rawAttributes = [];
            foreach ($child->attributes as $attr) {
                $rawAttributes[strtolower($attr->name)] = $attr->value;
            }

            $sanitizedAttributes = $this->resolveElementAttributes($tag, $rawAttributes);
            if ($sanitizedAttributes === 'drop') {
                $parent->removeChild($child);

                continue;
            }

            if ($sanitizedAttributes === 'unwrap') {
                $this->unwrapLegacyNode($parent, $child);

                continue;
            }

            $attributeNames = [];
            foreach ($child->attributes as $attr) {
                $attributeNames[] = $attr->name;
            }
            foreach ($attributeNames as $attributeName) {
                $child->removeAttribute($attributeName);
            }

            foreach ($sanitizedAttributes as $name => $value) {
                $child->setAttribute($name, $value);
            }
        }
    }

    private function unwrapLegacyNode(DOMNode $parent, DOMElement $element): void
    {
        $nested = [];
        foreach ($element->childNodes as $child) {
            $nested[] = $child;
        }

        foreach ($nested as $child) {
            $parent->insertBefore($child, $element);
        }

        $parent->removeChild($element);
    }

    /**
     * Validate and normalize attributes for an allowlisted HTML element.
     * Returns `'drop'` when the element and its subtree must be removed, or `'unwrap'` when only the tag is stripped.
     *
     * @param  array<string, string>  $attributes
     * @return array<string, string>|'drop'|'unwrap'
     */
    private function resolveElementAttributes(string $tag, array $attributes): array|string
    {
        $allowedNames = self::ALLOWED_TAGS[$tag] ?? [];
        if ($allowedNames === []) {
            return [];
        }

        $sanitized = [];

        foreach ($attributes as $name => $value) {
            if (
                str_starts_with($name, 'on')
                || in_array($name, ['style', 'srcdoc', 'formaction'], true)
                || ! in_array($name, $allowedNames, true)
            ) {
                continue;
            }

            if ($tag === 'a') {
                $this->applyLinkAttribute($sanitized, $name, $value);

                continue;
            }

            if ($tag === 'img') {
                $this->applyImageAttribute($sanitized, $name, $value);

                continue;
            }

            if ($tag === 'span') {
                $this->applyMentionSpanAttribute($sanitized, $name, $value);
            }
        }

        if ($tag === 'a') {
            if (! isset($sanitized['href'])) {
                return 'unwrap';
            }

            if (($sanitized['target'] ?? null) === '_blank') {
                $sanitized['rel'] = 'noopener noreferrer';
            }
        }

        if ($tag === 'img' && ! isset($sanitized['src'])) {
            return 'drop';
        }

        if (
            $tag === 'span'
            && (($sanitized['class'] ?? null) !== 'fb-mention' || ! isset($sanitized['data-mention-id']))
        ) {
            return 'unwrap';
        }

        return $sanitized;
    }

    /**
     * @param  array<string, string>  $sanitized
     */
    private function applyLinkAttribute(array &$sanitized, string $name, string $value): void
    {
        if ($name === 'href') {
            $cleanUrl = $this->sanitizeLinkHref($value);
            if ($cleanUrl !== null) {
                $sanitized['href'] = $cleanUrl;
            }

            return;
        }

        if ($name === 'title') {
            $cleanTitle = trim($this->stripControlChars($value));
            if ($cleanTitle !== '') {
                $sanitized['title'] = mb_substr($cleanTitle, 0, 256);
            }

            return;
        }

        if ($name === 'target') {
            $target = strtolower(trim($value));
            if (in_array($target, ['_blank', '_self'], true)) {
                $sanitized['target'] = $target;
            }

            return;
        }

        if ($name === 'rel') {
            $tokens = preg_split('/\s+/', strtolower(trim($value))) ?: [];
            $safeTokens = [];
            foreach ($tokens as $token) {
                if (in_array($token, self::ALLOWED_REL_TOKENS, true) && ! in_array($token, $safeTokens, true)) {
                    $safeTokens[] = $token;
                }
            }
            if ($safeTokens !== []) {
                $sanitized['rel'] = implode(' ', $safeTokens);
            }
        }
    }

    /**
     * @param  array<string, string>  $sanitized
     */
    private function applyImageAttribute(array &$sanitized, string $name, string $value): void
    {
        if ($name === 'src') {
            $cleanSrc = $this->sanitizeImageSrc($value);
            if ($cleanSrc !== null) {
                $sanitized['src'] = $cleanSrc;
            }

            return;
        }

        if ($name === 'alt') {
            $sanitized['alt'] = mb_substr($this->stripControlChars($value), 0, 512);

            return;
        }

        if ($name === 'title') {
            $cleanTitle = trim($this->stripControlChars($value));
            if ($cleanTitle !== '') {
                $sanitized['title'] = mb_substr($cleanTitle, 0, 256);
            }

            return;
        }

        if ($name === 'width' || $name === 'height') {
            $trimmed = trim($value);
            if (preg_match('/^\d+\z/', $trimmed) !== 1) {
                return;
            }

            $intVal = (int) $trimmed;
            if ($intVal <= 0) {
                return;
            }

            $sanitized[$name] = (string) min(4096, max(1, $intVal));
        }
    }

    /**
     * @param  array<string, string>  $sanitized
     */
    private function applyMentionSpanAttribute(array &$sanitized, string $name, string $value): void
    {
        if ($name === 'class') {
            $tokens = preg_split('/\s+/', trim($value)) ?: [];
            if (in_array('fb-mention', $tokens, true)) {
                $sanitized['class'] = 'fb-mention';
            }

            return;
        }

        if ($name === 'data-mention-id') {
            $clean = trim($this->stripControlChars($value));
            if ($clean !== '') {
                $sanitized['data-mention-id'] = mb_substr($clean, 0, 128);
            }

            return;
        }

        if ($name === 'data-mention-label') {
            $clean = trim($this->stripControlChars($value));
            if ($clean !== '') {
                $sanitized['data-mention-label'] = mb_substr($clean, 0, 200);
            }
        }
    }

    private function sanitizeLinkHref(string $rawUrl): ?string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $rawUrl) === 1) {
            return null;
        }

        $trimmed = trim($rawUrl);
        if ($trimmed === '' || strlen($trimmed) > self::MAX_URL_LENGTH) {
            return null;
        }

        if (str_contains($trimmed, '\\') || str_starts_with($trimmed, '//')) {
            return null;
        }

        $compact = preg_replace('/[\x00-\x20\x7F]+/', '', $trimmed);
        if (! is_string($compact) || $compact === '') {
            return null;
        }

        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $compact, $matches) === 1) {
            $scheme = strtolower($matches[1]);

            if ($scheme === 'http' || $scheme === 'https') {
                if (preg_match('/^https?:\/\//i', $trimmed) !== 1) {
                    return null;
                }

                $parts = parse_url($trimmed);
                if (! is_array($parts)) {
                    return null;
                }

                if (
                    array_key_exists('user', $parts)
                    || array_key_exists('pass', $parts)
                    || preg_match('/^https?:\/\/[^\/?#]*@/i', $trimmed) === 1
                ) {
                    return null;
                }

                $host = $parts['host'] ?? null;

                return is_string($host) && $host !== '' ? $trimmed : null;
            }

            if ($scheme === 'mailto') {
                if (stripos($trimmed, 'mailto:') !== 0 || strlen($trimmed) <= 7) {
                    return null;
                }

                return $trimmed;
            }

            return null;
        }

        if (preg_match('/^[^\/?#]*:/', $compact) === 1) {
            return null;
        }

        return $trimmed;
    }

    private function sanitizeImageSrc(string $rawUrl): ?string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $rawUrl) === 1) {
            return null;
        }

        $trimmed = trim($rawUrl);
        if ($trimmed === '') {
            return null;
        }

        if (strncasecmp($trimmed, 'data:', 5) === 0) {
            if (strlen($trimmed) > self::MAX_DATA_IMAGE_LENGTH) {
                return null;
            }

            if (preg_match('/^data:image\/(png|jpeg|webp|gif);base64,([A-Za-z0-9+\/]+={0,2})\z/i', $trimmed, $matches) !== 1) {
                return null;
            }

            $subtype = strtolower($matches[1]);
            $decoded = base64_decode($matches[2], true);
            if (! is_string($decoded) || ! $this->matchesRasterMagicBytes($decoded, $subtype)) {
                return null;
            }

            return 'data:image/'.$subtype.';base64,'.$matches[2];
        }

        if (strlen($trimmed) > self::MAX_URL_LENGTH || str_contains($trimmed, '\\')) {
            return null;
        }

        if (str_starts_with($trimmed, '//')) {
            return null;
        }

        if (str_starts_with($trimmed, '/')) {
            return $trimmed;
        }

        if (preg_match('/^https?:\/\//i', $trimmed) === 1) {
            $parts = parse_url($trimmed);
            if (! is_array($parts)) {
                return null;
            }

            if (
                array_key_exists('user', $parts)
                || array_key_exists('pass', $parts)
                || preg_match('/^https?:\/\/[^\/?#]*@/i', $trimmed) === 1
            ) {
                return null;
            }

            $host = $parts['host'] ?? null;

            return is_string($host) && $host !== '' ? $trimmed : null;
        }

        return null;
    }

    private function matchesRasterMagicBytes(string $decoded, string $subtype): bool
    {
        return match ($subtype) {
            'png' => str_starts_with($decoded, "\x89PNG\r\n\x1a\n"),
            'jpeg' => str_starts_with($decoded, "\xFF\xD8\xFF"),
            'gif' => str_starts_with($decoded, 'GIF87a') || str_starts_with($decoded, 'GIF89a'),
            'webp' => strlen($decoded) >= 12 && substr($decoded, 0, 4) === 'RIFF' && substr($decoded, 8, 4) === 'WEBP',
            default => false,
        };
    }

    private function rebuildCleanSvgElement(
        DOMDocument $targetDocument,
        DOMElement $source,
        int $depth,
        bool $isRoot,
        int &$drawableCount,
    ): ?DOMElement {
        if ($depth > self::MAX_SVG_DEPTH) {
            return null;
        }

        $tag = $source->localName;
        if (
            $tag === null
            || ! array_key_exists($tag, self::ALLOWED_SVG_TAGS)
            || $source->prefix !== ''
            || ($tag === 'svg' && ! $isRoot)
            || ($source->namespaceURI !== null && $source->namespaceURI !== '' && $source->namespaceURI !== self::SVG_NAMESPACE)
        ) {
            return null;
        }

        $cleanElement = $targetDocument->createElementNS(self::SVG_NAMESPACE, $tag);
        if ($cleanElement === false) {
            return null;
        }

        $allowedAttrs = self::ALLOWED_SVG_TAGS[$tag];
        foreach ($source->attributes as $attr) {
            $attrName = $attr->nodeName;
            $lower = strtolower($attrName);
            if (
                $attrName === 'xmlns'
                || str_starts_with($lower, 'on')
                || $lower === 'href'
                || $lower === 'xlink:href'
                || $lower === 'style'
                || str_starts_with($lower, 'xmlns:')
                || ! in_array($attrName, $allowedAttrs, true)
            ) {
                continue;
            }

            if ($this->isValidSvgAttributeValue($attrName, $attr->value)) {
                $cleanElement->setAttribute($attrName, $attr->value);
            }
        }

        if (in_array($tag, self::DRAWABLE_SVG_TAGS, true) && $this->isDrawableSvgElement($tag, $cleanElement)) {
            $drawableCount++;
        }

        foreach ($source->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            $cleanChild = $this->rebuildCleanSvgElement($targetDocument, $child, $depth + 1, isRoot: false, drawableCount: $drawableCount);
            if ($cleanChild !== null) {
                $cleanElement->appendChild($cleanChild);
            }
        }

        return $cleanElement;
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
            'fill', 'stroke' => self::isValidSvgColor($value),
            default => false,
        };
    }

    private function stripHtmlOutsideCodeSpans(string $text): string
    {
        $current = $text;

        for ($iteration = 0; $iteration < self::MAX_MARKDOWN_STRIP_PASSES; $iteration++) {
            $next = $this->stripHtmlOutsideCodeSpansPass($current);
            if ($next === $current) {
                return $current;
            }

            $current = $next;
        }

        return $this->escapeAngleBracketsOutsideCodeSpans($current);
    }

    /**
     * Check in linear time whether raw HTML element nesting depth exceeds `$maxDepth`
     * using an HTML5 tag-name stack and tokenizer rules without invoking the DOM parser.
     */
    public static function exceedsMaxNestingDepth(string $html, int $maxDepth = self::MAX_RAW_NESTING_DEPTH): bool
    {
        if (str_contains($html, "\0")) {
            $html = str_replace("\0", '', $html);
        }

        $length = strlen($html);
        $pos = 0;
        /** @var list<string> $stack */
        $stack = [];
        /** @var list<array<string, int>> $scopeCounts */
        $scopeCounts = [[]];
        $topScope = 0;

        while ($pos < $length) {
            $nextLt = strpos($html, '<', $pos);
            if ($nextLt === false || $nextLt + 1 >= $length) {
                return false;
            }

            $next = $html[$nextLt + 1];
            if ($next === '!' && $nextLt + 3 < $length && $html[$nextLt + 2] === '-' && $html[$nextLt + 3] === '-') {
                $afterOpen = $nextLt + 4;
                if ($afterOpen < $length && $html[$afterOpen] === '>') {
                    $pos = $afterOpen + 1;

                    continue;
                }

                if ($afterOpen + 1 < $length && $html[$afterOpen] === '-' && $html[$afterOpen + 1] === '>') {
                    $pos = $afterOpen + 2;

                    continue;
                }

                if (preg_match('/--!?>/', $html, $commentMatch, PREG_OFFSET_CAPTURE, $afterOpen) !== 1) {
                    return false;
                }

                $pos = $commentMatch[0][1] + strlen($commentMatch[0][0]);

                continue;
            }

            if ($next === '!' || $next === '?') {
                if ($nextLt + 2 >= $length) {
                    return false;
                }

                $close = strpos($html, '>', $nextLt + 2);
                if ($close === false) {
                    return false;
                }

                $pos = $close + 1;

                continue;
            }

            if (! self::isAsciiAlpha($next) && $next !== '/') {
                $pos = $nextLt + 1;

                continue;
            }

            if (preg_match(self::HTML_TAG_PATTERN, $html, $matches, 0, $nextLt) !== 1) {
                $pos = $nextLt + 1;

                continue;
            }

            $tagClose = self::findHtml5TagClose($html, $nextLt + strlen($matches[0]) - 1);
            if ($tagClose === null) {
                return false;
            }

            $isClosing = $matches[1] === '/';
            $tagName = strtolower($matches[2]);
            $pos = $tagClose + 1;

            if (self::isMarkdownVoidTag($tagName)) {
                continue;
            }

            if ($isClosing) {
                if (! isset($scopeCounts[$topScope][$tagName])) {
                    continue;
                }

                for ($k = count($stack) - 1; $k >= 0; $k--) {
                    if ($stack[$k] === $tagName) {
                        if (isset(self::HTML5_SCOPE_BARRIERS[$tagName]) && $topScope > 0) {
                            array_pop($scopeCounts);
                            $topScope--;
                        } else {
                            for ($m = count($stack) - 1; $m >= $k; $m--) {
                                $removed = $stack[$m];
                                $scopeCounts[$topScope][$removed]--;
                                if ($scopeCounts[$topScope][$removed] <= 0) {
                                    unset($scopeCounts[$topScope][$removed]);
                                }
                            }
                        }

                        array_splice($stack, $k);

                        break;
                    }

                    if (isset(self::HTML5_SCOPE_BARRIERS[$stack[$k]])) {
                        break;
                    }
                }

                continue;
            }

            if (($tagName === 'p' || $tagName === 'li') && $stack !== [] && $stack[count($stack) - 1] === $tagName) {
                continue;
            }

            if (isset(self::HTML5_SCOPE_BARRIERS[$tagName])) {
                $scopeCounts[] = [];
                $topScope++;
            }

            $stack[] = $tagName;
            $scopeCounts[$topScope][$tagName] = ($scopeCounts[$topScope][$tagName] ?? 0) + 1;
            if (count($stack) > $maxDepth) {
                return true;
            }
        }

        return false;
    }

    private function stripHtmlOutsideCodeSpansPass(string $text): string
    {
        if (! str_contains($text, '<')) {
            return $text;
        }

        $length = strlen($text);
        $index = 0;
        $plainStart = 0;
        $result = '';
        $backtickRuns = $this->indexBacktickRuns($text);
        /** @var array<int, int> $cursorByLength */
        $cursorByLength = [];
        $hasAt = str_contains($text, '@');
        $hasColon = str_contains($text, ':');

        while ($index < $length) {
            $index += strcspn($text, '<`', $index);
            if ($index >= $length) {
                break;
            }

            $char = $text[$index];

            if ($char === '`') {
                $index = $this->consumeBacktickRun($text, $index, $backtickRuns, $cursorByLength);

                continue;
            }

            if ($index + 1 >= $length) {
                break;
            }

            $next = $text[$index + 1];
            if ($next === '<') {
                $index += strspn($text, '<', $index) - 1;

                continue;
            }

            if ($next === '`') {
                $index++;

                continue;
            }

            if ($next !== '!' && $next !== '?' && ($index + 2 >= $length || $text[$index + 2] === '<')) {
                $index += 2;

                continue;
            }

            $consumed = $this->tryConsumeRawHtml($text, $index, $hasAt, $hasColon);
            if ($consumed !== null) {
                if ($index > $plainStart) {
                    $result .= substr($text, $plainStart, $index - $plainStart);
                }

                $index = $consumed;
                $plainStart = $index;

                continue;
            }

            $index++;
        }

        if ($plainStart < $length) {
            $result .= substr($text, $plainStart);
        }

        return $result;
    }

    private function sanitizeHtmlOutsideCodeSpans(string $text): string
    {
        $current = $text;

        for ($iteration = 0; $iteration < self::MAX_MARKDOWN_STRIP_PASSES; $iteration++) {
            $pass = $this->sanitizeHtmlOutsideCodeSpansPass($current);
            if ($pass['output'] === $current || ! $pass['mayReconstruct']) {
                return $pass['output'];
            }

            $current = $pass['output'];
        }

        return $this->escapeAngleBracketsOutsideCodeSpans($current);
    }

    /**
     * @return array{output: string, mayReconstruct: bool}
     */
    private function sanitizeHtmlOutsideCodeSpansPass(string $text): array
    {
        if (! str_contains($text, '<')) {
            return [
                'output' => $text,
                'mayReconstruct' => false,
            ];
        }

        $length = strlen($text);
        $index = 0;
        $backtickRuns = $this->indexBacktickRuns($text);
        /** @var array<int, int> $cursorByLength */
        $cursorByLength = [];
        /** @var array<int, int> $maskCursorByLength */
        $maskCursorByLength = [];
        $hasAt = str_contains($text, '@');
        $hasColon = str_contains($text, ':');
        $closeTagEnds = str_contains($text, '</')
            ? $this->indexMatchingCloseTags($text, $backtickRuns, $hasAt, $hasColon)
            : [];

        /** @var list<string|array{fragmentIndex: int}> $parts */
        $parts = [];
        /** @var list<string> $fragments */
        $fragments = [];
        $totalFragmentBytes = 0;
        $plainStart = 0;
        $mayReconstruct = false;
        $placeholderPrefix = '';
        /** @var array<string, string> $codeSpanReplacements */
        $codeSpanReplacements = [];

        while ($index < $length) {
            $index += strcspn($text, '<`', $index);
            if ($index >= $length) {
                break;
            }

            $char = $text[$index];

            if ($char === '`') {
                $index = $this->consumeBacktickRun($text, $index, $backtickRuns, $cursorByLength);

                continue;
            }

            if ($index + 1 >= $length) {
                break;
            }

            $next = $text[$index + 1];
            if ($next === '<') {
                $index += strspn($text, '<', $index) - 1;

                continue;
            }

            if ($next === '`') {
                $index++;

                continue;
            }

            if ($next !== '!' && $next !== '?' && ($index + 2 >= $length || $text[$index + 2] === '<')) {
                $index += 2;

                continue;
            }

            $token = $this->trySanitizeRawHtml($text, $index, $closeTagEnds, $hasAt, $hasColon);
            if ($token !== null) {
                if ($index > $plainStart) {
                    $parts[] = substr($text, $plainStart, $index - $plainStart);
                }

                if ($token['kind'] === 'literal') {
                    $parts[] = $token['html'];
                } elseif ($token['kind'] === 'drop') {
                    $mayReconstruct = true;
                } else {
                    if (count($fragments) >= self::MAX_HTML_FRAGMENTS) {
                        return [
                            'output' => $this->escapeAngleBracketsOutsideCodeSpans($text),
                            'mayReconstruct' => false,
                        ];
                    }

                    $fragmentHtml = $token['html'];
                    if ($token['hasBody'] && str_contains($fragmentHtml, '`')) {
                        $fragmentHtml = $this->maskCodeSpansInFragment(
                            $text,
                            $index,
                            $token['afterOpen'],
                            $token['next'],
                            $backtickRuns,
                            $maskCursorByLength,
                            $hasAt,
                            $hasColon,
                            $placeholderPrefix,
                            $codeSpanReplacements,
                        );
                    }

                    if (self::exceedsMaxNestingDepth($fragmentHtml)) {
                        return [
                            'output' => $this->escapeAngleBracketsOutsideCodeSpans($text),
                            'mayReconstruct' => false,
                        ];
                    }

                    $parts[] = ['fragmentIndex' => count($fragments)];
                    $fragments[] = $fragmentHtml;
                    $totalFragmentBytes += strlen($fragmentHtml);
                }

                $index = $token['next'];
                $plainStart = $index;

                continue;
            }

            $index++;
        }

        if ($plainStart < $length) {
            $parts[] = substr($text, $plainStart);
        }

        $sanitizedFragments = [];
        if ($fragments !== []) {
            $batch = $this->sanitizeBatch($fragments);
            if ($batch === null) {
                if (count($fragments) <= self::MAX_PER_FRAGMENT_FALLBACK && $totalFragmentBytes <= self::MAX_INPUT_BYTES) {
                    $batch = [];
                    foreach ($fragments as $fragment) {
                        $batch[] = $this->sanitize($fragment);
                    }
                } else {
                    return [
                        'output' => $this->escapeAngleBracketsOutsideCodeSpans($text),
                        'mayReconstruct' => false,
                    ];
                }
            }

            $sanitizedFragments = $batch;
            foreach ($fragments as $idx => $rawFragment) {
                if ($this->fragmentMayReconstruct($rawFragment, $sanitizedFragments[$idx])) {
                    $mayReconstruct = true;
                }
            }
        }

        $result = '';
        foreach ($parts as $part) {
            $chunk = is_string($part) ? $part : $sanitizedFragments[$part['fragmentIndex']];
            $result .= (! is_string($part) && $codeSpanReplacements !== [])
                ? strtr($chunk, $codeSpanReplacements)
                : $chunk;
        }

        return [
            'output' => $result,
            'mayReconstruct' => $mayReconstruct,
        ];
    }

    /**
     * Sanitize multiple raw HTML fragments in a single DOM parse while isolating each fragment.
     * Returns null when isolation cannot be guaranteed so callers can fail safe by escaping `<`.
     *
     * @param  list<string>  $fragments
     * @param  list<string>|null  $allowedTags
     * @return list<string>|null
     */
    private function sanitizeBatch(array $fragments, ?array $allowedTags = null): ?array
    {
        if ($fragments === []) {
            return [];
        }

        if (count($fragments) === 1) {
            return [$this->sanitize($fragments[0], $allowedTags)];
        }

        $joined = implode('', $fragments);
        if (strlen($joined) > self::MAX_INPUT_BYTES || stripos($joined, '</object') !== false) {
            return null;
        }

        $effectiveTags = $this->resolveEffectiveTags($allowedTags);
        // Use <object> because HTML5 treats it as an active-formatting scope barrier so
        // unclosed formatting elements (e.g. <b>, <i>, <a>) never leak into sibling fragments.
        $markerTag = 'object';

        $wrappedBody = '';
        foreach ($fragments as $idx => $fragment) {
            $cleanFragment = str_replace("\0", '', $fragment);
            $wrappedBody .= "<{$markerTag} data-i=\"{$idx}\">{$cleanFragment}</{$markerTag}>";
        }

        return class_exists(HTMLDocument::class)
            ? $this->sanitizeBatchWithHtml5Dom($wrappedBody, $markerTag, count($fragments), $effectiveTags)
            : $this->sanitizeBatchWithLegacyDom($wrappedBody, $markerTag, count($fragments), $effectiveTags);
    }

    /**
     * @param  array<string, true>  $effectiveTags
     * @return list<string>|null
     */
    private function sanitizeBatchWithHtml5Dom(string $wrappedBody, string $markerTag, int $expectedCount, array $effectiveTags): ?array
    {
        $wrapped = '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>'.$wrappedBody.'</body></html>';
        $document = HTMLDocument::createFromString($wrapped, LIBXML_NOERROR);
        $body = $document->body;
        if ($body === null) {
            return null;
        }

        $wrappers = [];
        foreach ($body->childNodes as $node) {
            if (! $node instanceof Html5Element || strtolower($node->tagName) !== $markerTag) {
                return null;
            }

            $wrappers[] = $node;
        }

        if (count($wrappers) !== $expectedCount) {
            return null;
        }

        $outputs = [];
        foreach ($wrappers as $idx => $wrapper) {
            if ($wrapper->getAttribute('data-i') !== (string) $idx) {
                return null;
            }

            $this->sanitizeHtml5Children($wrapper, $effectiveTags, 0);

            $output = '';
            foreach ($wrapper->childNodes as $child) {
                $output .= $document->saveHtml($child);
            }

            $outputs[] = $output;
        }

        return $outputs;
    }

    /**
     * @param  array<string, true>  $effectiveTags
     * @return list<string>|null
     */
    private function sanitizeBatchWithLegacyDom(string $wrappedBody, string $markerTag, int $expectedCount, array $effectiveTags): ?array
    {
        $wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>'.$wrappedBody.'</body></html>';
        $previousErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $document = new DOMDocument('1.0', 'UTF-8');
            $document->loadHTML($wrapped, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previousErrors);
        }

        $body = $document->getElementsByTagName('body')->item(0);
        if (! $body instanceof DOMElement) {
            return null;
        }

        $wrappers = [];
        foreach ($body->childNodes as $node) {
            if (! $node instanceof DOMElement || strtolower($node->tagName) !== $markerTag) {
                return null;
            }

            $wrappers[] = $node;
        }

        if (count($wrappers) !== $expectedCount) {
            return null;
        }

        $outputs = [];
        foreach ($wrappers as $idx => $wrapper) {
            if ($wrapper->getAttribute('data-i') !== (string) $idx) {
                return null;
            }

            $this->sanitizeLegacyChildren($wrapper, $effectiveTags, 0);

            $output = '';
            foreach ($wrapper->childNodes as $child) {
                $chunk = $document->saveHTML($child);
                if (is_string($chunk)) {
                    $output .= $chunk;
                }
            }

            $outputs[] = $output;
        }

        return $outputs;
    }

    private function fragmentMayReconstruct(string $raw, string $sanitized): bool
    {
        if ($sanitized === $raw) {
            return false;
        }

        if ($sanitized === '' || $sanitized[0] !== '<' || ! str_ends_with($sanitized, '>')) {
            return true;
        }

        return substr_count($sanitized, '<') < substr_count($raw, '<');
    }

    private function escapeAngleBracketsOutsideCodeSpans(string $text): string
    {
        if (! str_contains($text, '<')) {
            return $text;
        }

        $length = strlen($text);
        $index = 0;
        $plainStart = 0;
        $result = '';
        $backtickRuns = $this->indexBacktickRuns($text);
        /** @var array<int, int> $cursorByLength */
        $cursorByLength = [];

        while ($index < $length) {
            $index += strcspn($text, '<`', $index);
            if ($index >= $length) {
                break;
            }

            if ($text[$index] === '`') {
                $end = $this->consumeBacktickRun($text, $index, $backtickRuns, $cursorByLength);
                if ($index > $plainStart) {
                    $result .= substr($text, $plainStart, $index - $plainStart);
                }
                $result .= substr($text, $index, $end - $index);
                $index = $end;
                $plainStart = $index;

                continue;
            }

            if ($index > $plainStart) {
                $result .= substr($text, $plainStart, $index - $plainStart);
            }
            $result .= '&lt;';
            $index++;
            $plainStart = $index;
        }

        if ($plainStart < $length) {
            $result .= substr($text, $plainStart);
        }

        return $result;
    }

    /**
     * Build a linear-time index mapping each backtick run length to its sorted start offsets.
     *
     * @return array<int, list<int>>
     */
    private function indexBacktickRuns(string $text): array
    {
        $length = strlen($text);
        $pos = 0;
        /** @var array<int, list<int>> $runs */
        $runs = [];

        while ($pos < $length) {
            $nextTick = strpos($text, '`', $pos);
            if ($nextTick === false) {
                break;
            }

            $runLen = strspn($text, '`', $nextTick);
            $runs[$runLen][] = $nextTick;
            $pos = $nextTick + $runLen;
        }

        return $runs;
    }

    /**
     * Advance past a backtick run (and its matching closing run, if any) in amortized O(1) time.
     *
     * @param  array<int, list<int>>  $backtickRuns
     * @param  array<int, int>  $cursorByLength
     */
    private function consumeBacktickRun(string $text, int $start, array $backtickRuns, array &$cursorByLength): int
    {
        $tickCount = strspn($text, '`', $start);
        $tickEnd = $start + $tickCount;

        if (! isset($backtickRuns[$tickCount])) {
            return $tickEnd;
        }

        $runs = $backtickRuns[$tickCount];
        $cursor = $cursorByLength[$tickCount] ?? 0;

        while (isset($runs[$cursor]) && $runs[$cursor] < $tickEnd) {
            $cursor++;
        }

        if (isset($runs[$cursor])) {
            $closing = $runs[$cursor];
            $cursorByLength[$tickCount] = $cursor + 1;

            return $closing + $tickCount;
        }

        $cursorByLength[$tickCount] = $cursor;

        return $tickEnd;
    }

    /**
     * Replace inline code spans inside a matched HTML fragment with collision-free ASCII placeholders
     * so HTML5 DOM sanitization never interprets or strips backticked markup inside paired tags.
     *
     * @param  array<int, list<int>>  $backtickRuns
     * @param  array<int, int>  $maskCursorByLength
     * @param  array<string, string>  $replacements
     */
    private function maskCodeSpansInFragment(
        string $text,
        int $start,
        int $afterOpen,
        int $end,
        array $backtickRuns,
        array &$maskCursorByLength,
        bool $hasAt,
        bool $hasColon,
        string &$placeholderPrefix,
        array &$replacements,
    ): string {
        $result = substr($text, $start, $afterOpen - $start);
        $pos = $afterOpen;
        $plainStart = $afterOpen;

        while ($pos < $end) {
            $pos += strcspn($text, '<`', $pos, $end - $pos);
            if ($pos >= $end) {
                break;
            }

            if ($text[$pos] === '`') {
                $tickLen = strspn($text, '`', $pos);
                $spanEnd = $this->consumeBacktickRun($text, $pos, $backtickRuns, $maskCursorByLength);

                if ($spanEnd <= $end && $spanEnd > $pos + $tickLen) {
                    if ($pos > $plainStart) {
                        $result .= substr($text, $plainStart, $pos - $plainStart);
                    }

                    if ($placeholderPrefix === '') {
                        do {
                            $placeholderPrefix = 'eidoscode'.bin2hex(random_bytes(8));
                        } while (str_contains($text, $placeholderPrefix));
                        $placeholderPrefix .= '_';
                    }

                    $placeholder = $placeholderPrefix.count($replacements).'_';
                    $replacements[$placeholder] = substr($text, $pos, $spanEnd - $pos);
                    $result .= $placeholder;
                    $pos = $spanEnd;
                    $plainStart = $pos;

                    continue;
                }

                $pos = min($end, $spanEnd);

                continue;
            }

            $tokenEnd = $this->skipHtmlTokenEnd($text, $pos, $end, $hasAt, $hasColon);
            $pos = $tokenEnd === null ? $pos + 1 : min($end, $tokenEnd);
        }

        if ($plainStart < $end) {
            $result .= substr($text, $plainStart, $end - $plainStart);
        }

        return $result;
    }

    private function skipHtmlTokenEnd(string $text, int $start, int $limit, bool $hasAt, bool $hasColon): ?int
    {
        if ($start + 1 >= $limit) {
            return null;
        }

        $next = $text[$start + 1];
        if ($next === '!' && $start + 3 < $limit && $text[$start + 2] === '-' && $text[$start + 3] === '-') {
            $commentEnd = strpos($text, '-->', $start + 4);

            return $commentEnd === false ? $limit : min($limit, $commentEnd + 3);
        }

        if ($next === '!' || $next === '?') {
            $close = self::findTagClose($text, $start + 2);

            return $close === null ? $limit : min($limit, $close + 1);
        }

        $autolink = $this->matchAutolink($text, $start, $hasAt);
        if ($autolink !== null) {
            return min($limit, $autolink['end']);
        }

        if (! self::isAsciiAlpha($next) && $next !== '/') {
            return null;
        }

        if (preg_match(self::HTML_TAG_PATTERN, $text, $matches, 0, $start) === 1) {
            $tagClose = self::findTagClose($text, $start + strlen($matches[0]) - 1);
            if ($tagClose === null) {
                return $limit;
            }

            $isClosing = $matches[1] === '/';
            $tagName = strtolower($matches[2]);
            $afterTag = $tagClose + 1;
            $isSelfClosing = str_ends_with(rtrim(substr($text, $start, $tagClose - $start)), '/');

            if (
                ! $isClosing
                && ! $isSelfClosing
                && $this->isDropWithContentTag($tagName)
                && ! self::isMarkdownVoidTag($tagName)
            ) {
                return min($limit, $this->skipDroppedTagContent($text, $afterTag, $tagName));
            }

            return min($limit, $afterTag);
        }

        if ($hasColon && self::isAsciiAlpha($next) && preg_match(self::COLON_SCHEME_PATTERN, $text, $colonMatch, 0, $start) === 1) {
            $close = self::findTagClose($text, $start + strlen($colonMatch[0]));

            return $close === null ? $limit : min($limit, $close + 1);
        }

        return null;
    }

    /**
     * @param  array<int, int>  $closeTagEnds
     * @return array{next: int, kind: 'literal'|'drop'|'fragment', html: string, hasBody: bool, afterOpen: int}|null
     */
    private function trySanitizeRawHtml(string $text, int $start, array $closeTagEnds, bool $hasAt, bool $hasColon): ?array
    {
        $length = strlen($text);
        if ($start + 1 >= $length) {
            return null;
        }

        $next = $text[$start + 1];
        if ($next === '!' && $start + 3 < $length && $text[$start + 2] === '-' && $text[$start + 3] === '-') {
            $commentEnd = strpos($text, '-->', $start + 4);
            $nextPos = $commentEnd === false ? $length : $commentEnd + 3;

            return [
                'next' => $nextPos,
                'kind' => 'drop',
                'html' => '',
                'hasBody' => false,
                'afterOpen' => $nextPos,
            ];
        }

        if ($next === '!' || $next === '?') {
            $close = self::findTagClose($text, $start + 2);
            $nextPos = $close === null ? $length : $close + 1;

            return [
                'next' => $nextPos,
                'kind' => 'drop',
                'html' => '',
                'hasBody' => false,
                'afterOpen' => $nextPos,
            ];
        }

        $autolink = $this->matchAutolink($text, $start, $hasAt);
        if ($autolink !== null) {
            return $autolink['safe']
                ? ['next' => $autolink['end'], 'kind' => 'literal', 'html' => $autolink['raw'], 'hasBody' => false, 'afterOpen' => $autolink['end']]
                : ['next' => $autolink['end'], 'kind' => 'drop', 'html' => '', 'hasBody' => false, 'afterOpen' => $autolink['end']];
        }

        if (! self::isAsciiAlpha($next) && $next !== '/') {
            return null;
        }

        if (preg_match(self::HTML_TAG_PATTERN, $text, $matches, 0, $start) === 1) {
            $tagClose = self::findTagClose($text, $start + strlen($matches[0]) - 1);
            if ($tagClose === null) {
                return ['next' => $length, 'kind' => 'drop', 'html' => '', 'hasBody' => false, 'afterOpen' => $length];
            }

            $isClosing = $matches[1] === '/';
            $tagName = strtolower($matches[2]);
            $afterOpen = $tagClose + 1;

            if ($isClosing) {
                return ['next' => $afterOpen, 'kind' => 'drop', 'html' => '', 'hasBody' => false, 'afterOpen' => $afterOpen];
            }

            $beforeClose = rtrim(substr($text, $start, $tagClose - $start));
            $isSelfClosing = str_ends_with($beforeClose, '/');

            if ($this->isDropWithContentTag($tagName)) {
                if (self::isMarkdownVoidTag($tagName) || $isSelfClosing) {
                    return ['next' => $afterOpen, 'kind' => 'drop', 'html' => '', 'hasBody' => false, 'afterOpen' => $afterOpen];
                }

                $skipEnd = $this->skipDroppedTagContent($text, $afterOpen, $tagName);

                return [
                    'next' => $skipEnd,
                    'kind' => 'drop',
                    'html' => '',
                    'hasBody' => false,
                    'afterOpen' => $skipEnd,
                ];
            }

            if (! $this->isStandardHtmlTagName($tagName)) {
                return ['next' => $afterOpen, 'kind' => 'drop', 'html' => '', 'hasBody' => false, 'afterOpen' => $afterOpen];
            }

            if (self::isMarkdownVoidTag($tagName) || $isSelfClosing) {
                return [
                    'next' => $afterOpen,
                    'kind' => 'fragment',
                    'html' => substr($text, $start, $afterOpen - $start),
                    'hasBody' => false,
                    'afterOpen' => $afterOpen,
                ];
            }

            $end = $closeTagEnds[$start] ?? $afterOpen;

            return [
                'next' => $end,
                'kind' => 'fragment',
                'html' => substr($text, $start, $end - $start),
                'hasBody' => $end > $afterOpen,
                'afterOpen' => $afterOpen,
            ];
        }

        if ($hasColon && self::isAsciiAlpha($next) && preg_match(self::COLON_SCHEME_PATTERN, $text, $colonMatch, 0, $start) === 1) {
            $close = self::findTagClose($text, $start + strlen($colonMatch[0]));
            $nextPos = $close === null ? $length : $close + 1;

            return ['next' => $nextPos, 'kind' => 'drop', 'html' => '', 'hasBody' => false, 'afterOpen' => $nextPos];
        }

        return null;
    }

    /**
     * Precompute matching close-tag end offsets for standard, non-void, non-dropped HTML tags
     * outside inline backtick code spans in linear time.
     *
     * @param  array<int, list<int>>  $backtickRuns
     * @return array<int, int>
     */
    private function indexMatchingCloseTags(string $text, array $backtickRuns, bool $hasAt, bool $hasColon): array
    {
        $length = strlen($text);
        $pos = 0;
        /** @var array<int, int> $cursorByLength */
        $cursorByLength = [];
        /** @var array<string, list<int>> $stacks */
        $stacks = [];
        /** @var array<int, int> $matchesMap */
        $matchesMap = [];

        while ($pos < $length) {
            $pos += strcspn($text, '<`', $pos);
            if ($pos >= $length) {
                break;
            }

            if ($text[$pos] === '`') {
                $pos = $this->consumeBacktickRun($text, $pos, $backtickRuns, $cursorByLength);

                continue;
            }

            $nextLt = $pos;
            if ($nextLt + 1 >= $length) {
                break;
            }

            $next = $text[$nextLt + 1];
            if ($next === '<') {
                $pos = $nextLt + strspn($text, '<', $nextLt) - 1;

                continue;
            }

            if ($next === '`') {
                $pos++;

                continue;
            }

            if ($next !== '!' && $next !== '?' && ($nextLt + 2 >= $length || $text[$nextLt + 2] === '<')) {
                $pos = $nextLt + 2;

                continue;
            }

            if ($next === '!' && $nextLt + 3 < $length && $text[$nextLt + 2] === '-' && $text[$nextLt + 3] === '-') {
                $commentEnd = strpos($text, '-->', $nextLt + 4);
                if ($commentEnd === false) {
                    break;
                }

                $pos = $commentEnd + 3;

                continue;
            }

            if ($next === '!' || $next === '?') {
                $close = self::findTagClose($text, $nextLt + 2);
                if ($close === null) {
                    break;
                }

                $pos = $close + 1;

                continue;
            }

            $autolink = $this->matchAutolink($text, $nextLt, $hasAt);
            if ($autolink !== null) {
                $pos = $autolink['end'];

                continue;
            }

            if (! self::isAsciiAlpha($next) && $next !== '/') {
                $pos = $nextLt + 1;

                continue;
            }

            if (preg_match(self::HTML_TAG_PATTERN, $text, $matches, 0, $nextLt) === 1) {
                $tagClose = self::findTagClose($text, $nextLt + strlen($matches[0]) - 1);
                if ($tagClose === null) {
                    break;
                }

                $isClosing = $matches[1] === '/';
                $tagName = strtolower($matches[2]);
                $afterTag = $tagClose + 1;
                $isSelfClosing = str_ends_with(rtrim(substr($text, $nextLt, $tagClose - $nextLt)), '/');

                if (
                    ! $isClosing
                    && ! $isSelfClosing
                    && $this->isDropWithContentTag($tagName)
                    && ! self::isMarkdownVoidTag($tagName)
                ) {
                    $pos = $this->skipDroppedTagContent($text, $afterTag, $tagName);

                    continue;
                }

                if (! $this->isStandardHtmlTagName($tagName) || self::isMarkdownVoidTag($tagName)) {
                    $pos = $afterTag;

                    continue;
                }

                if ($isClosing) {
                    if (isset($stacks[$tagName]) && $stacks[$tagName] !== []) {
                        $openStart = array_pop($stacks[$tagName]);
                        $matchesMap[$openStart] = $afterTag;
                    }
                } elseif (! $isSelfClosing) {
                    $stacks[$tagName][] = $nextLt;
                }

                $pos = $afterTag;

                continue;
            }

            if ($hasColon && self::isAsciiAlpha($next) && preg_match(self::COLON_SCHEME_PATTERN, $text, $colonMatch, 0, $nextLt) === 1) {
                $close = self::findTagClose($text, $nextLt + strlen($colonMatch[0]));
                if ($close === null) {
                    break;
                }

                $pos = $close + 1;

                continue;
            }

            $pos = $nextLt + 1;
        }

        return $matchesMap;
    }

    /**
     * Match a strict CommonMark URI or email autolink starting at `$start` and validate its href.
     *
     * @return array{end: int, safe: bool, raw: string}|null
     */
    private function matchAutolink(string $text, int $start, bool $hasAt): ?array
    {
        $next = $text[$start + 1];

        if (
            ($next === 'h' || $next === 'H' || $next === 'm' || $next === 'M')
            && preg_match(self::SAFE_AUTOLINK_PATTERN, $text, $matches, 0, $start) === 1
        ) {
            return [
                'end' => $start + strlen($matches[0]),
                'safe' => $this->sanitizeLinkHref($matches[1]) !== null,
                'raw' => $matches[0],
            ];
        }

        if (
            $hasAt
            && $next !== '/'
            && self::isEmailAutolinkStartChar($next)
            && preg_match(self::EMAIL_AUTOLINK_PATTERN, $text, $matches, 0, $start) === 1
        ) {
            return [
                'end' => $start + strlen($matches[0]),
                'safe' => $this->sanitizeLinkHref('mailto:'.$matches[1]) !== null,
                'raw' => $matches[0],
            ];
        }

        return null;
    }

    private function isStandardHtmlTagName(string $lowerTagName): bool
    {
        return preg_match(self::STANDARD_TAG_NAME_PATTERN, $lowerTagName) === 1;
    }

    private static function isAsciiAlpha(string $char): bool
    {
        return ($char >= 'a' && $char <= 'z') || ($char >= 'A' && $char <= 'Z');
    }

    private static function isEmailAutolinkStartChar(string $char): bool
    {
        return self::isAsciiAlpha($char)
            || ($char >= '0' && $char <= '9')
            || str_contains(".!#$%&'*+/=?^_{|}~-", $char);
    }

    private function isDropWithContentTag(string $lowerTagName): bool
    {
        if (in_array($lowerTagName, self::DROP_WITH_CONTENT_TAGS, true)) {
            return true;
        }

        $colonPos = strrpos($lowerTagName, ':');
        if ($colonPos === false) {
            return false;
        }

        $localName = substr($lowerTagName, $colonPos + 1);

        return $localName !== '' && in_array($localName, self::DROP_WITH_CONTENT_TAGS, true);
    }

    private static function isMarkdownVoidTag(string $lowerTagName): bool
    {
        if (in_array($lowerTagName, self::MARKDOWN_VOID_TAGS, true)) {
            return true;
        }

        $colonPos = strrpos($lowerTagName, ':');
        if ($colonPos === false) {
            return false;
        }

        $localName = substr($lowerTagName, $colonPos + 1);

        return $localName !== '' && in_array($localName, self::MARKDOWN_VOID_TAGS, true);
    }

    private function skipDroppedTagContent(string $text, int $afterOpen, string $tagName): int
    {
        $escapedTag = preg_quote($tagName, '/');
        if (preg_match('/<\/'.$escapedTag.'(?:\s[^>]*)?>/i', $text, $closeMatch, PREG_OFFSET_CAPTURE, $afterOpen) === 1) {
            return $closeMatch[0][1] + strlen($closeMatch[0][0]);
        }

        return strlen($text);
    }

    private function tryConsumeRawHtml(string $text, int $start, bool $hasAt, bool $hasColon): ?int
    {
        $length = strlen($text);
        if ($start + 1 >= $length) {
            return null;
        }

        $next = $text[$start + 1];
        if ($next === '!' && $start + 3 < $length && $text[$start + 2] === '-' && $text[$start + 3] === '-') {
            $commentEnd = strpos($text, '-->', $start + 4);

            return $commentEnd === false ? $length : $commentEnd + 3;
        }

        if ($next === '!' || $next === '?') {
            $close = self::findTagClose($text, $start + 2);

            return $close === null ? $length : $close + 1;
        }

        $autolink = $this->matchAutolink($text, $start, $hasAt);
        if ($autolink !== null) {
            return $autolink['safe'] ? null : $autolink['end'];
        }

        if (! self::isAsciiAlpha($next) && $next !== '/') {
            return null;
        }

        if (preg_match(self::HTML_TAG_PATTERN, $text, $matches, 0, $start) === 1) {
            $tagClose = self::findTagClose($text, $start + strlen($matches[0]) - 1);
            if ($tagClose === null) {
                return $length;
            }

            $isClosing = $matches[1] === '/';
            $tagName = strtolower($matches[2]);
            $afterOpen = $tagClose + 1;

            if ($isClosing || ! $this->isDropWithContentTag($tagName)) {
                return $afterOpen;
            }

            if (self::isMarkdownVoidTag($tagName)) {
                return $afterOpen;
            }

            $beforeClose = rtrim(substr($text, $start, $tagClose - $start));
            if (str_ends_with($beforeClose, '/')) {
                return $afterOpen;
            }

            return $this->skipDroppedTagContent($text, $afterOpen, $tagName);
        }

        if ($hasColon && self::isAsciiAlpha($next) && preg_match(self::COLON_SCHEME_PATTERN, $text, $colonMatch, 0, $start) === 1) {
            $close = self::findTagClose($text, $start + strlen($colonMatch[0]));

            return $close === null ? $length : $close + 1;
        }

        return null;
    }

    /**
     * Find the closing `>` of an HTML5 tag following section 13.2.5.32-38 attribute parsing rules:
     * a leading `=` starts the attribute name, and quotes only delimit values immediately after `=`.
     */
    private static function findHtml5TagClose(string $html, int $start): ?int
    {
        $length = strlen($html);
        $i = $start;

        while ($i < $length) {
            $i += strspn($html, " \t\n\f\r/", $i);
            if ($i >= $length) {
                return null;
            }

            if ($html[$i] === '>') {
                return $i;
            }

            $i++;
            $i += strcspn($html, " \t\n\f\r/>=", $i);
            if ($i >= $length) {
                return null;
            }

            $i += strspn($html, " \t\n\f\r", $i);
            if ($i >= $length) {
                return null;
            }

            if ($html[$i] === '>') {
                return $i;
            }

            if ($html[$i] !== '=') {
                continue;
            }

            $i++;
            $i += strspn($html, " \t\n\f\r", $i);
            if ($i >= $length) {
                return null;
            }

            $char = $html[$i];
            if ($char === '>') {
                return $i;
            }

            if ($char === '"' || $char === "'") {
                $quoteEnd = strpos($html, $char, $i + 1);
                if ($quoteEnd === false) {
                    return null;
                }

                $i = $quoteEnd + 1;

                continue;
            }

            $i += strcspn($html, " \t\n\f\r>", $i);
        }

        return null;
    }

    private static function findTagClose(string $text, int $start): ?int
    {
        $length = strlen($text);
        $i = $start;

        while ($i < $length) {
            $i += strcspn($text, '>"\'', $i);
            if ($i >= $length) {
                return null;
            }

            $char = $text[$i];
            if ($char === '>') {
                return $i;
            }

            $quoteEnd = strpos($text, $char, $i + 1);
            if ($quoteEnd === false) {
                return null;
            }

            $i = $quoteEnd + 1;
        }

        return null;
    }

    private function stripControlChars(string $value): string
    {
        return preg_replace('/[\x00-\x1F\x7F]+/', '', $value) ?? '';
    }
}
