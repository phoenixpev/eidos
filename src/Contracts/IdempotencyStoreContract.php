<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Persistence\IdempotencyClaim;
use Eidos\Forms\Persistence\IdempotencyKey;
use Eidos\Forms\Persistence\StoredResponse;

interface IdempotencyStoreContract
{
    public function claim(IdempotencyKey $key, string $fingerprint): IdempotencyClaim;

    public function complete(IdempotencyKey $key, StoredResponse $response, ?string $submissionId = null): void;

    public function release(IdempotencyKey $key): void;
}
