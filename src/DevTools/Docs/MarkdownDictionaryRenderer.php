<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Docs;

use Eidos\Forms\Contracts\DataDictionaryRendererContract;
use Eidos\Forms\Support\Graph\DependencyGraph;
use Eidos\Forms\Support\Graph\EdgeKind;
use Eidos\Forms\Support\Graph\GraphEdge;
use Eidos\Forms\Support\Graph\GraphNode;

final class MarkdownDictionaryRenderer implements DataDictionaryRendererContract
{
    public function format(): string
    {
        return 'markdown';
    }

    /**
     * @param  list<array<string, mixed>>  $forms
     * @param  array{
     *     locale?: string|null,
     *     singleFile?: bool,
     *     includeGraph?: bool,
     *     maxGraphNodes?: int,
     *     withTimestamp?: bool,
     *     output?: string|null,
     * }  $options
     * @return array<string, string>
     */
    public function render(array $forms, array $options): array
    {
        $includeGraph = $options['includeGraph'] ?? true;
        $maxGraphNodes = $options['maxGraphNodes'] ?? 150;
        $singleFile = $options['singleFile'] ?? false;
        $withTimestamp = $options['withTimestamp'] ?? false;

        $sorted = $forms;
        usort($sorted, static fn (array $a, array $b): int => strcmp((string) ($a['formKey'] ?? ''), (string) ($b['formKey'] ?? '')));

        $files = [];
        $indexRows = [];

        foreach ($sorted as $form) {
            $formKey = is_string($form['formKey'] ?? null) ? $form['formKey'] : 'unknown';
            $version = is_int($form['version'] ?? null) ? $form['version'] : 1;
            $fields = is_array($form['fields'] ?? null) ? $form['fields'] : [];
            $error = is_string($form['error'] ?? null) ? $form['error'] : null;

            if ($error !== null) {
                $indexRows[] = sprintf(
                    '| `%s` | v%d | 0 | Warning: %s |',
                    $this->escapeCell($formKey),
                    $version,
                    $this->escapeCell($error),
                );

                continue;
            }

            $rendered = $this->renderForm($form, $includeGraph, $maxGraphNodes);
            if (! $singleFile) {
                $files["{$formKey}.md"] = $rendered;
            }

            $indexRows[] = sprintf(
                '| [%s](./%s.md) | v%d | %d | OK |',
                $this->escapeCell($formKey),
                $formKey,
                $version,
                count($fields),
            );
        }

        $header = [
            '# Form Data Dictionary',
            '',
        ];
        if ($withTimestamp) {
            $header[] = '_Generated at '.gmdate('Y-m-d\TH:i:s\Z').'_';
            $header[] = '';
        }

        $header[] = '| Form | Version | Fields | Status |';
        $header[] = '| :--- | :--- | :--- | :--- |';
        foreach ($indexRows as $row) {
            $header[] = $row;
        }
        $header[] = '';

        if ($singleFile) {
            $sections = [implode("\n", $header)];
            foreach ($sorted as $form) {
                if (is_string($form['error'] ?? null)) {
                    continue;
                }
                $sections[] = $this->renderForm($form, $includeGraph, $maxGraphNodes);
            }

            return ['data-dictionary.md' => implode("\n---\n\n", $sections)];
        }

        $files['index.md'] = implode("\n", $header);
        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * @param  array<string, mixed>  $form
     */
    private function renderForm(array $form, bool $includeGraph, int $maxGraphNodes): string
    {
        $formKey = is_string($form['formKey'] ?? null) ? $form['formKey'] : 'unknown';
        $formClass = is_string($form['formClass'] ?? null) ? $form['formClass'] : '';
        $version = is_int($form['version'] ?? null) ? $form['version'] : 1;
        $schemaHash = is_string($form['schemaHash'] ?? null) ? $form['schemaHash'] : '';
        $mode = is_string($form['mode'] ?? null) ? $form['mode'] : 'single_page';
        $middleware = is_array($form['middleware'] ?? null) ? array_values(array_filter($form['middleware'], 'is_string')) : [];
        $profile = is_string($form['profile'] ?? null) && $form['profile'] !== '' ? $form['profile'] : '—';

        $lines = [
            "# {$formKey}",
            '',
            '- **Class:** `'.$this->escapeCode($formClass).'`',
            '- **Key:** `'.$this->escapeCode($formKey).'`',
            "- **Version:** `v{$version}`",
            '- **Schema Hash:** `'.$this->escapeCode($schemaHash).'`',
            '- **Mode:** `'.$this->escapeCode($mode).'`',
            '- **Middleware:** '.($middleware !== [] ? implode(', ', array_map(fn (string $m): string => '`'.$this->escapeCode($m).'`', $middleware)) : '—'),
            '- **Profile:** '.$this->escapeCell($profile),
            '',
            '## Fields',
            '',
            '| Path | Label | Component | Type/Cast | Required | Rules | Conditions | Options | PII | Encrypted | Redacted/Sensitive | Autosave/Drafts | Retention | Visibility policy | Edit policy | Feature | Notes |',
            '| :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- |',
        ];

        $fields = is_array($form['fields'] ?? null) ? $form['fields'] : [];
        foreach ($fields as $field) {
            if (! is_array($field)) {
                continue;
            }
            $label = $this->escapeCell((string) ($field['label'] ?? ''));
            if (($field['untranslated'] ?? false) === true) {
                $label .= ' (untranslated)';
            }

            $lines[] = sprintf(
                '| %s | %s | %s | %s | %s | %s | %s | %s | %s | %s | %s | %s | %s | %s | %s | %s | %s |',
                $this->escapeCodeCell((string) ($field['path'] ?? '')),
                $label,
                $this->escapeCell((string) ($field['component'] ?? '')),
                $this->escapeCell((string) ($field['typeCast'] ?? '—')),
                $this->escapeCell((string) ($field['required'] ?? 'No')),
                $this->escapeCell((string) ($field['rules'] ?? '—')),
                $this->escapeCell((string) ($field['conditions'] ?? '—')),
                $this->escapeCell((string) ($field['options'] ?? '—')),
                $this->escapeCell((string) ($field['pii'] ?? '—')),
                $this->escapeCell((string) ($field['encrypted'] ?? 'No')),
                $this->escapeCell((string) ($field['redactedSensitive'] ?? 'No')),
                $this->escapeCell((string) ($field['autosaveDrafts'] ?? '—')),
                $this->escapeCell((string) ($field['retention'] ?? '—')),
                $this->escapeCell((string) ($field['visibilityPolicy'] ?? '—')),
                $this->escapeCell((string) ($field['editPolicy'] ?? '—')),
                $this->escapeCell((string) ($field['feature'] ?? '—')),
                $this->escapeCell((string) ($field['notes'] ?? '—')),
            );
        }

        $computed = is_array($form['computedVariables'] ?? null) ? $form['computedVariables'] : [];
        if ($computed !== []) {
            $lines[] = '';
            $lines[] = '## Computed Variables';
            $lines[] = '';
            $lines[] = '| Variable | Expression |';
            $lines[] = '| :--- | :--- |';
            ksort($computed, SORT_STRING);
            foreach ($computed as $name => $expression) {
                $lines[] = sprintf(
                    '| %s | %s |',
                    $this->escapeCodeCell('$'.ltrim((string) $name, '$')),
                    $this->escapeCodeCell((string) $expression),
                );
            }
        }

        if ($includeGraph && isset($form['graph'])) {
            $graph = $form['graph'] instanceof DependencyGraph
                ? $form['graph']
                : (is_array($form['graph']) ? $this->rehydrateGraph($form['graph']) : null);

            if ($graph !== null) {
                $lines[] = '';
                $lines[] = '## Dependencies';
                $lines[] = '';

                $mermaid = $graph->toMermaid($maxGraphNodes);
                if ($mermaid !== null) {
                    $lines[] = '```mermaid';
                    $lines[] = rtrim($mermaid, "\n");
                    $lines[] = '```';
                    $lines[] = '';
                } else {
                    $lines[] = '_Graph too large; see adjacency list below._';
                    $lines[] = '';
                }

                $edges = $graph->edges();
                if ($edges === []) {
                    $lines[] = '_No dependencies._';
                } else {
                    $lines[] = '| From | To | Kind |';
                    $lines[] = '| :--- | :--- | :--- |';
                    foreach ($edges as $edge) {
                        $lines[] = sprintf(
                            '| %s | %s | %s |',
                            $this->escapeCodeCell($edge->from),
                            $this->escapeCodeCell($edge->to),
                            $this->escapeCodeCell($edge->kind->value),
                        );
                    }
                }
            }
        }

        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * @param  array<mixed, mixed>  $raw
     */
    private function rehydrateGraph(array $raw): DependencyGraph
    {
        $nodes = [];
        foreach (is_array($raw['nodes'] ?? null) ? $raw['nodes'] : [] as $node) {
            if (is_array($node) && is_string($node['id'] ?? null)) {
                $type = match ($node['type'] ?? 'field') {
                    'computed' => 'computed',
                    'container' => 'container',
                    default => 'field',
                };
                $nodes[] = new GraphNode(
                    id: $node['id'],
                    type: $type,
                    label: is_string($node['label'] ?? null) ? $node['label'] : $node['id'],
                );
            }
        }

        $edges = [];
        foreach (is_array($raw['edges'] ?? null) ? $raw['edges'] : [] as $edge) {
            if (! is_array($edge) || ! is_string($edge['from'] ?? null) || ! is_string($edge['to'] ?? null) || ! is_string($edge['kind'] ?? null)) {
                continue;
            }
            $kind = EdgeKind::tryFrom($edge['kind']);
            if ($kind !== null) {
                $edges[] = new GraphEdge(
                    from: $edge['from'],
                    to: $edge['to'],
                    kind: $kind,
                );
            }
        }

        return new DependencyGraph($nodes, $edges);
    }

    private function escapeCell(string $value): string
    {
        $singleLine = str_replace(["\r\n", "\r", "\n"], ' ', $value);

        return str_replace('|', '\\|', $singleLine);
    }

    private function escapeCode(string $value): string
    {
        return str_replace(["\r\n", "\r", "\n", '`'], [' ', ' ', ' ', ''], $value);
    }

    private function escapeCodeCell(string $value): string
    {
        $clean = str_replace(["\r\n", "\r", "\n"], ' ', $value);
        $clean = str_replace('|', '\\|', $clean);
        $fence = str_contains($clean, '`') ? '``' : '`';

        return $fence.$clean.$fence;
    }
}
