<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Contracts\DocumentTemplateDriverContract;
use Eidos\Forms\Documents\DocumentTemplate;
use Eidos\Forms\Drivers\DocumentTemplate\DocumentTemplateManager;
use Eidos\Forms\Exceptions\FormBuilderException;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;

final class DocumentFieldsCommand extends Command
{
    protected $signature = 'form-builder:document-fields
        {template : Relative path to a .pdf or .docx template inside the configured template directory}
        {--disk= : Override the filesystem disk (defaults to form-builder.documents.template_disk)}
        {--json : Output discovered field names as JSON}';

    protected $description = 'Inspect placeholder or AcroForm field names in a PDF or DOCX template';

    public function handle(DocumentTemplateManager $templates, ConfigRepository $config): int
    {
        $rawTemplate = $this->argument('template');
        if (! is_string($rawTemplate) || trim($rawTemplate) === '') {
            $this->error('A template path is required.');

            return self::FAILURE;
        }

        try {
            $safeRelative = DocumentTemplate::assertSafeTemplatePath($rawTemplate);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $ext = strtolower(pathinfo($safeRelative, PATHINFO_EXTENSION));
        if (! in_array($ext, ['pdf', 'docx'], true)) {
            $this->error("Unsupported template extension [.{$ext}]. Expected .pdf or .docx.");

            return self::FAILURE;
        }

        $diskOption = $this->option('disk');
        $defaultDisk = $config->get('form-builder.documents.template_disk', 'local');
        $disk = is_string($diskOption) && trim($diskOption) !== ''
            ? trim($diskOption)
            : (is_string($defaultDisk) && trim($defaultDisk) !== '' ? trim($defaultDisk) : 'local');

        $directory = $config->get('form-builder.documents.template_directory', 'form-builder/templates');
        $dir = is_string($directory) ? trim(str_replace('\\', '/', $directory), '/') : 'form-builder/templates';
        $fullPath = ($dir !== '' && ! str_starts_with($safeRelative, $dir.'/'))
            ? $dir.'/'.$safeRelative
            : $safeRelative;

        $driverMap = $config->get('form-builder.documents.driver_map', [
            'pdf' => 'pdf_acroform',
            'docx' => 'docx',
        ]);
        $driverName = is_array($driverMap) && is_string($driverMap[$ext] ?? null) && trim($driverMap[$ext]) !== ''
            ? trim($driverMap[$ext])
            : ($ext === 'pdf' ? 'pdf_acroform' : 'docx');

        try {
            $driver = $templates->driver($driverName);
            if (! $driver instanceof DocumentTemplateDriverContract) {
                $this->error("Configured document template driver [{$driverName}] is invalid.");

                return self::FAILURE;
            }

            $fields = $driver->inspect([
                'key' => pathinfo($safeRelative, PATHINFO_FILENAME),
                'sourceType' => $ext,
                'disk' => $disk,
                'path' => $fullPath,
                'flatten' => true,
                'options' => [],
            ]);
        } catch (FormBuilderException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ((bool) $this->option('json')) {
            $this->line(json_encode($fields, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if ($fields === []) {
            $this->info('No fields or placeholders discovered.');

            return self::SUCCESS;
        }

        foreach ($fields as $field) {
            $this->line($field);
        }

        return self::SUCCESS;
    }
}
