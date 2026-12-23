<?php

declare(strict_types=1);

namespace Eidos\Forms\Capacity\Listeners;

use Eidos\Forms\Capacity\CapacityService;
use Eidos\Forms\Events\SubjectDataErased;
use Eidos\Forms\Events\SubmissionDeleted;
use Eidos\Forms\Models\FormSubmission;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * Releases capacity claims on E01 submission status transitions and E06 DSR erasure.
 */
final class ReleaseCapacityOnSubmissionStatus
{
    public function __construct(
        private readonly CapacityService $capacity,
        private readonly ConfigRepository $config,
    ) {}

    public function handle(object $event): void
    {
        $releaseOn = $this->releaseOnStatuses();

        if ($event instanceof SubjectDataErased) {
            foreach ($event->erasedSubmissionIds as $submissionId) {
                $this->capacity->releaseForSubmission($submissionId, 'erased', $event->tenantId);
            }

            return;
        }

        if ($event instanceof SubmissionDeleted) {
            if (! in_array('deleted', $releaseOn, true)) {
                return;
            }

            $this->capacity->releaseForSubmission(
                $event->submission->id,
                'deleted',
                $event->submission->tenant_id,
            );

            return;
        }

        // Duck-type optional E01 status events (e.g. SubmissionRejected, SubmissionWithdrawn).
        $shortName = (new \ReflectionClass($event))->getShortName();
        $reason = match ($shortName) {
            'SubmissionRejected' => 'rejected',
            'SubmissionWithdrawn' => 'withdrawn',
            default => null,
        };

        if ($reason === null || ! in_array($reason, $releaseOn, true)) {
            return;
        }

        if (property_exists($event, 'submission') && $event->submission instanceof FormSubmission) {
            $this->capacity->releaseForSubmission(
                $event->submission->id,
                $reason,
                $event->submission->tenant_id,
            );
        }
    }

    /**
     * @return list<string>
     */
    private function releaseOnStatuses(): array
    {
        $raw = $this->config->get('form-builder.capacity.release_on', ['rejected', 'withdrawn', 'deleted']);
        if (! is_array($raw)) {
            return ['rejected', 'withdrawn', 'deleted'];
        }

        $statuses = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && $entry !== '') {
                $statuses[] = strtolower($entry);
            }
        }

        return $statuses;
    }
}
