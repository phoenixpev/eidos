<?php

declare(strict_types=1);

namespace Eidos\Forms\I18n;

use Eidos\Forms\Contracts\TranslationStoreContract;
use Eidos\Forms\Models\FormTranslation;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Support\Facades\Schema;

final class DatabaseTranslationStore implements TranslationStoreContract
{
    /**
     * Load localized strings keyed by full translation key (`forms.{formKey}.*`).
     * Tenant overrides beat global (`tenant_id IS NULL`) entries.
     *
     * @return array<string, string>
     */
    public function load(string $formKey, string $locale, int|string|null $tenantId): array
    {
        $safeLocale = LangFilesTranslationStore::assertValidLocale($locale);
        if (! Schema::hasTable(FormTranslation::configuredTable())) {
            return [];
        }

        $normalizedTenant = TenantContext::normalize($tenantId);
        $prefix = "forms.{$formKey}.";

        $globalRows = FormTranslation::query()
            ->where('form_key', $formKey)
            ->where('locale', $safeLocale)
            ->whereNull('tenant_id')
            ->get(['key', 'value']);

        $result = [];
        foreach ($globalRows as $row) {
            $result[$prefix.$row->key] = $row->value;
        }

        if ($normalizedTenant !== null) {
            $tenantRows = FormTranslation::query()
                ->where('form_key', $formKey)
                ->where('locale', $safeLocale)
                ->where('tenant_id', $normalizedTenant)
                ->get(['key', 'value']);

            foreach ($tenantRows as $row) {
                $result[$prefix.$row->key] = $row->value;
            }
        }

        return $result;
    }

    /**
     * Persist localized string entries and return an import summary.
     *
     * @param  array<string, string>  $entries
     * @return array{
     *     imported: int,
     *     skipped: int,
     *     warnings: list<string>,
     *     errors: list<string>,
     * }
     */
    public function put(string $formKey, string $locale, array $entries, int|string|null $tenantId): array
    {
        return $this->putWithMetadata($formKey, $locale, $entries, [], [], $tenantId);
    }

    /**
     * Persist entries along with SHA-256 source hashes and review statuses (`translated` | `needs_review`).
     *
     * @param  array<string, string>  $entries
     * @param  array<string, string>  $sourceHashes
     * @param  array<string, string>  $statuses
     * @return array{
     *     imported: int,
     *     skipped: int,
     *     warnings: list<string>,
     *     errors: list<string>,
     * }
     */
    public function putWithMetadata(
        string $formKey,
        string $locale,
        array $entries,
        array $sourceHashes,
        array $statuses,
        int|string|null $tenantId,
    ): array {
        $safeLocale = LangFilesTranslationStore::assertValidLocale($locale);
        $normalizedTenant = TenantContext::normalize($tenantId);
        $imported = 0;
        $skipped = 0;

        foreach ($entries as $key => $value) {
            $relative = TranslationExtractor::relativeKey($key, $formKey);
            if ($relative === '' || strlen($relative) > 255) {
                $skipped++;

                continue;
            }

            $scopeHash = ScopeHash::make($normalizedTenant, $formKey, $safeLocale, $relative);
            $sourceHash = $sourceHashes[$key] ?? ($sourceHashes[$relative] ?? hash('sha256', ''));
            $rawStatus = $statuses[$key] ?? ($statuses[$relative] ?? FormTranslation::STATUS_TRANSLATED);
            $status = $rawStatus === FormTranslation::STATUS_NEEDS_REVIEW
                ? FormTranslation::STATUS_NEEDS_REVIEW
                : FormTranslation::STATUS_TRANSLATED;

            FormTranslation::query()->updateOrCreate(
                ['scope_hash' => $scopeHash],
                [
                    'tenant_id' => $normalizedTenant,
                    'form_key' => $formKey,
                    'locale' => $safeLocale,
                    'key' => $relative,
                    'value' => $value,
                    'source_hash' => $sourceHash,
                    'status' => $status,
                ],
            );

            $imported++;
        }

        return [
            'imported' => $imported,
            'skipped' => $skipped,
            'warnings' => [],
            'errors' => [],
        ];
    }

    /**
     * Load metadata rows keyed by full translation key for stale/status detection.
     *
     * @return array<string, array{value: string, source_hash: string, status: string}>
     */
    public function loadWithMetadata(string $formKey, string $locale, int|string|null $tenantId): array
    {
        $safeLocale = LangFilesTranslationStore::assertValidLocale($locale);
        if (! Schema::hasTable(FormTranslation::configuredTable())) {
            return [];
        }

        $normalizedTenant = TenantContext::normalize($tenantId);
        $prefix = "forms.{$formKey}.";
        $result = [];

        $globalRows = FormTranslation::query()
            ->where('form_key', $formKey)
            ->where('locale', $safeLocale)
            ->whereNull('tenant_id')
            ->get(['key', 'value', 'source_hash', 'status']);

        foreach ($globalRows as $row) {
            $result[$prefix.$row->key] = [
                'value' => $row->value,
                'source_hash' => $row->source_hash,
                'status' => $row->status,
            ];
        }

        if ($normalizedTenant !== null) {
            $tenantRows = FormTranslation::query()
                ->where('form_key', $formKey)
                ->where('locale', $safeLocale)
                ->where('tenant_id', $normalizedTenant)
                ->get(['key', 'value', 'source_hash', 'status']);

            foreach ($tenantRows as $row) {
                $result[$prefix.$row->key] = [
                    'value' => $row->value,
                    'source_hash' => $row->source_hash,
                    'status' => $row->status,
                ];
            }
        }

        return $result;
    }
}
