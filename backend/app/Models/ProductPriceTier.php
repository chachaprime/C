<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductPriceTier extends Model
{
    use SoftDeletes;

    protected $fillable = ['product_id', 'minimum_quantity', 'unit_price'];

    protected function casts(): array
    {
        return [
            'minimum_quantity' => 'integer',
            'unit_price' => 'decimal:2',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
