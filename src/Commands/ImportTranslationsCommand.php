<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Events\Ux\ConsentWordingTranslated;
use Eidos\Forms\Events\Ux\TranslationsImported;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\I18n\DatabaseTranslationStore;
use Eidos\Forms\I18n\JsonTranslationCodec;
use Eidos\Forms\I18n\LangFilesTranslationStore;
use Eidos\Forms\I18n\TranslationExtractor;
use Eidos\Forms\I18n\TranslationStoreManager;
use Eidos\Forms\I18n\TranslationValidator;
use Eidos\Forms\I18n\XliffCodec;
use Eidos\Forms\Models\FormTranslation;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Event;
use Throwable;

final class ImportTranslationsCommand extends Command
{
    public const int EXIT_WARNINGS_ONLY = 2;

    protected $signature = 'form-builder:translations:import
        {file : Path to XLIFF 1.2 (.xlf/.xliff) or flat JSON (.json) translation file}
        {--form= : Override target form key}
        {--locale= : Override target BCP-47 locale}
        {--dry-run : Validate entries without writing anything}
        {--store= : Translation store driver: lang_files | database}
        {--tenant= : Optional tenant identifier for database overrides}';

    protected $description = 'Validate and import XLIFF 1.2 or JSON form translations';

    public function handle(
        FormBuilderRegistry $registry,
        TranslationExtractor $extractor,
        TranslationValidator $validator,
        TranslationStoreManager $storeManager,
        XliffCodec $xliffCodec,
        JsonTranslationCodec $jsonCodec,
        Filesystem $files,
    ): int {
        $rawFile = $this->argument('file');
        $filePath = is_string($rawFile) ? trim($rawFile) : '';
        if ($filePath === '' || ! $files->isFile($filePath)) {
            $this->error("Translation file [{$filePath}] does not exist.");

            return self::FAILURE;
        }

        try {
            $contents = $files->get($filePath);
            $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
            $parsed = in_array($ext, ['xlf', 'xliff', 'xml'], true)
                ? $this->parseXliff($xliffCodec, $contents)
                : $this->parseJson($jsonCodec, $contents);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $formOverride = $this->option('form');
        $formKey = is_string($formOverride) && trim($formOverride) !== ''
            ? trim($formOverride)
            : ($parsed['formKey'] ?? '');

        $localeOverride = $this->option('locale');
        $rawLocale = is_string($localeOverride) && trim($localeOverride) !== ''
            ? trim($localeOverride)
            : ($parsed['targetLocale'] ?? '');

        if ($formKey === '') {
            $this->error('Unable to determine target form key; pass --form=<key>.');

            return self::FAILURE;
        }

        try {
            $locale = LangFilesTranslationStore::assertValidLocale($rawLocale);
            $rawTenant = $this->option('tenant');
            $tenantId = is_string($rawTenant) && trim($rawTenant) !== '' ? TenantContext::normalize($rawTenant) : null;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $form = $this->resolveForm($registry, $formKey);
        if (! $form instanceof AbstractForm) {
            $this->error("Form [{$formKey}] is not registered.");

            return self::FAILURE;
        }

        $knownEntries = $extractor->extract($form);
        $errors = [];
        $warnings = [];
        $entriesToWrite = [];
        $sourceHashes = [];
        $statuses = [];
        $consentKeys = [];

        foreach ($parsed['units'] as $unit) {
            $key = $unit['id'];
            $target = $unit['target'];
            if ($target === '') {
                continue;
            }

            $result = $validator->validateEntry($key, $target, $knownEntries, $unit['sourceHash']);
            foreach ($result['errors'] as $error) {
                $errors[] = $error;
            }
            foreach ($result['warnings'] as $warning) {
                $warnings[] = $warning;
            }

            if ($result['errors'] === []) {
                $entriesToWrite[$key] = $target;
                $sourceHashes[$key] = $knownEntries[$key]['sourceHash'];

                if ($knownEntries[$key]['isConsent']) {
                    $statuses[$key] = FormTranslation::STATUS_NEEDS_REVIEW;
                    $consentKeys[] = $key;
                } else {
                    $statuses[$key] = FormTranslation::STATUS_TRANSLATED;
                }
            }
        }

        foreach ($warnings as $warning) {
            $this->warn($warning);
        }

        if ($errors !== []) {
            foreach ($errors as $error) {
                $this->error($error);
            }
            $this->error('Import aborted due to validation errors; nothing was written.');

            return self::FAILURE;
        }

        if ((bool) $this->option('dry-run')) {
            $this->info('Dry run complete: '.count($entriesToWrite).' valid entry(s), '.count($warnings).' warning(s).');

            return $warnings !== [] ? self::EXIT_WARNINGS_ONLY : self::SUCCESS;
        }

        $storeOption = $this->option('store');
        $storeName = is_string($storeOption) && trim($storeOption) !== '' ? trim($storeOption) : null;
        $store = $storeManager->driver($storeName);

        if ($store instanceof DatabaseTranslationStore) {
            $report = $store->putWithMetadata($formKey, $locale, $entriesToWrite, $sourceHashes, $statuses, $tenantId);
        } else {
            $report = $store->put($formKey, $locale, $entriesToWrite, $tenantId);
        }

        if ($report['errors'] !== []) {
            foreach ($report['errors'] as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        Event::dispatch(new TranslationsImported(
            formKey: $formKey,
            locale: $locale,
            imported: $report['imported'],
            skipped: $report['skipped'],
            warnings: count($warnings),
            tenantId: $tenantId,
        ));

        if ($consentKeys !== []) {
            Event::dispatch(new ConsentWordingTranslated(
                formKey: $formKey,
                locale: $locale,
                keys: $consentKeys,
                tenantId: $tenantId,
            ));
        }

        $this->info("Imported {$report['imported']} translation(s) for [{$formKey}] ({$locale}).");

        return $warnings !== [] ? self::EXIT_WARNINGS_ONLY : self::SUCCESS;
    }

    /**
     * @return array{
     *     sourceLocale: string|null,
     *     targetLocale: string|null,
     *     formKey: string|null,
     *     units: list<array{id: string, source: string, target: string, state: string, sourceHash: string|null, note: string|null}>,
     * }
     */
    private function parseXliff(XliffCodec $codec, string $contents): array
    {
        $decoded = $codec->decode($contents);

        return [
            'sourceLocale' => $decoded['sourceLocale'],
            'targetLocale' => $decoded['targetLocale'],
            'formKey' => $decoded['original'],
            'units' => $decoded['units'],
        ];
    }

    /**
     * @return array{
     *     sourceLocale: string|null,
     *     targetLocale: string|null,
     *     formKey: string|null,
     *     units: list<array{id: string, source: string, target: string, state: string, sourceHash: string|null, note: string|null}>,
     * }
     */
    private function parseJson(JsonTranslationCodec $codec, string $contents): array
    {
        return $codec->decode($contents);
    }

    private function resolveForm(FormBuilderRegistry $registry, string $formKey): ?AbstractForm
    {
        if (! $registry->hasForm($formKey)) {
            return null;
        }

        try {
            return $registry->resolve($formKey);
        } catch (Throwable) {
            return null;
        }
    }
}
