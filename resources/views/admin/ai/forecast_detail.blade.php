@extends('layouts.admin')

@section('title', 'Chi Tiết Dự Báo Sản Phẩm – TechStore AI')
@section('header_title', 'Chi Tiết Dự Báo Nhu Cầu Theo Sản Phẩm')

@section('content')
@php
    $fc7Item = $forecast7['forecast'] ?? null;
    $fc30Item = $forecast30['forecast'] ?? null;
    $activeItem = $activeForecast['forecast'] ?? null;
@endphp

<div class="space-y-6">

    @include('admin.ai._nav', ['modelStatus' => $modelStatus, 'health' => $health])

    @if($apiError)
        <div class="p-4 rounded-2xl bg-amber-50 border border-amber-200 text-amber-900 text-xs">
            <strong>Thông báo:</strong> {{ $apiError }}
        </div>
    @endif

    <!-- Product Selector & Forecast Action -->
    <div class="bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs space-y-4">
        <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-4">
            <form action="{{ route('admin.ai.forecast') }}" method="GET" class="grid grid-cols-1 sm:grid-cols-3 gap-3 flex-1">
                <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Chọn sản phẩm</label>
                    <select name="product_id" class="w-full px-3 py-2 rounded-xl border border-slate-300 text-xs focus:outline-none focus:border-indigo-600">
                        @foreach($products as $p)
                            <option value="{{ $p->id }}" {{ $selectedProductId == $p->id ? 'selected' : '' }}>
                                [{{ $p->sku }}] {{ $p->name }} (Tồn: {{ $p->stock_quantity }})
                            </option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Khoảng thời gian biểu đồ</label>
                    <select name="horizon_days" class="w-full px-3 py-2 rounded-xl border border-slate-300 text-xs focus:outline-none focus:border-indigo-600">
                        <option value="7" {{ $horizonDays === 7 ? 'selected' : '' }}>7 ngày tiếp theo</option>
                        <option value="30" {{ $horizonDays === 30 ? 'selected' : '' }}>30 ngày tiếp theo</option>
                    </select>
                </div>
                <div class="flex items-end">
                    <button type="submit" class="w-full py-2 px-4 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold transition-colors">
                        Xem Dự Báo
                    </button>
                </div>
            </form>

            @if($selectedProduct)
                <form action="{{ route('admin.ai.forecast.predict') }}" method="POST" class="shrink-0">
                    @csrf
                    <input type="hidden" name="product_id" value="{{ $selectedProduct->id }}">
                    <input type="hidden" name="horizon_days" value="{{ $horizonDays }}">
                    <button type="submit" {{ !$health['online'] || $modelStatus !== 'ready' ? 'disabled' : '' }} class="py-2 px-4 rounded-xl bg-indigo-600 hover:bg-indigo-700 disabled:bg-slate-300 text-white text-xs font-bold shadow-xs transition-colors">
                        Lưu Lịch Sử Dự Báo ({{ $horizonDays }}d)
                    </button>
                </form>
            @endif
        </div>
    </div>

    @if($activeItem)
        <!-- Product KPI Summary -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
            <div class="bg-white p-4 rounded-2xl border border-slate-200/80 shadow-xs sm:col-span-2">
                <span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider">Sản phẩm đang phân tích</span>
                <h2 class="text-base font-black text-slate-900 mt-1">{{ $activeItem['product_name'] }}</h2>
                <p class="text-xs text-slate-500 mt-1">
                    SKU: <span class="font-mono font-bold text-slate-700">{{ $activeItem['sku'] }}</span>
                    · Tồn kho hiện tại: <strong class="text-slate-900 font-mono">{{ $activeItem['current_stock'] }}</strong>
                </p>
            </div>

            <div class="bg-white p-4 rounded-2xl border border-slate-200/80 shadow-xs">
                <span class="text-[10px] font-bold text-indigo-500 uppercase tracking-wider">Dự Báo 7 Ngày</span>
                <p class="text-2xl font-black font-mono text-indigo-600 mt-1">
                    {{ $fc7Item ? number_format($fc7Item['total_predicted_demand'], 1) : '—' }}
                </p>
                <span class="text-[11px] text-slate-500">
                    TB {{ $fc7Item ? number_format($fc7Item['avg_daily_demand'], 2) : '—' }} chiếc/ngày
                </span>
            </div>

            <div class="bg-white p-4 rounded-2xl border border-slate-200/80 shadow-xs">
                <span class="text-[10px] font-bold text-blue-500 uppercase tracking-wider">Dự Báo 30 Ngày</span>
                <p class="text-2xl font-black font-mono text-blue-600 mt-1">
                    {{ $fc30Item ? number_format($fc30Item['total_predicted_demand'], 1) : '—' }}
                </p>
                <span class="text-[11px] text-slate-500">
                    TB {{ $fc30Item ? number_format($fc30Item['avg_daily_demand'], 2) : '—' }} chiếc/ngày
                </span>
            </div>

            <div class="bg-white p-4 rounded-2xl border border-slate-200/80 shadow-xs">
                <span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider">Xu Hướng & Rủi Ro</span>
                <p class="text-sm font-black mt-1 {{ $activeItem['risk_level'] === 'CRITICAL' ? 'text-rose-600' : ($activeItem['risk_level'] === 'WARNING' ? 'text-amber-600' : 'text-emerald-600') }}">
                    {{ $activeItem['risk_level'] }}
                </p>
                <span class="text-[11px] text-slate-500">
                    Xu hướng: {{ $activeItem['trend'] }} ({{ $activeItem['trend_pct'] > 0 ? '+' : '' }}{{ $activeItem['trend_pct'] }}%)
                </span>
            </div>
        </div>

        <!-- Chart: Historical Actual vs Future Predicted -->
        <div class="bg-white rounded-2xl border border-slate-200/90 p-6 shadow-xs">
            <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                <div>
                    <h3 class="text-sm font-bold text-slate-900">Biểu Đồ Lịch Sử Thực Tế (30 Ngày Gần Nhất) & Dự Báo {{ $horizonDays }} Ngày Tới</h3>
                    <p class="text-xs text-slate-500 mt-0.5">Đường liền: Số lượng bán lịch sử · Đường nét đứt: Dự báo XGBoost kèm biên tin cậy.</p>
                </div>
                <span class="px-2.5 py-1 rounded-lg bg-indigo-50 text-indigo-700 text-[11px] font-semibold">
                    {{ $activeItem['used_cold_start_fallback'] ? 'Cold-start Fallback (< 7 ngày lịch sử)' : 'XGBoost Recursive Forecasting' }}
                </span>
            </div>
            <div class="h-80">
                <canvas id="productForecastChart"></canvas>
            </div>
        </div>

        <!-- Daily Forecast Breakdown Table -->
        <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
            <div class="p-5 border-b border-slate-100">
                <h3 class="text-sm font-bold text-slate-900">Chi Tiết Dự Báo Từng Ngày ({{ $horizonDays }} Ngày)</h3>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-xs text-left text-slate-700">
                    <thead class="bg-slate-50 text-slate-500 uppercase text-[10px] tracking-wider border-b border-slate-200">
                        <tr>
                            <th class="px-5 py-3">Ngày dự báo</th>
                            <th class="px-4 py-3 text-center">Bước (T+k)</th>
                            <th class="px-4 py-3 text-center">Dự báo (Chiếc)</th>
                            <th class="px-4 py-3 text-center">Cận dưới (80%)</th>
                            <th class="px-4 py-3 text-center">Cận trên (80%)</th>
                            <th class="px-5 py-3">Phương pháp</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($activeItem['forecast_series'] as $row)
                            <tr class="hover:bg-slate-50">
                                <td class="px-5 py-2.5 font-mono font-semibold text-slate-900">{{ $row['date'] }}</td>
                                <td class="px-4 py-2.5 text-center font-mono">T+{{ $row['horizon_day'] }}</td>
                                <td class="px-4 py-2.5 text-center font-mono font-bold text-indigo-700">{{ number_format($row['predicted_quantity'], 2) }}</td>
                                <td class="px-4 py-2.5 text-center font-mono text-slate-500">{{ number_format($row['lower_bound'], 2) }}</td>
                                <td class="px-4 py-2.5 text-center font-mono text-slate-500">{{ number_format($row['upper_bound'], 2) }}</td>
                                <td class="px-5 py-2.5 text-[11px] text-slate-500">{{ $row['confidence_note'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @else
        <div class="bg-white rounded-2xl border border-slate-200 p-10 text-center text-xs text-slate-400">
            Không có dữ liệu dự báo để hiển thị. Vui lòng đảm bảo AI Service đang chạy và đã huấn luyện mô hình.
        </div>
    @endif

</div>

@if($activeItem)
@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', () => {
        const ctx = document.getElementById('productForecastChart');
        if (!ctx || !window.Chart) return;

        const hist = @json($activeItem['historical_series']);
        const fut = @json($activeItem['forecast_series']);

        const labels = [...hist.map(x => x.date), ...fut.map(x => x.date)];
        const actualSeries = [...hist.map(x => x.actual_quantity), ...fut.map(() => null)];
        const bridgeValue = hist.length > 0 ? hist[hist.length - 1].actual_quantity : null;
        const predSeries = [
            ...hist.map((_, idx) => (idx === hist.length - 1 ? bridgeValue : null)),
            ...fut.map(x => x.predicted_quantity)
        ];
        const upperSeries = [
            ...hist.map(() => null),
            ...fut.map(x => x.upper_bound)
        ];

        new Chart(ctx, {
            type: 'line',
            data: {
                labels,
                datasets: [
                    {
                        label: 'Lịch sử thực tế',
                        data: actualSeries,
                        borderColor: '#0f172a',
                        backgroundColor: 'rgba(15, 23, 42, 0.08)',
                        borderWidth: 2,
                        tension: 0.25,
                        pointRadius: 2.5
                    },
                    {
                        label: 'Dự báo XGBoost',
                        data: predSeries,
                        borderColor: '#4f46e5',
                        backgroundColor: 'rgba(79, 70, 229, 0.12)',
                        borderDash: [6, 4],
                        borderWidth: 2.5,
                        tension: 0.25,
                        pointRadius: 3
                    },
                    {
                        label: 'Cận trên dự báo (80%)',
                        data: upperSeries,
                        borderColor: 'rgba(148, 163, 184, 0.6)',
                        borderDash: [2, 2],
                        borderWidth: 1,
                        pointRadius: 0,
                        fill: false
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                scales: {
                    y: { beginAtZero: true }
                }
            }
        });
    });
</script>
@endpush
@endif
@endsection
