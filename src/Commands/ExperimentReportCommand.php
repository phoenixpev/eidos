<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Experiments\ExperimentsManager;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

final class ExperimentReportCommand extends Command
{
    protected $signature = 'form-builder:experiment-report
        {key : Experiment key}
        {form : Form key or class-string}
        {--from= : Start date (Y-m-d)}
        {--to= : End date (Y-m-d)}
        {--version= : Optional form version filter}
        {--tenant= : Optional tenant ID}
        {--format=table : Output format (table|json)}';

    protected $description = 'Display statistical report for a form builder experiment';

    public function handle(ExperimentsManager $experiments, ConfigRepository $config): int
    {
        if ($config->get('form-builder.experiments.enabled', false) !== true) {
            $this->warn('Form builder experiments are disabled (form-builder.experiments.enabled is false).');

            return self::SUCCESS;
        }

        $key = $this->argument('key');
        $form = $this->argument('form');
        if (! is_string($key) || trim($key) === '' || ! is_string($form) || trim($form) === '') {
            $this->error('Both experiment key and form arguments are required.');

            return self::FAILURE;
        }

        $rawFormat = $this->option('format');
        $format = is_string($rawFormat) && trim($rawFormat) !== '' ? strtolower(trim($rawFormat)) : 'table';
        if (! in_array($format, ['table', 'json'], true)) {
            $this->error('The --format option must be either "table" or "json".');

            return self::FAILURE;
        }

        $to = $this->parseDateOption($this->option('to')) ?? CarbonImmutable::now('UTC')->startOfDay();
        $from = $this->parseDateOption($this->option('from')) ?? $to->subDays(30);

        if ($this->option('from') !== null && $this->option('from') !== '' && $this->parseDateOption($this->option('from')) === null) {
            $this->error('The --from option must be a valid Y-m-d date.');

            return self::FAILURE;
        }

        if ($this->option('to') !== null && $this->option('to') !== '' && $this->parseDateOption($this->option('to')) === null) {
            $this->error('The --to option must be a valid Y-m-d date.');

            return self::FAILURE;
        }

        if ($from->greaterThan($to)) {
            $this->error('The --from date must be earlier than or equal to --to.');

            return self::FAILURE;
        }

        $builder = $experiments->report(trim($key))
            ->for(trim($form))
            ->between($from, $to);

        $rawVersion = $this->option('version');
        if (is_string($rawVersion) && trim($rawVersion) !== '') {
            if (! ctype_digit(trim($rawVersion)) || (int) trim($rawVersion) < 1) {
                $this->error('The --version option must be a positive integer.');

                return self::FAILURE;
            }
            $builder->version((int) trim($rawVersion));
        }

        $rawTenant = $this->option('tenant');
        if (is_string($rawTenant) && trim($rawTenant) !== '') {
            $builder->tenant(trim($rawTenant));
        }

        $report = $builder->build();

        if ($format === 'json') {
            $this->line(json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info(sprintf('Experiment [%s] for form [%s]', $report->key, $report->formKey));

        $variantTable = [];
        foreach ($report->variants() as $row) {
            $rate = is_float($row['completionRate'] ?? null)
                ? sprintf('%.2f%%', $row['completionRate'] * 100)
                : '—';
            $median = is_numeric($row['medianCompletionMs'] ?? null)
                ? sprintf('%d ms', (int) round((float) $row['medianCompletionMs']))
                : '—';

            $variantTable[] = [
                is_string($row['variant'] ?? null) ? $row['variant'] : '',
                (string) ($row['views'] ?? 0),
                (string) ($row['starts'] ?? 0),
                (string) ($row['submissions'] ?? 0),
                $rate,
                $median,
            ];
        }

        $this->table(
            ['Variant', 'Views', 'Starts', 'Submissions', 'Completion Rate', 'Median Time (approx.)'],
            $variantTable,
        );

        $comparisonTable = [];
        foreach ($report->toArray()['comparisons'] as $comparison) {
            $diff = is_float($comparison['diff'] ?? null)
                ? sprintf('%+.2f%%', $comparison['diff'] * 100)
                : '—';
            $pValue = is_float($comparison['pValue'] ?? null)
                ? sprintf('%.4f', $comparison['pValue'])
                : '—';
            $comparisonTable[] = [
                is_string($comparison['control'] ?? null) ? $comparison['control'] : '',
                is_string($comparison['treatment'] ?? null) ? $comparison['treatment'] : '',
                $diff,
                $pValue,
                is_string($comparison['label'] ?? null) ? $comparison['label'] : '',
            ];
        }

        if ($comparisonTable !== []) {
            $this->table(['Control', 'Treatment', 'Diff', 'p-value', 'Result'], $comparisonTable);
        }

        $srm = $report->srm;
        $this->line(sprintf(
            'SRM check: chi2=%.4f (df=%d), p=%.4f%s',
            $srm['chiSquare'],
            $srm['df'],
            $srm['pValue'],
            $srm['mismatch'] ? ' [MISMATCH DETECTED]' : '',
        ));

        foreach ($report->warnings as $warning) {
            $this->warn('Warning: '.$warning);
        }

        return self::SUCCESS;
    }

    private function parseDateOption(mixed $raw): ?CarbonImmutable
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $trimmed = trim($raw);
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $trimmed, $matches) !== 1) {
            return null;
        }

        if (! checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            return null;
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $trimmed, 'UTC');

        return $parsed instanceof CarbonImmutable ? $parsed : null;
    }
}
