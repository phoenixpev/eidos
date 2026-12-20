<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Fields\Traits\HasAuthorization;
use Eidos\Forms\Fields\Traits\HasConditions;
use Eidos\Forms\Fields\Traits\HasIdentity;
use Eidos\Forms\Fields\Traits\HasLayout;
use Illuminate\Support\Traits\Macroable;

/**
 * @phpstan-consistent-constructor
 */
abstract class AbstractDisplayElement implements NodeContract
{
    use HasAuthorization;
    use HasConditions;
    use HasIdentity;
    use HasLayout;
    use Macroable;

    public function __construct(string $name)
    {
        $this->name = $name;
    }

    public static function make(string $name): static
    {
        return new static($name);
    }

    abstract public function getComponent(): string;

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     */
    public function isVisible(array $state, array $context = []): bool
    {
        if (! $this->canBeSeen($context)) {
            return false;
        }

        return $this->evaluateVisibility($state, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function toArray(array $context = []): array
    {
        $path = isset($context['path']) && is_string($context['path']) && $context['path'] !== ''
            ? $context['path']
            : $this->getPath();

        return [
            'nodeType' => 'display',
            'component' => $this->getComponent(),
            'name' => $this->getName(),
            'path' => $path,
            'columnSpan' => $this->getColumnSpan(),
            'conditions' => [
                'visible' => $this->serializeVisibleCondition(),
            ],
            'overrides' => $this->serializeOverrides(),
            'props' => $this->getComponentProps($context),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [];
    }
}
