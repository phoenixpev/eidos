<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class DemoTag extends Model
{
    protected $table = 'demo_tags';

    /** @var list<string> */
    protected $fillable = [
        'name',
        'slug',
        'color',
        'description',
    ];

    /**
     * @return BelongsToMany<DemoProject, $this>
     */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(DemoProject::class, 'demo_project_tag', 'tag_id', 'project_id');
    }
}
