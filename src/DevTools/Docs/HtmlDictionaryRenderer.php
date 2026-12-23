<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Docs;

use Eidos\Forms\Contracts\DataDictionaryRendererContract;

/**
 * Self-contained HTML data dictionary renderer with zero scripts or external assets.
 * Every dynamic value is escaped via htmlspecialchars(ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').
 */
final class HtmlDictionaryRenderer implements DataDictionaryRendererContract
{
    private const INLINE_CSS = 'body{font-family:system-ui,-apple-system,sans-serif;line-height:1.45;margin:2rem;color:#111827;background:#fff}table{border-collapse:collapse;width:100%;margin:1rem 0;font-size:.875rem}th,td{border:1px solid #d1d5db;padding:.4rem .6rem;text-align:left;vertical-align:top}th{background:#f3f4f6}code{background:#f3f4f6;padding:.1rem .3rem;border-radius:3px}a{color:#1d4ed8}';

    public function format(): string
    {
        return 'html';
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
        $singleFile = $options['singleFile'] ?? false;
        $withTimestamp = $options['withTimestamp'] ?? false;
        $includeGraph = $options['includeGraph'] ?? true;

        $sorted = $forms;
        usort($sorted, static fn (array $a, array $b): int => strcmp((string) ($a['formKey'] ?? ''), (string) ($b['formKey'] ?? '')));

        $files = [];
        $rows = [];
        $combinedSections = [];

        foreach ($sorted as $form) {
            $formKey = is_string($form['formKey'] ?? null) ? $form['formKey'] : 'unknown';
            $version = is_int($form['version'] ?? null) ? $form['version'] : 1;
            $fields = is_array($form['fields'] ?? null) ? $form['fields'] : [];
            $error = is_string($form['error'] ?? null) ? $form['error'] : null;

            if ($error !== null) {
                $rows[] = '<tr><td><code>'.$this->esc($formKey).'</code></td><td>v'.$version.'</td><td>0</td><td>Warning: '.$this->esc($error).'</td></tr>';

                continue;
            }

            $body = $this->renderFormSection($form, $includeGraph);
            if ($singleFile) {
                $combinedSections[] = $body;
            } else {
                $files["{$formKey}.html"] = $this->wrapDocument($formKey, $body);
            }

            $rows[] = sprintf(
                '<tr><td><a href="./%s.html">%s</a></td><td>v%d</td><td>%d</td><td>OK</td></tr>',
                rawurlencode($formKey),
                $this->esc($formKey),
                $version,
                count($fields),
            );
        }

        $timestamp = $withTimestamp ? '<p><em>Generated at '.$this->esc(gmdate('Y-m-d\TH:i:s\Z')).'</em></p>' : '';
        $indexBody = '<h1>Form Data Dictionary</h1>'.$timestamp
            .'<table><thead><tr><th>Form</th><th>Version</th><th>Fields</th><th>Status</th></tr></thead><tbody>'
            .implode('', $rows).'</tbody></table>';

        if ($singleFile) {
            return ['data-dictionary.html' => $this->wrapDocument('Form Data Dictionary', $indexBody.implode('<hr>', $combinedSections))];
        }

        $files['index.html'] = $this->wrapDocument('Form Data Dictionary', $indexBody);
        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * @param  array<string, mixed>  $form
     */
    private function renderFormSection(array $form, bool $includeGraph): string
    {
        $formKey = is_string($form['formKey'] ?? null) ? $form['formKey'] : 'unknown';
        $formClass = is_string($form['formClass'] ?? null) ? $form['formClass'] : '';
        $version = is_int($form['version'] ?? null) ? $form['version'] : 1;
        $schemaHash = is_string($form['schemaHash'] ?? null) ? $form['schemaHash'] : '';
        $mode = is_string($form['mode'] ?? null) ? $form['mode'] : 'single_page';
        $profile = is_string($form['profile'] ?? null) && $form['profile'] !== '' ? $form['profile'] : '—';
        $middleware = is_array($form['middleware'] ?? null) ? array_values(array_filter($form['middleware'], 'is_string')) : [];

        $html = '<section><h1>'.$this->esc($formKey).'</h1><ul>'
            .'<li><strong>Class:</strong> <code>'.$this->esc($formClass).'</code></li>'
            .'<li><strong>Key:</strong> <code>'.$this->esc($formKey).'</code></li>'
            .'<li><strong>Version:</strong> <code>v'.$version.'</code></li>'
            .'<li><strong>Schema Hash:</strong> <code>'.$this->esc($schemaHash).'</code></li>'
            .'<li><strong>Mode:</strong> <code>'.$this->esc($mode).'</code></li>'
            .'<li><strong>Middleware:</strong> '.($middleware !== [] ? implode(', ', array_map(fn (string $m): string => '<code>'.$this->esc($m).'</code>', $middleware)) : '—').'</li>'
            .'<li><strong>Profile:</strong> '.$this->esc($profile).'</li>'
            .'</ul><h2>Fields</h2>'
            .'<table><thead><tr>'
            .'<th>Path</th><th>Label</th><th>Component</th><th>Type/Cast</th><th>Required</th><th>Rules</th><th>Conditions</th><th>Options</th><th>PII</th><th>Encrypted</th><th>Redacted/Sensitive</th><th>Autosave/Drafts</th><th>Retention</th><th>Visibility policy</th><th>Edit policy</th><th>Feature</th><th>Notes</th>'
            .'</tr></thead><tbody>';

        $fields = is_array($form['fields'] ?? null) ? $form['fields'] : [];
        foreach ($fields as $field) {
            if (! is_array($field)) {
                continue;
            }
            $label = $this->esc((string) ($field['label'] ?? ''));
            if (($field['untranslated'] ?? false) === true) {
                $label .= ' (untranslated)';
            }

            $html .= '<tr>'
                .'<td><code>'.$this->esc((string) ($field['path'] ?? '')).'</code></td>'
                .'<td>'.$label.'</td>'
                .'<td>'.$this->esc((string) ($field['component'] ?? '')).'</td>'
                .'<td>'.$this->esc((string) ($field['typeCast'] ?? '—')).'</td>'
                .'<td>'.$this->esc((string) ($field['required'] ?? 'No')).'</td>'
                .'<td>'.$this->esc((string) ($field['rules'] ?? '—')).'</td>'
                .'<td>'.$this->esc((string) ($field['conditions'] ?? '—')).'</td>'
                .'<td>'.$this->esc((string) ($field['options'] ?? '—')).'</td>'
                .'<td>'.$this->esc((string) ($field['pii'] ?? '—')).'</td>'
                .'<td>'.$this->esc((string) ($field['encrypted'] ?? 'No')).'</td>'
                .'<td>'.$this->esc((string) ($field['redactedSensitive'] ?? 'No')).'</td>'
                .'<td>'.$this->esc((string) ($field['autosaveDrafts'] ?? '—')).'</td>'
                .'<td>'.$this->esc((string) ($field['retention'] ?? '—')).'</td>'
                .'<td>'.$this->esc((string) ($field['visibilityPolicy'] ?? '—')).'</td>'
                .'<td>'.$this->esc((string) ($field['editPolicy'] ?? '—')).'</td>'
                .'<td>'.$this->esc((string) ($field['feature'] ?? '—')).'</td>'
                .'<td>'.$this->esc((string) ($field['notes'] ?? '—')).'</td>'
                .'</tr>';
        }
        $html .= '</tbody></table>';

        $computed = is_array($form['computedVariables'] ?? null) ? $form['computedVariables'] : [];
        if ($computed !== []) {
            ksort($computed, SORT_STRING);
            $html .= '<h2>Computed Variables</h2><table><thead><tr><th>Variable</th><th>Expression</th></tr></thead><tbody>';
            foreach ($computed as $name => $expr) {
                $html .= '<tr><td><code>$'.$this->esc(ltrim((string) $name, '$')).'</code></td><td><code>'.$this->esc((string) $expr).'</code></td></tr>';
            }
            $html .= '</tbody></table>';
        }

        if ($includeGraph && is_array($form['graph'] ?? null) && is_array($form['graph']['edges'] ?? null)) {
            $edges = $form['graph']['edges'];
            $html .= '<h2>Dependencies</h2>';
            if ($edges === []) {
                $html .= '<p><em>No dependencies.</em></p>';
            } else {
                $html .= '<table><thead><tr><th>From</th><th>To</th><th>Kind</th></tr></thead><tbody>';
                foreach ($edges as $edge) {
                    if (! is_array($edge)) {
                        continue;
                    }
                    $html .= '<tr>'
                        .'<td><code>'.$this->esc((string) ($edge['from'] ?? '')).'</code></td>'
                        .'<td><code>'.$this->esc((string) ($edge['to'] ?? '')).'</code></td>'
                        .'<td><code>'.$this->esc((string) ($edge['kind'] ?? '')).'</code></td>'
                        .'</tr>';
                }
                $html .= '</tbody></table>';
            }
        }

        return $html.'</section>';
    }

    private function wrapDocument(string $title, string $body): string
    {
        return "<!doctype html>\n<html lang=\"en\"><head><meta charset=\"utf-8\"><title>"
            .$this->esc($title).'</title><style>'.self::INLINE_CSS.'</style></head><body>'
            .$body."</body></html>\n";
    }

    private function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
