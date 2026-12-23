<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\I18n\JsonTranslationCodec;
use Eidos\Forms\I18n\LangFilesTranslationStore;
use Eidos\Forms\I18n\TranslationExtractor;
use Eidos\Forms\I18n\TranslationStoreManager;
use Eidos\Forms\I18n\XliffCodec;
use Eidos\Forms\Support\IdHelper;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Throwable;

final class ExportTranslationsCommand extends Command
{
    protected $signature = 'form-builder:translations:export
        {form?* : Registered form key(s) or FQCN(s); omit for all registered forms}
        {--locale= : Target BCP-47 locale (required)}
        {--source=en : Source BCP-47 locale}
        {--format=xliff : Export format: xliff | json}
        {--output= : Output directory path}
        {--missing-only : Export only keys without an existing target translation}
        {--tenant= : Optional tenant identifier for database overrides}';

    protected $description = 'Export form translation strings to XLIFF 1.2 or flat JSON';

    public function handle(
        FormBuilderRegistry $registry,
        TranslationExtractor $extractor,
        TranslationStoreManager $storeManager,
        XliffCodec $xliffCodec,
        JsonTranslationCodec $jsonCodec,
        Filesystem $files,
    ): int {
        $rawLocale = $this->option('locale');
        $rawSource = $this->option('source');
        $rawFormat = $this->option('format');
        $rawOutput = $this->option('output');
        $rawTenant = $this->option('tenant');
        $missingOnly = (bool) $this->option('missing-only');

        if (! is_string($rawLocale) || trim($rawLocale) === '') {
            $this->error('Option --locale is required.');

            return self::FAILURE;
        }

        try {
            $locale = LangFilesTranslationStore::assertValidLocale($rawLocale);
            $source = LangFilesTranslationStore::assertValidLocale(is_string($rawSource) && trim($rawSource) !== '' ? $rawSource : 'en');
            $tenantId = is_string($rawTenant) && trim($rawTenant) !== '' ? TenantContext::normalize($rawTenant) : null;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $format = is_string($rawFormat) ? strtolower(trim($rawFormat)) : 'xliff';
        if (! in_array($format, ['xliff', 'json'], true)) {
            $this->error("Invalid format [{$format}]. Expected 'xliff' or 'json'.");

            return self::FAILURE;
        }

        $defaultOutput = config('form-builder.i18n.export_path', 'storage/form-builder/translations');
        $outputDir = is_string($rawOutput) && trim($rawOutput) !== ''
            ? trim($rawOutput)
            : (is_string($defaultOutput) && trim($defaultOutput) !== '' ? trim($defaultOutput) : 'storage/form-builder/translations');

        $forms = $this->resolveForms($registry);
        if ($forms === null) {
            return self::FAILURE;
        }

        if ($forms === []) {
            $this->warn('No forms found to export.');

            return self::SUCCESS;
        }

        if (! $files->isDirectory($outputDir) && ! $files->makeDirectory($outputDir, 0755, true, true)) {
            $this->error("Failed to create output directory [{$outputDir}].");

            return self::FAILURE;
        }

        $store = $storeManager->driver();
        $extension = $format === 'xliff' ? 'xlf' : 'json';

        foreach ($forms as $form) {
            $formKey = $form->id();
            $extracted = $extractor->extract($form);
            $existing = $store->load($formKey, $locale, $tenantId);

            $units = [];
            foreach ($extracted as $key => $meta) {
                $translated = $existing[$key] ?? '';
                if ($missingOnly && $translated !== '') {
                    continue;
                }

                $units[] = [
                    'id' => $key,
                    'source' => $meta['source'],
                    'target' => $translated,
                    'state' => $translated !== '' ? 'translated' : 'needs-translation',
                    'sourceHash' => $meta['sourceHash'],
                    'note' => $meta['note'],
                ];
            }

            $content = $format === 'xliff'
                ? $xliffCodec->encode($source, $locale, $formKey, $units)
                : $jsonCodec->encode($source, $locale, $formKey, $units);

            $safeName = IdHelper::slug($formKey);
            if ($safeName === '') {
                $safeName = 'form';
            }

            $targetPath = rtrim($outputDir, '/\\').DIRECTORY_SEPARATOR."{$safeName}.{$locale}.{$extension}";
            if ($files->put($targetPath, $content) === false) {
                $this->error("Failed to write translation export file [{$targetPath}].");

                return self::FAILURE;
            }

            $this->info("Exported [{$formKey}] ({$locale}) -> {$targetPath} (".count($units).' unit(s)).');
        }

        return self::SUCCESS;
    }

    /**
     * @return list<AbstractForm>|null
     */
    private function resolveForms(FormBuilderRegistry $registry): ?array
    {
        $args = $this->argument('form');
        $requested = is_array($args)
            ? array_values(array_filter($args, static fn (mixed $v): bool => is_string($v) && trim($v) !== ''))
            : [];

        if ($requested === []) {
            $forms = [];
            foreach (array_keys($registry->all()) as $key) {
                $forms[] = $registry->resolve($key);
            }

            return $forms;
        }

        $forms = [];
        foreach ($requested as $raw) {
            $key = trim($raw);
            if ($registry->hasForm($key)) {
                $forms[] = $registry->resolve($key);

                continue;
            }

            if (class_exists($key) && is_subclass_of($key, AbstractForm::class)) {
                $resolved = $this->laravel->make($key);
                if ($resolved instanceof AbstractForm) {
                    $forms[] = $resolved;

                    continue;
                }
            }

            $this->error("Form [{$key}] is not registered and is not a valid AbstractForm class.");

            return null;
        }

        return $forms;
    }
}
