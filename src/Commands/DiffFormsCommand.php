<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\DevTools\Diff\DatabaseBaselineReader;
use Eidos\Forms\DevTools\Diff\DiffFormatter;
use Eidos\Forms\DevTools\Diff\FormDiff;
use Eidos\Forms\DevTools\Diff\FormIntrospection;
use Eidos\Forms\DevTools\Diff\GitBaselineReader;
use Eidos\Forms\DevTools\Diff\SchemaDiffer;
use Eidos\Forms\DevTools\Discovery\FormDiscoverer;
use Eidos\Forms\DevTools\Snapshot\SchemaSnapshot;
use Eidos\Forms\DevTools\Snapshot\SchemaSnapshotter;
use Eidos\Forms\DevTools\Snapshot\SnapshotRepository;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;
use Throwable;

final class DiffFormsCommand extends Command
{
    protected $signature = 'form-builder:diff
        {form?* : Form class names or registered form keys}
        {--against=snapshot : Baseline source: snapshot, database, or git:<ref>}
        {--format=text : Output format: text, json, github, or markdown}
        {--fail-on= : Exit 1 threshold: breaking, warning, any, or never}
        {--require-snapshot : Exit 2 when a baseline snapshot is missing}
        {--output= : Write formatted report to file (stdout shows summary line)}';

    protected $description = 'Diff current Eidos form schemas against a baseline snapshot, git ref, or database archive';

    public function handle(
        FormDiscoverer $discoverer,
        SchemaSnapshotter $snapshotter,
        DiffFormatter $formatter,
        ConfigRepository $config,
    ): int {
        $against = is_string($this->option('against')) ? trim($this->option('against')) : 'snapshot';
        $format = is_string($this->option('format')) ? strtolower(trim($this->option('format'))) : 'text';
        $requireSnapshot = (bool) $this->option('require-snapshot');

        $rawFailOn = $this->option('fail-on');
        $failOn = is_string($rawFailOn) && trim($rawFailOn) !== ''
            ? strtolower(trim($rawFailOn))
            : (is_string($config->get('form-builder.dev_tooling.diff.fail_on'))
                ? strtolower(trim((string) $config->get('form-builder.dev_tooling.diff.fail_on')))
                : 'breaking');

        if (! in_array($format, ['text', 'json', 'github', 'markdown'], true)) {
            $this->error("Unsupported --format [{$format}]. Expected text, json, github, or markdown.");

            return 3;
        }

        if (! in_array($failOn, ['breaking', 'warning', 'any', 'never'], true)) {
            $this->error("Unsupported --fail-on [{$failOn}]. Expected breaking, warning, any, or never.");

            return 3;
        }

        $similarityRaw = $config->get('form-builder.dev_tooling.diff.rename_similarity', 0.6);
        $similarity = is_numeric($similarityRaw) ? (float) $similarityRaw : 0.6;
        $rawIgnored = $config->get('form-builder.dev_tooling.diff.ignore', []);
        $ignoredCodes = is_array($rawIgnored) ? array_values(array_filter($rawIgnored, 'is_string')) : [];

        $differ = new SchemaDiffer($similarity, $ignoredCodes);
        $snapshotPath = $this->configuredSnapshotPath($config);
        $repository = new SnapshotRepository($snapshotPath);
        $basePath = $this->laravel->basePath();

        $gitRef = null;
        $gitReader = null;
        $dbReader = null;

        if (str_starts_with($against, 'git:')) {
            $gitRef = substr($against, 4);
            $gitReader = new GitBaselineReader($basePath);
            try {
                $gitReader->validateRef($gitRef);
            } catch (InvalidArgumentException $exception) {
                $this->error($exception->getMessage());

                return 3;
            }
        } elseif ($against === 'database') {
            $dbReader = new DatabaseBaselineReader;
        } elseif ($against !== 'snapshot') {
            $this->error("Unsupported --against value [{$against}]. Expected snapshot, database, or git:<ref>.");

            return 3;
        }

        $requested = $this->requestedForms();
        $discovery = $discoverer->discover($requested === [] ? null : $requested);
        if ($discovery['errors'] !== []) {
            foreach ($discovery['errors'] as $error) {
                $this->error("[{$error['code']}] {$error['message']}");
            }

            return 3;
        }

        /** @var list<FormDiff> $diffs */
        $diffs = [];
        $baselineMissing = false;

        foreach ($discovery['forms'] as $formKey => $formClass) {
            try {
                $variants = $snapshotter->snapshotAllVariantObjects($formClass);
                $introspection = FormIntrospection::fromClass($formClass);
            } catch (Throwable $exception) {
                $this->error("[form.unresolvable] {$formKey} ({$formClass}): {$exception->getMessage()}");

                return 3;
            }

            foreach ($variants as $variant => $current) {
                try {
                    $baseline = $this->loadBaseline(
                        against: $against,
                        repository: $repository,
                        gitReader: $gitReader,
                        gitRef: $gitRef,
                        dbReader: $dbReader,
                        basePath: $basePath,
                        current: $current,
                    );
                } catch (InvalidArgumentException $exception) {
                    $this->error("Corrupt baseline for [{$current->formKey}]: {$exception->getMessage()}");

                    return 2;
                } catch (Throwable $exception) {
                    $this->error($exception->getMessage());

                    return 3;
                }

                if ($baseline === null) {
                    $baselineMissing = true;
                }

                $diffs[] = $differ->diff($baseline, $current, $introspection);
            }
        }

        $output = $formatter->format($diffs, $format, $against);
        $outputFile = $this->option('output');
        if (is_string($outputFile) && trim($outputFile) !== '') {
            $repository->writeRaw(trim($outputFile), $output);
            $this->line($formatter->formatSummaryLine($diffs));
        } else {
            $this->output->write($output);
        }

        if ($requireSnapshot && $baselineMissing) {
            return 2;
        }

        return $this->shouldFail($diffs, $failOn) ? 1 : 0;
    }

