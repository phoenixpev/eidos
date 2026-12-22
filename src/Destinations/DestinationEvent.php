<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

enum DestinationEvent: string
{
    case SubmissionCreated = 'submission.created';
    case SubmissionUpdated = 'submission.updated';
    case SubmissionStatusChanged = 'submission.status_changed';
    case SubmissionErased = 'submission.erased';
    case EndpointTest = 'endpoint.test';
}
