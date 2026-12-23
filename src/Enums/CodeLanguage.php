<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum CodeLanguage: string
{
    case Json = 'json';
    case Sql = 'sql';
    case Yaml = 'yaml';
    case JavaScript = 'javascript';
    case Html = 'html';
    case Css = 'css';
    case Markdown = 'markdown';
    case Php = 'php';
    case Python = 'python';
    case Xml = 'xml';
    case PlainText = 'plaintext';
}
