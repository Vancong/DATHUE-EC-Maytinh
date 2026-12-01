<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiDemoDailySale extends Model
{
    use HasFactory;

    protected $table = 'ai_demo_daily_sales';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'product_id',
        'sale_date',
        'quantity_sold',
        'selling_price',
        'discount_amount',
        'discount_rate',
        'is_promotion',
        'data_source',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sale_date' => 'date',
            'quantity_sold' => 'integer',
            'selling_price' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'discount_rate' => 'decimal:4',
            'is_promotion' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
