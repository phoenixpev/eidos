<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Formulas\DisplayFormat;
use Eidos\Forms\Formulas\FormulaParser;
use LogicException;

/**
 * Visible read-only calculated display field (E10 §5.6).
 * Extends AbstractField without accepting validation rules (`rules()` throws).
 */
class Calculated extends AbstractField
{
    protected ?DisplayFormat $displayFormat = null;

    protected string $emptyDisplay = '—';

    /** @var 'polite'|'off' */
    protected string $announceMode = 'polite';

    protected bool $saved = false;

    protected bool $serverOnly = false;

    /** @var list<string>|null */
    protected ?array $explicitDependsOn = null;

    public function __construct(string $name)
    {
        parent::__construct($name);

        $this->readonly = true;
    }

    public function getComponent(): string
    {
        return 'calculated';
    }

    public function format(DisplayFormat $format): static
    {
        $this->displayFormat = $format;

        return $this;
    }

    public function getDisplayFormat(): DisplayFormat
    {
        return $this->displayFormat ?? DisplayFormat::text();
    }

    public function emptyDisplay(string $display): static
    {
        $this->emptyDisplay = $display;

        return $this;
    }

    public function getEmptyDisplay(): string
    {
        return $this->emptyDisplay;
    }

    public function announce(string $mode): static
    {
        if ($mode !== 'polite' && $mode !== 'off') {
            throw new \InvalidArgumentException("Calculated field [{$this->name}] announce() accepts 'polite' or 'off'.");
        }

        $this->announceMode = $mode;

        return $this;
    }

    /**
     * @return 'polite'|'off'
     */
    public function getAnnounce(): string
    {
        return $this->announceMode;
    }

    public function saved(bool $saved = true): static
    {
        $this->saved = $saved;

        return $this;
    }

    public function isSaved(): bool
    {
        return $this->saved;
    }

    public function serverOnly(bool $serverOnly = true): static
    {
        $this->serverOnly = $serverOnly;

        return $this;
    }

    public function isServerOnly(): bool
    {
        return $this->serverOnly;
    }

    /**
     * @param  list<string>  $paths
     */
    public function dependsOn(array $paths): static
    {
        $this->explicitDependsOn = $paths;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getDependsOn(bool $inRowScope = false): array
    {
        if ($this->explicitDependsOn !== null) {
            return $this->explicitDependsOn;
        }

        if ($this->formula === null || $this->formula === '') {
            return [];
        }

        try {
            $ast = (new FormulaParser)->parseV2(
                $this->formula,
                allowServerOnly: $this->serverOnly,
                inRowScope: $inRowScope,
            );
            $deps = $ast->getDependencies();

            $merged = $deps['fields'];
            foreach ($deps['variables'] as $var) {
                $prefixed = '$'.$var;
                if (! in_array($prefixed, $merged, true)) {
                    $merged[] = $prefixed;
                }
            }

            return $merged;
        } catch (FormulaException) {
            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function shouldSave(array $state): bool
    {
        return $this->saved;
    }

    /**
     * @param  string|list<mixed>  $rules
     */
    public function rules(string|array $rules): static
    {
        throw new LogicException("Calculated field [{$this->name}] does not accept validation rules.");
    }

    public function rule(mixed $rule): static
    {
        throw new LogicException("Calculated field [{$this->name}] does not accept validation rules.");
    }

    public function required(bool $required = true): static
    {
        throw new LogicException("Calculated field [{$this->name}] cannot be marked required.");
    }

    public function nullable(): static
    {
        throw new LogicException("Calculated field [{$this->name}] does not accept validation rules.");
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function toArray(array $context = []): array
    {
        $schema = parent::toArray($context);
        $path = is_string($schema['path'] ?? null) ? $schema['path'] : $this->getPath();
        $inRowScope = ($context['inRowScope'] ?? false) === true
            || str_contains($path, '.*.')
            || preg_match('/\.\d+(?:\.|\z)/', $path) === 1;

        $schema['formula'] = $this->serverOnly ? null : $this->formula;
        $schema['dependsOn'] = $this->getDependsOn($inRowScope);
        $schema['format'] = $this->getDisplayFormat()->toArray();
        $schema['emptyDisplay'] = $this->emptyDisplay;
        $schema['announce'] = $this->announceMode;
        $schema['readonly'] = true;

        if ($this->serverOnly) {
            $schema['serverOnly'] = true;
        }

        return $schema;
    }
}
