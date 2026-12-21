<?php

declare(strict_types=1);

namespace Eidos\Forms\Compliance;

final readonly class ConsentSnapshot
{
    /**
     * @param  list<array{field: string, accepted: bool, wording: string, label: string|null}>  $consents
     */
    public function __construct(
        public string $id,
        public int|string|null $tenantId,
        public string $formKey,
        public string $formClass,
        public int $formVersion,
        public ?string $subjectType,
        public int|string|null $subjectId,
        public string $ownerKey,
        public ?string $idempotencyKey,
        public string $ipHash,
        public ?string $userAgent,
        public array $consents,
        public string $submittedAtUtc,
    ) {}

    /**
     * @return array{
     *     id: string,
     *     tenantId: int|string|null,
     *     formKey: string,
     *     formClass: string,
     *     formVersion: int,
     *     subjectType: string|null,
     *     subjectId: int|string|null,
     *     ownerKey: string,
     *     idempotencyKey: string|null,
     *     ipHash: string,
     *     userAgent: string|null,
     *     consents: list<array{field: string, accepted: bool, wording: string, label: string|null}>,
     *     submittedAtUtc: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'formKey' => $this->formKey,
            'formClass' => $this->formClass,
            'formVersion' => $this->formVersion,
            'subjectType' => $this->subjectType,
            'subjectId' => $this->subjectId,
            'ownerKey' => $this->ownerKey,
            'idempotencyKey' => $this->idempotencyKey,
            'ipHash' => $this->ipHash,
            'userAgent' => $this->userAgent,
            'consents' => $this->consents,
            'submittedAtUtc' => $this->submittedAtUtc,
        ];
    }
}
