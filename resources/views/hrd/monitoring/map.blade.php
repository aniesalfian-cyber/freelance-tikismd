@extends('layouts.app', ['title' => $title, 'subtitle' => $subtitle])

@section('content')
<div class="space-y-4 rise"
     x-data="courierRouteMonitor({
         mode: @js($mode),
         initialData: @js($data),
         selectedDate: @js($selectedDate),
         selectedUserId: @js($selectedUserId),
         dataUrl: @js(route('hrd.monitoring.data', ['type' => $mode]))
     })"
     x-init="init()"
     @keydown.escape.window="if (isFullscreen) toggleFullscreen()">

    <!-- KPI Ringkasan Operasional -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <div class="glass p-4">
            <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">
                Kurir {{ $mode === 'pickup' ? 'Pickup' : 'Delivery' }} Aktif
            </div>
            <div class="mt-1 flex items-baseline gap-1.5">
                <span class="text-2xl font-extrabold text-emerald-700" x-text="summary.working_couriers ?? 0"></span>
                <span class="text-xs text-slate-500" x-text="'/ ' + (summary.total_couriers ?? 0) + ' personel'"></span>
            </div>
            <div class="text-[11px] text-slate-600 mt-0.5">Presensi / aktivitas pada tanggal terpilih</div>
        </div>

        <div class="glass p-4">
            <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Sudah Keluar Kantor</div>
            <div class="mt-1 text-2xl font-extrabold text-orange-600" x-text="summary.departed_couriers ?? 0"></div>
            <div class="text-[11px] text-slate-600 mt-0.5">Melewati radius geofence kantor</div>
        </div>

        <div class="glass p-4">
            <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Total Kunjungan Gerai</div>
            <div class="mt-1 text-2xl font-extrabold text-slate-900" x-text="summary.total_visits ?? 0"></div>
            <div class="text-[11px] text-slate-600 mt-0.5">Check-in lokasi tercatat</div>
        </div>

        <div class="glass p-4">
            <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Total Jarak Rute</div>
            <div class="mt-1 text-2xl font-extrabold text-blue-700" x-text="(summary.total_distance_km ?? 0) + ' km'"></div>
            <div class="text-[11px] text-slate-600 mt-0.5">Akumulasi jarak perjalanan aktif</div>
        </div>
    </div>

    <!-- Bar Filter Tanggal, Kurir, Mode & Kontrol Peta -->
    <div class="glass p-4 space-y-3">
        <form method="GET"
              action="{{ $mode === 'pickup' ? route('hrd.monitoring.pickup') : route('hrd.monitoring.delivery') }}"
              class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 items-end">
            <div>
                <label for="m-date" class="label">Tanggal Pantauan</label>
                <input id="m-date" type="date" name="date" value="{{ $selectedDate }}" class="input min-h-11">
            </div>

            <div class="sm:col-span-2">
                <label for="m-courier" class="label">Filter Kurir ({{ $mode === 'pickup' ? 'Pickup' : 'Delivery' }})</label>
                <select id="m-courier" name="user_id" class="input min-h-11">
                    <option value="">Semua Kurir {{ $mode === 'pickup' ? 'Pickup' : 'Delivery' }} ({{ count($data['all_courier_options']) }})</option>
                    @foreach($data['all_courier_options'] as $opt)
                        <option value="{{ $opt->id }}" @selected($selectedUserId === $opt->id)>{{ $opt->name }} ({{ $opt->specialization }})</option>
                    @endforeach
                </select>
            </div>

            <div class="flex items-center gap-2">
                <button type="submit" class="btn btn-primary min-h-11 px-4 flex-1">Terapkan Filter</button>
                @if($selectedUserId || $selectedDate !== today()->toDateString())
                    <a href="{{ $mode === 'pickup' ? route('hrd.monitoring.pickup') : route('hrd.monitoring.delivery') }}"
                       class="btn btn-ghost min-h-11 px-3">Reset</a>
                @endif
            </div>

            <div class="flex items-center justify-end gap-2">
                <button type="button" @click="refreshLive()" :disabled="loading"
                        class="btn btn-ghost min-h-11 px-3 text-xs font-bold">
                    <x-icon name="repeat" class="w-4 h-4" />
                    <span x-text="loading ? 'Memuat...' : ('Update ' + lastUpdated)"></span>
                </button>
                <button type="button" @click="toggleFullscreen()"
                        class="btn btn-ghost min-h-11 px-3 text-xs font-bold"
                        title="Tampilkan Peta Layar Penuh">
                    <x-icon name="maximize" class="w-4 h-4" />
                </button>
            </div>
        </form>
    </div>

    <!-- Peta Interaktif Full-Width + Legenda Warna & Daftar Kurir -->
    <div :class="isFullscreen ? 'fixed inset-0 z-50 bg-slate-100 p-3 sm:p-5 flex flex-col gap-3 overflow-hidden' : ''">
        <div class="glass p-4 space-y-3" :class="isFullscreen ? 'flex-1 flex flex-col min-h-0' : ''">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="text-sm sm:text-base font-extrabold text-slate-900">
                        Peta Sebaran & Rute Perjalanan Kurir {{ $mode === 'pickup' ? 'Pickup' : 'Delivery' }}
                    </h2>
                    <p class="text-xs text-slate-600">
                        Garis rute ditarik otomatis sejak kurir pertama kali keluar radius geofencing kantor hingga titik aktivitas terakhir. Klik marker kurir atau pilih kurir di sebelah kanan.
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    <template x-if="highlightedCourierId !== null">
                        <button type="button" @click="setHighlight(null)"
                                class="btn btn-primary btn-sm min-h-11 px-3 text-xs">
                            Tampilkan Semua Kurir
                        </button>
                    </template>
                    <template x-if="isFullscreen">
                        <button type="button" @click="toggleFullscreen()" class="btn btn-ghost btn-sm min-h-11 px-3 text-xs">
                            <x-icon name="minimize" class="w-4 h-4" /> Keluar Fullscreen
                        </button>
                    </template>
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-4 gap-3.5" :class="isFullscreen ? 'flex-1 min-h-0' : ''">
                <!-- Area Peta Utama (3/4 Lebar Desktop) -->
                <div class="lg:col-span-3 relative rounded-2xl overflow-hidden border border-slate-300 shadow-inner"
                     :class="isFullscreen ? 'h-full min-h-[420px]' : 'h-[440px] sm:h-[520px]'">
                    <div id="monitoring-route-map" class="w-full h-full"></div>
                </div>

                <!-- Panel Legenda Warna & Daftar Identifikasi Kurir -->
                <div class="glass p-3 border border-slate-200 flex flex-col justify-between overflow-hidden"
                     :class="isFullscreen ? 'h-full' : 'max-h-[520px]'">
                    <div class="pb-2.5 border-b border-slate-200 flex items-center justify-between gap-2">
                        <span class="text-xs font-extrabold text-slate-900">
                            Legenda Rute Kurir (<span x-text="couriers.length"></span>)
                        </span>
                        <span class="text-[11px] text-slate-500">Klik untuk sorot</span>
                    </div>

                    <div class="flex-1 overflow-y-auto divide-y divide-slate-200/80 my-1 pr-1">
                        <template x-if="couriers.length === 0">
                            <div class="py-8 text-center text-xs text-slate-500">
                                Tidak ada data kurir {{ $mode === 'pickup' ? 'Pickup' : 'Delivery' }} pada filter ini.
                            </div>
                        </template>

                        <template x-for="c in couriers" :key="c.id">
                            <div class="py-2.5 px-2 rounded-xl transition space-y-1.5"
                                 :class="highlightedCourierId === c.id ? 'bg-orange-50 border border-orange-300' : 'hover:bg-slate-50'">
                                <button type="button" @click="toggleHighlight(c)"
                                        class="w-full text-left flex items-start justify-between gap-2 cursor-pointer">
                                    <div class="flex items-start gap-2 min-w-0">
                                        <span class="w-4 h-4 rounded-full border-2 border-white shadow-xs flex-none mt-0.5"
                                              :style="'background:' + c.color"></span>
                                        <div class="min-w-0">
                                            <div class="text-xs font-extrabold text-slate-900 truncate" x-text="c.name"></div>
                                            <div class="text-[11px] text-slate-600 truncate" x-text="c.division"></div>
                                        </div>
                                    </div>
                                    <span class="text-[11px] font-mono font-bold text-slate-700 flex-none"
                                          x-text="c.distance_km + ' km'"></span>
                                </button>

                                <div class="pl-6 space-y-1 text-[11px]">
                                    <div class="font-semibold truncate"
                                         :class="c.has_departed_office ? 'text-emerald-800' : (c.has_checked_in ? 'text-amber-800' : 'text-slate-500')"
                                         x-text="c.status_label"></div>
                                    <div class="flex items-center justify-between text-slate-500 gap-2">
                                        <span x-text="c.visits_count + ' kunjungan • ' + c.travel_formatted"></span>
                                        <a :href="c.detail_url"
                                           class="font-bold text-orange-700 hover:underline flex-none">
                                            Detail Log
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </template>
                    </div>

                    <div class="pt-2 border-t border-slate-200 text-[11px] text-slate-600 flex items-center justify-between gap-2">
                        <span>K: Kantor Utama HSM</span>
                        <span x-text="isToday ? 'Auto-refresh 15 detik' : 'Mode Arsip Tanggal'"></span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
