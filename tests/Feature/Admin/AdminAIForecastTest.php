<?php

namespace Tests\Feature\Admin;

use App\Models\AiDemoDailySale;
use App\Models\AiForecastResult;
use App\Models\AiForecastRun;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\AI\AIServiceClient;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\HistoricalOrderSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminAIForecastTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $customer;

    protected Product $product;

    protected string $tempPolicyPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempPolicyPath = sys_get_temp_dir().'/test_ai_policy_'.uniqid().'.json';
        Config::set('ai.service_url', 'http://127.0.0.1:8001');
        Config::set('ai.service_token', 'test-laravel-ai-token');
        Config::set('ai.policy_storage_path', $this->tempPolicyPath);

        $this->admin = User::create([
            'name' => 'AI Admin',
            'email' => 'aiadmin@techstore.vn',
            'role' => 'admin',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);

        $this->customer = User::create([
            'name' => 'Normal Buyer',
            'email' => 'buyer@techstore.vn',
            'role' => 'customer',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);

        $category = Category::create([
            'name' => 'Gaming Gear',
            'slug' => 'gaming-gear',
            'is_active' => true,
        ]);

        $brand = Brand::create([
            'name' => 'Logitech G',
            'slug' => 'logitech-g',
            'is_active' => true,
        ]);

        $this->product = Product::create([
            'name' => 'Logitech G Pro X Superlight 2',
            'slug' => 'logitech-g-pro-x-superlight-2',
            'sku' => 'GEAR-LOGI-SL2',
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'price' => 3890000,
            'sale_price' => 3290000,
            'stock_quantity' => 14,
            'min_stock' => 5,
            'sold_quantity' => 10,
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        if (is_file($this->tempPolicyPath)) {
            @unlink($this->tempPolicyPath);
        }

        parent::tearDown();
    }

    public function test_guest_and_customer_cannot_access_admin_ai_routes(): void
    {
        $getRoutes = [
            route('admin.ai.dashboard'),
            route('admin.ai.forecast'),
            route('admin.ai.recommendations'),
            route('admin.ai.evaluation'),
        ];

        foreach ($getRoutes as $url) {
            $this->get($url)->assertRedirect(route('admin.login'));
            $this->actingAs($this->customer)->get($url)->assertRedirect(route('admin.login'));
        }

        $this->actingAs($this->customer)
            ->post(route('admin.ai.train'), ['data_source' => 'auto'])
            ->assertRedirect(route('admin.login'));
    }

    public function test_ai_service_client_sends_internal_token_and_handles_timeout(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/api/v1/training/status' => function (Request $request) {
                $this->assertEquals('test-laravel-ai-token', $request->header('X-AI-Service-Token')[0] ?? null);

                return Http::response([
                    'status' => 'ready',
                    'model_version' => 'xgb-v20261201-test',
                ], 200);
            },
            'http://127.0.0.1:8001/api/v1/forecast/batch' => function () {
                throw new ConnectionException('cURL error 28: Operation timed out after 30000 milliseconds');
            },
        ]);

        $client = app(AIServiceClient::class);

        $statusRes = $client->getTrainingStatus();
        $this->assertTrue($statusRes['success']);
        $this->assertEquals('xgb-v20261201-test', $statusRes['data']['model_version']);

        $timeoutRes = $client->predictBatch(7);
        $this->assertFalse($timeoutRes['success']);
        $this->assertFalse($timeoutRes['online']);
        $this->assertEquals('timeout', $timeoutRes['error_code']);
    }

    public function test_ai_service_offline_degrades_gracefully_and_storefront_remains_online(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/*' => function () {
                throw new ConnectionException('cURL error 7: Failed to connect to 127.0.0.1 port 8001');
            },
        ]);

        // Admin AI Dashboard renders cleanly with Offline warning and no 500 error
        $aiDash = $this->actingAs($this->admin)->get(route('admin.ai.dashboard'));
        $aiDash->assertStatus(200);
        $aiDash->assertSee('Python AI Service (FastAPI) hiện đang ngoại tuyến');

        // Storefront continues to work 100% normally
        $this->get(route('home'))->assertStatus(200);
        $this->get(route('products.index'))->assertStatus(200);
    }

    public function test_untrained_model_renders_honest_empty_state_without_fake_predictions(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/health' => Http::response([
                'status' => 'ok',
                'service' => 'TechStore AI',
                'database_connected' => true,
                'model_ready' => false,
                'model_version' => null,
            ], 200),
            'http://127.0.0.1:8001/api/v1/training/status' => Http::response([
                'status' => 'untrained',
                'message' => 'Chưa có mô hình nào được huấn luyện.',
            ], 200),
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.ai.dashboard'));
        $response->assertStatus(200);
        $response->assertSee('Model chưa huấn luyện');
        $response->assertSee('Mô hình XGBoost chưa sẵn sàng dự báo');
        $response->assertSee('Chưa có kết quả dự báo vì mô hình chưa sẵn sàng');
    }

    public function test_admin_can_train_and_view_forecast_dashboard_and_product_detail(): void
    {
        $series7 = [];
        for ($i = 1; $i <= 7; $i++) {
            $series7[] = [
                'date' => now()->addDays($i)->toDateString(),
                'horizon_day' => $i,
                'predicted_quantity' => 3.5,
                'lower_bound' => 2.1,
                'upper_bound' => 4.9,
                'confidence_note' => 'xgboost_recursive',
            ];
        }

        $series30 = [];
        for ($i = 1; $i <= 30; $i++) {
            $series30[] = [
                'date' => now()->addDays($i)->toDateString(),
                'horizon_day' => $i,
                'predicted_quantity' => 3.4,
                'lower_bound' => 1.9,
                'upper_bound' => 5.0,
                'confidence_note' => 'xgboost_recursive',
            ];
        }

        $sampleItem7 = [
            'product_id' => $this->product->id,
            'sku' => $this->product->sku,
            'product_name' => $this->product->name,
            'category_id' => $this->product->category_id,
            'current_stock' => 14,
            'min_stock' => 5,
            'selling_price' => 3290000,
            'horizon_days' => 7,
            'total_predicted_demand' => 24.5,
            'avg_daily_demand' => 3.5,
            'recent_avg_daily_sales' => 3.1,
            'trend' => 'upward',
            'trend_pct' => 12.9,
            'risk_level' => 'CRITICAL',
            'history_days_available' => 180,
            'used_cold_start_fallback' => false,
            'historical_series' => [['date' => now()->subDay()->toDateString(), 'actual_quantity' => 3.0]],
            'forecast_series' => $series7,
        ];

        $sampleItem30 = array_merge($sampleItem7, [
            'horizon_days' => 30,
            'total_predicted_demand' => 102.0,
            'avg_daily_demand' => 3.4,
            'forecast_series' => $series30,
        ]);

        Http::fake([
            'http://127.0.0.1:8001/health' => Http::response([
                'status' => 'ok',
                'service' => 'TechStore AI',
                'database_connected' => true,
                'model_ready' => true,
                'model_version' => 'xgb-v20261201-120000',
                'trained_at' => now()->toIso8601String(),
            ], 200),
            'http://127.0.0.1:8001/api/v1/training/train' => Http::response([
                'status' => 'ready',
                'model_version' => 'xgb-v20261201-120000',
                'algorithm' => 'xgboost_poisson',
                'training_data_source' => 'demo_dataset',
                'data_start_date' => '2026-06-04',
                'data_end_date' => '2026-11-30',
                'train_rows' => 2375,
                'val_rows' => 513,
                'test_rows' => 513,
                'total_products' => 1,
                'training_duration_ms' => 2500,
                'test_metrics' => [
                    'mae' => 1.35,
                    'rmse' => 1.86,
                    'mape_nonzero' => 48.3,
                    'wape' => 44.6,
                    'sample_count' => 513,
                    'nonzero_actual_count' => 390,
                    'zero_actual_count' => 123,
                ],
            ], 200),
            'http://127.0.0.1:8001/api/v1/training/status' => Http::response([
                'status' => 'ready',
                'model_version' => 'xgb-v20261201-120000',
                'algorithm' => 'xgboost_poisson',
                'training_data_source' => 'demo_dataset',
            ], 200),
            'http://127.0.0.1:8001/api/v1/forecast/batch' => Http::response([
                'model_version' => 'xgb-v20261201-120000',
                'training_data_source' => 'demo_dataset',
                'horizon_days' => 7,
                'generated_at' => now()->toIso8601String(),
                'total_products' => 1,
                'total_predicted_demand' => 24.5,
                'forecasts' => [$sampleItem7],
            ], 200),
            'http://127.0.0.1:8001/api/v1/forecast/predict' => function (Request $req) use ($sampleItem7, $sampleItem30) {
                $h = (int) ($req['horizon_days'] ?? 7);

                return Http::response([
                    'model_version' => 'xgb-v20261201-120000',
                    'training_data_source' => 'demo_dataset',
                    'generated_at' => now()->toIso8601String(),
                    'forecast' => $h === 30 ? $sampleItem30 : $sampleItem7,
                ], 200);
            },
            'http://127.0.0.1:8001/api/v1/inventory/recommendations*' => Http::response([
                'model_version' => 'xgb-v20261201-120000',
                'training_data_source' => 'demo_dataset',
                'horizon_days' => 7,
                'policy_assumptions' => ['lead_time_days' => 5, 'safety_stock_days' => 2, 'is_assumption' => true],
                'summary' => ['CRITICAL' => 1, 'WARNING' => 0, 'NORMAL' => 0, 'OVERSTOCK' => 0, 'total_recommended_units' => 18],
                'items' => [[
                    'product_id' => $this->product->id,
                    'sku' => $this->product->sku,
                    'product_name' => $this->product->name,
                    'current_stock' => 14,
                    'min_stock' => 5,
                    'incoming_stock' => 0,
                    'horizon_days' => 7,
                    'forecast_demand' => 24.5,
                    'avg_daily_demand' => 3.5,
                    'lead_time_days' => 5,
                    'safety_stock' => 7,
                    'reorder_point' => 25,
                    'target_stock' => 32,
                    'recommended_import_quantity' => 18,
                    'days_of_supply' => 4.0,
                    'alert_level' => 'CRITICAL',
                    'explanation' => 'Nguy cơ thiếu hàng trước khi hàng về (CRITICAL).',
                ]],
            ], 200),
        ]);

        // 1. Trigger Train -> persists training run + initial batch run
        $trainResp = $this->actingAs($this->admin)->post(route('admin.ai.train'), [
            'data_source' => 'auto',
            'lookback_days' => 180,
        ]);
        $trainResp->assertRedirect(route('admin.ai.dashboard'));
        $this->assertDatabaseHas('ai_forecast_runs', [
            'forecast_type' => 'training',
            'model_version' => 'xgb-v20261201-120000',
            'status' => 'completed',
        ]);
        $this->assertEquals(7, AiForecastResult::count());

        // 2. View AI Dashboard
        $dashResp = $this->actingAs($this->admin)->get(route('admin.ai.dashboard'));
        $dashResp->assertStatus(200);
        $dashResp->assertSee('Logitech G Pro X Superlight 2');
        $dashResp->assertSee('xgb-v20261201-120000');

        // 3. View Product Forecast Detail (shows both 7d and 30d metrics)
        $detailResp = $this->actingAs($this->admin)->get(route('admin.ai.forecast', [
            'product_id' => $this->product->id,
            'horizon_days' => 7,
        ]));
        $detailResp->assertStatus(200);
        $detailResp->assertSee('24.5');
        $detailResp->assertSee('102.0');

        // 4. Persist single-product 30-day forecast
        $predResp = $this->actingAs($this->admin)->post(route('admin.ai.forecast.predict'), [
            'product_id' => $this->product->id,
            'horizon_days' => 30,
        ]);
        $predResp->assertSessionHas('success');
        $this->assertDatabaseHas('ai_forecast_runs', [
            'forecast_type' => 'single_forecast',
            'forecast_days' => 30,
        ]);
    }

    public function test_evaluation_and_recommendation_pages_never_modify_actual_stock(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/health' => Http::response([
                'status' => 'ok',
                'service' => 'TechStore AI',
                'database_connected' => true,
                'model_ready' => true,
                'model_version' => 'xgb-v20261201-eval',
            ], 200),
            'http://127.0.0.1:8001/api/v1/evaluation/metrics' => Http::response([
                'status' => 'ready',
                'model_version' => 'xgb-v20261201-eval',
                'algorithm' => 'xgboost_poisson',
                'trained_at' => now()->toIso8601String(),
                'training_duration_ms' => 2800,
                'training_data_source' => 'demo_dataset',
                'split_info' => [
                    'train_start' => '2026-06-04',
                    'train_end' => '2026-10-06',
                    'train_rows' => 2375,
                    'val_start' => '2026-10-07',
                    'val_end' => '2026-11-02',
                    'val_rows' => 513,
                    'test_start' => '2026-11-03',
                    'test_end' => '2026-11-30',
                    'test_rows' => 513,
                    'validation_mae' => 1.29,
                ],
                'xgboost_metrics' => ['mae' => 1.3522, 'rmse' => 1.8688, 'mape_nonzero' => 48.36, 'wape' => 44.67, 'sample_count' => 513, 'nonzero_actual_count' => 390, 'zero_actual_count' => 123],
                'baseline_ma7_metrics' => ['mae' => 1.4254, 'rmse' => 1.9597, 'mape_nonzero' => 55.03, 'wape' => 47.09, 'sample_count' => 513, 'nonzero_actual_count' => 390, 'zero_actual_count' => 123],
                'baseline_lag7_metrics' => ['mae' => 1.6653, 'rmse' => 2.3628, 'mape_nonzero' => 69.37, 'wape' => 55.01, 'sample_count' => 513, 'nonzero_actual_count' => 390, 'zero_actual_count' => 123],
                'beats_baseline_ma7' => true,
                'improvement_vs_ma7_pct' => 5.14,
                'mape_explanation' => 'Safe Non-Zero MAPE chỉ tính trên actual > 0.',
                'feature_importances' => ['product_train_mean' => 0.47, 'rolling_mean_30' => 0.08],
                'per_product_metrics' => [[
                    'product_id' => $this->product->id,
                    'product_sku' => $this->product->sku,
                    'product_name' => $this->product->name,
                    'test_samples' => 27,
                    'actual_sum' => 160,
                    'predicted_sum' => 155,
                    'mae' => 1.82,
                    'rmse' => 2.21,
                    'mape_nonzero' => 31.4,
                    'baseline_ma7_mae' => 2.05,
                ]],
                'comparison_table' => [[
                    'date' => '2026-11-30',
                    'product_id' => $this->product->id,
                    'product_sku' => $this->product->sku,
                    'product_name' => $this->product->name,
                    'actual' => 6.0,
                    'predicted' => 5.75,
                    'baseline_ma7' => 4.80,
                    'error' => -0.25,
                    'abs_error' => 0.25,
                ]],
            ], 200),
            'http://127.0.0.1:8001/api/v1/inventory/recommendations*' => Http::response([
                'model_version' => 'xgb-v20261201-eval',
                'training_data_source' => 'demo_dataset',
                'horizon_days' => 7,
                'policy_assumptions' => ['lead_time_days' => 7, 'safety_stock_days' => 3, 'is_assumption' => true],
                'summary' => ['CRITICAL' => 1, 'WARNING' => 0, 'NORMAL' => 0, 'OVERSTOCK' => 0, 'total_recommended_units' => 20],
                'items' => [[
                    'product_id' => $this->product->id,
                    'sku' => $this->product->sku,
                    'product_name' => $this->product->name,
                    'current_stock' => 14,
                    'min_stock' => 5,
                    'incoming_stock' => 0,
                    'horizon_days' => 7,
                    'forecast_demand' => 24.0,
                    'avg_daily_demand' => 3.43,
                    'lead_time_days' => 7,
                    'safety_stock' => 10,
                    'reorder_point' => 34,
                    'target_stock' => 34,
                    'recommended_import_quantity' => 20,
                    'days_of_supply' => 4.1,
                    'alert_level' => 'CRITICAL',
                    'explanation' => 'Cần nhập bổ sung 20 chiếc.',
                ]],
            ], 200),
        ]);

        // Evaluation page
        $evalResp = $this->actingAs($this->admin)->get(route('admin.ai.evaluation'));
        $evalResp->assertStatus(200);
        $evalResp->assertSee('1.3522');
        $evalResp->assertSee('1.4254');
        $evalResp->assertSee('48.36%');

        // Update policy assumptions & view recommendations
        $policyResp = $this->actingAs($this->admin)->post(route('admin.ai.recommendations.policy'), [
            'lead_time_days' => 7,
            'safety_stock_days' => 3,
            'overstock_days_threshold' => 90,
            'horizon_days' => 7,
        ]);
        $policyResp->assertSessionHas('success');

        $recResp = $this->actingAs($this->admin)->get(route('admin.ai.recommendations'));
        $recResp->assertStatus(200);
        $recResp->assertSee('+20');
        $recResp->assertSee('CRITICAL');

        // Verify actual stock_quantity was NEVER altered by AI recommendations
        $this->assertEquals(14, $this->product->fresh()->stock_quantity);
    }

    public function test_invalid_inputs_are_rejected_by_validation(): void
    {
        // Invalid horizon_days (15 is not 7 or 30)
        $this->actingAs($this->admin)
            ->post(route('admin.ai.batch'), ['horizon_days' => 15])
            ->assertSessionHasErrors(['horizon_days']);

        // Invalid data_source
        $this->actingAs($this->admin)
            ->post(route('admin.ai.train'), ['data_source' => 'arbitrary_sql_table'])
            ->assertSessionHasErrors(['data_source']);

        // Invalid lead_time_days (0 < min:1)
        $this->actingAs($this->admin)
            ->post(route('admin.ai.recommendations.policy'), [
                'lead_time_days' => 0,
                'safety_stock_days' => -2,
                'overstock_days_threshold' => 5,
            ])
            ->assertSessionHasErrors(['lead_time_days', 'safety_stock_days', 'overstock_days_threshold']);
    }

    public function test_historical_order_seeder_populates_real_delivered_orders_and_preserves_stock(): void
    {
        $initialStock = $this->product->stock_quantity;

        $this->seed(HistoricalOrderSeeder::class);

        $deliveredCount = Order::where('order_status', 'delivered')->count();
        $this->assertGreaterThan(50, $deliveredCount);

        $expectedSold = (int) OrderItem::where('product_id', $this->product->id)
            ->whereHas('order', static fn ($q) => $q->where('order_status', 'delivered'))
            ->sum('quantity');

        $this->product->refresh();
        $this->assertEquals($initialStock, $this->product->stock_quantity);
        $this->assertEquals($expectedSold, $this->product->sold_quantity);
    }

    public function test_full_database_seeder_reproduces_complete_store_and_ai_state(): void
    {
        $this->seed(DatabaseSeeder::class);

        $dellMonitor = Product::where('sku', 'MON-DELL-U2724DE')->firstOrFail();
        $scarLaptop = Product::where('sku', 'ROG-SCAR16-01')->firstOrFail();
        $superlightMouse = Product::where('sku', 'GEAR-LOGI-SL2')->firstOrFail();

        $this->assertEquals(44, $dellMonitor->stock_quantity);
        $this->assertEquals(28, $scarLaptop->stock_quantity);
        $this->assertEquals(72, $superlightMouse->stock_quantity);
        $this->assertGreaterThan(900, $superlightMouse->sold_quantity);

        $this->assertGreaterThanOrEqual(2900, Order::count());
        $this->assertEquals(3, AiForecastRun::count());
        $this->assertEquals(703, AiForecastResult::count());
        $this->assertEquals(0, AiDemoDailySale::count());
    }
}
