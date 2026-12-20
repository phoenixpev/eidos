<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class DemoProject extends Model
{
    protected $table = 'demo_projects';

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'name',
        'code',
        'status',
        'description',
        'country_id',
        'region_id',
        'city_id',
        'budget_cents',
        'start_date',
        'end_date',
        'priority',
        'is_featured',
        'metadata',
        'version',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'budget_cents' => 'integer',
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'is_featured' => 'boolean',
            'metadata' => 'array',
            'version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<DemoCountry, $this>
     */
    public function country(): BelongsTo
    {
        return $this->belongsTo(DemoCountry::class, 'country_id');
    }

    /**
     * @return BelongsTo<DemoRegion, $this>
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(DemoRegion::class, 'region_id');
    }

    /**
     * @return BelongsTo<DemoCity, $this>
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(DemoCity::class, 'city_id');
    }

    /**
     * @return HasMany<DemoLineItem, $this>
     */
    public function lineItems(): HasMany
    {
        return $this->hasMany(DemoLineItem::class, 'project_id')->orderBy('sort_order');
    }

    /**
     * @return BelongsToMany<DemoTag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(DemoTag::class, 'demo_project_tag', 'project_id', 'tag_id');
    }
}
