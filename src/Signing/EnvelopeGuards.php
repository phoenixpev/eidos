<?php

declare(strict_types=1);

namespace Eidos\Forms\Signing;

use Closure;
use Eidos\Forms\Models\FormSigningEnvelope;
use Eidos\Forms\Models\FormSubmission;

/**
 * Convenience workflow transition guards backed by signing envelope state.
 */
final class EnvelopeGuards
{
    /**
     * Allow a transition only when the specified signing envelope key has completed.
     *
     * @return Closure(FormSubmission): (true|string)
     */
    public static function completed(string $envelopeKey): Closure
    {
        $key = trim($envelopeKey);

        return static function (FormSubmission $submission) use ($key): true|string {
            $envelope = FormSigningEnvelope::query()
                ->forTenant($submission->tenant_id)
                ->where('submission_id', $submission->id)
                ->where('envelope_key', $key)
                ->where('status', FormSigningEnvelope::STATUS_COMPLETED)
                ->exists();

            return $envelope
                ? true
                : "Signing envelope [{$key}] must be completed before proceeding.";
        };
    }
}
