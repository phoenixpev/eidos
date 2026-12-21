<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Dom\Element as Html5Element;
use Dom\HTMLDocument;
use Dom\Node as Html5Node;
use Dom\Text as Html5Text;
use DOMAttr;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use InvalidArgumentException;

final class HtmlSanitizer
{
    private const MAX_DOM_DEPTH = 64;

    private const MAX_SVG_DEPTH = 32;

    private const MAX_SVG_BYTES = 524_288;

    private const SVG_NAMESPACE = 'http://www.w3.org/2000/svg';

    private const XHTML_NAMESPACE = 'http://www.w3.org/1999/xhtml';

    /** @var array<string, list<string>> */
    private const ALLOWED_TAGS = [
        'p' => [],
        'br' => [],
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
        'img' => ['src', 'alt', 'width', 'height'],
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

    /** @var array<string, list<string>> */
    private const ALLOWED_SVG_TAGS = [
        'svg' => ['viewBox', 'width', 'height', 'xmlns', 'fill', 'stroke'],
        'g' => ['fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity'],
        'path' => ['d', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity'],
        'polyline' => ['points', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity'],
        'line' => ['x1', 'y1', 'x2', 'y2', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity'],
        'circle' => ['cx', 'cy', 'r', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity'],
        'rect' => ['x', 'y', 'width', 'height', 'rx', 'ry', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity'],
    ];

    /**
     * Sanitize rich-text HTML via strict DOM allowlist tree walking (never regex stripping).
     *
     * Caller-provided `$allowedTags` are strictly intersected with the master safe allowlist
     * so callers can narrow allowed tags but can never widen them to dangerous elements.
     *
     * @param  list<string>|null  $allowedTags
     */
    public function sanitize(string $html, ?array $allowedTags = null): string
    {
        if ($html === '') {
            return '';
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
        $cleanRoot = $this->rebuildCleanSvgElement($cleanDocument, $root, 0, isRoot: true);
        if ($cleanRoot === null) {
            throw new InvalidArgumentException('Signature SVG root element must be <svg>.');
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
     */
    public function stripHtmlForMarkdown(string $markdown): string
    {
        if ($markdown === '') {
            return '';
        }

        $normalized = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $markdown);
        $lines = explode("\n", $normalized);

        $segments = [];
        $textBuffer = [];
        $inFence = false;
        $fenceChar = '';
        $fenceLength = 0;

        foreach ($lines as $line) {
            if (! $inFence) {
                if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $matches) === 1) {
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
            if (preg_match('/^ {0,3}'.$escapedFence.'{'.$fenceLength.',}\s*$/', $line) === 1) {
                $inFence = false;
                $fenceChar = '';
                $fenceLength = 0;
            }
        }

        if ($textBuffer !== []) {
            $segments[] = ['fenced' => false, 'content' => implode("\n", $textBuffer)];
        }

        $outputParts = [];
        foreach ($segments as $segment) {
            $outputParts[] = $segment['fenced']
                ? $segment['content']
                : $this->stripHtmlOutsideCodeSpans($segment['content']);
        }

        return implode("\n", $outputParts);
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
                if (! $attr instanceof DOMAttr) {
                    continue;
                }
                $rawAttributes[strtolower($attr->name)] = $attr->value;
            }

            $sanitizedAttributes = $this->resolveElementAttributes($tag, $rawAttributes);
            if ($sanitizedAttributes === null) {
                $parent->removeChild($child);

                continue;
            }

            $attributeNames = [];
            foreach ($child->attributes as $attr) {
                if (! $attr instanceof DOMAttr) {
                    continue;
                }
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
                if (! $attr instanceof DOMAttr) {
                    continue;
                }
                $rawAttributes[strtolower($attr->name)] = $attr->value;
            }

            $sanitizedAttributes = $this->resolveElementAttributes($tag, $rawAttributes);
            if ($sanitizedAttributes === null) {
                $parent->removeChild($child);

                continue;
            }

            $attributeNames = [];
            foreach ($child->attributes as $attr) {
                if (! $attr instanceof DOMAttr) {
                    continue;
                }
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
     * Returns null when the entire element must be dropped (e.g. `<img>` without a valid `src`).
     *
     * @param  array<string, string>  $attributes
     * @return array<string, string>|null
     */
    private function resolveElementAttributes(string $tag, array $attributes): ?array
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
                unset($sanitized['target']);
            } elseif (($sanitized['target'] ?? null) === '_blank') {
                $sanitized['rel'] = 'noopener noreferrer';
            }
        }

        if ($tag === 'img' && ! isset($sanitized['src'])) {
            return null;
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
            $cleanTitle = $this->stripControlChars($value);
            if ($cleanTitle !== '') {
                $sanitized['title'] = $cleanTitle;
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
            $sanitized['alt'] = $this->stripControlChars($value);

            return;
        }

        if ($name === 'width' || $name === 'height') {
            $trimmed = trim($value);
            if (preg_match('/^\d+$/', $trimmed) !== 1) {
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
        $trimmed = trim($rawUrl);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            return null;
        }

        if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/\\') || str_starts_with($trimmed, '\\')) {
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

                $host = parse_url($trimmed, PHP_URL_HOST);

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
        $trimmed = trim($rawUrl);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            return null;
        }

        if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/\\') || str_starts_with($trimmed, '\\')) {
            return null;
        }

        if (str_starts_with($trimmed, '/')) {
            return $trimmed;
        }

        $compact = preg_replace('/[\x00-\x20\x7F]+/', '', $trimmed);
        if (! is_string($compact) || $compact === '') {
            return null;
        }

        if (preg_match('/^https?:\/\//i', $trimmed) === 1) {
            $host = parse_url($trimmed, PHP_URL_HOST);

            return is_string($host) && $host !== '' ? $trimmed : null;
        }

        if (preg_match('/^data:image\/(png|jpeg|webp|gif);base64,([A-Za-z0-9+\/]+={0,2})$/i', $trimmed, $matches) === 1) {
            if (base64_decode($matches[2], true) === false) {
                return null;
            }

            return 'data:image/'.strtolower($matches[1]).';base64,'.$matches[2];
        }

        return null;
    }

    private function rebuildCleanSvgElement(
        DOMDocument $targetDocument,
        DOMElement $source,
        int $depth,
        bool $isRoot,
    ): ?DOMElement {
        if ($depth > self::MAX_SVG_DEPTH) {
            return null;
        }

        $tag = $source->localName;
        if (
            ! array_key_exists($tag, self::ALLOWED_SVG_TAGS)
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
            if (! $attr instanceof DOMAttr) {
                continue;
            }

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

        foreach ($source->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            $cleanChild = $this->rebuildCleanSvgElement($targetDocument, $child, $depth + 1, isRoot: false);
            if ($cleanChild !== null) {
                $cleanElement->appendChild($cleanChild);
            }
        }

        return $cleanElement;
    }

    private function isValidSvgAttributeValue(string $name, string $value): bool
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return false;
        }

        if (preg_match('/(?:url|expression)\s*\(|(?:javascript|vbscript|data)\s*:/i', $value) === 1) {
            return false;
        }

        return match ($name) {
            'xmlns' => $value === self::SVG_NAMESPACE,
            'd' => preg_match('/^[MmLlHhVvCcSsQqTtAaZz0-9eE.,+\-\s]*$/', $value) === 1,
            'points' => preg_match('/^[0-9eE.,+\-\s]*$/', $value) === 1,
            'viewBox' => preg_match('/^\s*-?\d+(?:\.\d+)?[\s,]+-?\d+(?:\.\d+)?[\s,]+\d+(?:\.\d+)?[\s,]+\d+(?:\.\d+)?\s*$/', $value) === 1,
            'width', 'height', 'stroke-width' => preg_match('/^\d+(?:\.\d+)?(?:px)?$/i', trim($value)) === 1,
            'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry' => preg_match('/^-?\d+(?:\.\d+)?$/', trim($value)) === 1,
            'opacity' => is_numeric(trim($value)) && (float) trim($value) >= 0.0 && (float) trim($value) <= 1.0,
            'stroke-linecap' => in_array(trim($value), ['butt', 'round', 'square'], true),
            'stroke-linejoin' => in_array(trim($value), ['miter', 'round', 'bevel', 'arcs', 'miter-clip'], true),
            'fill', 'stroke' => $this->isValidSvgColor($value),
            default => false,
        };
    }

    private function isValidSvgColor(string $value): bool
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return false;
        }

        return preg_match('/^(?:none|currentColor|transparent|#[0-9a-fA-F]{3,8}|[a-zA-Z]{3,24}|rgba?\([\d.,\s%]+\)|hsla?\([\d.,\s%]+\))$/i', $trimmed) === 1;
    }

    private function stripHtmlOutsideCodeSpans(string $text): string
    {
        $length = strlen($text);
        $index = 0;
        $result = '';

        while ($index < $length) {
            $char = $text[$index];

            if ($char === '`') {
                $tickEnd = $index;
                while ($tickEnd < $length && $text[$tickEnd] === '`') {
                    $tickEnd++;
                }

                $tickCount = $tickEnd - $index;
                $closing = $this->findClosingBackticks($text, $tickEnd, $tickCount);
                if ($closing !== null) {
                    $result .= substr($text, $index, ($closing + $tickCount) - $index);
                    $index = $closing + $tickCount;

                    continue;
                }

                $result .= substr($text, $index, $tickCount);
                $index = $tickEnd;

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
