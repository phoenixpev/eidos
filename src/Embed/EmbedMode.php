<?php

declare(strict_types=1);

namespace Eidos\Forms\Embed;

enum EmbedMode: string
{
    case Iframe = 'iframe';
    case CustomElement = 'custom_element';
}
