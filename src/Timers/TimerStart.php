<?php

declare(strict_types=1);

namespace Eidos\Forms\Timers;

enum TimerStart: string
{
    case Render = 'render';
    case StartButton = 'start_button';
    case FirstInteraction = 'first_interaction';
}
