@extends('layouts.app', ['title' => 'Delivery & Pick-Up PT. HSM', 'dashboard_name' => 'Workspace Karyawan', 'subtitle' => 'Halo, '.auth()->user()->name])

@section('content')
@php
    $curUser = auth()->user();
    $inPhotoUrl = $attendance?->checkInPhotoUrl();
    $pct = $total ? round($done / $total * 100) : 0;
@endphp
<div class="max-w-xl mx-auto space-y-3.5 pb-4"
     x-data="{
         serverTimeline: @js($timeline ?? []),
         activeTimeline() {
             return (this.geoState && Array.isArray(this.geoState.timeline) && this.geoState.timeline.length > 0)
                 ? this.geoState.timeline
                 : this.serverTimeline;
         }
     }">

    <!-- Presensi Portal HSM & Identitas Divisi -->
    <div class="glass p-3.5 border {{ $attendance ? 'border-emerald-500/40' : 'border-orange-500/45' }} rise space-y-2.5">
        <div class="flex items-center justify-between gap-2 flex-wrap">
            <div class="flex items-center gap-1.5 flex-wrap">
                <span class="badge {{ $curUser->divisionBadge() }} text-[10px]">{{ $curUser->specialization }}</span>
                <span class="badge badge-muted text-[10px] font-bold">{{ $curUser->vehicleName() }}</span>
            </div>
            <span class="badge badge-info text-[10px]">Sinkron Portal HSM</span>
        </div>

        <div class="flex items-center justify-between gap-3 pt-2 border-t border-slate-200/80">
            <div class="flex items-center gap-3 min-w-0">
                @if($inPhotoUrl)
                    <a href="{{ route('pwa.attendance') }}" class="w-11 h-11 rounded-xl overflow-hidden border border-emerald-300 bg-slate-100 flex-none shadow-xs" title="Foto selfie presensi masuk Anda">
                        <img src="{{ $inPhotoUrl }}" alt="Selfie presensi masuk" class="w-full h-full object-cover">
                    </a>
                @endif
                <div class="min-w-0">
                    <h2 class="text-xs sm:text-sm font-extrabold text-slate-900 truncate">
                        @if($attendance)
                            Masuk {{ $attendance->check_in_at->format('H:i') }} WITA
                            @if($attendance->check_out_at)
                                &bull; Pulang {{ $attendance->check_out_at->format('H:i') }} WITA
                            @endif
                        @elseif($todayStatus && $todayStatus->isNonWorkingLeave())
                            Status Hari Ini: {{ $todayStatus->statusLabel() }}
                        @else
                            Belum Tercatat Presensi di Portal HSM
                        @endif
                    </h2>
                    <p class="text-[11px] text-slate-500 truncate">
                        @if($attendance)
                            {{ $attendance->officeDisplayName() }} &bull; {{ $attendance->radiusSummary() }} ({{ $attendance->statusLabel() }})
                        @elseif($todayStatus && $todayStatus->isNonWorkingLeave())
                            {{ $todayStatus->notes ?: 'Tercatat pada Portal Absensi HSM' }}
                        @else
                            Presensi masuk & pulang dilakukan melalui {{ parse_url($portalUrl, PHP_URL_HOST) ?: 'tikismd.id' }}
                        @endif
                    </p>
                </div>
            </div>

            <div class="flex items-center gap-1.5 flex-none">
                @if(!$attendance && !($todayStatus && $todayStatus->isNonWorkingLeave()))
                    <a href="{{ $portalUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-primary btn-sm min-h-11 px-3 text-xs">
                        <x-icon name="external-link" class="w-3.5 h-3.5" /> Portal HSM
                    </a>
                @endif
                <a href="{{ route('pwa.attendance') }}" class="btn btn-ghost btn-sm min-h-11 px-3 text-xs">
                    <x-icon name="clock" class="w-3.5 h-3.5" /> Detail
                </a>
            </div>
        </div>
    </div>

    <!-- Panel Status Pelacakan Latar Belakang (Auto-Geofencing & Offline Sync) -->
    <div class="glass p-3.5 space-y-2.5 rise rise-2">
        <div class="flex items-center justify-between gap-2 flex-wrap">
            <div class="flex items-center gap-2">
                <span class="w-2.5 h-2.5 rounded-full flex-none"
                      :class="geoState.gpsActive ? 'bg-emerald-500 animate-ping' : (geoState.permission === 'denied' ? 'bg-red-500' : 'bg-amber-500')"></span>
                <span class="text-xs font-extrabold text-slate-900">Pelacakan Lokasi Otomatis (Auto-Geofence)</span>
            </div>
            <span class="text-[11px] font-semibold px-2 py-0.5 rounded-full border"
                  :class="online ? 'bg-emerald-50 text-emerald-800 border-emerald-300' : 'bg-amber-50 text-amber-900 border-amber-300'"
                  x-text="online ? (geoState.pendingQueueCount > 0 ? 'Sinkronisasi (' + geoState.pendingQueueCount + ')' : 'Tersinkronisasi') : ('Mode Offline (' + geoState.pendingQueueCount + ' antrean)')">
                Tersinkronisasi
            </span>
        </div>

        <div class="grid grid-cols-2 gap-2 text-[11px]">
            <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200/90">
                <div class="text-slate-500 font-semibold">Status Sinyal & Izin GPS</div>
                <div class="font-bold text-slate-900 mt-0.5"
                     x-text="geoState.permission === 'denied' ? 'Izin Lokasi Ditolak' : (geoState.gpsActive ? ('Aktif (±' + (geoState.accuracy || '-') + ' m)') : 'Menunggu Kunci GPS...')">
                    Menunggu Kunci GPS...
                </div>
            </div>
            <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200/90">
                <div class="text-slate-500 font-semibold">Mode Operasi</div>
                <div class="font-bold text-slate-900 mt-0.5"
                     x-text="geoState.trackingMode === 'capacitor-bg' ? (geoState.nativeWatcherActive ? 'Android Background Service' : 'Android App (Menunggu Sesi)') : (geoState.wakeLockActive ? 'Browser (Layar Terjaga)' : 'Browser Pasif')">
                    Otomatis Pasif
                </div>
            </div>
        </div>

        <template x-if="geoState.mockGpsDetected">
            <div class="p-3 rounded-xl bg-red-50 border border-red-300 text-red-950 text-xs font-bold">
                Aplikasi Fake GPS terdeteksi aktif pada perangkat. Matikan lokasi palsu agar pencatatan GPS kembali berjalan.
            </div>
        </template>

        <template x-if="geoState.isLegacyApk">
            <div class="p-3 rounded-xl bg-amber-50 border border-amber-300 text-amber-950 text-xs space-y-2">
                <div class="font-bold">Pembaruan APK Android (v1.1.0) Tersedia</div>
                <p>Pasang APK terbaru agar layanan GPS latar belakang mengirim rute langsung ke server meskipun layar HP mati atau aplikasi diminimize.</p>
                <a href="/downloads/dp-hsm-kurir.apk" download class="btn btn-primary btn-sm min-h-11 w-full">
                    Unduh APK v1.1.0 Terbaru
                </a>
            </div>
        </template>

        <template x-if="geoState.hasNativeServicePlugin && (!geoState.hasBackgroundLocation || !geoState.batteryOptimizationIgnored) && geoState.permission !== 'denied'">
            <div class="p-3 rounded-xl bg-amber-50 border border-amber-300 text-amber-950 text-xs space-y-2">
                <div class="font-bold">Lengkapi Izin Pelacakan Latar Belakang APK</div>
                <p>Agar auto check-in/out gerai dan rute peta tetap berjalan saat layar HP mati:</p>
                <div class="flex flex-col sm:flex-row gap-2">
                    <template x-if="!geoState.hasBackgroundLocation">
                        <button type="button" @click="window.HsmGeofenceTracker && window.HsmGeofenceTracker.requestNativeBackgroundLocation()"
                                class="btn btn-primary btn-sm min-h-11 flex-1">
                            Pilih Izin Lokasi "Sepanjang Waktu"
                        </button>
                    </template>
                    <template x-if="!geoState.batteryOptimizationIgnored">
                        <button type="button" @click="window.HsmGeofenceTracker && window.HsmGeofenceTracker.requestIgnoreBatteryOptimization()"
                                class="btn btn-ghost btn-sm min-h-11 flex-1">
                            Bebaskan Penghemat Baterai
                        </button>
                    </template>
                </div>
            </div>
        </template>

        <template x-if="geoState.activeDwellLabel">
            <div class="px-3 py-2 rounded-xl bg-orange-50 border border-orange-300 text-orange-950 text-xs font-bold flex items-center gap-2">
                <x-icon name="pin" class="w-4 h-4 text-orange-600 flex-none" />
                <span x-text="geoState.activeDwellLabel"></span>
            </div>
        </template>

        <template x-if="geoState.permission === 'denied'">
            <div class="p-3 rounded-xl bg-red-50 border border-red-300 text-red-950 text-xs space-y-2">
                <div class="font-bold">Akses Lokasi GPS Belum Diizinkan</div>
                <p>Aktifkan izin lokasi presisi tinggi (<span class="font-semibold">Izinkan sepanjang waktu</span> pada aplikasi Android atau pengaturan browser HP Anda) agar kunjungan gerai dan rute tercatat otomatis.</p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" @click="window.HsmGeofenceTracker && window.HsmGeofenceTracker.triggerImmediateFix()"
                            class="btn btn-primary btn-sm min-h-11 flex-1">
                        Coba Aktifkan Ulang GPS
                    </button>
                    <template x-if="geoState.trackingMode === 'capacitor-bg'">
                        <button type="button" @click="window.HsmGeofenceTracker && window.HsmGeofenceTracker.openNativeLocationSettings()"
                                class="btn btn-ghost btn-sm min-h-11 flex-1">
                            Buka Pengaturan Izin
                        </button>
                    </template>
                </div>
            </div>
        </template>
    </div>

    <!-- Banner Wajib: Laporan Akhir Hari (Checklist Rekonsiliasi) -->
    @if($total > 0)
        <div class="glass p-4 border {{ $shiftReport ? 'border-emerald-300 bg-emerald-50/50' : 'border-orange-300 bg-orange-50/40' }} space-y-2.5 rise rise-3">
            <div class="flex items-start justify-between gap-2">
                <div>
                    <span class="badge {{ $shiftReport ? 'badge-success' : 'badge-orange' }} text-[10px]">
                        {{ $shiftReport ? 'Sudah Dilaporkan' : 'Wajib Sebelum '.$eodDeadline.' WITA' }}
                    </span>
                    <h3 class="text-sm font-extrabold text-slate-900 mt-1">
                        {{ $shiftReport ? 'Laporan Akhir Hari Telah Tersimpan' : 'Wajib Centang & Laporan Akhir Hari' }}
                    </h3>
                    <p class="text-xs text-slate-600 mt-0.5">
                        @if($shiftReport)
                            Terkirim pukul {{ $shiftReport->submitted_at?->format('H:i') }} WITA ({{ $shiftReport->berhasil_count }} berhasil, {{ $shiftReport->pickup_kosong_count }} pickup kosong, {{ $shiftReport->gagal_count }} gagal, {{ $shiftReport->transfer_count }} transfer).
                        @else
                            Centang status setiap tugas saat selesai di lapangan atau lengkapi seluruh <b>{{ $total }} pekerjaan</b> di akhir jam kerja.
                        @endif
                    </p>
                </div>
            </div>
            <a href="{{ route('pwa.eod.show') }}" class="btn {{ $shiftReport ? 'btn-ghost' : 'btn-primary' }} min-h-11 w-full text-xs font-extrabold">
                <x-icon name="file-text" class="w-4 h-4" />
                <span>{{ $shiftReport ? 'Tinjau / Perbarui Laporan Akhir Hari' : 'Isi Checklist Laporan Akhir Hari ('.$done.'/'.$total.')' }}</span>
            </a>
        </div>
    @endif

    <!-- Ringkasan Progres & Skor KPI -->
    <div class="grid grid-cols-2 gap-3 rise rise-3">
        <div class="glass p-3 flex items-center gap-3">
            <div class="w-11 h-11 rounded-full stat-ring p-1 flex-none" style="--p: {{ $pct }}">
                <div class="w-full h-full rounded-full bg-slate-900 flex items-center justify-center text-[11px] font-extrabold text-white">
                    {{ $pct }}%
                </div>
            </div>
            <div class="min-w-0">
                <div class="text-[10px] font-bold uppercase text-slate-500">Rekonsiliasi</div>
                <div class="text-base font-extrabold text-slate-900 leading-tight">{{ $done }} / {{ $total }}</div>
                <div class="text-[10px] text-slate-500">Tugas Dilaporkan</div>
            </div>
        </div>

        <a href="{{ route('pwa.performance') }}" class="glass glass-hover p-3 flex flex-col justify-between">
            <div class="flex items-center justify-between">
                <span class="text-[10px] font-bold uppercase text-slate-500">Skor KPI 30H</span>
                <x-icon name="star" class="w-3.5 h-3.5 text-orange-500" />
            </div>
            <div class="text-xl font-extrabold text-orange-600 leading-tight">{{ number_format($monthAvg, 2) }}</div>
            <div class="text-[10px] text-slate-500 truncate">
                Hari ini: <b class="text-slate-900">{{ $todayLog ? number_format($todayLog->final_kpi_score, 1).' ('.$todayLog->grade.')' : 'Menunggu Lapor' }}</b>
            </div>
        </a>
    </div>

    <!-- Timeline Log Otomatis Hari Ini (Keluar Kantor & Auto Check-In Gerai) -->
    <div class="glass p-4 space-y-3 rise rise-4">
        <div class="flex items-center justify-between gap-2">
            <div>
                <h3 class="text-xs sm:text-sm font-extrabold text-slate-900">Timeline Log Lokasi Otomatis Hari Ini</h3>
                <p class="text-[11px] text-slate-500">Rekaman keluar kantor dan kunjungan gerai berbasis radius GPS</p>
            </div>
            <span class="badge badge-muted text-[10px]" x-text="activeTimeline().length + ' event'">0 event</span>
        </div>

        <template x-if="activeTimeline().length === 0">
            <div class="p-4 rounded-xl bg-slate-50 border border-slate-200/80 text-xs text-slate-600 text-center">
                Belum ada log geofence otomatis hari ini. Log keluar kantor dan kunjungan gerai akan muncul otomatis saat Anda bergerak di lapangan.
            </div>
        </template>

        <div x-show="activeTimeline().length > 0" class="space-y-2 max-h-60 overflow-y-auto pr-0.5">
            <template x-for="ev in activeTimeline()" :key="ev.id || (ev.event_type + ev.time)">
                <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200 flex items-start justify-between gap-2.5 text-xs">
                    <div class="flex items-start gap-2.5 min-w-0">
                        <span class="w-2.5 h-2.5 rounded-full mt-1 flex-none"
                              :class="ev.event_type === 'AUTO_CHECKOUT_OFFICE' ? 'bg-orange-500' : (ev.event_type === 'AUTO_CHECKIN_LOCATION' ? 'bg-emerald-500' : 'bg-blue-600')"></span>
                        <div class="min-w-0">
                            <div class="font-bold text-slate-900 truncate" x-text="ev.label + ': ' + ev.outlet_name"></div>
                            <div class="text-[11px] text-slate-600 mt-0.5 flex flex-wrap items-center gap-1.5">
                                <span x-text="'Jarak ' + ev.distance_meters + ' m'"></span>
                                <template x-if="ev.dwell_label">
                                    <span class="font-semibold text-emerald-800" x-text="'• Durasi ' + ev.dwell_label"></span>
                                </template>
                                <template x-if="ev.is_offline_queued">
                                    <span class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-900 text-[10px] font-bold">Sync Offline</span>
                                </template>
                            </div>
                        </div>
                    </div>
                    <span class="font-mono font-bold text-slate-800 text-[11px] flex-none" x-text="ev.time"></span>
                </div>
            </template>
        </div>
    </div>

    <!-- Daftar Tugas Hari Ini -->
    <div class="space-y-2 rise rise-4">
        <div class="flex items-center justify-between px-1">
            <h3 class="text-xs sm:text-sm font-extrabold text-slate-900">Daftar Penugasan Hari Ini ({{ $tasks->count() }})</h3>
            <a href="{{ route('pwa.tasks.index') }}" class="text-[11px] font-bold text-orange-600 hover:underline">Lihat Semua</a>
        </div>

        <div class="space-y-2">
            @forelse($tasks as $t)
                <a href="{{ route('pwa.tasks.show', $t) }}"
                   class="block glass glass-hover p-3 border border-slate-200/90">
                    <div class="flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="badge {{ $t->statusBadge() }} text-[10px]">{{ $t->statusLabel() }}</span>
                                @if($t->isReported())
                                    <span class="badge badge-success text-[10px]">Dicentang</span>
                                @elseif($t->status !== 'cancelled')
                                    <span class="badge badge-warning text-[10px]">Belum Dicentang</span>
                                @endif
                                <span class="text-[10px] font-mono text-slate-500">{{ $t->startTimeShort() }} (SLA {{ $t->estimated_duration_minutes }}m)</span>
                                @if($t->auto_checkin_at)
                                    <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-200">
                                        Auto Check-In {{ $t->auto_checkin_at->format('H:i') }}
                                    </span>
                                @endif
                            </div>
                            <div class="font-extrabold text-slate-900 text-xs sm:text-sm truncate mt-1">{{ $t->title }}</div>
                            <div class="text-[11px] text-slate-600 truncate">
                                {{ $t->outlet?->name }}
                                @if($t->resolution_status === 'transfer' && $t->transferredTo)
                                    &bull; Dialihkan ke {{ $t->transferredTo->name }}
                                @endif
                            </div>
                        </div>
                        <span class="text-xs font-bold text-orange-600 flex-none">Detail</span>
                    </div>
                </a>
            @empty
                <div class="glass p-4 text-xs text-slate-500 text-center">
                    Tidak ada tugas yang dijadwalkan untuk Anda hari ini.
                </div>
            @endforelse
        </div>
    </div>
</div>
@endsection
