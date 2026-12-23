<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Contracts\ConditionDescriberContract;
use Eidos\Forms\Contracts\DataDictionaryRendererContract;
use Eidos\Forms\DevTools\Discovery\FormDiscoverer;
use Eidos\Forms\DevTools\Docs\DataDictionaryManager;
use Eidos\Forms\DevTools\Docs\DocsOptions;
use Eidos\Forms\DevTools\Docs\FormDictionaryBuilder;
use Eidos\Forms\DevTools\Snapshot\SchemaSnapshotter;
use Eidos\Forms\DevTools\Snapshot\SnapshotRepository;
use Eidos\Forms\Forms\AbstractForm;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Throwable;

final class DocsFormsCommand extends Command
{
    protected $signature = 'form-builder:docs
        {form?* : Form class names or registered form keys}
        {--all : Generate docs for all discovered forms}
        {--format= : Output format (markdown or html)}
        {--output= : Output directory (default: docs/forms)}
        {--locale= : Locale used for labels and condition descriptions}
        {--single-file : Combine all forms into a single document}
        {--check : Write nothing; exit 1 if generated docs are missing or stale}
        {--with-timestamp : Include generation timestamp in output}';

    protected $description = 'Generate deterministic data dictionary documentation for Eidos forms';

    public function handle(
        FormDiscoverer $discoverer,
        SchemaSnapshotter $snapshotter,
        DataDictionaryManager $manager,
        ConfigRepository $config,
        ?ConditionDescriberContract $conditionDescriber = null,
    ): int {
        $requested = $this->requestedForms();
        $all = (bool) $this->option('all');
        $check = (bool) $this->option('check');
        $singleFile = (bool) $this->option('single-file');
        $withTimestamp = (bool) $this->option('with-timestamp');

        $rawFormat = $this->option('format');
        $format = is_string($rawFormat) && trim($rawFormat) !== ''
            ? strtolower(trim($rawFormat))
            : (is_string($config->get('form-builder.dev_tooling.docs.format'))
                ? strtolower(trim((string) $config->get('form-builder.dev_tooling.docs.format')))
                : 'markdown');

        $rawOutput = $this->option('output');
        $outputDir = is_string($rawOutput) && trim($rawOutput) !== ''
            ? trim($rawOutput)
            : (is_string($config->get('form-builder.dev_tooling.docs.output'))
                ? trim((string) $config->get('form-builder.dev_tooling.docs.output'))
                : $this->laravel->basePath('docs/forms'));

        $rawLocale = $this->option('locale');
        $locale = is_string($rawLocale) && trim($rawLocale) !== ''
            ? trim($rawLocale)
            : (is_string($config->get('form-builder.dev_tooling.docs.locale'))
                ? trim((string) $config->get('form-builder.dev_tooling.docs.locale'))
                : (is_string($config->get('app.locale')) ? (string) $config->get('app.locale') : 'en'));

        $includeGraph = $config->get('form-builder.dev_tooling.docs.include_graph', true) === true;
        $maxGraphNodesRaw = $config->get('form-builder.dev_tooling.docs.max_graph_nodes', 150);
        $maxGraphNodes = is_numeric($maxGraphNodesRaw) ? max(1, (int) $maxGraphNodesRaw) : 150;

        $basePath = rtrim(str_replace('\\', '/', $this->laravel->basePath()), '/');
        $normalizedOut = str_replace('\\', '/', $outputDir);
        if (! str_starts_with($normalizedOut, $basePath.'/') && $normalizedOut !== $basePath) {
            $this->warn('Note: docs list PII/encryption metadata. Review sensitivity before publishing outside base_path().');
        }

        $discovery = $discoverer->discover(($all || $requested === []) ? null : $requested);
        $builder = new FormDictionaryBuilder($conditionDescriber);

        /** @var list<array<string, mixed>> $dictionaries */
        $dictionaries = [];
        $resolvedCount = 0;
        $failedCount = 0;

        foreach ($discovery['errors'] as $error) {
            $failedCount++;
            $dictionaries[] = [
                'formKey' => $error['target'],
                'formClass' => $error['target'],
                'version' => 0,
                'fields' => [],
                'error' => $error['message'],
            ];
        }

        foreach ($discovery['forms'] as $formKey => $formClass) {
            try {
                $form = $this->laravel->make($formClass);
                if (! $form instanceof AbstractForm) {
                    throw new \RuntimeException("Class [{$formClass}] did not resolve to AbstractForm.");
                }
                $snapshot = $snapshotter->snapshotObject($form, 'default');
                $dictionary = $builder->build($snapshot, $locale)->toArray();
                $dictionaries[] = $dictionary;
                $resolvedCount++;
            } catch (Throwable $exception) {
                $failedCount++;
                $dictionaries[] = [
                    'formKey' => $formKey,
                    'formClass' => $formClass,
                    'version' => 0,
                    'fields' => [],
                    'error' => $exception->getMessage(),
                ];
            }
        }

        if ($resolvedCount === 0 && $failedCount > 0) {
            $this->error('All requested forms failed to resolve.');

            return 3;
        }

        $options = new DocsOptions(
            format: $format,
            output: $outputDir,
            locale: $locale,
            singleFile: $singleFile,
            includeGraph: $includeGraph,
            maxGraphNodes: $maxGraphNodes,
            withTimestamp: $withTimestamp,
        );

        /** @var DataDictionaryRendererContract $renderer */
        $renderer = $manager->driver($format);
        $files = $renderer->render($dictionaries, $options->toContractArray());

        $repository = new SnapshotRepository($outputDir);
        $staleFiles = [];

        foreach ($files as $relativePath => $contents) {
            $targetPath = rtrim($outputDir, '/\\').DIRECTORY_SEPARATOR.$relativePath;
            if ($check) {
                if (! is_file($targetPath)) {
                    $staleFiles[] = $targetPath.' (missing)';

                    continue;
                }

                $existing = file_get_contents($targetPath);
                $normalizedExisting = $existing !== false ? str_replace(["\r\n", "\r"], "\n", $existing) : '';
                if ($normalizedExisting !== str_replace(["\r\n", "\r"], "\n", $contents)) {
                    $staleFiles[] = $targetPath.' (out of date)';
                }

                continue;
            }

            $repository->writeRaw($targetPath, $contents);
            $this->info("WROTE {$targetPath}");
        }

        if ($check && $staleFiles !== []) {
            foreach ($staleFiles as $stale) {
                $this->error("STALE {$stale}");
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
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
}
