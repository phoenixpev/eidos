<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Sms;

use Eidos\Forms\Contracts\SmsSenderContract;
use Eidos\Forms\Verification\SmsMessage;
use Eidos\Forms\Verification\SmsSendResult;

final class NullSmsSender implements SmsSenderContract
{
    public function send(SmsMessage $message): SmsSendResult
    {
        return new SmsSendResult(
            accepted: true,
            driver: 'null',
        );
    }
}
