<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Mengubah rangkaian titik koordinat mentah menjadi jalur polyline yang mengikuti alur jalan raya (OSRM)
 * dengan caching per-segmen persisten agar peta live & cetak PDF cepat tanpa menarik garis lurus.
 */
class RoadRoutingService
{
    public const MAX_SEGMENT_BATCH = 18;

    public const SIMPLIFY_MIN_GPS_GAP_METERS = 80;

    public const MIN_ROUTABLE_METERS = 25;

    public const MAX_ROUTABLE_METERS = 150000;

    public function __construct(protected GeofencingService $geo) {}

    public function getSegmentRouteMetrics(float $lat1, float $lng1, float $lat2, float $lng2): ?array
    {
        if (! config('services.osrm.enabled', true)) {
            return null;
        }

        $baseUrl = rtrim((string) config('services.osrm.base_url', 'https://router.project-osrm.org'), '/');
        if ($baseUrl === '') {
            return null;
        }

        $dist = $this->geo->calculateDistance($lat1, $lng1, $lat2, $lng2);
        if ($dist < self::MIN_ROUTABLE_METERS || $dist > self::MAX_ROUTABLE_METERS) {
            return null;
        }

        $key = $this->segmentCacheKey($lat1, $lng1, $lat2, $lng2);
        $cached = Cache::get($key);

        if (! is_array($cached) || ! isset($cached['status'])) {
            $waypoints = [
                ['lat' => $lat1, 'lng' => $lng1, 'time' => '', 'kind' => 'anchor'],
                ['lat' => $lat2, 'lng' => $lng2, 'time' => '', 'kind' => 'anchor'],
            ];
            $resolved = [];
            $segmentKeys = [0 => $key];
            $this->resolveAndCacheChunk($waypoints, [0], $segmentKeys, $resolved, $baseUrl);
            $cached = Cache::get($key);
        }

        if (! is_array($cached) || ($cached['status'] ?? null) !== 'ok') {
            return null;
        }

        $distanceMeters = (float) ($cached['distance_m'] ?? 0);
        $durationSeconds = (float) ($cached['duration_s'] ?? 0);
        if ($distanceMeters <= 0) {
            return null;
        }

        return [
            'distance_m' => $distanceMeters,
            'distance_km' => round($distanceMeters / 1000, 3),
            'duration_s' => $durationSeconds,
            'duration_minutes' => $durationSeconds > 0 ? max(1, (int) round($durationSeconds / 60)) : 0,
            'coords' => $cached['coords'] ?? [],
        ];
    }

    /**
     * @param  array<int, array{lat: float, lng: float, time: string, kind: string}>  $points
     * @return array<int, array{lat: float, lng: float, time: string, kind: string}>
     */
    public function snapWaypointsToRoads(array $points): array
    {
        if (count($points) < 2 || ! config('services.osrm.enabled', true)) {
            return $points;
        }

        $baseUrl = rtrim((string) config('services.osrm.base_url', 'https://router.project-osrm.org'), '/');
        if ($baseUrl === '') {
            return $points;
        }

        $waypoints = $this->simplifyWaypoints($points);
        if (count($waypoints) < 2) {
            return $points;
        }

        $segmentCount = count($waypoints) - 1;
        $resolvedSegments = [];
        $missingIndices = [];
        $segmentKeys = [];

        for ($i = 0; $i < $segmentCount; $i++) {
            $a = $waypoints[$i];
            $b = $waypoints[$i + 1];
            $dist = $this->geo->calculateDistance((float) $a['lat'], (float) $a['lng'], (float) $b['lat'], (float) $b['lng']);

            if ($dist < self::MIN_ROUTABLE_METERS || $dist > self::MAX_ROUTABLE_METERS) {
                $resolvedSegments[$i] = [];
                continue;
            }

            $key = $this->segmentCacheKey((float) $a['lat'], (float) $a['lng'], (float) $b['lat'], (float) $b['lng']);
            $segmentKeys[$i] = $key;
            $cached = Cache::get($key);

            if (is_array($cached) && isset($cached['status'])) {
                $resolvedSegments[$i] = $cached['status'] === 'ok' ? ($cached['coords'] ?? []) : [];
            } else {
                $missingIndices[] = $i;
            }
        }

        if (! empty($missingIndices)) {
            foreach ($this->groupContiguousRuns($missingIndices) as $run) {
                foreach (array_chunk($run, self::MAX_SEGMENT_BATCH) as $chunk) {
                    $this->resolveAndCacheChunk($waypoints, $chunk, $segmentKeys, $resolvedSegments, $baseUrl);
                }
            }
        }

        return $this->assembleSnappedPolyline($waypoints, $resolvedSegments);
    }

