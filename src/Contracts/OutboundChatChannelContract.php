<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Illuminate\Notifications\Notification;

/**
 * Contract for outbound chat notification channels (e.g. Slack Block Kit, Teams Workflows Adaptive Card).
 *
 * Implementations must validate webhook URLs via SSRF guards (disallowing retired Office 365
 * incoming connector URLs), escape untrusted field values for the target sink, enforce timeouts,
 * and route through outbound delivery logging when enabled.
 */
interface OutboundChatChannelContract
{
    /**
     * Return the canonical Laravel notification channel name (e.g. 'slack_webhook', 'teams').
     */
    public function channelName(): string;

    /**
     * Deliver a notification sent via Laravel's notification channel pipeline.
     */
    public function send(object $notifiable, Notification $notification): void;

    /**
     * Deliver a pre-rendered outbound chat notification payload to a target webhook URL.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $context
     */
    public function sendPayload(string $webhookUrl, array $payload, array $context = []): void;
}
