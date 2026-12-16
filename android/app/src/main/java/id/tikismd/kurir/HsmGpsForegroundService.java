package id.tikismd.kurir;

import android.Manifest;
import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.Service;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.content.pm.ServiceInfo;
import android.location.Location;
import android.net.ConnectivityManager;
import android.net.NetworkCapabilities;
import android.os.Build;
import android.os.IBinder;
import android.os.Looper;
import android.util.Log;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;
import androidx.core.app.NotificationCompat;
import androidx.core.content.ContextCompat;
import androidx.localbroadcastmanager.content.LocalBroadcastManager;

import com.google.android.gms.location.FusedLocationProviderClient;
import com.google.android.gms.location.LocationCallback;
import com.google.android.gms.location.LocationRequest;
import com.google.android.gms.location.LocationResult;
import com.google.android.gms.location.LocationServices;
import com.google.android.gms.location.Priority;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.BufferedReader;
import java.io.InputStreamReader;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.text.SimpleDateFormat;
import java.util.Date;
import java.util.Locale;
import java.util.TimeZone;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.atomic.AtomicBoolean;

/**
 * Foreground Service mandiri untuk merekam GPS kurir PT. HSM dan mengirimkannya langsung
 * ke endpoint HTTPS /api/native/location-sync meskipun layar HP mati atau aplikasi di-minimize.
 */
public class HsmGpsForegroundService extends Service {
    public static final String TAG = "HsmGpsService";
    public static final String PREFS_NAME = "hsm_native_tracker_prefs";
    public static final String KEY_ENABLED = "tracking_enabled";
    public static final String KEY_API_URL = "api_url";
    public static final String KEY_TOKEN = "sync_token";
    public static final String KEY_QUEUE = "pending_pings_json";
    public static final String KEY_LAST_SYNC_AT = "last_sync_at";
    public static final String KEY_LAST_ACCURACY = "last_accuracy";
    public static final String KEY_MOCK_DETECTED = "mock_detected";

    public static final String ACTION_START = "id.tikismd.kurir.ACTION_START_TRACKING";
    public static final String ACTION_STOP = "id.tikismd.kurir.ACTION_STOP_TRACKING";
    public static final String ACTION_FLUSH = "id.tikismd.kurir.ACTION_FLUSH_QUEUE";
    public static final String BROADCAST_LOCATION = "id.tikismd.kurir.BROADCAST_LOCATION";

    private static final String CHANNEL_ID = "hsm_kurir_gps_tracking_v1";
    private static final int NOTIFICATION_ID = 28355;
    private static final int MAX_QUEUE_SIZE = 1000;
    private static final int MAX_BATCH_SIZE = 100;
    private static final double MAX_ACCEPTED_ACCURACY = 120.0;

    private static volatile boolean running = false;

    private FusedLocationProviderClient fusedClient;
    private LocationCallback locationCallback;
    private final ExecutorService syncExecutor = Executors.newSingleThreadExecutor();
    private final AtomicBoolean syncing = new AtomicBoolean(false);
    private final Object queueLock = new Object();

    private double lastQueuedLat = 0;
    private double lastQueuedLng = 0;
    private long lastQueuedAtMs = 0;

    public static boolean isRunning() {
        return running;
    }

    @Override
    public void onCreate() {
        super.onCreate();
        ensureNotificationChannel();
        fusedClient = LocationServices.getFusedLocationProviderClient(this);
        locationCallback = new LocationCallback() {
            @Override
            public void onLocationResult(@NonNull LocationResult result) {
                Location loc = result.getLastLocation();
                if (loc != null) {
                    handleNativeLocation(loc);
                }
            }
        };
    }

    @Override
    public int onStartCommand(Intent intent, int flags, int startId) {
        String action = intent != null ? intent.getAction() : null;

        if (ACTION_STOP.equals(action)) {
            stopTrackingAndSelf();
            return START_NOT_STICKY;
        }

        SharedPreferences prefs = getSharedPreferences(PREFS_NAME, MODE_PRIVATE);
        boolean enabled = prefs.getBoolean(KEY_ENABLED, false);
        String token = prefs.getString(KEY_TOKEN, "");

        if (!enabled || token == null || token.trim().isEmpty()) {
            stopTrackingAndSelf();
            return START_NOT_STICKY;
        }

        if (!hasLocationPermission()) {
            Log.w(TAG, "Location permission missing; delaying foreground promotion.");
            stopSelf();
            running = false;
            return START_NOT_STICKY;
        }

        promoteToForeground();
        startLocationUpdates();
        running = true;

        if (ACTION_FLUSH.equals(action)) {
            flushPendingQueueAsync();
        }

        return START_STICKY;
    }

