<?php

declare(strict_types=1);

namespace Eidos\Forms\Jobs;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Contracts\SubmissionExporterContract;
use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Events\Submissions\SubmissionExportCompleted;
use Eidos\Forms\Events\Submissions\SubmissionExportFailed;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormSubmissionExport;
use Eidos\Forms\Notifications\SubmissionExportReady;
use Eidos\Forms\Policies\FormSubmissionPolicy;
use Eidos\Forms\Submissions\SubmissionExporter;
use Eidos\Forms\Submissions\SubmissionQuery;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Throwable;

final class ExportSubmissionsJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public function __construct(
        public readonly string $exportId,
        public readonly ?string $tenantId = null,
        public int $tries = 3,
        public int $timeout = 300,
    ) {}

    public function handle(): void
    {
        $container = IlluminateContainer::getInstance();
        $export = $this->findExport();
        if ($export === null) {
            return;
        }

        $claimed = FormSubmissionExport::query()
            ->withoutGlobalScope('tenant')
            ->whereKey($export->id)
            ->whereIn('status', [FormSubmissionExport::STATUS_QUEUED, FormSubmissionExport::STATUS_FAILED])
            ->update([
                'status' => FormSubmissionExport::STATUS_RUNNING,
                'error' => null,
            ]);

        if ($claimed !== 1) {
            return;
        }

        $export->status = FormSubmissionExport::STATUS_RUNNING;
        $exportTenantId = $export->tenant_id;

        $registry = $container->bound(FormBuilderRegistry::class)
            ? $container->make(FormBuilderRegistry::class)
            : null;
        $previousResolver = $registry?->getTenantResolverCallback();
        $teardown = null;

        try {
            if ($registry !== null) {
                $registry->resolveTenantUsing(static fn (): ?string => $exportTenantId);
                $initializer = $registry->getJobTenantInitializer();
                if ($initializer !== null) {
                    $maybeTeardown = $initializer($exportTenantId);
                    if ($maybeTeardown instanceof Closure) {
                        $teardown = $maybeTeardown;
                    }
                }
            }

            $requester = $this->resolveRequester($export);
            $form = $registry !== null && $registry->hasForm($export->form_key)
                ? $registry->resolve($export->form_key)
                : null;

            $options = is_array($export->options) ? $export->options : [];
            $policy = $container->bound(FormSubmissionPolicy::class)
                ? $container->make(FormSubmissionPolicy::class)
                : new FormSubmissionPolicy(container: $container);

            if ($requester === null || ! $policy->export($requester, $export->form_key)) {
                $export->forceFill([
                    'status' => FormSubmissionExport::STATUS_FAILED,
                    'error' => 'Export requester is no longer authorized.',
                ])->save();

                if ($container->bound(Dispatcher::class)) {
                    $container->make(Dispatcher::class)->dispatch(new SubmissionExportFailed($export, 'unauthorized_requester'));
                }

                try {
                    if ($container->bound('log')) {
                        Log::warning('Submission export job aborted: requester is missing or unauthorized.', [
                            'export_id' => $export->id,
                            'form_key' => $export->form_key,
                        ]);
                    }
                } catch (Throwable) {
                    // Preserve abort outcome.
                }

                return;
            }

            $allowSensitive = $policy->exportSensitive($requester, $export->form_key);

            $query = $this->buildQuery($export, $form, $requester);
            $disk = $this->exportDisk($container);
            $directory = trim($this->exportDirectory($container), '/');
            $tenantSegment = TenantContext::pathSegment($exportTenantId) ?? '_global';
            $safeFormKey = preg_replace('/[^A-Za-z0-9._-]/', '_', $export->form_key) ?? 'form';
            $storagePath = "{$directory}/{$tenantSegment}/{$safeFormKey}/{$export->id}.{$export->format}";

            $exporter = $container->bound(SubmissionExporterContract::class)
                ? $container->make(SubmissionExporterContract::class)
                : new SubmissionExporter($container);

            $columns = $this->filterAuthorizedColumns($query, $export->columns);

            $result = $exporter->export(
                request: [
                    'format' => $export->format,
                    'disk' => $disk,
                    'path' => $storagePath,
                    'filename' => "{$safeFormKey}-{$export->id}.{$export->format}",
                    'repeaterStrategy' => isset($options['repeaterStrategy']) && is_string($options['repeaterStrategy'])
                        ? $options['repeaterStrategy']
                        : 'json',
                    'includeRedacted' => $allowSensitive && ($options['includeRedacted'] ?? false) === true,
                    'includeEncrypted' => $allowSensitive && ($options['includeEncrypted'] ?? false) === true,
                    'includeFileUrls' => $allowSensitive && ($options['includeFileUrls'] ?? false) === true,
                    'meta' => [
                        'viewer' => $requester,
                    ],
                ],
                rows: $query->toEloquent()->reorder('id')->lazyById(500),
                columns: $columns,
            );

            if ($exporter instanceof SubmissionExporter && $exporter->decryptionFailureCount() > 0) {
                try {
                    if ($container->bound('log')) {
                        Log::warning('Submission export completed with decryption failures.', [
                            'export_id' => $export->id,
                            'form_key' => $export->form_key,
                            'decryption_failure_count' => $exporter->decryptionFailureCount(),
                        ]);
                    }
                } catch (Throwable) {
                    // Never fail export completion on logging errors.
                }
            }

            $now = CarbonImmutable::now('UTC');
            $ttlMinutes = $this->readPositiveIntConfig($container, 'form-builder.export.download_ttl_minutes', 1440);
            $expiresAt = $now->addMinutes($ttlMinutes);

            $export->forceFill([
                'status' => FormSubmissionExport::STATUS_COMPLETED,
                'row_count' => $result['rowCount'],
                'byte_size' => $result['sizeBytes'],
                'disk' => $result['disk'],
                'path' => $result['path'],
                'error' => null,
                'completed_at' => $now,
                'expires_at' => $expiresAt,
            ])->save();

            if ($container->bound(Dispatcher::class)) {
                $container->make(Dispatcher::class)->dispatch(new SubmissionExportCompleted($export));
            }

            if ($requester !== null && method_exists($requester, 'notify')) {
                $downloadUrl = $this->buildDownloadUrl($export, $expiresAt, $container);
                $requester->notify(new SubmissionExportReady(
                    exportId: $export->id,
                    formKey: $export->form_key,
                    format: $export->format,
                    rowCount: $result['rowCount'],
                    byteSize: $result['sizeBytes'],
                    downloadUrl: $downloadUrl,
                    expiresAt: $expiresAt,
                ));
            }
        } catch (Throwable $exception) {
            $reason = $exception::class;
            $export->forceFill([
                'status' => FormSubmissionExport::STATUS_FAILED,
                'error' => 'Export generation failed.',
            ])->save();

            if ($container->bound(Dispatcher::class)) {
                $container->make(Dispatcher::class)->dispatch(new SubmissionExportFailed($export, $reason));
            }

            try {
                if ($container->bound('log')) {
                    Log::error('Submission export job failed.', [
                        'export_id' => $export->id,
                        'form_key' => $export->form_key,
                        'exception' => $reason,
                    ]);
                }
            } catch (Throwable) {
                // Never mask original exception with logging errors.
            }

            throw $exception;
        } finally {
            if ($teardown instanceof Closure) {
                try {
                    $teardown();
                } catch (Throwable) {
                    // Preserve primary outcome.
                }
            }

            $registry?->resolveTenantUsing($previousResolver);
        }
    }

    public function failed(Throwable $exception): void
    {
        $export = $this->findExport();
        if ($export === null) {
            return;
        }

        if ($export->status !== FormSubmissionExport::STATUS_COMPLETED && $export->status !== FormSubmissionExport::STATUS_EXPIRED) {
            $export->forceFill([
                'status' => FormSubmissionExport::STATUS_FAILED,
                'error' => 'Export generation failed.',
            ])->save();
        }

        $container = IlluminateContainer::getInstance();
        try {
            if ($container->bound('log')) {
                Log::error('Submission export job entered failed() handler.', [
                    'export_id' => $export->id,
                    'form_key' => $export->form_key,
                    'exception' => $exception::class,
                ]);
            }
        } catch (Throwable) {
            // Ignore logging failures in failed() hook.
        }
    }

    private function findExport(): ?FormSubmissionExport
    {
        $query = FormSubmissionExport::query()
            ->withoutGlobalScope('tenant')
            ->whereKey($this->exportId);

        $normalized = TenantContext::normalize($this->tenantId);
        if ($normalized === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $normalized);
        }

        $export = $query->first();

        return $export instanceof FormSubmissionExport ? $export : null;
    }

    private function resolveRequester(FormSubmissionExport $export): ?Authenticatable
    {
        $type = $export->requested_by_type;
        $id = $export->requested_by_id;

        if ($type === '' || $id === '' || ! class_exists($type) || ! is_subclass_of($type, Model::class)) {
            return null;
        }

        /** @var class-string<Model> $type */
        $model = $type::query()->find($id);

        return $model instanceof Authenticatable ? $model : null;
    }

    private function buildQuery(
        FormSubmissionExport $export,
        ?AbstractForm $form,
        ?Authenticatable $requester,
    ): SubmissionQuery {
        $query = new SubmissionQuery(
            formKey: $export->form_key,
            form: $form,
            tenantId: $export->tenant_id,
        );

        $filters = is_array($export->filters) ? $export->filters : [];

        if (isset($filters['status']) && is_array($filters['status'])) {
            $statuses = [];
            foreach ($filters['status'] as $status) {
                if (is_string($status) && trim($status) !== '') {
                    $statuses[] = trim($status);
                }
            }
            if ($statuses !== []) {
                $query = $query->status($statuses);
            }
        }

        $from = isset($filters['from']) && is_string($filters['from']) && trim($filters['from']) !== ''
            ? CarbonImmutable::parse($filters['from'])
            : null;
        $to = isset($filters['to']) && is_string($filters['to']) && trim($filters['to']) !== ''
            ? CarbonImmutable::parse($filters['to'])
            : null;
        if ($from !== null || $to !== null) {
            $query = $query->submittedBetween($from, $to);
        }

        if (isset($filters['q']) && is_string($filters['q']) && trim($filters['q']) !== '') {
            $query = $query->search($filters['q']);
        }

        if ($requester !== null) {
            $query = $query->authorizeFor($requester);
        }

        if (isset($filters['filter']) && is_array($filters['filter'])) {
            foreach ($filters['filter'] as $path => $spec) {
                if (! is_string($path) || ! is_array($spec) || ! isset($spec['op']) || ! is_string($spec['op'])) {
                    continue;
                }
                $operator = Operator::tryFrom($spec['op']);
                if ($operator === null) {
                    continue;
                }
                $query = $query->whereField($path, $operator, $spec['value'] ?? null);
            }
        }

        return $query;
    }

    /**
     * Re-filter persisted export columns against the requester's currently authorized columns.
     *
     * @return list<array{key: string, label: string, path?: string|null, redacted?: bool, encrypted?: bool}>
     */
    private function filterAuthorizedColumns(SubmissionQuery $query, mixed $rawColumns): array
    {
        if (! is_array($rawColumns) || $rawColumns === []) {
            return [];
        }

        $allowedByPath = [];
        foreach ($query->columns() as $col) {
            $allowedByPath[$col['path']] = $col;
        }

        $filtered = [];
        foreach ($rawColumns as $col) {
            if (! is_array($col)) {
                continue;
            }
            $path = isset($col['path']) && is_string($col['path']) && trim($col['path']) !== ''
                ? trim($col['path'])
                : (isset($col['key']) && is_string($col['key']) && trim($col['key']) !== '' ? trim($col['key']) : '');
            if ($path === '' || ! isset($allowedByPath[$path])) {
                continue;
            }

            $label = $allowedByPath[$path]['label']
                ?? (isset($col['label']) && is_string($col['label']) && trim($col['label']) !== ''
                    ? trim($col['label'])
                    : ucwords(str_replace(['_', '.'], ' ', $path)));

            $filtered[] = [
                'key' => $path,
                'label' => $label,
                'path' => $path,
            ];
        }

        return $filtered;
    }

    private function buildDownloadUrl(FormSubmissionExport $export, CarbonImmutable $expiresAt, IlluminateContainer $container): string
    {
        if ($container->bound('router') && $container->make('router')->has('form-builder.admin.inbox.exports.download')) {
            return URL::temporarySignedRoute('form-builder.admin.inbox.exports.download', $expiresAt, [
                'formKey' => $export->form_key,
                'export' => $export->id,
            ]);
        }

        return '';
    }

    private function exportDisk(IlluminateContainer $container): string
    {
        if (! $container->bound('config')) {
            return 'local';
        }

        $raw = $container->make('config')->get('form-builder.export.disk', 'local');

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : 'local';
    }

    private function exportDirectory(IlluminateContainer $container): string
    {
        if (! $container->bound('config')) {
            return 'form-builder/exports';
        }

        $raw = $container->make('config')->get('form-builder.export.directory', 'form-builder/exports');

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : 'form-builder/exports';
    }

    private function readPositiveIntConfig(IlluminateContainer $container, string $key, int $default): int
    {
        if (! $container->bound('config')) {
            return $default;
        }

        $raw = $container->make('config')->get($key, $default);

        return is_int($raw) && $raw >= 1 ? $raw : (is_numeric($raw) && (int) $raw >= 1 ? (int) $raw : $default);
    }
}
