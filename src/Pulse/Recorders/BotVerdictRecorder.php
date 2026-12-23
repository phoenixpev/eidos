<?php

declare(strict_types=1);

namespace Eidos\Forms\Pulse\Recorders;

use Eidos\Forms\Events\BotVerdictRecorded;

/**
 * Consumes E04's BotVerdictRecorded event exclusively (excludes BotDetected / BotChallengeIssued
 * to prevent double-counting).
 */
final class BotVerdictRecorder
{
    /** @var list<class-string> */
    public array $listen = [
        BotVerdictRecorded::class,
    ];

    public function record(BotVerdictRecorded $event): void
    {
        $config = PulseRecorderSupport::configFor(self::class);
        if (! PulseRecorderSupport::shouldRecord($config, $event->formKey)) {
            return;
        }

        foreach ($event->detectors as $detector) {
            $verdictKey = PulseRecorderSupport::buildKey([
                $detector,
                $event->endpoint,
                $event->decision->value,
            ]);

            PulseRecorderSupport::record(
                type: 'form_builder_bot',
                key: $verdictKey,
                aggregates: ['count'],
            );

            if ($event->score !== null) {
                $bucketKey = PulseRecorderSupport::buildKey([
                    $detector,
                    PulseRecorderSupport::scoreBucket($event->score),
                ]);

                PulseRecorderSupport::record(
                    type: 'form_builder_bot_score',
                    key: $bucketKey,
                    aggregates: ['count'],
                );
            }
        }
    }
}
