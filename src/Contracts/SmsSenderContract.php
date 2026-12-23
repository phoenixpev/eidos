<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Verification\SmsMessage;
use Eidos\Forms\Verification\SmsSendResult;

interface SmsSenderContract
{
    public function send(SmsMessage $message): SmsSendResult;
}
