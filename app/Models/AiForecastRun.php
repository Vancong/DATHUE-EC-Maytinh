<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiForecastRun extends Model
{
    use HasFactory;

    protected $table = 'ai_forecast_runs';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'run_code',
        'model_version',
        'model_algorithm',
        'forecast_type',
        'forecast_days',
        'training_data_source',
        'data_start_date',
        'data_end_date',
        'total_records',
        'total_products',
        'status',
        'metrics',
        'error_message',
        'training_started_at',
        'completed_at',
        'triggered_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'forecast_days' => 'integer',
            'data_start_date' => 'date',
            'data_end_date' => 'date',
            'total_records' => 'integer',
            'total_products' => 'integer',
            'metrics' => 'array',
            'training_started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function results(): HasMany
    {
        return $this->hasMany(AiForecastResult::class, 'forecast_run_id');
    }

    public function triggeredByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }
}
