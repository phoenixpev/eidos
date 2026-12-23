<?php

declare(strict_types=1);

namespace Eidos\Forms\Offline;

enum OfflineReplayTarget: string
{
    case Package = 'package';
    case FormEndpoint = 'form_endpoint';
}
