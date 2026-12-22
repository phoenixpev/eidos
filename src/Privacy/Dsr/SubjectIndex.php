<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Dsr;

use Eidos\Forms\Privacy\Models\FormSubjectIndex;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Database\Eloquent\Collection;

/**
 * Read-only query helper over `form_subject_index` scoped by tenant and optional key versions.
 */
final class SubjectIndex
{
    /**
     * @param  list<array{type: string, hash: string}>  $hashes
     * @param  list<int>|null  $keyVersions
     * @return Collection<int, FormSubjectIndex>
     */
    public function findMatches(
        string $resource,
        array $hashes,
        int|string|null $tenantId = null,
        ?array $keyVersions = null,
        bool $allTenants = false,
    ): Collection {
        if ($hashes === []) {
            /** @var Collection<int, FormSubjectIndex> $empty */
            $empty = new Collection;

            return $empty;
        }

        $query = FormSubjectIndex::query()->where('resource', $resource);

        if (! $allTenants) {
            $normalizedTenant = TenantContext::normalize($tenantId);
            if ($normalizedTenant !== null) {
                $query->where('tenant_id', $normalizedTenant);
            } else {
                $query->whereNull('tenant_id');
            }
        }

        if ($keyVersions !== null && $keyVersions !== []) {
            $query->whereIn('key_version', $keyVersions);
        }

        $query->where(static function ($group) use ($hashes): void {
            foreach ($hashes as $entry) {
                $group->orWhere(static function ($pair) use ($entry): void {
                    $pair->where('identifier_type', $entry['type'])
                        ->where('identifier_hash', $entry['hash']);
                });
            }
        });

        /** @var Collection<int, FormSubjectIndex> $rows */
        $rows = $query->get();

        return $rows;
    }

    /**
     * @param  list<array{type: string, hash: string}>  $hashes
     * @return list<array{recordId: string, role: 'subject'|'mention', fieldPaths: list<string>}>
     */
    public function groupedByRecord(
        string $resource,
        array $hashes,
        int|string|null $tenantId = null,
        bool $allTenants = false,
    ): array {
        $rows = $this->findMatches($resource, $hashes, $tenantId, allTenants: $allTenants);
        /** @var array<string, array{recordId: string, role: 'subject'|'mention', fieldPaths: list<string>}> $grouped */
        $grouped = [];

        foreach ($rows as $row) {
            $recordId = $row->record_id;
            $role = $row->role === 'subject' ? 'subject' : 'mention';

            if (! isset($grouped[$recordId])) {
                $grouped[$recordId] = [
                    'recordId' => $recordId,
                    'role' => $role,
                    'fieldPaths' => [],
                ];
            } elseif ($role === 'subject') {
                // Subject match always supersedes mention match on the same record.
                $grouped[$recordId]['role'] = 'subject';
            }

            if ($row->field_path !== null && $row->field_path !== '' && ! in_array($row->field_path, $grouped[$recordId]['fieldPaths'], true)) {
                $grouped[$recordId]['fieldPaths'][] = $row->field_path;
            }
        }

        return array_values($grouped);
    }

    /**
     * @return list<array{type: string, hash: string}>
     */
    public function hashesForRecord(string $resource, string $recordId, int|string|null $tenantId = null): array
    {
        $query = FormSubjectIndex::query()
            ->where('resource', $resource)
            ->where('record_id', $recordId);

        $normalizedTenant = TenantContext::normalize($tenantId);
        if ($normalizedTenant !== null) {
            $query->where('tenant_id', $normalizedTenant);
        } else {
            $query->whereNull('tenant_id');
        }

        /** @var list<array{type: string, hash: string}> $hashes */
        $hashes = $query->get(['identifier_type', 'identifier_hash'])
            ->map(static fn (FormSubjectIndex $row): array => [
                'type' => $row->identifier_type,
                'hash' => $row->identifier_hash,
            ])
            ->values()
            ->all();

        return $hashes;
    }
}
