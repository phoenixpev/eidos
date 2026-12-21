<?php

declare(strict_types=1);

namespace Eidos\Forms\Collaboration;

use Carbon\CarbonImmutable;
use DateTimeInterface;

final readonly class DraftHandoffRecord
{
    public function __construct(
        public string $id,
        public ?string $tenantId,
        public string $draftId,
        public string $formKey,
        public ?string $stage,
        public string $fromOwnerKey,
        public ?string $toOwnerKey,
        public ?string $toRole,
        public string $expiresAt,
        public ?string $claimedAt,
        public string $createdAt,
        public ?string $subjectId = null,
    ) {}

    public function isExpired(?DateTimeInterface $now = null): bool
    {
        $reference = $now !== null
            ? CarbonImmutable::instance($now)->setTimezone('UTC')
            : CarbonImmutable::now('UTC');

        return CarbonImmutable::parse($this->expiresAt, 'UTC')
            ->setTimezone('UTC')
            ->lessThanOrEqualTo($reference);
    }

    public function isClaimed(): bool
    {
        return $this->claimedAt !== null && $this->claimedAt !== '';
    }

    /**
     * @return array{
     *     id: string,
     *     tenantId: string|null,
     *     draftId: string,
     *     formKey: string,
     *     subjectId: string|null,
     *     stage: string|null,
     *     fromOwnerKey: string,
     *     toOwnerKey: string|null,
     *     toRole: string|null,
     *     expiresAt: string,
     *     claimedAt: string|null,
     *     createdAt: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'draftId' => $this->draftId,
            'formKey' => $this->formKey,
            'subjectId' => $this->subjectId,
            'stage' => $this->stage,
            'fromOwnerKey' => $this->fromOwnerKey,
            'toOwnerKey' => $this->toOwnerKey,
            'toRole' => $this->toRole,
            'expiresAt' => $this->expiresAt,
            'claimedAt' => $this->claimedAt,
            'createdAt' => $this->createdAt,
        ];
    }
}
