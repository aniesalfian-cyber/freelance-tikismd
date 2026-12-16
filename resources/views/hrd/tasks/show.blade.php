@extends('layouts.app', ['title' => 'Detail & Telemetri Tugas: '.$task->task_number, 'subtitle' => $task->title])

@section('content')
@php
    $resolvedBackUrl = $backUrl ?? route('hrd.tasks.index');
    $isPickup = $task->isPickupTask();
    $daySummary = $dayReport['daily_summaries'][0] ?? null;
    $stravaSummary = $dayReport['summary'] ?? null;
    $matchedStop = collect($dayReport['activities'] ?? [])->first(fn ($a) => ($a['task_id'] ?? null) === $task->id)
        ?? collect($dayReport['activities'] ?? [])->first(fn ($a) => ($a['outlet_id'] ?? null) === $task->outlet_id);
    $firstCheckinEv = $task->geofenceEvents?->firstWhere('event_type', \App\Models\GeofenceEvent::TYPE_LOCATION_CHECKIN);
    $displayOrigin = $matchedStop['origin_name'] ?? $firstCheckinEv?->originOutlet?->name ?? 'Kantor Utama';
    $displayDistKm = $matchedStop['distance_km'] ?? $task->travel_distance_km;
    $displayTravelMins = $matchedStop['travel_minutes'] ?? $task->travel_duration_minutes;
@endphp

<!-- Top Navigation Bar (Preserves Previous Filter / Search State) -->
<div class="flex flex-wrap items-center justify-between gap-2.5">
    <a href="{{ $resolvedBackUrl }}"
       onclick="if (window.history.length > 1 && document.referrer === @js($resolvedBackUrl)) { event.preventDefault(); window.history.back(); }"
       class="btn btn-ghost btn-sm min-h-11 px-4">
        <x-icon name="arrow-left" class="w-4 h-4" aria-hidden="true" />
        <span>Kembali</span>
    </a>

    @if(auth()->user()->canManage() && $task->status === 'pending')
        <a href="{{ route('hrd.tasks.edit', $task) }}"
           class="btn btn-ghost w-11 h-11 p-0 rounded-xl"
           title="Edit Tugas {{ $task->task_number }}"
           aria-label="Edit tugas {{ $task->task_number }}">
            <x-icon name="edit" class="w-4 h-4 text-orange-600" aria-hidden="true" />
        </a>
    @endif
</div>

