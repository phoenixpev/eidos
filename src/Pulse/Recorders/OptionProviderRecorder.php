<?php

declare(strict_types=1);

namespace Eidos\Forms\Pulse\Recorders;

use Eidos\Forms\Events\Observability\OptionsResolved;

final class OptionProviderRecorder
{
    /** @var list<class-string> */
    public array $listen = [
        OptionsResolved::class,
    ];

    public function record(OptionsResolved $event): void
    {
        $config = PulseRecorderSupport::configFor(self::class);
        if (! PulseRecorderSupport::shouldRecord($config, $event->formKey)) {
            return;
        }

        $rawThreshold = $config['threshold'] ?? 300;
        $thresholdMs = is_int($rawThreshold)
            ? max(0, $rawThreshold)
            : (is_numeric($rawThreshold) ? max(0, (int) $rawThreshold) : 300);

        $provider = PulseRecorderSupport::classBasename($event->providerClass);
        $key = PulseRecorderSupport::buildKey([
            $provider,
            $event->formKey.'.'.$event->field,
        ]);

        if ($event->durationMs >= $thresholdMs) {
            PulseRecorderSupport::record(
                type: 'form_builder_provider',
                key: $key,
                value: max(0, $event->durationMs),
                aggregates: ['avg', 'max', 'count'],
            );

            return;
        }

        PulseRecorderSupport::record(
            type: 'form_builder_provider',
            key: $key,
            value: max(0, $event->durationMs),
            aggregates: ['count'],
        );
    }
}
