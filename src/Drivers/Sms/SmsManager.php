<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Sms;

use Eidos\Forms\Contracts\SmsSenderContract;
use Eidos\Forms\Support\DevToolsGate;
use Illuminate\Support\Manager;
use RuntimeException;

final class SmsManager extends Manager
{
    private ?FakeSmsSender $fakeSender = null;

    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.verification.sms.driver', 'log');

        return is_string($driver) && $driver !== '' ? $driver : 'log';
    }

    public function sender(?string $name = null): SmsSenderContract
    {
        $resolved = $this->driver($name);
        if (! $resolved instanceof SmsSenderContract) {
            throw new RuntimeException('Configured SMS driver must implement '.SmsSenderContract::class.'.');
        }

        return $resolved;
    }

    public function fake(): FakeSmsSender
    {
        $this->fakeSender = new FakeSmsSender;
        $this->drivers['fake'] = $this->fakeSender;
        $this->config->set('form-builder.verification.sms.driver', 'fake');

        return $this->fakeSender;
    }

    public function createLogDriver(): SmsSenderContract
    {
        $channel = $this->config->get('form-builder.verification.sms.drivers.log.channel');

        return new LogSmsSender(
            channel: is_string($channel) && $channel !== '' ? $channel : null,
            environment: DevToolsGate::currentEnvironment($this->container),
        );
    }

    public function createNullDriver(): SmsSenderContract
    {
        return new NullSmsSender;
    }

    public function createFakeDriver(): SmsSenderContract
    {
        return $this->fakeSender ??= new FakeSmsSender;
    }

    public function createTwilioDriver(): SmsSenderContract
    {
        $raw = $this->config->get('form-builder.verification.sms.drivers.twilio', []);
        $cfg = is_array($raw) ? $raw : [];

        return new TwilioSmsSender(
            sid: is_string($cfg['sid'] ?? null) ? $cfg['sid'] : '',
            token: is_string($cfg['token'] ?? null) ? $cfg['token'] : '',
            from: is_string($cfg['from'] ?? null) && $cfg['from'] !== '' ? $cfg['from'] : null,
            messagingServiceSid: is_string($cfg['messaging_service_sid'] ?? null) && $cfg['messaging_service_sid'] !== ''
                ? $cfg['messaging_service_sid']
                : null,
            timeoutSeconds: $this->resolveTimeout($cfg['timeout_ms'] ?? null),
            baseUrl: is_string($cfg['url'] ?? null) && $cfg['url'] !== '' ? $cfg['url'] : TwilioSmsSender::DEFAULT_BASE_URL,
        );
    }

    public function createNotificationDriver(): SmsSenderContract
    {
        $channel = $this->config->get('form-builder.verification.sms.drivers.notification.channel');

        return new NotificationSmsSender(
            channel: is_string($channel) ? $channel : '',
        );
    }

    private function resolveTimeout(mixed $timeoutMs): int
    {
        if (is_int($timeoutMs) && $timeoutMs > 0) {
            return max(1, (int) ceil($timeoutMs / 1000));
        }

        return TwilioSmsSender::DEFAULT_TIMEOUT_SECONDS;
    }
}
