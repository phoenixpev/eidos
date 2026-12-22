<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class CapacityChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    public function __construct(
        public string $poolKey,
        public string $optionValue,
        public string $state,
        public ?int $remaining = null,
        public ?string $tenantId = null,
    ) {}

    public function broadcastWhen(): bool
    {
        if (! function_exists('config')) {
            return false;
        }

        return config('form-builder.capacity.broadcast', false) === true;
    }

    /**
     * @return list<Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new Channel(self::channelName($this->poolKey, $this->tenantId)),
        ];
    }

    public function broadcastAs(): string
    {
        return 'CapacityChanged';
    }

    /**
     * @return array{poolKey: string, optionValue: string, state: string, remaining: int|null}
     */
    public function broadcastWith(): array
    {
        return [
            'poolKey' => $this->poolKey,
            'optionValue' => $this->optionValue,
            'state' => $this->state,
            'remaining' => $this->remaining,
        ];
    }

    public static function channelName(string $poolKey, ?string $tenantId = null): string
    {
        $scope = ($tenantId !== null && $tenantId !== '')
            ? (preg_replace('/[^A-Za-z0-9._-]/', '_', $tenantId) ?? '_global')
            : '_global';

        return 'form-builder.capacity.'.$scope.'.'.sha1($poolKey);
    }

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'pool_key' => $this->poolKey,
            'option_value' => $this->optionValue,
            'state' => $this->state,
            'remaining' => $this->remaining,
            'tenant_id' => $this->tenantId,
        ];
    }
}
