<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\I18n\DatabaseTranslationStore;
use Eidos\Forms\I18n\TranslationExtractor;
use Eidos\Forms\I18n\TranslationOverlayBuilder;
use Eidos\Forms\I18n\TranslationStoreManager;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;
use Throwable;

final class TranslationStatusCommand extends Command
{
    protected $signature = 'form-builder:translations:status
        {form?* : Registered form key(s); omit for all registered forms}
        {--source=en : Source BCP-47 locale}
        {--tenant= : Optional tenant identifier for database overrides}';

    protected $description = 'Display translation coverage (translated, missing, stale) per form and locale';

    public function handle(
        FormBuilderRegistry $registry,
        TranslationExtractor $extractor,
        TranslationOverlayBuilder $overlayBuilder,
        TranslationStoreManager $storeManager,
    ): int {
        try {
            $rawTenant = $this->option('tenant');
            $tenantId = is_string($rawTenant) && trim($rawTenant) !== '' ? TenantContext::normalize($rawTenant) : null;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $forms = $this->resolveForms($registry);
        if ($forms === null) {
            return self::FAILURE;
        }

        if ($forms === []) {
            $this->warn('No forms registered.');

            return self::SUCCESS;
        }

        $store = $storeManager->driver();
        $rows = [];

        foreach ($forms as $form) {
            $formKey = $form->id();
            $knownEntries = $extractor->extract($form);
            $locales = $overlayBuilder->availableLocales($form);

            foreach ($locales as $locale) {
                $translated = 0;
                $missing = 0;
                $stale = 0;

                if ($store instanceof DatabaseTranslationStore) {
                    $entries = $store->loadWithMetadata($formKey, $locale, $tenantId);
                    foreach ($knownEntries as $key => $meta) {
                        if (! isset($entries[$key]) || $entries[$key]['value'] === '') {
                            $missing++;

                            continue;
                        }

                        if (! hash_equals($meta['sourceHash'], $entries[$key]['source_hash'])) {
                            $stale++;
                        } else {
                            $translated++;
                        }
                    }
                } else {
                    $entries = $store->load($formKey, $locale, $tenantId);
                    foreach (array_keys($knownEntries) as $key) {
                        if (isset($entries[$key]) && $entries[$key] !== '') {
                            $translated++;
                        } else {
                            $missing++;
                        }
                    }
                }

                $rows[] = [$formKey, $locale, $translated, $missing, $stale];
            }
        }

        $this->table(['Form', 'Locale', 'Translated', 'Missing', 'Stale'], $rows);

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
            if (! $registry->hasForm($key)) {
                $this->error("Form [{$key}] is not registered.");

                return null;
            }

            $forms[] = $registry->resolve($key);
        }

        return $forms;
    }
}
