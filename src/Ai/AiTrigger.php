<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai;

/**
 * Triggers for AI classification proposals.
 * Auto-apply is intentionally forbidden across all modes.
 */
enum AiTrigger: string
{
    case ActionButton = 'action_button';
    case OnBlur = 'on_blur';
}
