<?php

declare(strict_types=1);

namespace Eidos\Forms\Embed;

enum EmbedPostSubmit: string
{
    case Receipt = 'receipt';
    case NotifyHost = 'notify_host';
}
