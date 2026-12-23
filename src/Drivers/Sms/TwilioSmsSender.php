<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Sms;

use Eidos\Forms\Contracts\SmsSenderContract;
use Eidos\Forms\Support\DevToolsGate;
use Eidos\Forms\Verification\SmsMessage;
use Eidos\Forms\Verification\SmsSendResult;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class TwilioSmsSender implements SmsSenderContract
{
    public const DEFAULT_BASE_URL = 'https://api.twilio.com';

    public const DEFAULT_TIMEOUT_SECONDS = 5;

    public function __construct(
        private readonly string $sid,
        private readonly string $token,
        private readonly ?string $from = null,
        private readonly ?string $messagingServiceSid = null,
        private readonly int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        private readonly string $baseUrl = self::DEFAULT_BASE_URL,
    ) {}

    public function send(SmsMessage $message): SmsSendResult
    {
        $sid = trim($this->sid);
        $token = trim($this->token);

        if ($sid === '' || $token === '') {
            throw new RuntimeException('Twilio SMS driver requires both sid and token to be configured.');
        }

        if (($this->from === null || trim($this->from) === '') && ($this->messagingServiceSid === null || trim($this->messagingServiceSid) === '')) {
            throw new RuntimeException('Twilio SMS driver requires either from or messaging_service_sid to be configured.');
        }

        $payload = [
            'To' => $message->to,
            'Body' => $message->body,
        ];

        if ($this->messagingServiceSid !== null && trim($this->messagingServiceSid) !== '') {
            $payload['MessagingServiceSid'] = trim($this->messagingServiceSid);
        } elseif ($this->from !== null && trim($this->from) !== '') {
            $payload['From'] = trim($this->from);
        }

        $baseUrl = trim($this->baseUrl);
        if (! $this->isAllowedUrl($baseUrl)) {
            throw new RuntimeException('Twilio SMS driver requires an HTTPS base URL outside local and testing environments.');
        }

        $endpoint = rtrim($baseUrl, '/').'/2010-04-01/Accounts/'.rawurlencode($sid).'/Messages.json';

        $response = Http::asForm()
            ->withBasicAuth($sid, $token)
            ->connectTimeout(min(2, max(1, $this->timeoutSeconds)))
            ->timeout($this->timeoutSeconds)
            ->withoutRedirecting()
            ->post($endpoint, $payload);

        if (! $response->successful()) {
            throw new RuntimeException('Twilio SMS API request failed with HTTP status '.$response->status().'.');
        }

        $data = $response->json();
        $providerMessageId = is_array($data) && isset($data['sid']) && is_string($data['sid']) && $data['sid'] !== ''
            ? $data['sid']
            : null;

        return new SmsSendResult(
            accepted: true,
            providerMessageId: $providerMessageId,
            driver: 'twilio',
        );
    }

    private function isAllowedUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = $parts['host'] ?? null;
        if (! is_string($host) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        if ($scheme === 'https') {
            return true;
        }

        if ($scheme === 'http') {
            $env = strtolower(DevToolsGate::currentEnvironment(IlluminateContainer::getInstance()));

            return in_array($env, ['local', 'testing'], true);
        }

        return false;
    }
}
