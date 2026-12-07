const DB_NAME = 'hsm_geofence_db';
const DB_VERSION = 1;
const QUEUE_STORE = 'queue';
const STATE_STORE = 'state';

function openGeoDb() {
    return new Promise((resolve, reject) => {
        if (!('indexedDB' in window)) {
            resolve(null);
            return;
        }
        const req = indexedDB.open(DB_NAME, DB_VERSION);
        req.onupgradeneeded = (ev) => {
            const db = ev.target.result;
            if (!db.objectStoreNames.contains(QUEUE_STORE)) {
                db.createObjectStore(QUEUE_STORE, { keyPath: 'client_event_uuid' });
            }
            if (!db.objectStoreNames.contains(STATE_STORE)) {
                db.createObjectStore(STATE_STORE, { keyPath: 'key' });
            }
        };
        req.onsuccess = () => resolve(req.result);
        req.onerror = () => reject(req.error);
    });
}

async function idbGet(storeName, key) {
    const db = await openGeoDb();
    if (!db) return null;
    return new Promise((resolve) => {
        const tx = db.transaction(storeName, 'readonly');
        const req = tx.objectStore(storeName).get(key);
        req.onsuccess = () => resolve(req.result ?? null);
        req.onerror = () => resolve(null);
    });
}

async function idbPut(storeName, value) {
    const db = await openGeoDb();
    if (!db) return;
    return new Promise((resolve) => {
        const tx = db.transaction(storeName, 'readwrite');
        tx.objectStore(storeName).put(value);
        tx.oncomplete = () => resolve(true);
        tx.onerror = () => resolve(false);
    });
}

async function idbGetAll(storeName) {
    const db = await openGeoDb();
    if (!db) return [];
    return new Promise((resolve) => {
        const tx = db.transaction(storeName, 'readonly');
        const req = tx.objectStore(storeName).getAll();
        req.onsuccess = () => resolve(req.result || []);
        req.onerror = () => resolve([]);
    });
}

async function idbDeleteMany(storeName, keys) {
    if (!keys || keys.length === 0) return;
    const db = await openGeoDb();
    if (!db) return;
    return new Promise((resolve) => {
        const tx = db.transaction(storeName, 'readwrite');
        const store = tx.objectStore(storeName);
        keys.forEach((k) => store.delete(k));
        tx.oncomplete = () => resolve(true);
        tx.onerror = () => resolve(false);
    });
}

function makeUuid() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') {
        return window.crypto.randomUUID();
    }
    return 'geo-' + Date.now() + '-' + Math.random().toString(16).slice(2, 10);
}

function haversineMeters(lat1, lon1, lat2, lon2) {
    const R = 6371000;
    const toRad = (d) => (d * Math.PI) / 180;
    const dLat = toRad(lat2 - lat1);
    const dLon = toRad(lon2 - lon1);
    const a =
        Math.sin(dLat / 2) ** 2 +
        Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) * Math.sin(dLon / 2) ** 2;
    return Math.round(2 * R * Math.asin(Math.min(1, Math.sqrt(a))));
}

