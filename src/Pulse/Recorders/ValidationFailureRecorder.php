<?php

declare(strict_types=1);

namespace Eidos\Forms\Pulse\Recorders;

use Eidos\Forms\Events\Observability\ValidationFailed;

final class ValidationFailureRecorder
{
    /** @var list<class-string> */
    public array $listen = [
        ValidationFailed::class,
    ];

    public function record(ValidationFailed $event): void
    {
        $config = PulseRecorderSupport::configFor(self::class);
        if (! PulseRecorderSupport::shouldRecord($config, $event->formKey)) {
            return;
        }

        foreach ($event->failures as $fieldPath => $rules) {
            foreach ($rules as $rule) {
                $ruleName = PulseRecorderSupport::classBasename($rule);
                $key = PulseRecorderSupport::buildKey([
                    $event->formKey,
                    $fieldPath,
                    $ruleName,
                ]);

                PulseRecorderSupport::record(
                    type: 'form_builder_validation',
                    key: $key,
                    aggregates: ['count'],
                );
            }
        }
    }
}
