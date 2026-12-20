<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class DemoCity extends Model
{
    protected $table = 'demo_cities';

    /** @var list<string> */
    protected $fillable = [
        'region_id',
        'name',
        'postal_code',
        'population',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'population' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<DemoRegion, $this>
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(DemoRegion::class, 'region_id');
    }
}
