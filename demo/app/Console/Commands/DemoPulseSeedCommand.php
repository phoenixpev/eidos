<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Enums\TelemetryEventType;
use Eidos\Forms\Pulse\Recorders\PulseRecorderSupport;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DemoPulseSeedCommand extends Command
{
    private const string SESSION_PREFIX = 'demo-pulse-';

    protected $signature = 'demo:pulse-seed
        {--count=25 : Number of synthetic events per series (1-200)}
        {--form=kitchen-sink-form : Form key to seed}
        {--tenant= : Optional tenant identifier}
        {--fresh : Remove previously seeded demo-pulse telemetry rows first}';

    protected $description = 'Seed deterministic local telemetry rows and optional Laravel Pulse metrics for the Wave 4F demo.';

    public function handle(): int
    {
        $count = max(1, min(200, (int) $this->option('count')));
        $rawForm = $this->option('form');
        $formKey = is_string($rawForm) && trim($rawForm) !== '' ? trim($rawForm) : 'kitchen-sink-form';

        $rawTenant = $this->option('tenant');
        $tenantId = TenantContext::normalize(is_string($rawTenant) ? $rawTenant : null);

        $telemetryTable = $this->tableName('form-builder.telemetry.table', 'form_telemetry');
        $seededTelemetry = 0;

        if (Schema::hasTable($telemetryTable)) {
            if ((bool) $this->option('fresh')) {
                $deleteQuery = DB::table($telemetryTable)
                    ->where('form_key', $formKey)
                    ->where('session_hash', 'like', self::SESSION_PREFIX.'%');

                if ($tenantId === null) {
                    $deleteQuery->whereNull('tenant_id');
                } else {
                    $deleteQuery->where('tenant_id', $tenantId);
                }

                $deleteQuery->delete();
            }

            $now = CarbonImmutable::now('UTC');
            $rows = [];
            $fieldCandidates = ['email', 'full_name', 'seat_count', 'annual_budget'];
            $ruleCandidates = ['email', 'required', 'min', 'max'];

            for ($i = 0; $i < $count; $i++) {
                $sessionHash = self::SESSION_PREFIX.sprintf('%04d', $i + 1);
                $occurredAt = $now->subMinutes(($count - $i) * 7);
                $durationMs = 4500 + (($i * 370) % 12000);

                $rows[] = [
                    'id' => $this->deterministicUuid("{$formKey}:viewed:{$i}"),
                    'tenant_id' => $tenantId,
                    'form_key' => $formKey,
                    'form_version' => 1,
                    'event_type' => TelemetryEventType::FormViewed->value,
                    'step_name' => null,
                    'field_path' => null,
                    'rule_name' => null,
                    'duration_ms' => null,
                    'session_hash' => $sessionHash,
                    'occurred_at' => $occurredAt->toDateTimeString(),
                ];

                $rows[] = [
                    'id' => $this->deterministicUuid("{$formKey}:submitted:{$i}"),
                    'tenant_id' => $tenantId,
                    'form_key' => $formKey,
                    'form_version' => 1,
                    'event_type' => TelemetryEventType::FormSubmitted->value,
                    'step_name' => null,
                    'field_path' => null,
                    'rule_name' => null,
                    'duration_ms' => $durationMs,
                    'session_hash' => $sessionHash,
                    'occurred_at' => $occurredAt->addSeconds(30)->toDateTimeString(),
                ];

                if ($i % 3 === 0) {
                    $fieldIndex = $i % count($fieldCandidates);
                    $rows[] = [
                        'id' => $this->deterministicUuid("{$formKey}:validation:{$i}"),
                        'tenant_id' => $tenantId,
                        'form_key' => $formKey,
                        'form_version' => 1,
                        'event_type' => TelemetryEventType::ValidationFailed->value,
                        'step_name' => 'step_1',
                        'field_path' => $fieldCandidates[$fieldIndex],
                        'rule_name' => $ruleCandidates[$fieldIndex],
                        'duration_ms' => null,
                        'session_hash' => $sessionHash,
                        'occurred_at' => $occurredAt->addSeconds(15)->toDateTimeString(),
                    ];
                }
            }

            foreach (array_chunk($rows, 100) as $chunk) {
                DB::table($telemetryTable)->insertOrIgnore($chunk);
            }

            $seededTelemetry = count($rows);
            $this->info("Seeded {$seededTelemetry} synthetic telemetry rows in [{$telemetryTable}] for [{$formKey}].");
        } else {
            $this->warn("Telemetry table [{$telemetryTable}] is missing; run demo migrations to populate telemetry.");
        }

        if (PulseRecorderSupport::isPulseAvailable() && Schema::hasTable('pulse_entries')) {
            $pulseCount = min(50, $count);
            for ($i = 0; $i < $pulseCount; $i++) {
                $durationMs = 120 + (($i * 45) % 680);
                PulseRecorderSupport::record(
                    type: 'form_builder_provider',
                    key: PulseRecorderSupport::buildKey(['TagOptionsProvider', "{$formKey}.tags"]),
                    value: $durationMs,
                    aggregates: $durationMs >= 300 ? ['avg', 'max', 'count'] : ['count'],
                );

                PulseRecorderSupport::record(
                    type: 'form_builder_submission',
                    key: PulseRecorderSupport::buildKey([$formKey]),
                    value: 1500 + (($i * 210) % 4200),
                    aggregates: ['count', 'avg', 'max'],
                );

                if ($i % 4 === 0) {
                    PulseRecorderSupport::record(
                        type: 'form_builder_validation',
                        key: PulseRecorderSupport::buildKey([$formKey, 'email', 'Email']),
                        aggregates: ['count'],
                    );
                }

                PulseRecorderSupport::record(
                    type: 'form_builder_bot',
                    key: PulseRecorderSupport::buildKey(['honeypot', 'submit', $i % 10 === 0 ? 'block' : 'allow']),
                    aggregates: ['count'],
                );
            }

            $this->info("Recorded {$pulseCount} synthetic series via Laravel Pulse recorders.");
        } else {
            $this->line('Optional laravel/pulse package/tables not detected; skipped Pulse recorder dispatch.');
        }

        return self::SUCCESS;
    }

    private function deterministicUuid(string $seed): string
    {
        $hex = substr(hash('sha256', $seed), 0, 32);

        return sprintf(
            '%s-%s-4%s-a%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 13, 3),
            substr($hex, 17, 3),
            substr($hex, 20, 12),
        );
    }

    private function tableName(string $configKey, string $default): string
    {
        $value = config($configKey, $default);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }
}
