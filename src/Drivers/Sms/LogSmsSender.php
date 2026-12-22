<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Sms;

use Eidos\Forms\Contracts\SmsSenderContract;
use Eidos\Forms\Support\DevToolsGate;
use Eidos\Forms\Verification\SmsMessage;
use Eidos\Forms\Verification\SmsSendResult;
use Eidos\Forms\Verification\SmsVerificationChannel;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final class LogSmsSender implements SmsSenderContract
{
    public function __construct(
        private readonly ?string $channel = null,
        private readonly ?string $environment = null,
    ) {
        $this->assertNotProduction();
    }

    public function send(SmsMessage $message): SmsSendResult
    {
        $this->assertNotProduction();

        $context = [
            'to_hint' => SmsVerificationChannel::maskNumber($message->to),
            'body' => $message->body,
            'idempotency_key' => $message->idempotencyKey,
        ];

        if ($this->channel !== null && $this->channel !== '') {
            Log::channel($this->channel)->info('FormBuilder SMS verification code dispatched (development log driver).', $context);
        } else {
            Log::info('FormBuilder SMS verification code dispatched (development log driver).', $context);
        }

        return new SmsSendResult(
            accepted: true,
            providerMessageId: 'log-'.$message->idempotencyKey,
            driver: 'log',
        );
    }

    private function assertNotProduction(): void
    {
        $env = strtolower(trim($this->environment ?? DevToolsGate::currentEnvironment(IlluminateContainer::getInstance())));
        if (in_array($env, DevToolsGate::FORBIDDEN_ENVIRONMENTS, true)) {
            throw new RuntimeException('LogSmsSender is refused in production environments. Configure a real SMS driver.');
        }
    }
}
