<?php

namespace App\Services;

use App\Models\CourierLocationLog;
use App\Models\DailyShiftReport;
use App\Models\GeofenceEvent;
use App\Models\Outlet;
use App\Models\TaskAssignment;
use App\Models\User;
use App\Support\ActivityLogger;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AutoGeofenceService
{
    public function __construct(
        protected GeofencingService $geo,
        protected AttendanceService $attendance,
        protected ?RoadRoutingService $roadRouting = null,
    ) {}

    protected function roadRouter(): RoadRoutingService
    {
        return $this->roadRouting ??= app(RoadRoutingService::class);
    }

    /**
     * Kembalikan konfigurasi geofence aktif hari ini untuk kurir (Kantor Utama + titik tugas hari berjalan).
     */
    public function configForCourier(User $user, Carbon|string|null $date = null): array
    {
        $workDate = $date ? Carbon::parse($date)->toDateString() : today()->toDateString();
        $todayAtt = $this->attendance->today($user);

        $tasks = TaskAssignment::query()
            ->with('outlet:id,name,code,type,latitude,longitude,radius_meters,is_main_office')
            ->where('user_id', $user->id)
            ->whereDate('assigned_date', $workDate)
            ->notCancelled()
            ->orderBy('scheduled_start_time')
            ->get();

        $hasUnreportedTasks = $tasks->contains(fn (TaskAssignment $t) => ! $t->isReported());
        $isWorkingSession = ($todayAtt !== null && $todayAtt->check_out_at === null) || $hasUnreportedTasks;

        $office = Outlet::mainOffice();
        $targetOutlets = $tasks->pluck('outlet')->filter()->unique('id')->values();

        // Sertakan seluruh gerai/corporate aktif bagi kurir agar kunjungan tugas dadakan maupun mode APK latar belakang tertangkap.
        if ($isWorkingSession || ($user->isFreelancer() && $user->is_active)) {
            $allBranches = Outlet::active()->branches()->get(['id', 'name', 'code', 'type', 'latitude', 'longitude', 'radius_meters', 'is_main_office']);
            $targetOutlets = $targetOutlets->concat($allBranches)->unique('id')->values();
        }

        $todayStatus = $this->attendance->todayStatus($user);
        $isOnLeave = $todayStatus !== null && $todayStatus->isNonWorkingLeave();

        $todayEvents = GeofenceEvent::query()
            ->with('outlet:id,name,code,type,is_main_office')
            ->where('user_id', $user->id)
            ->whereDate('work_date', $workDate)
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->get();

        return [
            'work_date' => $workDate,
            'is_working_session' => $isWorkingSession,
            'is_on_leave' => $isOnLeave,
            'has_checked_in_hsm' => $todayAtt !== null && $todayAtt->hasCheckedIn(),
            'native_sync_token' => ($user->isFreelancer() && $user->is_active) ? $user->ensureNativeSyncToken() : null,
            'native_sync_url' => url('/api/native/location-sync'),
            'dwell_threshold_seconds' => $this->geo->dwellThresholdSeconds(),
            'exit_buffer_meters' => $this->geo->exitBufferMeters(),
            'max_gps_accuracy_meters' => $this->geo->maxAccuracyMeters(),
            'office' => $office ? [
                'id' => $office->id,
                'name' => $office->name,
                'code' => $office->code,
                'lat' => (float) $office->latitude,
                'lng' => (float) $office->longitude,
                'radius' => (int) $office->radius_meters,
            ] : null,
            'office_checked_out' => $todayEvents->contains('event_type', GeofenceEvent::TYPE_OFFICE_CHECKOUT),
            'locations' => $targetOutlets->reject(fn (Outlet $o) => $o->is_main_office)->values()->map(fn (Outlet $o) => [
                'id' => $o->id,
                'name' => $o->name,
                'code' => $o->code,
                'type' => $o->type ?? Outlet::TYPE_GERAI,
                'lat' => (float) $o->latitude,
                'lng' => (float) $o->longitude,
                'radius' => (int) $o->radius_meters,
                'assigned_task_ids' => $tasks->where('outlet_id', $o->id)->pluck('id')->values()->all(),
            ])->all(),
            'timeline' => $this->formatTimeline($todayEvents),
        ];
    }

    /**
     * Sinkronisasi batch event geofence dari klien (online maupun antrean offline) secara idempoten.
     *
     * @param  array<int, array<string, mixed>>  $events
     */
    public function syncClientEvents(User $user, array $events): array
    {
        $accepted = 0;
        $duplicates = 0;
        $rejected = [];
        $processedIds = [];

        // Urutkan kronologis berdasarkan timestamp asli perangkat agar pasangan check-in/out berurutan.
        usort($events, function (array $a, array $b) {
            return strcmp((string) ($a['recorded_at'] ?? ''), (string) ($b['recorded_at'] ?? ''));
        });

        foreach ($events as $idx => $item) {
            $uuid = trim((string) ($item['client_event_uuid'] ?? ''));
            if ($uuid === '') {
                $uuid = (string) Str::uuid();
            }

            if (GeofenceEvent::where('client_event_uuid', $uuid)->exists()) {
                $duplicates++;
                $processedIds[] = $uuid;
                continue;
            }

            $lat = isset($item['latitude']) ? (float) $item['latitude'] : null;
            $lng = isset($item['longitude']) ? (float) $item['longitude'] : null;
            $acc = isset($item['accuracy']) ? (float) $item['accuracy'] : null;

            if ($lat === null || $lng === null || ($lat == 0.0 && $lng == 0.0)) {
                $rejected[] = ['uuid' => $uuid, 'reason' => 'invalid_coordinates'];
                continue;
            }

            [$accOk, ] = $this->geo->validateHardwareAccuracy($acc);
            if (! $accOk) {
                $rejected[] = ['uuid' => $uuid, 'reason' => 'poor_accuracy'];
                continue;
            }

            $recordedAt = ! empty($item['recorded_at'])
                ? Carbon::parse($item['recorded_at'])->setTimezone(config('app.timezone'))
                : now();
            $workDate = $recordedAt->toDateString();

            if (! $this->hasActiveWorkContext($user, $workDate)) {
                $rejected[] = ['uuid' => $uuid, 'reason' => 'inactive_work_session'];
                continue;
            }

            $eventType = (string) ($item['event_type'] ?? '');
            $isOffline = (bool) ($item['is_offline_queued'] ?? ($recordedAt->diffInSeconds(now()) > 45));

            $this->recordLocationBreadcrumb($user, $lat, $lng, $acc, $recordedAt, $isOffline ? 'geofence_offline' : 'geofence');

            if ($eventType === GeofenceEvent::TYPE_OFFICE_CHECKOUT) {
                $res = $this->recordOfficeCheckout($user, $uuid, $lat, $lng, $acc, $recordedAt, $isOffline);
            } elseif ($eventType === GeofenceEvent::TYPE_LOCATION_CHECKIN) {
                $outletId = (int) ($item['outlet_id'] ?? 0);
                $dwellSeconds = isset($item['dwell_seconds']) ? (int) $item['dwell_seconds'] : 0;
                $res = $this->recordLocationCheckin($user, $uuid, $outletId, $lat, $lng, $acc, $recordedAt, $dwellSeconds, $isOffline);
            } elseif ($eventType === GeofenceEvent::TYPE_LOCATION_CHECKOUT) {
                $outletId = (int) ($item['outlet_id'] ?? 0);
                $res = $this->recordLocationCheckout($user, $uuid, $outletId, $lat, $lng, $acc, $recordedAt, $isOffline);
            } else {
                $rejected[] = ['uuid' => $uuid, 'reason' => 'unknown_event_type'];
                continue;
            }

            if ($res['saved']) {
                $accepted++;
                $processedIds[] = $uuid;
            } elseif (($res['reason'] ?? '') === 'already_recorded') {
                $duplicates++;
                $processedIds[] = $uuid;
            } else {
                $rejected[] = ['uuid' => $uuid, 'reason' => $res['reason'] ?? 'validation_failed'];
            }

            if (! $user->last_location_at || $recordedAt->gte($user->last_location_at)) {
                $user->recordLiveLocation($lat, $lng, $acc);
            }
        }

        $todayEvents = GeofenceEvent::query()
            ->with('outlet:id,name,code,type,is_main_office')
            ->where('user_id', $user->id)
            ->whereDate('work_date', today())
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->get();

        return [
            'accepted' => $accepted,
            'duplicates' => $duplicates,
            'rejected' => $rejected,
            'acked_uuids' => $processedIds,
            'timeline' => $this->formatTimeline($todayEvents),
        ];
    }

    /**
     * Evaluasi urutan titik GPS dari Background Foreground Service APK Android.
     * Tetap melacak pergerakan kurir aktif (kecuali status Cuti/Sakit/Izin) meskipun belum ada import tugas Excel atau presensi HSM.
     *
     * @param  array<int, array{latitude: float|int, longitude: float|int, accuracy?: float|int|null, recorded_at?: string|null, is_offline_queued?: bool}>  $pings
     */
    public function evaluateNativePingStream(User $user, array $pings): array
    {
        return $this->evaluatePingStream($user, $pings, requireWorkContext: false);
    }

    /**
     * Evaluasi urutan titik GPS mentah (stream/ping) untuk mendeteksi keluar kantor, dwell masuk gerai, dan keluar gerai.
     * Digunakan baik oleh simulasi QA maupun fallback heartbeat perangkat.
     *
     * @param  array<int, array{latitude: float|int, longitude: float|int, accuracy?: float|int|null, recorded_at?: string|null, is_offline_queued?: bool}>  $pings
     */
    public function evaluatePingStream(User $user, array $pings, bool $requireWorkContext = true): array
    {
        $generatedEvents = [];
        $skippedReasons = [];
        $dwellThreshold = $this->geo->dwellThresholdSeconds();
        $exitBuffer = $this->geo->exitBufferMeters();

        usort($pings, fn (array $a, array $b) => strcmp((string) ($a['recorded_at'] ?? ''), (string) ($b['recorded_at'] ?? '')));

        $office = Outlet::mainOffice();
        $branches = Outlet::active()->branches()->get();
        $nativeMode = ! $requireWorkContext;
        $maxAcc = $nativeMode ? max(80.0, $this->geo->maxAccuracyMeters()) : $this->geo->maxAccuracyMeters();

        foreach ($pings as $ping) {
            $lat = (float) ($ping['latitude'] ?? 0);
            $lng = (float) ($ping['longitude'] ?? 0);
            $acc = isset($ping['accuracy']) ? (float) $ping['accuracy'] : null;

            if ($lat == 0.0 && $lng == 0.0) {
                $skippedReasons[] = 'invalid_coordinates';
                continue;
            }

            if ($acc === null || $acc <= 0 || $acc > $maxAcc) {
                $skippedReasons[] = 'poor_accuracy';
                continue;
            }

            $recordedAt = ! empty($ping['recorded_at'])
                ? Carbon::parse($ping['recorded_at'])->setTimezone(config('app.timezone'))
                : now();
            $workDate = $recordedAt->toDateString();

            if ($requireWorkContext) {
                if (! $this->hasActiveWorkContext($user, $workDate)) {
                    $skippedReasons[] = 'inactive_work_session';
                    continue;
                }
            } elseif (! $user->isFreelancer() || ! $user->is_active || $this->isOnLeaveOnDate($user, $workDate)) {
                $skippedReasons[] = 'inactive_work_session';
                continue;
            }

            $isOffline = (bool) ($ping['is_offline_queued'] ?? false);
            if (! $user->last_location_at || $recordedAt->gte($user->last_location_at)) {
                $user->recordLiveLocation($lat, $lng, $acc);
            }
            $source = $nativeMode
                ? ($isOffline ? 'native_offline' : 'native_bg')
                : ($isOffline ? 'ping_offline' : 'ping');
            $this->recordLocationBreadcrumb($user, $lat, $lng, $acc, $recordedAt, $source);

            // 1. Cek Auto Check-Out Kantor Utama (tepat 1 kali per hari kerja).
            if ($office && $this->geo->isOutsideRadiusWithBuffer($lat, $lng, $office->latitude, $office->longitude, $office->radius_meters, $exitBuffer)) {
                $uuid = 'ping-off-'.$user->id.'-'.$workDate;
                $res = $this->recordOfficeCheckout($user, $uuid, $lat, $lng, $acc, $recordedAt, $isOffline);
                if ($res['saved'] && isset($res['event'])) {
                    $generatedEvents[] = $res['event'];
                }
            }

            // 2. Evaluasi setiap Gerai / Corporate aktif terhadap Dwell Threshold & Exit Buffer.
            foreach ($branches as $branch) {
                $dist = $this->geo->calculateDistance($lat, $lng, $branch->latitude, $branch->longitude);
                $stateKey = "geo_dwell:{$user->id}:{$branch->id}:{$workDate}";
                $openCheckin = $this->findOpenLocationCheckin($user->id, $branch->id, $workDate);

                if ($dist <= $branch->radius_meters) {
                    if ($openCheckin) {
                        continue;
                    }

                    $firstEnteredTs = Cache::get($stateKey);
                    if ($firstEnteredTs === null) {
                        Cache::put($stateKey, $recordedAt->getTimestamp(), 43200);
                        continue;
                    }

                    $dwellSec = max(0, $recordedAt->getTimestamp() - (int) $firstEnteredTs);
                    if ($dwellSec >= $dwellThreshold) {
                        $checkinTime = Carbon::createFromTimestamp((int) $firstEnteredTs, config('app.timezone'));
                        $uuid = 'ping-in-'.$user->id.'-'.$branch->id.'-'.((int) $firstEnteredTs);
                        $res = $this->recordLocationCheckin(
                            $user,
                            $uuid,
                            $branch->id,
                            $lat,
                            $lng,
                            $acc,
                            $checkinTime,
                            $dwellSec,
                            $isOffline
                        );
                        Cache::forget($stateKey);
                        if ($res['saved'] && isset($res['event'])) {
                            $generatedEvents[] = $res['event'];
                        }
                    }
                } elseif ($dist > ($branch->radius_meters + $exitBuffer)) {
                    // Jika belum mencapai dwell threshold tapi sudah keluar radius (melintas cepat), batalkan kandidat!
                    Cache::forget($stateKey);

                    if ($openCheckin && $recordedAt->gte($openCheckin->recorded_at)) {
                        $uuid = 'ping-out-'.$user->id.'-'.$branch->id.'-'.$openCheckin->id;
                        $res = $this->recordLocationCheckout($user, $uuid, $branch->id, $lat, $lng, $acc, $recordedAt, $isOffline);
                        if ($res['saved'] && isset($res['event'])) {
                            $generatedEvents[] = $res['event'];
                        }
                    }
                }
            }
        }

        return [
            'generated_count' => count($generatedEvents),
            'events' => $generatedEvents,
            'skipped_reasons' => $skippedReasons,
        ];
    }

    protected function recordOfficeCheckout(
        User $user,
        string $uuid,
        float $lat,
        float $lng,
        ?float $accuracy,
        Carbon $recordedAt,
        bool $isOffline
    ): array {
        $office = Outlet::mainOffice();
        if (! $office) {
            return ['saved' => false, 'reason' => 'no_main_office'];
        }

        $distance = (int) round($this->geo->calculateDistance($lat, $lng, $office->latitude, $office->longitude));
        $minExitDistance = $office->radius_meters + $this->geo->exitBufferMeters();
        if ($distance <= $minExitDistance) {
            return ['saved' => false, 'reason' => 'still_inside_office_radius'];
        }

        $workDate = $recordedAt->toDateString();

        return DB::transaction(function () use ($user, $office, $uuid, $lat, $lng, $accuracy, $distance, $recordedAt, $workDate, $isOffline) {
            $already = GeofenceEvent::where('user_id', $user->id)
                ->whereDate('work_date', $workDate)
                ->where('event_type', GeofenceEvent::TYPE_OFFICE_CHECKOUT)
                ->lockForUpdate()
                ->first();

            if ($already) {
                return ['saved' => false, 'reason' => 'already_recorded', 'event' => $already];
            }

            $event = GeofenceEvent::create([
                'client_event_uuid' => $uuid,
                'user_id' => $user->id,
                'outlet_id' => $office->id,
                'work_date' => $workDate,
                'event_type' => GeofenceEvent::TYPE_OFFICE_CHECKOUT,
                'recorded_at' => $recordedAt,
                'synced_at' => now(),
                'latitude' => $lat,
                'longitude' => $lng,
                'accuracy_meters' => $accuracy,
                'distance_meters' => $distance,
                'radius_meters_snapshot' => $office->radius_meters,
                'is_offline_queued' => $isOffline,
            ]);

            DailyShiftReport::where('user_id', $user->id)
                ->whereDate('report_date', $workDate)
                ->whereNull('auto_office_checkout_at')
                ->update(['auto_office_checkout_at' => $recordedAt]);

            ActivityLogger::log(
                'geofence.office_checkout',
                "Auto check-out kantor tercatat pukul {$recordedAt->format('H:i:s')} WITA (jarak {$distance} m)",
                $event,
                $user->id
            );

            return ['saved' => true, 'event' => $event];
        });
    }

    protected function recordLocationCheckin(
        User $user,
        string $uuid,
        int $outletId,
        float $lat,
        float $lng,
        ?float $accuracy,
        Carbon $recordedAt,
        int $dwellSeconds,
        bool $isOffline
    ): array {
        $outlet = Outlet::find($outletId);
        if (! $outlet || $outlet->is_main_office) {
            return ['saved' => false, 'reason' => 'invalid_target_outlet'];
        }

        $distance = (int) round($this->geo->calculateDistance($lat, $lng, $outlet->latitude, $outlet->longitude));
        if ($distance > $outlet->radius_meters) {
            return ['saved' => false, 'reason' => 'outside_outlet_radius'];
        }

        $minDwell = $this->geo->dwellThresholdSeconds();
        if ($dwellSeconds < $minDwell) {
            return ['saved' => false, 'reason' => 'insufficient_dwell_time'];
        }

        $workDate = $recordedAt->toDateString();

        return DB::transaction(function () use ($user, $outlet, $uuid, $lat, $lng, $accuracy, $distance, $recordedAt, $dwellSeconds, $workDate, $isOffline) {
            User::whereKey($user->id)->lockForUpdate()->first();

            $openCheckin = $this->findOpenLocationCheckin($user->id, $outlet->id, $workDate, lock: true);
            if ($openCheckin) {
                return ['saved' => false, 'reason' => 'already_recorded', 'event' => $openCheckin];
            }

            // Cegah duplikasi check-in di outlet yang sama dalam rentang 90 detik akibat race sync PWA vs Native APK.
            $recentDuplicate = GeofenceEvent::query()
                ->where('user_id', $user->id)
                ->where('outlet_id', $outlet->id)
                ->whereDate('work_date', $workDate)
                ->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)
                ->whereBetween('recorded_at', [$recordedAt->copy()->subSeconds(90), $recordedAt->copy()->addSeconds(90)])
                ->first();
            if ($recentDuplicate) {
                return ['saved' => false, 'reason' => 'already_recorded', 'event' => $recentDuplicate];
            }

            $matchingTasks = TaskAssignment::query()
                ->where('user_id', $user->id)
                ->where('outlet_id', $outlet->id)
                ->whereDate('assigned_date', $workDate)
                ->notCancelled()
                ->orderBy('scheduled_start_time')
                ->lockForUpdate()
                ->get();

            $primaryTask = $matchingTasks->firstWhere('status', TaskAssignment::STATUS_PENDING)
                ?? $matchingTasks->first();

            $travel = $this->computeTravelMetricsForArrival($user, $outlet, $recordedAt, $lat, $lng);

            $event = GeofenceEvent::create([
                'client_event_uuid' => $uuid,
                'user_id' => $user->id,
                'outlet_id' => $outlet->id,
                'origin_outlet_id' => $travel['origin_outlet_id'],
                'task_assignment_id' => $primaryTask?->id,
                'work_date' => $workDate,
                'event_type' => GeofenceEvent::TYPE_LOCATION_CHECKIN,
                'recorded_at' => $recordedAt,
                'synced_at' => now(),
                'latitude' => $lat,
                'longitude' => $lng,
                'accuracy_meters' => $accuracy,
                'distance_meters' => $distance,
                'radius_meters_snapshot' => $outlet->radius_meters,
                'dwell_seconds' => $dwellSeconds,
                'travel_distance_km' => $travel['travel_distance_km'],
                'travel_duration_minutes' => $travel['travel_duration_minutes'],
                'is_offline_queued' => $isOffline,
            ]);

            foreach ($matchingTasks as $task) {
                $updates = [
                    'auto_checkin_at' => $task->auto_checkin_at ?? $recordedAt,
                    'started_at' => $task->started_at ?? $recordedAt,
                    'start_latitude' => $task->start_latitude ?? $lat,
                    'start_longitude' => $task->start_longitude ?? $lng,
                    'start_distance_meters' => $task->start_distance_meters ?? $distance,
                    'travel_distance_km' => $task->travel_distance_km ?? $travel['travel_distance_km'],
                    'travel_duration_minutes' => $task->travel_duration_minutes ?? $travel['travel_duration_minutes'],
                    'is_location_valid' => true,
                ];

                if ($task->status === TaskAssignment::STATUS_PENDING && ! $task->isReported()) {
                    $updates['status'] = TaskAssignment::STATUS_IN_PROGRESS;
                }

                // Apabila kurir sempat lapor lebih awal lalu geofence offline baru tersinkronisasi, bersihkan bendera discrepancy lokasi.
                if ($task->has_discrepancy && in_array($task->resolution_status, [TaskAssignment::RESOLUTION_BERHASIL, TaskAssignment::RESOLUTION_PICKUP_KOSONG], true)) {
                    $updates['has_discrepancy'] = false;
                    $updates['discrepancy_reason'] = null;
                }

                $task->update($updates);
            }

            $this->refreshDailyShiftTravelTotals($user->id, $workDate);

            ActivityLogger::log(
                'geofence.location_checkin',
                "Auto check-in di {$outlet->name} pukul {$recordedAt->format('H:i:s')} WITA (jarak {$distance} m)",
                $event,
                $user->id
            );

            return ['saved' => true, 'event' => $event];
        });
    }

    protected function recordLocationCheckout(
        User $user,
        string $uuid,
        int $outletId,
        float $lat,
        float $lng,
        ?float $accuracy,
        Carbon $recordedAt,
        bool $isOffline
    ): array {
        $outlet = Outlet::find($outletId);
        if (! $outlet || $outlet->is_main_office) {
            return ['saved' => false, 'reason' => 'invalid_target_outlet'];
        }

        $distance = (int) round($this->geo->calculateDistance($lat, $lng, $outlet->latitude, $outlet->longitude));
        if ($distance <= ($outlet->radius_meters + $this->geo->exitBufferMeters())) {
            return ['saved' => false, 'reason' => 'still_inside_outlet_radius'];
        }

        $workDate = $recordedAt->toDateString();

        return DB::transaction(function () use ($user, $outlet, $uuid, $lat, $lng, $accuracy, $distance, $recordedAt, $workDate, $isOffline) {
            User::whereKey($user->id)->lockForUpdate()->first();

            $openCheckin = $this->findOpenLocationCheckin($user->id, $outlet->id, $workDate, lock: true);
            if (! $openCheckin) {
                return ['saved' => false, 'reason' => 'no_open_checkin'];
            }

            $effectiveExitAt = $this->refineLocationCheckoutTimestamp($user->id, $workDate, $outlet, $openCheckin->recorded_at, $recordedAt, $distance);

            $totalDwell = max(
                (int) ($openCheckin->dwell_seconds ?? 0),
                max(0, (int) $openCheckin->recorded_at->diffInSeconds($effectiveExitAt, false))
            );

            $event = GeofenceEvent::create([
                'client_event_uuid' => $uuid,
                'user_id' => $user->id,
                'outlet_id' => $outlet->id,
                'task_assignment_id' => $openCheckin->task_assignment_id,
                'work_date' => $workDate,
                'event_type' => GeofenceEvent::TYPE_LOCATION_CHECKOUT,
                'recorded_at' => $effectiveExitAt,
                'synced_at' => now(),
                'latitude' => $lat,
                'longitude' => $lng,
                'accuracy_meters' => $accuracy,
                'distance_meters' => $distance,
                'radius_meters_snapshot' => $outlet->radius_meters,
                'related_checkin_event_id' => $openCheckin->id,
                'dwell_seconds' => $totalDwell,
                'is_offline_queued' => $isOffline,
            ]);

            $openCheckin->update(['dwell_seconds' => $totalDwell]);

            $matchingTasks = TaskAssignment::query()
                ->where('user_id', $user->id)
                ->where('outlet_id', $outlet->id)
                ->whereDate('assigned_date', $workDate)
                ->notCancelled()
                ->lockForUpdate()
                ->get();

            $dwellMinutes = max(1, (int) ceil($totalDwell / 60));
            foreach ($matchingTasks as $task) {
                $task->update([
                    'auto_checkout_at' => $effectiveExitAt,
                    'auto_dwell_seconds' => ($task->auto_dwell_seconds ?? 0) > 0
                        ? max((int) $task->auto_dwell_seconds, $totalDwell)
                        : $totalDwell,
                    'end_latitude' => $lat,
                    'end_longitude' => $lng,
                    'end_distance_meters' => $distance,
                    'actual_duration_minutes' => $task->actual_duration_minutes ?? $dwellMinutes,
                ]);
            }

            ActivityLogger::log(
                'geofence.location_checkout',
                "Auto check-out dari {$outlet->name} pukul {$effectiveExitAt->format('H:i:s')} WITA (durasi kunjungan {$dwellMinutes} menit)",
                $event,
                $user->id
            );

            return ['saved' => true, 'event' => $event];
        });
    }

    public function recordLocationBreadcrumb(
        User $user,
        float $lat,
        float $lng,
        ?float $accuracy = null,
        ?Carbon $recordedAt = null,
        string $source = 'heartbeat'
    ): ?CourierLocationLog {
        if (! $user->isFreelancer() || ! $user->is_active) {
            return null;
        }

        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat == 0.0 && $lng == 0.0)) {
            return null;
        }

        if ($accuracy !== null) {
            $maxAllowed = in_array($source, ['native_bg', 'native_offline'], true)
                ? max(80.0, $this->geo->maxAccuracyMeters())
                : $this->geo->maxAccuracyMeters();
            if ($accuracy <= 0 || $accuracy > $maxAllowed) {
                return null;
            }
        }

        $ts = ($recordedAt ? $recordedAt->copy() : now())->setTimezone(config('app.timezone'));
        $workDate = $ts->toDateString();

        $lastLog = CourierLocationLog::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $workDate)
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->first();

        if ($lastLog) {
            $movedMeters = $this->geo->calculateDistance($lastLog->latitude, $lastLog->longitude, $lat, $lng);
            $elapsedSec = abs($lastLog->recorded_at->diffInSeconds($ts, false));

            if ($movedMeters < 25 && $elapsedSec < 120) {
                return null;
            }
        }

        $office = Outlet::mainOffice();
        $officeDist = $office
            ? (int) round($this->geo->calculateDistance($lat, $lng, $office->latitude, $office->longitude))
            : null;
        $isOutside = $office !== null && $officeDist !== null && $officeDist > ($office->radius_meters + $this->geo->exitBufferMeters());

        return CourierLocationLog::create([
            'user_id' => $user->id,
            'work_date' => $workDate,
            'recorded_at' => $ts,
            'latitude' => $lat,
            'longitude' => $lng,
            'accuracy_meters' => $accuracy,
            'distance_from_office_meters' => $officeDist,
            'is_outside_office' => $isOutside,
            'source' => $source,
            'created_at' => now(),
        ]);
    }

    /**
     * Hitung jarak (km) dan waktu tempuh (menit) dari titik keberangkatan sebelumnya menuju lokasi check-in.
     *
     * @return array{origin_outlet_id: int|null, travel_distance_km: float, travel_duration_minutes: int}
     */
    public function computeTravelMetricsForArrival(
        User $user,
        Outlet $destination,
        Carbon $arrivedAt,
        ?float $arrivalLat = null,
        ?float $arrivalLng = null
    ): array {
        $workDate = $arrivedAt->toDateString();

        $prevVisitEvent = GeofenceEvent::query()
            ->with('outlet:id,name,latitude,longitude,is_main_office')
            ->where('user_id', $user->id)
            ->whereDate('work_date', $workDate)
            ->where('outlet_id', '!=', $destination->id)
            ->where('recorded_at', '<=', $arrivedAt)
            ->whereIn('event_type', [GeofenceEvent::TYPE_LOCATION_CHECKOUT, GeofenceEvent::TYPE_LOCATION_CHECKIN])
            ->orderByDesc('recorded_at')
            ->orderByRaw("CASE WHEN event_type = ? THEN 0 ELSE 1 END ASC", [GeofenceEvent::TYPE_LOCATION_CHECKOUT])
            ->orderByDesc('id')
            ->first();

        $originOutlet = null;
        $departedAt = null;

        if ($prevVisitEvent && $prevVisitEvent->outlet) {
            $originOutlet = $prevVisitEvent->outlet;
            $departedAt = $prevVisitEvent->recorded_at;
        } else {
            $originOutlet = Outlet::mainOffice();
            $officeCheckout = GeofenceEvent::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $workDate)
                ->where('event_type', GeofenceEvent::TYPE_OFFICE_CHECKOUT)
                ->where('recorded_at', '<=', $arrivedAt)
                ->orderBy('recorded_at')
                ->first();

            if ($officeCheckout) {
                $departedAt = $officeCheckout->recorded_at;
            } else {
                $att = app(HsmAttendanceBridgeService::class)->forUserOnDate($user, $workDate);
                if ($att && $att->check_in_at && $att->check_in_at->lte($arrivedAt)) {
                    $departedAt = $att->check_in_at;
                }
            }
        }

        $originLat = (float) ($originOutlet?->latitude ?? $arrivalLat ?? $destination->latitude);
        $originLng = (float) ($originOutlet?->longitude ?? $arrivalLng ?? $destination->longitude);
        $destLat = (float) $destination->latitude;
        $destLng = (float) $destination->longitude;

        $straightMeters = $this->geo->calculateDistance($originLat, $originLng, $destLat, $destLng);
        $effectiveMeters = $straightMeters;
        $usedBreadcrumbs = false;

        if ($departedAt && $departedAt->lte($arrivedAt)) {
            $breadcrumbs = CourierLocationLog::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $workDate)
                ->whereBetween('recorded_at', [$departedAt, $arrivedAt])
                ->orderBy('recorded_at')
                ->get(['latitude', 'longitude']);

            if ($breadcrumbs->count() >= 4) {
                $pathMeters = 0.0;
                $pLat = $originLat;
                $pLng = $originLng;
                foreach ($breadcrumbs as $pt) {
                    $pathMeters += $this->geo->calculateDistance($pLat, $pLng, (float) $pt->latitude, (float) $pt->longitude);
                    $pLat = (float) $pt->latitude;
                    $pLng = (float) $pt->longitude;
                }
                $pathMeters += $this->geo->calculateDistance($pLat, $pLng, $destLat, $destLng);

                // Lindungi terhadap lonjakan GPS ekstrem dibanding garis lurus Haversine.
                if ($pathMeters >= $straightMeters && $pathMeters <= max(500.0, $straightMeters * 3.0)) {
                    $effectiveMeters = $pathMeters;
                    $usedBreadcrumbs = true;
                }
            }
        }

        $roadMetrics = $this->roadRouter()->getSegmentRouteMetrics($originLat, $originLng, $destLat, $destLng);
        if (! $usedBreadcrumbs && $roadMetrics && ($roadMetrics['distance_m'] ?? 0) >= ($straightMeters * 0.9)) {
            $effectiveMeters = (float) $roadMetrics['distance_m'];
        }

        $diffSeconds = ($departedAt && $arrivedAt->gte($departedAt))
            ? (int) $departedAt->diffInSeconds($arrivedAt, false)
            : 0;

        $travelMinutes = max(0, (int) round($diffSeconds / 60));

        // Bila checkout titik asal & check-in tujuan tercatat hampir bersamaan (telat exit ping) pada jarak >= 150m,
        // gunakan estimasi durasi rute jalan OSRM / kecepatan rata-rata kota (25 km/j) agar waktu tempuh tidak 0 menit.
        if ($diffSeconds < 60 && $effectiveMeters >= 150 && ($originOutlet?->id !== $destination->id)) {
            if ($roadMetrics && ($roadMetrics['duration_minutes'] ?? 0) > 0) {
                $travelMinutes = (int) $roadMetrics['duration_minutes'];
            } else {
                $travelMinutes = max(1, (int) round(($effectiveMeters / 1000) / 25 * 60));
            }
        }

        return [
            'origin_outlet_id' => $originOutlet?->id,
            'travel_distance_km' => round($effectiveMeters / 1000, 3),
            'travel_duration_minutes' => $travelMinutes,
        ];
    }

    /**
     * Apabila ping keluar gerai baru terbaca saat kurir sudah jauh (> radius + buffer + 120 m),
     * periksa breadcrumb di antara jam masuk & keluar untuk mencari waktu keluar radius yang lebih akurat.
     */
    protected function refineLocationCheckoutTimestamp(
        int $userId,
        string $workDate,
        Outlet $outlet,
        Carbon $checkinAt,
        Carbon $detectedExitAt,
        int $exitDistanceMeters
    ): Carbon {
        $exitBuffer = $this->geo->exitBufferMeters();
        if ($exitDistanceMeters <= ($outlet->radius_meters + $exitBuffer + 120)) {
            return $detectedExitAt;
        }

        $firstOutside = CourierLocationLog::query()
            ->where('user_id', $userId)
            ->whereDate('work_date', $workDate)
            ->where('recorded_at', '>', $checkinAt)
            ->where('recorded_at', '<', $detectedExitAt)
            ->orderBy('recorded_at')
            ->get(['latitude', 'longitude', 'recorded_at'])
            ->first(function (CourierLocationLog $log) use ($outlet, $exitBuffer) {
                $d = $this->geo->calculateDistance($log->latitude, $log->longitude, $outlet->latitude, $outlet->longitude);

                return $d > ($outlet->radius_meters + $exitBuffer + 20);
            });

        return $firstOutside?->recorded_at?->copy() ?? $detectedExitAt;
    }

    public function refreshDailyShiftTravelTotals(int $userId, string $workDate): void
    {
        $report = DailyShiftReport::where('user_id', $userId)->whereDate('report_date', $workDate)->first();
        if (! $report) {
            return;
        }

        $checkins = GeofenceEvent::query()
            ->where('user_id', $userId)
            ->whereDate('work_date', $workDate)
            ->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)
            ->get(['travel_distance_km', 'travel_duration_minutes']);

        $report->update([
            'total_travel_distance_km' => round((float) $checkins->sum('travel_distance_km'), 3),
            'total_travel_duration_minutes' => (int) $checkins->sum('travel_duration_minutes'),
            'total_visits_count' => $checkins->count(),
        ]);
    }

    public function findOpenLocationCheckin(int $userId, int $outletId, string $workDate, bool $lock = false): ?GeofenceEvent
    {
        $query = GeofenceEvent::query()
            ->where('user_id', $userId)
            ->where('outlet_id', $outletId)
            ->whereDate('work_date', $workDate)
            ->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)
            ->whereNotExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('geofence_events as out_ev')
                    ->whereColumn('out_ev.related_checkin_event_id', 'geofence_events.id')
                    ->where('out_ev.event_type', GeofenceEvent::TYPE_LOCATION_CHECKOUT);
            })
            ->orderByDesc('recorded_at');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function hasActiveWorkContext(User $user, string $workDate): bool
    {
        if (! $user->isFreelancer() || ! $user->is_active) {
            return false;
        }

        $att = $this->attendance->today($user);
        if ($workDate === today()->toDateString() && $att !== null && $att->hasCheckedIn()) {
            return true;
        }

        $dateAtt = app(HsmAttendanceBridgeService::class)->forUserOnDate($user, $workDate);
        if ($dateAtt !== null && $dateAtt->hasCheckedIn()) {
            return true;
        }

        return TaskAssignment::where('user_id', $user->id)
            ->whereDate('assigned_date', $workDate)
            ->notCancelled()
            ->exists();
    }

    protected function isOnLeaveOnDate(User $user, string $workDate): bool
    {
        $att = app(HsmAttendanceBridgeService::class)->forUserOnDate($user, $workDate, onlyCheckedIn: false);

        return $att !== null && $att->isNonWorkingLeave();
    }

    /**
     * @param  Collection<int, GeofenceEvent>  $events
     */
    public function formatTimeline(Collection $events): array
    {
        return $events->map(fn (GeofenceEvent $e) => [
            'id' => $e->id,
            'event_type' => $e->event_type,
            'label' => $e->typeLabel(),
            'outlet_id' => $e->outlet_id,
            'outlet_name' => $e->outlet?->name ?? 'Lokasi Operasional',
            'is_main_office' => (bool) $e->outlet?->is_main_office,
            'time' => $e->recorded_at->format('H:i:s'),
            'distance_meters' => $e->distance_meters,
            'accuracy_meters' => $e->accuracy_meters !== null ? round($e->accuracy_meters) : null,
            'dwell_seconds' => $e->dwell_seconds,
            'dwell_label' => $e->dwellMinutesFormatted(),
            'is_offline_queued' => $e->is_offline_queued,
        ])->values()->all();
    }
}