    private function loadBaseline(
        string $against,
        SnapshotRepository $repository,
        ?GitBaselineReader $gitReader,
        ?string $gitRef,
        ?DatabaseBaselineReader $dbReader,
        string $basePath,
        SchemaSnapshot $current,
    ): ?SchemaSnapshot {
        if ($against === 'snapshot') {
            return $repository->read($current->formKey, $current->variant);
        }

        if ($against === 'database' && $dbReader !== null) {
            return $dbReader->readLatest($current->formKey, $current->formClass, $current->variant);
        }

        if ($gitReader !== null && $gitRef !== null) {
            $fullPath = $repository->pathFor($current->formKey, $current->variant);
            $normalizedBase = rtrim(str_replace('\\', '/', $basePath), '/').'/';
            $normalizedFull = str_replace('\\', '/', $fullPath);
            $relative = str_starts_with($normalizedFull, $normalizedBase)
                ? substr($normalizedFull, strlen($normalizedBase))
                : ltrim($normalizedFull, '/');

            return $gitReader->read($gitRef, $relative);
        }

        return null;
    }

    /**
     * @param  list<FormDiff>  $diffs
     */
    private function shouldFail(array $diffs, string $failOn): bool
    {
        if ($failOn === 'never') {
            return false;
        }

        foreach ($diffs as $diff) {
            if ($failOn === 'breaking' && $diff->unhandledBreakingCount() > 0) {
                return true;
            }
            if ($failOn === 'warning' && ($diff->unhandledBreakingCount() > 0 || $diff->warningCount() > 0)) {
                return true;
            }
            if ($failOn === 'any' && $diff->changes !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function requestedForms(): array
    {
        $raw = $this->argument('form');
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $v): string => is_string($v) ? trim($v) : '', $raw),
            static fn (string $v): bool => $v !== '',
        ));
    }

    private function configuredSnapshotPath(ConfigRepository $config): string
    {
        $configured = $config->get('form-builder.dev_tooling.snapshots.path');
        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        return $this->laravel->basePath('tests/FormSnapshots');
    }
}
