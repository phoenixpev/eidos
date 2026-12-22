<?php

declare(strict_types=1);

namespace Eidos\Forms\Facades;

use Closure;
use Eidos\Forms\Contracts\TranscoderContract;
use Eidos\Forms\Media\FakeTranscoder;
use Eidos\Forms\Media\TranscodeProfile;
use Eidos\Forms\Media\TranscoderManager;
use Eidos\Forms\Models\TempUpload;
use Illuminate\Support\Facades\Facade;

/**
 * @method static TranscoderContract driver(string|null $driver = null)
 * @method static string getDefaultDriver()
 * @method static TranscoderManager extend(string $driver, Closure $callback)
 * @method static TempUpload transcode(TempUpload $source, TranscodeProfile $profile, string|null $driver = null)
 * @method static TranscodeProfile resolveProfile(string $targetMime, float|null $posterFrameSeconds = null)
 * @method static FakeTranscoder fake(FakeTranscoder|null $transcoder = null)
 * @method static void clearFake()
 * @method static bool isFaking()
 * @method static TranscoderManager forgetDrivers()
 *
 * @see TranscoderManager
 */
final class Transcoder extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return TranscoderManager::class;
    }
}
