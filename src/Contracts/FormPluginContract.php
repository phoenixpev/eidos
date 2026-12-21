<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\FormBuilderRegistry;

interface FormPluginContract
{
    public function id(): string;

    public function register(FormBuilderRegistry $registry): void;

    public function boot(FormBuilderRegistry $registry): void;
}
