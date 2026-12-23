<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Diff;

final class DiffFormatter
{
    /**
     * @param  list<FormDiff>  $diffs
     */
    public function format(array $diffs, string $format, string $against): string
    {
        return match ($format) {
            'json' => $this->formatJson($diffs, $against),
            'github' => $this->formatGithub($diffs),
            'markdown' => $this->formatMarkdown($diffs, $against),
            default => $this->formatText($diffs),
        };
    }

    /**
     * @param  list<FormDiff>  $diffs
     * @return array{forms: int, changed: int, breaking: int, unhandled: int, warnings: int, info: int}
     */
    public function summarize(array $diffs): array
    {
        $summary = [
            'forms' => count($diffs),
            'changed' => 0,
            'breaking' => 0,
            'unhandled' => 0,
            'warnings' => 0,
            'info' => 0,
        ];

        foreach ($diffs as $diff) {
            if ($diff->status !== 'unchanged') {
                $summary['changed']++;
            }
            $summary['breaking'] += $diff->breakingCount();
            $summary['unhandled'] += $diff->unhandledBreakingCount();
            $summary['warnings'] += $diff->warningCount();
            $summary['info'] += $diff->infoCount();
        }

        return $summary;
    }

    /**
     * @param  list<FormDiff>  $diffs
     */
    public function formatSummaryLine(array $diffs): string
    {
        $s = $this->summarize($diffs);

        return sprintf(
            'Summary: %d forms · %d changed · %d breaking (%d unhandled) · %d warning · %d info',
            $s['forms'],
            $s['changed'],
            $s['breaking'],
            $s['unhandled'],
            $s['warnings'],
            $s['info'],
        );
    }

    /**
     * @param  list<FormDiff>  $diffs
     */
    private function formatJson(array $diffs, string $against): string
    {
        $payload = [
            'formatVersion' => 1,
            'against' => $against,
            'summary' => $this->summarize($diffs),
            'forms' => array_map(static fn (FormDiff $d): array => $d->toArray(), $diffs),
        ];

        return json_encode(
            $payload,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        )."\n";
    }

    /**
     * @param  list<FormDiff>  $diffs
     */
    private function formatGithub(array $diffs): string
    {
        $lines = [];
        foreach ($diffs as $diff) {
            $file = $this->escapeAnnotationProperty($diff->file !== '' ? $diff->file : $diff->formClass);
            foreach ($diff->changes as $change) {
                if ($change->severity === ChangeSeverity::Info) {
                    continue;
                }

                $level = $change->severity === ChangeSeverity::Breaking ? 'error' : 'warning';
                $line = $change->line ?? 1;
                $message = $this->escapeAnnotationData($change->message);
                $lines[] = "::{$level} file={$file},line={$line},title=form-builder:diff {$change->code}::{$message}";
            }
        }

        return $lines === [] ? '' : implode("\n", $lines)."\n";
    }

    /**
     * @param  list<FormDiff>  $diffs
     */
    private function formatMarkdown(array $diffs, string $against): string
    {
        $lines = [
            '# Form Schema Diff',
            '',
            "Baseline: `{$against}`",
            '',
            $this->formatSummaryLine($diffs),
            '',
        ];

        foreach ($diffs as $diff) {
            $prev = $diff->previousVersion !== null ? 'v'.$diff->previousVersion : 'none';
            $curr = $diff->currentVersion !== null ? 'v'.$diff->currentVersion : 'none';
            $lines[] = "## `{$diff->formKey}` ({$prev} → {$curr}) — `{$diff->status}`";
            $lines[] = '';

            if ($diff->changes === []) {
                $lines[] = '_No changes._';
                $lines[] = '';

                continue;
            }

            $lines[] = '| Severity | Code | Handled | Path | Message |';
            $lines[] = '| :--- | :--- | :--- | :--- | :--- |';
            foreach ($diff->changes as $change) {
                $path = $change->previousPath !== null && $change->path !== null && $change->previousPath !== $change->path
                    ? "`{$change->previousPath}` → `{$change->path}`"
                    : ($change->path !== null ? "`{$change->path}`" : ($change->previousPath !== null ? "`{$change->previousPath}`" : '—'));
                $lines[] = sprintf(
                    '| %s | `%s` | %s | %s | %s |',
                    $change->severity->value,
                    $change->code,
                    $change->handled ? 'yes' : 'no',
                    $path,
                    str_replace('|', '\\|', $change->message),
                );
            }
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /**
     * @param  list<FormDiff>  $diffs
     */
    private function formatText(array $diffs): string
    {
        $lines = [];
        foreach ($diffs as $diff) {
            $prev = $diff->previousVersion !== null ? 'v'.$diff->previousVersion : 'none';
            $curr = $diff->currentVersion !== null ? 'v'.$diff->currentVersion : 'none';
            $badge = $diff->unhandledBreakingCount() > 0 ? 'FAIL' : ($diff->status === 'unchanged' ? 'OK' : 'WARN');
            $lines[] = "{$diff->formKey} ({$diff->formClass})  {$prev} -> {$curr}  {$badge}";

            foreach ($diff->changes as $change) {
                $icon = match ($change->severity) {
                    ChangeSeverity::Breaking => 'x',
                    ChangeSeverity::Warning => '!',
                    ChangeSeverity::Info => 'i',
                };
                $conf = $change->confidence !== null ? " ({$change->confidence})" : '';
                $loc = $diff->file !== '' && $change->line !== null ? "  {$diff->file}:{$change->line}" : '';
                $lines[] = "  {$icon} {$change->severity->value}  {$change->code}{$conf}  {$change->message}{$loc}";
                foreach ($change->recommendations as $rec) {
                    $lines[] = "      -> {$rec->snippet}";
                }
            }
        }

        $lines[] = $this->formatSummaryLine($diffs);

        return implode("\n", $lines)."\n";
    }

    private function escapeAnnotationProperty(string $value): string
    {
        return str_replace(['%', "\r", "\n", ':', ','], ['%25', '%0D', '%0A', '%3A', '%2C'], $value);
    }

    private function escapeAnnotationData(string $value): string
    {
        return str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $value);
    }
}
