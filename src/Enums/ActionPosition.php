<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum ActionPosition: string
{
    case Header = 'header';
    case Footer = 'footer';
    case FooterSticky = 'footer_sticky';
    case Both = 'both';
    case Custom = 'custom';
}
