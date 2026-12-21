<?php

declare(strict_types=1);

namespace Eidos\Forms\Export;

use DateTimeInterface;
use Eidos\Forms\Drivers\Pdf\PdfOptions;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\Redactor;
use Stringable;

final class FormHtmlRenderer
{
    private const MAX_VALUE_DEPTH = 16;

    /**
     * Render a self-contained, print-styled HTML document from serialized form schema nodes and values.
     *
     * @param  array<array-key, array<string, mixed>>  $nodes
     * @param  array<string, mixed>  $values
     * @param  list<string>  $redactedPaths
     */
    public function render(
        array $nodes,
        array $values,
        string $title = 'Form Submission',
        array $redactedPaths = [],
        ?PdfOptions $options = null,
    ): string {
        $resolvedTitle = trim($title) !== ''
            ? $title
            : ($options !== null && $options->title !== null && trim($options->title) !== ''
                ? $options->title
                : 'Form Submission');

        $redactedPatterns = $this->compileRedactedPatterns($redactedPaths);
        $bodyHtml = $this->renderNodes($nodes, $values, $values, '', $redactedPatterns, 2);

        $escapedTitle = $this->e($resolvedTitle);
        $pageCss = $this->buildPageCss($options);

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>{$escapedTitle}</title>
<style>
{$pageCss}
* {
    box-sizing: border-box;
}
body {
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
    font-size: 11pt;
    line-height: 1.45;
    color: #111827;
    margin: 0;
    padding: 0;
}
.fb-pdf-header {
    border-bottom: 2px solid #1f2937;
    margin-bottom: 16pt;
    padding-bottom: 8pt;
}
.fb-pdf-title {
    font-size: 18pt;
    font-weight: 700;
    margin: 0;
    color: #111827;
}
.fb-section {
    margin-bottom: 14pt;
    page-break-inside: avoid;
    break-inside: avoid;
}
.fb-section-heading {
    font-size: 12pt;
    font-weight: 600;
    margin: 12pt 0 4pt 0;
    padding-bottom: 3pt;
    border-bottom: 1px solid #d1d5db;
    color: #1f2937;
    page-break-after: avoid;
    break-after: avoid;
}
.fb-section-desc {
    font-size: 9.5pt;
    color: #4b5563;
    margin: 0 0 8pt 0;
}
.fb-field {
    display: table;
    width: 100%;
    border-bottom: 1px solid #e5e7eb;
    padding: 6pt 0;
    page-break-inside: avoid;
    break-inside: avoid;
}
.fb-field-label {
    display: table-cell;
    width: 34%;
    font-weight: 600;
    color: #374151;
    padding-right: 12pt;
    vertical-align: top;
}
.fb-field-value {
    display: table-cell;
    width: 66%;
    color: #111827;
    vertical-align: top;
    word-wrap: break-word;
    overflow-wrap: break-word;
}
.fb-empty {
    color: #6b7280;
}
.fb-redacted {
    font-family: "Courier New", Courier, monospace;
    color: #6b7280;
    background-color: #f3f4f6;
    padding: 1pt 4pt;
    border-radius: 2pt;
}
.fb-repeat-item {
    border: 1px solid #e5e7eb;
    padding: 8pt 10pt;
    margin: 6pt 0;
    page-break-inside: avoid;
    break-inside: avoid;
}
.fb-repeat-title {
    font-size: 10pt;
    font-weight: 600;
    color: #374151;
    margin: 0 0 4pt 0;
}
.fb-display-heading {
    font-size: 12pt;
    font-weight: 600;
    margin: 10pt 0 4pt 0;
    color: #111827;
    page-break-after: avoid;
    break-after: avoid;
}
.fb-display-paragraph {
    margin: 4pt 0 8pt 0;
    color: #374151;
}
.fb-display-alert {
    border: 1px solid #d1d5db;
    background-color: #f9fafb;
    padding: 8pt 10pt;
    margin: 8pt 0;
    page-break-inside: avoid;
    break-inside: avoid;
}
.fb-divider {
    border: 0;
    border-top: 1px solid #d1d5db;
    margin: 12pt 0;
}
.fb-list {
    margin: 0;
    padding-left: 16pt;
}
.fb-kv-table {
    width: 100%;
    border-collapse: collapse;
}
.fb-kv-table td {
    border-bottom: 1px solid #f3f4f6;
    padding: 2pt 6pt 2pt 0;
    vertical-align: top;
}
.fb-kv-key {
    font-weight: 600;
    color: #4b5563;
    width: 35%;
}
@media print {
    body {
        padding: 0;
    }
    .fb-section {
        break-inside: avoid-page;
    }
}
</style>
</head>
<body>
<header class="fb-pdf-header">
    <h1 class="fb-pdf-title">{$escapedTitle}</h1>
</header>
<main>
{$bodyHtml}
</main>
</body>
</html>
HTML;
    }

