<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\TikiDrsBatch;
use App\Models\TikiDrsItem;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Layanan import & kalkulasi performa pengiriman kurir Delivery berdasarkan file export DRS aplikasi TIKI.
 */
class TikiDrsImportService
{
    /**
     * Import satu file export TIKI DRS (.xlsx, .xls, .csv) ke dalam database secara idempoten per nomor DRS.
     *
     * @return array{batch: TikiDrsBatch, action: string, imported_items: int, matched_user: ?User}
     */
    public function importFile(
        UploadedFile $file,
        User $importer,
        ?int $overrideUserId = null,
        bool $bindCourierCode = true,
        ?string $notes = null
    ): array {
        try {
            $spreadsheet = IOFactory::load($file->getRealPath());
        } catch (\Throwable $e) {
            throw new BusinessRuleException('File tidak dapat dibaca. Pastikan file adalah hasil export Excel/CSV resmi aplikasi TIKI.');
        }

        $sheet = $spreadsheet->getSheetByName('report') ?? $spreadsheet->getActiveSheet();
        $parsed = $this->parseWorksheet($sheet);

        if (empty($parsed['items'])) {
            throw new BusinessRuleException('Tidak ditemukan baris resi (Track No) di dalam file "'.$file->getClientOriginalName().'".');
        }

        $drsNumber = $parsed['meta']['drs_number'] ?: ($parsed['items'][0]['sign_rec_no'] ?? null);
        if (! $drsNumber) {
            throw new BusinessRuleException('Nomor DRS tidak ditemukan di baris header maupun kolom Sign Rec No.');
        }

        $drsDate = $parsed['meta']['drs_date'] ?? $this->inferDrsDate($parsed['items']);
        $courierCode = $parsed['meta']['courier_code'] ?: '';
        $courierName = $parsed['meta']['courier_name'] ?: '-';
        $staCode = $parsed['meta']['sta_code'] ?: null;

        $matchedUser = $this->matchCourier($courierCode, $courierName, $overrideUserId, $bindCourierCode);

        return DB::transaction(function () use (
            $drsNumber,
            $staCode,
            $drsDate,
            $courierCode,
            $courierName,
            $matchedUser,
            $importer,
            $file,
            $parsed,
            $notes
        ) {
            $existing = TikiDrsBatch::where('drs_number', $drsNumber)->lockForUpdate()->first();
            $action = $existing ? 'updated' : 'created';

            $metrics = $this->computeBatchMetrics($parsed['items']);

            $batch = TikiDrsBatch::updateOrCreate(
                ['drs_number' => $drsNumber],
                [
                    'sta_code' => $staCode,
                    'drs_date' => $drsDate->toDateString(),
                    'tiki_courier_code' => $courierCode,
                    'tiki_courier_name' => $courierName,
                    'user_id' => $matchedUser?->id ?? $existing?->user_id,
                    'imported_by' => $importer->id,
                    'source_filename' => $file->getClientOriginalName(),
                    'total_awb' => $metrics['total_awb'],
                    'pod_count' => $metrics['pod_count'],
                    'dex_count' => $metrics['dex_count'],
                    'pending_count' => $metrics['pending_count'],
                    'pod_rate' => $metrics['pod_rate'],
                    'total_actual_weight' => $metrics['total_actual_weight'],
                    'total_chargeable_weight' => $metrics['total_chargeable_weight'],
                    'total_cod_value' => $metrics['total_cod_value'],
                    'total_dfod_value' => $metrics['total_dfod_value'],
                    'first_update_at' => $metrics['first_update_at'],
                    'last_update_at' => $metrics['last_update_at'],
                    'delivery_span_minutes' => $metrics['delivery_span_minutes'],
                    'avg_awb_per_hour' => $metrics['avg_awb_per_hour'],
                    'product_breakdown' => $metrics['product_breakdown'],
                    'status_breakdown' => $metrics['status_breakdown'],
                    'performance_grade' => $metrics['performance_grade'],
                    'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : $existing?->notes,
                ]
            );

            // Hapus item lama agar re-import nomor DRS sama bersih tanpa duplikasi.
            $batch->items()->delete();
            $now = now();
            $rows = [];
            foreach ($parsed['items'] as $idx => $item) {
                $rows[] = [
                    'tiki_drs_batch_id' => $batch->id,
                    'line_no' => $item['line_no'] ?: ($idx + 1),
                    'sign_rec_no' => $item['sign_rec_no'],
                    'track_no' => $item['track_no'],
                    'product' => $item['product'],
                    'origin' => $item['origin'],
                    'destination' => $item['destination'],
                    'actual_weight' => $item['actual_weight'],
                    'chargeable_weight' => $item['chargeable_weight'],
                    'cod_value' => $item['cod_value'],
                    'dfod_value' => $item['dfod_value'],
                    'status_code' => $item['status_code'],
                    'status_category' => $item['status_category'],
                    'updated_on' => $item['updated_on']?->toDateTimeString(),
                    'last_update_from' => $item['last_update_from'],
                    'receive_by' => $item['receive_by'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($rows, 250) as $chunk) {
                TikiDrsItem::insert($chunk);
            }

            return [
                'batch' => $batch->fresh(['courier:id,name,nik,specialization,tiki_courier_code']),
                'action' => $action,
                'imported_items' => count($rows),
                'matched_user' => $matchedUser,
            ];
        });
    }

    /**
     * Parsing sheet export aplikasi TIKI (baris 1-5 metadata DRS, baris 6 header kolom, baris 7+ item resi).
     *
     * @return array{meta: array<string, mixed>, items: array<int, array<string, mixed>>}
     */
    public function parseWorksheet(Worksheet $sheet): array
    {
        $highestRow = $sheet->getHighestDataRow();
        $highestColIdx = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());

        $meta = [
            'drs_number' => null,
            'sta_code' => null,
            'drs_date' => null,
            'courier_code' => null,
            'courier_name' => null,
        ];

        $headerRowIdx = null;
        $colMap = [];

        $scanLimit = min($highestRow, 20);
        for ($r = 1; $r <= $scanLimit; $r++) {
            $rowTexts = [];
            for ($c = 1; $c <= $highestColIdx; $c++) {
                $colLetter = Coordinate::stringFromColumnIndex($c);
                $cell = $sheet->getCell($colLetter.$r);
                $val = trim((string) $cell->getFormattedValue());
                if ($val === '') {
                    $raw = $cell->getValue();
                    $val = $raw !== null ? trim((string) $raw) : '';
                }
                $rowTexts[$c] = $val;
            }

            $normalized = array_map(fn ($v) => strtolower(preg_replace('/\s+/', ' ', trim($v))), $rowTexts);

            // Deteksi baris header tabel utama (memuat "Track No" dan "Status").
            if (in_array('track no', $normalized, true) && in_array('status', $normalized, true)) {
                $headerRowIdx = $r;
                foreach ($normalized as $cIdx => $hName) {
                    if ($hName !== '') {
                        $colMap[$hName] = $cIdx;
                    }
                }
                break;
            }

            // Ekstrak metadata DRS pada baris atas sebelum header tabel.
            $key = $normalized[1] ?? '';
            $valCell = $highestColIdx >= 2 ? $sheet->getCell('B'.$r) : null;
            $valStr = $rowTexts[2] ?? '';

            match ($key) {
                'drs' => $meta['drs_number'] = $valStr ?: $meta['drs_number'],
                'sta code' => $meta['sta_code'] = $valStr ?: $meta['sta_code'],
                'drs date' => $meta['drs_date'] = $this->parseExcelDateCell($valCell?->getValue(), $valStr) ?? $meta['drs_date'],
                'courier code' => $meta['courier_code'] = $valStr ?: $meta['courier_code'],
                'courier name' => $meta['courier_name'] = $valStr ?: $meta['courier_name'],
                default => null,
            };
        }

        if ($headerRowIdx === null) {
            return ['meta' => $meta, 'items' => []];
        }

        $items = [];
        $seenTracks = [];

        for ($r = $headerRowIdx + 1; $r <= $highestRow; $r++) {
            $trackCell = isset($colMap['track no']) ? $sheet->getCell(Coordinate::stringFromColumnIndex($colMap['track no']).$r) : null;
            $trackNo = $this->parseTrackNumber($trackCell?->getValue(), $trackCell?->getFormattedValue());

            if ($trackNo === '' || isset($seenTracks[$trackNo])) {
                continue;
            }
            $seenTracks[$trackNo] = true;

            $getText = function (array $names) use ($sheet, $colMap, $r): string {
                foreach ($names as $name) {
                    if (isset($colMap[$name])) {
                        $col = Coordinate::stringFromColumnIndex($colMap[$name]);
                        $v = trim((string) $sheet->getCell($col.$r)->getFormattedValue());
                        if ($v !== '') {
                            return $v;
                        }
                    }
                }

                return '';
            };

            $getNum = function (array $names) use ($sheet, $colMap, $r): float {
                foreach ($names as $name) {
                    if (isset($colMap[$name])) {
                        $col = Coordinate::stringFromColumnIndex($colMap[$name]);
                        $raw = $sheet->getCell($col.$r)->getValue();
                        if ($raw === null || $raw === '') {
                            return 0.0;
                        }
                        if (is_numeric($raw)) {
                            return (float) $raw;
                        }
                        $clean = str_replace([',', ' '], ['.', ''], (string) $raw);

                        return is_numeric($clean) ? (float) $clean : 0.0;
                    }
                }

                return 0.0;
            };

            $updateColName = $colMap['update on'] ?? null;
            $updatedOn = null;
            if ($updateColName !== null) {
                $col = Coordinate::stringFromColumnIndex($updateColName);
                $uCell = $sheet->getCell($col.$r);
                $updatedOn = $this->parseExcelDateCell($uCell->getValue(), trim((string) $uCell->getFormattedValue()));
            }

            $statusCode = strtoupper($getText(['status']));
            if ($statusCode === '') {
                $statusCode = 'PENDING';
            }

            $items[] = [
                'line_no' => (int) ($getNum(['no']) ?: (count($items) + 1)),
                'sign_rec_no' => $getText(['sign rec no']) ?: $meta['drs_number'],
                'track_no' => $trackNo,
                'product' => strtoupper($getText(['product'])) ?: null,
                'origin' => strtoupper($getText(['origin'])) ?: null,
                'destination' => strtoupper($getText(['destination'])) ?: null,
                'actual_weight' => round($getNum(['actual weight']), 2),
                'chargeable_weight' => round($getNum(['chargeble weight', 'chargeable weight']), 2),
                'cod_value' => round($getNum(['cod value']), 2),
                'dfod_value' => round($getNum(['dfod value']), 2),
                'status_code' => $statusCode,
                'status_category' => TikiDrsItem::categorizeStatus($statusCode),
                'updated_on' => $updatedOn,
                'last_update_from' => strtoupper($getText(['last update from'])) ?: null,
                'receive_by' => ($rec = $getText(['receive by'])) !== '' ? $rec : null,
            ];
        }

        return ['meta' => $meta, 'items' => $items];
    }

    /**
     * Tautkan baris data DRS TIKI ke akun kurir di database (by override, kode TIKI, atau pencocokan nama).
     */
    public function matchCourier(?string $courierCode, string $courierName, ?int $overrideUserId = null, bool $bindCode = true): ?User
    {
        $code = trim((string) $courierCode);

        if ($overrideUserId !== null && $overrideUserId > 0) {
            $user = User::freelancers()->find($overrideUserId);
            if ($user && $bindCode && $code !== '') {
                $user->update(['tiki_courier_code' => $code]);
            }

            return $user;
        }

        if ($code !== '') {
            $byCode = User::freelancers()->where('tiki_courier_code', $code)->first();
            if ($byCode) {
                return $byCode;
            }
        }

        $cleanName = $this->normalizeCourierName($courierName);
        if ($cleanName === '') {
            return null;
        }

        $freelancers = User::freelancers()->get();

        // 1. Persis sama setelah normalisasi (mis. "WAHYUDI -" -> "Wahyudi")
        $exact = $freelancers->filter(fn (User $u) => $this->normalizeCourierName($u->name) === $cleanName);
        if ($exact->count() === 1) {
            $matched = $exact->first();
            if ($bindCode && $code !== '' && empty($matched->tiki_courier_code)) {
                $matched->update(['tiki_courier_code' => $code]);
            }

            return $matched;
        }

        // 2. Cocokkan nama depan / substring bila hanya ada tepat 1 kandidat kurir Delivery.
        $partial = $freelancers->filter(function (User $u) use ($cleanName) {
            $uNorm = $this->normalizeCourierName($u->name);

            return $uNorm !== '' && (str_contains($uNorm, $cleanName) || str_contains($cleanName, $uNorm));
        });
        if ($partial->count() === 1) {
            $matched = $partial->first();
            if ($bindCode && $code !== '' && empty($matched->tiki_courier_code)) {
                $matched->update(['tiki_courier_code' => $code]);
            }

            return $matched;
        }

        return null;
    }

    /**
     * Tautkan manual batch DRS ke seorang kurir (dan opsional simpan kode kurir TIKI ke profil kurir).
     */
    public function assignBatchToCourier(TikiDrsBatch $batch, User $courier, bool $bindCode = true): TikiDrsBatch
    {
        $batch->update(['user_id' => $courier->id]);
        if ($bindCode && $batch->tiki_courier_code !== '') {
            $courier->update(['tiki_courier_code' => $batch->tiki_courier_code]);
            TikiDrsBatch::where('tiki_courier_code', $batch->tiki_courier_code)
                ->whereNull('user_id')
                ->update(['user_id' => $courier->id]);
        }

        return $batch->fresh(['courier:id,name,nik,specialization,tiki_courier_code']);
    }

    /**
     * Susun ringkasan performa seluruh kurir Delivery berdasarkan arsip TIKI DRS pada rentang tanggal terpilih.
     */
    public function buildPerformanceSummary(Carbon $from, Carbon $to, ?int $userId = null, ?string $search = null): array
    {
        $fromStr = $from->toDateString();
        $toStr = $to->toDateString();

        $baseQuery = TikiDrsBatch::query()
            ->with('courier:id,name,nik,specialization,tiki_courier_code')
            ->whereDate('drs_date', '>=', $fromStr)
            ->whereDate('drs_date', '<=', $toStr)
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->when($search, function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('drs_number', 'like', "%{$search}%")
                        ->orWhere('tiki_courier_code', 'like', "%{$search}%")
                        ->orWhere('tiki_courier_name', 'like', "%{$search}%")
                        ->orWhereHas('courier', fn ($u) => $u->where('name', 'like', "%{$search}%"));
                });
            });

        /** @var Collection<int, TikiDrsBatch> $allBatches */
        $allBatches = (clone $baseQuery)->orderByDesc('drs_date')->orderByDesc('id')->get();

        $totalAwb = (int) $allBatches->sum('total_awb');
        $totalPod = (int) $allBatches->sum('pod_count');
        $totalDex = (int) $allBatches->sum('dex_count');
        $overallPodRate = $totalAwb > 0 ? round(($totalPod / $totalAwb) * 100, 2) : 0.0;

        // Agregasi metrik performa per kurir (menggunakan user_id bila tertaut, fallback ke tiki_courier_code).
        $grouped = $allBatches->groupBy(fn (TikiDrsBatch $b) => $b->user_id ? 'u:'.$b->user_id : 't:'.($b->tiki_courier_code ?: $b->tiki_courier_name));

        $rankings = $grouped->map(function (Collection $group) {
            /** @var TikiDrsBatch $first */
            $first = $group->first();
            $awb = (int) $group->sum('total_awb');
            $pod = (int) $group->sum('pod_count');
            $dex = (int) $group->sum('dex_count');
            $pending = (int) $group->sum('pending_count');
            $podRate = $awb > 0 ? round(($pod / $awb) * 100, 2) : 0.0;

            $spanMins = (int) $group->sum('delivery_span_minutes');
            $avgPace = $spanMins > 0 ? round($awb / max(0.5, $spanMins / 60), 2) : round((float) $group->avg('avg_awb_per_hour'), 2);

            $statusTotals = [];
            $productTotals = [];
            foreach ($group as $b) {
                foreach (($b->status_breakdown ?? []) as $st => $cnt) {
                    $statusTotals[$st] = ($statusTotals[$st] ?? 0) + (int) $cnt;
                }
                foreach (($b->product_breakdown ?? []) as $pr => $cnt) {
                    $productTotals[$pr] = ($productTotals[$pr] ?? 0) + (int) $cnt;
                }
            }
            arsort($statusTotals);
            arsort($productTotals);

            $dexReasons = array_filter($statusTotals, fn ($cnt, $k) => str_starts_with((string) $k, 'DEX'), ARRAY_FILTER_USE_BOTH);

            return [
                'user' => $first->courier,
                'user_id' => $first->user_id,
                'display_name' => $first->courier?->name ?? $this->formatTikiDisplayName($first->tiki_courier_name),
                'division' => $first->courier?->divisionName() ?? 'Belum Tertaut Akun',
                'tiki_courier_code' => $first->tiki_courier_code,
                'tiki_courier_name' => $first->tiki_courier_name,
                'drs_count' => $group->count(),
                'total_awb' => $awb,
                'pod_count' => $pod,
                'dex_count' => $dex,
                'pending_count' => $pending,
                'pod_rate' => $podRate,
                'grade' => TikiDrsBatch::gradeForPodRate($podRate),
                'total_actual_weight' => round((float) $group->sum('total_actual_weight'), 2),
                'total_chargeable_weight' => round((float) $group->sum('total_chargeable_weight'), 2),
                'total_cod_value' => round((float) $group->sum('total_cod_value'), 2),
                'total_dfod_value' => round((float) $group->sum('total_dfod_value'), 2),
                'total_span_minutes' => $spanMins,
                'avg_awb_per_hour' => $avgPace,
                'dex_breakdown' => $dexReasons,
                'product_breakdown' => $productTotals,
                'latest_date' => $group->max(fn (TikiDrsBatch $b) => $b->drs_date?->toDateString()),
                'latest_batch_id' => $first->id,
            ];
        })->sortByDesc('pod_count')->sortByDesc('pod_rate')->values();

        return [
            'summary' => [
                'total_drs' => $allBatches->count(),
                'total_couriers' => $rankings->count(),
                'unlinked_batches' => $allBatches->whereNull('user_id')->count(),
                'total_awb' => $totalAwb,
                'total_pod' => $totalPod,
                'total_dex' => $totalDex,
                'overall_pod_rate' => $overallPodRate,
                'overall_grade' => TikiDrsBatch::gradeForPodRate($overallPodRate),
                'total_weight_kg' => round((float) $allBatches->sum('total_chargeable_weight'), 2),
                'total_cod_value' => round((float) $allBatches->sum('total_cod_value'), 2),
                'avg_awb_per_hour' => $allBatches->isNotEmpty() ? round((float) $allBatches->avg('avg_awb_per_hour'), 2) : 0.0,
            ],
            'rankings' => $rankings,
            'batches' => $baseQuery->orderByDesc('drs_date')->orderByDesc('id')->paginate(20)->withQueryString(),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    protected function computeBatchMetrics(array $items): array
    {
        $total = count($items);
        $pod = 0;
        $dex = 0;
        $pending = 0;
        $actualW = 0.0;
        $chargeW = 0.0;
        $codVal = 0.0;
        $dfodVal = 0.0;
        $products = [];
        $statuses = [];
        /** @var Carbon|null $firstUpdate */
        $firstUpdate = null;
        /** @var Carbon|null $lastUpdate */
        $lastUpdate = null;

        foreach ($items as $it) {
            if ($it['status_category'] === TikiDrsItem::CAT_POD) {
                $pod++;
            } elseif ($it['status_category'] === TikiDrsItem::CAT_DEX) {
                $dex++;
            } else {
                $pending++;
            }

            $actualW += (float) $it['actual_weight'];
            $chargeW += (float) $it['chargeable_weight'];
            $codVal += (float) $it['cod_value'];
            $dfodVal += (float) $it['dfod_value'];

            $pr = $it['product'] ?: 'LAINNYA';
            $products[$pr] = ($products[$pr] ?? 0) + 1;

            $st = $it['status_code'] ?: 'PENDING';
            $statuses[$st] = ($statuses[$st] ?? 0) + 1;

            if ($it['updated_on'] instanceof Carbon) {
                if (! $firstUpdate || $it['updated_on']->lt($firstUpdate)) {
                    $firstUpdate = $it['updated_on']->copy();
                }
                if (! $lastUpdate || $it['updated_on']->gt($lastUpdate)) {
                    $lastUpdate = $it['updated_on']->copy();
                }
            }
        }

        $podRate = $total > 0 ? round(($pod / $total) * 100, 2) : 0.0;
        $spanMinutes = ($firstUpdate && $lastUpdate && $lastUpdate->gte($firstUpdate))
            ? (int) $firstUpdate->diffInMinutes($lastUpdate)
            : 0;
        $avgPerHour = $spanMinutes > 0
            ? round($total / max(0.5, $spanMinutes / 60), 2)
            : (float) $total;

        arsort($products);
        arsort($statuses);

        return [
            'total_awb' => $total,
            'pod_count' => $pod,
            'dex_count' => $dex,
            'pending_count' => $pending,
            'pod_rate' => $podRate,
            'total_actual_weight' => round($actualW, 2),
            'total_chargeable_weight' => round($chargeW, 2),
            'total_cod_value' => round($codVal, 2),
            'total_dfod_value' => round($dfodVal, 2),
            'first_update_at' => $firstUpdate?->toDateTimeString(),
            'last_update_at' => $lastUpdate?->toDateTimeString(),
            'delivery_span_minutes' => $spanMinutes,
            'avg_awb_per_hour' => $avgPerHour,
            'product_breakdown' => $products,
            'status_breakdown' => $statuses,
            'performance_grade' => TikiDrsBatch::gradeForPodRate($podRate),
        ];
    }

    protected function parseTrackNumber(mixed $raw, ?string $formatted): string
    {
        if (is_numeric($raw) && (float) $raw > 0) {
            return sprintf('%.0f', (float) $raw);
        }

        $clean = trim((string) ($formatted ?? $raw ?? ''));
        if (str_contains(strtoupper($clean), 'E+') && is_numeric($clean)) {
            return sprintf('%.0f', (float) $clean);
        }

        return preg_replace('/\.0+$/', '', $clean) ?? '';
    }

    protected function parseExcelDateCell(mixed $raw, string $formatted): ?Carbon
    {
        $tz = config('app.timezone', 'Asia/Makassar');

        if ($raw !== null && is_numeric($raw) && (float) $raw > 25000) {
            try {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $raw))->setTimezone($tz);
            } catch (\Throwable) {
            }
        }

        $str = trim(preg_replace('/\s+/', ' ', $formatted !== '' ? $formatted : (string) $raw));
        if ($str === '') {
            return null;
        }

        $formats = [
            'n/j/Y G:i',
            'n/j/Y H:i:s',
            'm/d/Y H:i',
            'm/d/Y H:i:s',
            'n/j/Y',
            'm/d/Y',
            'Y-m-d H:i:s',
            'Y-m-d H:i',
            'Y-m-d',
            'd/m/Y H:i',
            'd/m/Y H:i:s',
            'd/m/Y',
        ];

        foreach ($formats as $fmt) {
            try {
                return Carbon::createFromFormat($fmt, $str, $tz);
            } catch (\Throwable) {
            }
        }

        try {
            return Carbon::parse($str, $tz);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    protected function inferDrsDate(array $items): Carbon
    {
        foreach ($items as $it) {
            if ($it['updated_on'] instanceof Carbon) {
                return $it['updated_on']->copy()->startOfDay();
            }
        }

        return today();
    }

    protected function normalizeCourierName(string $name): string
    {
        $clean = preg_replace('/[^a-z0-9\s]/i', ' ', $name) ?? '';
        $clean = preg_replace('/\s+/', ' ', trim(strtolower($clean))) ?? '';

        return $clean;
    }

    protected function formatTikiDisplayName(string $name): string
    {
        return trim(rtrim(trim($name), '- '));
    }
}
