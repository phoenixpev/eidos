<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\DevTools\Discovery\FormDiscoverer;
use Eidos\Forms\DevTools\Snapshot\PhpStanManifestBuilder;
use Eidos\Forms\DevTools\Snapshot\SchemaSnapshot;
use Eidos\Forms\DevTools\Snapshot\SchemaSnapshotter;
use Eidos\Forms\DevTools\Snapshot\SnapshotRepository;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Throwable;

final class SnapshotFormsCommand extends Command
{
    protected $signature = 'form-builder:snapshot
        {form?* : Form class names or registered form keys}
        {--all : Snapshot every discovered form}
        {--variant=* : Specific snapshot variant(s) to generate}
        {--path= : Override snapshot output directory}
        {--check : Write nothing; exit 1 if any snapshot is missing or differs}
        {--manifest= : Also write the aggregated PHPStan manifest JSON to this path}';

    protected $description = 'Generate or verify canonical schema snapshots for Eidos forms';

    public function handle(
        FormDiscoverer $discoverer,
        SchemaSnapshotter $snapshotter,
        PhpStanManifestBuilder $manifestBuilder,
        ConfigRepository $config,
    ): int {
        $requested = $this->requestedForms();
        $all = (bool) $this->option('all');
        $check = (bool) $this->option('check');
        $variantFilter = $this->stringListOption('variant');

        $pathOverride = $this->option('path');
        $basePath = is_string($pathOverride) && trim($pathOverride) !== ''
            ? trim($pathOverride)
            : $this->configuredSnapshotPath($config);

        $repository = new SnapshotRepository($basePath);

        if ($requested === [] && ! $all) {
            $discoveredAll = $discoverer->discover();
            if ($discoveredAll['forms'] === []) {
                $this->info('No forms discovered to snapshot.');

                return self::SUCCESS;
            }

            if ($this->input->isInteractive()) {
                $choices = array_keys($discoveredAll['forms']);
                $selected = $this->choice('Select form(s) to snapshot', $choices, multiple: true);
                $requested = is_array($selected) ? array_values(array_filter($selected, 'is_string')) : [];
            } else {
                $this->error('Specify one or more form arguments or pass --all.');

                return 3;
            }
        }

        $discovery = $discoverer->discover($all ? null : $requested);
        if ($discovery['errors'] !== []) {
            foreach ($discovery['errors'] as $error) {
                $this->error("[{$error['code']}] {$error['message']}");
            }

            return 3;
        }

        /** @var list<SchemaSnapshot> $snapshots */
        $snapshots = [];
        $hasDrift = false;

        foreach ($discovery['forms'] as $formKey => $formClass) {
            try {
                $variantSnapshots = $snapshotter->snapshotAllVariantObjects($formClass);
            } catch (Throwable $exception) {
                $this->error("[form.unresolvable] {$formKey} ({$formClass}): {$exception->getMessage()}");

                return 3;
            }

            foreach ($variantSnapshots as $variant => $snapshot) {
                if ($variantFilter !== [] && ! in_array($variant, $variantFilter, true)) {
                    continue;
                }

                $snapshots[] = $snapshot;
                $targetPath = $repository->pathFor($snapshot->formKey, $snapshot->variant);

                if ($check) {
                    $existing = $repository->read($snapshot->formKey, $snapshot->variant);
                    if ($existing === null) {
                        $this->error("MISSING {$targetPath}");
                        $hasDrift = true;

                        continue;
                    }

                    if (! $existing->equals($snapshot)) {
                        $this->error("DRIFT {$targetPath}");
                        $hasDrift = true;

                        continue;
                    }

                    $this->info("OK {$targetPath}");

                    continue;
                }

                $writtenPath = $repository->write($snapshot);
                $this->info("WROTE {$writtenPath}");
            }
        }

        $manifestPath = $this->option('manifest');
        if (! $check && is_string($manifestPath) && trim($manifestPath) !== '') {
            $manifest = $manifestBuilder->build($snapshots);
            $manifestJson = json_encode(
                $manifest,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            )."\n";
            $repository->writeRaw(trim($manifestPath), $manifestJson);
            $this->info('WROTE manifest '.trim($manifestPath));
        }

        if ($check && $hasDrift) {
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

    /**
     * @return list<string>
     */
    private function stringListOption(string $name): array
    {
        $raw = $this->option($name);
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
