@extends('layouts.admin')

@section('title', 'Đánh Giá Độ Chính Xác Mô Hình AI – TechStore Admin')
@section('header_title', 'Đánh Giá Khoa Học Mô Hình XGBoost & So Sánh Baseline')

@section('content')
@php
    $modelStatus = $evalState['model_status'] ?? 'untrained';
    $eval = $evalState['evaluation'] ?? null;
    $xgb = $eval['xgboost_metrics'] ?? null;
    $ma7 = $eval['baseline_ma7_metrics'] ?? null;
    $lag7 = $eval['baseline_lag7_metrics'] ?? null;
    $split = $eval['split_info'] ?? [];
    $comparisonRows = $eval['comparison_table'] ?? [];
    $perProduct = $eval['per_product_metrics'] ?? [];
    $featImp = $eval['feature_importances'] ?? [];
@endphp

<div class="space-y-6">

    @include('admin.ai._nav', ['modelStatus' => $modelStatus, 'health' => $health])

    @if(! $eval || ! $xgb)
        <div class="bg-white rounded-2xl border border-slate-200 p-10 text-center space-y-3">
            <h3 class="text-base font-bold text-slate-900">Chưa có báo cáo đánh giá mô hình</h3>
            <p class="text-xs text-slate-500 max-w-lg mx-auto">
                {{ $evalState['message'] ?? 'Vui lòng khởi động Python AI Service và huấn luyện mô hình XGBoost để sinh báo cáo MAE, RMSE, MAPE trên tập kiểm thử thời gian.' }}
            </p>
            <a href="{{ route('admin.ai.dashboard') }}" class="inline-block px-4 py-2 bg-indigo-600 text-white text-xs font-bold rounded-xl">
                Quay lại AI Dashboard
            </a>
        </div>
    @else
        <!-- Time-series Split Summary -->
        <div class="bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 class="text-sm font-bold text-slate-900">Thông Tin Huấn Luyện &amp; Phân Chia Chuỗi Thời Gian (Không Chia Ngẫu Nhiên)</h3>
                    <p class="text-xs text-slate-500 mt-0.5">{{ $eval['data_source_note'] ?? '' }}</p>
                </div>
                <span class="px-3 py-1 rounded-lg bg-slate-100 font-mono text-xs font-semibold text-slate-700">
                    {{ $eval['algorithm'] }} · {{ $eval['training_duration_ms'] }} ms
                </span>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-4 gap-3 text-xs">
                <div class="p-3 rounded-xl bg-slate-50 border border-slate-200">
                    <span class="text-slate-400 block">Training Set (70%)</span>
                    <strong class="text-slate-800 font-mono">{{ number_format($split['train_rows'] ?? 0) }} mẫu</strong>
                    <span class="block text-[10px] text-slate-500 mt-0.5">{{ $split['train_start'] ?? '' }} → {{ $split['train_end'] ?? '' }}</span>
                </div>
                <div class="p-3 rounded-xl bg-slate-50 border border-slate-200">
                    <span class="text-slate-400 block">Validation Set (15%)</span>
                    <strong class="text-slate-800 font-mono">{{ number_format($split['val_rows'] ?? 0) }} mẫu</strong>
                    <span class="block text-[10px] text-slate-500 mt-0.5">{{ $split['val_start'] ?? '' }} → {{ $split['val_end'] ?? '' }}</span>
                </div>
                <div class="p-3 rounded-xl bg-indigo-50 border border-indigo-200">
                    <span class="text-indigo-700 block font-semibold">Held-out Test Set (15%)</span>
                    <strong class="text-indigo-900 font-mono">{{ number_format($split['test_rows'] ?? 0) }} mẫu</strong>
                    <span class="block text-[10px] text-indigo-700 mt-0.5">{{ $split['test_start'] ?? '' }} → {{ $split['test_end'] ?? '' }}</span>
                </div>
                <div class="p-3 rounded-xl bg-slate-50 border border-slate-200">
                    <span class="text-slate-400 block">TimeSeriesSplit CV ({{ $split['cv_splits'] ?? 3 }} folds)</span>
                    <strong class="text-slate-800 font-mono">Mean MAE: {{ $split['cv_mean_mae'] ?? '—' }}</strong>
                    <span class="block text-[10px] text-slate-500 mt-0.5">Kiểm chứng chéo theo thứ tự thời gian</span>
                </div>
            </div>
        </div>

        <!-- Model vs Baseline Cards -->
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div class="bg-white p-5 rounded-2xl border-2 border-indigo-500 shadow-xs">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-bold text-indigo-600 uppercase">XGBoost Regressor</span>
                    @if($eval['beats_baseline_ma7'])
                        <span class="px-2 py-0.5 rounded bg-emerald-50 text-emerald-700 text-[10px] font-bold">
                            Tốt hơn MA-7 {{ $eval['improvement_vs_ma7_pct'] }}%
                        </span>
                    @else
                        <span class="px-2 py-0.5 rounded bg-amber-50 text-amber-700 text-[10px] font-bold">
                            Chưa vượt Baseline MA-7
                        </span>
                    @endif
                </div>
                <div class="grid grid-cols-2 gap-3 mt-4 text-xs">
                    <div>
                        <span class="text-slate-400">MAE</span>
                        <p class="text-2xl font-black font-mono text-slate-900">{{ $xgb['mae'] }}</p>
                    </div>
                    <div>
                        <span class="text-slate-400">RMSE</span>
                        <p class="text-2xl font-black font-mono text-slate-900">{{ $xgb['rmse'] }}</p>
                    </div>
                    <div>
                        <span class="text-slate-400">Safe MAPE (&gt;0)</span>
                        <p class="text-base font-bold font-mono text-indigo-700">{{ $xgb['mape_nonzero'] !== null ? $xgb['mape_nonzero'].'%' : 'N/A' }}</p>
                    </div>
                    <div>
                        <span class="text-slate-400">WAPE</span>
                        <p class="text-base font-bold font-mono text-indigo-700">{{ $xgb['wape'] !== null ? $xgb['wape'].'%' : 'N/A' }}</p>
                    </div>
                </div>
            </div>

            <div class="bg-white p-5 rounded-2xl border border-slate-200 shadow-xs">
                <span class="text-xs font-bold text-slate-500 uppercase">Baseline 1: Trung Bình 7 Ngày (MA-7)</span>
                <div class="grid grid-cols-2 gap-3 mt-4 text-xs">
                    <div>
                        <span class="text-slate-400">MAE</span>
                        <p class="text-2xl font-black font-mono text-slate-700">{{ $ma7['mae'] ?? '—' }}</p>
                    </div>
                    <div>
                        <span class="text-slate-400">RMSE</span>
                        <p class="text-2xl font-black font-mono text-slate-700">{{ $ma7['rmse'] ?? '—' }}</p>
                    </div>
                    <div>
                        <span class="text-slate-400">Safe MAPE (&gt;0)</span>
                        <p class="text-base font-bold font-mono text-slate-700">{{ isset($ma7['mape_nonzero']) ? $ma7['mape_nonzero'].'%' : 'N/A' }}</p>
                    </div>
                    <div>
                        <span class="text-slate-400">WAPE</span>
                        <p class="text-base font-bold font-mono text-slate-700">{{ isset($ma7['wape']) ? $ma7['wape'].'%' : 'N/A' }}</p>
                    </div>
                </div>
            </div>

            <div class="bg-white p-5 rounded-2xl border border-slate-200 shadow-xs">
                <span class="text-xs font-bold text-slate-500 uppercase">Baseline 2: Cùng Thứ Tuần Trước (Lag-7)</span>
                <div class="grid grid-cols-2 gap-3 mt-4 text-xs">
                    <div>
                        <span class="text-slate-400">MAE</span>
                        <p class="text-2xl font-black font-mono text-slate-700">{{ $lag7['mae'] ?? '—' }}</p>
                    </div>
                    <div>
                        <span class="text-slate-400">RMSE</span>
                        <p class="text-2xl font-black font-mono text-slate-700">{{ $lag7['rmse'] ?? '—' }}</p>
                    </div>
                    <div>
                        <span class="text-slate-400">Safe MAPE (&gt;0)</span>
                        <p class="text-base font-bold font-mono text-slate-700">{{ isset($lag7['mape_nonzero']) ? $lag7['mape_nonzero'].'%' : 'N/A' }}</p>
                    </div>
                    <div>
                        <span class="text-slate-400">WAPE</span>
                        <p class="text-base font-bold font-mono text-slate-700">{{ isset($lag7['wape']) ? $lag7['wape'].'%' : 'N/A' }}</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- Safe MAPE Explanation -->
        <div class="p-4 rounded-2xl bg-slate-50 border border-slate-200 text-xs text-slate-700 leading-relaxed">
            <strong class="text-slate-900">Lưu ý khoa học về MAPE &amp; xử lý ngày không phát sinh giao dịch:</strong>
            {{ $eval['mape_explanation'] }}
            (Trên Test set gồm <strong>{{ $xgb['sample_count'] }}</strong> mẫu: có <strong>{{ $xgb['nonzero_actual_count'] }}</strong> mẫu actual &gt; 0 và <strong>{{ $xgb['zero_actual_count'] }}</strong> mẫu actual = 0).
        </div>

        <!-- Charts: Actual vs Predicted + Feature Importance -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
            <div class="lg:col-span-7 bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs">
                <h3 class="text-sm font-bold text-slate-900 mb-1">Biểu Đồ Actual vs Predicted Trên Tập Test (Tổng Hợp Theo Ngày)</h3>
                <p class="text-xs text-slate-500 mb-4">So sánh tổng lượng bán thực tế toàn cửa hàng với tổng dự báo XGBoost và MA-7 trên tập Test.</p>
                <div class="h-72">
                    <canvas id="evalActualVsPredChart"></canvas>
                </div>
            </div>

            <div class="lg:col-span-5 bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs">
                <h3 class="text-sm font-bold text-slate-900 mb-1">Mức Độ Quan Trọng Của Đặc Trưng (Top Features)</h3>
                <p class="text-xs text-slate-500 mb-4">Các feature đóng góp lớn nhất vào cây quyết định XGBoost.</p>
                <div class="h-72">
                    <canvas id="featureImportanceChart"></canvas>
                </div>
            </div>
        </div>

        <!-- Per-Product Accuracy Table -->
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
            <div class="p-5 border-b border-slate-100">
                <h3 class="text-sm font-bold text-slate-900">Độ Chính Xác Theo Từng Sản Phẩm (Held-out Test Set)</h3>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-xs text-left text-slate-700">
                    <thead class="bg-slate-50 text-slate-500 uppercase text-[10px] tracking-wider border-b border-slate-200">
                        <tr>
                            <th class="px-5 py-3">Sản phẩm</th>
                            <th class="px-4 py-3 text-center">Số ngày Test</th>
                            <th class="px-4 py-3 text-center">Tổng thực tế</th>
                            <th class="px-4 py-3 text-center">Tổng dự báo</th>
                            <th class="px-4 py-3 text-center">XGBoost MAE</th>
                            <th class="px-4 py-3 text-center">MA-7 MAE</th>
                            <th class="px-4 py-3 text-center">RMSE</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($perProduct as $pm)
                            <tr class="hover:bg-slate-50">
                                <td class="px-5 py-3">
                                    <p class="font-bold text-slate-900">{{ $pm['product_name'] }}</p>
                                    <span class="font-mono text-[10px] text-slate-400">{{ $pm['product_sku'] }}</span>
                                </td>
                                <td class="px-4 py-3 text-center font-mono">{{ $pm['test_samples'] }}</td>
                                <td class="px-4 py-3 text-center font-mono font-bold">{{ $pm['actual_sum'] }}</td>
                                <td class="px-4 py-3 text-center font-mono font-bold text-indigo-700">{{ $pm['predicted_sum'] }}</td>
                                <td class="px-4 py-3 text-center font-mono font-bold {{ $pm['mae'] <= $pm['baseline_ma7_mae'] ? 'text-emerald-600' : 'text-amber-600' }}">{{ $pm['mae'] }}</td>
                                <td class="px-4 py-3 text-center font-mono text-slate-500">{{ $pm['baseline_ma7_mae'] }}</td>
                                <td class="px-4 py-3 text-center font-mono">{{ $pm['rmse'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Detailed Comparison Table (Ngày | Sản phẩm | Thực tế | Dự báo | Sai số) -->
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
            <div class="p-5 border-b border-slate-100">
                <h3 class="text-sm font-bold text-slate-900">Bảng So Sánh Thực Tế vs Dự Báo Từng Bản Ghi (Test Set)</h3>
            </div>
            <div class="overflow-x-auto max-h-96 overflow-y-auto">
                <table class="w-full text-xs text-left text-slate-700">
                    <thead class="bg-slate-50 text-slate-500 uppercase text-[10px] tracking-wider border-b border-slate-200 sticky top-0">
                        <tr>
                            <th class="px-5 py-3">Ngày</th>
                            <th class="px-4 py-3">Sản phẩm</th>
                            <th class="px-4 py-3 text-center">Thực tế</th>
                            <th class="px-4 py-3 text-center">Dự báo XGBoost</th>
                            <th class="px-5 py-3 text-center">Sai số (Dự báo - Thực tế)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach(array_slice($comparisonRows, 0, 50) as $row)
                            <tr class="hover:bg-slate-50">
                                <td class="px-5 py-2.5 font-mono">{{ $row['date'] }}</td>
                                <td class="px-4 py-2.5">
                                    <span class="font-semibold text-slate-900">{{ $row['product_name'] }}</span>
                                    <span class="text-[10px] font-mono text-slate-400">({{ $row['product_sku'] }})</span>
                                </td>
                                <td class="px-4 py-2.5 text-center font-mono font-bold">{{ $row['actual'] }}</td>
                                <td class="px-4 py-2.5 text-center font-mono font-bold text-indigo-700">{{ $row['predicted'] }}</td>
                                <td class="px-5 py-2.5 text-center font-mono {{ abs($row['error']) <= 1.0 ? 'text-emerald-600' : 'text-amber-600' }}">
                                    {{ $row['error'] > 0 ? '+' : '' }}{{ $row['error'] }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

</div>

@if($eval && $xgb)
@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', () => {
        if (!window.Chart) return;

        // 1. Aggregate Actual vs Predicted by Date on Test Set
        const rows = @json($comparisonRows);
        const dailyMap = {};
        rows.forEach(r => {
            if (!dailyMap[r.date]) {
                dailyMap[r.date] = { actual: 0, pred: 0, ma7: 0 };
            }
            dailyMap[r.date].actual += Number(r.actual);
            dailyMap[r.date].pred += Number(r.predicted);
            dailyMap[r.date].ma7 += Number(r.baseline_ma7);
        });
        const sortedDates = Object.keys(dailyMap).sort();

        const evalCtx = document.getElementById('evalActualVsPredChart');
        if (evalCtx) {
            new Chart(evalCtx, {
                type: 'line',
                data: {
                    labels: sortedDates,
                    datasets: [
                        {
                            label: 'Thực tế (Test Set)',
                            data: sortedDates.map(d => Number(dailyMap[d].actual.toFixed(2))),
                            borderColor: '#2563eb',
                            borderWidth: 2.5,
                            tension: 0.2
                        },
                        {
                            label: 'Dự báo XGBoost',
                            data: sortedDates.map(d => Number(dailyMap[d].pred.toFixed(2))),
                            borderColor: '#d97706',
                            borderDash: [5, 4],
                            borderWidth: 2,
                            tension: 0.2
                        },
                        {
                            label: 'Baseline MA-7',
                            data: sortedDates.map(d => Number(dailyMap[d].ma7.toFixed(2))),
                            borderColor: '#7c3aed',
                            borderDash: [2, 2],
                            borderWidth: 1.5,
                            tension: 0.2
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: { y: { beginAtZero: true } }
                }
            });
        }

        // 2. Top 10 Feature Importances
        const featEntries = Object.entries(@json($featImp)).slice(0, 10);
        const fiCtx = document.getElementById('featureImportanceChart');
        if (fiCtx && featEntries.length > 0) {
            new Chart(fiCtx, {
                type: 'bar',
                data: {
                    labels: featEntries.map(e => e[0]),
                    datasets: [{
                        label: 'Importance',
                        data: featEntries.map(e => e[1]),
                        backgroundColor: '#2563eb',
                        borderRadius: 6
                    }]
                },
                options: {
                    indexAxis: 'y',
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } }
                }
            });
        }
    });
</script>
@endpush
@endif
@endsection
