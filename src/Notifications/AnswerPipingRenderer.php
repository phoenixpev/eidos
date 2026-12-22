<?php

declare(strict_types=1);

namespace Eidos\Forms\Notifications;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Support\AnswerPiper;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\Redactor;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use ReflectionException;
use ReflectionProperty;

/**
 * Server-side answer-piping renderer for notifications, receipts, reminders, and documents.
 *
 * Extends base `AnswerPiper` with:
 * - Context-aware escaping per output sink (`plain`, `html`, `slack`, `teams`, `xml`).
 * - Reserved server-only `$submission.*` namespace (`inbox_url` only for staff recipients).
 * - Strict redaction: `redacted()`, `encrypted()`, `sensitive()`, `PasswordInput`, and
 *   non-literal-`true` `canSee` fields render `[REDACTED]` (bypassing `fallback:`) unless
 *   explicitly listed in `revealFields`.
 * - Single-pass parsing so substituted answers are never re-parsed for `{{ ... }}`.
 */
final class AnswerPipingRenderer
{
    public const SINK_PLAIN = 'plain';

    public const SINK_HTML = 'html';

    public const SINK_SLACK = 'slack';

    public const SINK_TEAMS = 'teams';

    public const SINK_XML = 'xml';

    private const MAX_TEMPLATE_LENGTH = 16384;

    private const MAX_PLACEHOLDERS = 128;

    private const SUBMISSION_VAR_PREFIX = '__fb_sub_';

    private const CONTEXT_VAR_PREFIX = '__fb_ctx_';

    private const USER_VAR_PREFIX = '__fb_usr_';

    /** @var list<string> */
    private const FORBIDDEN_SEGMENTS = ['__proto__', 'constructor', 'prototype'];

    /** @var list<string> */
    private const FREE_TEXT_COMPONENTS = [
        'text',
        'textarea',
        'rich_text',
        'markdown',
        'code',
    ];

