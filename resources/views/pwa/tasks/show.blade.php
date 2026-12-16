@extends('layouts.app', ['title' => 'Detail Lokasi & Tugas', 'subtitle' => $task->task_number.' • '.$task->outlet->name])

@section('content')
@php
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
<div class="max-w-xl mx-auto space-y-4 pb-6"
     x-data="{
         outletLat: {{ $task->outlet->latitude ?? -0.502106 }},
         outletLng: {{ $task->outlet->longitude ?? 117.153709 }},
         outletRadius: {{ $task->outlet->radius_meters ?? 50 }},
         proofUrl: @js($task->proofUrl()),
         uploadingProof: false,
         distance: null,
         accuracy: null,
         map: null,
         userMarker: null,
         lat: null,
         lng: null,
         resStatus: @js(old('resolution_status', $task->resolution_status ?? '')),
         failureReason: @js(old('failure_reason', $task->failure_reason ?? '')),
         targetUserId: @js((string) old('transferred_to_user_id', $task->transferred_to_user_id ?? '')),
         transferNotes: @js(old('transfer_notes', $task->transfer_notes ?? '')),
         itemNotes: @js(old('notes', $task->notes ?? '')),
         submittingStatus: false,
         initTaskMap() {
             const el = document.getElementById('pwa-task-map');
             if (el && window.hsmCreateMap) {
                 this.map = window.hsmCreateMap(el, this.outletLat, this.outletLng, 16);
                 L.circle([this.outletLat, this.outletLng], {
                     radius: this.outletRadius,
                     color: '#ea580c',
                     fillColor: '#ea580c',
                     fillOpacity: 0.16
                 }).addTo(this.map);
                 L.marker([this.outletLat, this.outletLng], { icon: window.hsmPinIcon('#ea580c') })
                     .addTo(this.map)
                     .bindPopup(@js($task->outlet->name));

                 @if(!$isPickup && !empty($dayReport['map_data']['polyline']))
                     const poly = @js($dayReport['map_data']['polyline']);
                     const stops = @js($dayReport['map_data']['stops'] ?? []);
                     const bounds = [];
                     if (poly.length >= 2) {
                         const latLngs = poly.map((p) => [p.lat, p.lng]);
                         L.polyline(latLngs, { color: '#ffffff', weight: 7, opacity: 0.9 }).addTo(this.map);
                         L.polyline(latLngs, { color: '#ea580c', weight: 4, opacity: 0.95 }).addTo(this.map);
                         latLngs.forEach((ll) => bounds.push(ll));
                     }
                     stops.forEach((s) => {
                         if (!s.lat || !s.lng) return;
                         const icon = L.divIcon({
                             className: '',
                             html: `<div style="width:22px;height:22px;border-radius:9999px;background:#ea580c;color:#ffffff;border:2px solid #ffffff;box-shadow:0 2px 6px rgba(15,23,42,0.35);display:flex;align-items:center;justify-content:center;font-weight:900;font-size:10px;">${s.seq}</div>`,
                             iconSize: [22, 22],
                             iconAnchor: [11, 11],
                         });
                         L.marker([s.lat, s.lng], { icon }).addTo(this.map).bindPopup(`<b>#${s.seq} ${s.outlet_name}</b><br>${s.checkin_time} (${s.distance_km} km)`);
                         bounds.push([s.lat, s.lng]);
                     });
                     if (bounds.length >= 2) {
                         this.map.fitBounds(bounds, { padding: [20, 20], maxZoom: 16 });
                     }
                 @endif
             }
             this.refreshDistance();
         },
         canSaveStatus() {
             if (!this.resStatus || this.submittingStatus) return false;
             if (this.resStatus === 'gagal' && (!this.failureReason || this.failureReason.trim().length < 5)) return false;
             if (this.resStatus === 'transfer' && !this.targetUserId) return false;
             return true;
         },
         refreshDistance() {
             const c = window.__hsmLatestCoords;
             if (c && window.hsmDistanceMeters) {
                 this.applyCoords(c.lat, c.lng, c.acc);
                 return;
             }
             if ('geolocation' in navigator) {
                 navigator.geolocation.getCurrentPosition((pos) => {
                     this.applyCoords(pos.coords.latitude, pos.coords.longitude, pos.coords.accuracy);
                 }, () => {}, { enableHighAccuracy: true, timeout: 8000 });
             }
         },
         applyCoords(lat, lng, acc) {
             this.lat = lat;
             this.lng = lng;
             this.accuracy = acc;
             this.distance = window.hsmDistanceMeters(lat, lng, this.outletLat, this.outletLng);
             if (this.map) {
                 if (this.userMarker) {
                     this.userMarker.setLatLng([lat, lng]);
                 } else {
                     this.userMarker = L.marker([lat, lng], { icon: window.hsmPinIcon('#10b981') })
                         .addTo(this.map)
                         .bindPopup('Posisi Anda saat ini');
                 }
             }
         },
         async handleProofUpload(ev) {
             const raw = ev.target.files?.[0];
             if (!raw) return;
             this.uploadingProof = true;
             try {
                 const compressed = window.hsmCompressImage ? await window.hsmCompressImage(raw) : { file: raw };
                 const fd = new FormData();
                 fd.append('proof', compressed.file || raw, 'bukti.jpg');
                 const res = await fetch('{{ route('pwa.tasks.proof', $task) }}', {
                     method: 'POST',
                     headers: {
                         'X-CSRF-TOKEN': '{{ csrf_token() }}',
                         Accept: 'application/json'
                     },
                     body: fd
                 });
                 const data = await res.json();
                 if (res.ok && data.ok) {
                     this.proofUrl = data.proof_url;
                     window.HsmSwal && window.HsmSwal.toast(data.message, 'success');
                 } else {
                     window.HsmSwal && window.HsmSwal.toast(data.message || 'Gagal mengunggah foto.', 'error');
                 }
             } catch (_) {
                 window.HsmSwal && window.HsmSwal.toast('Koneksi terganggu saat mengunggah foto.', 'error');
             } finally {
                 this.uploadingProof = false;
             }
         }
     }"
     x-init="window.hsmReady(() => initTaskMap())">

    <div class="flex items-center justify-between gap-2">
        <a href="{{ route('pwa.tasks.index') }}" class="btn btn-ghost btn-sm min-h-11 px-3.5">
            <x-icon name="arrow-left" class="w-4 h-4" /> Kembali
        </a>
        @if($task->assigned_date->isToday())
            <a href="{{ route('pwa.eod.show') }}" class="btn btn-primary btn-sm min-h-11 px-4 text-xs font-extrabold">
                <x-icon name="file-text" class="w-4 h-4" /> Laporan Akhir Hari
            </a>
        @endif
    </div>

    <!-- Detail Tugas & Status Rekonsiliasi -->
    <div class="glass p-5 space-y-3.5">
        <div class="flex items-center justify-between gap-2 flex-wrap">
            <div class="flex items-center gap-1.5 flex-wrap">
                <span class="badge {{ $task->statusBadge() }}">{{ $task->statusLabel() }}</span>
                <span class="badge {{ $task->task_type === 'pasti_harian' ? 'badge-info' : 'badge-orange' }}">{{ $task->typeLabel() }}</span>
            </div>
            <span class="text-xs font-mono text-slate-500">{{ $task->task_number }}</span>
        </div>

        <div>
            <h2 class="text-lg font-extrabold text-slate-900">{{ $task->title }}</h2>
            <p class="text-xs text-slate-600 mt-1 leading-relaxed">{{ $task->description ?: 'Kunjungan dicatat otomatis oleh sistem geofencing saat Anda berada di radius lokasi tujuan.' }}</p>
        </div>

        <div class="border-t border-slate-200/80 pt-3 text-xs space-y-1.5">
            <div class="font-bold text-slate-900 flex items-center gap-1.5 flex-wrap">
                <x-icon name="pin" class="w-4 h-4 text-orange-600 flex-none" />
                <span>{{ $task->outlet->name }} ({{ $task->outlet->code }})</span>
                <span class="badge badge-muted text-[10px]">{{ $task->outlet->typeLabel() }}</span>
            </div>
            <div class="text-slate-600">{{ $task->outlet->address }}</div>
            <div class="flex items-center justify-between pt-1 flex-wrap gap-2">
                <span class="text-slate-600">Jadwal: <b class="text-slate-900">{{ $task->startTimeShort() }} WITA</b> (Radius {{ $task->outlet->radius_meters }} m)</span>
                <span x-show="distance !== null" class="font-bold"
                      :class="distance <= outletRadius ? 'text-emerald-700' : 'text-amber-800'"
                      x-text="'Jarak Anda: ' + distance + ' m'"></span>
            </div>
        </div>
    </div>

    <!-- Status Auto-Geofencing Lokasi Ini (Menggantikan Tombol Manual Mulai Tugas) -->
    <div class="glass p-4 space-y-2.5 border border-emerald-300/80 bg-emerald-50/30">
        <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-extrabold text-slate-900">Pencatatan Kunjungan Otomatis (Tanpa Klik Mulai)</span>
            @if($task->auto_checkin_at)
                <span class="badge badge-success text-[10px]">Tercatat Otomatis</span>
            @else
                <span class="badge badge-muted text-[10px]">Menunggu Kunjungan</span>
            @endif
        </div>
        <div class="grid grid-cols-2 gap-2.5 text-xs">
            <div class="p-2.5 rounded-xl bg-white border border-slate-200">
                <div class="text-[10px] font-bold uppercase text-slate-500">Auto Check-In</div>
                <div class="font-mono font-bold text-slate-900 mt-0.5">{{ $task->auto_checkin_at ? $task->auto_checkin_at->format('H:i:s').' WITA' : 'Belum terdeteksi' }}</div>
            </div>
            <div class="p-2.5 rounded-xl bg-white border border-slate-200">
                <div class="text-[10px] font-bold uppercase text-slate-500">Auto Check-Out / Durasi</div>
                <div class="font-mono font-bold text-slate-900 mt-0.5">
                    @if($task->auto_checkout_at)
                        {{ $task->auto_checkout_at->format('H:i:s') }} ({{ max(1, (int) ceil(($task->auto_dwell_seconds ?? 60) / 60)) }} mnt)
                    @elseif($task->auto_checkin_at)
                        Sedang di lokasi
                    @else
                        -
                    @endif
                </div>
            </div>
            <div class="p-2.5 rounded-xl bg-white border border-slate-200">
                <div class="text-[10px] font-bold uppercase text-slate-500">Berangkat Dari</div>
                <div class="font-bold text-slate-900 mt-0.5 truncate">{{ $displayOrigin }}</div>
            </div>
            <div class="p-2.5 rounded-xl bg-white border border-slate-200">
                <div class="text-[10px] font-bold uppercase text-slate-500">Jarak &amp; Waktu Tempuh</div>
                <div class="font-mono font-bold text-blue-800 mt-0.5">
                    {{ $displayDistKm !== null ? number_format((float) $displayDistKm, 2).' km' : '-' }}
                    {{ $displayTravelMins !== null ? '('.$displayTravelMins.' mnt)' : '' }}
                </div>
            </div>
        </div>
        <p class="text-[11px] text-slate-600">
            Sistem mencatat waktu tiba secara otomatis setelah Anda berada di dalam radius {{ $task->outlet->radius_meters }} meter minimal selama {{ \App\Models\Setting::get('geofence_dwell_seconds', 45) }} detik, lalu menghitung durasi saat Anda meninggalkan lokasi.
        </p>
    </div>

    @if(!$isPickup && $stravaSummary && (!empty($dayReport['activities']) || ($stravaSummary['total_distance_km'] ?? 0) > 0))
        <!-- Telemetri Pengantaran Gaya Strava -->
        <div class="glass p-4 space-y-3 border border-orange-300/80 bg-orange-50/30">
            <div class="flex items-center justify-between gap-2">
                <span class="text-xs font-extrabold text-slate-900">Telemetri Rute &amp; Penghentian Pengantaran</span>
                <span class="badge badge-orange text-[10px]">{{ count($dayReport['activities'] ?? []) }} Penghentian</span>
            </div>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-xs">
                <div class="p-2.5 rounded-xl bg-white border border-slate-200">
                    <div class="text-[10px] font-bold uppercase text-slate-500">Total Jarak</div>
                    <div class="font-extrabold text-orange-700">{{ number_format($stravaSummary['total_distance_km'], 2) }} km</div>
                </div>
                <div class="p-2.5 rounded-xl bg-white border border-slate-200">
                    <div class="text-[10px] font-bold uppercase text-slate-500">Waktu Bergerak</div>
                    <div class="font-extrabold text-blue-700">{{ $stravaSummary['total_travel_formatted'] }}</div>
                </div>
                <div class="p-2.5 rounded-xl bg-white border border-slate-200">
                    <div class="text-[10px] font-bold uppercase text-slate-500">Waktu Berhenti</div>
                    <div class="font-extrabold text-emerald-700">{{ $stravaSummary['total_dwell_formatted'] }}</div>
                </div>
                <div class="p-2.5 rounded-xl bg-white border border-slate-200">
                    <div class="text-[10px] font-bold uppercase text-slate-500">Kec. Rata-rata</div>
                    <div class="font-extrabold text-slate-900">{{ number_format($stravaSummary['avg_speed_kmh'] ?? 0, 1) }} km/j</div>
                </div>
            </div>
            @if(!empty($dayReport['activities']))
                <div class="space-y-1.5 text-[11px]">
                    @foreach($dayReport['activities'] as $sp)
                        <div class="p-2 rounded-xl bg-white border border-slate-200 flex items-center justify-between gap-2">
                            <div class="min-w-0">
                                <div class="font-bold text-slate-900 truncate">#{{ $sp['seq'] }} {{ $sp['outlet_name'] }}</div>
                                <div class="text-slate-600">Tiba {{ $sp['checkin_time'] }} &bull; Berhenti {{ $sp['dwell_label'] }}</div>
                            </div>
                            <div class="text-right font-mono flex-none">
                                <div class="font-bold text-slate-900">{{ number_format($sp['distance_km'], 2) }} km</div>
                                <div class="text-slate-600">{{ $sp['travel_label'] }}</div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    @if($task->status !== \App\Models\TaskAssignment::STATUS_CANCELLED || $task->resolution_status === \App\Models\TaskAssignment::RESOLUTION_TRANSFER)
        <!-- Centang Penyelesaian Tugas Ini (Terintegrasi dengan Laporan Akhir Hari) -->
        <form method="POST" action="{{ route('pwa.tasks.report-status', $task) }}"
              @submit="if (!canSaveStatus()) { $event.preventDefault(); return; } submittingStatus = true;"
              class="glass p-4 space-y-3 border border-slate-300">
            @csrf
            <input type="hidden" name="latitude" :value="lat ?? ''">
            <input type="hidden" name="longitude" :value="lng ?? ''">

            <div class="flex items-center justify-between gap-2 flex-wrap">
                <div>
                    <h3 class="text-xs font-extrabold text-slate-900">Centang Status Penyelesaian Tugas Ini</h3>
                    <p class="text-[11px] text-slate-600">Bisa dicentang sekarang setelah selesai atau di akhir jam kerja ({{ $dayReported }}/{{ $dayTotal }} tugas dicentang).</p>
                </div>
                @if($task->isReported())
                    <span class="badge badge-success text-[10px]">Sudah Dicentang</span>
                @else
                    <span class="badge badge-warning text-[10px]">Wajib Dicentang</span>
                @endif
            </div>

            <div class="grid grid-cols-2 gap-2">
                <button type="button" @click="resStatus = 'berhasil'"
                        class="min-h-11 px-3 py-2 rounded-xl border text-xs font-extrabold transition text-left cursor-pointer"
                        :class="resStatus === 'berhasil' ? 'border-emerald-600 bg-emerald-600 text-white shadow' : 'border-slate-300 bg-white text-slate-800'">
                    1. Berhasil
                </button>
                <button type="button" @click="resStatus = 'gagal'"
                        class="min-h-11 px-3 py-2 rounded-xl border text-xs font-extrabold transition text-left cursor-pointer"
                        :class="resStatus === 'gagal' ? 'border-red-600 bg-red-600 text-white shadow' : 'border-slate-300 bg-white text-slate-800'">
                    2. Gagal
                </button>
                <button type="button" @click="resStatus = 'transfer'"
                        class="min-h-11 px-3 py-2 rounded-xl border text-xs font-extrabold transition text-left cursor-pointer"
                        :class="resStatus === 'transfer' ? 'border-amber-600 bg-amber-600 text-white shadow' : 'border-slate-300 bg-white text-slate-800'">
                    3. Transfer Tugas
                </button>
                @if($isPickup)
                    <button type="button" @click="resStatus = 'pickup_kosong'"
                            class="min-h-11 px-3 py-2 rounded-xl border text-xs font-extrabold transition text-left cursor-pointer"
                            :class="resStatus === 'pickup_kosong' ? 'border-sky-600 bg-sky-600 text-white shadow' : 'border-slate-300 bg-white text-slate-800'">
                        4. Pickup Kosong
                    </button>
                @endif
            </div>

            <input type="hidden" name="resolution_status" x-model="resStatus">

            <template x-if="resStatus === 'gagal'">
                <div>
                    <label class="label text-[11px] text-red-900">Alasan Kegagalan (Wajib diisi)</label>
                    <input type="text" name="failure_reason" x-model="failureReason" class="input min-h-11 text-xs"
                           placeholder="Contoh: Toko tutup / penerima tidak di tempat (min 5 karakter)">
                </div>
            </template>

            <template x-if="resStatus === 'transfer'">
                <div class="space-y-2">
                    <div>
                        <label class="label text-[11px] text-amber-950">Kurir Tujuan</label>
                        <select name="transferred_to_user_id" x-model="targetUserId" class="input min-h-11 text-xs">
                            <option value="">-- Pilih Kurir Penerima --</option>
                            @foreach($transferTargets as $target)
                                <option value="{{ $target->id }}">{{ $target->name }} ({{ $target->divisionName() }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="label text-[11px]">Catatan Pengalihan (Opsional)</label>
                        <input type="text" name="transfer_notes" x-model="transferNotes" class="input min-h-11 text-xs"
                               placeholder="Catatan untuk kurir pengganti...">
                    </div>
                </div>
            </template>

            <div>
                <label class="label text-[11px]">Catatan Tugas (Opsional)</label>
                <input type="text" name="notes" x-model="itemNotes" class="input min-h-11 text-xs"
                       placeholder="Catatan tambahan (mis. resi / jumlah koli)...">
            </div>

            <button type="submit" :disabled="!canSaveStatus()"
                    class="btn btn-primary min-h-11 w-full text-xs font-extrabold disabled:opacity-50">
                <span x-text="submittingStatus ? 'Menyimpan Status...' : 'Simpan Centang Status Tugas'"></span>
            </button>
        </form>
    @endif

    <!-- Peta Titik Lokasi -->
    <div class="glass p-4 space-y-2.5">
        <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-extrabold text-slate-900">Peta Radius Lokasi Tujuan</span>
            <button type="button" @click="refreshDistance()" class="btn btn-ghost btn-sm min-h-11 px-3 text-xs">
                Perbarui Posisi Saya
            </button>
        </div>
        <div id="pwa-task-map" class="h-56 rounded-2xl overflow-hidden border border-slate-200"></div>
    </div>

    <!-- Dokumentasi Foto Bukti (Opsional Kapan Saja) -->
    <div class="glass p-4 space-y-3">
        <div class="flex items-center justify-between gap-2">
            <div>
                <h3 class="text-xs font-extrabold text-slate-900">Foto Bukti Lapangan (Opsional)</h3>
                <p class="text-[11px] text-slate-500">Dapat dilampirkan bila diperlukan dokumentasi paket atau kondisi gerai</p>
            </div>
        </div>

        <input type="file" x-ref="proofCamera" accept="image/*" capture="environment" @change="handleProofUpload($event)" class="hidden">

        <template x-if="proofUrl">
            <div class="space-y-2">
                <img :src="proofUrl" alt="Foto bukti tugas" class="w-full max-h-64 object-contain rounded-xl border border-slate-200 bg-slate-900/5">
            </div>
        </template>

        <button type="button"
                @click="$refs.proofCamera.click()"
                :disabled="uploadingProof"
                class="btn btn-ghost min-h-11 w-full text-xs font-bold border border-slate-300">
            <x-icon name="camera" class="w-4 h-4 text-orange-600" />
            <span x-text="uploadingProof ? 'Mengompresi & Mengunggah Foto...' : (proofUrl ? 'Ganti Foto Bukti' : 'Ambil Foto Bukti (Opsional)')"></span>
        </button>
    </div>

    @if($task->failure_reason)
        <div class="glass p-4 border border-red-300 bg-red-50 text-xs space-y-1">
            <div class="font-extrabold text-red-950">Alasan Kegagalan Tercatat:</div>
            <p class="text-red-900">{{ $task->failure_reason }}</p>
        </div>
    @endif

    @if($task->resolution_status === 'transfer' && $task->transferredTo)
        <div class="glass p-4 border border-amber-300 bg-amber-50 text-xs space-y-1">
            <div class="font-extrabold text-amber-950">Tugas Dialihkan ke {{ $task->transferredTo->name }}</div>
            @if($task->transfer_notes)
                <p class="text-amber-900">Catatan: {{ $task->transfer_notes }}</p>
            @endif
        </div>
    @endif
</div>
@endsection
