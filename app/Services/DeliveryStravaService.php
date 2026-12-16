<?php

namespace App\Services;

use App\Models\CourierLocationLog;
use App\Models\GeofenceEvent;
use App\Models\Outlet;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Menganalisis aktivitas kurir Delivery layaknya pelacakan Strava:
 * mendeteksi titik penghentian otomatis di rute pengantaran, menghitung jarak jalan per segmen,
 * waktu bergerak (moving time), waktu berhenti (stopped time), dan kecepatan rata-rata.
 */
class DeliveryStravaService
{
    public const CLUSTER_RADIUS_METERS = 45.0;

    public const MIN_DWELL_SECONDS = 45;

    public const SINGLE_POINT_STOP_MIN_GAP_SEC = 75;

    public const SINGLE_POINT_STOP_MAX_GAP_SEC = 300;

    public const SINGLE_POINT_STOP_MAX_MOVE_METERS = 150.0;

    public const SPARSE_GAP_OSRM_METERS = 350.0;

    public function __construct(
        protected GeofencingService $geo,
        protected ?RoadRoutingService $roadRouter = null,
    ) {
        $this->roadRouter ??= app(RoadRoutingService::class);
    }

    /**
     * Susun ringkasan aktivitas Strava-style & daftar penghentian (splits) untuk 1 hari kerja.
     *
     * @param  Collection<int, GeofenceEvent>  $events
     * @param  Collection<int, CourierLocationLog>  $logs
     */
    public function analyzeDay(
        User $courier,
        string $dateKey,
        ?Outlet $office,
        ?Carbon $departedAt,
        Collection $events,
        Collection $logs,
        bool $isToday = false
    ): array {
        $empty = [
            'has_trip' => false,
            'departed_at' => $departedAt?->format('H:i:s'),
            'last_point_at' => null,
            'total_distance_km' => 0.0,
            'moving_minutes' => 0,
            'moving_formatted' => '0 mnt',
            'stopped_minutes' => 0,
            'stopped_formatted' => '0 mnt',
            'elapsed_minutes' => 0,
            'elapsed_formatted' => '0 mnt',
            'avg_speed_kmh' => 0.0,
            'max_speed_kmh' => 0.0,
            'stop_count' => 0,
            'splits' => [],
        ];

        $branchCheckins = $events
            ->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)
            ->sortBy('recorded_at')
            ->values();
        $branchCheckouts = $events
            ->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKOUT)
            ->keyBy('related_checkin_event_id');

        if ($departedAt === null && $branchCheckins->isEmpty()) {
            return $empty;
        }

        // Bangun aliran titik GPS yang terurut sejak keberangkatan keluar kantor.
        $trackLogs = $logs
            ->filter(fn (CourierLocationLog $l) => ! $departedAt || $l->recorded_at->gte($departedAt->copy()->subSeconds(5)))
            ->sortBy('recorded_at')
            ->values();

        if ($trackLogs->isEmpty() && $branchCheckins->isEmpty()) {
            return $empty;
        }

        $originLat = (float) ($office?->latitude ?? $trackLogs->first()?->latitude ?? 0);
        $originLng = (float) ($office?->longitude ?? $trackLogs->first()?->longitude ?? 0);
        $officeRadius = (float) ($office?->radius_meters ?? 50);

        $clusters = $this->detectStopClusters($trackLogs, $office, $officeRadius, $isToday);

        // Gabungkan check-in gerai resmi ke cluster terdekat agar nama gerai/corp tetap muncul bila mampir.
        foreach ($branchCheckins as $inEv) {
            if (! $inEv->outlet) {
                continue;
            }
            $outEv = $branchCheckouts->get($inEv->id);
            $matchedIdx = null;
            foreach ($clusters as $idx => $cl) {
                $d = $this->geo->calculateDistance($cl['lat'], $cl['lng'], (float) $inEv->outlet->latitude, (float) $inEv->outlet->longitude);
                if ($d <= max(65.0, (float) $inEv->outlet->radius_meters + 15.0)) {
                    $matchedIdx = $idx;
                    break;
                }
            }

            $evEnd = $outEv?->recorded_at ?? ($inEv->dwell_seconds ? $inEv->recorded_at->copy()->addSeconds((int) $inEv->dwell_seconds) : $inEv->recorded_at->copy()->addSeconds(60));
            if ($matchedIdx !== null) {
                $clusters[$matchedIdx]['outlet_name'] = $inEv->outlet->name;
                $clusters[$matchedIdx]['outlet_type'] = $inEv->outlet->typeLabel();
                $clusters[$matchedIdx]['outlet_id'] = $inEv->outlet->id;
            } else {
                $clusters[] = [
                    'lat' => (float) $inEv->outlet->latitude,
                    'lng' => (float) $inEv->outlet->longitude,
                    'arrived_at' => $inEv->recorded_at->copy(),
                    'departed_at' => $evEnd,
                    'dwell_seconds' => $outEv?->dwell_seconds ?? (int) ($inEv->dwell_seconds ?? 60),
                    'ongoing' => $outEv === null && $isToday,
                    'point_count' => 1,
                    'outlet_name' => $inEv->outlet->name,
                    'outlet_type' => $inEv->outlet->typeLabel(),
                    'outlet_id' => $inEv->outlet->id,
                ];
            }
        }

        usort($clusters, fn (array $a, array $b) => $a['arrived_at']->getTimestamp() <=> $b['arrived_at']->getTimestamp());

        $splits = [];
        $cumulativeMeters = 0.0;
        $totalMovingSeconds = 0;
        $totalStoppedSeconds = 0;
        $maxSpeedKmh = 0.0;

        $cursorLat = $originLat;
        $cursorLng = $originLng;
        $cursorName = $office?->name ?? 'Kantor Utama';
        $cursorTime = $departedAt?->copy() ?? ($trackLogs->first()?->recorded_at?->copy() ?? now());

        foreach ($clusters as $idx => $cl) {
            $seq = $idx + 1;
            $arrivedAt = $cl['arrived_at'];
            $stopDepartAt = $cl['departed_at'];

            $seg = $this->measureTrackSegment(
                $trackLogs,
                $cursorLat,
                $cursorLng,
                $cursorTime,
                $cl['lat'],
                $cl['lng'],
                $arrivedAt
            );

            $legMeters = $seg['meters'];
            $legMovingSec = $seg['seconds'];
            $maxSpeedKmh = max($maxSpeedKmh, $seg['max_speed_kmh']);

            // Jika perpindahan >= 150m namun stempel waktu berdekatan (<60s), pakai estimasi rute wajar agar durasi bergerak tidak 0.
            if ($legMovingSec < 60 && $legMeters >= 150) {
                $legMovingSec = $seg['osrm_duration_s'] > 0
                    ? (int) round($seg['osrm_duration_s'])
                    : max(60, (int) round(($legMeters / 1000) / 25 * 3600));
            }

            $cumulativeMeters += $legMeters;
            $totalMovingSeconds += $legMovingSec;
            $dwellSec = max(0, (int) $cl['dwell_seconds']);
            $totalStoppedSeconds += $dwellSec;

            $legKm = round($legMeters / 1000, 2);
            $cumKm = round($cumulativeMeters / 1000, 2);
            $legTravelMins = $legMovingSec > 0 ? max(1, (int) round($legMovingSec / 60)) : 0;
            $dwellMins = $dwellSec > 0 ? max(1, (int) ceil($dwellSec / 60)) : 0;
            $legAvgSpeed = $legMovingSec > 0 && $legMeters >= 30
                ? round(($legMeters / 1000) / ($legMovingSec / 3600), 1)
                : 0.0;

            $stopLabel = $cl['outlet_name']
                ? $cl['outlet_name']
                : "Penghentian #{$seq} (Titik Antar)";

            $splits[] = [
                'seq' => $seq,
                'task_id' => null,
                'task_number' => 'STOP-'.str_pad((string) $seq, 2, '0', STR_PAD_LEFT),
                'task_title' => $stopLabel,
                'outlet_id' => $cl['outlet_id'] ?? null,
                'outlet_name' => $stopLabel,
                'outlet_type' => $cl['outlet_type'] ?? 'Titik Pengantaran',
                'origin_name' => $cursorName,
                'lat' => round((float) $cl['lat'], 6),
                'lng' => round((float) $cl['lng'], 6),
                'has_checkin' => true,
                'is_legacy_visit' => false,
                'is_strava_stop' => true,
                'checkin_at' => $arrivedAt,
                'checkin_time' => $arrivedAt->format('H:i:s'),
                'checkout_time' => ($cl['ongoing'] && $isToday) ? 'Sedang berhenti' : $stopDepartAt->format('H:i:s'),
                'dwell_minutes' => $dwellMins,
                'dwell_label' => $this->formatDuration($dwellMins),
                'distance_km' => $legKm,
                'cumulative_distance_km' => $cumKm,
                'travel_minutes' => $legTravelMins,
                'travel_label' => $this->formatDuration($legTravelMins),
                'avg_speed_kmh' => min(110.0, $legAvgSpeed),
                'status_label' => ($cl['ongoing'] && $isToday) ? 'Berhenti di Lokasi Antar' : 'Penghentian Selesai',
                'status_badge' => ($cl['ongoing'] && $isToday) ? 'badge-orange' : 'badge-success',
                'sort_key' => $arrivedAt->format('Y-m-d H:i:s').'-'.$seq,
            ];

            $cursorLat = (float) $cl['lat'];
            $cursorLng = (float) $cl['lng'];
            $cursorName = $stopLabel;
            $cursorTime = $stopDepartAt->copy();
        }

        // Hitung sisa perjalanan bergerak setelah penghentian terakhir hingga posisi GPS terkini.
        $lastLog = $trackLogs->last();
        if ($lastLog && $lastLog->recorded_at->gt($cursorTime)) {
            $tail = $this->measureTrackSegment(
                $trackLogs,
                $cursorLat,
                $cursorLng,
                $cursorTime,
                (float) $lastLog->latitude,
                (float) $lastLog->longitude,
                $lastLog->recorded_at
            );
            $cumulativeMeters += $tail['meters'];
            $totalMovingSeconds += $tail['seconds'];
            $maxSpeedKmh = max($maxSpeedKmh, $tail['max_speed_kmh']);
        }

        $totalKm = round($cumulativeMeters / 1000, 2);
        $movingMinutes = $totalMovingSeconds > 0 ? max(1, (int) round($totalMovingSeconds / 60)) : 0;
        $stoppedMinutes = $totalStoppedSeconds > 0 ? max(1, (int) round($totalStoppedSeconds / 60)) : 0;

        $firstTime = $departedAt ?? $trackLogs->first()?->recorded_at;
        $lastTime = $lastLog?->recorded_at ?? (! empty($clusters) ? end($clusters)['departed_at'] : $firstTime);
        $elapsedSeconds = ($firstTime && $lastTime && $lastTime->gte($firstTime))
            ? (int) $firstTime->diffInSeconds($lastTime, false)
            : ($totalMovingSeconds + $totalStoppedSeconds);
        $elapsedMinutes = $elapsedSeconds > 0 ? max(1, (int) round($elapsedSeconds / 60)) : 0;

        $avgSpeedKmh = ($totalMovingSeconds > 0 && $cumulativeMeters >= 50)
            ? min(110.0, round(($cumulativeMeters / 1000) / ($totalMovingSeconds / 3600), 1))
            : 0.0;

        return [
            'has_trip' => true,
            'departed_at' => $firstTime?->format('H:i:s'),
            'last_point_at' => $lastTime?->format('H:i:s'),
            'total_distance_km' => $totalKm,
            'moving_minutes' => $movingMinutes,
            'moving_formatted' => $this->formatDuration($movingMinutes),
            'stopped_minutes' => $stoppedMinutes,
            'stopped_formatted' => $this->formatDuration($stoppedMinutes),
            'elapsed_minutes' => $elapsedMinutes,
            'elapsed_formatted' => $this->formatDuration($elapsedMinutes),
            'avg_speed_kmh' => $avgSpeedKmh,
            'max_speed_kmh' => round(min(110.0, $maxSpeedKmh), 1),
            'stop_count' => count($splits),
            'splits' => $splits,
        ];
    }

    /**
     * Deteksi kluster diam (>= 45 detik dalam radius 45 m di luar Kantor Utama).
     *
     * @param  Collection<int, CourierLocationLog>  $trackLogs
     * @return array<int, array<string, mixed>>
     */
    protected function detectStopClusters(Collection $trackLogs, ?Outlet $office, float $officeRadius, bool $isToday): array
    {
        if ($trackLogs->isEmpty()) {
            return [];
        }

        $clusters = [];
        $cur = null;

        $finalizeCluster = function (array $cluster, ?CourierLocationLog $nextLog) use (&$clusters, $office, $officeRadius, $isToday) {
            if ($office) {
                $distToOffice = $this->geo->calculateDistance($cluster['lat'], $cluster['lng'], (float) $office->latitude, (float) $office->longitude);
                if ($distToOffice <= ($officeRadius + 20.0)) {
                    return;
                }
            }

            $durSec = (int) $cluster['start']->diffInSeconds($cluster['end'], false);
            $gapToNext = $nextLog ? (int) $cluster['end']->diffInSeconds($nextLog->recorded_at, false) : 0;
            $moveToNext = $nextLog
                ? $this->geo->calculateDistance($cluster['lat'], $cluster['lng'], (float) $nextLog->latitude, (float) $nextLog->longitude)
                : 0.0;

            $isMultiPointStop = $cluster['n'] >= 2 && $durSec >= self::MIN_DWELL_SECONDS;
            $isBriefSingleStop = $cluster['n'] === 1
                && $nextLog !== null
                && $gapToNext >= self::SINGLE_POINT_STOP_MIN_GAP_SEC
                && $gapToNext <= self::SINGLE_POINT_STOP_MAX_GAP_SEC
                && $moveToNext <= self::SINGLE_POINT_STOP_MAX_MOVE_METERS;

            if (! $isMultiPointStop && ! $isBriefSingleStop) {
                return;
            }

            $departed = $isBriefSingleStop && $nextLog
                ? $nextLog->recorded_at->copy()->subSeconds(10)
                : $cluster['end']->copy();
            $dwellSec = $isBriefSingleStop
                ? max(self::MIN_DWELL_SECONDS, $gapToNext - 10)
                : $durSec;

            $clusters[] = [
                'lat' => $cluster['lat_sum'] / $cluster['n'],
                'lng' => $cluster['lng_sum'] / $cluster['n'],
                'arrived_at' => $cluster['start']->copy(),
                'departed_at' => $departed,
                'dwell_seconds' => $dwellSec,
                'ongoing' => $nextLog === null && $isToday && $cluster['end']->gt(now()->subMinutes(10)),
                'point_count' => $cluster['n'],
                'outlet_name' => null,
                'outlet_type' => 'Titik Pengantaran',
                'outlet_id' => null,
            ];
        };

        foreach ($trackLogs as $log) {
            if (! $cur) {
                $cur = [
                    'lat' => (float) $log->latitude,
                    'lng' => (float) $log->longitude,
                    'lat_sum' => (float) $log->latitude,
                    'lng_sum' => (float) $log->longitude,
                    'start' => $log->recorded_at,
                    'end' => $log->recorded_at,
                    'n' => 1,
                ];
                continue;
            }

            $d = $this->geo->calculateDistance($cur['lat'], $cur['lng'], (float) $log->latitude, (float) $log->longitude);
            if ($d <= self::CLUSTER_RADIUS_METERS) {
                $cur['n']++;
                $cur['lat_sum'] += (float) $log->latitude;
                $cur['lng_sum'] += (float) $log->longitude;
                $cur['lat'] = $cur['lat_sum'] / $cur['n'];
                $cur['lng'] = $cur['lng_sum'] / $cur['n'];
                $cur['end'] = $log->recorded_at;
            } else {
                $finalizeCluster($cur, $log);
                $cur = [
                    'lat' => (float) $log->latitude,
                    'lng' => (float) $log->longitude,
                    'lat_sum' => (float) $log->latitude,
                    'lng_sum' => (float) $log->longitude,
                    'start' => $log->recorded_at,
                    'end' => $log->recorded_at,
                    'n' => 1,
                ];
            }
        }

        if ($cur) {
            $finalizeCluster($cur, null);
        }

        return $clusters;
    }

    /**
     * Hitung jarak tempuh, waktu bergerak, dan kecepatan puncak antar dua waktu pada alur GPS.
     *
     * @param  Collection<int, CourierLocationLog>  $trackLogs
     * @return array{meters: float, seconds: int, max_speed_kmh: float, osrm_duration_s: float}
     */
    protected function measureTrackSegment(
        Collection $trackLogs,
        float $fromLat,
        float $fromLng,
        Carbon $fromTime,
        float $toLat,
        float $toLng,
        Carbon $toTime
    ): array {
        if ($toTime->lt($fromTime)) {
            return ['meters' => 0.0, 'seconds' => 0, 'max_speed_kmh' => 0.0, 'osrm_duration_s' => 0.0];
        }

        $slice = $trackLogs->filter(
            fn (CourierLocationLog $l) => $l->recorded_at->gte($fromTime) && $l->recorded_at->lte($toTime)
        )->values();

        $totalSec = max(0, (int) $fromTime->diffInSeconds($toTime, false));
        $maxSpeed = 0.0;
        $osrmDurationS = 0.0;

        if ($slice->isEmpty()) {
            $straight = $this->geo->calculateDistance($fromLat, $fromLng, $toLat, $toLng);
            $meters = $straight;
            $road = $this->roadRouter->getSegmentRouteMetrics($fromLat, $fromLng, $toLat, $toLng);
            if ($road && ($road['distance_m'] ?? 0) >= $straight * 0.9) {
                $meters = (float) $road['distance_m'];
                $osrmDurationS = (float) ($road['duration_s'] ?? 0);
            }

            if ($totalSec > 0 && $meters >= 30) {
                $spd = ($meters / 1000) / ($totalSec / 3600);
                if ($spd <= 110.0) {
                    $maxSpeed = $spd;
                }
            }

            return [
                'meters' => $meters,
                'seconds' => $totalSec,
                'max_speed_kmh' => $maxSpeed,
                'osrm_duration_s' => $osrmDurationS,
            ];
        }

        $totalMeters = 0.0;
        $prevLat = $fromLat;
        $prevLng = $fromLng;
        $prevAt = $fromTime;

        foreach ($slice as $pt) {
            $stepDist = $this->geo->calculateDistance($prevLat, $prevLng, (float) $pt->latitude, (float) $pt->longitude);
            $stepSec = max(0, (int) $prevAt->diffInSeconds($pt->recorded_at, false));

            if ($stepDist > self::SPARSE_GAP_OSRM_METERS) {
                $road = $this->roadRouter->getSegmentRouteMetrics($prevLat, $prevLng, (float) $pt->latitude, (float) $pt->longitude);
                if ($road && ($road['distance_m'] ?? 0) >= $stepDist * 0.9) {
                    $stepDist = (float) $road['distance_m'];
                    $osrmDurationS += (float) ($road['duration_s'] ?? 0);
                }
            }

            $totalMeters += $stepDist;
            if ($stepSec >= 5 && $stepDist >= 15) {
                $spd = ($stepDist / 1000) / ($stepSec / 3600);
                if ($spd <= 110.0) {
                    $maxSpeed = max($maxSpeed, $spd);
                }
            }

            $prevLat = (float) $pt->latitude;
            $prevLng = (float) $pt->longitude;
            $prevAt = $pt->recorded_at;
        }

        $endDist = $this->geo->calculateDistance($prevLat, $prevLng, $toLat, $toLng);
        if ($endDist > self::SPARSE_GAP_OSRM_METERS) {
            $road = $this->roadRouter->getSegmentRouteMetrics($prevLat, $prevLng, $toLat, $toLng);
            if ($road && ($road['distance_m'] ?? 0) >= $endDist * 0.9) {
                $endDist = (float) $road['distance_m'];
                $osrmDurationS += (float) ($road['duration_s'] ?? 0);
            }
        }
        $totalMeters += $endDist;

        return [
            'meters' => $totalMeters,
            'seconds' => $totalSec,
            'max_speed_kmh' => $maxSpeed,
            'osrm_duration_s' => $osrmDurationS,
        ];
    }

    protected function formatDuration(int $minutes): string
    {
        if ($minutes <= 0) {
            return '0 mnt';
        }
        if ($minutes < 60) {
            return $minutes.' mnt';
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return $m > 0 ? "{$h} jam {$m} mnt" : "{$h} jam";
    }
}
