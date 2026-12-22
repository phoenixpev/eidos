<?php

declare(strict_types=1);

namespace Eidos\Forms\Verification;

use Eidos\Forms\Contracts\VerificationChannelContract;
use Eidos\Forms\Drivers\Sms\SmsManager;
use Illuminate\Support\Manager;
use RuntimeException;

final class VerificationManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return VerificationChannel::Email->value;
    }

    public function channel(string $name): VerificationChannelContract
    {
        $resolved = $this->driver($name);
        if (! $resolved instanceof VerificationChannelContract) {
            throw new RuntimeException('Configured verification channel must implement '.VerificationChannelContract::class.'.');
        }

        return $resolved;
    }

    public function createEmailDriver(): VerificationChannelContract
    {
        return new EmailVerificationChannel($this->config);
    }

    public function createSmsDriver(): VerificationChannelContract
    {
        $resolved = $this->container->bound(SmsManager::class)
            ? $this->container->make(SmsManager::class)
            : new SmsManager($this->container);

        $smsManager = $resolved instanceof SmsManager
            ? $resolved
            : new SmsManager($this->container);

        return new SmsVerificationChannel($smsManager, $this->config);
    }
}
