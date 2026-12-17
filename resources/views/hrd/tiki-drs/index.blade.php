@extends('layouts.app', ['title' => 'Performa Delivery Aplikasi TIKI (DRS)', 'subtitle' => 'Impor export Delivery Run Sheet (DRS) dari aplikasi TIKI & peringkat performa pengantaran kurir'])

@section('content')
@php
    $s = $data['summary'];
    $leaderboard = $data['leaderboard'];
    $imports = $data['imports'];
@endphp

<div class="space-y-5">
    <!-- Ringkasan KPI Performa Delivery TIKI -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4">
        <div class="glass p-4">
            <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Total DRS &amp; Kurir</div>
            <div class="mt-1 flex items-baseline gap-1.5">
                <span class="text-2xl font-extrabold text-slate-900">{{ number_format($s['total_drs']) }}</span>
                <span class="text-xs text-slate-500">DRS / {{ $s['total_couriers'] }} kurir</span>
            </div>
            <div class="text-[11px] text-slate-600 mt-0.5">Periode {{ \Carbon\Carbon::parse($data['from'])->format('d/m/Y') }} - {{ \Carbon\Carbon::parse($data['to'])->format('d/m/Y') }}</div>
        </div>

        <div class="glass p-4">
            <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Total Resi (Track No)</div>
            <div class="mt-1 text-2xl font-extrabold text-orange-700">{{ number_format($s['total_resi']) }}</div>
            <div class="text-[11px] text-slate-600 mt-0.5">Total berat {{ number_format($s['total_actual_weight'], 1) }} kg</div>
        </div>

        <div class="glass p-4">
            <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Terkirim (POD) &amp; Rasio</div>
            <div class="mt-1 flex items-baseline gap-2">
                <span class="text-2xl font-extrabold text-emerald-700">{{ number_format($s['total_pod']) }}</span>
                <span class="badge badge-success text-[10px]">{{ number_format($s['success_rate'], 1) }}%</span>
            </div>
            <div class="text-[11px] text-slate-600 mt-0.5">Persentase keberhasilan pengantaran</div>
        </div>

        <div class="glass p-4">
            <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Exception (DEX) &amp; COD</div>
            <div class="mt-1 flex items-baseline gap-2">
                <span class="text-2xl font-extrabold text-red-700">{{ number_format($s['total_dex']) }}</span>
                <span class="text-xs font-mono text-slate-600">Rp {{ number_format($s['total_cod_value'] + $s['total_dfod_value'], 0, ',', '.') }}</span>
            </div>
            <div class="text-[11px] text-slate-600 mt-0.5">Resi gagal antar / perlu tindak lanjut</div>
        </div>
    </div>

    @if(auth()->user()->canManage())
        <!-- Form Impor File Export Aplikasi TIKI (.xlsx / .xls / .csv) -->
        <div class="glass p-4 sm:p-5 border border-orange-200 bg-orange-50/30 space-y-3">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h2 class="text-sm sm:text-base font-extrabold text-slate-900">Impor Data DRS Aplikasi TIKI</h2>
                    <p class="text-xs text-slate-600">
                        Unggah langsung file export Excel/CSV dari aplikasi TIKI (memuat header DRS, STA Code, DRS Date, Courier Code, Courier Name, dan tabel Track No). Bisa memilih beberapa file sekaligus.
                    </p>
                </div>
                <span class="badge badge-orange text-[10px]">Auto-Deteksi Kurir &amp; Anti-Duplikat</span>
            </div>

            <form method="POST" action="{{ route('hrd.tiki-drs.import') }}" enctype="multipart/form-data"
                  class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
                @csrf
                <div class="md:col-span-6">
                    <label for="tiki-files" class="label">File Export DRS TIKI (.xlsx / .xls / .csv)</label>
                    <input id="tiki-files" type="file" name="files[]" multiple accept=".xlsx,.xls,.csv,.txt" required
                           class="input min-h-11 py-2 text-xs file:mr-3 file:py-1 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-bold file:bg-orange-600 file:text-white">
                </div>

                <div class="md:col-span-4">
                    <label for="tiki-courier-override" class="label">Tautkan ke Kurir (Opsional)</label>
                    <select id="tiki-courier-override" name="user_id" class="input min-h-11 text-xs">
                        <option value="">Otomatis deteksi dari Kode / Nama Kurir TIKI</option>
                        @foreach($couriers as $c)
                            <option value="{{ $c->id }}">
                                {{ $c->name }} {{ $c->tiki_courier_code ? '['.$c->tiki_courier_code.']' : '' }} ({{ $c->divisionName() }})
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="md:col-span-2">
                    <button type="submit" class="btn btn-primary min-h-11 w-full text-xs font-extrabold">
                        <x-icon name="upload" class="w-4 h-4" />
                        <span>Impor DRS</span>
                    </button>
                </div>
            </form>
        </div>
    @endif

    <!-- Filter Periode & Ekspor PDF -->
    <div class="glass p-4">
        <form method="GET" action="{{ route('hrd.tiki-drs.index') }}" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 items-end">
            <div>
                <label for="f-from" class="label">Dari Tanggal DRS</label>
                <input id="f-from" type="date" name="from" value="{{ $data['from'] }}" class="input min-h-11 text-xs">
            </div>
            <div>
                <label for="f-to" class="label">Sampai Tanggal DRS</label>
                <input id="f-to" type="date" name="to" value="{{ $data['to'] }}" class="input min-h-11 text-xs">
            </div>
            <div>
                <label for="f-user" class="label">Kurir Internal</label>
                <select id="f-user" name="user_id" class="input min-h-11 text-xs">
                    <option value="">Semua Kurir</option>
                    @foreach($couriers as $c)
                        <option value="{{ $c->id }}" @selected((string) ($filters['user_id'] ?? '') === (string) $c->id)>
                            {{ $c->name }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="f-sta" class="label">Station (STA)</label>
                <select id="f-sta" name="sta_code" class="input min-h-11 text-xs">
                    <option value="">Semua Station</option>
                    @foreach($data['stations'] as $sta)
                        <option value="{{ $sta }}" @selected(($filters['sta_code'] ?? '') === $sta)>{{ $sta }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex items-center gap-2">
                <button type="submit" class="btn btn-primary min-h-11 flex-1 text-xs">Filter</button>
                <a href="{{ route('hrd.tiki-drs.index') }}" class="btn btn-ghost min-h-11 px-3 text-xs">Reset</a>
            </div>
            <div>
                <a href="{{ route('hrd.tiki-drs.pdf', request()->query()) }}"
                   class="btn btn-ghost min-h-11 w-full text-xs font-extrabold border border-slate-300">
                    <x-icon name="download" class="w-4 h-4 text-orange-600" />
                    <span>Unduh PDF</span>
                </a>
            </div>
        </form>
    </div>

    <!-- Peringkat Performa Kurir Delivery Berdasarkan Data TIKI -->
    <div class="glass p-4 sm:p-5 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 class="text-sm sm:text-base font-extrabold text-slate-900">Peringkat Performa Kurir Delivery (Aplikasi TIKI)</h2>
                <p class="text-xs text-slate-600">Rekap akumulasi keberhasilan pengantaran (POD), Delivery Exception (DEX), bobot paket, dan kecepatan pengantaran per kurir.</p>
            </div>
            @if($s['unmatched_drs_count'] > 0)
                <span class="badge badge-warning text-[10px]">{{ $s['unmatched_drs_count'] }} DRS belum tertaut akun</span>
            @endif
        </div>

        <div class="overflow-x-auto">
            <table class="tbl w-full text-xs">
                <thead>
                    <tr>
                        <th class="text-center w-10">Rank</th>
                        <th>Kurir &amp; Kode TIKI</th>
                        <th class="text-center">DRS / Hari</th>
                        <th class="text-center">Total Resi</th>
                        <th class="text-center">POD</th>
                        <th class="text-center">DEX</th>
                        <th class="text-center">Rasio POD</th>
                        <th class="text-right">Berat (kg)</th>
                        <th class="text-right">COD / DFOD</th>
                        <th class="text-center">Kecepatan</th>
                        <th>Rincian Produk &amp; Exception</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($leaderboard as $idx => $row)
                        <tr>
                            <td class="text-center font-extrabold text-slate-700">#{{ $idx + 1 }}</td>
                            <td>
                                <div class="font-extrabold text-slate-900">{{ $row['display_name'] }}</div>
                                <div class="text-[11px] font-mono text-slate-600">
                                    {{ $row['tiki_courier_code'] }}
                                    @if($row['is_linked'])
                                        &bull; <span class="text-emerald-700 font-semibold">{{ $row['division'] }}</span>
                                    @else
                                        &bull; <span class="text-amber-700 font-semibold">Belum tertaut akun</span>
                                    @endif
                                </div>
                            </td>
                            <td class="text-center font-mono">{{ $row['drs_count'] }} ({{ $row['active_days'] }}h)</td>
                            <td class="text-center font-mono font-bold">{{ number_format($row['total_resi']) }}</td>
                            <td class="text-center font-mono font-extrabold text-emerald-700">{{ number_format($row['pod_count']) }}</td>
                            <td class="text-center font-mono font-bold text-red-700">{{ number_format($row['dex_count']) }}</td>
                            <td class="text-center">
                                <span class="badge {{ $row['grade_badge'] }} text-[10px]">
                                    {{ number_format($row['success_rate'], 1) }}% ({{ $row['grade'] }})
                                </span>
                            </td>
                            <td class="text-right font-mono">{{ number_format($row['total_actual_weight'], 1) }} kg</td>
                            <td class="text-right font-mono">Rp {{ number_format($row['total_cod_value'] + $row['total_dfod_value'], 0, ',', '.') }}</td>
                            <td class="text-center font-mono">
                                @if($row['pod_per_hour'] > 0)
                                    <div class="font-bold text-blue-800">{{ $row['pod_per_hour'] }}/jam</div>
                                    <div class="text-[10px] text-slate-500">{{ $row['active_formatted'] }}</div>
                                @else
                                    -
                                @endif
                            </td>
                            <td>
                                <div class="flex flex-wrap gap-1">
                                    @foreach($row['product_breakdown'] as $prod => $cnt)
                                        <span class="px-1.5 py-0.5 rounded bg-slate-100 border border-slate-200 text-[10px] font-mono text-slate-700">{{ $prod }}: {{ $cnt }}</span>
                                    @endforeach
                                    @foreach($row['dex_breakdown'] as $dexCode => $cnt)
                                        <span class="px-1.5 py-0.5 rounded bg-red-50 border border-red-200 text-[10px] font-mono text-red-800">{{ $dexCode }}: {{ $cnt }}</span>
                                    @endforeach
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="11" class="text-center py-8 text-slate-500">
                                Belum ada data DRS TIKI pada periode tanggal yang dipilih. Silakan unggah file export DRS TIKI di atas.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <!-- Riwayat File / Lembar DRS TIKI -->
    <div class="glass p-4 sm:p-5 space-y-3">
        <div>
            <h2 class="text-sm sm:text-base font-extrabold text-slate-900">Daftar DRS TIKI Terimpor ({{ $imports->count() }})</h2>
            <p class="text-xs text-slate-600">Klik Detail Resi untuk melihat daftar Track No, timestamp pengantaran, dan nama penerima pada setiap DRS.</p>
        </div>

        <div class="overflow-x-auto">
            <table class="tbl w-full text-xs">
                <thead>
                    <tr>
                        <th>Tanggal DRS</th>
                        <th>No. DRS</th>
                        <th>STA</th>
                        <th>Kurir TIKI / Tautan Akun</th>
                        <th class="text-center">POD / Total</th>
                        <th class="text-center">DEX</th>
                        <th class="text-center">Jam Update</th>
                        <th class="text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($imports as $imp)
                        <tr>
                            <td class="font-mono font-semibold">{{ $imp->drs_date->format('d/m/Y') }}</td>
                            <td>
                                <a href="{{ route('hrd.tiki-drs.show', $imp) }}" class="font-mono font-bold text-orange-700 hover:underline">
                                    {{ $imp->drs_number }}
                                </a>
                            </td>
                            <td class="font-mono">{{ $imp->sta_code ?: '-' }}</td>
                            <td>
                                <div class="font-bold text-slate-900">
                                    {{ $imp->tiki_courier_name }}
                                    <span class="font-mono text-[11px] font-normal text-slate-500">({{ $imp->tiki_courier_code ?: '-' }})</span>
                                </div>
                                @if(auth()->user()->canManage())
                                    <form method="POST" action="{{ route('hrd.tiki-drs.link-courier', $imp) }}" class="mt-1 flex items-center gap-1.5">
                                        @csrf
                                        <select name="user_id" onchange="this.form.submit()" class="input py-1 px-2 text-[11px] min-h-9 max-w-[210px]">
                                            <option value="">-- Belum tertaut kurir --</option>
                                            @foreach($couriers as $c)
                                                <option value="{{ $c->id }}" @selected($imp->user_id === $c->id)>{{ $c->name }}</option>
                                            @endforeach
                                        </select>
                                    </form>
                                @elseif($imp->courier)
                                    <div class="text-[11px] text-emerald-700 font-semibold">Tertaut: {{ $imp->courier->name }}</div>
                                @endif
                            </td>
                            <td class="text-center font-mono">
                                <span class="font-extrabold text-emerald-700">{{ $imp->pod_count }}</span> / {{ $imp->total_resi }}
                                <span class="badge {{ $imp->gradeBadge() }} text-[10px] ml-1">{{ number_format($imp->success_rate, 1) }}%</span>
                            </td>
                            <td class="text-center font-mono font-bold text-red-700">{{ $imp->dex_count }}</td>
                            <td class="text-center font-mono text-[11px]">
                                {{ $imp->first_update_at?->format('H:i') ?? '-' }} - {{ $imp->last_update_at?->format('H:i') ?? '-' }}
                            </td>
                            <td class="text-right">
                                <div class="inline-flex items-center gap-1.5">
                                    <a href="{{ route('hrd.tiki-drs.show', $imp) }}" class="btn btn-ghost btn-sm min-h-9 px-2.5 text-xs font-bold">
                                        Detail Resi
                                    </a>
                                    @if(auth()->user()->canManage())
                                        <form method="POST" action="{{ route('hrd.tiki-drs.destroy', $imp) }}" data-confirm="Hapus data DRS {{ $imp->drs_number }}?">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-ghost btn-sm min-h-9 px-2 text-red-700 text-xs" title="Hapus DRS">
                                                Hapus
                                            </button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center py-6 text-slate-500">Belum ada file DRS pada rentang tanggal ini.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
