<?php

return [

    /*
    |--------------------------------------------------------------------------
    | TechStore Python AI Forecasting Service Connection
    |--------------------------------------------------------------------------
    */

    'service_url' => env('AI_SERVICE_URL', 'http://127.0.0.1:8001'),
    'service_token' => env('AI_SERVICE_TOKEN', 'techstore-internal-ai-secret-token-2026'),
    'timeout' => (int) env('AI_SERVICE_TIMEOUT', 30),
    'training_timeout' => (int) env('AI_SERVICE_TRAINING_TIMEOUT', 120),

    /*
    |--------------------------------------------------------------------------
    | Data Source Selection Thresholds
    |--------------------------------------------------------------------------
    |
    | Minimum history requirements for training directly on real delivered orders.
    | When real orders do not yet meet these thresholds, the system recommends
    | or falls back (when source = 'auto') to the marked Demo Forecast Dataset.
    |
    */

    'min_real_days' => 45,
    'min_real_sale_events' => 60,

    /*
    |--------------------------------------------------------------------------
    | Default Inventory Planning Policy (Editable Assumptions)
    |--------------------------------------------------------------------------
    |
    | Note: Because the current suppliers schema does not store per-supplier
    | lead_time_days, these values are explicit system-level assumptions that
    | administrators can adjust in the AI Inventory Recommendation settings.
    |
    */

    'inventory_policy' => [
        'lead_time_days' => (int) env('AI_DEFAULT_LEAD_TIME_DAYS', 5),
        'safety_stock_days' => (int) env('AI_DEFAULT_SAFETY_STOCK_DAYS', 2),
        'service_level_z' => (float) env('AI_SERVICE_LEVEL_Z', 1.65),
        'overstock_days_threshold' => (int) env('AI_OVERSTOCK_DAYS_THRESHOLD', 75),
        'is_assumption' => true,
    ],

    'policy_storage_path' => storage_path('app/ai_inventory_policy.json'),

];
