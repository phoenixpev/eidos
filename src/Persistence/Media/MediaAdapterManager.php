<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence\Media;

use Eidos\Forms\Contracts\MediaLibraryAdapterContract;
use Illuminate\Support\Manager;

final class MediaAdapterManager extends Manager
{
    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.uploads.media_adapter', 'default');

        return is_string($driver) && $driver !== '' ? $driver : 'default';
    }

    public function createDefaultDriver(): MediaLibraryAdapterContract
    {
        $defaultDisk = $this->config->get('filesystems.default', 'local');
        $disk = is_string($defaultDisk) && $defaultDisk !== '' ? $defaultDisk : 'local';

        return new DefaultStorageMediaAdapter(defaultDisk: $disk);
    }

    public function createSpatieDriver(): MediaLibraryAdapterContract
    {
        $defaultCollection = $this->config->get('form-builder.uploads.spatie_collection', 'default');
        $collection = is_string($defaultCollection) && $defaultCollection !== '' ? $defaultCollection : 'default';

        $mediaModel = $this->config->get('media-library.media_model', SpatieMediaLibraryAdapter::DEFAULT_MEDIA_MODEL);
        $mediaModelClass = is_string($mediaModel) && $mediaModel !== ''
            ? $mediaModel
            : SpatieMediaLibraryAdapter::DEFAULT_MEDIA_MODEL;

        return new SpatieMediaLibraryAdapter(
            defaultCollection: $collection,
            mediaModelClass: $mediaModelClass,
        );
    }
}
