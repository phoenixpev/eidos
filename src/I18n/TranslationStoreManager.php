<?php

declare(strict_types=1);

namespace Eidos\Forms\I18n;

use Eidos\Forms\Contracts\TranslationStoreContract;
use Illuminate\Support\Manager;

final class TranslationStoreManager extends Manager
{
    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.i18n.store', 'lang_files');

        return is_string($driver) && trim($driver) !== '' ? trim($driver) : 'lang_files';
    }

    public function createLangFilesDriver(): TranslationStoreContract
    {
        return new LangFilesTranslationStore($this->container);
    }

    public function createDatabaseDriver(): TranslationStoreContract
    {
        return new DatabaseTranslationStore;
    }
}
