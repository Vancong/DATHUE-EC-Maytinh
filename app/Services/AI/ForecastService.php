<?php

namespace App\Services\AI;

use App\Models\AiForecastResult;
use App\Models\AiForecastRun;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ForecastService
{
    public function __construct(
        protected AIServiceClient $aiClient,
        protected InventoryRecommendationService $recommendationService
    ) {}

    /**
     * Gather data readiness statistics directly from real MySQL orders (`order_status = 'delivered'`).
     *
     * @return array<string, mixed>
     */
    public function getDataReadiness(): array
    {
        $activeProducts = Product::where('is_active', true)->count();
        $realDeliveredOrders = Order::where('order_status', 'delivered')->count();

        $realDeliveredLines = OrderItem::whereHas('order', static function ($q): void {
            $q->where('order_status', 'delivered');
        })->count();

        $realSoldUnits = (int) OrderItem::whereHas('order', static function ($q): void {
            $q->where('order_status', 'delivered');
        })->sum('quantity');

        $minSaleEvents = (int) config('ai.min_real_sale_events', 60);

        return [
            'active_products' => $activeProducts,
            'real_delivered_orders' => $realDeliveredOrders,
            'real_delivered_lines' => $realDeliveredLines,
            'real_sold_units' => $realSoldUnits,
            'real_sufficient' => $realDeliveredLines >= $minSaleEvents,
        ];
    }

    /**
     * Gather AI Dashboard overview safely (gracefully handles offline service or untrained model).
     *
     * @return array<string, mixed>
     */
    public function getDashboardData(int $horizonDays = 7): array
    {
        $horizonDays = in_array($horizonDays, [7, 30], true) ? $horizonDays : 7;
        $health = $this->aiClient->health();
        $dataReadiness = $this->getDataReadiness();
        $recentRuns = AiForecastRun::with('triggeredByUser')->latest()->take(10)->get();

        if (! $health['online']) {
            return [
                'service_online' => false,
                'model_status' => 'offline',
                'health' => $health,
                'training_info' => [],
                'data_readiness' => $dataReadiness,
                'batch' => null,
                'recommendations' => null,
                'recent_runs' => $recentRuns,
                'api_error' => $health['message'],
                'horizon_days' => $horizonDays,
            ];
        }

        $statusRes = $this->aiClient->getTrainingStatus();
        $trainingInfo = $statusRes['success'] ? $statusRes['data'] : [];
        $modelStatus = (string) ($trainingInfo['status'] ?? ($health['model_ready'] ? 'ready' : 'untrained'));
        $apiError = $statusRes['success'] ? null : $statusRes['message'];

        $batch = null;
        $recommendations = null;

        if ($modelStatus === 'ready') {
            $batchRes = $this->aiClient->predictBatch($horizonDays, null, 'auto');
            if ($batchRes['success']) {
                $batch = $batchRes['data'];
            } else {
                $apiError = $batchRes['message'];
            }

            $recRes = $this->recommendationService->getRecommendations($horizonDays);
            if ($recRes['success']) {
                $recommendations = $recRes['data'];
            }
        }

        return [
            'service_online' => true,
            'model_status' => $modelStatus,
            'health' => $health,
            'training_info' => $trainingInfo,
            'data_readiness' => $dataReadiness,
            'batch' => $batch,
            'recommendations' => $recommendations,
            'recent_runs' => $recentRuns,
            'api_error' => $apiError,
            'horizon_days' => $horizonDays,
        ];
    }

    /**
     * Trigger model training via FastAPI and persist training metadata into `ai_forecast_runs`.
     *
     * @return array<string, mixed>
     */
    public function trainModel(string $dataSource = 'auto', int $lookbackDays = 180, ?int $userId = null): array
    {
        $startedAt = Carbon::now();
        $run = AiForecastRun::create([
            'run_code' => $this->generateRunCode('TRN'),
            'forecast_type' => 'training',
            'forecast_days' => 7,
            'training_data_source' => $dataSource,
            'status' => 'running',
            'training_started_at' => $startedAt,
            'triggered_by' => $userId,
        ]);

        $res = $this->aiClient->trainModel($dataSource, $lookbackDays);

        if (! $res['success']) {
            $failedStatus = $res['error_code'] === 'insufficient_data' ? 'insufficient_data' : 'failed';
            $run->update([
                'status' => $failedStatus,
                'error_message' => $res['message'],
                'completed_at' => Carbon::now(),
            ]);

            return $res;
        }

        $data = $res['data'];
        $run->update([
            'model_version' => $data['model_version'] ?? null,
            'model_algorithm' => $data['algorithm'] ?? 'xgboost_regressor',
            'training_data_source' => $data['training_data_source'] ?? $dataSource,
            'data_start_date' => $data['data_start_date'] ?? null,
            'data_end_date' => $data['data_end_date'] ?? null,
            'total_records' => (int) (($data['train_rows'] ?? 0) + ($data['val_rows'] ?? 0) + ($data['test_rows'] ?? 0)),
            'total_products' => (int) ($data['total_products'] ?? 0),
            'status' => 'completed',
            'metrics' => [
                'test_metrics' => $data['test_metrics'] ?? null,
                'baseline_ma7_metrics' => $data['baseline_ma7_metrics'] ?? null,
                'baseline_lag7_metrics' => $data['baseline_lag7_metrics'] ?? null,
                'beats_baseline_ma7' => $data['beats_baseline_ma7'] ?? null,
                'training_duration_ms' => $data['training_duration_ms'] ?? null,
            ],
            'completed_at' => Carbon::now(),
        ]);

        return $res;
    }

    /**
     * Execute batch demand forecast (7 or 30 days) and persist results into `ai_forecast_runs` & `ai_forecast_results`.
     *
     * @return array<string, mixed>
     */
    public function runAndSaveBatchForecast(int $horizonDays = 7, ?int $userId = null, string $dataSource = 'auto'): array
    {
        $horizonDays = in_array($horizonDays, [7, 30], true) ? $horizonDays : 7;
        $startedAt = Carbon::now();

        $res = $this->aiClient->predictBatch($horizonDays, null, $dataSource);
        if (! $res['success']) {
            return $res;
        }

        $payload = $res['data'];
        $forecasts = $payload['forecasts'] ?? [];

        $run = DB::transaction(function () use ($payload, $forecasts, $horizonDays, $startedAt, $userId): AiForecastRun {
            $run = AiForecastRun::create([
                'run_code' => $this->generateRunCode('BFC'),
                'model_version' => $payload['model_version'] ?? null,
                'model_algorithm' => 'xgboost_regressor',
                'forecast_type' => 'batch_forecast',
                'forecast_days' => $horizonDays,
                'training_data_source' => $payload['training_data_source'] ?? 'demo_dataset',
                'total_records' => count($forecasts) * $horizonDays,
                'total_products' => count($forecasts),
                'status' => 'completed',
                'metrics' => [
                    'total_predicted_demand' => $payload['total_predicted_demand'] ?? 0,
                ],
                'training_started_at' => $startedAt,
                'completed_at' => Carbon::now(),
                'triggered_by' => $userId,
            ]);

            $now = Carbon::now();
            $rows = [];
            foreach ($forecasts as $productForecast) {
                $pid = (int) $productForecast['product_id'];
                foreach ($productForecast['forecast_series'] ?? [] as $pt) {
                    $rows[] = [
                        'forecast_run_id' => $run->id,
                        'product_id' => $pid,
                        'forecast_date' => $pt['date'],
                        'horizon_day' => (int) ($pt['horizon_day'] ?? 1),
                        'predicted_quantity' => (float) $pt['predicted_quantity'],
                        'actual_quantity' => null,
                        'lower_bound' => isset($pt['lower_bound']) ? (float) $pt['lower_bound'] : null,
                        'upper_bound' => isset($pt['upper_bound']) ? (float) $pt['upper_bound'] : null,
                        'confidence_note' => $pt['confidence_note'] ?? null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    if (count($rows) >= 300) {
                        AiForecastResult::insert($rows);
                        $rows = [];
                    }
                }
            }

            if (! empty($rows)) {
                AiForecastResult::insert($rows);
            }

            return $run;
        });

        $res['run'] = $run;

        return $res;
    }

    /**
     * Predict demand for a single product (7 or 30 days) and optionally persist run.
     *
     * @return array<string, mixed>
     */
    public function predictSingleProduct(
        int $productId,
        int $horizonDays = 7,
        bool $persist = false,
        ?int $userId = null
    ): array {
        $horizonDays = in_array($horizonDays, [7, 30], true) ? $horizonDays : 7;
        $startedAt = Carbon::now();
        $res = $this->aiClient->predictProduct($productId, $horizonDays, 'auto');

        if (! $res['success'] || ! $persist) {
            return $res;
        }

        $payload = $res['data'];
        $fc = $payload['forecast'] ?? null;

        if (is_array($fc)) {
            DB::transaction(function () use ($payload, $fc, $productId, $horizonDays, $startedAt, $userId): void {
                $run = AiForecastRun::create([
                    'run_code' => $this->generateRunCode('SFC'),
                    'model_version' => $payload['model_version'] ?? null,
                    'model_algorithm' => 'xgboost_regressor',
                    'forecast_type' => 'single_forecast',
                    'forecast_days' => $horizonDays,
                    'training_data_source' => $payload['training_data_source'] ?? 'demo_dataset',
                    'total_records' => count($fc['forecast_series'] ?? []),
                    'total_products' => 1,
                    'status' => 'completed',
                    'metrics' => [
                        'product_id' => $productId,
                        'sku' => $fc['sku'] ?? null,
                        'total_predicted_demand' => $fc['total_predicted_demand'] ?? 0,
                    ],
                    'training_started_at' => $startedAt,
                    'completed_at' => Carbon::now(),
                    'triggered_by' => $userId,
                ]);

                $now = Carbon::now();
                $rows = [];
                foreach ($fc['forecast_series'] ?? [] as $pt) {
                    $rows[] = [
                        'forecast_run_id' => $run->id,
                        'product_id' => $productId,
                        'forecast_date' => $pt['date'],
                        'horizon_day' => (int) ($pt['horizon_day'] ?? 1),
                        'predicted_quantity' => (float) $pt['predicted_quantity'],
                        'actual_quantity' => null,
                        'lower_bound' => isset($pt['lower_bound']) ? (float) $pt['lower_bound'] : null,
                        'upper_bound' => isset($pt['upper_bound']) ? (float) $pt['upper_bound'] : null,
                        'confidence_note' => $pt['confidence_note'] ?? null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if (! empty($rows)) {
                    AiForecastResult::insert($rows);
                }
            });
        }

        return $res;
    }

    /**
     * @return array<string, mixed>
     */
    public function getModelEvaluation(): array
    {
        $health = $this->aiClient->health();
        if (! $health['online']) {
            return [
                'online' => false,
                'model_status' => 'offline',
                'health' => $health,
                'evaluation' => null,
                'message' => $health['message'],
            ];
        }

        $evalRes = $this->aiClient->getEvaluationMetrics();
        if (! $evalRes['success']) {
            return [
                'online' => true,
                'model_status' => 'error',
                'health' => $health,
                'evaluation' => null,
                'message' => $evalRes['message'],
            ];
        }

        $evalData = $evalRes['data'];

        return [
            'online' => true,
            'model_status' => (string) ($evalData['status'] ?? ($health['model_ready'] ? 'ready' : 'untrained')),
            'health' => $health,
            'evaluation' => $evalData,
            'message' => null,
        ];
    }

    public function getRunHistory(int $perPage = 15): LengthAwarePaginator
    {
        return AiForecastRun::with('triggeredByUser')
            ->withCount('results')
            ->latest()
            ->paginate($perPage);
    }

    protected function generateRunCode(string $prefix): string
    {
        return $prefix.'-'.date('Ymd').'-'.strtoupper(Str::random(5));
    }
}
