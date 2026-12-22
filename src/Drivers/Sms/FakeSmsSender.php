<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Sms;

use Eidos\Forms\Contracts\SmsSenderContract;
use Eidos\Forms\Verification\SmsMessage;
use Eidos\Forms\Verification\SmsSendResult;
use RuntimeException;

final class FakeSmsSender implements SmsSenderContract
{
    /**
     * @var list<SmsMessage>
     */
    private array $sent = [];

    public function send(SmsMessage $message): SmsSendResult
    {
        $this->sent[] = $message;

        return new SmsSendResult(
            accepted: true,
            providerMessageId: 'fake-'.count($this->sent),
            driver: 'fake',
        );
    }

    /**
     * @return list<SmsMessage>
     */
    public function sentMessages(): array
    {
        return $this->sent;
    }

    /**
     * @return list<SmsMessage>
     */
    public function sentTo(string $e164): array
    {
        return array_values(array_filter(
            $this->sent,
            static fn (SmsMessage $message): bool => $message->to === $e164,
        ));
    }

    /**
     * @param  (callable(SmsMessage): bool)|null  $callback
     */
    public function assertSentTo(string $e164, ?callable $callback = null): void
    {
        $matches = $this->sentTo($e164);
        if ($callback !== null) {
            $matches = array_values(array_filter($matches, $callback));
        }

        if ($matches === []) {
            throw new RuntimeException("Expected an SMS message to be sent to [{$e164}], but none matched.");
        }
    }

    public function assertNothingSent(): void
    {
        if ($this->sent !== []) {
            throw new RuntimeException('Expected no SMS messages to be sent, but '.count($this->sent).' message(s) were recorded.');
        }
    }

    public function reset(): void
    {
        $this->sent = [];
    }
}