window.courierRouteMonitor = function (cfg) {
    return {
        mode: cfg.mode,
        dataUrl: cfg.dataUrl,
        selectedDate: cfg.selectedDate,
        selectedUserId: cfg.selectedUserId,
        isToday: cfg.initialData.is_today,
        office: cfg.initialData.office,
        couriers: cfg.initialData.couriers || [],
        summary: cfg.initialData.summary || {},
        lastUpdated: cfg.initialData.updated_at || '-',
        loading: false,
        isFullscreen: false,
        highlightedCourierId: null,
        map: null,
        layerGroup: null,
        markersById: {},
        pollTimer: null,

        init() {
            window.hsmReady(() => {
                this.initMap();
                this.renderMapLayers(true);
            });
            if (this.isToday) {
                this.pollTimer = window.setInterval(() => this.refreshLive(), 15000);
            }
        },

        esc(str) {
            return String(str ?? '').replace(/[&<>"']/g, (ch) => ({
                '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
            }[ch]));
        },

        initMap() {
            const el = document.getElementById('monitoring-route-map');
            if (!el || !window.hsmCreateMap) return;
            const cLat = this.office ? this.office.lat : -0.502106;
            const cLng = this.office ? this.office.lng : 117.153709;
            this.map = window.hsmCreateMap(el, cLat, cLng, 13);
            this.layerGroup = L.layerGroup().addTo(this.map);
        },

        renderMapLayers(fitBounds = false) {
            if (!this.map || !this.layerGroup) return;
            this.layerGroup.clearLayers();
            this.markersById = {};
            const bounds = [];

            // 1. Kantor Utama + Geofence Radius
            if (this.office) {
                L.circle([this.office.lat, this.office.lng], {
                    radius: this.office.radius || 50,
                    color: '#0e1e36',
                    fillColor: '#0e1e36',
                    fillOpacity: 0.10,
                    weight: 2,
                }).addTo(this.layerGroup);

                const officeIcon = L.divIcon({
                    className: '',
                    html: '<div style="width:28px;height:28px;border-radius:9999px;background:#0e1e36;color:#ffffff;border:2.5px solid #ffffff;box-shadow:0 3px 8px rgba(15,23,42,0.4);display:flex;align-items:center;justify-content:center;font-weight:900;font-size:12px;">K</div>',
                    iconSize: [28, 28],
                    iconAnchor: [14, 14],
                });
                L.marker([this.office.lat, this.office.lng], { icon: officeIcon })
                    .addTo(this.layerGroup)
                    .bindPopup(`<b>${this.esc(this.office.name)}</b><br>Titik Awal Keberangkatan (Radius ${this.office.radius} m)`);
                bounds.push([this.office.lat, this.office.lng]);
            }

            // 2. Rute Polyline, Stop Marker, & Marker Kurir Berwarna Unik
            const highlightId = this.highlightedCourierId;

            this.couriers.forEach((c) => {
                const isDimmed = highlightId !== null && highlightId !== c.id;
                const opacity = isDimmed ? 0.22 : 0.92;
                const weight = highlightId === c.id ? 6 : 4;

                // Garis Rute Perjalanan
                if (Array.isArray(c.route_points) && c.route_points.length >= 2) {
                    const latLngs = c.route_points.map((pt) => [pt.lat, pt.lng]);
                    if (!isDimmed) {
                        L.polyline(latLngs, { color: '#ffffff', weight: weight + 3, opacity: 0.85 }).addTo(this.layerGroup);
                    }
                    L.polyline(latLngs, { color: c.color, weight: weight, opacity: opacity }).addTo(this.layerGroup);
                    if (!isDimmed) {
                        latLngs.forEach((ll) => bounds.push(ll));
                    }
                }

                // Titik Kunjungan Gerai / Corp milik Kurir
                if (Array.isArray(c.stops)) {
                    c.stops.forEach((st, idx) => {
                        if (!st.lat || !st.lng || (!st.has_checkin && !st.is_legacy_visit)) return;
                        const stopMarker = L.circleMarker([st.lat, st.lng], {
                            radius: isDimmed ? 4 : 6,
                            color: '#ffffff',
                            weight: 2,
                            fillColor: c.color,
                            fillOpacity: isDimmed ? 0.35 : 0.95,
                        }).addTo(this.layerGroup);

                        stopMarker.bindPopup(
                            `<div style="font-size:12px;min-width:190px;">` +
                            `<div style="font-weight:800;color:#0f172a;">${this.esc(c.name)} (#${idx + 1})</div>` +
                            `<div style="font-weight:700;color:${c.color};margin-top:2px;">${this.esc(st.outlet_name)}</div>` +
                            `<div style="color:#475569;margin-top:4px;">Check-In: <b>${this.esc(st.checkin_time)}</b><br>Check-Out: <b>${this.esc(st.checkout_time)}</b><br>Jarak: <b>${st.distance_km} km</b> (${this.esc(st.travel_label)})</div>` +
                            `</div>`
                        );
                        if (!isDimmed) {
                            bounds.push([st.lat, st.lng]);
                        }
                    });
                }

                // Marker Posisi Kurir Terkini / Terakhir
                if (c.lat && c.lng) {
                    const badgeHtml = `
                        <div style="position:relative;width:38px;height:38px;display:flex;align-items:center;justify-content:center;cursor:pointer;opacity:${isDimmed ? 0.35 : 1};">
                            <div style="width:34px;height:34px;border-radius:9999px;background:${c.color};border:3px solid #ffffff;box-shadow:0 4px 10px rgba(15,23,42,0.4);display:flex;align-items:center;justify-content:center;color:#ffffff;font-weight:900;font-size:11px;">
                                ${this.esc(c.initials)}
                            </div>
                            <span style="position:absolute;bottom:-3px;right:-4px;background:#0f172a;color:#ffffff;font-size:8px;font-weight:800;padding:1px 4px;border-radius:6px;border:1.5px solid #ffffff;line-height:1;">
                                ${this.esc(c.vehicle_type)}
                            </span>
                        </div>
                    `;
                    const courierIcon = L.divIcon({
                        className: '',
                        html: badgeHtml,
                        iconSize: [38, 38],
                        iconAnchor: [19, 19],
                        popupAnchor: [0, -18],
                    });

                    const popupHtml = `
                        <div style="font-size:12px;min-width:220px;line-height:1.45;">
                            <div style="font-weight:900;font-size:13px;color:#0f172a;">${this.esc(c.name)}</div>
                            <div style="font-size:11px;color:#475569;">${this.esc(c.division)}</div>
                            <div style="margin:6px 0;padding:6px 8px;border-radius:8px;background:#f8fafc;border:1px solid #e2e8f0;">
                                <div>Status Terakhir: <b style="color:#0f172a;">${this.esc(c.status_label)}</b></div>
                                <div>Waktu Update: <b>${this.esc(c.last_update_label)}</b></div>
                                <div>Rute: <b>${c.distance_km} km</b> (${this.esc(c.travel_formatted)}) &bull; ${c.visits_count} kunjungan</div>
                            </div>
                            <a href="${this.esc(c.detail_url)}" style="display:inline-block;width:100%;text-align:center;background:#ea580c;color:#ffffff;font-weight:800;padding:7px 10px;border-radius:8px;text-decoration:none;">
                                Lihat Detail Log Aktivitas
                            </a>
                        </div>
                    `;

                    const marker = L.marker([c.lat, c.lng], { icon: courierIcon, zIndexOffset: highlightId === c.id ? 900 : 100 })
                        .addTo(this.layerGroup)
                        .bindPopup(popupHtml);

                    this.markersById[c.id] = marker;
                    if (!isDimmed) {
                        bounds.push([c.lat, c.lng]);
                    }
                }
            });

            if (fitBounds && bounds.length >= 2) {
                this.map.fitBounds(bounds, { padding: [40, 40], maxZoom: 15 });
            } else if (fitBounds && bounds.length === 1) {
                this.map.setView(bounds[0], 14);
            }
        },

        toggleHighlight(c) {
            if (this.highlightedCourierId === c.id) {
                this.highlightedCourierId = null;
                this.renderMapLayers(true);
                return;
            }
            this.highlightedCourierId = c.id;
            this.renderMapLayers(true);
            const m = this.markersById[c.id];
            if (m) {
                m.openPopup();
            }
        },

        setHighlight(id) {
            this.highlightedCourierId = id;
            this.renderMapLayers(true);
        },

        async refreshLive() {
            if (this.loading) return;
            this.loading = true;
            try {
                const params = new URLSearchParams({ date: this.selectedDate });
                if (this.selectedUserId) params.set('user_id', this.selectedUserId);
                const res = await fetch(`${this.dataUrl}?${params.toString()}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                if (!res.ok) return;
                const json = await res.json();
                if (json.ok && json.data) {
                    this.office = json.data.office;
                    this.couriers = json.data.couriers || [];
                    this.summary = json.data.summary || {};
                    this.lastUpdated = json.data.updated_at || '-';
                    this.renderMapLayers(false);
                }
            } catch (_) {
            } finally {
                this.loading = false;
            }
        },

        toggleFullscreen() {
            this.isFullscreen = !this.isFullscreen;
            [60, 220, 450].forEach((ms) => setTimeout(() => this.map && this.map.invalidateSize(), ms));
        },
    };
};
</script>
@endpush
@endsection
