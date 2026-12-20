<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class DemoCountry extends Model
{
    protected $table = 'demo_countries';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'id',
        'code',
        'name',
        'currency',
    ];

    /**
     * @return HasMany<DemoRegion, $this>
     */
    public function regions(): HasMany
    {
        return $this->hasMany(DemoRegion::class, 'country_id');
    }
}
