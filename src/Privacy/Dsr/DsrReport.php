<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Dsr;

use Carbon\CarbonImmutable;

final readonly class DsrReport
{
    /**
     * @param  list<ErasurePlanItem>  $items
     * @param  list<array{endpointKey: string, driver: string, deliveries: int, lastDeliveredAt: string}>  $recipients
     * @param  list<string>  $excludedRecordIds
     */
    public function __construct(
        public string $hash,
        public CarbonImmutable $generatedAt,
        public array $items,
        public array $recipients = [],
        public bool $scan = false,
        public array $excludedRecordIds = [],
    ) {}

    /**
     * Compute a deterministic SHA-256 hash over the sorted plan items and recipients
     * so unchanged data produces the exact same confirmation hash.
     *
     * @param  list<ErasurePlanItem>  $items
     * @param  list<array{endpointKey: string, driver: string, deliveries: int, lastDeliveredAt: string}>  $recipients
     */
    public static function computeHash(array $items, array $recipients = []): string
    {
        $normalizedItems = array_map(
            static fn (ErasurePlanItem $item): array => $item->toArray(),
            $items,
        );

        usort($normalizedItems, static function (array $a, array $b): int {
            $cmp = strcmp((string) $a['resource'], (string) $b['resource']);
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = strcmp((string) $a['record_id'], (string) $b['record_id']);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp((string) $a['action'], (string) $b['action']);
        });

        usort($recipients, static function (array $a, array $b): int {
            $cmp = strcmp($a['endpointKey'], $b['endpointKey']);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp($a['driver'], $b['driver']);
        });

        return hash('sha256', json_encode([
            'items' => $normalizedItems,
            'recipients' => $recipients,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<array{
     *     resource: string,
     *     subjectRecords: int,
     *     mentions: int,
     *     action: string,
     *     files: int,
     *     fileBytes: int,
     *     withheld: int,
     * }>
     */
    public function summaryRows(): array
    {
        /** @var array<string, array{resource: string, subjectRecords: int, mentions: int, actions: array<string, true>, files: int, fileBytes: int, withheld: int}> $byResource */
        $byResource = [];

        foreach ($this->items as $item) {
            if (! isset($byResource[$item->resource])) {
                $byResource[$item->resource] = [
                    'resource' => $item->resource,
                    'subjectRecords' => 0,
                    'mentions' => 0,
                    'actions' => [],
                    'files' => 0,
                    'fileBytes' => 0,
                    'withheld' => 0,
                ];
            }

            if ($item->role === 'mention') {
                $byResource[$item->resource]['mentions']++;
            } else {
                $byResource[$item->resource]['subjectRecords']++;
            }

            if ($item->action === 'withheld') {
                $byResource[$item->resource]['withheld']++;
            } else {
                $byResource[$item->resource]['actions'][$item->action] = true;
            }

            $byResource[$item->resource]['files'] += $item->fileCount;
            $byResource[$item->resource]['fileBytes'] += $item->fileBytes;
        }

        $rows = [];
        foreach ($byResource as $row) {
            $actionKeys = array_keys($row['actions']);
            $action = count($actionKeys) === 1
                ? $actionKeys[0]
                : (count($actionKeys) > 1 ? 'mixed' : 'withheld');

            $rows[] = [
                'resource' => $row['resource'],
                'subjectRecords' => $row['subjectRecords'],
                'mentions' => $row['mentions'],
                'action' => $action,
                'files' => $row['files'],
                'fileBytes' => $row['fileBytes'],
                'withheld' => $row['withheld'],
            ];
        }

        return $rows;
    }

    /**
     * @return list<array{resource: string, count: int, reason: 'legal_hold', holdIds: list<string>}>
     */
    public function withheldSummary(): array
    {
        /** @var array<string, array{resource: string, count: int, holdIds: array<string, true>}> $grouped */
        $grouped = [];

        foreach ($this->items as $item) {
            if ($item->action !== 'withheld') {
                continue;
            }

            if (! isset($grouped[$item->resource])) {
                $grouped[$item->resource] = [
                    'resource' => $item->resource,
                    'count' => 0,
                    'holdIds' => [],
                ];
            }

            $grouped[$item->resource]['count']++;
            foreach ($item->holdIds as $holdId) {
                $grouped[$item->resource]['holdIds'][$holdId] = true;
            }
        }

        $summary = [];
        foreach ($grouped as $entry) {
            $holdIds = array_keys($entry['holdIds']);
            sort($holdIds);
            $summary[] = [
                'resource' => $entry['resource'],
                'count' => $entry['count'],
                'reason' => 'legal_hold',
                'holdIds' => array_values($holdIds),
            ];
        }

        return $summary;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'hash' => $this->hash,
            'generatedAt' => $this->generatedAt->toIso8601String(),
            'rows' => $this->summaryRows(),
            'items' => array_map(
                static fn (ErasurePlanItem $item): array => $item->toArray(),
                $this->items,
            ),
            'recipients' => $this->recipients,
            'withheld' => $this->withheldSummary(),
            'scan' => $this->scan,
            'excluded_record_ids' => $this->excludedRecordIds,
        ];
    }
}
