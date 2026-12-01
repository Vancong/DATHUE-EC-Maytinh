@extends('layouts.admin')

@section('title', 'AI Dự Báo Nhu Cầu & Tồn Kho – TechStore Admin')
@section('header_title', 'TechStore AI – Dự Báo Nhu Cầu Bán Hàng & Đề Xuất Nhập Kho')

@section('content')
@php
    $health = $dashboard['health'];
    $modelStatus = $dashboard['model_status'] ?? 'untrained';
    $trainingInfo = $dashboard['training_info'] ?? [];
    $readiness = $dashboard['data_readiness'] ?? ['active_products' => 0, 'real_delivered_orders' => 0, 'real_delivered_lines' => 0, 'real_sold_units' => 0];
    $batch = $dashboard['batch'] ?? null;
    $recs = $dashboard['recommendations'] ?? null;
    $recSummary = $recs['summary'] ?? ['CRITICAL' => 0, 'WARNING' => 0, 'NORMAL' => 0, 'OVERSTOCK' => 0, 'total_recommended_units' => 0];
@endphp

<div class="space-y-6">

    @include('admin.ai._nav', ['modelStatus' => $modelStatus, 'health' => $health])

    <!-- Offline / State Banner -->
    @if(! $health['online'])
        <div class="p-5 rounded-2xl bg-rose-50 border border-rose-200 text-rose-900 text-xs flex flex-col sm:flex-row sm:items-center justify-between gap-3 shadow-xs">
            <div class="space-y-1">
                <h3 class="text-sm font-bold">Python AI Service (FastAPI) hiện đang ngoại tuyến</h3>
                <p class="text-rose-700 leading-relaxed">{{ $health['message'] ?? 'Không thể kết nối tới FastAPI Microservice.' }}</p>
                <p class="font-mono text-[11px] bg-white/80 border border-rose-200 px-3 py-1.5 rounded-lg inline-block mt-1 text-slate-800">
                    cd ai-service &amp;&amp; .\.venv\Scripts\uvicorn app.main:app --host 127.0.0.1 --port 8001
                </p>
            </div>
            <span class="px-3 py-1.5 rounded-xl bg-white border border-rose-200 font-semibold shrink-0 text-slate-700">
                Storefront vẫn hoạt động bình thường
            </span>
        </div>
    @elseif($modelStatus !== 'ready')
        <div class="p-4 rounded-2xl bg-amber-50 border border-amber-200 text-amber-900 text-xs flex flex-col sm:flex-row sm:items-center justify-between gap-3 shadow-xs">
            <div>
                <p class="font-bold text-sm">Mô hình XGBoost chưa sẵn sàng dự báo ({{ $modelStatus }})</p>
                <p class="mt-0.5">{{ $trainingInfo['message'] ?? $dashboard['api_error'] ?? 'Hãy bấm Huấn Luyện Ngay bên dưới để khởi tạo mô hình thực tế.' }}</p>
            </div>
        </div>
    @endif

    <!-- Action Bar: Train Model + Select Horizon + Quick Product Selector -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-4">
        <!-- Train XGBoost Card -->
        <div class="lg:col-span-7 bg-white p-5 rounded-2xl border border-slate-200/80 shadow-xs">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-3">
                <div>
                    <h3 class="text-sm font-bold text-slate-900">Huấn Luyện Mô Hình XGBoost Regressor</h3>
                    <p class="text-xs text-slate-500">
                        Đơn hàng hoàn tất (<code class="font-mono text-slate-700">delivered</code>): <strong>{{ number_format($readiness['real_delivered_orders'] ?? 0) }}</strong> đơn · <strong>{{ number_format($readiness['real_delivered_lines']) }}</strong> dòng hàng (<strong>{{ number_format($readiness['real_sold_units']) }}</strong> chiếc đã bán).
                    </p>
                </div>
                <span class="px-2.5 py-1 rounded-lg text-[11px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200 shrink-0">
                    Nguồn: Dữ Liệu Đơn Hàng Thực Tế (MySQL)
                </span>
            </div>

            <form action="{{ route('admin.ai.train') }}" method="POST" class="grid grid-cols-1 sm:grid-cols-12 gap-3 items-end">
                @csrf
                <input type="hidden" name="data_source" value="real_orders">
                <div class="sm:col-span-8">
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Phạm vi lịch sử đơn hàng đưa vào huấn luyện (ngày gần nhất)</label>
                    <input type="number" name="lookback_days" value="180" min="30" max="730" class="w-full px-3 py-2 rounded-xl border border-slate-300 text-xs focus:outline-none focus:border-indigo-600">
                </div>
                <div class="sm:col-span-4">
                    <button type="submit" {{ ! $health['online'] ? 'disabled' : '' }} class="w-full py-2 px-4 bg-indigo-600 hover:bg-indigo-700 disabled:bg-slate-300 text-white rounded-xl text-xs font-bold shadow-xs transition-colors">
                        Huấn Luyện Ngay
                    </button>
                </div>
            </form>
            @if(!empty($trainingInfo['data_source_note']))
                <p class="text-[11px] text-slate-500 mt-2.5 leading-relaxed">
                    ⓘ {{ $trainingInfo['data_source_note'] }}
                </p>
            @endif
        </div>

        <!-- Horizon Switcher & Product Jump -->
        <div class="lg:col-span-5 bg-white p-5 rounded-2xl border border-slate-200/80 shadow-xs flex flex-col justify-between gap-3">
            <div class="flex items-center justify-between gap-2">
                <div>
                    <h3 class="text-sm font-bold text-slate-900">Chu Kỳ Dự Báo &amp; Tra Cứu Nhanh</h3>
                    <p class="text-xs text-slate-500">Chọn phạm vi 7 ngày hoặc 30 ngày tiếp theo</p>
                </div>
                <div class="inline-flex rounded-xl border border-slate-200 p-1 bg-slate-50">
                    <a href="{{ route('admin.ai.dashboard', ['horizon_days' => 7]) }}" class="px-3 py-1 rounded-lg text-xs font-bold {{ $horizonDays === 7 ? 'bg-white text-indigo-600 shadow-xs' : 'text-slate-600 hover:text-slate-900' }}">7 Ngày</a>
                    <a href="{{ route('admin.ai.dashboard', ['horizon_days' => 30]) }}" class="px-3 py-1 rounded-lg text-xs font-bold {{ $horizonDays === 30 ? 'bg-white text-indigo-600 shadow-xs' : 'text-slate-600 hover:text-slate-900' }}">30 Ngày</a>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-12 gap-2 items-end">
                <form action="{{ route('admin.ai.forecast') }}" method="GET" class="sm:col-span-7 flex gap-2">
                    <input type="hidden" name="horizon_days" value="{{ $horizonDays }}">
                    <select name="product_id" class="flex-1 min-w-0 px-3 py-2 rounded-xl border border-slate-300 text-xs focus:outline-none focus:border-indigo-600">
                        @foreach($products as $p)
                            <option value="{{ $p->id }}">{{ $p->sku }} — {{ $p->name }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="px-3 py-2 bg-slate-900 hover:bg-slate-800 text-white rounded-xl text-xs font-bold shrink-0">Xem</button>
                </form>

                <form action="{{ route('admin.ai.batch') }}" method="POST" class="sm:col-span-5">
                    @csrf
                    <input type="hidden" name="horizon_days" value="{{ $horizonDays }}">
                    <button type="submit" {{ $modelStatus !== 'ready' ? 'disabled' : '' }} class="w-full py-2 px-3 bg-emerald-600 hover:bg-emerald-700 disabled:bg-slate-300 text-white rounded-xl text-xs font-bold shadow-xs transition-colors">
                        Lưu Dự Báo {{ $horizonDays }}N
                    </button>
                </form>
            </div>
        </div>
    </div>

    @if($modelStatus === 'ready' && $batch)
        <!-- KPI Cards (Real AI Output Only) -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
            <div class="bg-white p-5 rounded-2xl border border-slate-200/80 shadow-xs">
                <span class="text-[11px] font-bold text-slate-500 uppercase tracking-wider block">Sản Phẩm Dự Báo</span>
                <p class="text-2xl font-black text-slate-900 mt-1 font-mono">{{ number_format($batch['total_products']) }}</p>
                <span class="text-[11px] text-slate-500 mt-2 block">/ {{ $readiness['active_products'] }} đang mở bán</span>
            </div>

            <div class="bg-white p-5 rounded-2xl border border-slate-200/80 shadow-xs">
                <span class="text-[11px] font-bold text-indigo-600 uppercase tracking-wider block">Tổng Nhu Cầu ({{ $horizonDays }} Ngày)</span>
                <p class="text-2xl font-black text-indigo-600 mt-1 font-mono">{{ number_format($batch['total_predicted_demand'], 1) }}</p>
                <span class="text-[11px] text-slate-500 mt-2 block">Đơn vị sản phẩm dự kiến</span>
            </div>

            <div class="bg-white p-5 rounded-2xl border border-slate-200/80 shadow-xs">
                <span class="text-[11px] font-bold text-rose-600 uppercase tracking-wider block">Nguy Cơ Thiếu Hàng</span>
                <p class="text-2xl font-black text-rose-600 mt-1 font-mono">{{ $recSummary['CRITICAL'] + $recSummary['WARNING'] }}</p>
                <span class="text-[11px] text-slate-500 mt-2 block">{{ $recSummary['CRITICAL'] }} Critical · {{ $recSummary['WARNING'] }} Warning</span>
            </div>

            <div class="bg-white p-5 rounded-2xl border border-slate-200/80 shadow-xs">
                <span class="text-[11px] font-bold text-amber-600 uppercase tracking-wider block">Tồn Kho Dư Thừa</span>
                <p class="text-2xl font-black text-amber-600 mt-1 font-mono">{{ $recSummary['OVERSTOCK'] }}</p>
                <span class="text-[11px] text-slate-500 mt-2 block">Sản phẩm quay vòng chậm</span>
            </div>

            <div class="bg-white p-5 rounded-2xl border border-slate-200/80 shadow-xs">
                <span class="text-[11px] font-bold text-slate-500 uppercase tracking-wider block">Huấn Luyện Gần Nhất</span>
                <p class="text-xs font-mono font-bold text-slate-900 mt-1.5 truncate">{{ $trainingInfo['model_version'] ?? $batch['model_version'] }}</p>
                <span class="text-[11px] text-slate-500 mt-1 block">
                    {{ !empty($trainingInfo['trained_at']) ? \Carbon\Carbon::parse($trainingInfo['trained_at'])->setTimezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') : '—' }}
                </span>
            </div>
        </div>

        <!-- Product Forecast Overview Table -->
        <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden">
            <div class="p-5 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                <div>
                    <h3 class="text-sm font-bold text-slate-900">Bảng Dự Báo Nhu Cầu Từng Sản Phẩm ({{ $horizonDays }} Ngày Tiếp Theo)</h3>
                    <p class="text-xs text-slate-500 mt-0.5">Kết quả sinh trực tiếp từ mô hình {{ $trainingInfo['algorithm'] ?? 'XGBoost Regressor' }}</p>
                </div>
                <a href="{{ route('admin.ai.recommendations', ['horizon_days' => $horizonDays]) }}" class="text-xs font-bold text-indigo-600 hover:underline">
                    Xem đề xuất số lượng nhập kho →
                </a>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-xs text-left text-slate-700">
                    <thead class="bg-slate-50 text-slate-500 uppercase text-[10px] tracking-wider border-b border-slate-200">
                        <tr>
                            <th class="px-5 py-3.5">Sản phẩm</th>
                            <th class="px-4 py-3.5">SKU</th>
                            <th class="px-4 py-3.5 text-center">Tồn hiện tại</th>
                            <th class="px-4 py-3.5 text-right">TB bán 14N qua</th>
                            <th class="px-4 py-3.5 text-right">Dự báo {{ $horizonDays }}N</th>
                            <th class="px-4 py-3.5 text-center">Xu hướng</th>
                            <th class="px-4 py-3.5">Mức độ rủi ro</th>
                            <th class="px-5 py-3.5 text-right">Chi tiết</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($batch['forecasts'] as $fc)
                            @php
                                $riskStyles = [
                                    'CRITICAL' => ['● CRITICAL (Nguy cơ đứt hàng)', 'bg-rose-50 text-rose-700 border-rose-200'],
                                    'WARNING' => ['▲ WARNING (Tồn kho thấp)', 'bg-amber-50 text-amber-700 border-amber-200'],
                                    'NORMAL' => ['✓ NORMAL (An toàn)', 'bg-emerald-50 text-emerald-700 border-emerald-200'],
                                    'OVERSTOCK' => ['◆ OVERSTOCK (Dư thừa)', 'bg-indigo-50 text-indigo-700 border-indigo-200'],
                                ];
                                $rBadge = $riskStyles[$fc['risk_level']] ?? [$fc['risk_level'], 'bg-slate-100 text-slate-700 border-slate-200'];
                            @endphp
                            <tr class="hover:bg-slate-50 transition-colors">
                                <td class="px-5 py-3.5 font-bold text-slate-900 max-w-xs truncate">
                                    {{ $fc['product_name'] }}
                                    @if(!empty($fc['used_cold_start_fallback']))
                                        <span class="ml-1 px-1.5 py-0.5 text-[10px] rounded bg-slate-100 text-slate-600 font-normal">Cold-start</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3.5 font-mono text-slate-500 font-semibold">{{ $fc['sku'] }}</td>
                                <td class="px-4 py-3.5 text-center font-mono font-bold {{ $fc['current_stock'] <= $fc['min_stock'] ? 'text-rose-600' : 'text-slate-900' }}">
                                    {{ $fc['current_stock'] }}
                                </td>
                                <td class="px-4 py-3.5 text-right font-mono text-slate-600">{{ number_format($fc['recent_avg_daily_sales'], 2) }}/ngày</td>
                                <td class="px-4 py-3.5 text-right font-mono font-black text-indigo-600">
                                    {{ number_format($fc['total_predicted_demand'], 1) }} chiếc
                                </td>
                                <td class="px-4 py-3.5 text-center">
                                    @if($fc['trend'] === 'upward')
                                        <span class="text-emerald-700 font-bold">↑ Tăng ({{ $fc['trend_pct'] > 0 ? '+' : '' }}{{ $fc['trend_pct'] }}%)</span>
                                    @elseif($fc['trend'] === 'downward')
                                        <span class="text-rose-700 font-bold">↓ Giảm ({{ $fc['trend_pct'] }}%)</span>
                                    @else
                                        <span class="text-slate-600 font-semibold">→ Ổn định</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3.5">
                                    <span class="px-2.5 py-1 rounded-md text-[10px] font-bold border {{ $rBadge[1] }}">
                                        {{ $rBadge[0] }}
                                    </span>
                                </td>
                                <td class="px-5 py-3.5 text-right">
                                    <a href="{{ route('admin.ai.forecast', ['product_id' => $fc['product_id'], 'horizon_days' => $horizonDays]) }}" class="text-xs font-bold text-indigo-600 hover:underline">
                                        Biểu đồ →
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @elseif($health['online'])
        <!-- Untrained / Insufficient Data Empty State (No Fake Numbers) -->
        <div class="bg-white rounded-2xl border border-slate-200 p-12 text-center space-y-3 shadow-xs">
            <div class="w-12 h-12 rounded-2xl bg-amber-50 text-amber-600 flex items-center justify-center mx-auto">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
            </div>
            <h3 class="text-base font-bold text-slate-900">Chưa có kết quả dự báo vì mô hình chưa sẵn sàng</h3>
            <p class="text-xs text-slate-500 max-w-lg mx-auto leading-relaxed">
                Hệ thống không hiển thị số liệu dự báo giả lập khi chưa có mô hình thực tế. Hãy bấm nút <strong>"Huấn Luyện Ngay"</strong> ở phía trên để huấn luyện mô hình XGBoost từ dữ liệu lịch sử bán hàng.
            </p>
        </div>
    @endif

</div>
@endsection
