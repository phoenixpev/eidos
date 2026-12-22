<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum AnnotationTool: string
{
    case Pen = 'pen';
    case Arrow = 'arrow';
    case Rectangle = 'rectangle';
    case Ellipse = 'ellipse';
    case Text = 'text';
    case Highlight = 'highlight';
    case Blur = 'blur';
    case Redact = 'redact';

    /**
     * Default enabled tools (all except solid Redact, which must be opted in explicitly).
     *
     * @return list<self>
     */
    public static function defaultTools(): array
    {
        return [
            self::Pen,
            self::Arrow,
            self::Rectangle,
            self::Ellipse,
            self::Text,
            self::Highlight,
            self::Blur,
        ];
    }

    public function isDestructive(): bool
    {
        return $this === self::Blur || $this === self::Redact;
    }
}
