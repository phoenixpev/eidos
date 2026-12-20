<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class DemoLineItem extends Model
{
    protected $table = 'demo_line_items';

    /** @var list<string> */
    protected $fillable = [
        'project_id',
        'title',
        'category',
        'quantity',
        'unit_price_cents',
        'allocation_percent',
        'notes',
        'sort_order',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price_cents' => 'integer',
            'allocation_percent' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<DemoProject, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(DemoProject::class, 'project_id');
    }
}
