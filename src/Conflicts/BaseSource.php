<?php

declare(strict_types=1);

namespace Eidos\Forms\Conflicts;

enum BaseSource: string
{
    case Revision = 'revision';
    case Client = 'client';
    case RevisionThenClient = 'revision_then_client';
}