    /**
     * Pertahankan titik anchor (kantor, keberangkatan, gerai/corp, tugas, live) sambil menyederhanakan
     * breadcrumb GPS yang terlalu rapat agar OSRM tidak memicu belokan balik artifisial.
     *
     * @param  array<int, array{lat: float, lng: float, time: string, kind: string}>  $points
     * @return array<int, array{lat: float, lng: float, time: string, kind: string}>
     */
    protected function simplifyWaypoints(array $points): array
    {
        $total = count($points);
        if ($total <= 2) {
            return array_values($points);
        }

        $kept = [];
        foreach ($points as $idx => $pt) {
            $isBoundary = $idx === 0 || $idx === $total - 1;
            $isAnchor = ($pt['kind'] ?? 'gps') !== 'gps';

            if ($isBoundary || $isAnchor || empty($kept)) {
                $kept[] = $pt;
                continue;
            }

            $prev = $kept[count($kept) - 1];
            $dist = $this->geo->calculateDistance((float) $prev['lat'], (float) $prev['lng'], (float) $pt['lat'], (float) $pt['lng']);
            if ($dist >= self::SIMPLIFY_MIN_GPS_GAP_METERS) {
                $kept[] = $pt;
            }
        }

        return $kept;
    }

    /**
     * @param  array<int, int>  $indices
     * @return array<int, array<int, int>>
     */
    protected function groupContiguousRuns(array $indices): array
    {
        $runs = [];
        $current = [];

        foreach ($indices as $idx) {
            if (empty($current) || $idx === $current[count($current) - 1] + 1) {
                $current[] = $idx;
            } else {
                $runs[] = $current;
                $current = [$idx];
            }
        }

        if (! empty($current)) {
            $runs[] = $current;
        }

        return $runs;
    }

    /**
     * @param  array<int, array{lat: float, lng: float, time: string, kind: string}>  $waypoints
     * @param  array<int, int>  $chunkSegIndices
     * @param  array<int, string>  $segmentKeys
     * @param  array<int, array<int, array{lat: float, lng: float}>>  $resolvedSegments
     */
    protected function resolveAndCacheChunk(
        array $waypoints,
        array $chunkSegIndices,
        array $segmentKeys,
        array &$resolvedSegments,
        string $baseUrl
    ): void {
        $startIdx = $chunkSegIndices[0];
        $endIdx = $chunkSegIndices[count($chunkSegIndices) - 1] + 1;

        $coordParts = [];
        for ($w = $startIdx; $w <= $endIdx; $w++) {
            $coordParts[] = round((float) $waypoints[$w]['lng'], 6).','.round((float) $waypoints[$w]['lat'], 6);
        }

        $url = $baseUrl.'/route/v1/driving/'.implode(';', $coordParts);
        $timeout = max(1, (int) config('services.osrm.timeout_seconds', 4));

        try {
            $response = Http::timeout($timeout)
                ->connectTimeout(min(2, $timeout))
                ->acceptJson()
                ->withUserAgent('PT-HSM-CourierMonitor/1.0')
                ->get($url, [
                    'overview' => 'full',
                    'steps' => 'true',
                    'geometries' => 'geojson',
                    'continue_straight' => 'false',
                ]);

            if (! $response->ok() || $response->json('code') !== 'Ok') {
                $this->markChunkFailed($chunkSegIndices, $segmentKeys, $resolvedSegments);
                return;
            }

            $legs = $response->json('routes.0.legs', []);
            if (count($legs) === count($chunkSegIndices)) {
                foreach ($chunkSegIndices as $offset => $segIdx) {
                    $leg = $legs[$offset] ?? [];
                    $coords = $this->extractLegCoordinates($leg);
                    $resolvedSegments[$segIdx] = $coords;
                    Cache::put($segmentKeys[$segIdx], [
                        'status' => 'ok',
                        'coords' => $coords,
                        'distance_m' => (float) ($leg['distance'] ?? 0),
                        'duration_s' => (float) ($leg['duration'] ?? 0),
                    ], now()->addDays(7));
                }

                return;
            }

            // Fallback jika OSRM hanya mengembalikan geometry gabungan pada chunk ber-2 titik.
            $fullCoords = $response->json('routes.0.geometry.coordinates', []);
            if (count($chunkSegIndices) === 1 && is_array($fullCoords) && ! empty($fullCoords)) {
                $segIdx = $chunkSegIndices[0];
                $coords = $this->convertGeoJsonCoordinates($fullCoords);
                $resolvedSegments[$segIdx] = $coords;
                Cache::put($segmentKeys[$segIdx], [
                    'status' => 'ok',
                    'coords' => $coords,
                    'distance_m' => (float) $response->json('routes.0.distance', 0),
                    'duration_s' => (float) $response->json('routes.0.duration', 0),
                ], now()->addDays(7));

                return;
            }

            $this->markChunkFailed($chunkSegIndices, $segmentKeys, $resolvedSegments);
        } catch (\Throwable) {
            $this->markChunkFailed($chunkSegIndices, $segmentKeys, $resolvedSegments);
        }
    }

