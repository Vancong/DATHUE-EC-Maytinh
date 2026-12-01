<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\AI\AIServiceClient;
use App\Services\AI\ForecastService;
use App\Services\AI\InventoryRecommendationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AIForecastController extends Controller
{
    public function __construct(
        protected ForecastService $forecastService,
        protected InventoryRecommendationService $recommendationService,
        protected AIServiceClient $aiClient
    ) {}

    public function index(Request $request): View
    {
        $horizonDays = (int) $request->query('horizon_days', 7);
        if (! in_array($horizonDays, [7, 30], true)) {
            $horizonDays = 7;
        }

        $dashboard = $this->forecastService->getDashboardData($horizonDays);
        $products = Product::where('is_active', true)->orderBy('name')->get();

        return view('admin.ai.dashboard', compact('dashboard', 'products', 'horizonDays'));
    }

    public function train(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'data_source' => ['nullable', 'string', 'in:real_orders,auto'],
            'lookback_days' => ['nullable', 'integer', 'min:30', 'max:730'],
        ], [
            'data_source.in' => 'Nguồn dữ liệu huấn luyện không hợp lệ.',
            'lookback_days.min' => 'Số ngày lịch sử tối thiểu là 30 ngày.',
        ]);

        $res = $this->forecastService->trainModel(
            (string) ($data['data_source'] ?? 'real_orders'),
            (int) ($data['lookback_days'] ?? 180),
            Auth::id()
        );

        if (! $res['success']) {
            return back()->with('error', $res['message'] ?? 'Không thể huấn luyện mô hình AI.');
        }

        // Automatically generate and persist an initial 7-day batch forecast after training succeeds
        $this->forecastService->runAndSaveBatchForecast(7, Auth::id(), 'real_orders');

        $version = $res['data']['model_version'] ?? 'mới';
        $mae = $res['data']['test_metrics']['mae'] ?? 'N/A';

        return redirect()->route('admin.ai.dashboard')
            ->with('success', "Huấn luyện thành công mô hình XGBoost ({$version}) từ dữ liệu đơn hàng thực tế — Test MAE: {$mae}.");
    }

    public function runBatch(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'horizon_days' => ['required', 'integer', 'in:7,30'],
            'data_source' => ['nullable', 'string', 'in:real_orders,auto'],
        ], [
            'horizon_days.in' => 'Khoảng thời gian dự báo chỉ hỗ trợ 7 ngày hoặc 30 ngày.',
        ]);

        $horizonDays = (int) $data['horizon_days'];
        $dataSource = (string) ($data['data_source'] ?? 'real_orders');
        $res = $this->forecastService->runAndSaveBatchForecast($horizonDays, Auth::id(), $dataSource);

        if (! $res['success']) {
            return back()->with('error', $res['message'] ?? 'Không thể thực hiện dự báo hàng loạt.');
        }

        return redirect()->route('admin.ai.dashboard', ['horizon_days' => $horizonDays])
            ->with('success', "Đã chạy và lưu kết quả dự báo {$horizonDays} ngày cho toàn bộ sản phẩm đang kinh doanh!");
    }

    public function show(Request $request): View
    {
        $horizonDays = (int) $request->query('horizon_days', 7);
        if (! in_array($horizonDays, [7, 30], true)) {
            $horizonDays = 7;
        }

        $products = Product::where('is_active', true)->orderBy('name')->get();
        $requestedId = $request->query('product_id');
        $selectedProduct = $requestedId
            ? $products->firstWhere('id', (int) $requestedId)
            : $products->first();
        $selectedProductId = $selectedProduct?->id;

        $health = $this->aiClient->health();
        $modelStatus = ! $health['online']
            ? 'offline'
            : ($health['model_ready'] ? 'ready' : 'untrained');

        $forecast7 = null;
        $forecast30 = null;
        $activeForecast = null;
        $apiError = null;

        if (! $health['online']) {
            $apiError = $health['message'];
        } elseif (! $health['model_ready']) {
            $apiError = 'Mô hình AI chưa được huấn luyện. Vui lòng huấn luyện mô hình tại AI Dashboard trước.';
        } elseif (! $selectedProduct) {
            $apiError = 'Chưa có sản phẩm đang kinh doanh để dự báo.';
        } else {
            $res7 = $this->forecastService->predictSingleProduct($selectedProduct->id, 7, false);
            $res30 = $this->forecastService->predictSingleProduct($selectedProduct->id, 30, false);

            if ($res7['success'] && $res30['success']) {
                $forecast7 = $res7['data'];
                $forecast30 = $res30['data'];
                $activeForecast = $horizonDays === 30 ? $forecast30 : $forecast7;
            } else {
                $apiError = $res7['message'] ?? $res30['message'] ?? 'Không thể lấy dự báo cho sản phẩm này.';
            }
        }

        return view('admin.ai.forecast_detail', compact(
            'products',
            'selectedProduct',
            'selectedProductId',
            'horizonDays',
            'health',
            'modelStatus',
            'forecast7',
            'forecast30',
            'activeForecast',
            'apiError'
        ));
    }

    public function predictSingle(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'horizon_days' => ['required', 'integer', 'in:7,30'],
        ], [
            'product_id.exists' => 'Sản phẩm được chọn không tồn tại.',
            'horizon_days.in' => 'Khoảng thời gian dự báo phải là 7 hoặc 30 ngày.',
        ]);

        $product = Product::findOrFail((int) $data['product_id']);
        $horizonDays = (int) $data['horizon_days'];
        $res = $this->forecastService->predictSingleProduct($product->id, $horizonDays, true, Auth::id());

        if (! $res['success']) {
            return back()->with('error', $res['message'] ?? 'Dự báo sản phẩm thất bại.');
        }

        return redirect()->route('admin.ai.forecast', [
            'product_id' => $product->id,
            'horizon_days' => $horizonDays,
        ])->with('success', "Đã thực hiện và lưu bản ghi dự báo {$horizonDays} ngày cho sản phẩm \"{$product->name}\".");
    }

    public function recommendations(Request $request): View
    {
        $horizonDays = (int) $request->query('horizon_days', 7);
        if (! in_array($horizonDays, [7, 30], true)) {
            $horizonDays = 7;
        }

        $alertFilter = (string) $request->query('alert_level', '');
        $health = $this->aiClient->health();
        $policy = $this->recommendationService->getPolicy();
        $modelStatus = ! $health['online']
            ? 'offline'
            : ($health['model_ready'] ? 'ready' : 'untrained');

        $recommendationData = null;
        $apiError = null;

        if (! $health['online']) {
            $apiError = $health['message'];
        } elseif (! $health['model_ready']) {
            $apiError = 'Chưa có mô hình AI sẵn sàng. Vui lòng huấn luyện mô hình trước khi xem đề xuất nhập kho.';
        } else {
            $res = $this->recommendationService->getRecommendations($horizonDays);
            if ($res['success']) {
                $recommendationData = $res['data'];
                if ($alertFilter !== '' && in_array($alertFilter, ['CRITICAL', 'WARNING', 'NORMAL', 'OVERSTOCK'], true)) {
                    $recommendationData['items'] = array_values(array_filter(
                        $recommendationData['items'] ?? [],
                        static fn (array $item): bool => ($item['alert_level'] ?? '') === $alertFilter
                    ));
                }
            } else {
                $apiError = $res['message'];
            }
        }

        return view('admin.ai.recommendations', compact(
            'health',
            'modelStatus',
            'policy',
            'horizonDays',
            'alertFilter',
            'recommendationData',
            'apiError'
        ));
    }

    public function updatePolicy(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'lead_time_days' => ['required', 'integer', 'min:1', 'max:60'],
            'safety_stock_days' => ['required', 'integer', 'min:0', 'max:30'],
            'service_level_z' => ['nullable', 'numeric', 'min:0.5', 'max:3.5'],
            'overstock_days_threshold' => ['required', 'integer', 'min:15', 'max:365'],
            'horizon_days' => ['nullable', 'integer', 'in:7,30'],
        ], [
            'lead_time_days.min' => 'Thời gian chờ hàng (Lead time) tối thiểu là 1 ngày.',
            'safety_stock_days.min' => 'Số ngày tồn an toàn không được âm.',
        ]);

        $this->recommendationService->updatePolicy($data);

        return redirect()->route('admin.ai.recommendations', [
            'horizon_days' => (int) ($data['horizon_days'] ?? 7),
        ])->with('success', 'Đã cập nhật cấu hình giả định Lead Time & Safety Stock cho bộ khuyến nghị nhập kho!');
    }

    public function evaluation(): View
    {
        $evalState = $this->forecastService->getModelEvaluation();
        $health = $evalState['health'];

        return view('admin.ai.evaluation', compact('health', 'evalState'));
    }

    public function history(): View
    {
        $runs = $this->forecastService->getRunHistory(15);
        $health = $this->aiClient->health();
        $modelStatus = ! $health['online'] ? 'offline' : ($health['model_ready'] ? 'ready' : 'untrained');

        return view('admin.ai.history', compact('runs', 'health', 'modelStatus'));
    }
}
