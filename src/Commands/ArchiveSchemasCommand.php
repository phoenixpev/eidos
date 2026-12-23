<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormSchemaVersion;
use Eidos\Forms\Schema\History\SchemaArchive;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Throwable;

final class ArchiveSchemasCommand extends Command
{
    protected $signature = 'form-builder:archive-schemas
        {--form= : Archive only the specified registered form key or FQCN}';

    protected $description = 'Archive static compiled Eidos form schemas into form_schema_versions';

    public function handle(
        FormBuilderRegistry $registry,
        SchemaArchive $archive,
        ConfigRepository $config,
    ): int {
        $targets = $this->resolveTargets($registry);
        if ($targets === null) {
            return self::FAILURE;
        }

        if ($targets['forms'] === [] && $targets['failed'] === 0) {
            $this->info('No registered forms found to archive.');

            return self::SUCCESS;
        }

        $rawEnabled = $config->get('form-builder.schema_history.enabled', true);
        $enabled = is_bool($rawEnabled) ? $rawEnabled : true;
        if (! $enabled) {
            $this->warn('Schema history archiving is disabled (form-builder.schema_history.enabled is false).');

            return $targets['failed'] > 0 ? self::FAILURE : self::SUCCESS;
        }

        $archivedCount = 0;
        $alreadyKnownCount = 0;
        $skippedCount = 0;
        $failedCount = $targets['failed'];

        foreach ($targets['forms'] as $target) {
            try {
                $hash = $archive->hash($target['form']);
                $alreadyKnown = FormSchemaVersion::query()->where('schema_hash', $hash)->exists();
                $archive->ensure($target['form']);

                if ($alreadyKnown) {
                    $alreadyKnownCount++;
                } elseif (FormSchemaVersion::query()->where('schema_hash', $hash)->exists()) {
                    $archivedCount++;
                } else {
                    $skippedCount++;
                }
            } catch (Throwable $exception) {
                $this->error("Failed to archive form [{$target['key']}]: {$exception->getMessage()}");
                $failedCount++;
            }
        }

        $summary = "Archived {$archivedCount} schema version(s); {$alreadyKnownCount} already known.";
        if ($skippedCount > 0) {
            $summary = "Archived {$archivedCount} schema version(s); {$alreadyKnownCount} already known; {$skippedCount} skipped.";
        }

        $this->info($summary);

        return $failedCount > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array{forms: list<array{key: string, form: AbstractForm}>, failed: int}|null
     */
    private function resolveTargets(FormBuilderRegistry $registry): ?array
    {
        $rawForm = $this->option('form');
        if ($rawForm !== null) {
            if (! is_string($rawForm) || trim($rawForm) === '') {
                $this->error('The --form option must be a non-empty registered form key or FQCN.');

                return null;
            }

            $requestedForm = trim($rawForm);
            $resolvedKey = null;

            if ($registry->hasForm($requestedForm)) {
                $resolvedKey = $requestedForm;
            } else {
                $matchedKey = array_search($requestedForm, $registry->all(), true);
                if ($matchedKey !== false) {
                    $resolvedKey = (string) $matchedKey;
                }
            }

            if ($resolvedKey === null) {
                $this->error("Form [{$requestedForm}] is not registered in FormBuilderRegistry.");

                return null;
            }

            try {
                return [
                    'forms' => [
                        [
                            'key' => $resolvedKey,
                            'form' => $registry->resolve($resolvedKey),
                        ],
                    ],
                    'failed' => 0,
                ];
            } catch (Throwable $exception) {
                $this->error("Failed to resolve form [{$resolvedKey}]: {$exception->getMessage()}");

                return null;
            }
        }

        $all = $registry->all();
        ksort($all);

        $forms = [];
        $failed = 0;

        foreach ($all as $key => $formClass) {
            try {
                $forms[] = [
                    'key' => $key,
                    'form' => $registry->resolve($key),
                ];
            } catch (Throwable $exception) {
                $this->error("Failed to resolve form [{$key}]: {$exception->getMessage()}");
                $failed++;
            }
        }

        return [
            'forms' => $forms,
            'failed' => $failed,
        ];
    }
}
