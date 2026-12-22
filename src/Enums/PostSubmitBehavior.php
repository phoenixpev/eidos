<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum PostSubmitBehavior: string
{
    case Redirect = 'redirect';
    case StayAndRehydrate = 'stay_and_rehydrate';
    case ResetAndStay = 'reset_and_stay';
    case CloseAndRefreshParent = 'close_and_refresh_parent';
    case ShowReceipt = 'show_receipt';
    case ShowQuizResult = 'show_quiz_result';
}
