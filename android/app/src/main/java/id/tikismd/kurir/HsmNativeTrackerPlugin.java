package id.tikismd.kurir;

import android.Manifest;
import android.annotation.SuppressLint;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.content.IntentFilter;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.net.Uri;
import android.os.Build;
import android.os.PowerManager;
import android.provider.Settings;

import androidx.core.content.ContextCompat;
import androidx.localbroadcastmanager.content.LocalBroadcastManager;

import com.getcapacitor.JSObject;
import com.getcapacitor.PermissionState;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;
import com.getcapacitor.annotation.Permission;
import com.getcapacitor.annotation.PermissionCallback;

import org.json.JSONArray;

@CapacitorPlugin(
        name = "HsmNativeTracker",
        permissions = {
                @Permission(
                        strings = {
                                Manifest.permission.ACCESS_COARSE_LOCATION,
                                Manifest.permission.ACCESS_FINE_LOCATION
                        },
                        alias = "location"
                ),
                @Permission(
                        strings = {
                                Manifest.permission.POST_NOTIFICATIONS
                        },
                        alias = "notifications"
                )
        }
)
public class HsmNativeTrackerPlugin extends Plugin {
    private BroadcastReceiver locationReceiver;

    @Override
    public void load() {
        super.load();
        locationReceiver = new BroadcastReceiver() {
            @Override
            public void onReceive(Context context, Intent intent) {
                JSObject payload = new JSObject();
                payload.put("latitude", intent.getDoubleExtra("latitude", 0));
                payload.put("longitude", intent.getDoubleExtra("longitude", 0));
                payload.put("accuracy", intent.getFloatExtra("accuracy", 0f));
                payload.put("time", intent.getLongExtra("time", System.currentTimeMillis()));
                payload.put("simulated", intent.getBooleanExtra("simulated", false));
                payload.put("pendingCount", intent.getIntExtra("pendingCount", 0));
                payload.put("lastSyncAt", intent.getStringExtra("lastSyncAt"));
                notifyListeners("locationUpdate", payload);
            }
        };
        LocalBroadcastManager.getInstance(getContext()).registerReceiver(
                locationReceiver,
                new IntentFilter(HsmGpsForegroundService.BROADCAST_LOCATION)
        );
    }

    @Override
    protected void handleOnDestroy() {
        if (locationReceiver != null) {
            try {
                LocalBroadcastManager.getInstance(getContext()).unregisterReceiver(locationReceiver);
            } catch (Exception ignored) {}
        }
        super.handleOnDestroy();
    }

    @PluginMethod
    public void configureAndStart(PluginCall call) {
        String apiUrl = call.getString("apiUrl", "");
        String syncToken = call.getString("syncToken", "");
        boolean active = call.getBoolean("active", true);

        SharedPreferences prefs = getContext().getSharedPreferences(HsmGpsForegroundService.PREFS_NAME, Context.MODE_PRIVATE);
        SharedPreferences.Editor editor = prefs.edit()
                .putBoolean(HsmGpsForegroundService.KEY_ENABLED, active);

        if (apiUrl != null && !apiUrl.isEmpty()) {
            editor.putString(HsmGpsForegroundService.KEY_API_URL, apiUrl);
        }
        if (syncToken != null && !syncToken.isEmpty()) {
            editor.putString(HsmGpsForegroundService.KEY_TOKEN, syncToken);
        }
        editor.apply();

        if (!active || syncToken == null || syncToken.isEmpty()) {
            stopServiceInternal();
            call.resolve(buildStatusObject());
            return;
        }

        if (!hasFineOrCoarsePermission()) {
            requestPermissionForAlias("location", call, "onLocationPermissionResult");
            return;
        }

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU && !hasNotificationPermission()) {
            requestPermissionForAlias("notifications", call, "onNotificationPermissionResult");
            return;
        }