    @Nullable
    @Override
    public IBinder onBind(Intent intent) {
        return null;
    }

    @Override
    public void onDestroy() {
        running = false;
        if (fusedClient != null && locationCallback != null) {
            try {
                fusedClient.removeLocationUpdates(locationCallback);
            } catch (Exception ignored) {}
        }
        syncExecutor.shutdownNow();
        super.onDestroy();
    }

    private boolean hasLocationPermission() {
        int fine = ContextCompat.checkSelfPermission(this, Manifest.permission.ACCESS_FINE_LOCATION);
        int coarse = ContextCompat.checkSelfPermission(this, Manifest.permission.ACCESS_COARSE_LOCATION);
        return fine == PackageManager.PERMISSION_GRANTED || coarse == PackageManager.PERMISSION_GRANTED;
    }

    private void ensureNotificationChannel() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            NotificationManager nm = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
            if (nm == null) return;
            NotificationChannel existing = nm.getNotificationChannel(CHANNEL_ID);
            if (existing == null) {
                NotificationChannel ch = new NotificationChannel(
                        CHANNEL_ID,
                        "Pelacakan Lokasi Kurir PT. HSM",
                        NotificationManager.IMPORTANCE_LOW
                );
                ch.setDescription("Mencatat rute perjalanan dan check-in/out gerai otomatis selama jam kerja.");
                ch.enableLights(false);
                ch.enableVibration(false);
                ch.setShowBadge(false);
                nm.createNotificationChannel(ch);
            }
        }
    }

    private void promoteToForeground() {
        Intent launchIntent = new Intent(this, MainActivity.class);
        launchIntent.addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP | Intent.FLAG_ACTIVITY_CLEAR_TOP);
        PendingIntent pendingIntent = PendingIntent.getActivity(
                this,
                0,
                launchIntent,
                PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE
        );

        Notification notif = new NotificationCompat.Builder(this, CHANNEL_ID)
                .setContentTitle("D&P PT. HSM - GPS Kurir Aktif")
                .setContentText("Mencatat rute & auto check-in/out gerai otomatis di latar belakang.")
                .setSmallIcon(R.drawable.ic_stat_hsm_gps)
                .setColor(0xFFEA580C)
                .setOngoing(true)
                .setOnlyAlertOnce(true)
                .setPriority(NotificationCompat.PRIORITY_LOW)
                .setContentIntent(pendingIntent)
                .build();

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            startForeground(NOTIFICATION_ID, notif, ServiceInfo.FOREGROUND_SERVICE_TYPE_LOCATION);
        } else {
            startForeground(NOTIFICATION_ID, notif);
        }
    }

    private void startLocationUpdates() {
        if (!hasLocationPermission()) return;

        // Tanpa smallestDisplacement agar posisi diam di gerai (>=45 detik) tetap mengirim tick ke geofencing.
        LocationRequest req = new LocationRequest.Builder(Priority.PRIORITY_HIGH_ACCURACY, 12000L)
                .setMinUpdateIntervalMillis(8000L)
                .setMaxUpdateDelayMillis(15000L)
                .build();

        try {
            fusedClient.removeLocationUpdates(locationCallback);
            fusedClient.requestLocationUpdates(req, locationCallback, Looper.getMainLooper());
        } catch (SecurityException ex) {
            Log.e(TAG, "Failed requesting location updates", ex);
        }
    }

    private void handleNativeLocation(Location loc) {
        boolean isMock = Build.VERSION.SDK_INT >= Build.VERSION_CODES.S
                ? loc.isMock()
                : loc.isFromMockProvider();

        SharedPreferences prefs = getSharedPreferences(PREFS_NAME, MODE_PRIVATE);
        if (isMock) {
            prefs.edit().putBoolean(KEY_MOCK_DETECTED, true).apply();
            emitBroadcast(loc, true, getPendingCount());
            return;
        }
        prefs.edit().putBoolean(KEY_MOCK_DETECTED, false).apply();

        double lat = loc.getLatitude();
        double lng = loc.getLongitude();
        float acc = loc.hasAccuracy() ? loc.getAccuracy() : 999f;
        long timeMs = loc.getTime() > 0 ? loc.getTime() : System.currentTimeMillis();

        if (lat == 0.0 && lng == 0.0) return;

        prefs.edit().putInt(KEY_LAST_ACCURACY, Math.round(acc)).apply();

        if (acc <= 0 || acc > MAX_ACCEPTED_ACCURACY) {
            emitBroadcast(loc, false, getPendingCount());
            return;
        }

        double movedMeters = lastQueuedAtMs > 0
                ? distanceMeters(lastQueuedLat, lastQueuedLng, lat, lng)
                : 9999.0;
        long elapsedMs = lastQueuedAtMs > 0 ? (timeMs - lastQueuedAtMs) : 999999L;

        // Simpan setiap >=12 detik atau jika kurir berpindah >=15 meter.
        if (elapsedMs >= 11000L || movedMeters >= 15.0) {
            lastQueuedLat = lat;
            lastQueuedLng = lng;
            lastQueuedAtMs = timeMs;
            enqueuePing(lat, lng, acc, timeMs);
            flushPendingQueueAsync();
        }

        emitBroadcast(loc, false, getPendingCount());
    }

    private void emitBroadcast(Location loc, boolean isMock, int pendingCount) {
        SharedPreferences prefs = getSharedPreferences(PREFS_NAME, MODE_PRIVATE);
        Intent intent = new Intent(BROADCAST_LOCATION);
        intent.putExtra("latitude", loc.getLatitude());
        intent.putExtra("longitude", loc.getLongitude());
        intent.putExtra("accuracy", loc.hasAccuracy() ? loc.getAccuracy() : 0f);
        intent.putExtra("time", loc.getTime() > 0 ? loc.getTime() : System.currentTimeMillis());
        intent.putExtra("simulated", isMock);
        intent.putExtra("pendingCount", pendingCount);
        intent.putExtra("lastSyncAt", prefs.getString(KEY_LAST_SYNC_AT, ""));
        LocalBroadcastManager.getInstance(getApplicationContext()).sendBroadcast(intent);
    }

    private void enqueuePing(double lat, double lng, float acc, long timeMs) {
        synchronized (queueLock) {
            try {
                SharedPreferences prefs = getSharedPreferences(PREFS_NAME, MODE_PRIVATE);
                String raw = prefs.getString(KEY_QUEUE, "[]");
                JSONArray arr = new JSONArray(raw);

                JSONObject item = new JSONObject();
                item.put("latitude", lat);
                item.put("longitude", lng);
                item.put("accuracy", Math.round(acc * 100.0) / 100.0);
                item.put("recorded_at", toIsoUtc(timeMs));
                item.put("is_offline_queued", !isOnline());
                arr.put(item);

                if (arr.length() > MAX_QUEUE_SIZE) {
                    JSONArray trimmed = new JSONArray();
                    int start = arr.length() - MAX_QUEUE_SIZE;
                    for (int i = start; i < arr.length(); i++) {
                        trimmed.put(arr.get(i));
                    }
                    arr = trimmed;
                }

                prefs.edit().putString(KEY_QUEUE, arr.toString()).apply();
            } catch (Exception e) {
                Log.e(TAG, "Failed enqueueing GPS ping", e);
            }
        }
    }

    private int getPendingCount() {
        synchronized (queueLock) {
            try {
                SharedPreferences prefs = getSharedPreferences(PREFS_NAME, MODE_PRIVATE);
                JSONArray arr = new JSONArray(prefs.getString(KEY_QUEUE, "[]"));
                return arr.length();
            } catch (Exception e) {
                return 0;
            }
        }
    }

    private void flushPendingQueueAsync() {
        if (!isOnline() || !syncing.compareAndSet(false, true)) {
            return;
        }

        syncExecutor.execute(() -> {
            try {
                while (true) {
                    SharedPreferences prefs = getSharedPreferences(PREFS_NAME, MODE_PRIVATE);
                    String apiUrl = prefs.getString(KEY_API_URL, "");
                    String token = prefs.getString(KEY_TOKEN, "");
                    if (apiUrl == null || apiUrl.isEmpty() || token == null || token.isEmpty()) {
                        break;
                    }

                    JSONArray fullQueue;
                    JSONArray batch = new JSONArray();
                    synchronized (queueLock) {
                        fullQueue = new JSONArray(prefs.getString(KEY_QUEUE, "[]"));
                        int count = Math.min(fullQueue.length(), MAX_BATCH_SIZE);
                        if (count == 0) {
                            break;
                        }
                        for (int i = 0; i < count; i++) {
                            batch.put(fullQueue.get(i));
                        }
                    }

                    boolean ok = postBatchToServer(apiUrl, token, batch);
                    if (!ok) {
                        break;
                    }

                    boolean hasRemaining;
                    synchronized (queueLock) {
                        JSONArray latestQueue = new JSONArray(prefs.getString(KEY_QUEUE, "[]"));
                        int sentCount = batch.length();
                        JSONArray remaining = new JSONArray();
                        for (int i = sentCount; i < latestQueue.length(); i++) {
                            remaining.put(latestQueue.get(i));
                        }
                        prefs.edit()
                                .putString(KEY_QUEUE, remaining.toString())
                                .putString(KEY_LAST_SYNC_AT, toLocalClock())
                                .apply();
                        hasRemaining = remaining.length() > 0;
                    }

                    if (!hasRemaining) {
                        break;
                    }
                }
            } catch (Exception e) {
                Log.w(TAG, "Background sync error: " + e.getMessage());
            } finally {
                syncing.set(false);
            }
        });
    }

    private boolean postBatchToServer(String apiUrl, String token, JSONArray pings) {
        HttpURLConnection conn = null;
        try {
            URL url = new URL(apiUrl);
            conn = (HttpURLConnection) url.openConnection();
            conn.setRequestMethod("POST");
            conn.setConnectTimeout(8000);
            conn.setReadTimeout(10000);
            conn.setDoOutput(true);
            conn.setRequestProperty("Content-Type", "application/json; charset=UTF-8");
            conn.setRequestProperty("Accept", "application/json");
            conn.setRequestProperty("Authorization", "Bearer " + token);

            JSONObject body = new JSONObject();
            body.put("pings", pings);

            byte[] bytes = body.toString().getBytes(StandardCharsets.UTF_8);
            try (OutputStream os = conn.getOutputStream()) {
                os.write(bytes);
            }

            int code = conn.getResponseCode();
            if (code >= 200 && code < 300) {
                try (BufferedReader br = new BufferedReader(new InputStreamReader(conn.getInputStream()))) {
                    while (br.readLine() != null) {}
                }
                return true;
            }
            Log.w(TAG, "Sync endpoint returned HTTP " + code);
            return false;
        } catch (Exception e) {
            Log.w(TAG, "HTTP sync failed: " + e.getMessage());
            return false;
        } finally {
            if (conn != null) {
                conn.disconnect();
            }
        }
    }

    private boolean isOnline() {
        try {
            ConnectivityManager cm = (ConnectivityManager) getSystemService(Context.CONNECTIVITY_SERVICE);
            if (cm == null) return false;
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
                android.net.Network nw = cm.getActiveNetwork();
                if (nw == null) return false;
                NetworkCapabilities caps = cm.getNetworkCapabilities(nw);
                return caps != null && caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET);
            }
            android.net.NetworkInfo info = cm.getActiveNetworkInfo();
            return info != null && info.isConnected();
        } catch (Exception e) {
            return true;
        }
    }

    private void stopTrackingAndSelf() {
        running = false;
        if (fusedClient != null && locationCallback != null) {
            try {
                fusedClient.removeLocationUpdates(locationCallback);
            } catch (Exception ignored) {}
        }
        try {
            stopForeground(STOP_FOREGROUND_REMOVE);
        } catch (Exception ignored) {}
        stopSelf();
    }

    private static String toIsoUtc(long epochMs) {
        SimpleDateFormat sdf = new SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ss'Z'", Locale.US);
        sdf.setTimeZone(TimeZone.getTimeZone("UTC"));
        return sdf.format(new Date(epochMs));
    }

    private static String toLocalClock() {
        SimpleDateFormat sdf = new SimpleDateFormat("HH:mm:ss", Locale.getDefault());
        return sdf.format(new Date());
    }

    private static double distanceMeters(double lat1, double lon1, double lat2, double lon2) {
        final double R = 6371000.0;
        double dLat = Math.toRadians(lat2 - lat1);
        double dLon = Math.toRadians(lon2 - lon1);
        double a = Math.sin(dLat / 2) * Math.sin(dLat / 2)
                + Math.cos(Math.toRadians(lat1)) * Math.cos(Math.toRadians(lat2))
                * Math.sin(dLon / 2) * Math.sin(dLon / 2);
        return 2.0 * R * Math.asin(Math.min(1.0, Math.sqrt(a)));
    }
}
