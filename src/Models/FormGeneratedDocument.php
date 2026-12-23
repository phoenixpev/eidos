<?php

declare(strict_types=1);

namespace Eidos\Forms\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Generated PDF/DOCX document or signing completion certificate record.
 *
 * `schema_hash` references `form_schema_versions.schema_hash` for SchemaArchive pruning protection.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string|null $submission_id
 * @property string|null $envelope_id
 * @property string $template_key
 * @property string $kind
 * @property int $revision
 * @property string $format
 * @property string|null $disk
 * @property string|null $path
 * @property string $filename
 * @property string $mime
 * @property int|null $size_bytes
 * @property string|null $sha256
 * @property string|null $schema_hash
 * @property string $status
 * @property int $attempts
 * @property string|null $error
 * @property CarbonImmutable|null $generated_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read FormSubmission|null $submission
 * @property-read FormSigningEnvelope|null $envelope
 */
final class FormGeneratedDocument extends Model
{
    use HasUlids;

    public const string DEFAULT_TABLE = 'form_generated_documents';

    public const string KIND_TEMPLATE = 'template';

    public const string KIND_CERTIFICATE = 'certificate';

    public const string CERTIFICATE_TEMPLATE_KEY = '__certificate';

    public const string STATUS_PENDING = 'pending';

    public const string STATUS_GENERATING = 'generating';

    public const string STATUS_COMPLETED = 'completed';

    public const string STATUS_FAILED = 'failed';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'submission_id',
        'envelope_id',
        'template_key',
        'kind',
        'revision',
        'format',
        'disk',
        'path',
        'filename',
        'mime',
        'size_bytes',
        'sha256',
        'schema_hash',
        'status',
        'attempts',
        'error',
        'generated_at',
    ];

    /** @var list<string> */
    protected $hidden = [
        'disk',
        'path',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'kind' => self::KIND_TEMPLATE,
        'revision' => 1,
        'status' => self::STATUS_PENDING,
        'attempts' => 0,
    ];

    protected static function booted(): void
    {
        self::addGlobalScope('tenant', static function (Builder $builder): void {
            $container = IlluminateContainer::getInstance();
            $tenantContext = $container->bound(TenantContext::class)
                ? $container->make(TenantContext::class)
                : new TenantContext($container);

            $tenantId = $tenantContext->resolveNormalized(enforceStrict: false);
            $column = $builder->getModel()->qualifyColumn('tenant_id');

            if ($tenantId !== null) {
                $builder->where($column, $tenantId);

                return;
            }

            if ($tenantContext->isStrict()) {
                $builder->whereNull($column);
            }
        });
    }

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.documents.table', self::DEFAULT_TABLE);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : self::DEFAULT_TABLE;
    }

    public function getTable(): string
    {
        if (is_string($this->table) && $this->table !== '') {
            return $this->table;
        }

        return self::configuredTable();
    }

    /**
     * @return BelongsTo<FormSubmission, $this>
     */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(FormSubmission::class, 'submission_id');
    }

    /**
     * @return BelongsTo<FormSigningEnvelope, $this>
     */
    public function envelope(): BelongsTo
    {
        return $this->belongsTo(FormSigningEnvelope::class, 'envelope_id');
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED
            && is_string($this->disk) && $this->disk !== ''
            && is_string($this->path) && $this->path !== '';
    }

    /**
     * Serialize to the `GeneratedDocumentSummary` frontend contract shape.
     *
     * @return array{
     *     id: string,
     *     templateKey: string,
     *     label: string,
     *     revision: int,
     *     format: string,
     *     status: string,
     *     sizeBytes: int|null,
     *     generatedAt: string|null,
     *     downloadUrl: string|null,
     * }
     */
    public function toSummaryArray(?string $label = null, ?string $downloadUrl = null): array
    {
        return [
            'id' => $this->id,
            'templateKey' => $this->template_key,
            'label' => $label !== null && trim($label) !== '' ? trim($label) : $this->template_key,
            'revision' => $this->revision,
            'format' => $this->format,
            'status' => $this->status,
            'sizeBytes' => $this->size_bytes,
            'generatedAt' => $this->generated_at?->setTimezone('UTC')->toIso8601String(),
            'downloadUrl' => $downloadUrl,
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithoutTenantScope(Builder $query): Builder
    {
        return $query->withoutGlobalScope('tenant');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForTenant(Builder $query, int|string|null $tenantId): Builder
    {
        $normalized = TenantContext::normalize($tenantId);
        $column = $this->qualifyColumn('tenant_id');

        $query->withoutGlobalScope('tenant');

        return $normalized === null
            ? $query->whereNull($column)
            : $query->where($column, $normalized);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'size_bytes' => 'integer',
            'attempts' => 'integer',
            'generated_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