<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
    <!-- Left Details -->
    <div class="lg:col-span-2 space-y-6">
        <div class="glass p-6 space-y-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="badge {{ $task->statusBadge() }}">{{ $task->statusLabel() }}</span>
                        <span class="badge {{ $task->task_type === 'pasti_harian' ? 'badge-info' : 'badge-orange' }}">{{ $task->typeLabel() }}</span>
                        <span class="font-mono text-xs font-bold text-slate-500">{{ $task->task_number }}</span>
                    </div>
                    <h2 class="text-xl font-extrabold text-white mt-2">{{ $task->title }}</h2>
                    <p class="text-xs text-slate-300 mt-1">{{ $task->description ?: 'Tidak ada deskripsi tambahan.' }}</p>
                </div>
                <div class="text-right text-xs">
                    <div class="text-slate-400">Tanggal Tugas</div>
                    <div class="font-bold text-white">{{ $task->assigned_date->translatedFormat('d F Y') }}</div>
                </div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 border-t border-b border-white/10 py-4 text-xs">
                <div>
                    <div class="text-slate-400">Karyawan</div>
                    <div class="font-bold text-white mt-0.5">{{ $task->user?->name }}</div>
                </div>
                <div>
                    <div class="text-slate-400">Lokasi (Gerai / Corp)</div>
                    <div class="font-bold text-white mt-0.5 flex items-center gap-1.5 flex-wrap">
                        <span>{{ $task->outlet?->name }}</span>
                        @if($task->outlet?->is_main_office)
                            <span class="badge badge-orange text-[10px]">Kantor Utama</span>
                        @elseif($task->outlet?->isCorporate())
                            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-extrabold bg-purple-100 text-purple-900 border border-purple-300">Corporate</span>
                        @else
                            <span class="badge badge-info text-[10px]">Gerai</span>
                        @endif
                    </div>
                    @if($task->outlet?->code)
                        <div class="font-mono text-[11px] text-slate-500 mt-0.5">{{ $task->outlet->code }}</div>
                    @endif
                </div>
                <div>
                    <div class="text-slate-400">Target Mulai / SLA</div>
                    <div class="font-bold text-orange-700 mt-0.5">{{ $task->startTimeShort() }} ({{ $task->estimated_duration_minutes }} mnt)</div>
                </div>
                <div>
                    <div class="text-slate-400">Durasi Aktual</div>
                    <div class="font-bold text-emerald-700 mt-0.5">{{ $task->actual_duration_minutes !== null ? $task->actual_duration_minutes.' menit' : 'Belum selesai' }}</div>
                </div>
            </div>

            <!-- Timestamps & GPS Distances -->
            @if($task->has_discrepancy)
                <div class="p-3.5 rounded-xl bg-red-50 border border-red-300 text-red-950 text-xs flex items-start gap-2.5">
                    <x-icon name="alert" class="w-4 h-4 text-red-700 flex-none mt-0.5" aria-hidden="true" />
                    <div>
                        <div class="font-extrabold">Bendera Audit Ketidaksesuaian (Discrepancy)</div>
                        <p class="mt-0.5">{{ $task->discrepancy_reason }}</p>
                    </div>
                </div>
            @endif

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-6 text-xs">
                <div class="space-y-1.5">
                    <div class="font-bold text-orange-700 uppercase">Log Geofence &amp; Perjalanan</div>
                    @if($daySummary)
                        <div>Absensi Hadir / Keluar Kantor: <b class="text-slate-900">{{ $daySummary['check_in'] }} &rarr; {{ $daySummary['office_checkout'] }}</b> ({{ $daySummary['office_prep_formatted'] ?? '-' }})</div>
                    @endif
                    <div>Berangkat Dari: <b class="text-slate-900">{{ $displayOrigin }}</b></div>
                    <div>Jarak &amp; Waktu Tempuh:
                        <b class="text-slate-900">
                            {{ $displayDistKm !== null ? number_format((float) $displayDistKm, 2).' km' : '-' }}
                            @if($displayTravelMins !== null)
                                ({{ $displayTravelMins }} mnt)
                            @endif
                        </b>
                    </div>
                    <div>Auto Check-In: <b class="text-slate-900">{{ $task->auto_checkin_at?->format('d/m/Y H:i:s') ?? ($task->started_at?->format('d/m/Y H:i:s') ?? '-') }}</b></div>
                    <div>Auto Check-Out: <b class="text-slate-900">{{ $task->auto_checkout_at?->format('d/m/Y H:i:s') ?? '-' }}</b></div>
                    <div>Durasi Kunjungan (Dwell): <b class="text-slate-900">{{ $task->auto_dwell_seconds ? max(1, (int) ceil($task->auto_dwell_seconds / 60)).' menit ('.$task->auto_dwell_seconds.' detik)' : '-' }}</b></div>
                    <div>Jarak ke Titik: <b class="text-slate-900">{{ $task->start_distance_meters !== null ? $task->start_distance_meters.' meter' : '-' }}</b></div>
                </div>
                <div class="space-y-1.5 sm:border-l sm:border-slate-200 sm:pl-6">
                    <div class="font-bold text-emerald-700 uppercase">Rekonsiliasi Laporan Akhir Hari</div>
                    <div>Status Dilaporkan: <b class="text-slate-900">{{ $task->resolutionLabel() ?? 'Belum dilaporkan' }}</b></div>
                    <div>Waktu Lapor: <b class="text-slate-900">{{ $task->reported_at?->format('d/m/Y H:i:s') ?? ($task->completed_at?->format('d/m/Y H:i:s') ?? '-') }}</b></div>
                    @if($task->failure_reason)
                        <div>Alasan Gagal: <b class="text-red-700">{{ $task->failure_reason }}</b></div>
                    @endif
                    @if($task->transferredTo)
                        <div>Dialihkan ke: <b class="text-amber-800">{{ $task->transferredTo->name }}</b> {{ $task->transfer_notes ? '('.$task->transfer_notes.')' : '' }}</div>
                    @endif
                    @if($task->transferredFrom?->user)
                        <div>Alihan dari: <b class="text-sky-800">{{ $task->transferredFrom->user->name }}</b></div>
                    @endif
                </div>
            </div>

            @if(!$isPickup && $stravaSummary && !empty($dayReport['activities']))
                <div class="border-t border-slate-200 pt-4 space-y-3 text-xs">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="font-extrabold text-slate-900">Telemetri Rute &amp; Penghentian Pengantaran ({{ count($dayReport['activities']) }} Stop)</div>
                        <a href="{{ route('hrd.monitoring.courier.show', ['user' => $task->user_id, 'date' => $task->assigned_date?->toDateString(), 'mode' => 'delivery']) }}"
                           class="font-bold text-orange-700 hover:underline">Buka Laporan Lengkap</a>
                    </div>
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
                        <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200">
                            <div class="text-[10px] font-bold uppercase text-slate-500">Total Jarak</div>
                            <div class="font-extrabold text-orange-700 mt-0.5">{{ number_format($stravaSummary['total_distance_km'], 2) }} km</div>
                        </div>
                        <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200">
                            <div class="text-[10px] font-bold uppercase text-slate-500">Waktu Bergerak</div>
                            <div class="font-extrabold text-blue-700 mt-0.5">{{ $stravaSummary['total_travel_formatted'] }}</div>
                        </div>
                        <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200">
                            <div class="text-[10px] font-bold uppercase text-slate-500">Waktu Berhenti</div>
                            <div class="font-extrabold text-emerald-700 mt-0.5">{{ $stravaSummary['total_dwell_formatted'] }}</div>
                        </div>
                        <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200">
                            <div class="text-[10px] font-bold uppercase text-slate-500">Kecepatan Rata2</div>
                            <div class="font-extrabold text-slate-900 mt-0.5">{{ number_format($stravaSummary['avg_speed_kmh'] ?? 0, 1) }} km/j</div>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="tbl w-full text-[11px]">
                            <thead>
                                <tr>
                                    <th class="text-center w-8">No</th>
                                    <th>Titik Penghentian</th>
                                    <th class="text-center">Tiba</th>
                                    <th class="text-center">Berhenti</th>
                                    <th class="text-right">Jarak Segmen</th>
                                    <th class="text-right">Waktu / Kec.</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($dayReport['activities'] as $sp)
                                    <tr>
                                        <td class="text-center font-bold">{{ $sp['seq'] }}</td>
                                        <td class="font-semibold text-slate-900">{{ $sp['outlet_name'] }}</td>
                                        <td class="text-center font-mono">{{ $sp['checkin_time'] }}</td>
                                        <td class="text-center font-mono">{{ $sp['dwell_label'] }}</td>
                                        <td class="text-right font-mono font-bold">{{ number_format($sp['distance_km'], 2) }} km</td>
                                        <td class="text-right font-mono">{{ $sp['travel_label'] }} ({{ number_format($sp['avg_speed_kmh'] ?? 0, 1) }} km/j)</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif

            @if($task->geofenceEvents && $task->geofenceEvents->isNotEmpty())
                <div class="border-t border-slate-200 pt-4 space-y-2 text-xs">
                    <div class="font-bold text-slate-900">Riwayat Event Geofence pada Tugas Ini ({{ $task->geofenceEvents->count() }})</div>
                    <div class="space-y-1.5">
                        @foreach($task->geofenceEvents as $gev)
                            <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200 flex items-center justify-between gap-2">
                                <div>
                                    <span class="font-bold text-slate-900">{{ $gev->typeLabel() }}</span>
                                    <span class="text-slate-600">&bull; Jarak {{ $gev->distance_meters }} m (akurasi ±{{ round($gev->accuracy_meters ?? 0) }} m)</span>
                                    @if($gev->dwell_seconds)
                                        <span class="font-semibold text-emerald-800">&bull; Dwell {{ $gev->dwellMinutesFormatted() }}</span>
                                    @endif
                                    @if($gev->is_offline_queued)
                                        <span class="badge badge-warning text-[9px] ml-1">Offline Sync</span>
                                    @endif
                                </div>
                                <span class="font-mono font-bold text-slate-800">{{ $gev->recorded_at->format('H:i:s') }} WITA</span>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            @if($task->notes)
                <div class="border-t border-white/10 pt-4 text-xs space-y-1">
                    <div class="font-bold text-white">Catatan Pengerjaan Karyawan:</div>
                    <p class="text-slate-300 leading-relaxed">{{ $task->notes }}</p>
                </div>
            @endif

            @if($task->proofUrl())
                <div class="space-y-2 border-t border-white/10 pt-4">
                    <div class="flex items-center justify-between flex-wrap gap-2">
                        <div class="text-xs font-bold text-white flex items-center gap-1.5">
                            <x-icon name="camera" class="w-4 h-4 text-emerald-600" aria-hidden="true" />
                            <span>Foto Bukti Pengerjaan:</span>
                        </div>
                        <a href="{{ $task->proofUrl() }}" target="_blank" rel="noopener noreferrer" class="btn btn-ghost btn-sm text-orange-700 flex items-center gap-1.5">
                            <x-icon name="external-link" class="w-3.5 h-3.5" aria-hidden="true" />
                            <span>Buka Ukuran Penuh / Unduh</span>
                        </a>
                    </div>
                    <div class="relative group inline-block">
                        <a href="{{ $task->proofUrl() }}" target="_blank" rel="noopener noreferrer" title="Klik untuk membuka foto ukuran penuh">
                            <img src="{{ $task->proofUrl() }}" alt="Bukti Tugas {{ $task->task_number }}" class="rounded-2xl max-h-80 border border-slate-200 shadow-lg object-contain bg-slate-900/40 hover:opacity-95 transition cursor-pointer">
                            <div class="absolute bottom-3 right-3 px-2.5 py-1 rounded-lg bg-black/75 text-[11px] text-white opacity-0 group-hover:opacity-100 transition backdrop-blur-xs flex items-center gap-1.5">
                                <x-icon name="maximize" class="w-3.5 h-3.5" aria-hidden="true" />
                                <span>Klik perbesar foto</span>
                            </div>
                        </a>
                    </div>
                </div>
            @endif
        </div>
    </div>

    <!-- Right Map & Admin Actions -->
    <div class="space-y-6">
        <div class="glass p-5 space-y-3">
            <h3 class="text-sm font-extrabold text-slate-900">{{ !$isPickup ? 'Peta Rute & Penghentian Kurir Delivery' : 'Peta Verifikasi Lokasi Tugas' }}</h3>
            <div id="task-detail-map" class="h-64 rounded-2xl overflow-hidden border border-slate-200"></div>
            <p class="text-[11px] text-slate-600">
                Radius toleransi lokasi: <b>{{ $task->outlet?->radius_meters }} meter</b>.
            </p>
        </div>

        @if(auth()->user()->canManage() && !$task->isFinal())
            <div class="glass p-5 space-y-3">
                <h3 class="text-sm font-extrabold text-slate-900">Batalkan Penugasan</h3>
                <form method="POST" action="{{ route('hrd.tasks.cancel', $task) }}" class="space-y-3"
                      data-confirm="Batalkan tugas {{ $task->task_number }}?">
                    @csrf
                    <input type="text" name="reason" placeholder="Alasan pembatalan (min. 5 karakter)..." required class="input text-xs min-h-11">
                    <button type="submit" class="btn btn-danger btn-sm btn-block min-h-11">Batalkan Tugas Ini</button>
                </form>
            </div>
        @endif
    </div>
