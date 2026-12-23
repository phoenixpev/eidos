<?php

declare(strict_types=1);

namespace Eidos\Forms\Moderation;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Drivers\Moderation\ModerationManager;
use Eidos\Forms\Events\ContentFlagged;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;

final class ModerationService
{
    /** @var list<string> */
    private const BLOCK_HTML_TAGS = [
        'address',
        'article',
        'aside',
        'blockquote',
        'br',
        'div',
        'h1',
        'h2',
        'h3',
        'h4',
        'h5',
        'h6',
        'li',
        'ol',
        'p',
        'pre',
        'section',
        'table',
        'td',
        'th',
        'tr',
        'ul',
    ];

    /** @var list<string> */
    private const BLOCK_TIPTAP_TYPES = [
        'blockquote',
        'bulletList',
        'codeBlock',
        'hardBreak',
        'heading',
        'listItem',
        'orderedList',
        'paragraph',
        'tableCell',
        'tableHeader',
        'tableRow',
    ];

    /** @var array<string, string> */
    private const PII_LABELS = [
        'email' => 'an email address',
        'phone' => 'a phone number',
        'card' => 'a card number',
        'iban' => 'an IBAN',
        'uk_nino' => 'a UK National Insurance number',
        'us_ssn' => 'a US Social Security number',
        'ipv4' => 'an IP address',
    ];

    private readonly Container $container;

    /** @var array<string, ModerationOutcome> */
    private array $memo = [];

