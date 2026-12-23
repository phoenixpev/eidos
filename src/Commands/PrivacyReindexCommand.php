<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Privacy\Dsr\SubjectIndexer;
use Eidos\Forms\Privacy\SubjectIdentifierType;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

final class PrivacyReindexCommand extends Command
{
    protected $signature = 'form-builder:privacy:reindex
        {--resource=form_submissions : Resource to reindex}
        {--since= : Only reindex records created on or after this date/time}
        {--tenant= : Restrict reindex to a single tenant ID}
        {--key-version=1 : Blind-index key version to write}
        {--chunk=500 : Chunk size}';

    protected $description = 'Backfill the privacy blind-index table for existing form records';

    public function handle(SubjectIndexer $indexer, FormBuilderRegistry $registry): int
    {
        $rawResource = $this->option('resource');
        $resource = is_string($rawResource) && trim($rawResource) !== '' ? trim($rawResource) : 'form_submissions';

        if ($resource !== 'form_submissions') {
            $this->error("Unsupported --resource [{$resource}]. Built-in reindex supports [form_submissions].");

            return self::FAILURE;
        }

        $rawSince = $this->option('since');
        $since = null;
        if (is_string($rawSince) && trim($rawSince) !== '') {
            try {
                $since = CarbonImmutable::parse(trim($rawSince));
            } catch (Throwable) {
                $this->error("Invalid --since date [{$rawSince}].");

                return self::FAILURE;
            }
        }

        $rawTenant = $this->option('tenant');
        $tenant = null;
        if (is_string($rawTenant) && trim($rawTenant) !== '') {
            try {
                $tenant = TenantContext::normalize($rawTenant);
            } catch (InvalidTenantContextException $exception) {
                $this->error("Invalid --tenant value [{$rawTenant}]: {$exception->getMessage()}");

                return self::FAILURE;
            }
        }

        $chunk = $this->parsePositiveIntOption('chunk', 500);
        if ($chunk === false) {
            return self::FAILURE;
        }

        $keyVersion = $this->parsePositiveIntOption('key-version', 1);
        if ($keyVersion === false) {
            return self::FAILURE;
        }

        $query = FormSubmission::withoutTenantScope();
        if ($tenant !== null) {
            $query->where('tenant_id', $tenant);
        }
        if ($since !== null) {
            $query->where('created_at', '>=', $since);
        }

        /** @var array<string, array{resolved: bool, nodes: list<NodeContract>, hasIndexableFields: bool}> $schemaCache */
        $schemaCache = [];
        /** @var array<string, string> $unresolvedForms */
        $unresolvedForms = [];
        $indexedRecords = 0;
        $indexedEntries = 0;
        $skippedRecords = 0;

        $query->chunkById($chunk, static function (Collection $submissions) use ($indexer, $registry, $keyVersion, &$schemaCache, &$unresolvedForms, &$indexedRecords, &$indexedEntries, &$skippedRecords): void {
            foreach ($submissions as $submission) {
                $cacheKey = $submission->form_class !== null && $submission->form_class !== ''
                    ? 'class:'.$submission->form_class
                    : 'key:'.$submission->form_key;

                if (! isset($schemaCache[$cacheKey])) {
                    $form = self::resolveForm($submission, $registry);
                    if ($form === null) {
                        $schemaCache[$cacheKey] = [
                            'resolved' => false,
                            'nodes' => [],
                            'hasIndexableFields' => false,
                        ];
                    } else {
                        $nodes = $form->resolvedSchema();
                        $schemaCache[$cacheKey] = [
                            'resolved' => true,
                            'nodes' => $nodes,
                            'hasIndexableFields' => self::hasIndexableFields($nodes),
                        ];
                    }
                }

                $cached = $schemaCache[$cacheKey];
                if (! $cached['resolved']) {
                    $label = $submission->form_key !== ''
                        ? $submission->form_key
                        : ($submission->form_class ?? 'unknown');
                    $unresolvedForms[$cacheKey] = $label;
                    $skippedRecords++;

                    continue;
                }

                $rawPayload = $submission->payload;
                /** @var array<string, mixed> $values */
                $values = is_array($rawPayload) ? $rawPayload : [];

                $extra = [];
                if (is_string($submission->guest_email) && trim($submission->guest_email) !== '') {
                    $extra[] = [
                        'type' => SubjectIdentifierType::Email->value,
                        'value' => $submission->guest_email,
                        'fieldPath' => null,
                        'role' => 'subject',
                    ];
                }

                if ($cached['hasIndexableFields'] || $extra !== []) {
                    $indexedEntries += $indexer->indexPayload(
                        resource: 'form_submissions',
                        recordId: $submission->id,
                        tenantId: $submission->tenant_id,
                        nodes: $cached['nodes'],
                        values: $values,
                        extraIdentifiers: $extra,
                        keyVersion: $keyVersion,
                    );
                }

                $indexedRecords++;
            }
        });

        $this->info("Reindexed {$indexedRecords} submission(s) ({$indexedEntries} blind-index entries, key_version={$keyVersion}).");

        if ($skippedRecords > 0) {
            $labels = array_values(array_unique($unresolvedForms));
            sort($labels);
            $this->warn("Skipped {$skippedRecords} submission(s) due to unresolved form(s): ".implode(', ', $labels).'.');
        }

        return self::SUCCESS;
    }

    private function parsePositiveIntOption(string $name, int $default): int|false
    {
        $raw = $this->option($name);
        if ($raw === null || $raw === '') {
            return $default;
        }

        $validated = is_int($raw)
            ? ($raw >= 1 ? $raw : false)
            : (is_string($raw) ? filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false);

        if ($validated === false) {
            $this->error("The --{$name} option must be a positive integer.");

            return false;
        }

        return $validated;
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    private static function hasIndexableFields(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                foreach ($node->getBlocks() as $block) {
                    if (self::hasIndexableFields($block->getSchema())) {
                        return true;
                    }
                }

                continue;
            }

            if ($node instanceof Repeater) {
                if (self::hasIndexableFields([...$node->getChildren(), ...$node->getPivotSchema()])) {
                    return true;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                if (self::hasIndexableFields($node->getChildren())) {
                    return true;
                }

                continue;
            }

            if (! $node instanceof AbstractField) {
                continue;
            }

            if ($node->isSubjectIdentifier()) {
                return true;
            }

            foreach ($node->getPiiCategories() as $category) {
                if (SubjectIdentifierType::inferFromCategory($category) !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function resolveForm(FormSubmission $submission, FormBuilderRegistry $registry): ?AbstractForm
    {
        if ($submission->form_class !== null && class_exists($submission->form_class) && is_subclass_of($submission->form_class, AbstractForm::class)) {
            try {
                return $submission->form();
            } catch (Throwable) {
                return null;
            }
        }

        if ($submission->form_key !== '' && $registry->hasForm($submission->form_key)) {
            return $registry->resolve($submission->form_key);
        }

        return null;
    }
}
