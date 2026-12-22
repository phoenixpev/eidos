<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\BotDetection\BotDetectionContext;
use Eidos\Forms\BotDetection\BotErrorKind;
use Eidos\Forms\BotDetection\BotOutcome;
use Eidos\Forms\BotDetection\BotVerificationRequest;
use Eidos\Forms\Drivers\BotDetection\BotDetectionManager;
use Eidos\Forms\Exceptions\BotDetectionMisconfiguredException;
use Eidos\Forms\Exceptions\BotDetectorNotConfiguredException;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Request;

final class CheckBotDetectionCommand extends Command
{
    private const PROBE_TOKEN = '__fb_probe_invalid_token__';

    protected $signature = 'form-builder:check-bot-detection
        {detector? : Check a single configured remote bot detector by name}';

    protected $description = 'Verify configured remote bot detector credentials by sending a probe invalid token';

    public function handle(BotDetectionManager $manager, ConfigRepository $config): int
    {
        $rawDetector = $this->argument('detector');
        $selected = is_string($rawDetector) && trim($rawDetector) !== '' ? trim($rawDetector) : null;

        if ($selected !== null) {
            $names = [$selected];
        } else {
            $configured = $config->get('form-builder.bot_detection.detectors', []);
            $names = is_array($configured)
                ? array_values(array_filter(array_keys($configured), 'is_string'))
                : [];
        }

        if ($names === []) {
            $this->warn('No bot detectors are configured.');

            return self::SUCCESS;
        }

        $hasFailure = false;
        $checkedCount = 0;

        foreach ($names as $name) {
            try {
                $detector = $manager->detector($name);
            } catch (BotDetectorNotConfiguredException|BotDetectionMisconfiguredException $exception) {
                $this->error("[{$name}] Misconfigured: {$exception->getMessage()}");
                $hasFailure = true;

                continue;
            }

            if ($detector->isLocal()) {
                if ($selected !== null) {
                    $this->line("[{$name}] Local detector ({$detector->driver()}); no remote credentials to check.");
                }

                continue;
            }

            $checkedCount++;
            $rawDetectorConfig = $config->get("form-builder.bot_detection.detectors.{$name}", []);
            /** @var array<string, mixed> $detectorConfig */
            $detectorConfig = is_array($rawDetectorConfig) ? $rawDetectorConfig : [];

            $request = Request::create('/_form-builder/check-bot-detection', 'POST');
            $context = new BotDetectionContext(
                formKey: '_check',
                formClass: self::class,
                endpoint: 'verify',
                expectedAction: null,
                tenantId: null,
                user: null,
                request: $request,
                contextFingerprint: null,
                detectorConfig: $detectorConfig,
            );

            $probeRequest = new BotVerificationRequest(
                payload: ['token' => self::PROBE_TOKEN],
                remoteIp: null,
                userAgent: 'form-builder-check',
            );

            try {
                $verdict = $detector->verify($probeRequest, $context);
            } catch (BotDetectionMisconfiguredException $exception) {
                $this->error("[{$name}] Misconfigured: {$exception->getMessage()}");
                $hasFailure = true;

                continue;
            }

            $reason = $verdict->primaryReason() ?? 'unknown';

            if ($verdict->outcome === BotOutcome::Error) {
                if ($verdict->error === BotErrorKind::Misconfigured) {
                    $this->error("[{$name}] Misconfigured ({$reason}).");
                } else {
                    $this->error("[{$name}] Unavailable ({$reason}).");
                }
                $hasFailure = true;

                continue;
            }

            if ($verdict->outcome === BotOutcome::Fail) {
                $this->info("[{$name}] Credentials accepted by provider ({$reason}).");

                continue;
            }

            $this->error("[{$name}] Unexpected probe outcome [{$verdict->outcome->value}] ({$reason}).");
            $hasFailure = true;
        }

        if ($checkedCount === 0 && ! $hasFailure && $selected === null) {
            $this->line('No remote bot detectors to probe.');
        }

        return $hasFailure ? self::FAILURE : self::SUCCESS;
    }
}
