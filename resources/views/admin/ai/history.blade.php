@extends('layouts.admin')

@section('title', 'Lịch Sử Chạy Dự Báo & Huấn Luyện AI – TechStore Admin')
@section('header_title', 'Nhật Ký Huấn Luyện & Lịch Sử Chạy Dự Báo AI')

@section('content')
<div class="space-y-6">

    @include('admin.ai._nav', ['modelStatus' => $modelStatus ?? 'ready', 'health' => $health])

    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden">
        <div class="p-5 border-b border-slate-100 flex items-center justify-between">
            <div>
                <h3 class="text-sm font-bold text-slate-900">Lịch Sử Các Phiên Chạy AI Đã Lưu Trong Cơ Sở Dữ Liệu (<code class="font-mono">ai_forecast_runs</code>)</h3>
                <p class="text-xs text-slate-500 mt-0.5">Theo dõi phiên bản mô hình, nguồn dữ liệu, số lượng kết quả và người kích hoạt</p>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-xs text-left text-slate-700">
                <thead class="bg-slate-50 text-slate-500 uppercase text-[10px] tracking-wider border-b border-slate-200">
                    <tr>
                        <th class="px-5 py-3.5">Mã phiên chạy</th>
                        <th class="px-4 py-3.5">Loại tác vụ</th>
                        <th class="px-4 py-3.5">Phiên bản Model</th>
                        <th class="px-4 py-3.5">Nguồn dữ liệu</th>
                        <th class="px-4 py-3.5 text-center">Chu kỳ</th>
                        <th class="px-4 py-3.5 text-center">Bản ghi kết quả</th>
                        <th class="px-4 py-3.5">Trạng thái</th>
                        <th class="px-4 py-3.5">Người chạy</th>
                        <th class="px-5 py-3.5 text-right">Thời gian</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($runs as $run)
                        <tr class="hover:bg-slate-50">
                            <td class="px-5 py-3.5 font-mono font-bold text-blue-600">{{ $run->run_code }}</td>
                            <td class="px-4 py-3.5 font-semibold text-slate-800">
                                @if($run->forecast_type === 'training')
                                    Huấn luyện XGBoost
                                @elseif($run->forecast_type === 'batch_forecast')
                                    Dự báo toàn danh mục
                                @else
                                    Dự báo đơn sản phẩm
                                @endif
                            </td>
                            <td class="px-4 py-3.5 font-mono text-slate-600">{{ $run->model_version ?? '—' }}</td>
                            <td class="px-4 py-3.5">
                                <span class="px-2 py-0.5 rounded bg-slate-100 text-slate-700 font-mono text-[10px]">{{ $run->training_data_source }}</span>
                            </td>
                            <td class="px-4 py-3.5 text-center font-mono">{{ $run->forecast_days }} ngày</td>
                            <td class="px-4 py-3.5 text-center font-mono font-bold">{{ $run->results_count }}</td>
                            <td class="px-4 py-3.5">
                                @if($run->status === 'completed')
                                    <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">✓ Hoàn tất</span>
                                @elseif($run->status === 'insufficient_data')
                                    <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200">▲ Thiếu dữ liệu</span>
                                @else
                                    <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-rose-50 text-rose-700 border border-rose-200">✕ {{ $run->status }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-3.5 text-slate-600">{{ $run->triggeredByUser->name ?? 'System' }}</td>
                            <td class="px-5 py-3.5 text-right font-mono text-slate-500">{{ $run->created_at?->format('d/m/Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="px-5 py-10 text-center text-slate-400">Chưa có bản ghi phiên chạy AI nào được lưu.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($runs->hasPages())
            <div class="p-4 border-t border-slate-100">
                {{ $runs->links() }}
            </div>
        @endif
    </div>

</div>
@endsection