    /**
     * @param  array<int, int>  $chunkSegIndices
     * @param  array<int, string>  $segmentKeys
     * @param  array<int, array<int, array{lat: float, lng: float}>>  $resolvedSegments
     */
    protected function markChunkFailed(array $chunkSegIndices, array $segmentKeys, array &$resolvedSegments): void
    {
        foreach ($chunkSegIndices as $segIdx) {
            $resolvedSegments[$segIdx] = [];
            Cache::put($segmentKeys[$segIdx], ['status' => 'fail', 'coords' => []], now()->addMinutes(2));
        }
    }

    /**
     * @param  array<string, mixed>  $leg
     * @return array<int, array{lat: float, lng: float}>
     */
    protected function extractLegCoordinates(array $leg): array
    {
        $steps = $leg['steps'] ?? [];
        $rawPairs = [];

        foreach ($steps as $step) {
            $stepCoords = $step['geometry']['coordinates'] ?? [];
            if (! is_array($stepCoords)) {
                continue;
            }
            foreach ($stepCoords as $pair) {
                $rawPairs[] = $pair;
            }
        }

        return $this->convertGeoJsonCoordinates($rawPairs);
    }

    /**
     * @param  array<int, mixed>  $pairs
     * @return array<int, array{lat: float, lng: float}>
     */
    protected function convertGeoJsonCoordinates(array $pairs): array
    {
        $coords = [];
        foreach ($pairs as $pair) {
            if (! is_array($pair) || count($pair) < 2) {
                continue;
            }
            $lat = round((float) $pair[1], 6);
            $lng = round((float) $pair[0], 6);

            if (! empty($coords)) {
                $last = $coords[count($coords) - 1];
                if ($last['lat'] === $lat && $last['lng'] === $lng) {
                    continue;
                }
            }

            $coords[] = ['lat' => $lat, 'lng' => $lng];
        }

        return $coords;
    }

    /**
     * @param  array<int, array{lat: float, lng: float, time: string, kind: string}>  $waypoints
     * @param  array<int, array<int, array{lat: float, lng: float}>>  $resolvedSegments
     * @return array<int, array{lat: float, lng: float, time: string, kind: string}>
     */
    protected function assembleSnappedPolyline(array $waypoints, array $resolvedSegments): array
    {
        $out = [$waypoints[0]];
        $segmentCount = count($waypoints) - 1;

        for ($i = 0; $i < $segmentCount; $i++) {
            $a = $waypoints[$i];
            $b = $waypoints[$i + 1];
            $roadCoords = $resolvedSegments[$i] ?? [];

            foreach ($roadCoords as $rc) {
                $prev = $out[count($out) - 1];
                if ($this->geo->calculateDistance((float) $prev['lat'], (float) $prev['lng'], (float) $rc['lat'], (float) $rc['lng']) < 3) {
                    continue;
                }
                if ($this->geo->calculateDistance((float) $rc['lat'], (float) $rc['lng'], (float) $b['lat'], (float) $b['lng']) < 3) {
                    continue;
                }
                $out[] = [
                    'lat' => (float) $rc['lat'],
                    'lng' => (float) $rc['lng'],
                    'time' => $a['time'],
                    'kind' => 'road',
                ];
            }

            $out[] = $b;
        }

        return $out;
    }

    protected function segmentCacheKey(float $lat1, float $lng1, float $lat2, float $lng2): string
    {
        return sprintf(
            'osrm_seg:v2:%.5f,%.5f:%.5f,%.5f',
            $lat1,
            $lng1,
            $lat2,
            $lng2
        );
    }
}
