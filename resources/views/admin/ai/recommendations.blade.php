@extends('layouts.admin')

@section('title', 'Đề Xuất Nhập Kho AI – TechStore Admin')
@section('header_title', 'Đề Xuất Nhập Kho Thông Minh (Inventory Recommendation)')

@section('content')
@php
    $summary = $recommendationData['summary'] ?? ['CRITICAL' => 0, 'WARNING' => 0, 'NORMAL' => 0, 'OVERSTOCK' => 0, 'total_recommended_units' => 0];
    $items = $recommendationData['items'] ?? [];
@endphp

<div class="space-y-6">

    @include('admin.ai._nav', ['modelStatus' => $modelStatus, 'health' => $health])

    <!-- Advisory Notice & Editable Assumptions -->
    <div class="bg-white rounded-2xl border border-slate-200/90 p-5 shadow-xs space-y-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h3 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                    Cấu Hình Giả Định Nhập Kho (Editable Policy Assumptions)
                    <span class="px-2 py-0.5 rounded-md bg-amber-50 text-amber-700 border border-amber-200 text-[10px] font-bold">Giả định mặc định</span>
                </h3>
                <p class="text-xs text-slate-500 mt-1 max-w-3xl">
                    Bảng <code class="font-mono">suppliers</code> hiện tại không lưu thời gian cung ứng (lead time) riêng từng nhà cung cấp.
                    Hệ thống áp dụng tham số giả định chung bên dưới và <strong>chỉ đưa ra khuyến nghị</strong> — không tự động tạo phiếu nhập hay sửa <code class="font-mono">stock_quantity</code>.
                </p>
            </div>

            <div class="inline-flex rounded-xl bg-slate-100 p-1">
                <a href="{{ route('admin.ai.recommendations', ['horizon_days' => 7, 'alert_level' => $alertFilter]) }}" class="px-3 py-1.5 rounded-lg text-xs font-bold {{ $horizonDays === 7 ? 'bg-white text-indigo-600 shadow-xs' : 'text-slate-600' }}">7 ngày</a>
                <a href="{{ route('admin.ai.recommendations', ['horizon_days' => 30, 'alert_level' => $alertFilter]) }}" class="px-3 py-1.5 rounded-lg text-xs font-bold {{ $horizonDays === 30 ? 'bg-white text-indigo-600 shadow-xs' : 'text-slate-600' }}">30 ngày</a>
            </div>
        </div>

        <form action="{{ route('admin.ai.recommendations.policy') }}" method="POST" class="grid grid-cols-1 sm:grid-cols-5 gap-3 pt-3 border-t border-slate-100">
            @csrf
            <input type="hidden" name="horizon_days" value="{{ $horizonDays }}">
            <div>
                <label class="block text-[11px] font-semibold text-slate-600 mb-1">Lead time (ngày)</label>
                <input type="number" name="lead_time_days" value="{{ $policy['lead_time_days'] }}" min="1" max="60" class="w-full px-3 py-2 rounded-xl border border-slate-300 text-xs">
            </div>
            <div>
                <label class="block text-[11px] font-semibold text-slate-600 mb-1">Safety stock (ngày bán)</label>
                <input type="number" name="safety_stock_days" value="{{ $policy['safety_stock_days'] }}" min="0" max="30" class="w-full px-3 py-2 rounded-xl border border-slate-300 text-xs">
            </div>
            <div>
                <label class="block text-[11px] font-semibold text-slate-600 mb-1">Hệ số Z phục vụ</label>
                <input type="number" step="0.01" name="service_level_z" value="{{ $policy['service_level_z'] }}" min="0.5" max="3.5" class="w-full px-3 py-2 rounded-xl border border-slate-300 text-xs">
            </div>
            <div>
                <label class="block text-[11px] font-semibold text-slate-600 mb-1">Ngưỡng Overstock (ngày)</label>
                <input type="number" name="overstock_days_threshold" value="{{ $policy['overstock_days_threshold'] }}" min="15" max="365" class="w-full px-3 py-2 rounded-xl border border-slate-300 text-xs">
            </div>
            <div class="flex items-end">
                <button type="submit" class="w-full py-2 px-4 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold shadow-xs transition-colors">
                    Lưu Giả Định
                </button>
            </div>
        </form>
    </div>

    @if($apiError)
        <div class="p-4 rounded-2xl bg-amber-50 border border-amber-200 text-amber-900 text-xs">
            <strong>Thông báo:</strong> {{ $apiError }}
        </div>
    @endif

    <!-- Alert Summary Filters -->
    <div class="grid grid-cols-2 sm:grid-cols-5 gap-3">
        <a href="{{ route('admin.ai.recommendations', ['horizon_days' => $horizonDays]) }}" class="bg-white p-4 rounded-2xl border {{ $alertFilter === '' ? 'border-indigo-500 ring-2 ring-indigo-100' : 'border-slate-200' }} shadow-xs block">
            <span class="text-[10px] font-bold text-slate-400 uppercase block">Tổng cần nhập thêm</span>
            <span class="text-xl font-black font-mono text-indigo-600 mt-1 block">{{ number_format($summary['total_recommended_units']) }}</span>
        </a>
        <a href="{{ route('admin.ai.recommendations', ['horizon_days' => $horizonDays, 'alert_level' => 'CRITICAL']) }}" class="bg-white p-4 rounded-2xl border {{ $alertFilter === 'CRITICAL' ? 'border-rose-500 ring-2 ring-rose-100' : 'border-slate-200' }} shadow-xs block">
            <span class="text-[10px] font-bold text-rose-600 uppercase block">CRITICAL (Nguy cơ hết)</span>
            <span class="text-xl font-black font-mono text-rose-600 mt-1 block">{{ $summary['CRITICAL'] }}</span>
        </a>
        <a href="{{ route('admin.ai.recommendations', ['horizon_days' => $horizonDays, 'alert_level' => 'WARNING']) }}" class="bg-white p-4 rounded-2xl border {{ $alertFilter === 'WARNING' ? 'border-amber-500 ring-2 ring-amber-100' : 'border-slate-200' }} shadow-xs block">
            <span class="text-[10px] font-bold text-amber-600 uppercase block">WARNING (Tồn thấp)</span>
            <span class="text-xl font-black font-mono text-amber-600 mt-1 block">{{ $summary['WARNING'] }}</span>
        </a>
        <a href="{{ route('admin.ai.recommendations', ['horizon_days' => $horizonDays, 'alert_level' => 'NORMAL']) }}" class="bg-white p-4 rounded-2xl border {{ $alertFilter === 'NORMAL' ? 'border-emerald-500 ring-2 ring-emerald-100' : 'border-slate-200' }} shadow-xs block">
            <span class="text-[10px] font-bold text-emerald-600 uppercase block">NORMAL (Phù hợp)</span>
            <span class="text-xl font-black font-mono text-emerald-600 mt-1 block">{{ $summary['NORMAL'] }}</span>
        </a>
        <a href="{{ route('admin.ai.recommendations', ['horizon_days' => $horizonDays, 'alert_level' => 'OVERSTOCK']) }}" class="bg-white p-4 rounded-2xl border {{ $alertFilter === 'OVERSTOCK' ? 'border-indigo-500 ring-2 ring-indigo-100' : 'border-slate-200' }} shadow-xs block">
            <span class="text-[10px] font-bold text-indigo-600 uppercase block">OVERSTOCK (Dư thừa)</span>
            <span class="text-xl font-black font-mono text-indigo-600 mt-1 block">{{ $summary['OVERSTOCK'] }}</span>
        </a>
    </div>

    <!-- Formula Note -->
    <div class="p-3.5 rounded-2xl bg-slate-900 text-slate-200 text-xs font-mono">
        ROP = ceil(TB_Ngày × Lead_Time + Safety_Stock) &nbsp;|&nbsp;
        Đề_Xuất_Nhập = max(0, ceil(max(Dự_Báo_{{ $horizonDays }}N, TB_Ngày × Lead_Time) + Safety_Stock − Tồn_Hiện_Tại − Hàng_Đang_Về))
    </div>

    <!-- Recommendations Table -->
    <div class="bg-white rounded-2xl border border-slate-200/90 shadow-xs overflow-hidden">
        <div class="p-5 border-b border-slate-100 flex items-center justify-between">
            <h3 class="text-sm font-bold text-slate-900">Danh Sách Đề Xuất Nhập Kho ({{ $horizonDays }} Ngày)</h3>
            @if($alertFilter)
                <a href="{{ route('admin.ai.recommendations', ['horizon_days' => $horizonDays]) }}" class="text-xs font-semibold text-blue-600 hover:underline">Bỏ lọc {{ $alertFilter }}</a>
            @endif
        </div>

        @if(!empty($items))
            <div class="overflow-x-auto">
                <table class="w-full text-xs text-left text-slate-700">
                    <thead class="bg-slate-50 text-slate-500 uppercase text-[10px] tracking-wider border-b border-slate-200">
                        <tr>
                            <th class="px-5 py-3">Sản phẩm</th>
                            <th class="px-3 py-3 text-center">Tồn hiện tại</th>
                            <th class="px-3 py-3 text-center">Dự báo {{ $horizonDays }}d</th>
                            <th class="px-3 py-3 text-center">Safety Stock</th>
                            <th class="px-3 py-3 text-center">ROP</th>
                            <th class="px-3 py-3 text-center">Đề xuất nhập</th>
                            <th class="px-3 py-3 text-center">Cảnh báo</th>
                            <th class="px-5 py-3">Giải thích khuyến nghị &amp; Thao tác</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($items as $item)
                            @php
                                $badgeClass = match($item['alert_level']) {
                                    'CRITICAL' => 'bg-rose-50 text-rose-700 border-rose-200',
                                    'WARNING' => 'bg-amber-50 text-amber-700 border-amber-200',
                                    'OVERSTOCK' => 'bg-indigo-50 text-indigo-700 border-indigo-200',
                                    default => 'bg-emerald-50 text-emerald-700 border-emerald-200',
                                };
                            @endphp
                            <tr class="hover:bg-slate-50 align-top">
                                <td class="px-5 py-3.5 min-w-[200px]">
                                    <p class="font-bold text-slate-900">{{ $item['product_name'] }}</p>
                                    <span class="font-mono text-[10px] text-slate-400">SKU: {{ $item['sku'] }}</span>
                                </td>
                                <td class="px-3 py-3.5 text-center font-mono font-bold">{{ $item['current_stock'] }}</td>
                                <td class="px-3 py-3.5 text-center font-mono font-semibold text-indigo-700">{{ number_format($item['forecast_demand'], 1) }}</td>
                                <td class="px-3 py-3.5 text-center font-mono">{{ $item['safety_stock'] }}</td>
                                <td class="px-3 py-3.5 text-center font-mono">{{ $item['reorder_point'] }}</td>
                                <td class="px-3 py-3.5 text-center font-mono font-black text-sm {{ $item['recommended_import_quantity'] > 0 ? 'text-rose-600' : 'text-slate-400' }}">
                                    {{ $item['recommended_import_quantity'] > 0 ? '+'.$item['recommended_import_quantity'] : '0' }}
                                </td>
                                <td class="px-3 py-3.5 text-center">
                                    <span class="px-2.5 py-0.5 rounded-md text-[10px] font-bold border {{ $badgeClass }}">
                                        {{ $item['alert_level'] }}
                                    </span>
                                </td>
                                <td class="px-5 py-3.5 min-w-[280px] space-y-1.5">
                                    <p class="text-[11px] text-slate-600 leading-relaxed">{{ $item['explanation'] }}</p>
                                    @if($item['recommended_import_quantity'] > 0)
                                        <a href="{{ route('admin.inventory.index', ['keyword' => $item['sku']]) }}" class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-blue-600 hover:bg-blue-700 text-white text-[11px] font-bold transition-colors">
                                            Đi tới Nhập Kho (+{{ $item['recommended_import_quantity'] }}) →
                                        </a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="p-10 text-center text-xs text-slate-400">
                Chưa có dữ liệu đề xuất nhập kho phù hợp.
            </div>
        @endif
    </div>

</div>
@endsection