        startServiceInternal(false);
        call.resolve(buildStatusObject());
    }

    @PermissionCallback
    private void onLocationPermissionResult(PluginCall call) {
        if (hasFineOrCoarsePermission()) {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU && !hasNotificationPermission()) {
                requestPermissionForAlias("notifications", call, "onNotificationPermissionResult");
                return;
            }
            startServiceInternal(false);
        }
        call.resolve(buildStatusObject());
    }

    @PermissionCallback
    private void onNotificationPermissionResult(PluginCall call) {
        if (hasFineOrCoarsePermission()) {
            startServiceInternal(false);
        }
        call.resolve(buildStatusObject());
    }

    @PluginMethod
    public void stop(PluginCall call) {
        SharedPreferences prefs = getContext().getSharedPreferences(HsmGpsForegroundService.PREFS_NAME, Context.MODE_PRIVATE);
        prefs.edit().putBoolean(HsmGpsForegroundService.KEY_ENABLED, false).apply();
        stopServiceInternal();
        call.resolve(buildStatusObject());
    }

    @PluginMethod
    public void flushNow(PluginCall call) {
        if (hasFineOrCoarsePermission()) {
            startServiceInternal(true);
        }
        call.resolve(buildStatusObject());
    }

    @PluginMethod
    public void getStatus(PluginCall call) {
        call.resolve(buildStatusObject());
    }

    @PluginMethod
    public void requestBackgroundLocation(PluginCall call) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            if (!hasFineOrCoarsePermission()) {
                requestPermissionForAlias("location", call, "onLocationPermissionResult");
                return;
            }
            if (!hasBackgroundLocationPermission()) {
                // Android 11+ mewajibkan pengguna memilih "Izinkan sepanjang waktu" di pengaturan aplikasi.
                openAppSettingsInternal();
            }
        }
        call.resolve(buildStatusObject());
    }

    @SuppressLint("BatteryLife")
    @PluginMethod
    public void requestIgnoreBatteryOptimization(PluginCall call) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M && !isIgnoringBatteryOptimizations()) {
            try {
                Intent intent = new Intent(Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS);
                intent.setData(Uri.parse("package:" + getContext().getPackageName()));
                getActivity().startActivity(intent);
            } catch (Exception ex) {
                openAppSettingsInternal();
            }
        }
        call.resolve(buildStatusObject());
    }

    @PluginMethod
    public void openAppSettings(PluginCall call) {
        openAppSettingsInternal();
        call.resolve(buildStatusObject());
    }

    private void openAppSettingsInternal() {
        Intent intent = new Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS);
        intent.setData(Uri.fromParts("package", getContext().getPackageName(), null));
        getActivity().startActivity(intent);
    }

    private void startServiceInternal(boolean triggerFlush) {
        Intent serviceIntent = new Intent(getContext(), HsmGpsForegroundService.class);
        serviceIntent.setAction(triggerFlush ? HsmGpsForegroundService.ACTION_FLUSH : HsmGpsForegroundService.ACTION_START);
        ContextCompat.startForegroundService(getContext(), serviceIntent);
    }

    private void stopServiceInternal() {
        Intent serviceIntent = new Intent(getContext(), HsmGpsForegroundService.class);
        serviceIntent.setAction(HsmGpsForegroundService.ACTION_STOP);
        try {
            getContext().startService(serviceIntent);
        } catch (Exception ignored) {}
    }

    private boolean hasFineOrCoarsePermission() {
        int fine = ContextCompat.checkSelfPermission(getContext(), Manifest.permission.ACCESS_FINE_LOCATION);
        int coarse = ContextCompat.checkSelfPermission(getContext(), Manifest.permission.ACCESS_COARSE_LOCATION);
        return fine == PackageManager.PERMISSION_GRANTED || coarse == PackageManager.PERMISSION_GRANTED;
    }

    private boolean hasBackgroundLocationPermission() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.Q) return true;
        return ContextCompat.checkSelfPermission(getContext(), Manifest.permission.ACCESS_BACKGROUND_LOCATION)
                == PackageManager.PERMISSION_GRANTED;
    }

    private boolean hasNotificationPermission() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) return true;
        return ContextCompat.checkSelfPermission(getContext(), Manifest.permission.POST_NOTIFICATIONS)
                == PackageManager.PERMISSION_GRANTED;
    }

    private boolean isIgnoringBatteryOptimizations() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.M) return true;
        PowerManager pm = (PowerManager) getContext().getSystemService(Context.POWER_SERVICE);
        return pm != null && pm.isIgnoringBatteryOptimizations(getContext().getPackageName());
    }

    private JSObject buildStatusObject() {
        SharedPreferences prefs = getContext().getSharedPreferences(HsmGpsForegroundService.PREFS_NAME, Context.MODE_PRIVATE);
        int pendingCount = 0;
        try {
            JSONArray arr = new JSONArray(prefs.getString(HsmGpsForegroundService.KEY_QUEUE, "[]"));
            pendingCount = arr.length();
        } catch (Exception ignored) {}

        JSObject res = new JSObject();
        res.put("hasFineLocation", hasFineOrCoarsePermission());
        res.put("hasBackgroundLocation", hasBackgroundLocationPermission());
        res.put("hasNotificationPermission", hasNotificationPermission());
        res.put("batteryOptimizationIgnored", isIgnoringBatteryOptimizations());
        res.put("serviceRunning", HsmGpsForegroundService.isRunning());
        res.put("pendingCount", pendingCount);
        res.put("lastSyncAt", prefs.getString(HsmGpsForegroundService.KEY_LAST_SYNC_AT, ""));
        res.put("lastAccuracy", prefs.getInt(HsmGpsForegroundService.KEY_LAST_ACCURACY, 0));
        res.put("mockGpsDetected", prefs.getBoolean(HsmGpsForegroundService.KEY_MOCK_DETECTED, false));
        return res;
    }
}
