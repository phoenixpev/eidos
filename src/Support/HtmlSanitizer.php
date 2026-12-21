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
    private const int MAX_INPUT_BYTES = 2_000_000;

    private const int MAX_URL_LENGTH = 2048;

    private const int MAX_DATA_IMAGE_LENGTH = 2_000_000;

    private const int MAX_DOM_DEPTH = 64;

    private const int MAX_SVG_DEPTH = 32;

    private const int MAX_SVG_BYTES = 524_288;

    private const int MAX_MARKDOWN_STRIP_PASSES = 16;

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
                in_array($tag, self::DROP_WITH_CONTENT_TAGS, true)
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
                in_array($tag, self::DROP_WITH_CONTENT_TAGS, true)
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

    private function stripHtmlOutsideCodeSpansPass(string $text): string
    {
        $length = strlen($text);
        $index = 0;
        $result = '';
        /** @var array<int, true> $unmatchedLengths */
        $unmatchedLengths = [];

        while ($index < $length) {
            $char = $text[$index];

            if ($char === '`') {
                $end = $this->consumeBacktickRun($text, $index, $unmatchedLengths);
                $result .= substr($text, $index, $end - $index);
                $index = $end;

                continue;
            }

            if ($char === '<') {
                $consumed = $this->tryConsumeRawHtml($text, $index);
                if ($consumed !== null) {
                    $index = $consumed;

                    continue;
                }
            }

            $result .= $char;
            $index++;
        }

        return $result;
    }

    private function sanitizeHtmlOutsideCodeSpans(string $text): string
    {
        $current = $text;

        for ($iteration = 0; $iteration < self::MAX_MARKDOWN_STRIP_PASSES; $iteration++) {
            $next = $this->sanitizeHtmlOutsideCodeSpansPass($current);
            if ($next === $current) {
                return $current;
            }

            $current = $next;
        }

        return $this->escapeAngleBracketsOutsideCodeSpans($current);
    }

    private function sanitizeHtmlOutsideCodeSpansPass(string $text): string
    {
        $length = strlen($text);
        $index = 0;
        $result = '';
        /** @var array<int, true> $unmatchedLengths */
        $unmatchedLengths = [];

        while ($index < $length) {
            $char = $text[$index];

            if ($char === '`') {
                $end = $this->consumeBacktickRun($text, $index, $unmatchedLengths);
                $result .= substr($text, $index, $end - $index);
                $index = $end;

                continue;
            }

            if ($char === '<') {
                $sanitized = $this->trySanitizeRawHtml($text, $index);
                if ($sanitized !== null) {
                    $result .= $sanitized['html'];
                    $index = $sanitized['next'];

                    continue;
                }
            }

            $result .= $char;
            $index++;
        }

        return $result;
    }

    private function escapeAngleBracketsOutsideCodeSpans(string $text): string
    {
        $length = strlen($text);
        $index = 0;
        $result = '';
        /** @var array<int, true> $unmatchedLengths */
        $unmatchedLengths = [];

        while ($index < $length) {
            $char = $text[$index];

            if ($char === '`') {
                $end = $this->consumeBacktickRun($text, $index, $unmatchedLengths);
                $result .= substr($text, $index, $end - $index);
                $index = $end;

                continue;
            }

            $result .= $char === '<' ? '&lt;' : $char;
            $index++;
        }

        return $result;
    }

    /**
     * @param  array<int, true>  $unmatchedLengths
     */
    private function consumeBacktickRun(string $text, int $start, array &$unmatchedLengths): int
    {
        $length = strlen($text);
        $tickEnd = $start;
        while ($tickEnd < $length && $text[$tickEnd] === '`') {
            $tickEnd++;
        }

        $tickCount = $tickEnd - $start;
        if (! isset($unmatchedLengths[$tickCount])) {
            $closing = $this->findClosingBackticks($text, $tickEnd, $tickCount);
            if ($closing !== null) {
                return $closing + $tickCount;
            }

            $unmatchedLengths[$tickCount] = true;
        }

        return $tickEnd;
    }

    /**
     * @return array{next: int, html: string}|null
     */
    private function trySanitizeRawHtml(string $text, int $start): ?array
    {
        $length = strlen($text);
        if ($start + 1 >= $length) {
            return null;
        }

        if (str_starts_with(substr($text, $start, 4), '<!--')) {
            $commentEnd = strpos($text, '-->', $start + 4);

            return [
                'next' => $commentEnd === false ? $length : $commentEnd + 3,
                'html' => '',
            ];
        }

        $next = $text[$start + 1];
        if ($next === '!' || $next === '?') {
            $close = $this->findTagClose($text, $start + 2);

            return [
                'next' => $close === null ? $length : $close + 1,
                'html' => '',
            ];
        }

        if (preg_match('/\G<(\/?)([A-Za-z][A-Za-z0-9\-]*)([\s\/>:])/', $text, $matches, 0, $start) !== 1) {
            return null;
        }

        $isClosing = $matches[1] === '/';
        $tagName = strtolower($matches[2]);
        $delimiter = $matches[3];

        if ($delimiter === ':') {
            if (! $isClosing && in_array($tagName, ['javascript', 'vbscript', 'data'], true)) {
                $close = $this->findTagClose($text, $start + 1);

                return [
                    'next' => $close === null ? $length : $close + 1,
                    'html' => '',
                ];
            }

            return null;
        }

        $tagClose = $this->findTagClose($text, $start + strlen($matches[0]) - 1);
        if ($tagClose === null) {
            return ['next' => $length, 'html' => ''];
        }

        $afterOpen = $tagClose + 1;
        if ($isClosing) {
            return ['next' => $afterOpen, 'html' => ''];
        }

        $beforeClose = rtrim(substr($text, $start, $tagClose - $start));
        $isSelfClosing = str_ends_with($beforeClose, '/');

        if (in_array($tagName, self::DROP_WITH_CONTENT_TAGS, true)) {
            if (in_array($tagName, self::MARKDOWN_VOID_TAGS, true) || $isSelfClosing) {
                return ['next' => $afterOpen, 'html' => ''];
            }

            return [
                'next' => $this->skipDroppedTagContent($text, $afterOpen, $tagName),
                'html' => '',
            ];
        }

        if (in_array($tagName, self::MARKDOWN_VOID_TAGS, true) || $isSelfClosing) {
            return [
                'next' => $afterOpen,
                'html' => $this->sanitize(substr($text, $start, $afterOpen - $start)),
            ];
        }

        $closeEnd = $this->findMatchingCloseTagEnd($text, $afterOpen, $tagName);
        $end = $closeEnd ?? $afterOpen;

        return [
            'next' => $end,
            'html' => $this->sanitize(substr($text, $start, $end - $start)),
        ];
    }

    private function findMatchingCloseTagEnd(string $text, int $start, string $tagName): ?int
    {
        $length = strlen($text);
        $pos = $start;
        $depth = 1;

        while ($pos < $length) {
            $nextLt = strpos($text, '<', $pos);
            if ($nextLt === false) {
                return null;
            }

            if (str_starts_with(substr($text, $nextLt, 4), '<!--')) {
                $commentEnd = strpos($text, '-->', $nextLt + 4);
                if ($commentEnd === false) {
                    return $length;
                }

                $pos = $commentEnd + 3;

                continue;
            }

            if (preg_match('/\G<(\/?)([A-Za-z][A-Za-z0-9\-]*)([\s\/>])/', $text, $matches, 0, $nextLt) !== 1) {
                $pos = $nextLt + 1;

                continue;
            }

            $tagClose = $this->findTagClose($text, $nextLt + strlen($matches[0]) - 1);
            if ($tagClose === null) {
                return null;
            }

            $isClosing = $matches[1] === '/';
            $currentTag = strtolower($matches[2]);
            $afterTag = $tagClose + 1;
            $isSelfClosing = str_ends_with(rtrim(substr($text, $nextLt, $tagClose - $nextLt)), '/');

            if (! $isClosing && ! $isSelfClosing && in_array($currentTag, self::DROP_WITH_CONTENT_TAGS, true) && ! in_array($currentTag, self::MARKDOWN_VOID_TAGS, true)) {
                $pos = $this->skipDroppedTagContent($text, $afterTag, $currentTag);
                if ($pos >= $length) {
                    return $length;
                }

                continue;
            }

            if ($currentTag === $tagName) {
                if ($isClosing) {
                    $depth--;
                    if ($depth === 0) {
                        return $afterTag;
                    }
                } elseif (! $isSelfClosing) {
                    $depth++;
                }
            }

            $pos = $afterTag;
        }

        return null;
    }

    private function skipDroppedTagContent(string $text, int $afterOpen, string $tagName): int
    {
        $escapedTag = preg_quote($tagName, '/');
        if (preg_match('/<\/'.$escapedTag.'(?:\s[^>]*)?>/i', $text, $closeMatch, PREG_OFFSET_CAPTURE, $afterOpen) === 1) {
            return $closeMatch[0][1] + strlen($closeMatch[0][0]);
        }

        return strlen($text);
    }

    private function findClosingBackticks(string $text, int $start, int $count): ?int
    {
        $length = strlen($text);
        $pos = $start;

        while ($pos < $length) {
            if ($text[$pos] !== '`') {
                $pos++;

                continue;
            }

            $runEnd = $pos;
            while ($runEnd < $length && $text[$runEnd] === '`') {
                $runEnd++;
            }

            if (($runEnd - $pos) === $count) {
                return $pos;
            }

            $pos = $runEnd;
        }

        return null;
    }

    private function tryConsumeRawHtml(string $text, int $start): ?int
    {
        $length = strlen($text);
        if ($start + 1 >= $length) {
            return null;
        }

        if (str_starts_with(substr($text, $start, 4), '<!--')) {
            $commentEnd = strpos($text, '-->', $start + 4);

            return $commentEnd === false ? $length : $commentEnd + 3;
        }

        $next = $text[$start + 1];
        if ($next === '!' || $next === '?') {
            $close = $this->findTagClose($text, $start + 2);

            return $close === null ? $length : $close + 1;
        }

        if (preg_match('/\G<(\/?)([A-Za-z][A-Za-z0-9\-]*)([\s\/>:])/', $text, $matches, 0, $start) !== 1) {
            return null;
        }

        $isClosing = $matches[1] === '/';
        $tagName = strtolower($matches[2]);
        $delimiter = $matches[3];

        if ($delimiter === ':') {
            if (! $isClosing && in_array($tagName, ['javascript', 'vbscript', 'data'], true)) {
                $close = $this->findTagClose($text, $start + 1);

                return $close === null ? $length : $close + 1;
            }

            return null;
        }

        $tagClose = $this->findTagClose($text, $start + strlen($matches[0]) - 1);
        if ($tagClose === null) {
            return $length;
        }

        $afterOpen = $tagClose + 1;
        if ($isClosing || ! in_array($tagName, self::DROP_WITH_CONTENT_TAGS, true)) {
            return $afterOpen;
        }

        if (in_array($tagName, self::MARKDOWN_VOID_TAGS, true)) {
            return $afterOpen;
        }

        $beforeClose = rtrim(substr($text, $start, $tagClose - $start));
        if (str_ends_with($beforeClose, '/')) {
            return $afterOpen;
        }

        $escapedTag = preg_quote($tagName, '/');
        if (preg_match('/<\/'.$escapedTag.'(?:\s[^>]*)?>/i', $text, $closeMatch, PREG_OFFSET_CAPTURE, $afterOpen) === 1) {
            return $closeMatch[0][1] + strlen($closeMatch[0][0]);
        }

        return $length;
    }

    private function findTagClose(string $text, int $start): ?int
    {
        $length = strlen($text);
        $quote = null;

        for ($i = $start; $i < $length; $i++) {
            $char = $text[$i];

            if ($quote !== null) {
                if ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;

                continue;
            }

            if ($char === '>') {
                return $i;
            }
        }

        return null;
    }

    private function stripControlChars(string $value): string
    {
        return preg_replace('/[\x00-\x1F\x7F]+/', '', $value) ?? '';
    }
}
