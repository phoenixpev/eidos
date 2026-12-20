<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class LineItem extends Model
{
    protected $table = 'line_items';

    protected $guarded = [];

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }
}
