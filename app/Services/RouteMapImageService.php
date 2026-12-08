<?php

namespace App\Services;

use Illuminate\Support\Facades\File;

/**
 * Merender gambar PNG peta rute perjalanan kurir untuk kebutuhan Print & Ekspor PDF DomPDF.
 * Menggunakan Web Mercator OSM/Carto tile cache + fallback grid koordinat bersih bila offline/test.
 */
class RouteMapImageService
{
    public const WIDTH = 920;
    public const HEIGHT = 380;

    public function renderRoutePngDataUri(array $mapData, float $totalKm = 0.0): string
    {
        if (! extension_loaded('gd') || ! function_exists('imagecreatetruecolor')) {
            return '';
        }

        $im = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imageantialias($im, true);

        $bgColor = imagecolorallocate($im, 241, 245, 249);
        $gridColor = imagecolorallocate($im, 203, 213, 225);
        $white = imagecolorallocate($im, 255, 255, 255);
        $navy = imagecolorallocate($im, 14, 30, 54);
        $orange = imagecolorallocate($im, 234, 88, 12);
        $slate = imagecolorallocate($im, 71, 85, 105);
        $borderCol = imagecolorallocate($im, 148, 163, 184);

        imagefill($im, 0, 0, $bgColor);

        $office = $mapData['office'] ?? null;
        $polyline = $mapData['polyline'] ?? [];
        $stops = $mapData['stops'] ?? [];

        $allPoints = [];
        if ($office && isset($office['lat'], $office['lng'])) {
            $allPoints[] = [(float) $office['lat'], (float) $office['lng']];
        }
        foreach ($polyline as $pt) {
            $allPoints[] = [(float) $pt['lat'], (float) $pt['lng']];
        }
        foreach ($stops as $st) {
            if (isset($st['lat'], $st['lng'])) {
                $allPoints[] = [(float) $st['lat'], (float) $st['lng']];
            }
        }

        if (empty($allPoints)) {
            $allPoints[] = [-0.502106, 117.153709];
        }

        [$zoom, $centerX, $centerY] = $this->fitViewport($allPoints);

        // Coba gambar tile peta jalan Carto Voyager di produksi; di unit test/offline gunakan kanvas grid bersih.
        $tilesRendered = false;
        if (! app()->runningUnitTests() && function_exists('curl_init')) {
            $tilesRendered = $this->drawBasemapTiles($im, $zoom, $centerX, $centerY);
        }

        if (! $tilesRendered) {
            for ($gx = 40; $gx < self::WIDTH; $gx += 40) {
                imageline($im, $gx, 0, $gx, self::HEIGHT, $gridColor);
            }
            for ($gy = 40; $gy < self::HEIGHT; $gy += 40) {
                imageline($im, 0, $gy, self::WIDTH, $gy, $gridColor);
            }
        }

        // Gambar garis rute polyline (jika ada >= 2 titik; jika hanya ada stops, hubungkan antar stops).
        $routeCoords = ! empty($polyline) ? $polyline : $stops;
        if (count($routeCoords) >= 2) {
            for ($i = 1; $i < count($routeCoords); $i++) {
                [$x1, $y1] = $this->worldToCanvas((float) $routeCoords[$i - 1]['lat'], (float) $routeCoords[$i - 1]['lng'], $zoom, $centerX, $centerY);
                [$x2, $y2] = $this->worldToCanvas((float) $routeCoords[$i]['lat'], (float) $routeCoords[$i]['lng'], $zoom, $centerX, $centerY);
                $this->drawThickLine($im, $x1, $y1, $x2, $y2, 7, $white);
            }
            for ($i = 1; $i < count($routeCoords); $i++) {
                [$x1, $y1] = $this->worldToCanvas((float) $routeCoords[$i - 1]['lat'], (float) $routeCoords[$i - 1]['lng'], $zoom, $centerX, $centerY);
                [$x2, $y2] = $this->worldToCanvas((float) $routeCoords[$i]['lat'], (float) $routeCoords[$i]['lng'], $zoom, $centerX, $centerY);
                $this->drawThickLine($im, $x1, $y1, $x2, $y2, 4, $orange);
            }
        }

        // Marker Kantor Utama ("K")
        if ($office && isset($office['lat'], $office['lng'])) {
            [$ox, $oy] = $this->worldToCanvas((float) $office['lat'], (float) $office['lng'], $zoom, $centerX, $centerY);
            $this->drawNumberedPin($im, $ox, $oy, 'K', $navy, $white, 13);
        }

        // Marker Kunjungan Berurutan ("1", "2", "3", ...)
        foreach ($stops as $st) {
            if (! isset($st['lat'], $st['lng'])) {
                continue;
            }
            [$sx, $sy] = $this->worldToCanvas((float) $st['lat'], (float) $st['lng'], $zoom, $centerX, $centerY);
            $this->drawNumberedPin($im, $sx, $sy, (string) ($st['seq'] ?? ''), $orange, $white, 13);
        }

        // Kotak legenda ringkas di pojok kiri bawah agar jelas dibaca pada hasil cetak PDF.
        imagefilledrectangle($im, 12, self::HEIGHT - 42, 340, self::HEIGHT - 12, $white);
        imagerectangle($im, 12, self::HEIGHT - 42, 340, self::HEIGHT - 12, $borderCol);
        imagestring($im, 3, 20, self::HEIGHT - 34, 'K: Kantor | 1..N: Urutan Kunjungan | Total: '.number_format($totalKm, 2).' km', $navy);
        if (! $tilesRendered) {
            imagestring($im, 2, self::WIDTH - 210, self::HEIGHT - 22, 'Proyeksi Koordinat Rute GPS HSM', $slate);
        }

        imagerectangle($im, 0, 0, self::WIDTH - 1, self::HEIGHT - 1, $borderCol);

        ob_start();
        imagepng($im);
        $png = ob_get_clean();
        imagedestroy($im);

        return $png ? 'data:image/png;base64,'.base64_encode($png) : '';
    }

