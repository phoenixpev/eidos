<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Forms\AbstractForm;
use Illuminate\Http\Request;

interface HeadlessClientVerifierContract
{
    /**
     * Verify client attestation (e.g. Play Integrity or App Attest) for headless guest requests.
     */
    public function verify(Request $request, AbstractForm $form): bool;
}
