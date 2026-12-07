<?php

namespace App\Http\Controllers\Pwa;

use App\Http\Controllers\Controller;
use App\Services\AutoGeofenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GeofenceSyncController extends Controller
{
    public function config(Request $request, AutoGeofenceService $geofence): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'config' => $geofence->configForCourier($request->user()),
        ]);
    }

    public function sync(Request $request, AutoGeofenceService $geofence): JsonResponse
    {
        $data = $request->validate([
            'events' => ['nullable', 'array', 'max:200'],
            'events.*.client_event_uuid' => ['required_with:events', 'string', 'max:64'],
            'events.*.event_type' => ['required_with:events', 'string', 'in:AUTO_CHECKOUT_OFFICE,AUTO_CHECKIN_LOCATION,AUTO_CHECKOUT_LOCATION'],
            'events.*.outlet_id' => ['nullable', 'integer'],
            'events.*.latitude' => ['required_with:events', 'numeric', 'between:-90,90'],
            'events.*.longitude' => ['required_with:events', 'numeric', 'between:-180,180'],
            'events.*.accuracy' => ['nullable', 'numeric', 'min:0'],
            'events.*.recorded_at' => ['nullable', 'string'],
            'events.*.dwell_seconds' => ['nullable', 'integer', 'min:0'],
            'events.*.is_offline_queued' => ['nullable', 'boolean'],
            'pings' => ['nullable', 'array', 'max:200'],
            'pings.*.latitude' => ['required_with:pings', 'numeric', 'between:-90,90'],
            'pings.*.longitude' => ['required_with:pings', 'numeric', 'between:-180,180'],
            'pings.*.accuracy' => ['nullable', 'numeric', 'min:0'],
            'pings.*.recorded_at' => ['nullable', 'string'],
            'pings.*.is_offline_queued' => ['nullable', 'boolean'],
        ]);

        $user = $request->user();
        $pingSummary = null;

        if (! empty($data['pings'])) {
            $pingSummary = $geofence->evaluatePingStream($user, $data['pings']);
        }

        $syncResult = $geofence->syncClientEvents($user, $data['events'] ?? []);

        return response()->json([
            'ok' => true,
            'sync' => $syncResult,
            'ping_evaluation' => $pingSummary,
        ]);
    }
}
