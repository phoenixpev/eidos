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
    case FormStarted = 'form_started';
    case FieldFocus = 'field_focus';
    case FieldBlur = 'field_blur';
    case FieldChanged = 'field_changed';
    case FieldErrorShown = 'field_error_shown';
    case FieldCorrected = 'field_corrected';
    case StepViewed = 'step_viewed';
    case SubmitAttempted = 'submit_attempted';
    case SubmitSucceeded = 'submit_succeeded';
    case FormAbandoned = 'form_abandoned';
    case ExperimentExposed = 'experiment_exposed';
}
