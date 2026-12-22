<?php

declare(strict_types=1);

namespace Eidos\Forms\Moderation;

use Closure;
use Eidos\Forms\Contracts\FieldContract;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

final class ModerationRule implements ValidationRule
{
    public function __construct(
        private readonly ModerationService $service,
        private readonly FieldContract $field,
        private readonly ModerationContext $context,
        private readonly ModerationAction $mode = ModerationAction::Block,
        private readonly ?FieldModerationConfig $config = null,
    ) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $outcome = $this->service->evaluate($this->field, $value, $this->context, $this->config);

        if (! $outcome->hasFlags()) {
            return;
        }

        $effectiveConfig = $this->service->resolveFieldConfig($this->field, $this->context, $this->config);
        if ($effectiveConfig === null) {
            return;
        }

        if ($this->mode === ModerationAction::Block) {
            if ($outcome->shouldBlock()) {
                $fail($this->service->formatMessage($outcome, ModerationAction::Block, $effectiveConfig));
            }

            return;
        }

        if ($this->mode === ModerationAction::Redact) {
            if ($outcome->shouldRedact()) {
                $fail($this->service->formatMessage($outcome, ModerationAction::Redact, $effectiveConfig));
            }

            return;
        }

        if ($this->mode === ModerationAction::Warn && $outcome->shouldWarn()) {
            $fail($this->service->formatMessage($outcome, ModerationAction::Warn, $effectiveConfig));
        }
    }
}
