@extends('layouts.app', ['title' => 'Detail DRS TIKI: '.$batch->drs_number, 'subtitle' => ($batch->courier?->name ?? $batch->tiki_courier_name).' • Tanggal DRS '.($batch->drs_date?->format('d/m/Y') ?? '-')])

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <a href="{{ route('hrd.tiki-performance.index') }}" class="btn btn-ghost btn-sm min-h-11 px-4 text-xs">
            <x-icon name="arrow-left" class="w-4 h-4" />
            <span>Kembali ke Rekap TIKI</span>
        </a>
        <div class="flex items-center gap-2">
            <span class="badge {{ \App\Models\TikiDrsBatch::badgeForGrade($batch->performance_grade) }} text-xs px-3 py-1.5 font-extrabold">
                Grade {{ $batch->performance_grade }} (POD {{ number_format($batch->pod_rate, 2) }}%)
            </span>
        </div>
    </div>

    <!-- Header & Tautan Kurir -->
    <div class="glass p-5 grid grid-cols-1 lg:grid-cols-3 gap-4 items-start">
        <div class="lg:col-span-2 grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
            <div>
                <div class="text-[10px] font-bold uppercase text-slate-500">Nomor DRS</div>
                <div class="font-mono font-extrabold text-slate-900 mt-0.5">{{ $batch->drs_number }}</div>
                <div class="text-[11px] text-slate-500">STA: {{ $batch->sta_code ?: '-' }}</div>
            </div>
            <div>
                <div class="text-[10px] font-bold uppercase text-slate-500">Kurir TIKI</div>
                <div class="font-extrabold text-slate-900 mt-0.5">{{ $batch->tiki_courier_name }}</div>
                <div class="font-mono text-[11px] text-slate-600">{{ $batch->tiki_courier_code ?: '-' }}</div>
            </div>
            <div>
                <div class="text-[10px] font-bold uppercase text-slate-500">Total Resi / POD / DEX</div>
                <div class="font-extrabold text-slate-900 mt-0.5">
                    {{ $batch->total_awb }} /
                    <span class="text-emerald-700">{{ $batch->pod_count }} POD</span> /
                    <span class="text-red-700">{{ $batch->dex_count }} DEX</span>
                </div>
                <div class="text-[11px] text-slate-500">{{ number_format($batch->total_chargeable_weight, 1) }} kg charge</div>
            </div>
            <div>
                <div class="text-[10px] font-bold uppercase text-slate-500">Kecepatan Update Mobile</div>
                <div class="font-extrabold text-blue-700 mt-0.5">{{ number_format($batch->avg_awb_per_hour, 1) }} resi/jam</div>
                <div class="font-mono text-[11px] text-slate-600">
                    {{ $batch->first_update_at?->format('H:i') ?? '-' }} - {{ $batch->last_update_at?->format('H:i') ?? '-' }} ({{ $batch->spanFormatted() }})
                </div>
            </div>
        </div>

        <div class="border-t lg:border-t-0 lg:border-l border-slate-200 pt-3 lg:pt-0 lg:pl-4 space-y-2">
            <div class="text-[11px] font-bold uppercase text-slate-500">Tautan ke Kurir Sistem</div>
            @if(auth()->user()->canManage())
                <form method="POST" action="{{ route('hrd.tiki-performance.bind-courier', $batch) }}" class="space-y-2">
                    @csrf
                    <select name="user_id" required class="input min-h-11 text-xs">
                        <option value="">-- Pilih Akun Kurir Delivery --</option>
                        @foreach($couriers as $c)
                            <option value="{{ $c->id }}" @selected($batch->user_id === $c->id)>
                                {{ $c->name }} ({{ $c->divisionName() }})
                            </option>
                        @endforeach
                    </select>
                    <input type="hidden" name="bind_courier_code" value="1">
                    <button type="submit" class="btn btn-primary btn-sm min-h-11 w-full text-xs font-bold">
                        {{ $batch->user_id ? 'Perbarui Tautan Kurir' : 'Tautkan Kurir & Simpan Kode TIKI' }}
                    </button>
                </form>
            @else
                <div class="font-bold text-slate-900 text-xs">{{ $batch->courier?->name ?? 'Belum tertaut ke akun sistem' }}</div>
            @endif
        </div>
    </div>

    <!-- Breakdown Produk, Status & Per Jam -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <div class="glass p-4 space-y-2.5">
            <h3 class="text-xs font-extrabold uppercase text-slate-700">Rincian Status &amp; Layanan Produk</h3>
            <div class="flex flex-wrap gap-2 text-xs">
                @foreach(($batch->status_breakdown ?? []) as $st => $cnt)
                    <span class="badge {{ str_starts_with($st, 'POD') ? 'badge-success' : (str_starts_with($st, 'DEX') ? 'badge-danger' : 'badge-warning') }}">
                        {{ $st }}: {{ $cnt }} resi
                    </span>
                @endforeach
            </div>
            <div class="flex flex-wrap gap-2 text-xs pt-2 border-t border-slate-200">
                @foreach(($batch->product_breakdown ?? []) as $pr => $cnt)
                    <span class="badge badge-info">{{ $pr }}: {{ $cnt }} paket</span>
                @endforeach
            </div>
        </div>

        <div class="glass p-4 space-y-2.5">
            <h3 class="text-xs font-extrabold uppercase text-slate-700">Produktivitas Pengantaran per Jam</h3>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-xs">
                @forelse($hourlyStats as $hs)
                    <div class="p-2 rounded-xl bg-slate-50 border border-slate-200">
                        <div class="font-mono font-bold text-slate-900">{{ $hs['hour'] }}</div>
                        <div class="text-[11px] text-emerald-800 font-semibold">{{ $hs['pod'] }} POD</div>
                        @if($hs['dex'] > 0)
                            <div class="text-[11px] text-red-700 font-semibold">{{ $hs['dex'] }} DEX</div>
                        @endif
                    </div>
                @empty
                    <div class="col-span-4 text-slate-500 text-xs">Tidak ada timestamp update per resi.</div>
                @endforelse
            </div>
        </div>
    </div>

    <!-- Daftar Resi / Track No Lengkap -->
    <div class="glass p-5 space-y-3" x-data="{ filterCat: 'all', q: '' }">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="text-sm font-extrabold text-slate-900">Daftar Resi / Airwaybill ({{ $batch->items->count() }})</h3>
            <div class="flex flex-wrap items-center gap-2">
                <select x-model="filterCat" class="input min-h-11 text-xs sm:w-40">
                    <option value="all">Semua Status</option>
                    <option value="pod">Hanya POD (Sukses)</option>
                    <option value="dex">Hanya DEX (Kendala)</option>
                    <option value="other">Status Lain</option>
                </select>
                <input type="text" x-model="q" placeholder="Cari Track No / Penerima..." class="input min-h-11 text-xs sm:w-56">
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="tbl w-full text-xs">
                <thead>
                    <tr>
                        <th class="text-center w-10">No</th>
                        <th>Track No</th>
                        <th>Produk</th>
                        <th>Origin &rarr; Dest</th>
                        <th class="text-right">Berat (Act/Chg)</th>
                        <th class="text-right">COD / DFOD</th>
                        <th class="text-center">Status</th>
                        <th class="text-center">Waktu Update</th>
                        <th>Source</th>
                        <th>Penerima (Receive By)</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($batch->items as $item)
                        @php($hay = strtolower($item->track_no.' '.($item->receive_by ?? '').' '.$item->status_code.' '.($item->destination ?? '')))
                        <tr x-show="(filterCat === 'all' || filterCat === '{{ $item->status_category }}') && (!q.trim() || @js($hay).includes(q.trim().toLowerCase()))">
                            <td class="text-center font-mono">{{ $item->line_no }}</td>
                            <td class="font-mono font-bold text-slate-900">{{ $item->track_no }}</td>
                            <td><span class="badge badge-muted text-[10px]">{{ $item->product ?: '-' }}</span></td>
                            <td class="font-mono text-slate-700">{{ $item->origin ?: '-' }} &rarr; {{ $item->destination ?: '-' }}</td>
                            <td class="text-right font-mono">{{ number_format($item->actual_weight, 1) }} / {{ number_format($item->chargeable_weight, 1) }}</td>
                            <td class="text-right font-mono">
                                {{ ($item->cod_value > 0 || $item->dfod_value > 0) ? number_format($item->cod_value + $item->dfod_value, 0, ',', '.') : '0' }}
                            </td>
                            <td class="text-center">
                                <span class="badge {{ $item->statusBadge() }} text-[10px]">{{ $item->status_code }}</span>
                            </td>
                            <td class="text-center font-mono">{{ $item->updated_on?->format('d/m/Y H:i') ?? '-' }}</td>
                            <td class="font-mono text-slate-600">{{ $item->last_update_from ?: '-' }}</td>
                            <td class="font-semibold text-slate-900">{{ $item->receive_by ?: '-' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
