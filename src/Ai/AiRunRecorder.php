<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai;

use Eidos\Forms\Events\DevTools\AiAssistedSubmissionRecorded;
use Eidos\Forms\Models\FormAiRun;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class AiRunRecorder
{
    public function __construct(
        private readonly ?ConfigRepository $config = null,
        private readonly ?EventDispatcher $events = null,
    ) {}

    /**
     * Record an AI run in `form_ai_runs` when logging is enabled and the table exists.
     * Returns the generated ULID `runId` (even if DB logging is disabled).
     *
     * @param  list<string>|null  $proposedPaths
     * @param  array<string, mixed>|null  $encryptedPayload  Stored ONLY when `ai.log.store_payloads` is true.
     */
    public function record(
        string $formKey,
        ?string $fieldPath,
        AiCapability $capability,
        string $driver,
        ?string $model,
        string $status,
        string $inputHash,
        int $latencyMs,
        ?string $tenantId = null,
        ?string $errorCode = null,
        ?int $inputChars = null,
        ?int $inputBytes = null,
        ?array $proposedPaths = null,
        ?float $confidenceAvg = null,
        ?Authenticatable $actor = null,
        ?array $encryptedPayload = null,
    ): string {
        $runId = (string) Str::ulid();

        if (! $this->isLoggingEnabled()) {
            return $runId;
        }

        $table = FormAiRun::configuredTable();
        if (! Schema::hasTable($table)) {
            return $runId;
        }

        $actorId = $actor?->getAuthIdentifier();
        $storePayloads = $this->config?->get('form-builder.ai.log.store_payloads', false) === true;

        $run = new FormAiRun;
        $run->id = $runId;
        $run->tenant_id = TenantContext::normalize($tenantId);
        $run->form_key = $formKey;
        $run->field_path = $fieldPath;
        $run->capability = $capability->value;
        $run->driver = $driver;
        $run->model = $model;
        $run->status = $status;
        $run->error_code = $errorCode;
        $run->input_hash = $inputHash;
        $run->input_chars = $inputChars;
        $run->input_bytes = $inputBytes;
        $run->proposed_paths = $proposedPaths;
        $run->confidence_avg = $confidenceAvg !== null ? round($confidenceAvg, 3) : null;
        $run->latency_ms = max(0, $latencyMs);
        $run->actor_type = $actor !== null ? $actor::class : null;
        $run->actor_id = is_int($actorId) || is_string($actorId) ? (string) $actorId : null;
        $run->payload = $storePayloads ? $encryptedPayload : null;
        $run->save();

        return $runId;
    }

    /**
     * Validate and link `_fb_meta.aiRuns` audit reports at submission time.
     * Unknown or foreign runIds are ignored and logged without affecting validation.
     *
     * @param  list<array{runId: string, appliedPaths: list<string>}>  $aiRuns
     * @return array{run_ids: list<string>, applied_paths: list<string>}
     */
    public function recordAppliedRuns(
        string $formKey,
        array $aiRuns,
        ?string $submissionId,
        ?string $tenantId = null,
        ?Authenticatable $actor = null,
    ): array {
        $acceptedRunIds = [];
        $acceptedPaths = [];

        if ($aiRuns === [] || ! $this->isLoggingEnabled()) {
            return ['run_ids' => [], 'applied_paths' => []];
        }

        $table = FormAiRun::configuredTable();
        if (! Schema::hasTable($table)) {
            return ['run_ids' => [], 'applied_paths' => []];
        }

        $normalizedTenant = TenantContext::normalize($tenantId);
        $actorType = $actor !== null ? $actor::class : null;
        $actorIdRaw = $actor?->getAuthIdentifier();
        $actorId = is_int($actorIdRaw) || is_string($actorIdRaw) ? (string) $actorIdRaw : null;

        foreach ($aiRuns as $entry) {
            $runId = $entry['runId'];
            $applied = array_values(array_unique(array_filter(
                $entry['appliedPaths'],
                static fn (string $p): bool => $p !== '',
            )));

            $query = FormAiRun::query()
                ->whereKey($runId)
                ->where('form_key', $formKey);

            if ($normalizedTenant === null) {
                $query->whereNull('tenant_id');
            } else {
                $query->where('tenant_id', $normalizedTenant);
            }

            if ($actorType !== null && $actorId !== null) {
                $query->where('actor_type', $actorType)
                    ->where('actor_id', $actorId);
            } else {
                $query->whereNull('actor_type')
                    ->whereNull('actor_id');
            }

            /** @var FormAiRun|null $run */
            $run = $query->first();
            if ($run === null) {
                Log::warning('Ignoring unknown or mismatched AI runId in _fb_meta.aiRuns.', [
                    'form_key' => $formKey,
                    'run_id' => $runId,
                ]);

                continue;
            }

            $run->applied_paths = $applied;
            if ($submissionId !== null && $submissionId !== '') {
                $run->submission_id = $submissionId;
            }
            $run->save();

            $acceptedRunIds[] = $run->id;
            foreach ($applied as $path) {
                if (! in_array($path, $acceptedPaths, true)) {
                    $acceptedPaths[] = $path;
                }
            }
        }

        if ($acceptedRunIds !== []) {
            $this->events?->dispatch(new AiAssistedSubmissionRecorded(
                submissionId: $submissionId,
                runIds: $acceptedRunIds,
                appliedPaths: $acceptedPaths,
                tenantId: $normalizedTenant,
            ));
        }

        return [
            'run_ids' => $acceptedRunIds,
            'applied_paths' => $acceptedPaths,
        ];
    }

    private function isLoggingEnabled(): bool
    {
        return $this->config?->get('form-builder.ai.enabled', false) === true
            && $this->config?->get('form-builder.ai.log.enabled', true) === true;
    }
}
