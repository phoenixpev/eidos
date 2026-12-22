<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Models\FormUploadSession;
use Eidos\Forms\Uploads\BeginUploadRequest;
use Eidos\Forms\Uploads\CompletedObject;
use Eidos\Forms\Uploads\CompleteUploadRequest;
use Eidos\Forms\Uploads\UploadProgress;

interface ResumableUploadDriverContract
{
    public function protocol(): string;

    public function begin(BeginUploadRequest $request): FormUploadSession;

    public function status(FormUploadSession $session): UploadProgress;

    public function complete(FormUploadSession $session, CompleteUploadRequest $request): CompletedObject;

    public function abort(FormUploadSession $session): void;
}
