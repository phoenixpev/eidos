<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum FormMode: string
{
    case SinglePage = 'single_page';
    case MultiStep = 'multi_step';
    case Modal = 'modal';
    case SlideOver = 'slide_over';
    case View = 'view';
    case Freeform = 'freeform';
    case Filter = 'filter';
    case BulkEdit = 'bulk_edit';
    case Conversational = 'conversational';
    case Comparison = 'comparison';
    case TaskList = 'task_list';
}
