<?php

namespace App\Models;

use App\Casts\DateOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change to the pantry, with what was there before it.
 */
class PantryEvent extends Model
{
    use HasUuids;

    public const PURCHASE = 'purchase';

    public const USED = 'used';

    public const ADJUST = 'adjust';

    public const DISCARD = 'discard';

    protected $fillable = [
        'ingredient_id', 'barcode', 'event_type', 'delta_quantity', 'unit',
        'quantity_before', 'had_stock_before', 'expires_on_before', 'note', 'undone_at',
    ];

    protected function casts(): array
    {
        return [
            'delta_quantity' => 'float',
            'quantity_before' => 'float',
            'had_stock_before' => 'boolean',
            'expires_on_before' => DateOnly::class,
            'undone_at' => 'datetime',
        ];
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}
