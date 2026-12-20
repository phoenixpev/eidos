<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Forms;

use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\ImageUpload;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use RuntimeException;

final class UploadForm extends AbstractForm
{
    public static bool $shouldThrowInHandle = false;

    public static ?array $lastHandledData = null;

    public function id(): string
    {
        return 'upload-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/upload-form', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
            FileUpload::make('document')
                ->label('Document')
                ->accept(['application/pdf', 'text/plain', 'image/svg+xml'])
                ->maxFileSize(2048)
                ->disk('public')
                ->directory('permanent/docs'),
            FileUpload::make('attachments')
                ->label('Attachments')
                ->multiple()
                ->maxFiles(3)
                ->accept(['text/plain', 'image/png'])
                ->disk('public')
                ->directory('permanent/attachments'),
            ImageUpload::make('banner')
                ->label('Banner')
                ->minDimensions(200, 100)
                ->disk('public')
                ->directory('permanent/banners'),
            FileUpload::make('forbidden_doc')
                ->label('Forbidden Doc')
                ->canSee(false),
        ];
    }

    public function handle(mixed $data): mixed
    {
        if (self::$shouldThrowInHandle) {
            throw new RuntimeException('Simulated DB failure after file promotion.');
        }

        self::$lastHandledData = is_array($data) ? $data : null;

        return $data;
    }
}
