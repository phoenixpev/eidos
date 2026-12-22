<?php

declare(strict_types=1);

namespace Eidos\Forms\Duplicates;

use Closure;
use Eidos\Forms\Contracts\DuplicateLookupContract;
use Eidos\Forms\Contracts\DuplicateMatcherContract;
use Eidos\Forms\Enums\SoftValidationMode;
use Eidos\Forms\Validation\ActionableError;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class DuplicateCheck
{
    /** @var class-string<Model>|null */
    private ?string $modelClass = null;

    private ?string $column = null;

    private ?string $normalizedColumn = null;

    /** @var array<string, string> */
    private array $columnMap = [];

    private DuplicateLookupContract|string|null $customLookup = null;

    private ?Closure $scopeCallback = null;

    private ?Closure $blockingKeyCallback = null;

    private DuplicateMatcherContract $matcher;

    /** @var list<string> */
    private array $fields = [];

    private ?string $attachTo = null;

    private ?string $revealAbility = null;

    private DuplicateGuestBehavior $guestBehavior = DuplicateGuestBehavior::Silent;

    private Closure|string|null $labelResolver = null;

    private ?Closure $actionResolver = null;

    private ?string $message = null;

    private SoftValidationMode $enforcement = SoftValidationMode::Informational;

    private bool $viewerDependentScope = false;

    private function __construct()
    {
        $this->matcher = Matcher::exact();
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    public static function eloquent(string $modelClass, ?string $column = null): self
    {
        if (! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
            throw new InvalidArgumentException("DuplicateCheck model [{$modelClass}] must extend ".Model::class.'.');
        }

        $instance = new self;
        $instance->modelClass = $modelClass;
        $instance->column = $column !== null && trim($column) !== '' ? trim($column) : null;

        return $instance;
    }

    /**
     * @param  DuplicateLookupContract|class-string<DuplicateLookupContract>  $lookup
     */
    public static function using(DuplicateLookupContract|string $lookup): self
    {
        if (is_string($lookup)) {
            if (! class_exists($lookup) || ! is_a($lookup, DuplicateLookupContract::class, true)) {
                throw new InvalidArgumentException("DuplicateCheck lookup [{$lookup}] must implement ".DuplicateLookupContract::class.'.');
            }
        }

        $instance = new self;
        $instance->customLookup = $lookup;

        return $instance;
    }

    public function scope(Closure $callback): self
    {
        $this->scopeCallback = $callback;

        return $this;
    }

    public function normalizedColumn(string $column): self
    {
        $trimmed = trim($column);
        $this->normalizedColumn = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    /**
     * Map form field paths to database column names for multi-field Eloquent lookups.
     *
     * @param  array<string, string>  $columns
     */
    public function columnMap(array $columns): self
    {
        $normalized = [];
        foreach ($columns as $field => $column) {
            if (trim($field) !== '' && trim($column) !== '') {
                $normalized[trim($field)] = trim($column);
            }
        }

        $this->columnMap = $normalized;

        return $this;
    }

    public function blockingKey(Closure $callback): self
    {
        $this->blockingKeyCallback = $callback;

        return $this;
    }

    public function matcher(DuplicateMatcherContract $matcher): self
    {
        $this->matcher = $matcher;

        return $this;
    }

    /**
     * @param  list<string>  $fields
     */
    public function fields(array $fields): self
    {
        $normalized = [];
        foreach ($fields as $field) {
            $trimmed = trim($field);
            if ($trimmed !== '' && ! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        $this->fields = $normalized;

        return $this;
    }

    public function attachTo(string $fieldPath): self
    {
        $trimmed = trim($fieldPath);
        $this->attachTo = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function revealTo(?string $ability): self
    {
        $trimmed = $ability !== null ? trim($ability) : null;
        $this->revealAbility = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function guestBehavior(DuplicateGuestBehavior|string $behavior): self
    {
        $this->guestBehavior = $behavior instanceof DuplicateGuestBehavior
            ? $behavior
            : DuplicateGuestBehavior::from($behavior);

        return $this;
    }

    public function label(Closure|string $label): self
    {
        $this->labelResolver = $label;

        return $this;
    }

    public function action(Closure $action): self
    {
        $this->actionResolver = $action;

        return $this;
    }

    public function message(string $message): self
    {
        $this->message = $message;

        return $this;
    }

    public function enforcement(SoftValidationMode|string $enforcement): self
    {
        $this->enforcement = $enforcement instanceof SoftValidationMode
            ? $enforcement
            : SoftValidationMode::from($enforcement);

        return $this;
    }

    public function viewerDependentScope(bool $dependent = true): self
    {
        $this->viewerDependentScope = $dependent;

        return $this;
    }

    /**
     * @return class-string<Model>|null
     */
    public function getModelClass(): ?string
    {
        return $this->modelClass;
    }

    public function getColumn(): ?string
    {
        return $this->column;
    }

    public function getNormalizedColumn(): ?string
    {
        return $this->normalizedColumn;
    }

    /**
     * @return array<string, string>
     */
    public function getColumnMap(): array
    {
        return $this->columnMap;
    }

    public function getScopeCallback(): ?Closure
    {
        return $this->scopeCallback;
    }

    public function getBlockingKeyCallback(): ?Closure
    {
        return $this->blockingKeyCallback;
    }

    public function getCustomLookup(): DuplicateLookupContract|string|null
    {
        return $this->customLookup;
    }

    public function getMatcher(): DuplicateMatcherContract
    {
        return $this->matcher;
    }

    /**
     * @return list<string>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    public function getAttachTo(): ?string
    {
        return $this->attachTo;
    }

    public function getRevealAbility(): ?string
    {
        return $this->revealAbility;
    }

    public function getGuestBehavior(): DuplicateGuestBehavior
    {
        return $this->guestBehavior;
    }

    public function getLabelResolver(): Closure|string|null
    {
        return $this->labelResolver;
    }

    public function getActionResolver(): ?Closure
    {
        return $this->actionResolver;
    }

    public function getMessage(): ?string
    {
        return $this->message;
    }

    public function getEnforcement(): SoftValidationMode
    {
        return $this->enforcement;
    }

    public function hasBlockingKey(): bool
    {
        return $this->blockingKeyCallback !== null;
    }

    public function isFuzzy(): bool
    {
        return $this->matcher instanceof Matcher && $this->matcher->isFuzzy();
    }

    public function isEloquent(): bool
    {
        return $this->modelClass !== null;
    }

    public function isViewerDependent(): bool
    {
        return $this->viewerDependentScope
            || $this->scopeCallback !== null
            || $this->customLookup !== null;
    }

    public function resolveLookup(?Container $container = null): DuplicateLookupContract
    {
        if ($this->customLookup instanceof DuplicateLookupContract) {
            return $this->customLookup;
        }

        if (is_string($this->customLookup)) {
            $resolved = ($container ?? IlluminateContainer::getInstance())->make($this->customLookup);
            if (! $resolved instanceof DuplicateLookupContract) {
                throw new InvalidArgumentException("DuplicateCheck lookup [{$this->customLookup}] must implement ".DuplicateLookupContract::class.'.');
            }

            return $resolved;
        }

        return new EloquentDuplicateLookup($this);
    }

    public function resolveLabel(DuplicateCandidate $candidate): ?string
    {
        if (is_string($this->labelResolver)) {
            $trimmed = trim($this->labelResolver);

            return $trimmed !== '' ? $trimmed : null;
        }

        if ($this->labelResolver instanceof Closure) {
            $subject = $candidate->meta['model'] ?? $candidate;
            $resolved = ($this->labelResolver)($subject);

            return is_string($resolved) && trim($resolved) !== '' ? trim($resolved) : null;
        }

        return $candidate->label;
    }

    /**
     * @return array{label: string, url: string|null, method: 'get'|'post', event: string|null, external: bool}|null
     */
    public function resolveAction(DuplicateCandidate $candidate): ?array
    {
        if (! $this->actionResolver instanceof Closure) {
            return null;
        }

        $raw = ($this->actionResolver)($candidate);
        if (! is_array($raw)) {
            return null;
        }

        $label = $raw['label'] ?? null;
        if (! is_string($label) || trim($label) === '') {
            return null;
        }

        $url = isset($raw['url']) && is_string($raw['url']) && trim($raw['url']) !== ''
            ? trim($raw['url'])
            : null;
        $event = isset($raw['event']) && is_string($raw['event']) && trim($raw['event']) !== ''
            ? trim($raw['event'])
            : null;
        $method = isset($raw['method']) && is_string($raw['method'])
            ? strtolower(trim($raw['method']))
            : 'get';
        $external = ($raw['external'] ?? false) === true;

        if ($url === null && $event === null) {
            return null;
        }

        if ($url !== null) {
            ActionableError::assertSafeUrl($url);
        }

        return [
            'label' => trim($label),
            'url' => $url,
            'method' => $method === 'post' ? 'post' : 'get',
            'event' => $event,
            'external' => $external,
        ];
    }
}
