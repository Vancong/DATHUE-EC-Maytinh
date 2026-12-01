@php
    $state = $modelStatus ?? 'untrained';
    $badgeMap = [
        'ready' => ['Model sẵn sàng', 'bg-emerald-50 text-emerald-700 border-emerald-200', 'bg-emerald-500'],
        'training' => ['Model đang huấn luyện', 'bg-blue-50 text-blue-700 border-blue-200', 'bg-blue-500 animate-pulse'],
        'untrained' => ['Model chưa huấn luyện', 'bg-amber-50 text-amber-700 border-amber-200', 'bg-amber-500'],
        'insufficient_data' => ['Không đủ dữ liệu', 'bg-orange-50 text-orange-700 border-orange-200', 'bg-orange-500'],
        'error' => ['Model lỗi', 'bg-rose-50 text-rose-700 border-rose-200', 'bg-rose-500'],
        'offline' => ['AI Service Offline', 'bg-slate-100 text-slate-700 border-slate-300', 'bg-slate-500'],
    ];
    $badge = $badgeMap[$state] ?? $badgeMap['error'];
@endphp

<div class="bg-white rounded-2xl border border-slate-200/90 p-3 shadow-xs flex flex-wrap items-center justify-between gap-3">
    <div class="flex flex-wrap items-center gap-2">
        <a href="{{ route('admin.ai.dashboard') }}" class="px-3.5 py-2 rounded-xl text-xs font-semibold transition-colors {{ request()->routeIs('admin.ai.dashboard') ? 'bg-indigo-600 text-white shadow-xs' : 'text-slate-600 hover:bg-slate-100' }}">
            AI Dashboard
        </a>
        <a href="{{ route('admin.ai.forecast') }}" class="px-3.5 py-2 rounded-xl text-xs font-semibold transition-colors {{ request()->routeIs('admin.ai.forecast*') ? 'bg-indigo-600 text-white shadow-xs' : 'text-slate-600 hover:bg-slate-100' }}">
            Dự Báo Chi Tiết
        </a>
        <a href="{{ route('admin.ai.recommendations') }}" class="px-3.5 py-2 rounded-xl text-xs font-semibold transition-colors {{ request()->routeIs('admin.ai.recommendations*') ? 'bg-indigo-600 text-white shadow-xs' : 'text-slate-600 hover:bg-slate-100' }}">
            Đề Xuất Nhập Kho
        </a>
        <a href="{{ route('admin.ai.evaluation') }}" class="px-3.5 py-2 rounded-xl text-xs font-semibold transition-colors {{ request()->routeIs('admin.ai.evaluation') ? 'bg-indigo-600 text-white shadow-xs' : 'text-slate-600 hover:bg-slate-100' }}">
            Đánh Giá Mô Hình
        </a>
        <a href="{{ route('admin.ai.history') }}" class="px-3.5 py-2 rounded-xl text-xs font-semibold transition-colors {{ request()->routeIs('admin.ai.history') ? 'bg-indigo-600 text-white shadow-xs' : 'text-slate-600 hover:bg-slate-100' }}">
            Lịch Sử Dự Báo
        </a>
    </div>

    <div class="flex items-center gap-2.5">
        <span class="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl text-xs font-semibold border {{ $badge[1] }}">
            <span class="w-2 h-2 rounded-full {{ $badge[2] }}"></span>
            {{ $badge[0] }}
        </span>
        @if(!empty($health['model_version']))
            <span class="px-2.5 py-1.5 rounded-xl bg-slate-100 text-slate-700 font-mono text-[11px] font-semibold">
                {{ $health['model_version'] }}
            </span>
        @endif
    </div>
</div>
