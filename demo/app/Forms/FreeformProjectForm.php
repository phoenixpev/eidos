<?php

declare(strict_types=1);

namespace App\Forms;

use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Forms\FormConfig;

final class FreeformProjectForm extends ViewAndFreeformForm
{
    public function id(): string
    {
        return 'freeform-project-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/view-and-freeform', 'POST')
            ->mode(FormMode::Freeform)
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: false)
            ->autosave(enabled: false);
    }
}