    /**
     * Render a template string with single-pass piping, redaction, and sink-specific escaping.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $submissionVars  Keys without `$submission.` prefix.
     * @param  array<string, mixed>  $displaySnapshot
     * @param  list<string>  $redactedPaths
     * @param  list<string>  $revealFields
     * @param  array<string, mixed>  $contextVars
     * @param  array<string, mixed>  $userVars
     */
    public static function render(
        string $template,
        array $values,
        string $sink = self::SINK_PLAIN,
        array $submissionVars = [],
        array $displaySnapshot = [],
        array $redactedPaths = [],
        array $revealFields = [],
        array $contextVars = [],
        array $userVars = [],
        bool $isStaffRecipient = false,
        ?string $locale = null,
    ): string {
        if ($template === '' || ! str_contains($template, '{{')) {
            return $template;
        }

        if (mb_strlen($template, 'UTF-8') > self::MAX_TEMPLATE_LENGTH) {
            return $template;
        }

        $effectiveRedacted = self::subtractRevealFields($redactedPaths, $revealFields);
        $redactedLookup = self::buildPathLookup($effectiveRedacted);
        $revealLookup = self::buildPathLookup($revealFields);
        $safeSubmissionVars = $submissionVars;
        if (! $isStaffRecipient) {
            $safeSubmissionVars['inbox_url'] = null;
        }

        $flatVars = [];
        foreach ($safeSubmissionVars as $key => $val) {
            if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $key) === 1) {
                $flatVars[self::SUBMISSION_VAR_PREFIX.$key] = $val;
            }
        }
        foreach ($contextVars as $key => $val) {
            if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $key) === 1) {
                $flatVars[self::CONTEXT_VAR_PREFIX.$key] = $val;
            }
        }
        foreach ($userVars as $key => $val) {
            if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $key) === 1) {
                $flatVars[self::USER_VAR_PREFIX.$key] = $val;
            }
        }

        $output = '';
        $offset = 0;
        $replacements = 0;
        $length = strlen($template);

        while (($openPos = strpos($template, '{{', $offset)) !== false) {
            if ($openPos > $offset && $template[$openPos - 1] === '\\') {
                $output .= substr($template, $offset, $openPos - $offset - 1).'{{';
                $offset = $openPos + 2;

                continue;
            }

            if ($replacements >= self::MAX_PLACEHOLDERS) {
                $output .= substr($template, $offset);
                $offset = $length;

                break;
            }

            $closePos = self::findClosingBraces($template, $openPos + 2);
            if ($closePos === null) {
                $output .= substr($template, $offset);
                $offset = $length;

                break;
            }

            $output .= substr($template, $offset, $openPos - $offset);
            $rawToken = substr($template, $openPos, ($closePos + 2) - $openPos);
            $inner = trim(substr($template, $openPos + 2, $closePos - ($openPos + 2)));
            $isRedactedResult = false;

            $evaluated = self::evaluateToken(
                inner: $inner,
                values: $values,
                displaySnapshot: $displaySnapshot,
                flatVars: $flatVars,
                redactedLookup: $redactedLookup,
                revealLookup: $revealLookup,
                locale: $locale,
                isRedactedResult: $isRedactedResult,
            );

            if ($evaluated === null) {
                $output .= $rawToken;
            } else {
                $output .= $isRedactedResult ? $evaluated : self::escapeForSink($evaluated, $sink);
                $replacements++;
            }

            $offset = $closePos + 2;
        }

        if ($offset < $length) {
            $output .= substr($template, $offset);
        }

        return $output;
    }

    /**
     * Escape a substituted scalar value for the specified output sink.
     */
    public static function escapeForSink(string $value, string $sink): string
    {
        return match ($sink) {
            self::SINK_HTML => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            self::SINK_XML => htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            self::SINK_SLACK => self::escapeSlackMrkdwn($value),
            self::SINK_TEAMS => self::escapeTeamsText($value),
            default => str_replace("\0", '', $value),
        };
    }

    /**
     * Strip header-injection characters from single-line sinks (e.g. email subjects).
     */
    public static function sanitizeSingleLine(string $value): string
    {
        return trim(str_replace(["\r", "\n", "\0"], '', $value));
    }

    /**
     * Build the reserved server-only `$submission.*` variable map for piping.
     *
     * @return array<string, string|null>
     */
    public static function buildSubmissionVariables(
        FormSubmission $submission,
        string $formLabel,
        ?string $viewUrl = null,
        ?string $editUrl = null,
        ?string $inboxUrl = null,
        bool $isStaffRecipient = false,
        ?string $locale = null,
    ): array {
        $submittedAt = $submission->submitted_at?->setTimezone('UTC');
        $formattedSubmittedAt = $submittedAt !== null
            ? ($locale !== null && str_starts_with(strtolower($locale), 'en-us')
                ? $submittedAt->format('M j, Y H:i T')
                : $submittedAt->format('Y-m-d H:i T'))
            : null;

        return [
            'reference' => $submission->reference,
            'status' => $submission->status,
            'status_label' => Str::headline($submission->status),
            'submitted_at' => $formattedSubmittedAt,
            'form_label' => $formLabel,
            'view_url' => $viewUrl,
            'edit_url' => $editUrl,
            'inbox_url' => $isStaffRecipient ? $inboxUrl : null,
        ];
    }

    /**
     * Collect field paths that must be redacted for the given recipient, plus free-text paths
     * (used to prevent open-relay exfiltration to answer-supplied addresses).
     *
     * @return array{
     *     redacted: list<string>,
     *     freeText: list<string>,
     *     labels: array<string, string>,
     *     encrypted: list<string>,
     * }
     */
    public static function collectFieldMetadata(
        AbstractForm $form,
        ?Authenticatable $recipient = null,
    ): array {
        $redacted = [];
        $encrypted = [];
        $freeText = [];
        $labels = [];

        $authContext = [
            'user' => $recipient,
            'record' => null,
            'form' => $form,
            'request' => null,
        ];

        self::walkNodes(
            nodes: $form->resolvedSchema(),
            prefix: null,
            ancestorRedacted: false,
            recipient: $recipient,
            authContext: $authContext,
            redacted: $redacted,
            encrypted: $encrypted,
            freeText: $freeText,
            labels: $labels,
        );

        return [
            'redacted' => array_values(array_unique($redacted)),
            'freeText' => array_values(array_unique($freeText)),
            'labels' => $labels,
            'encrypted' => array_values(array_unique($encrypted)),
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $displaySnapshot
     * @param  array<string, mixed>  $flatVars
     * @param  array<string, true>  $redactedLookup
     * @param  array<string, true>  $revealLookup
     */
    private static function evaluateToken(
        string $inner,
        array $values,
        array $displaySnapshot,
        array $flatVars,
        array $redactedLookup,
        array $revealLookup,
        ?string $locale,
        bool &$isRedactedResult = false,
    ): ?string {
        $isRedactedResult = false;
        if ($inner === '') {
            return null;
        }

        $pipePos = self::findFirstPipe($inner);
        $target = trim($pipePos === null ? $inner : substr($inner, 0, $pipePos));
        $filterSuffix = $pipePos === null ? '' : substr($inner, $pipePos);

        if ($target === '') {
            return null;
        }

        // Server-only `$submission.*` and Engine v2 `$context.*` / `$user.*` namespaces.
        if (preg_match('/^\$(submission|context|user)\.([A-Za-z_][A-Za-z0-9_]*)\z/', $target, $matches) === 1) {
            $prefix = match ($matches[1]) {
                'submission' => self::SUBMISSION_VAR_PREFIX,
                'context' => self::CONTEXT_VAR_PREFIX,
                default => self::USER_VAR_PREFIX,
            };

            $rewritten = '{{ $'.$prefix.$matches[2].$filterSuffix.' }}';

            return AnswerPiper::interpolate($rewritten, [], [], $flatVars);
        }

        if (preg_match('/^\$[A-Za-z_][A-Za-z0-9_]*\z/', $target) === 1) {
            return AnswerPiper::interpolate('{{ '.$inner.' }}', $values, [], $flatVars);
        }

        if (! self::isValidFieldPath($target) || self::hasForbiddenSegment($target)) {
            return null;
        }

        // Redacted/encrypted/sensitive/PasswordInput/restricted-canSee paths ALWAYS render [REDACTED].
        if (self::matchesLookup($target, $redactedLookup) && ! self::matchesLookup($target, $revealLookup)) {
            $isRedactedResult = true;

            return Redactor::MASK;
        }

        $rawValue = PathResolver::resolve($values, $target);
        if (FieldEncryption::isEncrypted($rawValue)) {
            $isRedactedResult = true;

            return Redactor::MASK;
        }

        // Prefer option display labels from E01 display_snapshot when no numeric/date filter is requested.
        if ($filterSuffix === '' && $displaySnapshot !== []) {
            $snapshotValue = PathResolver::resolve($displaySnapshot, $target);
            if (is_string($snapshotValue) && $snapshotValue !== '') {
                return $snapshotValue;
            }
            if (is_array($snapshotValue) && array_is_list($snapshotValue)) {
                $parts = [];
                foreach ($snapshotValue as $item) {
                    if (is_scalar($item)) {
                        $parts[] = (string) $item;
                    }
                }
                if ($parts !== []) {
                    return implode(', ', $parts);
                }
            }
        }

        $resolvedState = $values;
        if ($filterSuffix === '' && is_string($rawValue) && $locale !== null && $locale !== '') {
            $localized = self::formatIsoDateForLocale($rawValue, $locale);
            if ($localized !== $rawValue) {
                return $localized;
            }
        }

        return AnswerPiper::interpolate('{{ '.$inner.' }}', $resolvedState, [], $flatVars);
    }

    private static function escapeSlackMrkdwn(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        $text = is_string($cleaned) ? $cleaned : $value;

        return strtr($text, [
            '&' => '&amp;',
            '<' => '&lt;',
            '>' => '&gt;',
        ]);
    }

    private static function escapeTeamsText(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        $text = is_string($cleaned) ? $cleaned : $value;

        return strtr($text, [
            '\\' => '\\\\',
            '*' => '\\*',
            '_' => '\\_',
            '[' => '\\[',
            ']' => '\\]',
            '(' => '\\(',
            ')' => '\\)',
            '<' => '\\<',
            '>' => '\\>',
            '~' => '\\~',
            '`' => '\\`',
            '|' => '\\|',
        ]);
    }

    private static function formatIsoDateForLocale(string $value, string $locale): string
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $matches) !== 1) {
            return $value;
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];
        if (! checkdate($month, $day, $year)) {
            return $value;
        }

        $normalized = strtolower(str_replace('_', '-', trim($locale)));
        if ($normalized === 'en-us') {
            return "{$matches[2]}/{$matches[3]}/{$matches[1]}";
        }
        if ($normalized === 'en-gb' || $normalized === 'en-au' || $normalized === 'en-nz') {
            return "{$matches[3]}/{$matches[2]}/{$matches[1]}";
        }
        if (str_starts_with($normalized, 'de') || str_starts_with($normalized, 'fr') || str_starts_with($normalized, 'es') || str_starts_with($normalized, 'it') || str_starts_with($normalized, 'nl')) {
            return "{$matches[3]}.{$matches[2]}.{$matches[1]}";
        }

        return $value;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $redacted
     * @param  list<string>  $encrypted
     * @param  list<string>  $freeText
     * @param  array<string, string>  $labels
     */
    private static function walkNodes(
        array $nodes,
        ?string $prefix,
        bool $ancestorRedacted,
        ?Authenticatable $recipient,
        array $authContext,
        array &$redacted,
        array &$encrypted,
        array &$freeText,
        array &$labels,
    ): void {
        foreach ($nodes as $node) {
            $restrictedCanSee = self::isRestrictedCanSee($node, $recipient, $authContext);

            if ($node instanceof BlockBuilder) {
                $containerPath = self::joinPath($prefix, $node->getName());
                $blockLabel = $node->getLabel();
                if ($blockLabel !== null && $blockLabel !== '') {
                    $labels[$containerPath] = $blockLabel;
                }
                foreach ($node->getBlocks() as $block) {
                    self::walkNodes(
                        nodes: $block->getSchema(),
                        prefix: "{$containerPath}.*.{$node->getDataKey()}",
                        ancestorRedacted: $ancestorRedacted || $restrictedCanSee,
                        recipient: $recipient,
                        authContext: $authContext,
                        redacted: $redacted,
                        encrypted: $encrypted,
                        freeText: $freeText,
                        labels: $labels,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = self::joinPath($prefix, $node->getName());
                $repeaterLabel = $node->getLabel();
                if ($repeaterLabel !== null && $repeaterLabel !== '') {
                    $labels[$containerPath] = $repeaterLabel;
                }
                self::walkNodes(
                    nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                    prefix: "{$containerPath}.*",
                    ancestorRedacted: $ancestorRedacted || $restrictedCanSee,
                    recipient: $recipient,
                    authContext: $authContext,
                    redacted: $redacted,
                    encrypted: $encrypted,
                    freeText: $freeText,
                    labels: $labels,
                );

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? self::joinPath($prefix, $groupPrefix)
                    : $prefix;

                self::walkNodes(
                    nodes: $node->getChildren(),
                    prefix: $nextPrefix,
                    ancestorRedacted: $ancestorRedacted || $restrictedCanSee,
                    recipient: $recipient,
                    authContext: $authContext,
                    redacted: $redacted,
                    encrypted: $encrypted,
                    freeText: $freeText,
                    labels: $labels,
                );

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $path = self::joinPath($prefix, $node->getName());
            if ($node instanceof AbstractField) {
                $labels[$path] = $node->getLabel();
            }

            if ($node->isEncrypted()) {
                $encrypted[] = $path;
            }

            $isFieldRedacted = $ancestorRedacted
                || $restrictedCanSee
                || $node instanceof PasswordInput
                || $node->isRedacted()
                || $node->isEncrypted()
                || $node->isSensitive();

            if ($isFieldRedacted) {
                $redacted[] = $path;
            }

            if (in_array($node->getComponent(), self::FREE_TEXT_COMPONENTS, true)) {
                $freeText[] = $path;
            }
        }
    }

    /**
     * Fields whose `canSee` is not literally `true` are redacted unless the recipient is an
     * `Authenticatable` for whom `canSee` evaluates `true`.
     *
     * @param  array<string, mixed>  $authContext
     */
    private static function isRestrictedCanSee(NodeContract $node, ?Authenticatable $recipient, array $authContext): bool
    {
        if (! property_exists($node, 'canSeeRule')) {
            return false;
        }

        try {
            $prop = new ReflectionProperty($node, 'canSeeRule');
            $rule = $prop->getValue($node);
        } catch (ReflectionException) {
            return true;
        }

        if ($rule === true) {
            return false;
        }

        if ($recipient === null) {
            return true;
        }

        return CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext) !== true;
    }

    private static function joinPath(?string $prefix, string $segment): string
    {
        if ($prefix === null || $prefix === '') {
            return $segment;
        }

        return $segment === '' ? $prefix : $prefix.'.'.$segment;
    }

    /**
     * @param  list<string>  $redactedPaths
     * @param  list<string>  $revealFields
     * @return list<string>
     */
    private static function subtractRevealFields(array $redactedPaths, array $revealFields): array
    {
        if ($revealFields === []) {
            return $redactedPaths;
        }

        $revealLookup = self::buildPathLookup($revealFields);
        $remaining = [];

        foreach ($redactedPaths as $path) {
            if (! self::matchesLookup($path, $revealLookup)) {
                $remaining[] = $path;
            }
        }

        return $remaining;
    }

    /**
     * @param  list<string>  $paths
     * @return array<string, true>
     */
    private static function buildPathLookup(array $paths): array
    {
        $lookup = [];
        foreach ($paths as $path) {
            $trimmed = trim($path);
            if ($trimmed !== '') {
                $lookup[$trimmed] = true;
            }
        }

        return $lookup;
    }

    /**
     * @param  array<string, true>  $lookup
     */
    private static function matchesLookup(string $path, array $lookup): bool
    {
        if ($lookup === []) {
            return false;
        }

        if (isset($lookup[$path])) {
            return true;
        }

        $collapsed = preg_replace('/\.\d+(?=\.|$)/', '', $path);
        if (is_string($collapsed) && isset($lookup[$collapsed])) {
            return true;
        }

        $wildcard = preg_replace('/(?<=\.)\d+(?=\.|$)/', '*', $path);

        return is_string($wildcard) && isset($lookup[$wildcard]);
    }

    private static function isValidFieldPath(string $target): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*\z/', $target) === 1;
    }

    private static function hasForbiddenSegment(string $target): bool
    {
        foreach (explode('.', $target) as $segment) {
            if (in_array($segment, self::FORBIDDEN_SEGMENTS, true)) {
                return true;
            }
        }

        return false;
    }

    private static function findClosingBraces(string $template, int $start): ?int
    {
        $length = strlen($template);
        $inQuote = null;

        for ($i = $start; $i < $length; $i++) {
            $char = $template[$i];
            if ($inQuote !== null) {
                if ($char === '\\' && $i + 1 < $length) {
                    $i++;

                    continue;
                }
                if ($char === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }

            if ($char === '"' || $char === "'") {
                $inQuote = $char;

                continue;
            }

            if ($char === '}' && $i + 1 < $length && $template[$i + 1] === '}') {
                return $i;
            }
        }

        return null;
    }

    private static function findFirstPipe(string $inner): ?int
    {
        $length = strlen($inner);
        $inQuote = null;

        for ($i = 0; $i < $length; $i++) {
            $char = $inner[$i];
            if ($inQuote !== null) {
                if ($char === '\\' && $i + 1 < $length) {
                    $i++;

                    continue;
                }
                if ($char === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }

            if ($char === '"' || $char === "'") {
                $inQuote = $char;

                continue;
            }

            if ($char === '|') {
                return $i;
            }
        }

        return null;
    }
}
