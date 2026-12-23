<?php

declare(strict_types=1);

namespace Eidos\Forms\Pulse\Cards;

final class PulseCardCss
{
    public static function load(): string
    {
        $path = dirname(__DIR__, 3).'/resources/css/pulse.css';
        if (! is_file($path)) {
            return '';
        }

        $contents = file_get_contents($path);

        return is_string($contents) ? $contents : '';
    }
}
