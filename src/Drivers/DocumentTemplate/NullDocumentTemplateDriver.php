<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\DocumentTemplate;

use Eidos\Forms\Contracts\DocumentTemplateDriverContract;

final class NullDocumentTemplateDriver implements DocumentTemplateDriverContract
{
    public function supports(array $template): bool
    {
        return true;
    }

    public function inspect(array $template): array
    {
        return [];
    }

    public function render(array $template, array $data): array
    {
        $sourceType = strtolower($template['sourceType']);
        $isPdf = $sourceType === 'pdf';

        return [
            'contents' => '',
            'mime' => $isPdf
                ? 'application/pdf'
                : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'extension' => $isPdf ? 'pdf' : 'docx',
            'filename' => $template['key'].'.'.($isPdf ? 'pdf' : 'docx'),
        ];
    }
}