    /**
     * @param  array<array-key, mixed>  $nodes
     * @param  array<array-key, mixed>  $rootValues
     * @param  array<array-key, mixed>  $scopeValues
     * @param  list<list<string>>  $redactedPatterns
     */
    private function renderNodes(
        array $nodes,
        array $rootValues,
        array $scopeValues,
        string $scopePrefix,
        array $redactedPatterns,
        int $headingLevel,
    ): string {
        $html = '';

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $nodeType = is_string($node['nodeType'] ?? null) ? $node['nodeType'] : 'field';

            $html .= match ($nodeType) {
                'container' => $this->renderContainer($node, $rootValues, $scopeValues, $scopePrefix, $redactedPatterns, $headingLevel),
                'display' => $this->renderDisplay($node, $headingLevel),
                default => $this->renderField($node, $rootValues, $scopeValues, $scopePrefix, $redactedPatterns),
            };
        }

        return $html;
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @param  array<array-key, mixed>  $rootValues
     * @param  array<array-key, mixed>  $scopeValues
     * @param  list<list<string>>  $redactedPatterns
     */
    private function renderContainer(
        array $node,
        array $rootValues,
        array $scopeValues,
        string $scopePrefix,
        array $redactedPatterns,
        int $headingLevel,
    ): string {
        $component = is_string($node['component'] ?? null) ? $node['component'] : '';
        $label = is_string($node['label'] ?? null) ? $node['label'] : null;
        $description = is_string($node['description'] ?? null) ? $node['description'] : null;
        $nodePath = is_string($node['path'] ?? null) && $node['path'] !== ''
            ? $node['path']
            : (is_string($node['name'] ?? null) ? $node['name'] : '');
        $effectivePath = $this->joinPath($scopePrefix, $nodePath);
        $props = is_array($node['props'] ?? null) ? $node['props'] : [];
        $children = is_array($node['children'] ?? null) ? $node['children'] : [];

        $level = max(2, min(6, $headingLevel));
        $out = '<section class="fb-section">';

        if ($label !== null && trim($label) !== '') {
            $out .= "<h{$level} class=\"fb-section-heading\">".$this->e($label)."</h{$level}>";
        }

        if ($description !== null && trim($description) !== '') {
            $out .= '<p class="fb-section-desc">'.$this->e($description).'</p>';
        }

        if ($component === 'repeater' || $component === 'table_repeater') {
            $out .= $this->renderRepeater($nodePath, $effectivePath, $children, $rootValues, $scopeValues, $redactedPatterns, $level + 1);
            $out .= '</section>';

            return $out;
        }

        if ($component === 'block_builder') {
            $out .= $this->renderBlockBuilder($nodePath, $effectivePath, $props, $rootValues, $scopeValues, $redactedPatterns, $level + 1);
            $out .= '</section>';

            return $out;
        }

        if ($this->isRedactedNode($node, $effectivePath, $nodePath, $redactedPatterns)) {
            $out .= '<div class="fb-field-value"><span class="fb-redacted">'.$this->e(Redactor::MASK).'</span></div>';
            $out .= '</section>';

            return $out;
        }

        $out .= $this->renderNodes($children, $rootValues, $scopeValues, $scopePrefix, $redactedPatterns, $level + 1);
        $out .= '</section>';

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $children
     * @param  array<array-key, mixed>  $rootValues
     * @param  array<array-key, mixed>  $scopeValues
     * @param  list<list<string>>  $redactedPatterns
     */
    private function renderRepeater(
        string $nodePath,
        string $effectivePath,
        array $children,
        array $rootValues,
        array $scopeValues,
        array $redactedPatterns,
        int $headingLevel,
    ): string {
        if ($this->isRedactedPath($effectivePath, $redactedPatterns) || ($nodePath !== '' && $this->isRedactedPath($nodePath, $redactedPatterns))) {
            return '<div class="fb-field-value"><span class="fb-redacted">'.$this->e(Redactor::MASK).'</span></div>';
        }

        if ($this->hasIndexedContainerChildren($children)) {
            return $this->renderNodes($children, $rootValues, $scopeValues, '', $redactedPatterns, $headingLevel);
        }

        $rows = $this->resolveValue($nodePath, $effectivePath, $rootValues, $scopeValues, $effectivePath !== $nodePath);

        if (! is_array($rows) || $rows === []) {
            return '<p class="fb-empty">&mdash;</p>';
        }

        $out = '';
        $displayIndex = 1;
        foreach ($rows as $rowKey => $row) {
            if (! is_array($row)) {
                $itemPath = $this->joinPath($effectivePath, (string) $rowKey);
                $out .= '<div class="fb-repeat-item">'.$this->formatValue($row, [], $itemPath, $redactedPatterns).'</div>';
                $displayIndex++;

                continue;
            }

            $rowPrefix = $this->joinPath($effectivePath, (string) $rowKey);

            $out .= '<div class="fb-repeat-item">';
            $out .= '<p class="fb-repeat-title">'.$this->e("Item {$displayIndex}").'</p>';

            if ($children !== []) {
                $out .= $this->renderNodes($children, $rootValues, $row, $rowPrefix, $redactedPatterns, $headingLevel);
            } else {
                $out .= $this->formatArray($row, $rowPrefix, $redactedPatterns);
            }

            $out .= '</div>';
            $displayIndex++;
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $props
     * @param  array<array-key, mixed>  $rootValues
     * @param  array<array-key, mixed>  $scopeValues
     * @param  list<list<string>>  $redactedPatterns
     */
    private function renderBlockBuilder(
        string $nodePath,
        string $effectivePath,
        array $props,
        array $rootValues,
        array $scopeValues,
        array $redactedPatterns,
        int $headingLevel,
    ): string {
        if ($this->isRedactedPath($effectivePath, $redactedPatterns) || ($nodePath !== '' && $this->isRedactedPath($nodePath, $redactedPatterns))) {
            return '<div class="fb-field-value"><span class="fb-redacted">'.$this->e(Redactor::MASK).'</span></div>';
        }

        $rows = $this->resolveValue($nodePath, $effectivePath, $rootValues, $scopeValues, $effectivePath !== $nodePath);
        if (! is_array($rows) || $rows === []) {
            return '<p class="fb-empty">&mdash;</p>';
        }

        $typeKey = is_string($props['typeKey'] ?? null) && $props['typeKey'] !== '' ? $props['typeKey'] : 'type';
        $dataKey = is_string($props['dataKey'] ?? null) && $props['dataKey'] !== '' ? $props['dataKey'] : 'data';

        /** @var array<string, array{label: string, children: array<array-key, mixed>}> $blockMap */
        $blockMap = [];
        if (is_array($props['blocks'] ?? null)) {
            foreach ($props['blocks'] as $block) {
                if (! is_array($block) || ! is_string($block['type'] ?? null)) {
                    continue;
                }

                $blockMap[$block['type']] = [
                    'label' => is_string($block['label'] ?? null) ? $block['label'] : $block['type'],
                    'children' => is_array($block['children'] ?? null) ? $block['children'] : [],
                ];
            }
        }

        $out = '';
        $displayIndex = 1;
        foreach ($rows as $rowKey => $row) {
            if (! is_array($row)) {
                continue;
            }

            $type = is_string($row[$typeKey] ?? null) ? $row[$typeKey] : '';
            $definition = $blockMap[$type] ?? null;

            // Skip unknown or feature/permission-gated block types when block definitions exist.
            if (array_key_exists('blocks', $props) && $definition === null) {
                continue;
            }

            $blockLabel = $definition !== null ? $definition['label'] : ($type !== '' ? $type : "Block {$displayIndex}");
            $blockData = is_array($row[$dataKey] ?? null) ? $row[$dataKey] : [];
            $dataPrefix = $this->joinPath($this->joinPath($effectivePath, (string) $rowKey), $dataKey);

            $out .= '<div class="fb-repeat-item">';
            $out .= '<p class="fb-repeat-title">'.$this->e($blockLabel).'</p>';

            if ($definition !== null && $definition['children'] !== []) {
                $out .= $this->renderNodes($definition['children'], $rootValues, $blockData, $dataPrefix, $redactedPatterns, $headingLevel);
            } else {
                $out .= $this->formatArray($blockData, $dataPrefix, $redactedPatterns);
            }

            $out .= '</div>';
            $displayIndex++;
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $node
     */
    private function renderDisplay(array $node, int $headingLevel): string
    {
        $component = is_string($node['component'] ?? null) ? $node['component'] : '';
        $props = is_array($node['props'] ?? null) ? $node['props'] : [];

        if ($component === 'heading') {
            $text = is_string($props['text'] ?? null) ? $props['text'] : '';
            $description = is_string($props['description'] ?? null) ? $props['description'] : null;
            $rawLevel = $props['level'] ?? $headingLevel;
            $level = is_int($rawLevel) ? max(2, min(6, $rawLevel)) : max(2, min(6, $headingLevel));

            $out = $text !== ''
                ? "<h{$level} class=\"fb-display-heading\">".$this->e($text)."</h{$level}>"
                : '';

            if ($description !== null && trim($description) !== '') {
                $out .= '<p class="fb-section-desc">'.$this->e($description).'</p>';
            }

            return $out;
        }

        if ($component === 'paragraph') {
            $text = is_string($props['text'] ?? null) ? $props['text'] : '';

            return $text !== ''
                ? '<p class="fb-display-paragraph">'.$this->e($text).'</p>'
                : '';
        }

        if ($component === 'alert') {
            $alertTitle = is_string($props['title'] ?? null) ? $props['title'] : null;
            $body = is_string($props['body'] ?? null) ? $props['body'] : '';

            if (($alertTitle === null || trim($alertTitle) === '') && trim($body) === '') {
                return '';
            }

            $out = '<div class="fb-display-alert">';
            if ($alertTitle !== null && trim($alertTitle) !== '') {
                $out .= '<strong>'.$this->e($alertTitle).'</strong>';
                if (trim($body) !== '') {
                    $out .= '<br>';
                }
            }

            if (trim($body) !== '') {
                $out .= nl2br($this->e($body), false);
            }

            $out .= '</div>';

            return $out;
        }

        if ($component === 'divider') {
            return '<hr class="fb-divider">';
        }

        return '';
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @param  array<array-key, mixed>  $rootValues
     * @param  array<array-key, mixed>  $scopeValues
     * @param  list<list<string>>  $redactedPatterns
     */
    private function renderField(
        array $node,
        array $rootValues,
        array $scopeValues,
        string $scopePrefix,
        array $redactedPatterns,
    ): string {
        $component = is_string($node['component'] ?? null) ? $node['component'] : 'text';
        if ($component === 'hidden') {
            return '';
        }

        $name = is_string($node['name'] ?? null) ? $node['name'] : '';
        $nodePath = is_string($node['path'] ?? null) && $node['path'] !== '' ? $node['path'] : $name;
        $label = is_string($node['label'] ?? null) && $node['label'] !== '' ? $node['label'] : $name;
        $effectivePath = $this->resolveEffectiveFieldPath($scopePrefix, $nodePath, $name);

        $escapedLabel = $this->e($label);

        if ($this->isRedactedNode($node, $effectivePath, $nodePath, $redactedPatterns)) {
            return '<div class="fb-field">'
                .'<div class="fb-field-label">'.$escapedLabel.'</div>'
                .'<div class="fb-field-value"><span class="fb-redacted">'.$this->e(Redactor::MASK).'</span></div>'
                .'</div>';
        }

        $value = $this->resolveFieldValue($scopePrefix, $nodePath, $name, $effectivePath, $rootValues, $scopeValues);
        $options = is_array($node['options'] ?? null) ? $node['options'] : [];
        $optionMap = $this->buildOptionLabelMap($options);

        $renderedValue = $this->formatValue($value, $optionMap, $effectivePath, $redactedPatterns);

        return '<div class="fb-field">'
            .'<div class="fb-field-label">'.$escapedLabel.'</div>'
            .'<div class="fb-field-value">'.$renderedValue.'</div>'
            .'</div>';
    }

    /**
     * @param  array<string, string>  $optionMap
     * @param  list<list<string>>  $redactedPatterns
     */
    private function formatValue(
        mixed $value,
        array $optionMap,
        string $currentPath,
        array $redactedPatterns,
        int $depth = 0,
    ): string {
        if ($currentPath !== '' && $this->isRedactedPath($currentPath, $redactedPatterns)) {
            return '<span class="fb-redacted">'.$this->e(Redactor::MASK).'</span>';
        }

        if (FieldEncryption::isEncrypted($value)) {
            return '<span class="fb-redacted">'.$this->e(Redactor::MASK).'</span>';
        }

        if ($value === null || $value === '') {
            return '<span class="fb-empty">&mdash;</span>';
        }

        if (is_bool($value)) {
            return $this->e($value ? 'Yes' : 'No');
        }

        if (is_int($value) || is_float($value)) {
            $key = (string) $value;

            return $this->e($optionMap[$key] ?? $key);
        }

        if (is_string($value)) {
            $display = $optionMap[$value] ?? $value;

            return nl2br($this->e($display), false);
        }

        if ($value instanceof DateTimeInterface) {
            return $this->e($value->format('Y-m-d H:i:s T'));
        }

        if ($value instanceof Stringable) {
            return nl2br($this->e((string) $value), false);
        }

        if (is_array($value)) {
            if ($depth >= self::MAX_VALUE_DEPTH) {
                return '<span class="fb-empty">&mdash;</span>';
            }

            return $this->formatArrayValue($value, $optionMap, $currentPath, $redactedPatterns, $depth + 1);
        }

        return '<span class="fb-empty">&mdash;</span>';
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  array<string, string>  $optionMap
     * @param  list<list<string>>  $redactedPatterns
     */
    private function formatArrayValue(
        array $value,
        array $optionMap,
        string $currentPath,
        array $redactedPatterns,
        int $depth = 0,
    ): string {
        if ($value === []) {
            return '<span class="fb-empty">&mdash;</span>';
        }

        if ($this->isSignaturePayload($value)) {
            $signedAt = is_string($value['signedAt'] ?? null) ? $value['signedAt'] : '';
            $typedName = is_string($value['typedName'] ?? null) ? trim($value['typedName']) : '';
            $summary = $signedAt !== '' ? "Signed on {$signedAt}" : 'Signed';
            if ($typedName !== '') {
                $summary .= " ({$typedName})";
            }

            return $this->e($summary);
        }

        if ($this->isUploadedFilePayload($value)) {
            $filename = is_string($value['name'] ?? null) ? $value['name'] : 'File';

            return $this->e($filename);
        }

        if ($this->isDateRangePayload($value)) {
            $start = is_string($value['start'] ?? null) ? trim($value['start']) : '';
            $end = is_string($value['end'] ?? null) ? trim($value['end']) : '';
            if ($start === '' && $end === '') {
                return '<span class="fb-empty">&mdash;</span>';
            }

            if ($start === '' || $end === '') {
                return $this->e($start !== '' ? $start : $end);
            }

            return $this->e("{$start} – {$end}");
        }

        if (array_is_list($value)) {
            $allScalar = true;
            foreach ($value as $item) {
                if (! is_string($item) && ! is_int($item) && ! is_float($item) && ! is_bool($item)) {
                    $allScalar = false;

                    break;
                }
            }

            if ($allScalar) {
                $labels = [];
                foreach ($value as $index => $item) {
                    $itemPath = $this->joinPath($currentPath, (string) $index);
                    if ($this->isRedactedPath($itemPath, $redactedPatterns)) {
                        $labels[] = Redactor::MASK;

                        continue;
                    }

                    if (is_bool($item)) {
                        $labels[] = $item ? 'Yes' : 'No';
                    } else {
                        $raw = (string) $item;
                        $labels[] = $optionMap[$raw] ?? $raw;
                    }
                }

                return $this->e(implode(', ', $labels));
            }

            $itemsHtml = '<ul class="fb-list">';
            foreach ($value as $index => $item) {
                $itemPath = $this->joinPath($currentPath, (string) $index);
                $itemsHtml .= '<li>'.$this->formatValue($item, $optionMap, $itemPath, $redactedPatterns, $depth).'</li>';
            }
            $itemsHtml .= '</ul>';

            return $itemsHtml;
        }

        return $this->formatArray($value, $currentPath, $redactedPatterns, $depth);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<list<string>>  $redactedPatterns
     */
    private function formatArray(
        array $data,
        string $currentPath,
        array $redactedPatterns,
        int $depth = 0,
    ): string {
        if ($data === []) {
            return '<span class="fb-empty">&mdash;</span>';
        }

        if (FieldEncryption::isEncrypted($data)) {
            return '<span class="fb-redacted">'.$this->e(Redactor::MASK).'</span>';
        }

        if ($depth > self::MAX_VALUE_DEPTH) {
            return '<span class="fb-empty">&mdash;</span>';
        }

        $html = '<table class="fb-kv-table">';
        foreach ($data as $key => $val) {
            $entryPath = $this->joinPath($currentPath, (string) $key);
            $html .= '<tr>';
            $html .= '<td class="fb-kv-key">'.$this->e((string) $key).'</td>';
            $html .= '<td>'.$this->formatValue($val, [], $entryPath, $redactedPatterns, $depth + 1).'</td>';
            $html .= '</tr>';
        }
        $html .= '</table>';

        return $html;
    }

    /**
     * @param  array<array-key, mixed>  $options
     * @return array<string, string>
     */
    private function buildOptionLabelMap(array $options): array
    {
        $map = [];
        foreach ($options as $option) {
            if (! is_array($option)) {
                continue;
            }

            $value = $option['value'] ?? null;
            $label = $option['label'] ?? null;

            if ((is_string($value) || is_int($value) || is_float($value)) && is_string($label)) {
                $map[(string) $value] = $label;
            }
        }

        return $map;
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @param  list<list<string>>  $redactedPatterns
     */
    private function isRedactedNode(array $node, string $effectivePath, string $nodePath, array $redactedPatterns): bool
    {
        $component = is_string($node['component'] ?? null) ? $node['component'] : '';
        if ($component === 'password') {
            return true;
        }

        $props = is_array($node['props'] ?? null) ? $node['props'] : [];
        if (
            ($props['sensitive'] ?? false) === true
            || ($props['redacted'] ?? false) === true
            || ($props['encrypted'] ?? false) === true
            || ($node['sensitive'] ?? false) === true
            || ($node['redacted'] ?? false) === true
            || ($node['encrypted'] ?? false) === true
        ) {
            return true;
        }

        if ($effectivePath !== '' && $this->isRedactedPath($effectivePath, $redactedPatterns)) {
            return true;
        }

        if ($nodePath !== '' && $nodePath !== $effectivePath && $this->isRedactedPath($nodePath, $redactedPatterns)) {
            return true;
        }

        return false;
    }

    /**
     * @param  list<string>  $redactedPaths
     * @return list<list<string>>
     */
    private function compileRedactedPatterns(array $redactedPaths): array
    {
        $patterns = [];
        foreach ($redactedPaths as $path) {
            $trimmed = trim($path);
            if ($trimmed !== '') {
                $patterns[] = explode('.', $trimmed);
            }
        }

        return $patterns;
    }

    /**
     * @param  list<list<string>>  $patterns
     */
    private function isRedactedPath(string $path, array $patterns): bool
    {
        if ($path === '' || $patterns === []) {
            return false;
        }

        $segments = explode('.', $path);
        $segmentCount = count($segments);

        foreach ($patterns as $pattern) {
            $patternCount = count($pattern);
            if ($patternCount > $segmentCount) {
                continue;
            }

            $matched = true;
            foreach ($pattern as $index => $patternSegment) {
                if ($patternSegment !== '*' && $patternSegment !== $segments[$index]) {
                    $matched = false;

                    break;
                }
            }

            if ($matched) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $rootValues
     * @param  array<array-key, mixed>  $scopeValues
     */
    private function resolveValue(
        string $nodePath,
        string $effectivePath,
        array $rootValues,
        array $scopeValues,
        bool $inRowScope,
    ): mixed {
        if ($nodePath !== '' && PathResolver::exists($scopeValues, $nodePath)) {
            return PathResolver::get($scopeValues, $nodePath);
        }

        if ($effectivePath !== '' && PathResolver::exists($rootValues, $effectivePath)) {
            return PathResolver::get($rootValues, $effectivePath);
        }

        if (! $inRowScope && $nodePath !== '' && PathResolver::exists($rootValues, $nodePath)) {
            return PathResolver::get($rootValues, $nodePath);
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $rootValues
     * @param  array<array-key, mixed>  $scopeValues
     */
    private function resolveFieldValue(
        string $scopePrefix,
        string $nodePath,
        string $name,
        string $effectivePath,
        array $rootValues,
        array $scopeValues,
    ): mixed {
        $inRowScope = $scopePrefix !== '';

        if ($inRowScope) {
            if ($nodePath !== '' && PathResolver::exists($scopeValues, $nodePath)) {
                return PathResolver::get($scopeValues, $nodePath);
            }

            if ($name !== '' && PathResolver::exists($scopeValues, $name)) {
                return PathResolver::get($scopeValues, $name);
            }

            if ($effectivePath !== '' && PathResolver::exists($rootValues, $effectivePath)) {
                return PathResolver::get($rootValues, $effectivePath);
            }

            return null;
        }

        return $this->resolveValue($nodePath, $effectivePath, $rootValues, $scopeValues, false);
    }

    private function resolveEffectiveFieldPath(string $scopePrefix, string $nodePath, string $name): string
    {
        if ($scopePrefix === '') {
            return $nodePath !== '' ? $nodePath : $name;
        }

        if ($nodePath !== '' && str_starts_with($nodePath, $scopePrefix.'.')) {
            return $nodePath;
        }

        $relative = $nodePath !== '' && ! str_contains($nodePath, '*')
            ? $nodePath
            : ($name !== '' ? $name : $nodePath);

        return $this->joinPath($scopePrefix, $relative);
    }

    private function joinPath(string $prefix, string $segment): string
    {
        if ($prefix === '') {
            return $segment;
        }

        if ($segment === '') {
            return $prefix;
        }

        return "{$prefix}.{$segment}";
    }

    /**
     * @param  array<array-key, mixed>  $children
     */
    private function hasIndexedContainerChildren(array $children): bool
    {
        if ($children === []) {
            return false;
        }

        $first = reset($children);
        if (! is_array($first)) {
            return false;
        }

        $nodeType = $first['nodeType'] ?? null;
        $name = $first['name'] ?? null;

        return $nodeType === 'container' && is_string($name) && ctype_digit($name);
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private function isDateRangePayload(array $value): bool
    {
        return count($value) === 2
            && array_key_exists('start', $value)
            && array_key_exists('end', $value)
            && (is_string($value['start']) || $value['start'] === null)
            && (is_string($value['end']) || $value['end'] === null);
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private function isUploadedFilePayload(array $value): bool
    {
        return is_string($value['name'] ?? null)
            && (
                array_key_exists('token', $value)
                || array_key_exists('mime', $value)
                || array_key_exists('size', $value)
            );
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private function isSignaturePayload(array $value): bool
    {
        return array_key_exists('dataUrl', $value)
            && is_string($value['format'] ?? null)
            && in_array($value['format'], ['png', 'svg'], true);
    }

    private function buildPageCss(?PdfOptions $options): string
    {
        $paper = $options !== null && preg_match('/^[A-Za-z0-9\-]+$/', $options->paper) === 1
            ? strtolower($options->paper)
            : 'a4';
        $orientation = $options !== null && $options->isLandscape() ? 'landscape' : 'portrait';
        $margins = $options !== null
            ? $options->normalizedMargins()
            : ['top' => 12.0, 'right' => 12.0, 'bottom' => 12.0, 'left' => 12.0];

        $top = number_format($margins['top'], 2, '.', '');
        $right = number_format($margins['right'], 2, '.', '');
        $bottom = number_format($margins['bottom'], 2, '.', '');
        $left = number_format($margins['left'], 2, '.', '');

        return "@page {\n    size: {$paper} {$orientation};\n    margin: {$top}mm {$right}mm {$bottom}mm {$left}mm;\n}";
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
