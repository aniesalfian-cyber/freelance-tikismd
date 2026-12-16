<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\CourierLocationLog;
use App\Models\DailyShiftReport;
use App\Models\GeofenceEvent;
use App\Models\Outlet;
use App\Models\TaskAssignment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class CourierMonitoringService
{
    public const COURIER_COLORS = [
        '#ea580c',
        '#2563eb',
        '#059669',
        '#7c3aed',
        '#dc2626',
        '#0891b2',
        '#b45309',
        '#db2777',
        '#4f46e5',
        '#0d9488',
        '#c2410c',
        '#9333ea',
    ];

    public function __construct(
        protected GeofencingService $geo,
        protected HsmAttendanceBridgeService $attendanceBridge,
        protected ?RoadRoutingService $roadRouter = null,
        protected ?DeliveryStravaService $deliveryStrava = null,
    ) {
        $this->roadRouter ??= app(RoadRoutingService::class);
        $this->deliveryStrava ??= app(DeliveryStravaService::class);
    }

    /**
     * Susun data live map, rute polyline, dan statistik operasional untuk halaman Monitoring Pickup / Delivery.
     */
    public function buildMonitoringData(string $mode, Carbon $date, ?int $filterUserId = null): array
    {
        $mode = $mode === 'delivery' ? 'delivery' : 'pickup';
        $dateKey = $date->toDateString();
        $isToday = $date->isToday();

        $couriersQuery = $mode === 'delivery' ? User::deliveryCouriers() : User::pickupCouriers();
        $allOptions = (clone $couriersQuery)->active()->orderBy('name')->get(['id', 'name', 'specialization', 'nik']);

        $couriers = (clone $couriersQuery)
            ->active()
            ->when($filterUserId, fn ($q) => $q->where('id', $filterUserId))
            ->orderBy('name')
            ->get();

        $office = Outlet::mainOffice();
        $exitBuffer = $this->geo->exitBufferMeters();

        if ($couriers->isEmpty()) {
            $branchOutlets = $this->formatBranchOutlets($mode, collect());
            $geraiCount = count(array_filter($branchOutlets, fn (array $o) => $o['type'] === Outlet::TYPE_GERAI));
            $corporateCount = count(array_filter($branchOutlets, fn (array $o) => $o['type'] === Outlet::TYPE_CORPORATE));

            return [
                'mode' => $mode,
                'date' => $dateKey,
                'is_today' => $isToday,
                'office' => $this->formatOffice($office),
                'outlets' => $branchOutlets,
                'couriers' => [],
                'all_courier_options' => $allOptions,
                'summary' => [
                    'total_couriers' => 0,
                    'working_couriers' => 0,
                    'departed_couriers' => 0,
                    'total_visits' => 0,
                    'total_distance_km' => 0,
                    'gerai_count' => $geraiCount,
                    'corporate_count' => $corporateCount,
                ],
                'updated_at' => now()->format('H:i:s'),
            ];
        }

        $userIds = $couriers->pluck('id')->all();
        $dayAttendance = $this->attendanceBridge->forDate($dateKey);
        $presentMap = $dayAttendance['present'];
        $nonWorkingMap = $dayAttendance['non_working'];

        $eventsByUser = GeofenceEvent::query()
            ->with('outlet:id,name,code,type,latitude,longitude,radius_meters,is_main_office')
            ->whereIn('user_id', $userIds)
            ->whereDate('work_date', $dateKey)
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->get()
            ->groupBy('user_id');

        $logsByUser = CourierLocationLog::query()
            ->whereIn('user_id', $userIds)
            ->whereDate('work_date', $dateKey)
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->get()
            ->groupBy('user_id');

        $tasksByUser = TaskAssignment::query()
            ->with('outlet:id,name,code,type,latitude,longitude,radius_meters,is_main_office')
            ->whereIn('user_id', $userIds)
            ->whereDate('assigned_date', $dateKey)
            ->notCancelled()
            ->orderBy('scheduled_start_time')
            ->orderBy('id')
            ->get()
            ->groupBy('user_id');

        $rows = [];
        $workingCount = 0;
        $departedCount = 0;
        $totalVisits = 0;
        $totalDistanceKm = 0.0;

        foreach ($couriers->values() as $idx => $courier) {
            /** @var Attendance|null $att */
            $att = $presentMap->get($courier->id);
            /** @var Attendance|null $leaveAtt */
            $leaveAtt = $nonWorkingMap->get($courier->id);
            /** @var Collection<int, GeofenceEvent> $userEvents */
            $userEvents = $eventsByUser->get($courier->id, collect());
            /** @var Collection<int, CourierLocationLog> $userLogs */
            $userLogs = $logsByUser->get($courier->id, collect());
            /** @var Collection<int, TaskAssignment> $userTasks */
            $userTasks = $tasksByUser->get($courier->id, collect());

            $color = self::COURIER_COLORS[$idx % count(self::COURIER_COLORS)];
            $hasCheckedIn = $att !== null && $att->hasCheckedIn();
            $hasLiveToday = $isToday && $courier->last_latitude && $courier->last_longitude && $courier->last_location_at?->isToday();
            $isActiveOnDate = $hasCheckedIn || $userEvents->isNotEmpty() || $userLogs->isNotEmpty() || $userTasks->isNotEmpty() || $hasLiveToday;

            if ($hasCheckedIn || $userEvents->isNotEmpty() || $userLogs->isNotEmpty() || $hasLiveToday) {
                $workingCount++;
            }

            // Tentukan titik awal keberangkatan keluar radius kantor.
            $departedAt = $this->resolveDepartureTimestamp($office, $att, $userEvents, $userLogs, $userTasks, $exitBuffer);
            if ($departedAt !== null) {
                $departedCount++;
            }

            $officePrepMinutes = ($hasCheckedIn && $departedAt && $departedAt->gte($att->check_in_at))
                ? (int) round($att->check_in_at->diffInSeconds($departedAt) / 60)
                : null;

            $strava = null;
            if ($mode === 'delivery') {
                $strava = $this->deliveryStrava->analyzeDay($courier, $dateKey, $office, $departedAt, $userEvents, $userLogs, $isToday);
                $dayStops = ($strava['has_trip'] && ! empty($strava['splits']))
                    ? $strava['splits']
                    : $this->buildDayStops($office, $att, $departedAt, $userEvents, $userLogs, $userTasks);
                $courierKm = $strava['has_trip']
                    ? (float) $strava['total_distance_km']
                    : round((float) collect($dayStops)->sum('distance_km'), 2);
                $courierTravelMinutes = $strava['has_trip']
                    ? (int) $strava['moving_minutes']
                    : (int) collect($dayStops)->sum('travel_minutes');
                $visitCount = $strava['has_trip']
                    ? (int) $strava['stop_count']
                    : collect($dayStops)->where('has_checkin', true)->count();
            } else {
                // Bangun daftar kunjungan kronologis & hitung jarak/waktu tempuh per kunjungan.
                $dayStops = $this->buildDayStops($office, $att, $departedAt, $userEvents, $userLogs, $userTasks);
                $courierKm = round((float) collect($dayStops)->sum('distance_km'), 2);
                $courierTravelMinutes = (int) collect($dayStops)->sum('travel_minutes');
                $visitCount = collect($dayStops)->where('has_checkin', true)->count();
            }

            $courierStoppedMinutes = $strava ? (int) $strava['stopped_minutes'] : (int) collect($dayStops)->sum('dwell_minutes');
            $courierAvgSpeed = $strava
                ? (float) $strava['avg_speed_kmh']
                : ($courierTravelMinutes > 0 ? round($courierKm / ($courierTravelMinutes / 60), 1) : 0.0);

            $totalVisits += $visitCount;
            $totalDistanceKm += $courierKm;

            // Bangun koordinat polyline dari titik keluar kantor hingga posisi terakhir.
            $routePoints = $departedAt !== null
                ? $this->buildPolylinePoints($office, $departedAt, $userEvents, $userLogs, $userTasks, $courier, $isToday)
                : [];

            // Tentukan posisi marker saat ini / terakhir dan label status.
            [$markerLat, $markerLng, $lastUpdateLabel, $statusLabel, $isAtOutletNow] = $this->resolveMarkerAndStatus(
                $courier,
                $idx,
                $office,
                $att,
                $leaveAtt,
                $departedAt,
                $userEvents,
                $userLogs,
                $routePoints,
                $isToday
            );

            $rows[] = [
                'id' => $courier->id,
                'name' => $courier->name,
                'nik' => $courier->nik ?: '-',
                'initials' => $courier->initials(),
                'division' => $courier->divisionName(),
                'vehicle_type' => $courier->vehicleType(),
                'color' => $color,
                'is_active_on_date' => $isActiveOnDate,
                'has_checked_in' => $hasCheckedIn,
                'check_in_time' => $hasCheckedIn ? $att->check_in_at->format('H:i:s') : null,
                'check_out_time' => ($hasCheckedIn && $att->check_out_at) ? $att->check_out_at->format('H:i:s') : null,
                'has_departed_office' => $departedAt !== null,
                'departed_at' => $departedAt?->format('H:i:s'),
                'office_prep_minutes' => $officePrepMinutes,
                'office_prep_formatted' => $officePrepMinutes !== null ? $this->formatDuration($officePrepMinutes) : null,
                'status_label' => $statusLabel,
                'is_at_outlet' => $isAtOutletNow,
                'last_update_label' => $lastUpdateLabel,
                'lat' => $markerLat,
                'lng' => $markerLng,
                'route_points' => $routePoints,
                'stops' => $dayStops,
                'visits_count' => $visitCount,
                'tasks_count' => $userTasks->count(),
                'distance_km' => $courierKm,
                'travel_minutes' => $courierTravelMinutes,
                'travel_formatted' => $this->formatDuration($courierTravelMinutes),
                'stopped_minutes' => $courierStoppedMinutes,
                'stopped_formatted' => $this->formatDuration($courierStoppedMinutes),
                'avg_speed_kmh' => $courierAvgSpeed,
                'strava' => $strava,
                'detail_url' => route('hrd.monitoring.courier.show', ['user' => $courier->id, 'date' => $dateKey, 'mode' => $mode]),
            ];
        }

        $visitedOutletIds = $eventsByUser->flatten(1)
            ->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)
            ->pluck('outlet_id')
            ->concat(
                $tasksByUser->flatten(1)
                    ->filter(fn (TaskAssignment $t) => $t->started_at !== null && $t->outlet_id !== null)
                    ->pluck('outlet_id')
            )
            ->filter()
            ->unique()
            ->flip();

        $branchOutlets = $this->formatBranchOutlets($mode, $visitedOutletIds);
        $geraiCount = count(array_filter($branchOutlets, fn (array $o) => $o['type'] === Outlet::TYPE_GERAI));
        $corporateCount = count(array_filter($branchOutlets, fn (array $o) => $o['type'] === Outlet::TYPE_CORPORATE));

        return [
            'mode' => $mode,
            'date' => $dateKey,
            'is_today' => $isToday,
            'office' => $this->formatOffice($office),
            'outlets' => $branchOutlets,
            'couriers' => $rows,
            'all_courier_options' => $allOptions,
            'summary' => [
                'total_couriers' => count($rows),
                'working_couriers' => $workingCount,
                'departed_couriers' => $departedCount,
                'total_visits' => $totalVisits,
                'total_distance_km' => round($totalDistanceKm, 2),
                'gerai_count' => $geraiCount,
                'corporate_count' => $corporateCount,
            ],
            'updated_at' => now()->format('H:i:s'),
        ];
    }

    /**
     * Laporan Detail Log Aktivitas Kurir per hari atau rentang tanggal (5 komponen wajib).
     */
    public function buildCourierActivityReport(User $courier, Carbon $from, Carbon $to): array
    {
        $fromDate = $from->copy()->startOfDay();
        $toDate = $to->copy()->endOfDay();
        if ($toDate->lt($fromDate)) {
            [$fromDate, $toDate] = [$toDate->copy()->startOfDay(), $fromDate->copy()->endOfDay()];
        }

        $fromKey = $fromDate->toDateString();
        $toKey = $toDate->toDateString();
        $office = Outlet::mainOffice();
        $exitBuffer = $this->geo->exitBufferMeters();

        $attendances = $this->attendanceBridge
            ->forDateRange($fromKey, $toKey, $courier->id)
            ->keyBy(fn (Attendance $a) => $a->date instanceof \DateTimeInterface ? $a->date->format('Y-m-d') : (string) $a->date);

        $eventsByDate = GeofenceEvent::query()
            ->with([
                'outlet:id,name,code,type,latitude,longitude,radius_meters,is_main_office',
                'originOutlet:id,name,code,type,latitude,longitude,radius_meters,is_main_office',
            ])
            ->where('user_id', $courier->id)
            ->whereDate('work_date', '>=', $fromKey)
            ->whereDate('work_date', '<=', $toKey)
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (GeofenceEvent $e) => $e->work_date instanceof \DateTimeInterface ? $e->work_date->format('Y-m-d') : substr((string) $e->work_date, 0, 10));

        $logsByDate = CourierLocationLog::query()
            ->where('user_id', $courier->id)
            ->whereDate('work_date', '>=', $fromKey)
            ->whereDate('work_date', '<=', $toKey)
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (CourierLocationLog $l) => $l->work_date instanceof \DateTimeInterface ? $l->work_date->format('Y-m-d') : substr((string) $l->work_date, 0, 10));

        $tasksByDate = TaskAssignment::query()
            ->with(['outlet:id,name,code,type,latitude,longitude,radius_meters,is_main_office', 'transferredTo:id,name'])
            ->where('user_id', $courier->id)
            ->whereDate('assigned_date', '>=', $fromKey)
            ->whereDate('assigned_date', '<=', $toKey)
            ->where(function ($q) {
                $q->where('status', '!=', TaskAssignment::STATUS_CANCELLED)
                    ->orWhere('resolution_status', TaskAssignment::RESOLUTION_TRANSFER);
            })
            ->orderBy('assigned_date')
            ->orderBy('scheduled_start_time')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (TaskAssignment $t) => $t->assigned_date instanceof \DateTimeInterface ? $t->assigned_date->format('Y-m-d') : substr((string) $t->assigned_date, 0, 10));

        $shiftReports = DailyShiftReport::query()
            ->where('user_id', $courier->id)
            ->whereDate('report_date', '>=', $fromKey)
            ->whereDate('report_date', '<=', $toKey)
            ->get()
            ->keyBy(fn (DailyShiftReport $r) => $r->report_date instanceof \DateTimeInterface ? $r->report_date->format('Y-m-d') : substr((string) $r->report_date, 0, 10));

        $activeDates = collect()
            ->concat($eventsByDate->keys())
            ->concat($logsByDate->keys())
            ->concat($tasksByDate->keys())
            ->concat($attendances->keys())
            ->unique()
            ->sort()
            ->values();

        $activities = [];
        $mapStops = [];
        $polyline = [];
        $dailySummaries = [];
        $seq = 1;

        $courierMode = $courier->isPickupCourier() ? 'pickup' : 'delivery';
        $stravaDays = [];

        foreach ($activeDates as $dKey) {
            /** @var Attendance|null $att */
            $att = $attendances->get($dKey);
            /** @var Collection<int, GeofenceEvent> $dEvents */
            $dEvents = $eventsByDate->get($dKey, collect());
            /** @var Collection<int, CourierLocationLog> $dLogs */
            $dLogs = $logsByDate->get($dKey, collect());
            /** @var Collection<int, TaskAssignment> $dTasks */
            $dTasks = $tasksByDate->get($dKey, collect());

            $isDateToday = Carbon::parse($dKey)->isToday();
            $departedAt = $this->resolveDepartureTimestamp($office, $att, $dEvents, $dLogs, $dTasks, $exitBuffer);
            $strava = $courierMode === 'delivery'
                ? $this->deliveryStrava->analyzeDay($courier, $dKey, $office, $departedAt, $dEvents, $dLogs, $isDateToday)
                : null;

            if ($strava && $strava['has_trip']) {
                $stravaDays[] = $strava;
                $dayStops = ! empty($strava['splits'])
                    ? $strava['splits']
                    : $this->buildDayStops($office, $att, $departedAt, $dEvents, $dLogs, $dTasks);
            } else {
                $dayStops = $this->buildDayStops($office, $att, $departedAt, $dEvents, $dLogs, $dTasks);
            }

            if ($departedAt !== null) {
                $dayPoly = $this->buildPolylinePoints(
                    $office,
                    $departedAt,
                    $dEvents,
                    $dLogs,
                    $dTasks,
                    $courier,
                    $isDateToday
                );
                foreach ($dayPoly as $pt) {
                    $polyline[] = $pt;
                }
            }

            $dayDistance = $strava && $strava['has_trip'] ? (float) $strava['total_distance_km'] : 0.0;
            $dayTravelMins = $strava && $strava['has_trip'] ? (int) $strava['moving_minutes'] : 0;
            $dayDwellMins = $strava && $strava['has_trip'] ? (int) $strava['stopped_minutes'] : 0;

            foreach ($dayStops as $stop) {
                $stop['seq'] = $seq;
                $stop['date_label'] = Carbon::parse($dKey)->translatedFormat('d M Y');
                $stop['date'] = $dKey;
                $activities[] = $stop;

                if ($stop['lat'] && $stop['lng'] && ($stop['has_checkin'] || ($stop['is_legacy_visit'] ?? false) || ($stop['is_strava_stop'] ?? false))) {
                    $mapStops[] = [
                        'seq' => $seq,
                        'date' => $dKey,
                        'outlet_name' => $stop['outlet_name'],
                        'outlet_type' => $stop['outlet_type'],
                        'lat' => $stop['lat'],
                        'lng' => $stop['lng'],
                        'checkin_time' => $stop['checkin_time'],
                        'checkout_time' => $stop['checkout_time'],
                        'dwell_label' => $stop['dwell_label'],
                        'distance_km' => $stop['distance_km'],
                        'travel_minutes' => $stop['travel_minutes'],
                        'status_label' => $stop['status_label'],
                    ];
                }

                if (! ($strava && $strava['has_trip'])) {
                    $dayDistance += (float) $stop['distance_km'];
                    $dayTravelMins += (int) $stop['travel_minutes'];
                    $dayDwellMins += (int) $stop['dwell_minutes'];
                }
                $seq++;
            }

            $prepMinutes = ($att?->check_in_at && $departedAt && $departedAt->gte($att->check_in_at))
                ? (int) round($att->check_in_at->diffInSeconds($departedAt) / 60)
                : null;
            $dayAvgSpeed = $dayTravelMins > 0 ? round($dayDistance / ($dayTravelMins / 60), 1) : 0.0;

            $dailySummaries[] = [
                'date' => $dKey,
                'date_label' => Carbon::parse($dKey)->translatedFormat('d F Y'),
                'check_in' => $att?->check_in_at?->format('H:i:s') ?? '-',
                'office_checkout' => $departedAt?->format('H:i:s') ?? '-',
                'office_prep_minutes' => $prepMinutes,
                'office_prep_formatted' => $prepMinutes !== null ? $this->formatDuration($prepMinutes) : '-',
                'check_out' => $att?->check_out_at?->format('H:i:s') ?? '-',
                'visits' => collect($dayStops)->where('has_checkin', true)->count(),
                'tasks' => $dTasks->count(),
                'distance_km' => round($dayDistance, 2),
                'travel_minutes' => $dayTravelMins,
                'travel_formatted' => $this->formatDuration($dayTravelMins),
                'dwell_minutes' => $dayDwellMins,
                'dwell_formatted' => $this->formatDuration($dayDwellMins),
                'avg_speed_kmh' => $dayAvgSpeed,
                'shift_submitted_at' => $shiftReports->get($dKey)?->submitted_at?->format('H:i') ?? null,
            ];
        }

        $totalDistanceKm = round((float) collect($dailySummaries)->sum('distance_km'), 2);
        $totalTravelMinutes = (int) collect($dailySummaries)->sum('travel_minutes');
        $totalDwellMinutes = (int) collect($dailySummaries)->sum('dwell_minutes');
        $overallAvgSpeed = $totalTravelMinutes > 0 ? round($totalDistanceKm / ($totalTravelMinutes / 60), 1) : 0.0;
        $maxSpeedKmh = ! empty($stravaDays) ? round((float) collect($stravaDays)->max('max_speed_kmh'), 1) : $overallAvgSpeed;
        $allTasks = $tasksByDate->flatten(1);

        $periodLabel = $fromKey === $toKey
            ? $fromDate->translatedFormat('d F Y')
            : $fromDate->translatedFormat('d F Y').' s/d '.$toDate->translatedFormat('d F Y');

        return [
            'profile' => [
                'id' => $courier->id,
                'name' => $courier->name,
                'nik' => $courier->nik ?: '-',
                'phone' => $courier->phone ?: '-',
                'specialization' => $courier->divisionName(),
                'role_label' => $courier->roleLabel(),
                'vehicle_name' => $courier->vehicleName(),
                'from' => $fromKey,
                'to' => $toKey,
                'period_label' => $periodLabel,
                'mode' => $courier->isPickupCourier() ? 'pickup' : 'delivery',
            ],
            'summary' => [
                'total_distance_km' => $totalDistanceKm,
                'total_travel_minutes' => $totalTravelMinutes,
                'total_travel_formatted' => $this->formatDuration($totalTravelMinutes),
                'total_dwell_minutes' => $totalDwellMinutes,
                'total_dwell_formatted' => $this->formatDuration($totalDwellMinutes),
                'avg_speed_kmh' => $overallAvgSpeed,
                'max_speed_kmh' => $maxSpeedKmh,
                'total_visits' => collect($activities)->where('has_checkin', true)->count(),
                'total_activities' => count($activities),
                'total_tasks' => $allTasks->count(),
                'completed_tasks' => $allTasks->where('status', TaskAssignment::STATUS_COMPLETED)->count(),
            ],
            'daily_summaries' => $dailySummaries,
            'activities' => $activities,
            'map_data' => [
                'office' => $this->formatOffice($office),
                'polyline' => $polyline,
                'stops' => $mapStops,
                'line_color' => '#ea580c',
            ],
            'printed_at' => now()->translatedFormat('d F Y H:i').' WITA',
        ];
    }

    /**
     * Tentukan waktu pertama kali kurir meninggalkan radius kantor pada hari kerja terpilih.
     *
     * @param  Collection<int, GeofenceEvent>  $events
     * @param  Collection<int, CourierLocationLog>  $logs
     * @param  Collection<int, TaskAssignment>  $tasks
     */
    protected function resolveDepartureTimestamp(
        ?Outlet $office,
        ?Attendance $att,
        Collection $events,
        Collection $logs,
        Collection $tasks,
        int $exitBuffer
    ): ?Carbon {
        $officeCheckout = $events
            ->where('event_type', GeofenceEvent::TYPE_OFFICE_CHECKOUT)
            ->sortBy('recorded_at')
            ->first(function (GeofenceEvent $ev) use ($att) {
                return ! $att?->check_in_at || $ev->recorded_at->gte($att->check_in_at->copy()->subMinutes(5));
            })
            ?? $events->where('event_type', GeofenceEvent::TYPE_OFFICE_CHECKOUT)->sortBy('recorded_at')->first();

        if ($officeCheckout) {
            return $officeCheckout->recorded_at->copy();
        }

        $firstOutsideLog = $logs->first(fn (CourierLocationLog $l) => (bool) $l->is_outside_office);
        if ($firstOutsideLog) {
            return $firstOutsideLog->recorded_at->copy();
        }

        $firstCheckin = $events->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)->sortBy('recorded_at')->first();
        if ($firstCheckin) {
            return $firstCheckin->recorded_at->copy();
        }

        if ($office) {
            foreach ($tasks as $t) {
                if ($t->started_at && $t->start_latitude && $t->start_longitude) {
                    $dist = $this->geo->calculateDistance($office->latitude, $office->longitude, $t->start_latitude, $t->start_longitude);
                    if ($dist > ($office->radius_meters + $exitBuffer)) {
                        return $t->started_at->copy();
                    }
                }
            }
        }

        return null;
    }

    /**
     * Gabungkan log geofence dan penugasan harian kurir menjadi daftar kronologis lengkap dengan jarak & waktu tempuh.
     *
     * @param  Collection<int, GeofenceEvent>  $events
     * @param  Collection<int, CourierLocationLog>  $logs
     * @param  Collection<int, TaskAssignment>  $tasks
     * @return array<int, array<string, mixed>>
     */
    protected function buildDayStops(
        ?Outlet $office,
        ?Attendance $att,
        ?Carbon $departedAt,
        Collection $events,
        Collection $logs,
        Collection $tasks
    ): array {
        $checkins = $events->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)->sortBy('recorded_at')->values();
        $checkoutsByCheckinId = $events->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKOUT)
            ->keyBy('related_checkin_event_id');

        $tasksById = $tasks->keyBy('id');
        $usedTaskIds = [];
        $stops = [];

        $prevOrigin = $office;
        $prevDepartTime = $departedAt ?? $att?->check_in_at;
        $cumulativeKm = 0.0;

        // 1. Proses seluruh kunjungan Auto Check-In (kronologis).
        foreach ($checkins as $inEv) {
            $outlet = $inEv->outlet;
            if (! $outlet) {
                continue;
            }

            $outEv = $checkoutsByCheckinId->get($inEv->id);
            $linkedTask = $inEv->task_assignment_id
                ? $tasksById->get($inEv->task_assignment_id)
                : $tasks->first(fn (TaskAssignment $t) => $t->outlet_id === $outlet->id && ! in_array($t->id, $usedTaskIds, true));

            if ($linkedTask) {
                $usedTaskIds[] = $linkedTask->id;
            }

            // Gunakan metrik tersimpan jika valid; bila NULL atau 0 menit pada perjalanan >= 150m, hitung ulang akurat.
            $origin = $inEv->originOutlet ?? $prevOrigin;
            $storedDistanceKm = $inEv->travel_distance_km !== null ? (float) $inEv->travel_distance_km : null;
            $storedTravelMins = $inEv->travel_duration_minutes !== null ? (int) $inEv->travel_duration_minutes : null;
            $needsRecalc = $storedDistanceKm === null
                || $storedTravelMins === null
                || ($storedTravelMins === 0 && $storedDistanceKm >= 0.15 && ($origin?->id !== $outlet->id));

            if (! $needsRecalc) {
                $distanceKm = $storedDistanceKm;
                $travelMins = $storedTravelMins;
            } else {
                [$distanceKm, $travelMins] = $this->calculateLegMetrics(
                    $origin,
                    $outlet,
                    $prevDepartTime,
                    $inEv->recorded_at,
                    $logs
                );
            }

            $cumulativeKm = round($cumulativeKm + $distanceKm, 2);
            $legAvgSpeed = $travelMins > 0 && $distanceKm >= 0.05
                ? min(110.0, round($distanceKm / ($travelMins / 60), 1))
                : 0.0;

            $dwellSec = $outEv?->dwell_seconds ?? $inEv->dwell_seconds;
            if ($dwellSec === null && $outEv) {
                $dwellSec = max(0, (int) $inEv->recorded_at->diffInSeconds($outEv->recorded_at, false));
            }
            $dwellMins = $dwellSec !== null ? max(1, (int) ceil($dwellSec / 60)) : 0;

            $statusLabel = $linkedTask
                ? $linkedTask->statusLabel()
                : ($outEv ? 'Kunjungan Selesai (Tanpa Tugas Terdaftar)' : 'Sedang di Lokasi');

            $stops[] = [
                'task_id' => $linkedTask?->id,
                'task_number' => $linkedTask?->task_number ?? '-',
                'task_title' => $linkedTask?->title ?? ('Kunjungan '.$outlet->name),
                'outlet_id' => $outlet->id,
                'outlet_name' => $outlet->name,
                'outlet_code' => $outlet->code,
                'outlet_type' => $outlet->typeLabel(),
                'origin_name' => $origin?->name ?? 'Kantor Utama',
                'lat' => (float) $outlet->latitude,
                'lng' => (float) $outlet->longitude,
                'has_checkin' => true,
                'is_legacy_visit' => false,
                'checkin_at' => $inEv->recorded_at,
                'checkin_time' => $inEv->recorded_at->format('H:i:s'),
                'checkout_time' => $outEv?->recorded_at?->format('H:i:s') ?? ($outEv === null && $inEv->recorded_at->isToday() ? 'Masih di lokasi' : '-'),
                'dwell_minutes' => $dwellMins,
                'dwell_label' => $dwellSec !== null ? $this->formatDuration($dwellMins) : '-',
                'distance_km' => round($distanceKm, 2),
                'cumulative_distance_km' => $cumulativeKm,
                'travel_minutes' => $travelMins,
                'travel_label' => $this->formatDuration($travelMins),
                'avg_speed_kmh' => $legAvgSpeed,
                'status_label' => $statusLabel,
                'status_badge' => $linkedTask?->statusBadge() ?? ($outEv ? 'badge-success' : 'badge-orange'),
                'sort_key' => $inEv->recorded_at->format('Y-m-d H:i:s').'-0',
            ];

            $prevOrigin = $outlet;
            $prevDepartTime = $outEv?->recorded_at ?? $inEv->recorded_at;
        }

        // 2. Sertakan tugas rutin/harian yang belum tercakup event Auto Check-In (mis. tugas manual lama atau tugas gagal/pending).
        foreach ($tasks as $t) {
            if (in_array($t->id, $usedTaskIds, true)) {
                continue;
            }

            $outlet = $t->outlet;
            $hasLegacyTelemetry = $t->started_at !== null && $t->start_latitude !== null && $t->start_longitude !== null;
            $origin = $prevOrigin ?? $office;
            $distanceKm = 0.0;
            $travelMins = 0;

            if ($hasLegacyTelemetry && $outlet) {
                [$distanceKm, $travelMins] = $this->calculateLegMetrics(
                    $origin,
                    $outlet,
                    $prevDepartTime,
                    $t->started_at,
                    $logs
                );
                $prevOrigin = $outlet;
                $prevDepartTime = $t->completed_at ?? $t->started_at;
            } elseif ($t->travel_distance_km !== null) {
                $distanceKm = (float) $t->travel_distance_km;
                $travelMins = (int) ($t->travel_duration_minutes ?? 0);
            }

            $dwellMins = (int) ($t->actual_duration_minutes ?? 0);
            $stops[] = [
                'task_id' => $t->id,
                'task_number' => $t->task_number,
                'task_title' => $t->title,
                'outlet_id' => $outlet?->id,
                'outlet_name' => $outlet?->name ?? '-',
                'outlet_code' => $outlet?->code ?? '-',
                'outlet_type' => $outlet?->typeLabel() ?? '-',
                'origin_name' => $hasLegacyTelemetry ? ($origin?->name ?? 'Kantor Utama') : '-',
                'lat' => $outlet ? (float) $outlet->latitude : null,
                'lng' => $outlet ? (float) $outlet->longitude : null,
                'has_checkin' => $hasLegacyTelemetry,
                'is_legacy_visit' => $hasLegacyTelemetry,
                'checkin_at' => $t->auto_checkin_at ?? $t->started_at,
                'checkin_time' => ($t->auto_checkin_at ?? $t->started_at)?->format('H:i:s') ?? '-',
                'checkout_time' => ($t->auto_checkout_at ?? $t->completed_at)?->format('H:i:s') ?? '-',
                'dwell_minutes' => $dwellMins,
                'dwell_label' => $dwellMins > 0 ? $this->formatDuration($dwellMins) : '-',
                'distance_km' => round($distanceKm, 2),
                'travel_minutes' => $travelMins,
                'travel_label' => ($hasLegacyTelemetry || $t->travel_duration_minutes !== null) ? $this->formatDuration($travelMins) : '-',
                'status_label' => $t->statusLabel(),
                'status_badge' => $t->statusBadge(),
                'sort_key' => ($t->started_at?->format('Y-m-d H:i:s') ?? ($t->assigned_date->format('Y-m-d').' '.$t->scheduled_start_time)).'-1',
            ];
        }

        usort($stops, fn (array $a, array $b) => strcmp($a['sort_key'], $b['sort_key']));

        return array_values($stops);
    }

    /**
     * Hitung jarak (km) dan waktu tempuh (menit) untuk satu leg perjalanan antara dua titik.
     *
     * @param  Collection<int, CourierLocationLog>  $logs
     * @return array{0: float, 1: int}
     */
    protected function calculateLegMetrics(
        ?Outlet $origin,
        Outlet $destination,
        ?Carbon $departedAt,
        Carbon $arrivedAt,
        Collection $logs
    ): array {
        $originLat = (float) ($origin?->latitude ?? $destination->latitude);
        $originLng = (float) ($origin?->longitude ?? $destination->longitude);
        $destLat = (float) $destination->latitude;
        $destLng = (float) $destination->longitude;

        $straightMeters = $this->geo->calculateDistance($originLat, $originLng, $destLat, $destLng);
        $effectiveMeters = $straightMeters;
        $usedBreadcrumbs = false;

        if ($departedAt && $departedAt->lte($arrivedAt)) {
            $segmentLogs = $logs->filter(
                fn (CourierLocationLog $l) => $l->recorded_at->gte($departedAt) && $l->recorded_at->lte($arrivedAt)
            );
            if ($segmentLogs->count() >= 4) {
                $pathMeters = 0.0;
                $pLat = $originLat;
                $pLng = $originLng;
                foreach ($segmentLogs as $pt) {
                    $pathMeters += $this->geo->calculateDistance($pLat, $pLng, (float) $pt->latitude, (float) $pt->longitude);
                    $pLat = (float) $pt->latitude;
                    $pLng = (float) $pt->longitude;
                }
                $pathMeters += $this->geo->calculateDistance($pLat, $pLng, $destLat, $destLng);
                if ($pathMeters >= $straightMeters && $pathMeters <= max(500.0, $straightMeters * 3.0)) {
                    $effectiveMeters = $pathMeters;
                    $usedBreadcrumbs = true;
                }
            }
        }

        $roadMetrics = $this->roadRouter->getSegmentRouteMetrics($originLat, $originLng, $destLat, $destLng);
        if (! $usedBreadcrumbs && $roadMetrics && ($roadMetrics['distance_m'] ?? 0) >= ($straightMeters * 0.9)) {
            $effectiveMeters = (float) $roadMetrics['distance_m'];
        }

        $diffSeconds = ($departedAt && $arrivedAt->gte($departedAt))
            ? (int) $departedAt->diffInSeconds($arrivedAt, false)
            : 0;

        $travelMins = max(0, (int) round($diffSeconds / 60));

        if ($diffSeconds < 60 && $effectiveMeters >= 150 && ($origin?->id !== $destination->id)) {
            if ($roadMetrics && ($roadMetrics['duration_minutes'] ?? 0) > 0) {
                $travelMins = (int) $roadMetrics['duration_minutes'];
            } else {
                $travelMins = max(1, (int) round(($effectiveMeters / 1000) / 25 * 60));
            }
        }

        return [round($effectiveMeters / 1000, 3), $travelMins];
    }

    /**
     * Bangun koordinat polyline perjalanan mulai dari titik awal keluar kantor hingga titik aktivitas terakhir.
     *
     * @param  Collection<int, GeofenceEvent>  $events
     * @param  Collection<int, CourierLocationLog>  $logs
     * @param  Collection<int, TaskAssignment>  $tasks
     * @return array<int, array{lat: float, lng: float, time: string, kind: string}>
     */
    protected function buildPolylinePoints(
        ?Outlet $office,
        Carbon $departedAt,
        Collection $events,
        Collection $logs,
        Collection $tasks,
        User $courier,
        bool $isToday
    ): array {
        $raw = [];

        if ($office) {
            $raw[] = [
                'ts' => $departedAt->getTimestamp() - 1,
                'lat' => (float) $office->latitude,
                'lng' => (float) $office->longitude,
                'time' => $departedAt->format('H:i:s'),
                'kind' => 'office',
            ];
        }

        foreach ($logs as $log) {
            if ($log->recorded_at->gte($departedAt)) {
                $raw[] = [
                    'ts' => $log->recorded_at->getTimestamp(),
                    'lat' => (float) $log->latitude,
                    'lng' => (float) $log->longitude,
                    'time' => $log->recorded_at->format('H:i:s'),
                    'kind' => 'gps',
                ];
            }
        }

        foreach ($events as $ev) {
            if ($ev->event_type === GeofenceEvent::TYPE_LOCATION_CHECKIN && $ev->outlet) {
                $raw[] = [
                    'ts' => $ev->recorded_at->getTimestamp(),
                    'lat' => (float) $ev->outlet->latitude,
                    'lng' => (float) $ev->outlet->longitude,
                    'time' => $ev->recorded_at->format('H:i:s'),
                    'kind' => 'stop',
                ];
            } elseif ($ev->event_type === GeofenceEvent::TYPE_OFFICE_CHECKOUT) {
                $raw[] = [
                    'ts' => $ev->recorded_at->getTimestamp(),
                    'lat' => (float) $ev->latitude,
                    'lng' => (float) $ev->longitude,
                    'time' => $ev->recorded_at->format('H:i:s'),
                    'kind' => 'departure',
                ];
            }
        }

        foreach ($tasks as $t) {
            if ($t->started_at && $t->start_latitude && $t->start_longitude && $t->started_at->gte($departedAt)) {
                $raw[] = [
                    'ts' => $t->started_at->getTimestamp(),
                    'lat' => (float) ($t->outlet?->latitude ?? $t->start_latitude),
                    'lng' => (float) ($t->outlet?->longitude ?? $t->start_longitude),
                    'time' => $t->started_at->format('H:i:s'),
                    'kind' => 'task',
                ];
            }
        }

        if ($isToday && $courier->last_latitude && $courier->last_longitude && $courier->last_location_at?->gte($departedAt)) {
            $raw[] = [
                'ts' => $courier->last_location_at->getTimestamp(),
                'lat' => (float) $courier->last_latitude,
                'lng' => (float) $courier->last_longitude,
                'time' => $courier->last_location_at->format('H:i:s'),
                'kind' => 'live',
            ];
        }

        usort($raw, fn (array $a, array $b) => $a['ts'] <=> $b['ts']);

        $deduped = [];
        foreach ($raw as $pt) {
            if (! empty($deduped)) {
                $prev = $deduped[count($deduped) - 1];
                $dist = $this->geo->calculateDistance($prev['lat'], $prev['lng'], $pt['lat'], $pt['lng']);
                if ($dist < 8 && $pt['kind'] === $prev['kind']) {
                    continue;
                }
            }
            $deduped[] = [
                'lat' => $pt['lat'],
                'lng' => $pt['lng'],
                'time' => $pt['time'],
                'kind' => $pt['kind'],
            ];
        }

        return $this->roadRouter->snapWaypointsToRoads($deduped);
    }

    /**
     * Tentukan posisi marker terakhir dan ringkasan status real-time kurir.
     *
     * @param  Collection<int, GeofenceEvent>  $events
     * @param  Collection<int, CourierLocationLog>  $logs
     * @param  array<int, array{lat: float, lng: float, time: string, kind: string}>  $routePoints
     * @return array{0: float|null, 1: float|null, 2: string, 3: string, 4: bool}
     */
    protected function resolveMarkerAndStatus(
        User $courier,
        int $idx,
        ?Outlet $office,
        ?Attendance $att,
        ?Attendance $leaveAtt,
        ?Carbon $departedAt,
        Collection $events,
        Collection $logs,
        array $routePoints,
        bool $isToday
    ): array {
        $latestCheckin = $events->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)->sortByDesc('recorded_at')->first();
        $hasClosedLatest = $latestCheckin && $events
            ->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKOUT)
            ->where('related_checkin_event_id', $latestCheckin->id)
            ->isNotEmpty();

        $isAtOutletNow = $latestCheckin !== null && ! $hasClosedLatest;

        $hasLiveToday = $isToday && $courier->last_latitude && $courier->last_longitude && $courier->last_location_at?->isToday();
        $hasActivityLogs = $logs->isNotEmpty() || ! empty($routePoints);

        if ($leaveAtt && ! $att && ! $hasLiveToday && $logs->isEmpty()) {
            return [null, null, '-', 'Status HSM: '.$leaveAtt->statusLabel(), false];
        }

        if ($isAtOutletNow && $latestCheckin->outlet) {
            $status = 'Di Lokasi: '.$latestCheckin->outlet->name;
        } elseif ($departedAt !== null) {
            $status = $att?->check_out_at
                ? 'Selesai Bertugas (Pulang '.$att->check_out_at->format('H:i').')'
                : (($att && $att->hasCheckedIn()) ? 'Dalam Perjalanan Lapangan' : 'Aktif di Lapangan (GPS)');
        } elseif ($att && $att->hasCheckedIn()) {
            $status = 'Siap di Kantor (Belum Keluar Radius)';
        } elseif ($hasLiveToday || $hasActivityLogs) {
            $status = 'Aktif GPS Sekitar Kantor';
        } else {
            return [null, null, '-', 'Belum Presensi Masuk', false];
        }

        if ($isToday && $courier->last_latitude && $courier->last_longitude && $courier->last_location_at?->isToday()) {
            return [
                (float) $courier->last_latitude,
                (float) $courier->last_longitude,
                $courier->last_location_at->format('H:i:s').' WITA',
                $status,
                $isAtOutletNow,
            ];
        }

        if (! empty($routePoints)) {
            $last = $routePoints[count($routePoints) - 1];

            return [$last['lat'], $last['lng'], $last['time'].' WITA', $status, $isAtOutletNow];
        }

        if ($logs->isNotEmpty()) {
            $lastLog = $logs->last();

            return [(float) $lastLog->latitude, (float) $lastLog->longitude, $lastLog->recorded_at->format('H:i:s').' WITA', $status, $isAtOutletNow];
        }

        if ($office && $att && $att->hasCheckedIn()) {
            $angle = ($idx * 45) * (M_PI / 180);
            $offset = 0.00025 * (($idx % 3) + 1);

            return [
                round($office->latitude + sin($angle) * $offset, 6),
                round($office->longitude + cos($angle) * $offset, 6),
                $att->check_in_at->format('H:i:s').' WITA',
                $status,
                $isAtOutletNow,
            ];
        }

        return [null, null, '-', $status, $isAtOutletNow];
    }

    protected function formatOffice(?Outlet $office): ?array
    {
        if (! $office) {
            return null;
        }

        return [
            'id' => $office->id,
            'name' => $office->name,
            'code' => $office->code,
            'lat' => (float) $office->latitude,
            'lng' => (float) $office->longitude,
            'radius' => (int) $office->radius_meters,
        ];
    }

    /**
     * Format daftar gerai cabang dan corporate rekan aktif (beserta koordinat GPS) khusus mode Monitoring Pickup.
     *
     * @param  Collection<int, mixed>  $visitedOutletIds
     * @return array<int, array<string, mixed>>
     */
    protected function formatBranchOutlets(string $mode, Collection $visitedOutletIds): array
    {
        if ($mode !== 'pickup') {
            return [];
        }

        return Outlet::active()
            ->branches()
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->orderBy('type')
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'type', 'address', 'latitude', 'longitude', 'radius_meters', 'is_main_office'])
            ->map(function (Outlet $o) use ($visitedOutletIds): array {
                return [
                    'id' => $o->id,
                    'name' => $o->name,
                    'code' => $o->code,
                    'type' => $o->isCorporate() ? Outlet::TYPE_CORPORATE : Outlet::TYPE_GERAI,
                    'type_label' => $o->typeLabel(),
                    'address' => $o->address ?: '-',
                    'lat' => (float) $o->latitude,
                    'lng' => (float) $o->longitude,
                    'radius' => (int) $o->radius_meters,
                    'visited_today' => $visitedOutletIds->has($o->id),
                ];
            })
            ->values()
            ->all();
    }

    public function formatDuration(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes.' mnt';
        }
        $hours = intdiv($minutes, 60);
        $rem = $minutes % 60;

        return $rem > 0 ? "{$hours} jam {$rem} mnt" : "{$hours} jam";
    }
}