    public function __construct(
        private readonly ModerationManager $manager,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    public function flushMemo(): void
    {
        $this->memo = [];
    }

    public function isEnabled(): bool
    {
        if (! $this->container->bound('config')) {
            return true;
        }

        return $this->container->make('config')->get('form-builder.moderation.enabled', true) !== false;
    }

    public function resolveFieldConfig(
        FieldContract $field,
        ModerationContext $context,
        ?FieldModerationConfig $override = null,
    ): ?FieldModerationConfig {
        $fieldConfig = $override;
        if ($fieldConfig === null && method_exists($field, 'getModerationConfig')) {
            $candidate = $field->getModerationConfig();
            if ($candidate instanceof FieldModerationConfig) {
                $fieldConfig = $candidate;
            }
        }

        return FieldModerationConfig::fromDefaults($context->defaults, $fieldConfig);
    }

    public function evaluate(
        FieldContract $field,
        mixed $value,
        ModerationContext $context,
        ?FieldModerationConfig $config = null,
    ): ModerationOutcome {
        if (! $this->isEnabled()) {
            return ModerationOutcome::clean();
        }

        $effectiveConfig = $this->resolveFieldConfig($field, $context, $config);
        if ($effectiveConfig === null || $effectiveConfig->disabled) {
            return ModerationOutcome::clean();
        }

        $text = $this->extractText($field, $value);
        if ($text === null || trim($text) === '') {
            return ModerationOutcome::clean();
        }

        $fieldPath = $context->fieldPath ?? $field->getPath();
        $memoKey = $this->buildMemoKey($fieldPath, $text, $context, $effectiveConfig);

        if (! $this->manager->isFaking() && isset($this->memo[$memoKey])) {
            return $this->memo[$memoKey];
        }

        $outcome = $this->manager->evaluate($field, $text, $context, $effectiveConfig);

        if (! $this->manager->isFaking()) {
            $this->memo[$memoKey] = $outcome;
        }

        return $outcome;
    }

    /**
     * Extract plain text for moderation from scalar, tag-list, key-value, HTML, or Tiptap JSON values.
     */
    public function extractText(FieldContract $field, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $component = $field->getComponent();

        if ($component === 'rich-text') {
            $tiptap = $this->decodeTiptapDocument($value);
            if ($tiptap !== null) {
                $segments = [];
                $this->collectTiptapSegments($tiptap, $segments);
                $joined = implode('', $segments);

                return $joined !== '' ? $joined : null;
            }

            if (is_string($value)) {
                $extracted = $this->extractHtmlText($value);

                return $extracted !== '' ? $extracted : null;
            }

            return null;
        }

        if ($component === 'tag-input' && is_array($value)) {
            $tags = [];
            foreach ($value as $entry) {
                if (is_string($entry)) {
                    $tags[] = $entry;
                }
            }

            return $tags !== [] ? implode("\n", $tags) : null;
        }

        if ($component === 'key-value' && is_array($value)) {
            $values = [];
            if (array_is_list($value)) {
                foreach ($value as $row) {
                    if (is_array($row) && array_key_exists('value', $row) && is_string($row['value'])) {
                        $values[] = $row['value'];
                    }
                }
            } else {
                foreach ($value as $entryValue) {
                    if (is_string($entryValue)) {
                        $values[] = $entryValue;
                    }
                }
            }

            return $values !== [] ? implode("\n", $values) : null;
        }

        if (is_string($value)) {
            return $value !== '' ? $value : null;
        }

        return null;
    }

    /**
     * Apply merged UTF-8 code point redaction spans without breaking HTML markup or Tiptap JSON structure.
     *
     * @param  list<array{0: int, 1: int}>  $spans
     */
    public function redactValue(
        FieldContract $field,
        mixed $value,
        array $spans,
        ?string $placeholder = null,
    ): mixed {
        $merged = ModerationOutcome::mergeSpans($spans);
        if ($merged === [] || $value === null) {
            return $value;
        }

        $token = $placeholder ?? $this->redactionPlaceholder();
        $component = $field->getComponent();

        if ($component === 'rich-text') {
            $tiptap = $this->decodeTiptapDocument($value);
            if ($tiptap !== null) {
                $offset = 0;
                $this->redactTiptapNode($tiptap, $merged, $token, $offset);

                if (is_string($value)) {
                    $encoded = json_encode($tiptap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                    return $encoded !== false ? $encoded : $value;
                }

                return $tiptap;
            }

            if (is_string($value)) {
                return $this->redactHtml($value, $merged, $token);
            }

            return $value;
        }

        if ($component === 'tag-input' && is_array($value)) {
            $offset = 0;
            $result = [];

            foreach ($value as $key => $entry) {
                if (! is_string($entry)) {
                    $result[$key] = $entry;

                    continue;
                }

                $entryLen = mb_strlen($entry, 'UTF-8');
                $result[$key] = $this->spliceRelativeSpans($entry, $offset, $entryLen, $merged, $token);
                $offset += $entryLen + 1;
            }

            return $result;
        }

        if ($component === 'key-value' && is_array($value)) {
            $offset = 0;
            $result = [];

            if (array_is_list($value)) {
                foreach ($value as $row) {
                    if (! is_array($row) || ! array_key_exists('value', $row) || ! is_string($row['value'])) {
                        $result[] = $row;

                        continue;
                    }

                    $entryLen = mb_strlen($row['value'], 'UTF-8');
                    $row['value'] = $this->spliceRelativeSpans($row['value'], $offset, $entryLen, $merged, $token);
                    $offset += $entryLen + 1;
                    $result[] = $row;
                }

                return $result;
            }

            foreach ($value as $key => $entryValue) {
                if (! is_string($entryValue)) {
                    $result[$key] = $entryValue;

                    continue;
                }

                $entryLen = mb_strlen($entryValue, 'UTF-8');
                $result[$key] = $this->spliceRelativeSpans($entryValue, $offset, $entryLen, $merged, $token);
                $offset += $entryLen + 1;
            }

            return $result;
        }

        if (is_string($value)) {
            return $this->spliceSpans($value, $merged, $token);
        }

        return $value;
    }

    /**
     * Apply redactions across all outcomes for a submission payload.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, ModerationOutcome>  $outcomes  Keyed by concrete field path.
     * @param  array<string, FieldContract>  $fields  Keyed by concrete field path.
     * @return array{values: array<string, mixed>, redactedPaths: list<string>}
     */
    public function applyRedactions(
        array $values,
        array $outcomes,
        array $fields,
        ?string $placeholder = null,
    ): array {
        $redactedPaths = [];
        $token = $placeholder ?? $this->redactionPlaceholder();

        foreach ($outcomes as $fieldPath => $outcome) {
            $spans = $outcome->redactSpans();
            if ($spans === []) {
                continue;
            }

            $field = $fields[$fieldPath] ?? null;
            if (! $field instanceof FieldContract || ! PathResolver::exists($values, $fieldPath)) {
                continue;
            }

            $currentValue = PathResolver::get($values, $fieldPath);
            $redactedValue = $this->redactValue($field, $currentValue, $spans, $token);
            PathResolver::set($values, $fieldPath, $redactedValue);
            $redactedPaths[] = $fieldPath;
        }

        return [
            'values' => $values,
            'redactedPaths' => array_values(array_unique($redactedPaths)),
        ];
    }

    /**
     * Build the redacted `meta.moderation` summary without dispatching events.
     *
     * @param  array<string, ModerationOutcome>  $outcomes  Keyed by concrete field path.
     * @param  list<string>  $redactedPaths
     * @return array{
     *     status: string,
     *     error: bool,
     *     flags: list<array{field: string, category: string, score: float, moderator: string}>,
     *     redacted_paths: list<string>,
     * }
     */
    public static function buildSummaryMeta(array $outcomes, array $redactedPaths = []): array
    {
        $metaFlags = [];
        $hasErrors = false;
        $hasFlagAction = false;

        foreach ($outcomes as $fieldPath => $outcome) {
            if ($outcome->hasErrors) {
                $hasErrors = true;
            }

            if ($outcome->shouldFlag()) {
                $hasFlagAction = true;
            }

            foreach ($outcome->toMetaFlags($fieldPath) as $entry) {
                $metaFlags[] = $entry;
            }
        }

        $normalizedRedacted = array_values(array_unique($redactedPaths));
        $status = 'clean';
        if ($hasFlagAction) {
            $status = 'flagged';
        } elseif ($normalizedRedacted !== []) {
            $status = 'redacted';
        } elseif ($metaFlags !== []) {
            $status = 'warned';
        }

        return [
            'status' => $status,
            'error' => $hasErrors,
            'flags' => $metaFlags,
            'redacted_paths' => $normalizedRedacted,
        ];
    }

    /**
     * Build the redacted `meta.moderation` summary and dispatch ContentFlagged after commit when needed.
     *
     * @param  array<string, ModerationOutcome>  $outcomes  Keyed by concrete field path.
     * @param  list<string>  $redactedPaths
     * @return array{
     *     status: string,
     *     error: bool,
     *     flags: list<array{field: string, category: string, score: float, moderator: string}>,
     *     redacted_paths: list<string>,
     * }
     */
    public function recordFlags(
        string $formKey,
        int|string|null $tenantId,
        ?string $submissionId,
        array $outcomes,
        array $redactedPaths = [],
    ): array {
        $summary = self::buildSummaryMeta($outcomes, $redactedPaths);

        if ($summary['status'] === 'flagged' || ($summary['error'] && $summary['flags'] !== [])) {
            $this->dispatchEvent(new ContentFlagged(
                formKey: $formKey,
                tenantId: $tenantId,
                submissionId: $submissionId,
                flags: $summary['flags'],
            ));
        }

        return $summary;
    }

    /**
     * Format a user-facing moderation message without ever echoing raw PII values.
     */
    public function formatMessage(
        ModerationOutcome $outcome,
        ModerationAction $action,
        FieldModerationConfig $config,
        ?bool $revealMatches = null,
    ): string {
        $flags = $outcome->flagsForAction($action);
        if ($flags === []) {
            $flags = $outcome->flags;
        }

        $primary = $flags[0] ?? null;
        if ($primary !== null) {
            $custom = $config->messageFor($primary->category);
            if ($custom !== null) {
                return $custom;
            }
        }

        $shouldReveal = $revealMatches ?? $this->shouldRevealMatches();

        if ($primary !== null && $primary->category === ModerationCategory::Pii) {
            $detector = strtolower((string) ($primary->label ?? ''));
            $piiLabel = self::PII_LABELS[$detector] ?? 'personal information';

            return match ($action) {
                ModerationAction::Redact => "We'll remove {$piiLabel} you entered before saving.",
                ModerationAction::Block => "Please remove {$piiLabel} before submitting. Do not share sensitive details here.",
                default => "It looks like you've included {$piiLabel}. Please don't share personal details here.",
            };
        }

        if ($primary !== null && $primary->label === 'moderation_error') {
            return 'Content moderation is temporarily unavailable. Please try again.';
        }

        if ($shouldReveal && $primary !== null && $primary->label !== null && trim($primary->label) !== '') {
            $terms = [];
            foreach ($flags as $flag) {
                if ($flag->category === ModerationCategory::Pii || $flag->label === null || trim($flag->label) === '') {
                    continue;
                }

                foreach (explode(', ', $flag->label) as $part) {
                    $clean = trim($part);
                    if ($clean !== '' && ! in_array($clean, $terms, true)) {
                        $terms[] = $clean;
                    }
                }
            }

            if ($terms !== []) {
                $quoted = implode(', ', array_map(static fn (string $t): string => "“{$t}”", $terms));

                return match ($action) {
                    ModerationAction::Redact => "We'll remove the following before saving: {$quoted}.",
                    ModerationAction::Block => "Please remove: {$quoted}.",
                    default => "Please review your wording: {$quoted}.",
                };
            }
        }

        return match ($action) {
            ModerationAction::Redact => "We'll remove restricted content before saving.",
            ModerationAction::Block => 'This content violates our moderation policy. Please revise it before submitting.',
            default => 'This text may contain inappropriate content. Please review it before submitting.',
        };
    }

    public function redactionPlaceholder(): string
    {
        if (! $this->container->bound('config')) {
            return '[removed]';
        }

        $value = $this->container->make('config')->get('form-builder.moderation.redaction_placeholder', '[removed]');

        return is_string($value) && $value !== '' ? $value : '[removed]';
    }

    private function shouldRevealMatches(): bool
    {
        if (! $this->container->bound('config')) {
            return false;
        }

        return $this->container->make('config')->get('form-builder.moderation.reveal_matches', false) === true;
    }

    private function buildMemoKey(
        string $fieldPath,
        string $text,
        ModerationContext $context,
        FieldModerationConfig $config,
    ): string {
        $signature = json_encode([
            $fieldPath,
            $context->formKey,
            $context->tenantId,
            $context->locale,
            $context->isPrecognition,
            $context->allowRemote,
            array_map(static fn (ModerationCategory $c): string => $c->value, $config->categories),
            $config->defaultAction->value,
            array_map(static fn (ModerationAction $a): string => $a->value, $config->categoryActions),
            $config->threshold,
            $config->using,
            $config->liveRemote,
            $config->allowRemote,
        ], JSON_THROW_ON_ERROR);

        return hash('sha256', $signature."\0".$text);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeTiptapDocument(mixed $value): ?array
    {
        if (is_array($value) && ($value['type'] ?? null) === 'doc') {
            /** @var array<string, mixed> $value */
            return $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if (! str_starts_with($trimmed, '{')) {
            return null;
        }

        $decoded = json_decode($trimmed, true);
        if (is_array($decoded) && ($decoded['type'] ?? null) === 'doc') {
            /** @var array<string, mixed> $decoded */
            return $decoded;
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @param  list<string>  $segments
     */
    private function collectTiptapSegments(array $node, array &$segments): void
    {
        $type = $node['type'] ?? null;

        if ($type === 'text' && isset($node['text']) && is_string($node['text'])) {
            $segments[] = $node['text'];

            return;
        }

        $isBlock = is_string($type) && in_array($type, self::BLOCK_TIPTAP_TYPES, true);
        if ($isBlock && $segments !== [] && ! str_ends_with($segments[count($segments) - 1], "\n")) {
            $segments[] = "\n";
        }

        $content = $node['content'] ?? null;
        if (is_array($content)) {
            foreach ($content as $child) {
                if (is_array($child)) {
                    $this->collectTiptapSegments($child, $segments);
                }
            }
        }

        if ($isBlock && $type !== 'hardBreak' && $segments !== [] && ! str_ends_with($segments[count($segments) - 1], "\n")) {
            $segments[] = "\n";
        }
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @param  list<array{0: int, 1: int}>  $mergedSpans
     */
    private function redactTiptapNode(
        array &$node,
        array $mergedSpans,
        string $placeholder,
        int &$offset,
        bool &$endsWithNewline = false,
    ): void {
        $type = $node['type'] ?? null;

        if ($type === 'text' && isset($node['text']) && is_string($node['text'])) {
            $originalText = $node['text'];
            $nodeLen = mb_strlen($originalText, 'UTF-8');
            $node['text'] = $this->spliceRelativeSpans($originalText, $offset, $nodeLen, $mergedSpans, $placeholder);
            $offset += $nodeLen;
            $endsWithNewline = str_ends_with($originalText, "\n");

            return;
        }

        $isBlock = is_string($type) && in_array($type, self::BLOCK_TIPTAP_TYPES, true);
        if ($isBlock && $offset > 0 && ! $endsWithNewline) {
            $offset++;
            $endsWithNewline = true;
        }

        if (isset($node['content']) && is_array($node['content'])) {
            foreach ($node['content'] as $idx => $child) {
                if (is_array($child)) {
                    $this->redactTiptapNode($child, $mergedSpans, $placeholder, $offset, $endsWithNewline);
                    $node['content'][$idx] = $child;
                }
            }
        }

        if ($isBlock && $type !== 'hardBreak' && $offset > 0 && ! $endsWithNewline) {
            $offset++;
            $endsWithNewline = true;
        }
    }

    private function extractHtmlText(string $html): string
    {
        $dom = $this->loadHtmlDocument($html);
        if ($dom === null) {
            return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        $body = $dom->getElementsByTagName('body')->item(0);
        if (! $body instanceof DOMElement) {
            return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        $segments = [];
        $this->collectDomTextSegments($body, $segments);

        return implode('', $segments);
    }

    /**
     * @param  list<array{0: int, 1: int}>  $mergedSpans
     */
    private function redactHtml(string $html, array $mergedSpans, string $placeholder): string
    {
        $dom = $this->loadHtmlDocument($html);
        if ($dom === null) {
            return $html;
        }

        $body = $dom->getElementsByTagName('body')->item(0);
        if (! $body instanceof DOMElement) {
            return $html;
        }

        $offset = 0;
        $endsWithNewline = false;
        $this->redactDomNode($body, $mergedSpans, $placeholder, $offset, $endsWithNewline);

        $output = '';
        foreach ($body->childNodes as $child) {
            $fragment = $dom->saveHTML($child);
            if ($fragment !== false) {
                $output .= $fragment;
            }
        }

        return $output;
    }

    private function loadHtmlDocument(string $html): ?DOMDocument
    {
        $previous = libxml_use_internal_errors(true);

        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>'.$html.'</body></html>';
            $loaded = $dom->loadHTML($wrapped, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

            return $loaded ? $dom : null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * @param  list<string>  $segments
     */
    private function collectDomTextSegments(DOMNode $node, array &$segments): void
    {
        if ($node instanceof DOMText) {
            $text = $node->data;
            if ($text !== '') {
                $segments[] = $text;
            }

            return;
        }

        $tag = $node instanceof DOMElement ? strtolower($node->tagName) : '';
        $isBlock = $tag !== 'body' && in_array($tag, self::BLOCK_HTML_TAGS, true);

        if ($isBlock && $segments !== [] && ! str_ends_with($segments[count($segments) - 1], "\n")) {
            $segments[] = "\n";
        }

        foreach ($node->childNodes as $child) {
            $this->collectDomTextSegments($child, $segments);
        }

        if ($isBlock && $tag !== 'br' && $segments !== [] && ! str_ends_with($segments[count($segments) - 1], "\n")) {
            $segments[] = "\n";
        }
    }

    /**
     * @param  list<array{0: int, 1: int}>  $mergedSpans
     */
    private function redactDomNode(
        DOMNode $node,
        array $mergedSpans,
        string $placeholder,
        int &$offset,
        bool &$endsWithNewline,
    ): void {
        if ($node instanceof DOMText) {
            $text = $node->data;
            if ($text === '') {
                return;
            }

            $len = mb_strlen($text, 'UTF-8');
            $node->data = $this->spliceRelativeSpans($text, $offset, $len, $mergedSpans, $placeholder);
            $offset += $len;
            $endsWithNewline = str_ends_with($text, "\n");

            return;
        }

        $tag = $node instanceof DOMElement ? strtolower($node->tagName) : '';
        $isBlock = $tag !== 'body' && in_array($tag, self::BLOCK_HTML_TAGS, true);

        if ($isBlock && $offset > 0 && ! $endsWithNewline) {
            $offset++;
            $endsWithNewline = true;
        }

        foreach ($node->childNodes as $child) {
            $this->redactDomNode($child, $mergedSpans, $placeholder, $offset, $endsWithNewline);
        }

        if ($isBlock && $tag !== 'br' && $offset > 0 && ! $endsWithNewline) {
            $offset++;
            $endsWithNewline = true;
        }
    }

    /**
     * @param  list<array{0: int, 1: int}>  $mergedSpans
     */
    private function spliceRelativeSpans(
        string $segment,
        int $segmentStart,
        int $segmentLength,
        array $mergedSpans,
        string $placeholder,
    ): string {
        $segmentEnd = $segmentStart + $segmentLength;
        $relative = [];

        foreach ($mergedSpans as $span) {
            $spanStart = $span[0];
            $spanEnd = $spanStart + $span[1];

            if ($spanEnd <= $segmentStart || $spanStart >= $segmentEnd) {
                continue;
            }

            $clampedStart = max($spanStart, $segmentStart) - $segmentStart;
            $clampedEnd = min($spanEnd, $segmentEnd) - $segmentStart;
            if ($clampedEnd > $clampedStart) {
                $relative[] = [$clampedStart, $clampedEnd - $clampedStart];
            }
        }

        return $relative !== [] ? $this->spliceSpans($segment, $relative, $placeholder) : $segment;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $mergedSpans
     */
    private function spliceSpans(string $text, array $mergedSpans, string $placeholder): string
    {
        $result = $text;

        for ($i = count($mergedSpans) - 1; $i >= 0; $i--) {
            $start = $mergedSpans[$i][0];
            $length = $mergedSpans[$i][1];
            $prefix = mb_substr($result, 0, $start, 'UTF-8');
            $suffix = mb_substr($result, $start + $length, null, 'UTF-8');
            $result = $prefix.$placeholder.$suffix;
        }

        return $result;
    }

    private function dispatchEvent(object $event): void
    {
        if (! $this->container->bound(EventDispatcher::class)) {
            return;
        }

        $this->container->make(EventDispatcher::class)->dispatch($event);
    }
}
