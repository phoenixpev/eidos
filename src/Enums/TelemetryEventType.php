<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum TelemetryEventType: string
{
    case FormViewed = 'form_viewed';
    case StepCompleted = 'step_completed';
    case StepDropped = 'step_dropped';
    case ValidationFailed = 'validation_failed';
    case FormSubmitted = 'form_submitted';
}
