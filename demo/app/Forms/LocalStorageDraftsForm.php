<?php

declare(strict_types=1);

namespace App\Forms;

use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Forms\FormConfig;

final class LocalStorageDraftsForm extends DraftsAndAutosaveForm
{
    public function id(): string
    {
        return 'drafts-autosave-local-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/drafts-and-autosave', 'POST')
            ->mode(FormMode::SinglePage)
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: true, driver: 'database', ttlDays: 7, purgeOnSubmit: true)
            ->autosave(enabled: true, driver: 'local_storage', debounceMs: 600, ttlHours: 24, purgeOnSubmit: true);
    }
}
