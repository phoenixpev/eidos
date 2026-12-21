<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Persistence\FormTransactionManager;
use Eidos\Forms\Persistence\Media\MediaReference;
use Eidos\Forms\Persistence\Media\MediaUploadMeta;
use Illuminate\Database\Eloquent\Model;

interface MediaLibraryAdapterContract
{
    public function name(): string;

    public function store(
        string $sourcePath,
        MediaUploadMeta $meta,
        ?Model $model = null,
        ?FormTransactionManager $transactions = null,
    ): MediaReference;

    public function delete(MediaReference $reference): bool;
}