function todayLocalKey() {
    const now = new Date();
    const y = now.getFullYear();
    const m = String(now.getMonth() + 1).padStart(2, '0');
    const d = String(now.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
}

export function createGeofenceTracker() {
    const tracker = {
        started: false,
        config: null,
        visitState: null,
        watchId: null,
        dwellIntervalId: null,
        wakeLockSentinel: null,
        lastValidFix: null,
        syncing: false,
        state: {
            permission: 'prompt',
            gpsActive: false,
            accuracy: null,
            accuracyRejected: false,
            pendingQueueCount: 0,
            syncing: false,
            wakeLockActive: false,
            activeDwellLabel: null,
            lastFixTime: '',
            timeline: [],
        },

        broadcast() {
            window.dispatchEvent(new CustomEvent('hsm-geofence-state', { detail: { ...this.state } }));
        },

        csrfToken() {
            return document.querySelector('meta[name=csrf-token]')?.content || '';
        },

        async start() {
            if (this.started) return;
            this.started = true;

            await this.restoreLocalState();
            await this.refreshPendingCount();
            await this.fetchConfig();
            await this.syncPermissionState();

            this.startGeolocationWatch();
            this.acquireWakeLock();
            this.flushQueue();

            this.dwellIntervalId = window.setInterval(() => {
                if (this.lastValidFix) {
                    this.evaluateDwellTimers(Date.now());
                }
            }, 5000);

            window.addEventListener('online', () => {
                this.fetchConfig();
                this.flushQueue();
                this.triggerImmediateFix();
            });

            document.addEventListener('visibilitychange', () => {
                if (document.visibilityState === 'visible') {
                    this.acquireWakeLock();
                    this.triggerImmediateFix();
                    this.flushQueue();
                }
            });

            window.addEventListener('pageshow', () => {
                this.triggerImmediateFix();
                this.flushQueue();
            });

            if ('serviceWorker' in navigator) {
                navigator.serviceWorker.addEventListener('message', (ev) => {
                    if (ev.data && ev.data.type === 'HSM_FLUSH_GEOFENCE_QUEUE') {
                        this.flushQueue();
                    }
                });
            }
        },

        async restoreLocalState() {
            const cachedCfg = await idbGet(STATE_STORE, 'config');
            if (cachedCfg && cachedCfg.data && cachedCfg.data.work_date === todayLocalKey()) {
                this.config = cachedCfg.data;
                this.state.timeline = cachedCfg.data.timeline || [];
            }

            const savedVisit = await idbGet(STATE_STORE, 'visit_state');
            if (savedVisit && savedVisit.data && savedVisit.data.work_date === todayLocalKey()) {
                this.visitState = savedVisit.data;
            } else {
                this.visitState = {
                    work_date: todayLocalKey(),
                    office_checked_out: false,
                    office_exit_streak: 0,
                    dwell_candidates: {},
                    active_visits: {},
                    exit_streaks: {},
                };
                await this.saveVisitState();
            }
            this.broadcast();
        },

        async saveVisitState() {
            if (!this.visitState) return;
            await idbPut(STATE_STORE, { key: 'visit_state', data: this.visitState });
        },

        async fetchConfig() {
            if (!navigator.onLine) return;
            try {
                const res = await fetch('/pwa/geofence/config', {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                if (!res.ok) return;
                const json = await res.json();
                if (json.ok && json.config) {
                    this.config = json.config;
                    if (json.config.office_checked_out && this.visitState) {
                        this.visitState.office_checked_out = true;
                        await this.saveVisitState();
                    }
                    this.state.timeline = json.config.timeline || [];
                    await idbPut(STATE_STORE, { key: 'config', data: json.config });
                    this.broadcast();
                }
            } catch (_) {}
        },

        async syncPermissionState() {
            if (!('permissions' in navigator) || typeof navigator.permissions.query !== 'function') {
                return;
            }
            try {
                const status = await navigator.permissions.query({ name: 'geolocation' });
                this.state.permission = status.state;
                this.broadcast();
                status.onchange = () => {
                    this.state.permission = status.state;
                    this.broadcast();
                    if (status.state === 'granted') {
                        this.startGeolocationWatch();
                    }
                };
            } catch (_) {}
        },

        async acquireWakeLock() {
            if (!('wakeLock' in navigator) || document.visibilityState !== 'visible') return;
            if (this.config && !this.config.is_working_session) return;
            try {
                if (this.wakeLockSentinel) return;
                this.wakeLockSentinel = await navigator.wakeLock.request('screen');
                this.state.wakeLockActive = true;
                this.broadcast();
                this.wakeLockSentinel.addEventListener('release', () => {
                    this.wakeLockSentinel = null;
                    this.state.wakeLockActive = false;
                    this.broadcast();
                });
            } catch (_) {
                this.state.wakeLockActive = false;
                this.broadcast();
            }
        },

        startGeolocationWatch() {
            if (!('geolocation' in navigator)) {
                this.state.permission = 'unsupported';
                this.broadcast();
                return;
            }
            if (this.watchId !== null) {
                navigator.geolocation.clearWatch(this.watchId);
            }

            this.triggerImmediateFix();
            this.watchId = navigator.geolocation.watchPosition(
                (pos) => this.handlePosition(pos),
                (err) => this.handlePositionError(err),
                {
                    enableHighAccuracy: true,
                    maximumAge: 5000,
                    timeout: 15000,
                }
            );
        },

        triggerImmediateFix() {
            if (!('geolocation' in navigator)) return;
            navigator.geolocation.getCurrentPosition(
                (pos) => this.handlePosition(pos),
                (err) => this.handlePositionError(err),
                {
                    enableHighAccuracy: true,
                    maximumAge: 0,
                    timeout: 10000,
                }
            );
        },

        handlePositionError(err) {
            if (err && err.code === 1) {
                this.state.permission = 'denied';
                this.state.gpsActive = false;
            }
            this.broadcast();
        },

        async handlePosition(pos) {
            const lat = pos.coords.latitude;
            const lng = pos.coords.longitude;
            const acc = pos.coords.accuracy;
            const fixTs = pos.timestamp || Date.now();

            this.state.permission = 'granted';
            this.state.gpsActive = true;
            this.state.accuracy = Math.round(acc || 0);
            this.state.lastFixTime = new Date(fixTs).toTimeString().slice(0, 8);

            // Ekspos koordinat terbaru ke layout global agar heartbeat peta live HRD ikut mendapat posisi akurat.
            window.__hsmLatestCoords = { lat, lng, acc };

            const maxAcc = this.config?.max_gps_accuracy_meters ?? 50;
            if (!acc || acc <= 0 || acc > maxAcc) {
                this.state.accuracyRejected = true;
                this.broadcast();
                return;
            }

            // Filter lonjakan sinyal ekstrem (> 400m dalam < 3 detik).
            if (this.lastValidFix) {
                const dtSec = Math.max(0.5, (fixTs - this.lastValidFix.ts) / 1000);
                const jumpMeters = haversineMeters(this.lastValidFix.lat, this.lastValidFix.lng, lat, lng);
                if (dtSec < 3 && jumpMeters > 400) {
                    this.lastValidFix = { lat, lng, acc, ts: fixTs };
                    return;
                }
            }

            this.state.accuracyRejected = false;
            this.lastValidFix = { lat, lng, acc, ts: fixTs };

            if (!this.config || !this.config.is_working_session || !this.visitState) {
                this.broadcast();
                return;
            }

            if (this.visitState.work_date !== todayLocalKey()) {
                await this.restoreLocalState();
            }

            const exitBuffer = this.config.exit_buffer_meters ?? 20;
            const dwellThreshold = this.config.dwell_threshold_seconds ?? 45;

            // 1. Evaluasi keluar radius Kantor Utama (memerlukan 2 pembacaan valid berturut-turut untuk cegah drift dalam gedung).
            if (this.config.office && !this.visitState.office_checked_out) {
                const distOffice = haversineMeters(lat, lng, this.config.office.lat, this.config.office.lng);
                if (distOffice > this.config.office.radius + exitBuffer) {
                    this.visitState.office_exit_streak = (this.visitState.office_exit_streak || 0) + 1;
                    if (this.visitState.office_exit_streak >= 2) {
                        this.visitState.office_checked_out = true;
                        await this.enqueueEvent({
                            client_event_uuid: `off-${this.visitState.work_date}-${makeUuid().slice(0, 8)}`,
                            event_type: 'AUTO_CHECKOUT_OFFICE',
                            outlet_id: this.config.office.id,
                            outlet_name: this.config.office.name,
                            latitude: lat,
                            longitude: lng,
                            accuracy: acc,
                            recorded_at: new Date(fixTs).toISOString(),
                            dwell_seconds: null,
                        });
                    }
                } else {
                    this.visitState.office_exit_streak = 0;
                }
            }

            // 2. Evaluasi masuk/menetap/keluar pada setiap Gerai & Corporate.
            let activeDwellText = null;
            const locations = this.config.locations || [];

            for (const loc of locations) {
                const dist = haversineMeters(lat, lng, loc.lat, loc.lng);
                const locKey = String(loc.id);
                const activeVisit = this.visitState.active_visits[locKey];

                if (dist <= loc.radius) {
                    this.visitState.exit_streaks[locKey] = 0;
                    if (activeVisit) {
                        activeVisit.lastLat = lat;
                        activeVisit.lastLng = lng;
                        activeVisit.lastAcc = acc;
                        continue;
                    }

                    if (!this.visitState.dwell_candidates[locKey]) {
                        this.visitState.dwell_candidates[locKey] = {
                            enteredAtMs: fixTs,
                            lat,
                            lng,
                            acc,
                            name: loc.name,
                        };
                    }

                    const cand = this.visitState.dwell_candidates[locKey];
                    const dwellSec = Math.floor((fixTs - cand.enteredAtMs) / 1000);
                    if (dwellSec >= dwellThreshold) {
                        delete this.visitState.dwell_candidates[locKey];
                        this.visitState.active_visits[locKey] = {
                            checkinAtMs: cand.enteredAtMs,
                            name: loc.name,
                            lastLat: lat,
                            lastLng: lng,
                            lastAcc: acc,
                        };
                        await this.enqueueEvent({
                            client_event_uuid: makeUuid(),
                            event_type: 'AUTO_CHECKIN_LOCATION',
                            outlet_id: loc.id,
                            outlet_name: loc.name,
                            latitude: lat,
                            longitude: lng,
                            accuracy: acc,
                            recorded_at: new Date(cand.enteredAtMs).toISOString(),
                            dwell_seconds: dwellSec,
                        });
                    } else {
                        const remain = Math.max(1, dwellThreshold - dwellSec);
                        activeDwellText = `Mendeteksi posisi di ${loc.name} (${remain}d lagi auto check-in)`;
                    }
                } else if (dist > loc.radius + exitBuffer) {
                    // Kurir hanya melintas cepat di depan gerai sebelum batas dwell terpenuhi -> batalkan kandidat.
                    if (this.visitState.dwell_candidates[locKey]) {
                        delete this.visitState.dwell_candidates[locKey];
                    }

                    if (activeVisit) {
                        this.visitState.exit_streaks[locKey] = (this.visitState.exit_streaks[locKey] || 0) + 1;
                        if (this.visitState.exit_streaks[locKey] >= 2) {
                            const totalDwell = Math.max(dwellThreshold, Math.floor((fixTs - activeVisit.checkinAtMs) / 1000));
                            delete this.visitState.active_visits[locKey];
                            this.visitState.exit_streaks[locKey] = 0;

                            await this.enqueueEvent({
                                client_event_uuid: makeUuid(),
                                event_type: 'AUTO_CHECKOUT_LOCATION',
                                outlet_id: loc.id,
                                outlet_name: loc.name,
                                latitude: lat,
                                longitude: lng,
                                accuracy: acc,
                                recorded_at: new Date(fixTs).toISOString(),
                                dwell_seconds: totalDwell,
                            });
                        }
                    }
                }
            }

            this.state.activeDwellLabel = activeDwellText;
            await this.saveVisitState();
            this.broadcast();
        },

        async evaluateDwellTimers(nowMs) {
            if (!this.config || !this.visitState || !this.lastValidFix) return;
            const hasCandidates = Object.keys(this.visitState.dwell_candidates || {}).length > 0;
            if (!hasCandidates) return;

            // Saat kurir berhenti diam di gerai, OS kadang tidak mengirim event watchPosition baru karena posisi statis.
            // Evaluasi ulang memakai fix valid terakhir apabila usianya masih segar (< 45 detik).
            if (nowMs - this.lastValidFix.ts <= 45000) {
                await this.handlePosition({
                    coords: {
                        latitude: this.lastValidFix.lat,
                        longitude: this.lastValidFix.lng,
                        accuracy: this.lastValidFix.acc,
                    },
                    timestamp: nowMs,
                });
            } else {
                this.triggerImmediateFix();
            }
        },

        async enqueueEvent(ev) {
            const payload = {
                ...ev,
                is_offline_queued: !navigator.onLine,
            };
            await idbPut(QUEUE_STORE, payload);
            await this.refreshPendingCount();

            if (!navigator.onLine && 'serviceWorker' in navigator && 'SyncManager' in window) {
                try {
                    const reg = await navigator.serviceWorker.ready;
                    await reg.sync.register('hsm-geofence-sync');
                } catch (_) {}
            }

            await this.flushQueue();
        },

        async refreshPendingCount() {
            const all = await idbGetAll(QUEUE_STORE);
            this.state.pendingQueueCount = all.length;
            this.broadcast();
        },

        async flushQueue() {
            if (this.syncing || !navigator.onLine) return;
            const items = await idbGetAll(QUEUE_STORE);
            if (items.length === 0) return;

            this.syncing = true;
            this.state.syncing = true;
            this.broadcast();

            try {
                const res = await fetch('/pwa/geofence/sync', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': this.csrfToken(),
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({ events: items }),
                });

                if (res.ok) {
                    const data = await res.json();
                    if (data.ok && data.sync) {
                        const acked = data.sync.acked_uuids || [];
                        const rejectedUuids = (data.sync.rejected || []).map((r) => r.uuid).filter(Boolean);
                        await idbDeleteMany(QUEUE_STORE, [...acked, ...rejectedUuids]);
                        if (Array.isArray(data.sync.timeline)) {
                            this.state.timeline = data.sync.timeline;
                        }
                    }
                }
            } catch (_) {
                // Tetap tersimpan aman di IndexedDB dan akan dikirim ulang otomatis saat sinyal kembali.
            } finally {
                this.syncing = false;
                this.state.syncing = false;
                await this.refreshPendingCount();
            }
        },
    };

    return tracker;
}
