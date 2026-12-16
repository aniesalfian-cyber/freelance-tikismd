<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AutoGeofenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NativeLocationController extends Controller
{
    /**
     * Endpoint khusus sinkronisasi GPS latar belakang dari Android APK Foreground Service.
     * Menggunakan Bearer native_sync_token agar tetap berjalan saat layar HP mati atau cookie sesi kedaluwarsa.
     */
    public function sync(Request $request, AutoGeofenceService $geofence): JsonResponse
    {
        $token = $request->bearerToken() ?: (string) $request->input('sync_token', '');
        $user = User::findByNativeSyncToken($token);

        if (! $user) {
            return response()->json([
                'ok' => false,
                'message' => 'Token sinkronisasi tidak valid atau akun nonaktif.',
            ], 401);
        }

        $data = $request->validate([
            'pings' => ['required', 'array', 'min:1', 'max:200'],
            'pings.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'pings.*.longitude' => ['required', 'numeric', 'between:-180,180'],
            'pings.*.accuracy' => ['nullable', 'numeric', 'min:0'],
            'pings.*.recorded_at' => ['nullable', 'string'],
            'pings.*.is_offline_queued' => ['nullable', 'boolean'],
        ]);

        $summary = $geofence->evaluateNativePingStream($user, $data['pings']);

        return response()->json([
            'ok' => true,
            'summary' => $summary,
        ]);
    }
}
