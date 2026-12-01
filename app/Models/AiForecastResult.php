<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiForecastResult extends Model
{
    use HasFactory;

    protected $table = 'ai_forecast_results';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'forecast_run_id',
        'product_id',
        'forecast_date',
        'horizon_day',
        'predicted_quantity',
        'actual_quantity',
        'lower_bound',
        'upper_bound',
        'confidence_note',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'forecast_date' => 'date',
            'horizon_day' => 'integer',
            'predicted_quantity' => 'decimal:2',
            'actual_quantity' => 'decimal:2',
            'lower_bound' => 'decimal:2',
            'upper_bound' => 'decimal:2',
        ];
    }

    public function forecastRun(): BelongsTo
    {
        return $this->belongsTo(AiForecastRun::class, 'forecast_run_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
