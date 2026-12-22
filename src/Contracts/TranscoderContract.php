<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Media\TranscodeProfile;
use Eidos\Forms\Models\TempUpload;

interface TranscoderContract
{
    /**
     * Produce a derived temp upload (variant 'transcoded' or 'poster'); runs only on status=clean rows.
     */
    public function transcode(TempUpload $source, TranscodeProfile $profile): TempUpload;
}
