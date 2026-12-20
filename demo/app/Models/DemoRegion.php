<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class DemoRegion extends Model
{
    protected $table = 'demo_regions';

    /** @var list<string> */
    protected $fillable = [
        'country_id',
        'code',
        'name',
    ];

    /**
     * @return BelongsTo<DemoCountry, $this>
     */
    public function country(): BelongsTo
    {
        return $this->belongsTo(DemoCountry::class, 'country_id');
    }

    /**
     * @return HasMany<DemoCity, $this>
     */
    public function cities(): HasMany
    {
        return $this->hasMany(DemoCity::class, 'region_id');
    }
}
