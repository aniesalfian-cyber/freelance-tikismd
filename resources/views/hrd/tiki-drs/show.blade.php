@extends('layouts.app', ['title' => 'Detail DRS: '.$import->drs_number, 'subtitle' => 'Rincian resi (Track No) dan status pengantaran kurir '.$import->tiki_courier_name])

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <a href="{{ route('hrd.tiki-drs.index', ['from' => $import->drs_date->toDateString(), 'to' => $import->drs_date->toDateString()]) }}"
           class="btn btn-ghost btn-sm min-h-11 px-4">
            <x-icon name="arrow-left" class="w-4 h-4" /> Kembali ke Rekap TIKI
        </a>
        <span class="badge {{ $import->gradeBadge() }} text-xs px-3 py-1.5">
            Rasio POD: {{ number_format($import->success_rate, 1) }}% (Grade {{ $import->gradeLabel() }})
        </span>
    </div>

    <!-- Header Info DRS & Kurir -->
    <div class="glass p-5 space-y-4">
        <div class="grid grid-cols-2 sm:grid-cols-5 gap-3 text-xs">
            <div>
                <div class="text-[10px] font-bold uppercase text-slate-500">Nomor DRS</div>
                <div class="font-mono font-extrabold text-slate-900 mt-0.5">{{ $import->drs_number }}</div>
            </div>
            <div>
                <div class="text-[10px] font-bold uppercase text-slate-500">Station &amp; Tanggal DRS</div>
                <div class="font-bold text-slate-900 mt-0.5">{{ $import->sta_code ?: '-' }} &bull; {{ $import->drs_date->format('d/m/Y') }}</div>
            </div>
            <div>
                <div class="text-[10px] font-bold uppercase text-slate-500">Kurir TIKI</div>
                <div class="font-bold text-slate-900 mt-0.5">{{ $import->tiki_courier_name }}</div>
                <div class="font-mono text-[11px] text-slate-500">{{ $import->tiki_courier_code ?: '-' }}</div>
            </div>
            <div>
                <div class="text-[10px] font-bold uppercase text-slate-500">Akun Sistem Tertaut</div>
                <div class="font-bold mt-0.5 {{ $import->courier ? 'text-emerald-700' : 'text-amber-700' }}">
                    {{ $import->courier?->name ?? 'Belum Tertaut' }}
                </div>
            </div>
            <div>
                <div class="text-[10px] font-bold uppercase text-slate-500">Rentang Update Mobile</div>
                <div class="font-mono font-bold text-slate-900 mt-0.5">
                    {{ $import->first_update_at?->format('H:i') ?? '-' }} - {{ $import->last_update_at?->format('H:i') ?? '-' }} WITA
                </div>
            </div>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-5 gap-2.5 pt-2 border-t border-slate-200 text-xs">
            <div class="p-3 rounded-xl bg-slate-50 border border-slate-200">
                <div class="text-[10px] font-bold uppercase text-slate-500">Total Resi</div>
                <div class="text-lg font-extrabold text-slate-900">{{ $import->total_resi }}</div>
            </div>
            <div class="p-3 rounded-xl bg-emerald-50 border border-emerald-200">
                <div class="text-[10px] font-bold uppercase text-emerald-700">POD (Terkirim)</div>
                <div class="text-lg font-extrabold text-emerald-800">{{ $import->pod_count }}</div>
            </div>
            <div class="p-3 rounded-xl bg-red-50 border border-red-200">
                <div class="text-[10px] font-bold uppercase text-red-700">DEX (Exception)</div>
                <div class="text-lg font-extrabold text-red-800">{{ $import->dex_count }}</div>
            </div>
            <div class="p-3 rounded-xl bg-slate-50 border border-slate-200">
                <div class="text-[10px] font-bold uppercase text-slate-500">Berat Act / Chg</div>
                <div class="text-lg font-extrabold text-slate-900">{{ number_format($import->total_actual_weight, 1) }} / {{ number_format($import->total_chargeable_weight, 1) }} kg</div>
            </div>
            <div class="p-3 rounded-xl bg-slate-50 border border-slate-200">
                <div class="text-[10px] font-bold uppercase text-slate-500">Total COD / DFOD</div>
                <div class="text-lg font-extrabold text-slate-900">Rp {{ number_format($import->total_cod_value + $import->total_dfod_value, 0, ',', '.') }}</div>
            </div>
        </div>
    </div>

    <!-- Filter Tabel Resi -->
    <div class="glass p-4">
        <form method="GET" action="{{ route('hrd.tiki-drs.show', $import) }}" class="flex flex-wrap items-end gap-3">
            <div class="flex-1 min-w-[200px]">
                <label for="s-q" class="label">Cari No. Resi / Penerima / Kode Status</label>
                <input id="s-q" type="text" name="q" value="{{ $search }}" placeholder="Ketik Track No atau nama penerima..." class="input min-h-11 text-xs">
            </div>
            <div class="w-44">
                <label for="s-status" class="label">Kategori Status</label>
                <select id="s-status" name="status" class="input min-h-11 text-xs">
                    <option value="">Semua ({{ $import->total_resi }})</option>
                    <option value="POD" @selected($statusFilter === 'POD')>POD Terkirim ({{ $import->pod_count }})</option>
                    <option value="DEX" @selected($statusFilter === 'DEX')>DEX Exception ({{ $import->dex_count }})</option>
                    <option value="OTHER" @selected($statusFilter === 'OTHER')>Lainnya ({{ $import->other_status_count }})</option>
                </select>
            </div>
            <button type="submit" class="btn btn-primary min-h-11 px-4 text-xs">Cari</button>
        </form>
    </div>

    <!-- Tabel Resi DRS -->
    <div class="glass p-4 sm:p-5">
        <div class="overflow-x-auto">
            <table class="tbl w-full text-xs">
                <thead>
                    <tr>
                        <th class="text-center w-10">No</th>
                        <th>Track No</th>
                        <th class="text-center">Product</th>
                        <th>Origin &rarr; Dest</th>
                        <th class="text-right">Berat (Act/Chg)</th>
                        <th class="text-right">COD / DFOD</th>
                        <th class="text-center">Status</th>
                        <th class="text-center">Update On</th>
                        <th class="text-center">Sumber</th>
                        <th>Receive By</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($items as $item)
                        <tr>
                            <td class="text-center font-mono">{{ $item->row_number }}</td>
                            <td class="font-mono font-bold text-slate-900">{{ $item->track_no }}</td>
                            <td class="text-center"><span class="badge badge-muted text-[10px]">{{ $item->product ?: '-' }}</span></td>
                            <td class="font-mono text-slate-700">{{ $item->origin ?: '-' }} &rarr; {{ $item->destination ?: '-' }}</td>
                            <td class="text-right font-mono">{{ number_format($item->actual_weight, 1) }} / {{ number_format($item->chargeable_weight, 1) }}</td>
                            <td class="text-right font-mono">{{ number_format($item->cod_value + $item->dfod_value, 0, ',', '.') }}</td>
                            <td class="text-center">
                                <span class="badge {{ $item->statusBadge() }} text-[10px]">{{ $item->status_code }}</span>
                            </td>
                            <td class="text-center font-mono">{{ $item->updated_on?->format('d/m/Y H:i') ?? '-' }}</td>
                            <td class="text-center text-[11px] font-mono text-slate-500">{{ $item->last_update_from ?: '-' }}</td>
                            <td class="font-semibold text-slate-800">{{ $item->receive_by ?: '-' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="text-center py-8 text-slate-500">Tidak ada resi yang sesuai filter pencarian.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
