<?php

declare(strict_types=1);

namespace Eidos\Forms\Media;

use Eidos\Forms\Contracts\TempUploadRepositoryContract;
use Eidos\Forms\Contracts\TranscoderContract;
use Eidos\Forms\Models\TempUpload;
use Illuminate\Support\Manager;

final class TranscoderManager extends Manager
{
    private const int DEFAULT_TIMEOUT_SECONDS = 600;

    private ?FakeTranscoder $fakeInstance = null;

    private bool $faking = false;

    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.media_capture.transcoding.driver', 'null');

        return is_string($driver) && trim($driver) !== '' ? trim($driver) : 'null';
    }

    /**
     * @param  string|null  $driver
     */
    public function driver($driver = null): TranscoderContract
    {
        if ($this->faking && $this->fakeInstance !== null) {
            return $this->fakeInstance;
        }

        /** @var TranscoderContract $resolved */
        $resolved = parent::driver($driver);

        return $resolved;
    }

    public function transcode(TempUpload $source, TranscodeProfile $profile, ?string $driver = null): TempUpload
    {
        return $this->driver($driver)->transcode($source, $profile);
    }

    public function fake(?FakeTranscoder $transcoder = null): FakeTranscoder
    {
        $fake = $transcoder ?? new FakeTranscoder($this->resolveLedger());
        $this->fakeInstance = $fake;
        $this->faking = true;
        $this->drivers['fake'] = $fake;

        return $fake;
    }

    public function isFaking(): bool
    {
        return $this->faking;
    }

    public function clearFake(): void
    {
        $this->faking = false;
        $this->fakeInstance?->reset();
        $this->fakeInstance = null;
        $this->forgetDrivers();
    }

    public function createFfmpegDriver(): TranscoderContract
    {
        $ffmpegPath = $this->config->get('form-builder.media_capture.transcoding.ffmpeg_path', 'ffmpeg');
        $timeout = $this->config->get('form-builder.media_capture.transcoding.timeout_seconds', self::DEFAULT_TIMEOUT_SECONDS);
        $tempDir = $this->config->get('form-builder.uploads.temp_directory', 'form-builder/tmp');

        return new FfmpegTranscoder(
            ffmpegPath: is_string($ffmpegPath) && trim($ffmpegPath) !== '' ? trim($ffmpegPath) : 'ffmpeg',
            timeoutSeconds: is_int($timeout) && $timeout > 0 ? $timeout : self::DEFAULT_TIMEOUT_SECONDS,
            ledger: $this->resolveLedger(),
            tempDirectory: is_string($tempDir) && trim($tempDir) !== '' ? trim($tempDir) : 'form-builder/tmp',
        );
    }

    public function createNullDriver(): TranscoderContract
    {
        return new NullTranscoder;
    }

    public function createFakeDriver(): TranscoderContract
    {
        return new FakeTranscoder($this->resolveLedger());
    }

    public function resolveProfile(string $targetMime, ?float $posterFrameSeconds = null): TranscodeProfile
    {
        if ($posterFrameSeconds !== null) {
            return TranscodeProfile::poster($posterFrameSeconds, $targetMime);
        }

        $profiles = $this->config->get('form-builder.media_capture.transcoding.profiles', []);
        $profileConfig = is_array($profiles) && is_array($profiles[$targetMime] ?? null)
            ? $profiles[$targetMime]
            : [];

        /** @var list<string> $args */
        $args = [];
        $rawArgs = $profileConfig['args'] ?? [];
        if (is_array($rawArgs)) {
            foreach ($rawArgs as $arg) {
                if (is_string($arg)) {
                    $args[] = $arg;
                }
            }
        }

        return new TranscodeProfile(
            targetMime: $targetMime,
            variant: 'transcoded',
            args: $args,
        );
    }

    private function resolveLedger(): ?TempUploadRepositoryContract
    {
        return $this->container->bound(TempUploadRepositoryContract::class)
            ? $this->container->make(TempUploadRepositoryContract::class)
            : null;
    }
}
