<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

final class Tag extends Model
{
    protected $table = 'tags';

    protected $guarded = [];
}
