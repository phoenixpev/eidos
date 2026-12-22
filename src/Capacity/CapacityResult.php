<?php

declare(strict_types=1);

namespace Eidos\Forms\Capacity;

final readonly class CapacityResult
{
    /**
     * @param  array<string, list<CapacityClaim>>  $confirmedByField
     * @param  array<string, list<CapacityClaim>>  $waitlistedByField
     */
    public function __construct(
        private array $confirmedByField = [],
        private array $waitlistedByField = [],
    ) {}

    /**
     * @return list<CapacityClaim>
     */
    public function confirmed(string $field): array
    {
        return $this->confirmedByField[$field] ?? [];
    }

    /**
     * @return list<CapacityClaim>
     */
    public function waitlisted(string $field): array
    {
        return $this->waitlistedByField[$field] ?? [];
    }

    /**
     * @return list<CapacityClaim>
     */
    public function allConfirmed(): array
    {
        $all = [];
        foreach ($this->confirmedByField as $claims) {
            foreach ($claims as $claim) {
                $all[] = $claim;
            }
        }

        return $all;
    }

    /**
     * @return list<CapacityClaim>
     */
    public function allWaitlisted(): array
    {
        $all = [];
        foreach ($this->waitlistedByField as $claims) {
            foreach ($claims as $claim) {
                $all[] = $claim;
            }
        }

        return $all;
    }

    public function hasWaitlisted(?string $field = null): bool
    {
        if ($field !== null) {
            return ($this->waitlistedByField[$field] ?? []) !== [];
        }

        return $this->allWaitlisted() !== [];
    }

    /**
     * Canonical `form_submissions.meta.capacity` payload (no claimant PII or hold tokens).
     *
     * @return array{claims: list<array{pool_key: string, option_value: string, qty: int}>}
     */
    public function toSubmissionMeta(): array
    {
        $claims = [];
        foreach ([...$this->allConfirmed(), ...$this->allWaitlisted()] as $claim) {
            $claims[] = [
                'pool_key' => $claim->poolKey,
                'option_value' => $claim->optionValue,
                'qty' => $claim->quantity,
            ];
        }

        return ['claims' => $claims];
    }
}
