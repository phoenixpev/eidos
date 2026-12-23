<?php

declare(strict_types=1);

namespace Eidos\Forms\Submissions;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Exceptions\UnauthorizedFieldActionException;
use Eidos\Forms\Exceptions\UnknownInboxFieldException;
use Eidos\Forms\Exceptions\UnsupportedInboxOperatorException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class SubmissionQuery
{
    /** @var list<Operator> */
    private const ALLOWED_OPERATORS = [
        Operator::Equals,
        Operator::NotEquals,
        Operator::In,
        Operator::NotIn,
        Operator::Gt,
        Operator::Gte,
        Operator::Lt,
        Operator::Lte,
        Operator::Filled,
        Operator::Empty,
        Operator::Contains,
        Operator::StartsWith,
        Operator::EndsWith,
    ];

    /** @var list<string> */
    private const FIXED_SORT_COLUMNS = [
        'submitted_at',
        'reference',
        'status',
        'stage_due_at',
    ];

    /** @var list<string> */
    private const FORBIDDEN_PATH_SEGMENTS = ['__proto__', 'constructor', 'prototype'];

    private const SAFE_PATH_PATTERN = '/\A[A-Za-z0-9_][A-Za-z0-9_.-]{0,190}\z/';

    private const PG_CONFIG_PATTERN = '/\A[a-z][a-z0-9_]{0,62}\z/';

    private readonly ?string $tenantId;

    private readonly SubmissionIndexer $indexer;

    /** @var list<string>|null */
    private ?array $statuses = null;

    /** @var list<string>|null */
    private ?array $processingStatuses = ['completed'];

    private bool $processingStatusExplicit = false;

    private ?CarbonImmutable $submittedFrom = null;

    private ?CarbonImmutable $submittedTo = null;

    /** @var list<array{path: string, operator: Operator, value: mixed}> */
    private array $fieldFilters = [];

    private ?string $searchTerm = null;

    private ?string $submitterType = null;

    private ?string $submitterId = null;

    private ?string $assignedStage = null;

    private bool $onlyOverdue = false;

    private string $sortColumn = 'submitted_at';

    /** @var 'asc'|'desc' */
    private string $sortDirection = 'desc';

    private bool $hasViewer = false;

    private ?Authenticatable $viewer = null;

    private bool $includeTransient = false;

    /**
     * @var array{
     *     filterable: array<string, FieldContract>,
     *     searchable: array<string, FieldContract>,
     *     columns: list<array{path: string, label: string|null, order: int, field: FieldContract}>,
     *     fieldAncestors: array<string, list<object>>,
     * }|null
     */
    private ?array $cachedMetadata = null;

    public function __construct(
        private readonly string $formKey,
        private readonly ?AbstractForm $form = null,
        int|string|null $tenantId = null,
        ?SubmissionIndexer $indexer = null,
    ) {
        $this->tenantId = TenantContext::normalize($tenantId);
        $this->indexer = $indexer ?? new SubmissionIndexer;
    }

    /**
     * @param  string|list<string>  $statuses
     */
    public function status(string|array $statuses): self
    {
        $clone = clone $this;
        $list = is_string($statuses) ? [$statuses] : $statuses;
        $normalized = [];

        foreach ($list as $status) {
            $trimmed = trim($status);
            if ($trimmed !== '' && ! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        $clone->statuses = $normalized;

        return $clone;
    }

    /**
     * Filter by pipeline processing status. Defaults to `['completed']`; pass `null` to include all statuses.
     *
     * @param  string|list<string>|null  $statuses
     */
    public function processingStatus(string|array|null $statuses): self
    {
        $clone = clone $this;
        $clone->processingStatusExplicit = true;

        if ($statuses === null) {
            $clone->processingStatuses = null;

            return $clone;
        }

        $list = is_string($statuses) ? [$statuses] : $statuses;
        $normalized = [];

        foreach ($list as $status) {
            $trimmed = trim($status);
            if ($trimmed !== '' && ! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        $clone->processingStatuses = $normalized;

        return $clone;
    }

    public function submittedBetween(?DateTimeInterface $from = null, ?DateTimeInterface $to = null): self
    {
        $clone = clone $this;
        $clone->submittedFrom = $from !== null ? CarbonImmutable::instance($from)->setTimezone('UTC') : null;
        $clone->submittedTo = $to !== null ? CarbonImmutable::instance($to)->setTimezone('UTC') : null;

        return $clone;
    }

    /**
     * Filter against a field explicitly marked `filterableInInbox()` or `inboxColumn()`.
     *
     * @throws UnknownInboxFieldException
     * @throws UnsupportedInboxOperatorException
     * @throws UnauthorizedFieldActionException
     */
    public function whereField(string $path, Operator $operator, mixed $value = null): self
    {
        $normalizedPath = $this->assertSafePath($path);

        if (! in_array($operator, self::ALLOWED_OPERATORS, true)) {
            throw UnsupportedInboxOperatorException::forOperator($operator->value);
        }

        $metadata = $this->metadata();
        if (! array_key_exists($normalizedPath, $metadata['filterable'])) {
            throw UnknownInboxFieldException::forField($normalizedPath);
        }

        if ($this->hasViewer) {
            $this->assertViewerCanSeeField($normalizedPath, $metadata);
        }

        if (in_array($operator, [Operator::In, Operator::NotIn], true) && ! is_array($value)) {
            throw new InvalidArgumentException("Operator [{$operator->value}] requires an array value.");
        }

        if (
            in_array($operator, [Operator::Contains, Operator::StartsWith, Operator::EndsWith], true)
            && ! is_scalar($value)
        ) {
            throw new InvalidArgumentException("Operator [{$operator->value}] requires a scalar value.");
        }

        $clone = clone $this;
        $clone->fieldFilters[] = [
            'path' => $normalizedPath,
            'operator' => $operator,
            'value' => $value,
        ];

        return $clone;
    }

    public function search(string $term): self
    {
        $clone = clone $this;
        $trimmed = trim($term);
        $clone->searchTerm = $trimmed !== '' ? $trimmed : null;

        return $clone;
    }

    public function submittedBy(Model|Authenticatable $user): self
    {
        $clone = clone $this;
        if ($user instanceof Model) {
            $clone->submitterType = $user->getMorphClass();
            $key = $user->getKey();
            $clone->submitterId = is_int($key) || is_string($key) ? (string) $key : '';
        } else {
            $clone->submitterType = $user::class;
            $identifier = $user->getAuthIdentifier();
            $clone->submitterId = is_int($identifier) || is_string($identifier) ? (string) $identifier : '';
        }

        return $clone;
    }

    public function assignedTo(string $stage): self
    {
        $clone = clone $this;
        $trimmed = trim($stage);
        $clone->assignedStage = $trimmed !== '' ? $trimmed : null;

        return $clone;
    }

    public function overdue(bool $onlyOverdue = true): self
    {
        $clone = clone $this;
        $clone->onlyOverdue = $onlyOverdue;

        return $clone;
    }

    /**
     * @throws UnknownInboxFieldException
     * @throws UnauthorizedFieldActionException
     */
    public function sortBy(string $column, string $direction = 'desc'): self
    {
        $normalizedDirection = strtolower(trim($direction));
        if ($normalizedDirection !== 'asc' && $normalizedDirection !== 'desc') {
            throw new InvalidArgumentException("Invalid sort direction [{$direction}]. Expected 'asc' or 'desc'.");
        }

        $normalizedColumn = trim($column);
        if (! in_array($normalizedColumn, self::FIXED_SORT_COLUMNS, true)) {
            $normalizedColumn = $this->assertSafePath($normalizedColumn);
            $metadata = $this->metadata();

            if (! $this->isInboxColumnPath($normalizedColumn, $metadata)) {
                throw UnknownInboxFieldException::forField($normalizedColumn);
            }

            if ($this->hasViewer) {
                $this->assertViewerCanSeeField($normalizedColumn, $metadata);
            }
        }

        $clone = clone $this;
        $clone->sortColumn = $normalizedColumn;
        $clone->sortDirection = $normalizedDirection;

        return $clone;
    }

    /**
     * Enforce `canSee` authorization on all filtered and sorted inbox fields for `$viewer`.
     *
     * @throws UnauthorizedFieldActionException
     */
    public function authorizeFor(?Authenticatable $viewer): self
    {
        $clone = clone $this;
        $clone->hasViewer = true;
        $clone->viewer = $viewer;

        $metadata = $clone->metadata();
        $clone->assertAuthorizedQuery($metadata);

        return $clone;
    }

    public function withTransient(bool $include = true): self
    {
        $clone = clone $this;
        $clone->includeTransient = $include;

        return $clone;
    }

    /**
     * Return inbox column descriptors pruned by viewer `canSee` rules when `authorizeFor()` is active.
     *
     * @return list<array{path: string, label: string|null, order: int}>
     */
    public function columns(): array
    {
        $metadata = $this->metadata();
        $columns = [];

        foreach ($metadata['columns'] as $column) {
            if ($this->hasViewer && ! $this->viewerCanSeeField($column['path'], $metadata)) {
                continue;
            }

            $columns[] = [
                'path' => $column['path'],
                'label' => $column['label'],
                'order' => $column['order'],
            ];
        }

        return $columns;
    }

    /**
     * @return LengthAwarePaginator<int, FormSubmission>
     */
    public function paginate(int $perPage = 25, string $pageName = 'page', ?int $page = null): LengthAwarePaginator
    {
        return $this->toEloquent()->paginate(max(1, $perPage), ['*'], $pageName, $page);
    }

    /**
     * @return Collection<int, FormSubmission>
     */
    public function get(): Collection
    {
        return $this->toEloquent()->get();
    }

    public function findByReference(string $reference): ?FormSubmission
    {
        $normalized = trim($reference);
        if ($normalized === '') {
            return null;
        }

        $model = new FormSubmission;
        $column = $model->qualifyColumn('reference');
        $upper = strtoupper($normalized);
        $candidates = $upper === $normalized ? [$normalized] : [$normalized, $upper];

        // Exact match first (supports lowercase/mixed-case custom references and hits the unique index),
        // falling back to uppercase for default RandomReferenceGenerator references queried in lowercase.
        foreach ($candidates as $candidate) {
            $builder = $this->baseScopedBuilder($model);

            if ($this->processingStatusExplicit) {
                $this->applyProcessingStatuses($builder, $model);
            }

            $submission = $builder
                ->where($column, $candidate)
                ->first();

            if ($submission !== null) {
                return $submission;
            }
        }

        return null;
    }

    public function find(string $id): ?FormSubmission
    {
        $trimmed = trim($id);
        if ($trimmed === '') {
            return null;
        }

        $model = new FormSubmission;
        $builder = $this->baseScopedBuilder($model);

        if ($this->processingStatusExplicit) {
            $this->applyProcessingStatuses($builder, $model);
        }

        return $builder
            ->where($model->qualifyColumn('id'), $trimmed)
            ->first();
    }

    /**
     * @return Builder<FormSubmission>
     */
    public function toEloquent(): Builder
    {
        $model = new FormSubmission;
        $builder = $this->baseScopedBuilder($model);

        if ($this->hasViewer) {
            $this->assertAuthorizedQuery($this->metadata());
        }

        if ($this->statuses !== null) {
            if ($this->statuses === []) {
                $builder->whereRaw('1 = 0');
            } else {
                $builder->whereIn($model->qualifyColumn('status'), $this->statuses);
            }
        }

        $this->applyProcessingStatuses($builder, $model);

        if ($this->submittedFrom !== null) {
            $builder->where($model->qualifyColumn('submitted_at'), '>=', $this->submittedFrom->toDateTimeString());
        }

        if ($this->submittedTo !== null) {
            $builder->where($model->qualifyColumn('submitted_at'), '<=', $this->submittedTo->toDateTimeString());
        }

        if ($this->submitterType !== null && $this->submitterId !== null) {
            $builder
                ->where($model->qualifyColumn('submitter_type'), $this->submitterType)
                ->where($model->qualifyColumn('submitter_id'), $this->submitterId);
        }

        if ($this->assignedStage !== null) {
            $builder->where($model->qualifyColumn('workflow_stage'), $this->assignedStage);
        }

        if ($this->onlyOverdue) {
            $builder
                ->whereNull($model->qualifyColumn('closed_at'))
                ->whereNotNull($model->qualifyColumn('stage_due_at'))
                ->where($model->qualifyColumn('stage_due_at'), '<', CarbonImmutable::now('UTC')->toDateTimeString());
        }

        $driver = $model->getConnection()->getDriverName();

        foreach ($this->fieldFilters as $filter) {
            $this->applyFieldFilter($builder, $model, $driver, $filter['path'], $filter['operator'], $filter['value']);
        }

        if ($this->searchTerm !== null) {
            $this->applySearch($builder, $model, $driver, $this->searchTerm);
        }

        if (in_array($this->sortColumn, self::FIXED_SORT_COLUMNS, true)) {
            $builder->orderBy($model->qualifyColumn($this->sortColumn), $this->sortDirection);
        } else {
            [$expr, $bindings] = $this->jsonTextExpression($builder, $model, $driver, $this->sortColumn);
            $builder->orderByRaw("{$expr} {$this->sortDirection}", $bindings);
        }

        $builder->orderBy($model->qualifyColumn('id'), $this->sortDirection);

        return $builder;
    }

    /**
     * @return Builder<FormSubmission>
     */
    private function baseScopedBuilder(FormSubmission $model): Builder
    {
        /** @var Builder<FormSubmission> $builder */
        $builder = FormSubmission::query()->withoutGlobalScope('tenant');

        if ($this->includeTransient) {
            $builder->withoutGlobalScope('non_transient');
        }

        $tenantColumn = $model->qualifyColumn('tenant_id');
        if ($this->tenantId === null) {
            $builder->whereNull($tenantColumn);
        } else {
            $builder->where($tenantColumn, $this->tenantId);
        }

        $builder->where($model->qualifyColumn('form_key'), $this->formKey);

        return $builder;
    }

    /**
     * @param  Builder<FormSubmission>  $builder
     */
    private function applyProcessingStatuses(Builder $builder, FormSubmission $model): void
    {
        if ($this->processingStatuses === null) {
            return;
        }

        if ($this->processingStatuses === []) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder->whereIn($model->qualifyColumn('processing_status'), $this->processingStatuses);
    }

    /**
     * @param  Builder<FormSubmission>  $builder
     */
    private function applyFieldFilter(
        Builder $builder,
        FormSubmission $model,
        string $driver,
        string $path,
        Operator $operator,
        mixed $value,
    ): void {
        [$textExpr, $textBindings] = $this->jsonTextExpression($builder, $model, $driver, $path);

        switch ($operator) {
            case Operator::Equals:
                if ($value === null) {
                    $builder->whereRaw("{$textExpr} IS NULL", $textBindings);

                    return;
                }

                $builder->whereRaw("{$textExpr} = ?", [...$textBindings, $this->normalizeFilterScalar($value, $driver)]);

                return;

            case Operator::NotEquals:
                if ($value === null) {
                    $builder->whereRaw("{$textExpr} IS NOT NULL", $textBindings);

                    return;
                }

                $builder->whereRaw(
                    "({$textExpr} IS NULL OR {$textExpr} <> ?)",
                    [...$textBindings, ...$textBindings, $this->normalizeFilterScalar($value, $driver)],
                );

                return;

            case Operator::In:
            case Operator::NotIn:
                if (! is_array($value)) {
                    throw new InvalidArgumentException("Operator [{$operator->value}] requires an array value.");
                }

                $items = array_values($value);
                if ($items === []) {
                    if ($operator === Operator::In) {
                        $builder->whereRaw('1 = 0');
                    }

                    return;
                }

                $hasNull = false;
                $nonNull = [];
                foreach ($items as $item) {
                    if ($item === null) {
                        $hasNull = true;
                    } else {
                        $nonNull[] = $this->normalizeFilterScalar($item, $driver);
                    }
                }

                if ($operator === Operator::In) {
                    $clauses = [];
                    $bindings = [];

                    if ($nonNull !== []) {
                        $placeholders = implode(', ', array_fill(0, count($nonNull), '?'));
                        $clauses[] = "{$textExpr} IN ({$placeholders})";
                        array_push($bindings, ...$textBindings, ...$nonNull);
                    }

                    if ($hasNull) {
                        $clauses[] = "{$textExpr} IS NULL";
                        array_push($bindings, ...$textBindings);
                    }

                    $builder->whereRaw('('.implode(' OR ', $clauses).')', $bindings);

                    return;
                }

                if ($hasNull && $nonNull === []) {
                    $builder->whereRaw("{$textExpr} IS NOT NULL", $textBindings);

                    return;
                }

                $clauses = [];
                $bindings = [];

                if (! $hasNull) {
                    $clauses[] = "{$textExpr} IS NULL";
                    array_push($bindings, ...$textBindings);
                }

                $placeholders = implode(', ', array_fill(0, count($nonNull), '?'));
                $clauses[] = "{$textExpr} NOT IN ({$placeholders})";
                array_push($bindings, ...$textBindings, ...$nonNull);

                $operatorJoin = $hasNull ? ' AND ' : ' OR ';
                $builder->whereRaw('('.implode($operatorJoin, $clauses).')', $bindings);

                return;

            case Operator::Gt:
            case Operator::Gte:
            case Operator::Lt:
            case Operator::Lte:
                $sqlOp = match ($operator) {
                    Operator::Gt => '>',
                    Operator::Gte => '>=',
                    Operator::Lt => '<',
                    Operator::Lte => '<=',
                };

                if (is_int($value) || is_float($value)) {
                    [$numExpr, $numBindings] = $this->jsonNumericExpression($builder, $model, $driver, $path);
                    $builder->whereRaw("{$numExpr} {$sqlOp} ?", [...$numBindings, $value]);

                    return;
                }

                $builder->whereRaw("{$textExpr} {$sqlOp} ?", [...$textBindings, $this->normalizeFilterScalar($value, $driver)]);

                return;

            case Operator::Filled:
                $builder->whereRaw("({$textExpr} IS NOT NULL AND {$textExpr} <> '')", [...$textBindings, ...$textBindings]);

                return;

            case Operator::Empty:
                $builder->whereRaw("({$textExpr} IS NULL OR {$textExpr} = '')", [...$textBindings, ...$textBindings]);

                return;

            case Operator::Contains:
            case Operator::StartsWith:
            case Operator::EndsWith:
                $needle = is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? (string) $value : '');
                $isPgsql = $driver === 'pgsql';
                $escaped = $isPgsql
                    ? strtr($needle, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_'])
                    : strtr(Str::lower($needle), ['!' => '!!', '%' => '!%', '_' => '!_']);

                $pattern = match ($operator) {
                    Operator::Contains => '%'.$escaped.'%',
                    Operator::StartsWith => $escaped.'%',
                    Operator::EndsWith => '%'.$escaped,
                };

                if ($isPgsql) {
                    $builder->whereRaw("{$textExpr} ILIKE ?", [...$textBindings, $pattern]);

                    return;
                }

                $builder->whereRaw("LOWER({$textExpr}) LIKE ? ESCAPE '!'", [...$textBindings, $pattern]);

                return;

            default:
                throw UnsupportedInboxOperatorException::forOperator($operator->value);
        }
    }

    /**
     * @param  Builder<FormSubmission>  $builder
     */
    private function applySearch(Builder $builder, FormSubmission $model, string $driver, string $term): void
    {
        $grammar = $builder->getQuery()->getGrammar();
        $wrappedColumn = $grammar->wrap($model->qualifyColumn('search_text'));

        if ($driver === 'mysql' || $driver === 'mariadb') {
            $builder->whereRaw("MATCH({$wrappedColumn}) AGAINST(? IN NATURAL LANGUAGE MODE)", [$term]);

            return;
        }

        if ($driver === 'pgsql') {
            $pgConfig = $this->resolvePostgresSearchConfig();
            $builder->whereRaw(
                "to_tsvector('{$pgConfig}', {$wrappedColumn}) @@ plainto_tsquery('{$pgConfig}', ?)",
                [$term],
            );

            return;
        }

        $pattern = '%'.strtr(Str::lower($term), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $builder->whereRaw("LOWER({$wrappedColumn}) LIKE ? ESCAPE '!'", [$pattern]);
    }

    /**
     * @param  Builder<FormSubmission>  $builder
     * @return array{0: string, 1: list<string>}
     */
    private function jsonTextExpression(Builder $builder, FormSubmission $model, string $driver, string $path): array
    {
        $wrappedColumn = $builder->getQuery()->getGrammar()->wrap($model->qualifyColumn('index_data'));
        if ($driver === 'pgsql') {
            return ["({$wrappedColumn}->>?)", [$path]];
        }

        $jsonPath = '$."'.str_replace(['\\', '"'], ['\\\\', '\\"'], $path).'"';
        if ($driver === 'sqlite') {
            return ["json_extract({$wrappedColumn}, ?)", [$jsonPath]];
        }

        return [
            "CASE WHEN JSON_TYPE(JSON_EXTRACT({$wrappedColumn}, ?)) = 'NULL' THEN NULL ELSE JSON_UNQUOTE(JSON_EXTRACT({$wrappedColumn}, ?)) END",
            [$jsonPath, $jsonPath],
        ];
    }

    /**
     * @param  Builder<FormSubmission>  $builder
     * @return array{0: string, 1: list<string>}
     */
    private function jsonNumericExpression(Builder $builder, FormSubmission $model, string $driver, string $path): array
    {
        $wrappedColumn = $builder->getQuery()->getGrammar()->wrap($model->qualifyColumn('index_data'));
        if ($driver === 'pgsql') {
            return [
                "CASE WHEN ({$wrappedColumn}->>?) ~ '^-?[0-9]+(\\.[0-9]+)?$' THEN ({$wrappedColumn}->>?)::numeric ELSE NULL END",
                [$path, $path],
            ];
        }

        $jsonPath = '$."'.str_replace(['\\', '"'], ['\\\\', '\\"'], $path).'"';
        if ($driver === 'sqlite') {
            return [
                "CASE WHEN json_type({$wrappedColumn}, ?) IN ('integer', 'real') THEN CAST(json_extract({$wrappedColumn}, ?) AS REAL) ELSE NULL END",
                [$jsonPath, $jsonPath],
            ];
        }

        return [
            "CASE WHEN JSON_TYPE(JSON_EXTRACT({$wrappedColumn}, ?)) IN ('INTEGER', 'DOUBLE', 'DECIMAL') THEN CAST(JSON_UNQUOTE(JSON_EXTRACT({$wrappedColumn}, ?)) AS DECIMAL(20, 6)) ELSE NULL END",
            [$jsonPath, $jsonPath],
        ];
    }

    private function normalizeFilterScalar(mixed $value, string $driver): int|float|string
    {
        if (is_bool($value)) {
            return $driver === 'sqlite' ? ($value ? 1 : 0) : ($value ? 'true' : 'false');
        }

        if (is_int($value) || is_float($value)) {
            return $driver === 'sqlite' ? $value : (string) $value;
        }

        if (is_string($value)) {
            return $value;
        }

        throw new InvalidArgumentException('Filter value must be a scalar or null.');
    }

    private function resolvePostgresSearchConfig(): string
    {
        $container = IlluminateContainer::getInstance();
        $configured = $container->bound('config')
            ? $container->make('config')->get('form-builder.submissions.search.postgres_config', 'simple')
            : 'simple';

        $configName = is_string($configured) ? trim($configured) : 'simple';
        if ($configName === '' || preg_match(self::PG_CONFIG_PATTERN, $configName) !== 1) {
            throw new InvalidArgumentException(
                "Invalid PostgreSQL text search config [{$configName}]. Expected lowercase identifier characters only.",
            );
        }

        return $configName;
    }

    /**
     * @return array{
     *     filterable: array<string, FieldContract>,
     *     searchable: array<string, FieldContract>,
     *     columns: list<array{path: string, label: string|null, order: int, field: FieldContract}>,
     *     fieldAncestors: array<string, list<object>>,
     * }
     */
    private function metadata(): array
    {
        if ($this->cachedMetadata !== null) {
            return $this->cachedMetadata;
        }

        if ($this->form === null) {
            $this->cachedMetadata = [
                'filterable' => [],
                'searchable' => [],
                'columns' => [],
                'fieldAncestors' => [],
            ];

            return $this->cachedMetadata;
        }

        $this->cachedMetadata = $this->indexer->extractMetadata($this->form->resolvedSchema());

        return $this->cachedMetadata;
    }

    /**
     * @param  array{
     *     filterable: array<string, FieldContract>,
     *     searchable: array<string, FieldContract>,
     *     columns: list<array{path: string, label: string|null, order: int, field: FieldContract}>,
     *     fieldAncestors: array<string, list<object>>,
     * }  $metadata
     */
    private function isInboxColumnPath(string $path, array $metadata): bool
    {
        foreach ($metadata['columns'] as $column) {
            if ($column['path'] === $path) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{
     *     filterable: array<string, FieldContract>,
     *     searchable: array<string, FieldContract>,
     *     columns: list<array{path: string, label: string|null, order: int, field: FieldContract}>,
     *     fieldAncestors: array<string, list<object>>,
     * }  $metadata
     *
     * @throws UnauthorizedFieldActionException
     */
    private function assertAuthorizedQuery(array $metadata): void
    {
        foreach ($this->fieldFilters as $filter) {
            $this->assertViewerCanSeeField($filter['path'], $metadata);
        }

        if (! in_array($this->sortColumn, self::FIXED_SORT_COLUMNS, true)) {
            $this->assertViewerCanSeeField($this->sortColumn, $metadata);
        }
    }

    /**
     * @param  array{
     *     filterable: array<string, FieldContract>,
     *     searchable: array<string, FieldContract>,
     *     columns: list<array{path: string, label: string|null, order: int, field: FieldContract}>,
     *     fieldAncestors: array<string, list<object>>,
     * }  $metadata
     *
     * @throws UnauthorizedFieldActionException
     */
    private function assertViewerCanSeeField(string $path, array $metadata): void
    {
        if (! $this->viewerCanSeeField($path, $metadata)) {
            throw new UnauthorizedFieldActionException(
                message: "You are not allowed to query or sort by field [{$path}].",
                errorCode: 'forbidden',
                context: ['field' => $path],
            );
        }
    }

    /**
     * @param  array{
     *     filterable: array<string, FieldContract>,
     *     searchable: array<string, FieldContract>,
     *     columns: list<array{path: string, label: string|null, order: int, field: FieldContract}>,
     *     fieldAncestors: array<string, list<object>>,
     * }  $metadata
     */
    private function viewerCanSeeField(string $path, array $metadata): bool
    {
        $field = $metadata['filterable'][$path] ?? null;
        if ($field === null) {
            return false;
        }

        $authContext = [
            'user' => $this->viewer,
            'record' => null,
            'form' => $this->form,
            'request' => null,
        ];

        $ancestors = $metadata['fieldAncestors'][$path] ?? [];
        foreach ($ancestors as $ancestor) {
            if (method_exists($ancestor, 'canBeSeen') && $ancestor->canBeSeen($authContext) === false) {
                return false;
            }
        }

        if (method_exists($field, 'canBeSeen') && $field->canBeSeen($authContext) === false) {
            return false;
        }

        return true;
    }

    private function assertSafePath(string $path): string
    {
        $trimmed = trim($path);
        if (
            $trimmed === ''
            || str_contains($trimmed, '..')
            || preg_match(self::SAFE_PATH_PATTERN, $trimmed) !== 1
        ) {
            throw UnknownInboxFieldException::forField($path);
        }

        foreach (explode('.', $trimmed) as $segment) {
            if ($segment === '' || in_array($segment, self::FORBIDDEN_PATH_SEGMENTS, true)) {
                throw UnknownInboxFieldException::forField($path);
            }
        }

        return $trimmed;
    }
}
