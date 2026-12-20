<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Forms;

use Eidos\Forms\Forms\HandlesFormSubmission;
use Illuminate\Http\Request;

final class HandlesSubmissionController
{
    use HandlesFormSubmission;

    public function storeOnboarding(Request $request): mixed
    {
        return $this->handleFormSubmission(OnboardingWizardForm::make(), $request);
    }

    public function storeSecondary(Request $request): mixed
    {
        return $this->handleFormSubmission(SecondaryValidationForm::make(), $request);
    }
}
