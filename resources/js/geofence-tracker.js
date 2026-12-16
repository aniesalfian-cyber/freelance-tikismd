import { Capacitor, registerPlugin } from '@capacitor/core';
import { App as CapApp } from '@capacitor/app';

const HsmNativeTracker = registerPlugin('HsmNativeTracker');
const BackgroundGeolocation = registerPlugin('BackgroundGeolocation');

const DB_NAME = 'hsm_geofence_db';
const DB_VERSION = 2;
const QUEUE_STORE = 'queue';
const STATE_STORE = 'state';
const PINGS_STORE = 'pings';

function isNativeAndroidPlatform() {
    try {
        return Boolean(
            typeof window !== 'undefined' &&
            Capacitor?.isNativePlatform?.() &&
            Capacitor.getPlatform?.() === 'android'
        );
    } catch (_) {
        return false;
    }
}

function hasHsmNativePlugin() {
    try {
        return Boolean(isNativeAndroidPlatform() && Capacitor?.isPluginAvailable?.('HsmNativeTracker'));
    } catch (_) {
        return false;
    }
}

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
            if (!db.objectStoreNames.contains(PINGS_STORE)) {
                db.createObjectStore(PINGS_STORE, { keyPath: 'id', autoIncrement: true });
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
        nativeWatcherId: null,
        nativeLocationListenerAttached: false,
        nativeRetryCount: 0,
        dwellIntervalId: null,
        configRefreshIntervalId: null,
        wakeLockSentinel: null,
        lastValidFix: null,
        lastBreadcrumbFix: null,
        lastPingFlushTs: 0,
        syncing: false,
        state: {
            permission: 'prompt',
            trackingMode: isNativeAndroidPlatform() ? 'capacitor-bg' : 'web-pwa',
            hasNativeServicePlugin: hasHsmNativePlugin(),
            isLegacyApk: isNativeAndroidPlatform() && !hasHsmNativePlugin(),
            hasFineLocation: false,
            hasBackgroundLocation: false,
            hasNotificationPermission: true,
            batteryOptimizationIgnored: true,
            nativeWatcherActive: false,
            nativeLastSyncAt: '',
            mockGpsDetected: false,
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
                if (this.lastValidFix && !hasHsmNativePlugin()) {
                    this.evaluateDwellTimers(Date.now());
                }
            }, 5000);

            this.configRefreshIntervalId = window.setInterval(() => {
                this.fetchConfig();
                if (hasHsmNativePlugin()) {
                    this.refreshNativeStatus();
                }
            }, 120000);

            window.addEventListener('online', () => {
                this.fetchConfig();
                this.flushQueue();
                this.triggerImmediateFix();
            });

            document.addEventListener('visibilitychange', () => {
                if (document.visibilityState === 'visible') {
                    this.acquireWakeLock();
                    this.fetchConfig();
                    this.triggerImmediateFix();
                    this.flushQueue();
                }
            });

            window.addEventListener('pageshow', () => {
                this.triggerImmediateFix();
                this.flushQueue();
            });

            document.addEventListener('submit', (ev) => {
                const form = ev.target;
                if (form instanceof HTMLFormElement && /\/logout\b/.test(form.action || '')) {
                    this.stopAllTracking();
                }
            });

            if (isNativeAndroidPlatform()) {
                try {
                    CapApp.addListener('appStateChange', ({ isActive }) => {
                        if (isActive) {
                            this.fetchConfig().then(() => this.syncNativeWatcherSession());
                            this.refreshNativeStatus();
                            this.flushQueue();
                        }
                    });
                } catch (_) {}
            }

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
                    await this.syncNativeWatcherSession();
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

        applyNativeStatus(st) {
            if (!st) return;
            this.state.hasNativeServicePlugin = true;
            this.state.isLegacyApk = false;
            this.state.hasFineLocation = Boolean(st.hasFineLocation);
            this.state.hasBackgroundLocation = Boolean(st.hasBackgroundLocation);
            this.state.hasNotificationPermission = Boolean(st.hasNotificationPermission);
            this.state.batteryOptimizationIgnored = Boolean(st.batteryOptimizationIgnored);
            this.state.nativeWatcherActive = Boolean(st.serviceRunning);
            this.state.nativeLastSyncAt = st.lastSyncAt || '';
            this.state.mockGpsDetected = Boolean(st.mockGpsDetected);
            if (!st.hasFineLocation) {
                this.state.permission = 'denied';
            } else {
                this.state.permission = 'granted';
            }
            if (st.serviceRunning) {
                this.state.gpsActive = true;
            }
            if (st.lastAccuracy > 0) {
                this.state.accuracy = st.lastAccuracy;
            }
            if (typeof st.pendingCount === 'number') {
                this.state.pendingQueueCount = st.pendingCount;
            }
            this.broadcast();
        },

        async refreshNativeStatus() {
            if (!hasHsmNativePlugin()) return;
            try {
                const st = await HsmNativeTracker.getStatus();
                this.applyNativeStatus(st);
            } catch (_) {}
        },

        async attachNativeLocationListener() {
            if (!hasHsmNativePlugin() || this.nativeLocationListenerAttached) return;
            this.nativeLocationListenerAttached = true;
            try {
                await HsmNativeTracker.addListener('locationUpdate', (loc) => {
                    if (!loc) return;
                    if (loc.simulated) {
                        this.state.mockGpsDetected = true;
                        this.broadcast();
                        return;
                    }
                    this.state.mockGpsDetected = false;
                    this.state.permission = 'granted';
                    this.state.gpsActive = true;
                    this.state.nativeWatcherActive = true;
                    this.state.accuracy = Math.round(loc.accuracy || 0);
                    this.state.lastFixTime = new Date(loc.time || Date.now()).toTimeString().slice(0, 8);
                    if (typeof loc.pendingCount === 'number') {
                        this.state.pendingQueueCount = loc.pendingCount;
                    }
                    if (loc.lastSyncAt) {
                        this.state.nativeLastSyncAt = loc.lastSyncAt;
                    }
                    if (loc.latitude && loc.longitude) {
                        window.__hsmLatestCoords = {
                            lat: loc.latitude,
                            lng: loc.longitude,
                            acc: loc.accuracy ?? 15,
                        };
                    }
                    this.broadcast();
                });
            } catch (_) {
                this.nativeLocationListenerAttached = false;
            }
        },

        async syncNativeWatcherSession() {
            if (!isNativeAndroidPlatform()) return;

            if (hasHsmNativePlugin()) {
                await this.attachNativeLocationListener();
                const token = this.config?.native_sync_token || '';
                const apiUrl = this.config?.native_sync_url || `${window.location.origin}/api/native/location-sync`;
                const shouldRun = Boolean(token && !this.config?.is_on_leave);
                try {
                    const st = await HsmNativeTracker.configureAndStart({
                        apiUrl,
                        syncToken: token,
                        active: shouldRun,
                    });
                    this.applyNativeStatus(st);
                } catch (_) {
                    this.state.nativeWatcherActive = false;
                    this.broadcast();
                }
                return;
            }

            const shouldRun = !this.config || Boolean(this.config.is_working_session);
            if (shouldRun && this.nativeWatcherId === null) {
                await this.startNativeBackgroundWatcher();
            } else if (!shouldRun && this.nativeWatcherId !== null) {
                await this.stopNativeBackgroundWatcher();
            }
        },

        async startNativeBackgroundWatcher() {
            if (!isNativeAndroidPlatform() || hasHsmNativePlugin() || this.nativeWatcherId !== null) return;
            try {
                this.nativeWatcherId = await BackgroundGeolocation.addWatcher(
                    {
                        backgroundTitle: 'D&P PT. HSM - Pelacakan Lokasi Aktif',
                        backgroundMessage: 'Mencatat rute jalan dan kunjungan gerai otomatis. Jangan tutup paksa aplikasi saat jam kerja.',
                        requestPermissions: true,
                        stale: false,
                        distanceFilter: 10,
                    },
                    (location, error) => {
                        if (error) {
                            if (error.code === 'NOT_AUTHORIZED') {
                                this.state.permission = 'denied';
                                this.state.gpsActive = false;
                                this.state.nativeWatcherActive = false;
                                this.broadcast();
                            }
                            return;
                        }
                        if (!location) return;
                        if (location.simulated) {
                            this.state.mockGpsDetected = true;
                            this.broadcast();
                            return;
                        }
                        this.state.mockGpsDetected = false;
                        this.state.nativeWatcherActive = true;
                        this.handlePosition({
                            coords: {
                                latitude: location.latitude,
                                longitude: location.longitude,
                                accuracy: location.accuracy ?? 15,
                            },
                            timestamp: location.time || Date.now(),
                        });
                    }
                );
                this.nativeRetryCount = 0;
                this.state.nativeWatcherActive = true;
                this.broadcast();
            } catch (_) {
                this.nativeWatcherId = null;
                this.state.nativeWatcherActive = false;
                this.broadcast();
                // Retry jika Android service masih proses bind saat startup.
                if (this.nativeRetryCount < 5) {
                    this.nativeRetryCount += 1;
                    setTimeout(() => this.startNativeBackgroundWatcher(), 2500);
                }
            }
        },

        async stopNativeBackgroundWatcher() {
            if (!isNativeAndroidPlatform()) return;
            if (hasHsmNativePlugin()) {
                try {
                    const st = await HsmNativeTracker.stop();
                    this.applyNativeStatus(st);
                } catch (_) {}
                return;
            }
            if (this.nativeWatcherId === null) return;
            const id = this.nativeWatcherId;
            this.nativeWatcherId = null;
            this.state.nativeWatcherActive = false;
            try {
                await BackgroundGeolocation.removeWatcher({ id });
            } catch (_) {}
            this.broadcast();
        },

        async stopAllTracking() {
            await this.stopNativeBackgroundWatcher();
        },

        async requestNativeBackgroundLocation() {
            if (!hasHsmNativePlugin()) {
                return this.openNativeLocationSettings();
            }
            try {
                const st = await HsmNativeTracker.requestBackgroundLocation();
                this.applyNativeStatus(st);
            } catch (_) {}
        },

        async requestIgnoreBatteryOptimization() {
            if (!hasHsmNativePlugin()) return;
            try {
                const st = await HsmNativeTracker.requestIgnoreBatteryOptimization();
                this.applyNativeStatus(st);
            } catch (_) {}
        },

        async flushNativeNow() {
            if (hasHsmNativePlugin()) {
                try {
                    const st = await HsmNativeTracker.flushNow();
                    this.applyNativeStatus(st);
                } catch (_) {}
            }
            await this.flushQueue();
        },

        async openNativeLocationSettings() {
            if (!isNativeAndroidPlatform()) return;
            try {
                if (hasHsmNativePlugin()) {
                    await HsmNativeTracker.openAppSettings();
                } else {
                    await BackgroundGeolocation.openSettings();
                }
            } catch (_) {}
        },

        startGeolocationWatch() {
            if (isNativeAndroidPlatform()) {
                this.syncNativeWatcherSession();
                return;
            }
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
            if (isNativeAndroidPlatform()) {
                this.syncNativeWatcherSession();
                return;
            }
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

            await this.maybeQueueBreadcrumbPing(lat, lng, acc, fixTs);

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

        async maybeQueueBreadcrumbPing(lat, lng, acc, fixTs) {
            const last = this.lastBreadcrumbFix;
            const elapsedMs = last ? fixTs - last.ts : Infinity;
            const movedMeters = last ? haversineMeters(last.lat, last.lng, lat, lng) : Infinity;

            // Simpan titik jalan secara adaptif setiap ~18 detik atau saat berpindah >= 45m agar rute mengikuti tikungan jalan.
            if (elapsedMs < 18000 && movedMeters < 45) {
                return;
            }

            this.lastBreadcrumbFix = { lat, lng, ts: fixTs };
            await idbPut(PINGS_STORE, {
                latitude: lat,
                longitude: lng,
                accuracy: Math.round(acc),
                recorded_at: new Date(fixTs).toISOString(),
                is_offline_queued: !navigator.onLine,
            });
            await this.refreshPendingCount();

            if (navigator.onLine && !this.syncing && (isNativeAndroidPlatform() || fixTs - this.lastPingFlushTs >= 20000)) {
                this.lastPingFlushTs = fixTs;
                await this.flushQueue();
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
            const [events, pings] = await Promise.all([
                idbGetAll(QUEUE_STORE),
                idbGetAll(PINGS_STORE),
            ]);
            this.state.pendingQueueCount = events.length + pings.length;
            this.broadcast();
        },

        async flushQueue() {
            if (this.syncing || !navigator.onLine) return;
            const [items, allPings] = await Promise.all([
                idbGetAll(QUEUE_STORE),
                idbGetAll(PINGS_STORE),
            ]);
            const pingsChunk = allPings.slice(0, 200);
            if (items.length === 0 && pingsChunk.length === 0) return;

            this.syncing = true;
            this.state.syncing = true;
            this.broadcast();

            let hasMorePings = allPings.length > pingsChunk.length;

            try {
                const payload = { events: items };
                if (pingsChunk.length > 0) {
                    payload.pings = pingsChunk.map((p) => ({
                        latitude: p.latitude,
                        longitude: p.longitude,
                        accuracy: p.accuracy,
                        recorded_at: p.recorded_at,
                        is_offline_queued: Boolean(p.is_offline_queued),
                    }));
                }

                const res = await fetch('/pwa/geofence/sync', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': this.csrfToken(),
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify(payload),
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
                    if (pingsChunk.length > 0) {
                        await idbDeleteMany(PINGS_STORE, pingsChunk.map((p) => p.id).filter((id) => id !== undefined));
                    }
                } else {
                    hasMorePings = false;
                }
            } catch (_) {
                // Tetap tersimpan aman di IndexedDB dan akan dikirim ulang otomatis saat sinyal kembali.
                hasMorePings = false;
            } finally {
                this.syncing = false;
                this.state.syncing = false;
                await this.refreshPendingCount();
                if (hasMorePings && navigator.onLine) {
                    this.flushQueue();
                }
            }
        },
    };

    return tracker;
}
