@extends('layouts.app', ['title' => 'Detail Laporan Aktivitas: '.$courier->name, 'subtitle' => 'Rute perjalanan, log kunjungan otomatis, jarak tempuh, dan waktu tempuh kurir'])

@section('content')
<style>
@media print {
    aside.sidebar, header.topbar, .dock-wrap, .no-print {
        display: none !important;
    }
    .lg\:pl-\[17rem\], .lg\:pl-\[5\.25rem\] {
        padding-left: 0 !important;
    }
    body {
        background: #ffffff !important;
        background-image: none !important;
    }
    .glass, .paper-card {
        box-shadow: none !important;
        border: 1px solid #cbd5e1 !important;
        break-inside: avoid;
    }
}
</style>

@php
    $p = $report['profile'];
    $s = $report['summary'];
    $pdfUrl = route('hrd.monitoring.courier.pdf', ['user' => $courier->id, 'from' => $fromDate, 'to' => $toDate]);
@endphp

<div class="space-y-4 pb-6 rise">
    <!-- Toolbar Navigasi, Filter Rentang Tanggal, & Tombol Print / PDF -->
    <div class="glass p-4 space-y-3 no-print">
        <div class="flex flex-wrap items-center justify-between gap-2.5">
            <a href="{{ $backUrl }}" class="btn btn-ghost btn-sm min-h-11 px-4">
                <x-icon name="arrow-left" class="w-4 h-4" /> Kembali ke Monitoring
            </a>

            <div class="flex flex-wrap items-center gap-2">
                <button type="button" onclick="window.print()" class="btn btn-ghost btn-sm min-h-11 px-4 font-bold">
                    <x-icon name="file-text" class="w-4 h-4" /> Print Halaman
                </button>
                <a href="{{ $pdfUrl }}" class="btn btn-primary btn-sm min-h-11 px-4 font-bold">
                    <x-icon name="download" class="w-4 h-4" /> Unduh PDF
                </a>
            </div>
        </div>

        <form method="GET" action="{{ route('hrd.monitoring.courier.show', $courier) }}"
              class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-2.5 items-end pt-2 border-t border-slate-200/80">
            <input type="hidden" name="mode" value="{{ $backMode }}">

            <div>
                <label for="cd-user" class="label">Pilih Kurir Lain</label>
                <select id="cd-user" class="input min-h-11"
                        onchange="window.location.href='/hrd/monitoring/courier/' + this.value + '?from={{ $fromDate }}&to={{ $toDate }}&mode={{ $backMode }}'">
                    @foreach($couriersList as $cl)
                        <option value="{{ $cl->id }}" @selected($cl->id === $courier->id)>{{ $cl->name }} ({{ $cl->specialization }})</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="cd-from" class="label">Dari Tanggal</label>
                <input id="cd-from" type="date" name="from" value="{{ $fromDate }}" class="input min-h-11" required>
            </div>

            <div>
                <label for="cd-to" class="label">Sampai Tanggal</label>
                <input id="cd-to" type="date" name="to" value="{{ $toDate }}" class="input min-h-11" required>
            </div>

            <div class="flex items-center gap-2">
                <button type="submit" class="btn btn-primary min-h-11 px-4 flex-1">Tampilkan</button>
            </div>

            <div class="flex items-center gap-1.5">
                <a href="{{ route('hrd.monitoring.courier.show', ['user' => $courier->id, 'from' => today()->toDateString(), 'to' => today()->toDateString(), 'mode' => $backMode]) }}"
                   class="btn btn-ghost btn-sm min-h-11 flex-1 text-xs">Hari Ini</a>
                <a href="{{ route('hrd.monitoring.courier.show', ['user' => $courier->id, 'from' => today()->subDays(6)->toDateString(), 'to' => today()->toDateString(), 'mode' => $backMode]) }}"
                   class="btn btn-ghost btn-sm min-h-11 flex-1 text-xs">7 Hari</a>
            </div>
        </form>
    </div>

    <!-- 1. Profil Karyawan & Periode Laporan -->
    <div class="glass p-5 space-y-4">
        <div class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-200 pb-3.5">
            <div>
                <span class="badge {{ $courier->divisionBadge() }} text-[10px]">{{ $p['specialization'] }}</span>
                <h2 class="text-lg sm:text-xl font-extrabold text-slate-900 mt-1">{{ $p['name'] }}</h2>
                <p class="text-xs text-slate-600">Periode Laporan Aktivitas: <b>{{ $p['period_label'] }}</b></p>
            </div>
            <div class="grid grid-cols-2 sm:grid-cols-3 gap-x-6 gap-y-2 text-xs">
                <div>
                    <div class="text-[10px] font-bold uppercase text-slate-500">ID / NIK</div>
                    <div class="font-mono font-bold text-slate-900">{{ $p['nik'] }} (ID #{{ $p['id'] }})</div>
                </div>
                <div>
                    <div class="text-[10px] font-bold uppercase text-slate-500">Role / Divisi</div>
                    <div class="font-bold text-slate-900">{{ $p['role_label'] }} &bull; {{ $p['vehicle_name'] }}</div>
                </div>
                <div>
                    <div class="text-[10px] font-bold uppercase text-slate-500">No. HP</div>
                    <div class="font-mono font-bold text-slate-900">{{ $p['phone'] }}</div>
                </div>
            </div>
        </div>

        @php($isDeliveryMode = ($p['mode'] ?? 'pickup') === 'delivery')

        <!-- Ringkasan Total Jarak Tempuh, Waktu Tempuh, Kecepatan & Kunjungan -->
        <div class="grid grid-cols-2 sm:grid-cols-5 gap-3">
            <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200">
                <div class="text-[10px] font-bold uppercase text-slate-500">Total Jarak Tempuh</div>
                <div class="text-xl font-extrabold text-orange-700 mt-0.5">{{ number_format($s['total_distance_km'], 2) }} km</div>
                <div class="text-[11px] text-slate-600">Mengikuti rute jalan raya</div>
            </div>

            <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200">
                <div class="text-[10px] font-bold uppercase text-slate-500">{{ $isDeliveryMode ? 'Waktu Bergerak' : 'Total Waktu Tempuh' }}</div>
                <div class="text-xl font-extrabold text-blue-700 mt-0.5">{{ $s['total_travel_formatted'] }}</div>
                <div class="text-[11px] text-slate-600">Waktu berhenti: {{ $s['total_dwell_formatted'] }}</div>
            </div>

            <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200">
                <div class="text-[10px] font-bold uppercase text-slate-500">Rata-Rata Kecepatan</div>
                <div class="text-xl font-extrabold text-slate-900 mt-0.5">{{ number_format($s['avg_speed_kmh'] ?? 0, 1) }} km/j</div>
                <div class="text-[11px] text-slate-600">
                    {{ $isDeliveryMode && ($s['max_speed_kmh'] ?? 0) > 0 ? 'Puncak '.number_format($s['max_speed_kmh'], 1).' km/j' : 'Selama bergerak aktif' }}
                </div>
            </div>

            <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200">
                <div class="text-[10px] font-bold uppercase text-slate-500">{{ $isDeliveryMode ? 'Total Penghentian' : 'Total Kunjungan Gerai' }}</div>
                <div class="text-xl font-extrabold text-emerald-700 mt-0.5">{{ $s['total_visits'] }} titik</div>
                <div class="text-[11px] text-slate-600">Dari {{ $s['total_activities'] }} log aktivitas</div>
            </div>

            <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200 col-span-2 sm:col-span-1">
                <div class="text-[10px] font-bold uppercase text-slate-500">Tugas Diselesaikan</div>
                <div class="text-xl font-extrabold text-slate-900 mt-0.5">{{ $s['completed_tasks'] }} / {{ $s['total_tasks'] }}</div>
                <div class="text-[11px] text-slate-600">Tugas rutin &amp; dinamis</div>
            </div>
        </div>

        @if(!empty($report['daily_summaries']))
            <div class="overflow-x-auto pt-1">
                <div class="text-[11px] font-bold uppercase text-slate-500 mb-1.5">Fase Keberangkatan Kantor Pusat &amp; Rekap Harian</div>
                <table class="tbl w-full text-xs">
                    <thead>
                        <tr>
                            <th>Tanggal</th>
                            <th class="text-center">Absensi Hadir</th>
                            <th class="text-center">Checkout Kantor Pusat</th>
                            <th class="text-center">Persiapan Kantor</th>
                            <th class="text-center">{{ $isDeliveryMode ? 'Penghentian' : 'Kunjungan' }}</th>
                            <th class="text-right">Jarak Rute</th>
                            <th class="text-right">Waktu Tempuh</th>
                            <th class="text-right">Kecepatan</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($report['daily_summaries'] as $ds)
                            <tr>
                                <td class="font-semibold text-slate-800">{{ $ds['date_label'] }}</td>
                                <td class="text-center font-mono">{{ $ds['check_in'] }}</td>
                                <td class="text-center font-mono font-semibold text-orange-700">{{ $ds['office_checkout'] }}</td>
                                <td class="text-center font-mono text-slate-600">{{ $ds['office_prep_formatted'] ?? '-' }}</td>
                                <td class="text-center font-bold">{{ $ds['visits'] }}</td>
                                <td class="text-right font-mono font-bold">{{ number_format($ds['distance_km'], 2) }} km</td>
                                <td class="text-right font-mono font-bold text-blue-800">{{ $ds['travel_formatted'] }}</td>
                                <td class="text-right font-mono">{{ number_format($ds['avg_speed_kmh'] ?? 0, 1) }} km/j</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <!-- 2. Peta Rute Karyawan (Marker Berurutan 1, 2, 3...) -->
    <div class="glass p-5 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h3 class="text-sm sm:text-base font-extrabold text-slate-900">Peta Rute Perjalanan Karyawan</h3>
                <p class="text-xs text-slate-600">
                    Menampilkan titik Kantor Utama (<b>K</b>), jalur rute yang mengikuti alur jalan raya, serta urutan kunjungan gerai/corporate bernomor <b>1, 2, 3, ...</b> pada periode terpilih.
                </p>
            </div>
            <span class="badge badge-orange text-[10px]">{{ count($report['map_data']['stops']) }} Titik Kunjungan</span>
        </div>

        <div id="courier-route-map" class="h-80 sm:h-96 rounded-2xl overflow-hidden border border-slate-300 print:hidden"></div>
        @if($routeMapDataUri)
            <img src="{{ $routeMapDataUri }}" alt="Peta Rute Perjalanan {{ $p['name'] }}" class="hidden print:block w-full rounded-xl border border-slate-300">
        @endif
    </div>

    <!-- 3, 4, & 5. Tabel Kronologis Daftar Tugas Rutin, Log Aktivitas, Jarak Tempuh & Waktu Tempuh -->
    <div class="glass p-5 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h3 class="text-sm sm:text-base font-extrabold text-slate-900">Daftar Tugas Rutin, Log Aktivitas & Rekap Tempuh</h3>
                <p class="text-xs text-slate-600">Kronologi jam check-in, jam check-out, jarak tempuh (km), waktu tempuh perjalanan, dan status akhir.</p>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="tbl w-full text-xs">
                <thead>
                    <tr>
                        <th class="text-center w-10">No</th>
                        <th>Tanggal</th>
                        <th>Nama Gerai / Corp</th>
                        <th>Berangkat Dari</th>
                        <th class="text-center">Jam Check-In</th>
                        <th class="text-center">Jam Check-Out</th>
                        <th class="text-center">Durasi Lokasi</th>
                        <th class="text-right">Jarak Tempuh</th>
                        <th class="text-right">Waktu Tempuh</th>
                        <th>Status Tugas</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($report['activities'] as $act)
                        <tr>
                            <td class="text-center font-bold">{{ $act['seq'] }}</td>
                            <td class="font-mono">{{ $act['date_label'] }}</td>
                            <td>
                                <div class="font-bold text-slate-900">{{ $act['outlet_name'] }}</div>
                                <div class="text-[11px] text-slate-500">{{ $act['task_title'] }} ({{ $act['outlet_type'] }})</div>
                            </td>
                            <td class="text-slate-700">{{ $act['origin_name'] }}</td>
                            <td class="text-center font-mono font-semibold text-emerald-800">{{ $act['checkin_time'] }}</td>
                            <td class="text-center font-mono text-slate-700">{{ $act['checkout_time'] }}</td>
                            <td class="text-center font-mono">{{ $act['dwell_label'] }}</td>
                            <td class="text-right font-mono font-bold text-slate-900">
                                <div>{{ number_format($act['distance_km'], 2) }} km</div>
                                @if(isset($act['cumulative_distance_km']))
                                    <div class="text-[10px] font-normal text-slate-500">Total {{ number_format($act['cumulative_distance_km'], 2) }} km</div>
                                @endif
                            </td>
                            <td class="text-right font-mono font-bold text-blue-800">
                                <div>{{ $act['travel_label'] }}</div>
                                @if(!empty($act['avg_speed_kmh']) && $act['avg_speed_kmh'] > 0)
                                    <div class="text-[10px] font-normal text-slate-500">{{ number_format($act['avg_speed_kmh'], 1) }} km/j</div>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $act['status_badge'] }} text-[10px]">{{ $act['status_label'] }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="text-center py-8 text-slate-500">
                                Belum ada log kunjungan atau penugasan pada periode tanggal yang dipilih.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
                @if(!empty($report['activities']))
                    <tfoot>
                        <tr class="bg-slate-100 font-extrabold text-slate-900 border-t-2 border-slate-300">
                            <td colspan="7" class="text-right py-3 px-3 uppercase text-[11px]">Total Jarak & Waktu Tempuh Periode Ini</td>
                            <td class="text-right font-mono text-orange-700 py-3 px-2">{{ number_format($s['total_distance_km'], 2) }} km</td>
                            <td class="text-right font-mono text-blue-800 py-3 px-2">{{ $s['total_travel_formatted'] }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </div>
</div>

@push('scripts')
<script>
window.hsmReady(() => {
    const el = document.getElementById('courier-route-map');
    if (!el || !window.hsmCreateMap) return;

    const mapData = @js($report['map_data']);
    const office = mapData.office;
    const stops = mapData.stops || [];
    const poly = mapData.polyline || [];

    const cLat = office ? office.lat : (stops[0]?.lat ?? -0.502106);
    const cLng = office ? office.lng : (stops[0]?.lng ?? 117.153709);
    const map = window.hsmCreateMap(el, cLat, cLng, 13);
    const bounds = [];

    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (ch) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[ch]));

    if (office) {
        L.circle([office.lat, office.lng], {
            radius: office.radius || 50,
            color: '#0e1e36',
            fillColor: '#0e1e36',
            fillOpacity: 0.12,
        }).addTo(map);
        const officeIcon = L.divIcon({
            className: '',
            html: '<div style="width:28px;height:28px;border-radius:9999px;background:#0e1e36;color:#ffffff;border:2.5px solid #ffffff;box-shadow:0 3px 8px rgba(15,23,42,0.4);display:flex;align-items:center;justify-content:center;font-weight:900;font-size:12px;">K</div>',
            iconSize: [28, 28],
            iconAnchor: [14, 14],
        });
        L.marker([office.lat, office.lng], { icon: officeIcon })
            .addTo(map)
            .bindPopup(`<b>${esc(office.name)}</b><br>Titik Berangkat Utama`);
        bounds.push([office.lat, office.lng]);
    }

    const lineCoords = (poly.length >= 2 ? poly : stops.filter(s => s.lat && s.lng)).map((pt) => [pt.lat, pt.lng]);
    if (lineCoords.length >= 2) {
        L.polyline(lineCoords, { color: '#ffffff', weight: 7, opacity: 0.9 }).addTo(map);
        L.polyline(lineCoords, { color: mapData.line_color || '#ea580c', weight: 4, opacity: 0.95 }).addTo(map);
        lineCoords.forEach((c) => bounds.push(c));
    }

    stops.forEach((st) => {
        if (!st.lat || !st.lng) return;
        const pinIcon = L.divIcon({
            className: '',
            html: `<div style="width:28px;height:28px;border-radius:9999px;background:#ea580c;color:#ffffff;border:2.5px solid #ffffff;box-shadow:0 3px 8px rgba(15,23,42,0.4);display:flex;align-items:center;justify-content:center;font-weight:900;font-size:12px;">${esc(st.seq)}</div>`,
            iconSize: [28, 28],
            iconAnchor: [14, 14],
        });
        L.marker([st.lat, st.lng], { icon: pinIcon })
            .addTo(map)
            .bindPopup(
                `<div style="font-size:12px;min-width:190px;">` +
                `<div style="font-weight:900;color:#ea580c;">Urutan #${esc(st.seq)}: ${esc(st.outlet_name)}</div>` +
                `<div style="color:#334155;margin-top:4px;">Check-In: <b>${esc(st.checkin_time)}</b><br>Check-Out: <b>${esc(st.checkout_time)}</b><br>Jarak: <b>${st.distance_km} km</b> (${st.travel_minutes} mnt)</div>` +
                `</div>`
            );
        bounds.push([st.lat, st.lng]);
    });

    if (bounds.length >= 2) {
        map.fitBounds(bounds, { padding: [36, 36], maxZoom: 15 });
    }
});
</script>
@endpush
@endsection
