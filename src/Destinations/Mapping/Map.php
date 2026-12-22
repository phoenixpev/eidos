<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Mapping;

use Closure;
use Eidos\Forms\Conditions\Condition;
use InvalidArgumentException;

final class Map
{
    /** @var list<string> */
    public const ALLOWED_META_KEYS = [
        'submission.id',
        'submission.reference',
        'submission.submitted_at',
        'submission.status',
        'form.key',
        'form.version',
        'form.schema_hash',
        'tenant_id',
        'delivery.id',
        'locale',
        'event',
    ];

    /** @var list<array{op: string, args: list<mixed>}> */
    private array $transforms = [];

    /** @var array<string, mixed>|null */
    private ?array $whenAst = null;

    private bool $hasClosure = false;

    private function __construct(
        private readonly string $source,
        private readonly ?string $path = null,
        private readonly mixed $constantValue = null,
        private readonly ?Closure $closure = null,
    ) {
        $this->hasClosure = $closure !== null;
    }

    public static function field(string $path): self
    {
        return new self(source: 'field', path: trim($path));
    }

    public static function meta(string $key): self
    {
        return new self(source: 'meta', path: trim($key));
    }

    public static function constant(mixed $value): self
    {
        return new self(source: 'constant', constantValue: $value);
    }

    public static function formula(string $expression): self
    {
        return new self(source: 'formula', path: trim($expression));
    }

    public static function template(string $template): self
    {
        return new self(source: 'template', path: $template);
    }

    /**
     * Create a code-only mapping entry powered by a PHP closure (rejected in JSON/DB specs).
     * Note: named `callback` because PHP forbids declaring both static and instance `using()`.
     */
    public static function callback(Closure $callback): self
    {
        return new self(source: 'callback', closure: $callback);
    }

    public static function closure(Closure $callback): self
    {
        return self::callback($callback);
    }

    public static function normalize(self|string $entry): self
    {
        return $entry instanceof self ? $entry : self::field($entry);
    }

    public function trim(): self
    {
        $this->transforms[] = ['op' => 'trim', 'args' => []];

        return $this;
    }

    public function lower(): self
    {
        $this->transforms[] = ['op' => 'lower', 'args' => []];

        return $this;
    }

    public function upper(): self
    {
        $this->transforms[] = ['op' => 'upper', 'args' => []];

        return $this;
    }

    public function default(mixed $value): self
    {
        $this->transforms[] = ['op' => 'default', 'args' => [$value]];

        return $this;
    }

    /**
     * Map values via an associative lookup array (serializable) or closure (code-only).
     *
     * @param  array<int|string, mixed>|callable  $mapping
     */
    public function using(array|callable $mapping): self
    {
        if (is_callable($mapping)) {
            $this->hasClosure = true;
            $this->transforms[] = ['op' => 'callable', 'args' => [Closure::fromCallable($mapping)]];

            return $this;
        }

        $this->transforms[] = ['op' => 'map', 'args' => [$mapping]];

        return $this;
    }

    public function join(string $separator = ', '): self
    {
        $this->transforms[] = ['op' => 'join', 'args' => [$separator]];

        return $this;
    }

    public function first(): self
    {
        $this->transforms[] = ['op' => 'first', 'args' => []];

        return $this;
    }

    public function count(): self
    {
        $this->transforms[] = ['op' => 'count', 'args' => []];

        return $this;
    }

    public function format(MapFormat $format): self
    {
        $this->transforms[] = ['op' => 'format', 'args' => [$format]];

        return $this;
    }

    public function truncate(int $length, string $suffix = ''): self
    {
        $this->transforms[] = ['op' => 'truncate', 'args' => [max(0, $length), $suffix]];

        return $this;
    }

    public function cast(string $type): self
    {
        if (! in_array($type, ['string', 'int', 'float', 'bool'], true)) {
            throw new InvalidArgumentException("Unsupported cast type [{$type}].");
        }

        $this->transforms[] = ['op' => 'cast', 'args' => [$type]];

        return $this;
    }

    /**
     * @param  Condition|array<string, mixed>  $condition
     */
    public function when(Condition|array $condition): self
    {
        $this->whenAst = $condition instanceof Condition ? $condition->toArray() : $condition;

        return $this;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getPath(): ?string
    {
        return $this->path;
    }

    public function getConstantValue(): mixed
    {
        return $this->constantValue;
    }

    public function getClosure(): ?Closure
    {
        return $this->closure;
    }

    /**
     * @return list<array{op: string, args: list<mixed>}>
     */
    public function getTransforms(): array
    {
        return $this->transforms;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getWhenAst(): ?array
    {
        return $this->whenAst;
    }

    public function hasClosure(): bool
    {
        return $this->hasClosure;
    }

    public function hasWildcardReducer(): bool
    {
        foreach ($this->transforms as $transform) {
            if (in_array($transform['op'], ['join', 'first', 'count'], true)) {
                return true;
            }
        }

        return false;
    }
}
