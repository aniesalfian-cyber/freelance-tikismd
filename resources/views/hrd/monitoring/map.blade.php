@extends('layouts.app', ['title' => $title, 'subtitle' => $subtitle])

@section('content')
<div class="space-y-4"
     x-data="courierRouteMonitor({
         mode: @js($mode),
         initialData: @js($data),
         selectedDate: @js($selectedDate),
         selectedUserId: @js($selectedUserId),
         dataUrl: @js(route('hrd.monitoring.data', ['type' => $mode]))
     })"
     x-init="init()"
     @fullscreenchange.document="syncFullscreenState()"
     @keydown.escape.window="if (isFullscreen && !document.fullscreenElement) exitFullscreen()">

    <!-- KPI Ringkasan Operasional -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 rise">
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
            <div class="text-[11px] font-bold uppercase tracking-wider text-slate-500">
                {{ $mode === 'delivery' ? 'Total Penghentian' : 'Total Kunjungan Gerai' }}
            </div>
            <div class="mt-1 text-2xl font-extrabold text-slate-900" x-text="summary.total_visits ?? 0"></div>
            <div class="text-[11px] text-slate-600 mt-0.5">
                {{ $mode === 'delivery' ? 'Titik berhenti pengantaran terdeteksi' : 'Check-in lokasi tercatat' }}
            </div>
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
                        class="btn min-h-11 px-3.5 text-xs font-bold gap-1.5"
                        :class="isFullscreen ? 'btn-primary' : 'btn-ghost'"
                        title="Tampilkan Peta Layar Penuh">
                    <x-icon name="maximize" class="w-4 h-4" x-show="!isFullscreen" />
                    <x-icon name="minimize" class="w-4 h-4" x-show="isFullscreen" x-cloak />
                    <span x-text="isFullscreen ? 'Keluar Fullscreen' : 'Fullscreen'"></span>
                </button>
            </div>
        </form>
    </div>

    <!-- Peta Interaktif Full-Width + Legenda Warna & Daftar Kurir -->
    <div x-ref="fullscreenStage"
         :class="isFullscreen ? 'fixed inset-0 z-[9999] w-screen h-screen bg-slate-100 p-2.5 sm:p-4 flex flex-col gap-3 overflow-hidden' : ''">
        <div class="glass p-3 sm:p-4 space-y-3" :class="isFullscreen ? 'flex-1 flex flex-col min-h-0' : ''">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="min-w-0">
                    <h2 class="text-sm sm:text-base font-extrabold text-slate-900">
                        Peta Sebaran & Rute Perjalanan Kurir {{ $mode === 'pickup' ? 'Pickup' : 'Delivery' }}
                    </h2>
                    <p class="text-xs text-slate-600" x-show="!isFullscreen">
                        Garis rute ditarik otomatis mengikuti alur jalan raya sejak kurir pertama kali keluar radius geofencing kantor hingga titik aktivitas terakhir. Klik marker kurir atau pilih kurir di sebelah kanan.
                    </p>
                </div>
                <div class="flex items-center gap-2 flex-wrap">
                    <template x-if="highlightedCourierId !== null">
                        <button type="button" @click="setHighlight(null)"
                                class="btn btn-primary btn-sm min-h-11 px-3 text-xs">
                            Tampilkan Semua Kurir
                        </button>
                    </template>
                    <button type="button" @click="toggleFullscreen()"
                            class="btn btn-sm min-h-11 px-3.5 text-xs font-extrabold gap-1.5"
                            :class="isFullscreen ? 'btn-primary' : 'btn-ghost border border-slate-300'">
                        <x-icon name="maximize" class="w-4 h-4" x-show="!isFullscreen" />
                        <x-icon name="minimize" class="w-4 h-4" x-show="isFullscreen" x-cloak />
                        <span x-text="isFullscreen ? 'Keluar Fullscreen' : 'Fullscreen'"></span>
                    </button>
                </div>
            </div>

            @if($mode === 'pickup')
                <!-- Kontrol Layer Lokasi Gerai & Corporate -->
                <div class="flex flex-wrap items-center gap-2.5 pt-1">
                    <label class="inline-flex items-center gap-2 min-h-11 px-3 py-2 rounded-xl border border-slate-200 bg-white/80 hover:bg-slate-50 cursor-pointer text-xs font-semibold text-slate-800 select-none">
                        <input type="checkbox" x-model="showGerai" @change="renderOutletLayers()" class="w-4 h-4 rounded border-slate-300 text-cyan-700 focus:ring-cyan-600">
                        <span class="w-5 h-5 rounded-md inline-flex items-center justify-center text-[11px] font-black" style="background:#0e7490;color:#ffffff;">G</span>
                        <span>Gerai Cabang</span>
                        <span class="font-bold text-cyan-800" x-text="'(' + geraiCount + ')'"></span>
                    </label>

                    <label class="inline-flex items-center gap-2 min-h-11 px-3 py-2 rounded-xl border border-slate-200 bg-white/80 hover:bg-slate-50 cursor-pointer text-xs font-semibold text-slate-800 select-none">
                        <input type="checkbox" x-model="showCorporate" @change="renderOutletLayers()" class="w-4 h-4 rounded border-slate-300 text-violet-700 focus:ring-violet-600">
                        <span class="w-5 h-5 rounded-md inline-flex items-center justify-center text-[11px] font-black" style="background:#6d28d9;color:#ffffff;">C</span>
                        <span>Corporate (Rekan)</span>
                        <span class="font-bold text-violet-800" x-text="'(' + corporateCount + ')'"></span>
                    </label>

                    <label class="inline-flex items-center gap-2 min-h-11 px-3 py-2 rounded-xl border border-slate-200 bg-white/80 hover:bg-slate-50 cursor-pointer text-xs font-semibold text-slate-800 select-none">
                        <input type="checkbox" x-model="showOutletRadius" @change="renderOutletLayers()" class="w-4 h-4 rounded border-slate-300 text-slate-700 focus:ring-slate-600">
                        <span>Radius Geofence</span>
                    </label>
                </div>
            @endif

            <div class="grid grid-cols-1 lg:grid-cols-4 gap-3.5" :class="isFullscreen ? 'flex-1 min-h-0' : ''">
                <!-- Area Peta Utama (3/4 Lebar Desktop atau Penuh Saat Sidebar Disembunyikan) -->
                <div class="relative rounded-2xl overflow-hidden border border-slate-300 shadow-inner"
                     :class="[
                         isFullscreen ? 'h-full min-h-[360px]' : 'h-[440px] sm:h-[520px]',
                         isFullscreen && !showLegendInFullscreen ? 'lg:col-span-4' : 'lg:col-span-3'
                     ]">
                    <div id="monitoring-route-map" class="w-full h-full"></div>

                    <!-- Tombol Mengambang Langsung di Sudut Kanan Atas Peta -->
                    <div class="absolute top-3 right-3 z-[450] flex items-center gap-2">
                        <button type="button"
                                x-show="isFullscreen"
                                x-cloak
                                @click="toggleLegendInFullscreen()"
                                class="min-h-11 px-3 rounded-xl bg-white/95 hover:bg-white text-slate-900 border border-slate-300 shadow-lg text-xs font-extrabold inline-flex items-center gap-1.5 backdrop-blur-xs cursor-pointer">
                            <span x-text="showLegendInFullscreen ? 'Sembunyikan Daftar' : 'Tampilkan Daftar (' + couriers.length + ')'"></span>
                        </button>
                        <button type="button"
                                @click="toggleFullscreen()"
                                class="min-h-11 px-3.5 rounded-xl bg-slate-900/90 hover:bg-slate-900 text-white border border-white/25 shadow-lg text-xs font-extrabold inline-flex items-center gap-1.5 backdrop-blur-xs cursor-pointer"
                                :aria-label="isFullscreen ? 'Keluar Fullscreen' : 'Perbesar Peta Layar Penuh'">
                            <x-icon name="maximize" class="w-4 h-4" x-show="!isFullscreen" />
                            <x-icon name="minimize" class="w-4 h-4" x-show="isFullscreen" x-cloak />
                            <span x-text="isFullscreen ? 'Keluar' : 'Fullscreen'"></span>
                        </button>
                    </div>
                </div>

                <!-- Panel Legenda Warna & Daftar Identifikasi Kurir -->
                <div class="glass p-3 border border-slate-200 flex flex-col justify-between overflow-hidden"
                     x-show="!isFullscreen || showLegendInFullscreen"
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
                                    <template x-if="c.check_in_time || c.departed_at">
                                        <div class="text-[10px] font-mono text-slate-600 truncate">
                                            <span x-show="c.check_in_time" x-text="'Hadir ' + (c.check_in_time || '').slice(0,5)"></span>
                                            <span x-show="c.check_in_time && c.departed_at"> &rarr; </span>
                                            <span x-show="c.departed_at" x-text="'Keluar ' + (c.departed_at || '').slice(0,5)"></span>
                                            <span x-show="c.office_prep_formatted" class="text-slate-500" x-text="' (' + c.office_prep_formatted + ')'"></span>
                                        </div>
                                    </template>
                                    <div class="flex items-center justify-between text-slate-500 gap-2">
                                        <span x-text="mode === 'delivery'
                                            ? (c.visits_count + ' stop • ' + c.travel_formatted + (c.avg_speed_kmh ? ' • ' + c.avg_speed_kmh + ' km/j' : ''))
                                            : (c.visits_count + ' kunjungan • ' + c.travel_formatted)"></span>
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
                        <span>{{ $mode === 'pickup' ? 'K: Kantor • G: Gerai • C: Corp' : 'K: Kantor Utama HSM' }}</span>
                        <span x-text="isToday ? 'Auto-refresh 15 detik' : 'Mode Arsip Tanggal'"></span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if($mode === 'pickup')
        <!-- Daftar Titik Koordinat Gerai & Corporate -->
        <div class="glass p-4 space-y-3">
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                <div>
                    <h2 class="text-sm sm:text-base font-extrabold text-slate-900">Daftar Titik Koordinat Gerai &amp; Corporate</h2>
                    <p class="text-xs text-slate-600">
                        Menampilkan <span class="font-bold text-slate-900" x-text="filteredOutlets.length"></span> dari
                        <span class="font-bold text-slate-900" x-text="outlets.length"></span> lokasi aktif (Gerai Cabang &amp; Corporate Rekan).
                    </p>
                </div>
            </div>

            <div class="flex flex-col sm:flex-row gap-2.5 sm:items-center sm:justify-between">
                <input type="search"
                       x-model="outletSearch"
                       placeholder="Cari nama, kode, koordinat, atau alamat lokasi..."
                       class="input min-h-11 flex-1 sm:max-w-md"
                       aria-label="Cari titik lokasi gerai atau corporate">

                <div class="flex flex-wrap items-center gap-2">
                    <button type="button"
                            @click="outletTypeFilter = 'all'"
                            class="min-h-11 px-3.5 rounded-xl text-xs font-bold border transition cursor-pointer"
                            :class="outletTypeFilter === 'all' ? 'bg-slate-900 border-slate-900' : 'bg-white text-slate-700 border-slate-300 hover:bg-slate-50'"
                            :style="outletTypeFilter === 'all' ? 'color:#ffffff' : ''">
                        Semua (<span x-text="outlets.length"></span>)
                    </button>
                    <button type="button"
                            @click="outletTypeFilter = 'gerai'"
                            class="min-h-11 px-3.5 rounded-xl text-xs font-bold border transition cursor-pointer"
                            :class="outletTypeFilter === 'gerai' ? 'border-cyan-700' : 'bg-white text-slate-700 border-slate-300 hover:bg-slate-50'"
                            :style="outletTypeFilter === 'gerai' ? 'background:#0e7490;color:#ffffff' : ''">
                        Gerai (<span x-text="geraiCount"></span>)
                    </button>
                    <button type="button"
                            @click="outletTypeFilter = 'corporate'"
                            class="min-h-11 px-3.5 rounded-xl text-xs font-bold border transition cursor-pointer"
                            :class="outletTypeFilter === 'corporate' ? 'border-violet-700' : 'bg-white text-slate-700 border-slate-300 hover:bg-slate-50'"
                            :style="outletTypeFilter === 'corporate' ? 'background:#6d28d9;color:#ffffff' : ''">
                        Corporate (<span x-text="corporateCount"></span>)
                    </button>
                </div>
            </div>

            <div class="max-h-[380px] overflow-y-auto divide-y divide-slate-200/80 border border-slate-200 rounded-xl bg-white/80">
                <template x-if="filteredOutlets.length === 0">
                    <div class="py-8 px-4 text-center text-xs text-slate-500">
                        Tidak ada titik Gerai atau Corporate yang sesuai dengan pencarian.
                    </div>
                </template>

                <template x-for="o in filteredOutlets" :key="o.id">
                    <div class="p-3 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2.5 hover:bg-slate-50/90 transition">
                        <div class="flex items-start gap-2.5 min-w-0">
                            <span class="w-6 h-6 rounded-lg inline-flex items-center justify-center text-xs font-black flex-none mt-0.5"
                                  :style="'background:' + (o.type === 'corporate' ? '#6d28d9' : '#0e7490') + ';color:#ffffff;'"
                                  x-text="o.type === 'corporate' ? 'C' : 'G'"></span>
                            <div class="min-w-0 space-y-0.5">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="text-xs sm:text-sm font-extrabold text-slate-900" x-text="o.name"></span>
                                    <span class="text-[11px] font-mono text-slate-500" x-text="'(' + o.code + ')'"></span>
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold"
                                          :class="o.visited_today ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-700'"
                                          x-text="o.visited_today ? 'Sudah dikunjungi' : 'Belum dikunjungi'"></span>
                                </div>
                                <div class="text-xs text-slate-600 line-clamp-1" x-text="o.address"></div>
                            </div>
                        </div>

                        <div class="flex flex-wrap sm:flex-nowrap items-center gap-2 sm:justify-end flex-none">
                            <span class="font-mono text-xs font-bold text-slate-800 bg-slate-100 border border-slate-200 rounded-lg px-2.5 py-1.5"
                                  x-text="formatCoord(o.lat, o.lng)"></span>
                            <span class="text-[11px] font-semibold text-slate-600 whitespace-nowrap"
                                  x-text="'Radius ' + o.radius + ' m'"></span>
                            <a :href="'https://www.google.com/maps?q=' + o.lat + ',' + o.lng"
                               target="_blank"
                               rel="noopener noreferrer"
                               class="btn btn-ghost min-h-11 px-3 text-xs font-bold">
                                Maps
                            </a>
                            <button type="button"
                                    @click="focusOutlet(o)"
                                    class="btn btn-primary min-h-11 px-3 text-xs font-bold">
                                Fokus Peta
                            </button>
                        </div>
                    </div>
                </template>
            </div>
        </div>
    @endif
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
        outlets: cfg.initialData.outlets || [],
        couriers: cfg.initialData.couriers || [],
        summary: cfg.initialData.summary || {},
        lastUpdated: cfg.initialData.updated_at || '-',
        loading: false,
        isFullscreen: false,
        showLegendInFullscreen: true,
        highlightedCourierId: null,
        showGerai: true,
        showCorporate: true,
        showOutletRadius: false,
        outletSearch: '',
        outletTypeFilter: 'all',
        map: null,
        outletLayerGroup: null,
        outletMarkersById: {},
        layerGroup: null,
        markersById: {},
        pollTimer: null,

        get geraiCount() {
            return this.outlets.filter((o) => o.type !== 'corporate').length;
        },

        get corporateCount() {
            return this.outlets.filter((o) => o.type === 'corporate').length;
        },

        get filteredOutlets() {
            const q = this.outletSearch.trim().toLowerCase();
            return this.outlets.filter((o) => {
                if (this.outletTypeFilter !== 'all' && o.type !== this.outletTypeFilter) {
                    return false;
                }
                if (!q) return true;
                const hay = [
                    o.name || '',
                    o.code || '',
                    o.address || '',
                    this.formatCoord(o.lat, o.lng),
                ].join(' ').toLowerCase();
                return hay.includes(q);
            });
        },

        init() {
            window.hsmReady(() => {
                this.initMap();
                this.renderOutletLayers();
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

        formatCoord(lat, lng) {
            return `${Number(lat).toFixed(6)}, ${Number(lng).toFixed(6)}`;
        },

        initMap() {
            const el = document.getElementById('monitoring-route-map');
            if (!el || !window.hsmCreateMap) return;
            const cLat = this.office ? this.office.lat : -0.502106;
            const cLng = this.office ? this.office.lng : 117.153709;
            this.map = window.hsmCreateMap(el, cLat, cLng, 13);
            // Layer outlet ditaruh lebih bawah agar polyline dan marker kurir tetap dominan di atasnya.
            this.outletLayerGroup = L.layerGroup().addTo(this.map);
            this.layerGroup = L.layerGroup().addTo(this.map);
        },

        renderOutletLayers() {
            if (this.mode !== 'pickup' || !this.map || !this.outletLayerGroup) return;
            this.outletLayerGroup.clearLayers();
            this.outletMarkersById = {};

            this.outlets.forEach((o) => {
                if (!o.lat || !o.lng) return;
                const isCorp = o.type === 'corporate';
                if ((isCorp && !this.showCorporate) || (!isCorp && !this.showGerai)) {
                    return;
                }

                const bgColor = isCorp ? '#6d28d9' : '#0e7490';
                const letter = isCorp ? 'C' : 'G';
                const coordText = this.formatCoord(o.lat, o.lng);
                const shadow = o.visited_today
                    ? 'box-shadow:0 0 0 2.5px #16a34a, 0 2px 6px rgba(15,23,42,0.35);'
                    : 'box-shadow:0 2px 6px rgba(15,23,42,0.35);';

                if (this.showOutletRadius) {
                    L.circle([o.lat, o.lng], {
                        radius: o.radius || 50,
                        color: bgColor,
                        fillColor: bgColor,
                        fillOpacity: 0.08,
                        weight: 1.5,
                        dashArray: '4 4',
                    }).addTo(this.outletLayerGroup);
                }

                const outletIcon = L.divIcon({
                    className: '',
                    html: `<div style="width:22px;height:22px;border-radius:7px;background:${bgColor};color:#ffffff;border:2px solid #ffffff;${shadow}display:flex;align-items:center;justify-content:center;font-weight:900;font-size:10px;cursor:pointer;">${letter}</div>`,
                    iconSize: [22, 22],
                    iconAnchor: [11, 11],
                    popupAnchor: [0, -10],
                });

                const visitBadge = o.visited_today
                    ? '<span style="display:inline-block;padding:2px 6px;border-radius:6px;background:#dcfce7;color:#166534;font-weight:700;font-size:10px;">Sudah dikunjungi hari ini</span>'
                    : '<span style="display:inline-block;padding:2px 6px;border-radius:6px;background:#f1f5f9;color:#475569;font-weight:700;font-size:10px;">Belum dikunjungi</span>';

                const popupHtml = `
                    <div style="font-size:12px;min-width:220px;line-height:1.45;">
                        <div style="display:flex;align-items:center;justify-content:space-between;gap:6px;margin-bottom:4px;">
                            <span style="display:inline-block;padding:2px 7px;border-radius:6px;background:${bgColor};color:#ffffff;font-weight:800;font-size:10px;">${this.esc(o.type_label)}</span>
                            <span style="font-family:monospace;font-size:10px;color:#475569;">${this.esc(o.code)}</span>
                        </div>
                        <div style="font-weight:900;font-size:13px;color:#0f172a;">${this.esc(o.name)}</div>
                        <div style="font-size:11px;color:#475569;margin-top:2px;">${this.esc(o.address || '-')}</div>
                        <div style="margin:6px 0;padding:6px 8px;border-radius:8px;background:#f8fafc;border:1px solid #e2e8f0;">
                            <div style="font-size:10px;text-transform:uppercase;color:#64748b;font-weight:700;">Koordinat GPS</div>
                            <div style="font-family:monospace;font-weight:800;color:#0f172a;font-size:11px;">${this.esc(coordText)}</div>
                            <div style="font-size:11px;color:#475569;margin-top:3px;">Radius Geofence: <b>${o.radius} m</b></div>
                        </div>
                        <div style="margin-bottom:6px;">${visitBadge}</div>
                        <a href="https://www.google.com/maps?q=${o.lat},${o.lng}" target="_blank" rel="noopener noreferrer"
                           style="display:inline-block;width:100%;text-align:center;background:#0f172a;color:#ffffff;font-weight:700;padding:6px 10px;border-radius:8px;text-decoration:none;font-size:11px;">
                            Buka di Google Maps
                        </a>
                    </div>
                `;

                const marker = L.marker([o.lat, o.lng], { icon: outletIcon, zIndexOffset: 20 })
                    .addTo(this.outletLayerGroup)
                    .bindTooltip(`${this.esc(o.name)} (${coordText})`, { direction: 'top', offset: [0, -8] })
                    .bindPopup(popupHtml);

                this.outletMarkersById[o.id] = marker;
            });
        },

        focusOutlet(o) {
            if (!this.map || !o || !o.lat || !o.lng) return;
            const isCorp = o.type === 'corporate';
            let layerChanged = false;
            if (isCorp && !this.showCorporate) {
                this.showCorporate = true;
                layerChanged = true;
            }
            if (!isCorp && !this.showGerai) {
                this.showGerai = true;
                layerChanged = true;
            }
            if (layerChanged) {
                this.renderOutletLayers();
            }

            const mapEl = document.getElementById('monitoring-route-map');
            if (mapEl && !this.isFullscreen) {
                mapEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            this.map.setView([o.lat, o.lng], 16, { animate: true });
            const marker = this.outletMarkersById[o.id];
            if (marker) {
                marker.openPopup();
            }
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
                    .bindPopup(
                        `<b>${this.esc(this.office.name)}</b><br>` +
                        `Titik Awal Keberangkatan (Radius ${this.office.radius} m)<br>` +
                        `<span style="font-family:monospace;font-size:11px;">Koordinat: ${this.formatCoord(this.office.lat, this.office.lng)}</span>`
                    );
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
                            `<div style="font-size:12px;min-width:210px;">` +
                            `<div style="font-weight:800;color:#0f172a;">${this.esc(c.name)} (#${idx + 1})</div>` +
                            `<div style="font-weight:700;color:${c.color};margin-top:2px;">${this.esc(st.outlet_name)}</div>` +
                            `<div style="font-family:monospace;font-size:11px;color:#334155;margin-top:2px;">${this.formatCoord(st.lat, st.lng)}</div>` +
                            `<div style="color:#475569;margin-top:4px;line-height:1.45;">` +
                            `Dari: <b>${this.esc(st.origin_name || 'Kantor Utama')}</b><br>` +
                            `Tiba: <b>${this.esc(st.checkin_time)}</b> &bull; Keluar: <b>${this.esc(st.checkout_time)}</b><br>` +
                            `Durasi Lokasi: <b>${this.esc(st.dwell_label || '-')}</b><br>` +
                            `Tempuh: <b>${st.distance_km} km</b> (${this.esc(st.travel_label)})` +
                            (st.avg_speed_kmh ? ` &bull; ${st.avg_speed_kmh} km/j` : '') +
                            `</div></div>`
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
                                ${c.check_in_time ? `<div>Absen Hadir: <b>${this.esc(c.check_in_time)}</b>${c.departed_at ? ` &rarr; Keluar Kantor: <b>${this.esc(c.departed_at)}</b>` : ''}</div>` : ''}
                                <div>Waktu Update: <b>${this.esc(c.last_update_label)}</b></div>
                                <div>Rute: <b>${c.distance_km} km</b> (${this.esc(c.travel_formatted)}) &bull; ${c.visits_count} ${this.mode === 'delivery' ? 'penghentian' : 'kunjungan'}${c.avg_speed_kmh ? ` &bull; ${c.avg_speed_kmh} km/j` : ''}</div>
                                ${this.mode === 'delivery' && c.stopped_formatted ? `<div>Waktu Berhenti: <b>${this.esc(c.stopped_formatted)}</b></div>` : ''}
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

            if (fitBounds && bounds.length <= 1 && this.mode === 'pickup' && this.outlets.length > 0) {
                this.outlets.forEach((o) => {
                    if (!o.lat || !o.lng) return;
                    const isCorp = o.type === 'corporate';
                    if ((isCorp && this.showCorporate) || (!isCorp && this.showGerai)) {
                        bounds.push([o.lat, o.lng]);
                    }
                });
            }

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
                    this.outlets = json.data.outlets || [];
                    this.couriers = json.data.couriers || [];
                    this.summary = json.data.summary || {};
                    this.lastUpdated = json.data.updated_at || '-';
                    this.renderOutletLayers();
                    this.renderMapLayers(false);
                }
            } catch (_) {
            } finally {
                this.loading = false;
            }
        },

        async toggleFullscreen() {
            const nextState = !this.isFullscreen;
            const stage = this.$refs.fullscreenStage;

            if (nextState) {
                this.isFullscreen = true;
                document.body.style.overflow = 'hidden';
                if (stage && stage.requestFullscreen && !document.fullscreenElement) {
                    try {
                        await stage.requestFullscreen();
                    } catch (_) {
                        // Fallback CSS fixed fullscreen tetap aktif bila browser memblokir Fullscreen API.
                    }
                }
            } else {
                await this.exitFullscreen();
            }

            this.refreshMapSize();
        },

        async exitFullscreen() {
            this.isFullscreen = false;
            document.body.style.overflow = '';
            if (document.fullscreenElement && document.exitFullscreen) {
                try {
                    await document.exitFullscreen();
                } catch (_) {
                }
            }
            this.refreshMapSize();
        },

        syncFullscreenState() {
            const active = Boolean(document.fullscreenElement);
            if (!active && this.isFullscreen) {
                this.isFullscreen = false;
                document.body.style.overflow = '';
                this.refreshMapSize();
            }
        },

        toggleLegendInFullscreen() {
            this.showLegendInFullscreen = !this.showLegendInFullscreen;
            this.refreshMapSize();
        },

        refreshMapSize() {
            [60, 220, 450].forEach((ms) => setTimeout(() => {
                if (this.map) {
                    this.map.invalidateSize({ animate: false });
                }
            }, ms));
        },
    };
};
</script>
@endpush
@endsection
