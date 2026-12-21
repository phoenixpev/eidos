<?php

declare(strict_types=1);

namespace App\Plugins;

use App\Fields\StarRatingField;
use Eidos\Forms\Contracts\FormPluginContract;
use Eidos\Forms\FormBuilderRegistry;

final class DemoShowcasePlugin implements FormPluginContract
{
    public function id(): string
    {
        return 'demo-showcase';
    }

    public function register(FormBuilderRegistry $registry): void
    {
        $registry->registerField('star-rating', StarRatingField::class);
    }

    public function boot(FormBuilderRegistry $registry): void {}
}
