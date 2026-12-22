<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Privacy\Dsr\SubjectIndexer;
use Eidos\Forms\Privacy\SubjectIdentifierType;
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
            $this->warn("Built-in reindex currently supports [form_submissions]; received [{$resource}].");

            return self::SUCCESS;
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
        $tenant = is_string($rawTenant) && trim($rawTenant) !== '' ? trim($rawTenant) : null;

        $chunkRaw = $this->option('chunk');
        $chunk = is_string($chunkRaw) || is_int($chunkRaw) ? max(1, (int) $chunkRaw) : 500;

        $keyVersionRaw = $this->option('key-version');
        $keyVersion = is_string($keyVersionRaw) || is_int($keyVersionRaw) ? max(1, (int) $keyVersionRaw) : 1;

        $query = FormSubmission::withoutTenantScope();
        if ($tenant !== null) {
            $query->where('tenant_id', $tenant);
        }
        if ($since !== null) {
            $query->where('created_at', '>=', $since);
        }

        $indexedRecords = 0;
        $indexedEntries = 0;

        $query->chunkById($chunk, static function (Collection $submissions) use ($indexer, $registry, $keyVersion, &$indexedRecords, &$indexedEntries): void {
            foreach ($submissions as $submission) {
                $form = self::resolveForm($submission, $registry);
                $nodes = $form !== null ? $form->resolvedSchema() : [];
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

                $indexedEntries += $indexer->indexPayload(
                    resource: 'form_submissions',
                    recordId: $submission->id,
                    tenantId: $submission->tenant_id,
                    nodes: $nodes,
                    values: $values,
                    extraIdentifiers: $extra,
                    keyVersion: $keyVersion,
                );
                $indexedRecords++;
            }
        });

        $this->info("Reindexed {$indexedRecords} submission(s) ({$indexedEntries} blind-index entries, key_version={$keyVersion}).");

        return self::SUCCESS;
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
