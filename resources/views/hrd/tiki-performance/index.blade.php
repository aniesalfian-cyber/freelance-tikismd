@extends('layouts.app', ['title' => 'Performa Delivery Aplikasi TIKI', 'subtitle' => 'Import langsung data export DRS aplikasi TIKI dan pantau kinerja pengantaran (POD / DEX) per kurir'])

@section('content')
@php
    $gradeBadge = \App\Models\TikiDrsBatch::badgeForGrade($summary['overall_grade'] ?? 'C');
@endphp

<div class="space-y-4">
    <!-- Ringkasan KPI Delivery TIKI -->
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-3 rise">
        <div class="glass p-4">
            <div class="text-[11px] font-bold uppercase text-slate-500">Total Resi &amp; DRS</div>
            <div class="text-2xl font-extrabold text-slate-900 mt-1">{{ number_format($summary['total_awb']) }}</div>
            <div class="text-[11px] text-slate-600 mt-0.5">{{ $summary['total_drs'] }} lembar DRS ({{ $summary['total_couriers'] }} kurir)</div>
        </div>

        <div class="glass p-4">
            <div class="text-[11px] font-bold uppercase text-slate-500">Sukses Terkirim (POD)</div>
            <div class="text-2xl font-extrabold text-emerald-700 mt-1">{{ number_format($summary['total_pod']) }}</div>
            <div class="text-[11px] font-bold text-emerald-800 mt-0.5">POD Rate {{ number_format($summary['overall_pod_rate'], 2) }}%</div>
        </div>

        <div class="glass p-4">
            <div class="text-[11px] font-bold uppercase text-slate-500">Kendala / Gagal (DEX)</div>
            <div class="text-2xl font-extrabold text-red-700 mt-1">{{ number_format($summary['total_dex']) }}</div>
            <div class="text-[11px] text-slate-600 mt-0.5">Belum tercapai di periode ini</div>
        </div>

        <div class="glass p-4">
            <div class="text-[11px] font-bold uppercase text-slate-500">Kecepatan Kirim</div>
            <div class="text-2xl font-extrabold text-blue-700 mt-1">{{ number_format($summary['avg_awb_per_hour'], 1) }} <span class="text-xs font-bold">resi/jam</span></div>
            <div class="text-[11px] text-slate-600 mt-0.5">Total berat {{ number_format($summary['total_weight_kg'], 1) }} kg</div>
        </div>

        <div class="glass p-4 col-span-2 lg:col-span-1 flex items-center justify-between gap-3">
            <div>
                <div class="text-[11px] font-bold uppercase text-slate-500">Grade Rata-Rata</div>
                <div class="text-xs text-slate-600 mt-1">Berdasarkan POD Rate</div>
                @if($summary['unlinked_batches'] > 0)
                    <div class="text-[11px] font-bold text-amber-800 mt-1">{{ $summary['unlinked_batches'] }} DRS belum tertaut akun</div>
                @endif
            </div>
            <span class="badge {{ $gradeBadge }} text-base font-extrabold px-3.5 py-2">{{ $summary['overall_grade'] }}</span>
        </div>
    </div>

    <!-- Form Import Data Export Aplikasi TIKI -->
    @if(auth()->user()->canManage())
        <div class="glass p-5 border border-orange-300/80 bg-orange-50/20 space-y-3"
             x-data="{ fileCount: 0, fileNames: '' }">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h2 class="text-sm sm:text-base font-extrabold text-slate-900">Import Data Export DRS Aplikasi Bawaan TIKI</h2>
                    <p class="text-xs text-slate-600 mt-0.5">
                        Unggah langsung file <b>.xlsx / .xls / .csv</b> hasil export menu DRS/Report aplikasi TIKI (bisa pilih banyak file sekaligus). Nomor DRS sama yang diimpor ulang akan memperbarui data secara aman tanpa duplikasi resi.
                    </p>
                </div>
                <a href="{{ route('hrd.performance.index') }}" class="btn btn-ghost btn-sm min-h-11 px-3 text-xs">
                    Lihat KPI Internal HSM
                </a>
            </div>

            <form method="POST" action="{{ route('hrd.tiki-performance.import') }}" enctype="multipart/form-data" class="grid grid-cols-1 lg:grid-cols-12 gap-3 items-end">
                @csrf
                <div class="lg:col-span-5">
                    <label for="tiki-drs-files" class="label">File Export Aplikasi TIKI (.xlsx / .xls / .csv)</label>
                    <input id="tiki-drs-files"
                           type="file"
                           name="drs_files[]"
                           multiple
                           required
                           accept=".xlsx,.xls,.csv"
                           @change="fileCount = $event.target.files.length; fileNames = Array.from($event.target.files).map(f => f.name).join(', ')"
                           class="input min-h-11 pt-2 text-xs file:mr-3 file:py-1 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-bold file:bg-orange-600 file:text-white">
                    <p x-show="fileCount > 0" class="text-[11px] text-emerald-800 font-semibold mt-1 truncate" x-text="fileCount + ' file dipilih: ' + fileNames"></p>
                </div>

                <div class="lg:col-span-3">
                    <label for="tiki-override-user" class="label">Tautkan Kurir Manual (Opsional, 1 File)</label>
                    <select id="tiki-override-user" name="override_user_id" class="input min-h-11 text-xs">
                        <option value="">-- Pencocokan Otomatis Nama / Kode TIKI --</option>
                        @foreach($couriers as $c)
                            <option value="{{ $c->id }}">
                                {{ $c->name }} ({{ $c->tiki_courier_code ?: $c->nik ?: $c->divisionName() }})
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="lg:col-span-2">
                    <label for="tiki-notes" class="label">Catatan (Opsional)</label>
                    <input id="tiki-notes" type="text" name="notes" class="input min-h-11 text-xs" placeholder="Mis. Gelombang pagi...">
                </div>

                <div class="lg:col-span-2">
                    <button type="submit" class="btn btn-primary min-h-11 w-full text-xs font-extrabold">
                        <x-icon name="upload" class="w-4 h-4" />
                        <span>Import Data TIKI</span>
                    </button>
                </div>

                <div class="lg:col-span-12">
                    <label class="inline-flex items-center gap-2 text-xs text-slate-700 cursor-pointer select-none">
                        <input type="checkbox" name="bind_courier_code" value="1" checked class="w-4 h-4 rounded border-slate-300 text-orange-600">
                        <span>Simpan <b>Courier Code</b> TIKI (mis. <code class="font-mono">SMD0185015</code>) ke profil kurir terpilih agar import berikutnya otomatis tertaut.</span>
                    </label>
                </div>
            </form>
        </div>
    @endif

    <!-- Filter Laporan & Export PDF -->
    <div class="glass p-4">
        <form method="GET" action="{{ route('hrd.tiki-performance.index') }}" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 items-end">
            <div>
                <label for="tf-from" class="label">Dari Tanggal DRS</label>
                <input id="tf-from" type="date" name="from" value="{{ $from->toDateString() }}" class="input min-h-11 text-xs">
            </div>
            <div>
                <label for="tf-to" class="label">Sampai Tanggal DRS</label>
                <input id="tf-to" type="date" name="to" value="{{ $to->toDateString() }}" class="input min-h-11 text-xs">
            </div>
            <div>
                <label for="tf-user" class="label">Kurir Delivery</label>
                <select id="tf-user" name="user_id" class="input min-h-11 text-xs">
                    <option value="">Semua Kurir</option>
                    @foreach($couriers as $c)
                        <option value="{{ $c->id }}" @selected($selectedUserId === $c->id)>{{ $c->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="tf-q" class="label">Cari DRS / Kode / Nama</label>
                <input id="tf-q" type="text" name="q" value="{{ $search }}" placeholder="No. DRS / WAHYUDI / SMD0185015" class="input min-h-11 text-xs">
            </div>
            <div class="flex items-center gap-2">
                <button type="submit" class="btn btn-primary min-h-11 flex-1 text-xs">Terapkan</button>
                <a href="{{ route('hrd.tiki-performance.index') }}" class="btn btn-ghost min-h-11 px-3 text-xs">Reset</a>
            </div>
            <div>
                <a href="{{ route('hrd.tiki-performance.pdf', ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'user_id' => $selectedUserId, 'q' => $search]) }}"
                   class="btn btn-ghost min-h-11 w-full text-xs font-bold border border-slate-300">
                    <x-icon name="download" class="w-4 h-4 text-orange-600" />
                    <span>Unduh PDF</span>
                </a>
            </div>
        </form>
    </div>

    <!-- Tabel Ranking Performa Kinerja Kurir Delivery -->
    <div class="glass p-5 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 class="text-sm sm:text-base font-extrabold text-slate-900">Rekap Performa Kinerja Masing-Masing Kurir Delivery (Aplikasi TIKI)</h2>
                <p class="text-xs text-slate-600">Urutan berdasarkan tingkat keberhasilan pengantaran (POD Rate) dan total paket terkirim pada periode {{ $from->translatedFormat('d M Y') }} s/d {{ $to->translatedFormat('d M Y') }}.</p>
            </div>
            <span class="badge badge-orange text-[11px]">{{ $rankings->count() }} Kurir Tercatat</span>
        </div>

        <div class="overflow-x-auto">
            <table class="tbl w-full text-xs">
                <thead>
                    <tr>
                        <th class="text-center w-10">Rank</th>
                        <th>Nama Kurir &amp; Kode TIKI</th>
                        <th class="text-center">DRS</th>
                        <th class="text-right">Total Resi</th>
                        <th class="text-right">Terkirim (POD)</th>
                        <th class="text-right">Kendala (DEX)</th>
                        <th class="w-36">POD Rate</th>
                        <th class="text-right">Berat (kg)</th>
                        <th class="text-right">Pace Kirim</th>
                        <th class="text-center">Grade</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($rankings as $idx => $r)
                        @php($gb = \App\Models\TikiDrsBatch::badgeForGrade($r['grade']))
                        <tr>
                            <td class="text-center font-extrabold">{{ $idx + 1 }}</td>
                            <td>
                                <div class="font-extrabold text-slate-900">{{ $r['display_name'] }}</div>
                                <div class="text-[11px] text-slate-600 flex flex-wrap items-center gap-1.5 mt-0.5">
                                    <span class="font-mono bg-slate-100 px-1.5 py-0.5 rounded text-slate-800">{{ $r['tiki_courier_code'] ?: $r['tiki_courier_name'] }}</span>
                                    <span>&bull; {{ $r['division'] }}</span>
                                </div>
                            </td>
                            <td class="text-center font-bold">{{ $r['drs_count'] }}</td>
                            <td class="text-right font-mono font-bold">{{ number_format($r['total_awb']) }}</td>
                            <td class="text-right font-mono font-bold text-emerald-800">{{ number_format($r['pod_count']) }}</td>
                            <td class="text-right font-mono">
                                <span class="font-bold {{ $r['dex_count'] > 0 ? 'text-red-700' : 'text-slate-500' }}">{{ number_format($r['dex_count']) }}</span>
                                @if(!empty($r['dex_breakdown']))
                                    <div class="text-[10px] text-red-700">
                                        {{ collect($r['dex_breakdown'])->map(fn($c, $k) => "$k:$c")->implode(', ') }}
                                    </div>
                                @endif
                            </td>
                            <td>
                                <div class="flex items-center justify-between gap-2 text-[11px] font-bold">
                                    <span>{{ number_format($r['pod_rate'], 1) }}%</span>
                                </div>
                                <div class="w-full h-2 rounded-full bg-slate-200 overflow-hidden mt-1">
                                    <div class="h-full rounded-full {{ $r['pod_rate'] >= 90 ? 'bg-emerald-600' : ($r['pod_rate'] >= 78 ? 'bg-amber-500' : 'bg-red-600') }}"
                                         style="width: {{ min(100, max(0, $r['pod_rate'])) }}%"></div>
                                </div>
                            </td>
                            <td class="text-right font-mono">
                                <div>{{ number_format($r['total_chargeable_weight'], 1) }} kg</div>
                                @if($r['total_cod_value'] > 0)
                                    <div class="text-[10px] text-slate-500">COD Rp {{ number_format($r['total_cod_value'], 0, ',', '.') }}</div>
                                @endif
                            </td>
                            <td class="text-right font-mono font-semibold text-blue-800">
                                {{ number_format($r['avg_awb_per_hour'], 1) }} resi/j
                            </td>
                            <td class="text-center">
                                <span class="badge {{ $gb }} text-xs font-extrabold">{{ $r['grade'] }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="text-center py-8 text-slate-500">
                                Belum ada data export DRS TIKI yang diimpor pada rentang tanggal ini. Unggah file Excel export TIKI di formulir atas untuk memulai.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <!-- Daftar Batch Lembar DRS TIKI -->
    <div class="glass p-5 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 class="text-sm sm:text-base font-extrabold text-slate-900">Arsip Lembar DRS TIKI ({{ $batches->total() }})</h2>
                <p class="text-xs text-slate-600">Klik Detail untuk meninjau daftar seluruh resi (Track No), penerima, dan waktu pembaruan status.</p>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="tbl w-full text-xs">
                <thead>
                    <tr>
                        <th>Nomor DRS</th>
                        <th>Tanggal</th>
                        <th>Kurir TIKI / Akun Sistem</th>
                        <th class="text-right">Resi</th>
                        <th class="text-right">POD</th>
                        <th class="text-right">DEX</th>
                        <th class="text-right">Rate</th>
                        <th class="text-center">Rentang Kirim Mobile</th>
                        <th class="text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($batches as $b)
                        <tr>
                            <td>
                                <a href="{{ route('hrd.tiki-performance.show', $b) }}" class="font-mono font-extrabold text-orange-700 hover:underline">
                                    {{ $b->drs_number }}
                                </a>
                                <div class="text-[10px] text-slate-500">STA: {{ $b->sta_code ?: '-' }}</div>
                            </td>
                            <td class="font-mono">{{ $b->drs_date?->format('d/m/Y') }}</td>
                            <td>
                                <div class="font-bold text-slate-900">{{ $b->courier?->name ?? trim(rtrim($b->tiki_courier_name, '- ')) }}</div>
                                <div class="text-[11px] text-slate-600 flex items-center gap-1.5 flex-wrap">
                                    <span class="font-mono">{{ $b->tiki_courier_code ?: '-' }}</span>
                                    @if($b->courier)
                                        <span class="badge badge-success text-[9px]">Tertaut</span>
                                    @else
                                        <span class="badge badge-warning text-[9px]">Belum Tertaut</span>
                                    @endif
                                </div>
                            </td>
                            <td class="text-right font-mono font-bold">{{ $b->total_awb }}</td>
                            <td class="text-right font-mono font-bold text-emerald-800">{{ $b->pod_count }}</td>
                            <td class="text-right font-mono font-bold {{ $b->dex_count > 0 ? 'text-red-700' : 'text-slate-500' }}">{{ $b->dex_count }}</td>
                            <td class="text-right font-mono font-bold">{{ number_format($b->pod_rate, 1) }}%</td>
                            <td class="text-center font-mono text-[11px]">
                                @if($b->first_update_at && $b->last_update_at)
                                    {{ $b->first_update_at->format('H:i') }} - {{ $b->last_update_at->format('H:i') }} ({{ $b->spanFormatted() }})
                                @else
                                    -
                                @endif
                            </td>
                            <td class="text-right">
                                <div class="inline-flex items-center gap-1.5">
                                    <a href="{{ route('hrd.tiki-performance.show', $b) }}" class="btn btn-ghost btn-sm min-h-11 px-3 text-xs font-bold">
                                        Detail Resi
                                    </a>
                                    @if(auth()->user()->canManage())
                                        <form method="POST" action="{{ route('hrd.tiki-performance.destroy', $b) }}"
                                              data-confirm="Hapus data DRS {{ $b->drs_number }} beserta seluruh resinya?">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-ghost btn-sm min-h-11 px-2.5 text-red-700 text-xs" title="Hapus DRS">
                                                Hapus
                                            </button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="text-center py-6 text-slate-500">Belum ada arsip DRS yang cocok dengan filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div>{{ $batches->links() }}</div>
    </div>
</div>
@endsection
