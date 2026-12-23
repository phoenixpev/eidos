<?php

declare(strict_types=1);

namespace Eidos\Forms\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Notifications\Notification;

final class SubmissionExportReady extends Notification
{
    public function __construct(
        public readonly string $exportId,
        public readonly string $formKey,
        public readonly string $format,
        public readonly int $rowCount,
        public readonly int $byteSize,
        public readonly string $downloadUrl,
        public readonly CarbonImmutable $expiresAt,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        unset($notifiable);

        return ['database'];
    }

    /**
     * @return array{
     *     exportId: string,
     *     formKey: string,
     *     format: string,
     *     rowCount: int,
     *     byteSize: int,
     *     downloadUrl: string,
     *     expiresAt: string,
     * }
     */
    public function toArray(object $notifiable): array
    {
        unset($notifiable);

        return [
            'exportId' => $this->exportId,
            'formKey' => $this->formKey,
            'format' => $this->format,
            'rowCount' => $this->rowCount,
            'byteSize' => $this->byteSize,
            'downloadUrl' => $this->downloadUrl,
            'expiresAt' => $this->expiresAt->toIso8601String(),
        ];
    }
}
