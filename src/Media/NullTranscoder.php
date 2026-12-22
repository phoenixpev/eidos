<?php

declare(strict_types=1);

namespace Eidos\Forms\Media;

use Eidos\Forms\Contracts\TranscoderContract;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Models\TempUpload;
use InvalidArgumentException;

final class NullTranscoder implements TranscoderContract
{
    public function transcode(TempUpload $source, TranscodeProfile $profile): TempUpload
    {
        if ($source->status !== TempUploadStatus::Clean) {
            throw new InvalidArgumentException('Transcoding is permitted only on clean uploads.');
        }

        return $source;
    }
}
