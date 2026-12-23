<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Docs;

use Eidos\Forms\Contracts\DataDictionaryRendererContract;
use Illuminate\Support\Manager;

final class DataDictionaryManager extends Manager
{
    public function getDefaultDriver(): string
    {
        $format = $this->config->get('form-builder.dev_tooling.docs.format', 'markdown');

        return is_string($format) && $format !== '' ? $format : 'markdown';
    }

    public function createMarkdownDriver(): DataDictionaryRendererContract
    {
        return new MarkdownDictionaryRenderer;
    }

    public function createHtmlDriver(): DataDictionaryRendererContract
    {
        return new HtmlDictionaryRenderer;
    }
}
