<?php

declare(strict_types=1);

namespace Eidos\Forms\Pulse\Recorders;

use Eidos\Forms\Events\FormSubmitted;
use Eidos\Forms\Events\Observability\SubmissionFailed;

final class SubmissionRecorder
{
    /** @var list<class-string> */
    public array $listen = [
        FormSubmitted::class,
        SubmissionFailed::class,
    ];

    public function record(FormSubmitted|SubmissionFailed $event): void
    {
        $formKey = $event instanceof FormSubmitted ? $event->formId : $event->formKey;
        $config = PulseRecorderSupport::configFor(self::class);
        if (! PulseRecorderSupport::shouldRecord($config, $formKey)) {
            return;
        }

        $key = PulseRecorderSupport::buildKey([$formKey]);

        if ($event instanceof SubmissionFailed) {
            PulseRecorderSupport::record(
                type: 'form_builder_submission_failed',
                key: $key,
                aggregates: ['count'],
            );

            return;
        }

        PulseRecorderSupport::record(
            type: 'form_builder_submission',
            key: $key,
            value: max(0, $event->durationMs ?? 0),
            aggregates: ['count', 'avg', 'max'],
        );
    }
}
