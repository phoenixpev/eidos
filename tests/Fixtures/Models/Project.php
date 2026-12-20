<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class Project extends Model
{
    protected $table = 'projects';

    protected $guarded = [];

    /**
     * @return HasOne<Profile, $this>
     */
    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class, 'project_id');
    }

    /**
     * @return HasMany<LineItem, $this>
     */
    public function lineItems(): HasMany
    {
        return $this->hasMany(LineItem::class, 'project_id')->orderBy('sort_order');
    }

    /**
     * @return BelongsToMany<Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'project_tag', 'project_id', 'tag_id');
    }

    /**
     * @return BelongsToMany<TestUser, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(TestUser::class, 'project_members', 'project_id', 'test_user_id')
            ->withPivot(['role', 'position'])
            ->orderByPivot('position');
    }
}
