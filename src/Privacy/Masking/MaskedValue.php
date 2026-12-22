<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Masking;

use JsonSerializable;

final readonly class MaskedValue implements JsonSerializable
{
    public function __construct(
        public string $maskToken,
        public string $display,
        public bool $masked = true,
    ) {}

    public static function isMaskedPayload(mixed $value): bool
    {
        return is_array($value)
            && ($value['$masked'] ?? null) === true
            && isset($value['maskToken'])
            && is_string($value['maskToken'])
            && $value['maskToken'] !== '';
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        if (! self::isMaskedPayload($data)) {
            return null;
        }

        /** @var string $token */
        $token = $data['maskToken'];
        $display = isset($data['display']) && is_string($data['display']) ? $data['display'] : '••••••••';

        return new self(maskToken: $token, display: $display);
    }

    /**
     * @return array{'$masked': true, maskToken: string, display: string}
     */
    public function toArray(): array
    {
        return [
            '$masked' => true,
            'maskToken' => $this->maskToken,
            'display' => $this->display,
        ];
    }

    /**
     * @return array{'$masked': true, maskToken: string, display: string}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