    protected function fitViewport(array $points): array
    {
        $minLat = min(array_column($points, 0));
        $maxLat = max(array_column($points, 0));
        $minLng = min(array_column($points, 1));
        $maxLng = max(array_column($points, 1));

        $centerLat = ($minLat + $maxLat) / 2;
        $centerLng = ($minLng + $maxLng) / 2;

        $chosenZoom = 14;
        for ($z = 15; $z >= 10; $z--) {
            [$xMin, $yMin] = $this->latLngToWorldPx($maxLat, $minLng, $z);
            [$xMax, $yMax] = $this->latLngToWorldPx($minLat, $maxLng, $z);
            $spanW = abs($xMax - $xMin);
            $spanH = abs($yMax - $yMin);
            if ($spanW <= (self::WIDTH - 120) && $spanH <= (self::HEIGHT - 110)) {
                $chosenZoom = $z;
                break;
            }
            $chosenZoom = $z;
        }

        [$cx, $cy] = $this->latLngToWorldPx($centerLat, $centerLng, $chosenZoom);

        return [$chosenZoom, $cx, $cy];
    }

    protected function latLngToWorldPx(float $lat, float $lng, int $zoom): array
    {
        $scale = 256 * (2 ** $zoom);
        $x = (($lng + 180.0) / 360.0) * $scale;
        $sinLat = sin(deg2rad(max(-85.0, min(85.0, $lat))));
        $y = (0.5 - log((1 + $sinLat) / (1 - $sinLat)) / (4 * M_PI)) * $scale;

        return [$x, $y];
    }

    protected function worldToCanvas(float $lat, float $lng, int $zoom, float $centerX, float $centerY): array
    {
        [$wx, $wy] = $this->latLngToWorldPx($lat, $lng, $zoom);

        return [
            (int) round($wx - $centerX + (self::WIDTH / 2)),
            (int) round($wy - $centerY + (self::HEIGHT / 2)),
        ];
    }

    protected function drawBasemapTiles($im, int $zoom, float $centerX, float $centerY): bool
    {
        $topLeftX = $centerX - (self::WIDTH / 2);
        $topLeftY = $centerY - (self::HEIGHT / 2);
        $tileMinX = (int) floor($topLeftX / 256);
        $tileMaxX = (int) floor(($topLeftX + self::WIDTH) / 256);
        $tileMinY = (int) floor($topLeftY / 256);
        $tileMaxY = (int) floor(($topLeftY + self::HEIGHT) / 256);
        $maxIdx = (2 ** $zoom) - 1;

        $cacheDir = storage_path('app/map_tile_cache');
        if (! is_dir($cacheDir)) {
            @mkdir($cacheDir, 0755, true);
        }

        $loadedAny = false;
        for ($tx = $tileMinX; $tx <= $tileMaxX; $tx++) {
            for ($ty = $tileMinY; $ty <= $tileMaxY; $ty++) {
                if ($tx < 0 || $ty < 0 || $tx > $maxIdx || $ty > $maxIdx) {
                    continue;
                }
                $tileData = $this->fetchTilePng($zoom, $tx, $ty, $cacheDir);
                if (! $tileData) {
                    continue;
                }
                $tileIm = @imagecreatefromstring($tileData);
                if ($tileIm !== false) {
                    $destX = (int) round(($tx * 256) - $topLeftX);
                    $destY = (int) round(($ty * 256) - $topLeftY);
                    imagecopy($im, $tileIm, $destX, $destY, 0, 0, imagesx($tileIm), imagesy($tileIm));
                    imagedestroy($tileIm);
                    $loadedAny = true;
                }
            }
        }

        return $loadedAny;
    }

    protected function fetchTilePng(int $z, int $x, int $y, string $cacheDir): ?string
    {
        $cacheFile = "{$cacheDir}/{$z}_{$x}_{$y}.png";
        if (File::exists($cacheFile) && (time() - File::lastModified($cacheFile)) < 604800) {
            return File::get($cacheFile);
        }

        $url = "https://a.basemaps.cartocdn.com/rastertiles/voyager/{$z}/{$x}/{$y}.png";
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_USERAGENT => 'PT-HSM-CourierMonitor/1.0',
        ]);
        $data = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code === 200 && is_string($data) && strlen($data) > 100) {
            @File::put($cacheFile, $data);

            return $data;
        }

        return null;
    }

    protected function drawThickLine($im, int $x1, int $y1, int $x2, int $y2, int $thickness, int $color): void
    {
        imagesetthickness($im, $thickness);
        imageline($im, $x1, $y1, $x2, $y2, $color);
        imagesetthickness($im, 1);
    }

    protected function drawNumberedPin($im, int $cx, int $cy, string $label, int $fillColor, int $textColor, int $radius = 12): void
    {
        $cx = max($radius + 2, min(self::WIDTH - $radius - 2, $cx));
        $cy = max($radius + 2, min(self::HEIGHT - $radius - 2, $cy));

        imagefilledellipse($im, $cx, $cy, ($radius * 2) + 4, ($radius * 2) + 4, $textColor);
        imagefilledellipse($im, $cx, $cy, $radius * 2, $radius * 2, $fillColor);

        $font = 4;
        $tw = imagefontwidth($font) * strlen($label);
        $th = imagefontheight($font);
        imagestring($im, $font, (int) round($cx - ($tw / 2)), (int) round($cy - ($th / 2)), $label, $textColor);
    }
}
