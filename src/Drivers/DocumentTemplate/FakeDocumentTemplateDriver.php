<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\DocumentTemplate;

use Eidos\Forms\Contracts\DocumentTemplateDriverContract;

final class FakeDocumentTemplateDriver implements DocumentTemplateDriverContract
{
    /** @var list<array{template: array<string, mixed>, data: array<string, mixed>}> */
    private array $calls = [];

    /** @var array<string, list<string>> */
    private array $inspectedFields = [];

    /**
     * @param  list<string>  $fields
     */
    public function fakeFields(string $templateKey, array $fields): void
    {
        $this->inspectedFields[$templateKey] = array_values($fields);
    }

    public function reset(): void
    {
        $this->calls = [];
    }

    /**
     * @return list<array{template: array<string, mixed>, data: array<string, mixed>}>
     */
    public function calls(): array
    {
        return $this->calls;
    }

    public function supports(array $template): bool
    {
        return in_array(strtolower($template['sourceType']), ['pdf', 'docx'], true);
    }

    public function inspect(array $template): array
    {
        return $this->inspectedFields[$template['key']] ?? [];
    }

    public function render(array $template, array $data): array
    {
        $this->calls[] = [
            'template' => $template,
            'data' => $data,
        ];

        $isPdf = strtolower($template['sourceType']) === 'pdf';
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            'contents' => $isPdf ? "%PDF-1.4\n%FAKE-DOC\n{$json}\n%%EOF\n" : $json,
            'mime' => $isPdf
                ? 'application/pdf'
                : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'extension' => $isPdf ? 'pdf' : 'docx',
            'filename' => $template['key'].'.'.($isPdf ? 'pdf' : 'docx'),
        ];
    }
}