</div>

@push('scripts')
<script>
window.hsmReady(() => {
    const el = document.getElementById('task-detail-map');
    if (!el || !window.hsmCreateMap) return;
    const oLat = {{ $task->outlet->latitude ?? -0.502106 }};
    const oLng = {{ $task->outlet->longitude ?? 117.153709 }};
    const oRad = {{ $task->outlet->radius_meters ?? 50 }};
    const map = window.hsmCreateMap(el, oLat, oLng, 16);
    L.circle([oLat, oLng], { radius: oRad, color: '#ff6500', fillColor: '#ff6500', fillOpacity: 0.18 }).addTo(map);
    L.marker([oLat, oLng], { icon: window.hsmPinIcon('#ff6500') }).addTo(map).bindPopup(@js('Titik Lokasi: '.($task->outlet->name ?? '-')));

    @if($task->start_latitude && $task->start_longitude)
        L.marker([{{ $task->start_latitude }}, {{ $task->start_longitude }}], { icon: window.hsmPinIcon('#00d2ff') })
            .addTo(map).bindPopup('Lokasi Mulai ({{ $task->start_distance_meters }} m)');
    @endif
    @if($task->end_latitude && $task->end_longitude)
        L.marker([{{ $task->end_latitude }}, {{ $task->end_longitude }}], { icon: window.hsmPinIcon('#10b981') })
            .addTo(map).bindPopup('Lokasi Selesai ({{ $task->end_distance_meters }} m)');
    @endif

    @if(!$isPickup && !empty($dayReport['map_data']['polyline']))
        const poly = @js($dayReport['map_data']['polyline']);
        const stops = @js($dayReport['map_data']['stops'] ?? []);
        const bounds = [];
        if (poly.length >= 2) {
            const latLngs = poly.map((p) => [p.lat, p.lng]);
            L.polyline(latLngs, { color: '#ffffff', weight: 7, opacity: 0.9 }).addTo(map);
            L.polyline(latLngs, { color: '#ea580c', weight: 4, opacity: 0.95 }).addTo(map);
            latLngs.forEach((ll) => bounds.push(ll));
        }
        stops.forEach((s) => {
            if (!s.lat || !s.lng) return;
            const icon = L.divIcon({
                className: '',
                html: `<div style="width:24px;height:24px;border-radius:9999px;background:#ea580c;color:#ffffff;border:2px solid #ffffff;box-shadow:0 2px 6px rgba(15,23,42,0.35);display:flex;align-items:center;justify-content:center;font-weight:900;font-size:10px;">${s.seq}</div>`,
                iconSize: [24, 24],
                iconAnchor: [12, 12],
            });
            L.marker([s.lat, s.lng], { icon }).addTo(map).bindPopup(`<b>#${s.seq} ${s.outlet_name}</b><br>Tiba: ${s.checkin_time} &bull; Jarak: ${s.distance_km} km (${s.travel_minutes} mnt)`);
            bounds.push([s.lat, s.lng]);
        });
        if (bounds.length >= 2) {
            map.fitBounds(bounds, { padding: [24, 24], maxZoom: 16 });
        }
    @endif
});
</script>
@endpush
@endsection
