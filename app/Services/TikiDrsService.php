<?php

namespace App\Services;

use App\Models\TikiDrsImport;
use App\Models\TikiDrsItem;
use App\Models\User;
use App\Support\ActivityLogger;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Mengimpor file export DRS aplikasi TIKI (.xlsx/.xls/.csv) dan menyusun
 * laporan performa pengantaran masing-masing kurir Delivery.
 */
class TikiDrsService
{
    /**
     * Impor 1 atau lebih file export DRS TIKI sekaligus (idempoten per nomor DRS).
     *
     * @param  array<int, UploadedFile>  $files
     */
    public function importFiles(array $files, int $importerId, ?int $manualUserId = null): array
    {
        $importedDrs = 0;
        $totalItems = 0;
        $podTotal = 0;
        $dexTotal = 0;
        $unmatched = [];
        $errors = [];

        $freelancers = User::freelancers()->orderBy('id')->get();
        $manualUser = $manualUserId ? $freelancers->firstWhere('id', $manualUserId) : null;

        foreach ($files as $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }

            $filename = $file->getClientOriginalName();

            try {
                $spreadsheet = IOFactory::load($file->getRealPath());
            } catch (\Throwable $e) {
                $errors[] = "{$filename}: File tidak dapat dibaca ({$e->getMessage()}). Pastikan format Excel (.xlsx/.xls) atau CSV valid.";
                continue;
            }

            $sheetCount = $spreadsheet->getSheetCount();
            $parsedAnySheet = false;

            for ($s = 0; $s < $sheetCount; $s++) {
                $sheet = $spreadsheet->getSheet($s);
                $parsed = $this->parseWorksheet($sheet, $filename);

                if (! $parsed) {
                    continue;
                }

                $parsedAnySheet = true;
                $courier = $this->resolveCourierUser(
                    $freelancers,
                    $parsed['tiki_courier_code'],
                    $parsed['tiki_courier_name'],
                    $manualUser
                );

                if ($courier && $parsed['tiki_courier_code'] && empty($courier->tiki_courier_code)) {
                    $courier->update(['tiki_courier_code' => $parsed['tiki_courier_code']]);
                }

                if (! $courier) {
                    $unmatched[] = "{$parsed['tiki_courier_name']} ({$parsed['tiki_courier_code']})";
                }

                $saved = $this->persistParsedDrs($parsed, $courier, $importerId, $filename);
                $importedDrs++;
                $totalItems += $saved->total_resi;
                $podTotal += $saved->pod_count;
                $dexTotal += $saved->dex_count;
            }

            if (! $parsedAnySheet) {
                $errors[] = "{$filename}: Format header DRS / tabel resi TIKI (DRS, Track No, Status) tidak ditemukan.";
            }
        }

        return [
            'imported_drs' => $importedDrs,
            'total_items' => $totalItems,
            'pod_total' => $podTotal,
            'dex_total' => $dexTotal,
            'unmatched' => array_values(array_unique($unmatched)),
            'errors' => $errors,
        ];
    }

    /**
     * Tautkan manual sebuah DRS impor ke akun kurir internal & simpan kode TIKI kurir tersebut.
     */
    public function linkCourier(TikiDrsImport $import, ?User $courier): void
    {
        DB::transaction(function () use ($import, $courier) {
            $import->update(['user_id' => $courier?->id]);

            if ($courier && $import->tiki_courier_code) {
                $courier->update(['tiki_courier_code' => $import->tiki_courier_code]);

                // Perbarui juga DRS historis berkode kurir sama yang belum tertaut.
                TikiDrsImport::query()
                    ->where('tiki_courier_code', $import->tiki_courier_code)
                    ->whereNull('user_id')
                    ->update(['user_id' => $courier->id]);
            }
        });

        ActivityLogger::log(
            'tiki_drs.courier_linked',
            $courier
                ? "Menautkan DRS {$import->drs_number} ({$import->tiki_courier_name}) ke {$courier->name}"
                : "Melepas tautan kurir dari DRS {$import->drs_number}",
            $import
        );
    }

    /**
     * Susun ringkasan performa Delivery berdasarkan data TIKI per kurir pada periode terpilih.
     *
     * @param  array{from?:string|null,to?:string|null,user_id?:int|string|null,sta_code?:string|null}  $filters
     */
    public function buildPerformanceSummary(array $filters): array
    {
        $from = ! empty($filters['from']) ? Carbon::parse($filters['from'])->startOfDay() : today()->subDays(29)->startOfDay();
        $to = ! empty($filters['to']) ? Carbon::parse($filters['to'])->endOfDay() : today()->endOfDay();
        if ($to->lt($from)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }

        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $userId = ! empty($filters['user_id']) ? (int) $filters['user_id'] : null;
        $staCode = ! empty($filters['sta_code']) ? trim((string) $filters['sta_code']) : null;

        $imports = TikiDrsImport::query()
            ->with(['courier:id,name,nik,specialization,tiki_courier_code', 'items'])
            ->whereDate('drs_date', '>=', $fromDate)
            ->whereDate('drs_date', '<=', $toDate)
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->when($staCode, fn ($q) => $q->where('sta_code', $staCode))
            ->orderByDesc('drs_date')
            ->orderByDesc('id')
            ->get();

        $grouped = $imports->groupBy(function (TikiDrsImport $imp) {
            if ($imp->user_id) {
                return 'user:'.$imp->user_id;
            }
            $code = strtoupper(trim((string) $imp->tiki_courier_code));

            return 'tiki:'.($code !== '' ? $code : mb_strtoupper(trim($imp->tiki_courier_name)));
        });

        $leaderboard = [];
        foreach ($grouped as $key => $courierImports) {
            /** @var TikiDrsImport $sample */
            $sample = $courierImports->first();
            $user = $sample->courier;
            $allItems = $courierImports->flatMap->items;

            $totalResi = (int) $courierImports->sum('total_resi');
            $podCount = (int) $courierImports->sum('pod_count');
            $dexCount = (int) $courierImports->sum('dex_count');
            $otherCount = (int) $courierImports->sum('other_status_count');
            $successRate = $totalResi > 0 ? round(($podCount / $totalResi) * 100, 1) : 0.0;

            $grade = match (true) {
                $successRate >= 95 => 'A',
                $successRate >= 85 => 'B',
                $successRate >= 70 => 'C',
                default => 'D',
            };
            $gradeBadge = match ($grade) {
                'A' => 'badge-success',
                'B' => 'badge-info',
                'C' => 'badge-warning',
                default => 'badge-danger',
            };

            // Hitung durasi kerja pengantaran di aplikasi TIKI per DRS (first_update_at .. last_update_at).
            $activeMinutes = 0;
            foreach ($courierImports as $imp) {
                if ($imp->first_update_at && $imp->last_update_at && $imp->last_update_at->gt($imp->first_update_at)) {
                    $activeMinutes += (int) round($imp->first_update_at->diffInSeconds($imp->last_update_at) / 60);
                }
            }
            $podPerHour = ($activeMinutes >= 15 && $podCount > 0)
                ? round($podCount / ($activeMinutes / 60), 1)
                : 0.0;

            $productBreakdown = $allItems
                ->groupBy(fn (TikiDrsItem $i) => $i->product ?: 'LAINNYA')
                ->map(fn ($grp) => $grp->count())
                ->sortDesc()
                ->all();

            $dexBreakdown = $allItems
                ->where('status_category', TikiDrsItem::CAT_DEX)
                ->groupBy('status_code')
                ->map(fn ($grp) => $grp->count())
                ->sortDesc()
                ->all();

            $activeDays = $courierImports->pluck('drs_date')->map(fn ($d) => $d->toDateString())->unique()->count();

            $leaderboard[] = [
                'courier_key' => $key,
                'user_id' => $user?->id,
                'display_name' => $user?->name ?? $sample->tiki_courier_name,
                'tiki_courier_name' => $sample->tiki_courier_name,
                'tiki_courier_code' => $sample->tiki_courier_code ?: ($user?->tiki_courier_code ?: '-'),
                'nik' => $user?->nik ?: '-',
                'division' => $user ? $user->divisionName() : 'Belum Tertaut Akun',
                'is_linked' => $user !== null,
                'drs_count' => $courierImports->count(),
                'active_days' => $activeDays,
                'total_resi' => $totalResi,
                'pod_count' => $podCount,
                'dex_count' => $dexCount,
                'other_count' => $otherCount,
                'success_rate' => $successRate,
                'grade' => $grade,
                'grade_badge' => $gradeBadge,
                'total_actual_weight' => round((float) $courierImports->sum('total_actual_weight'), 2),
                'total_chargeable_weight' => round((float) $courierImports->sum('total_chargeable_weight'), 2),
                'total_cod_value' => round((float) $courierImports->sum('total_cod_value'), 0),
                'total_dfod_value' => round((float) $courierImports->sum('total_dfod_value'), 0),
                'avg_resi_per_day' => $activeDays > 0 ? round($totalResi / $activeDays, 1) : 0.0,
                'active_minutes' => $activeMinutes,
                'active_formatted' => $this->formatDuration($activeMinutes),
                'pod_per_hour' => $podPerHour,
                'product_breakdown' => $productBreakdown,
                'dex_breakdown' => $dexBreakdown,
            ];
        }

        usort($leaderboard, function (array $a, array $b) {
            if ($a['success_rate'] !== $b['success_rate']) {
                return $b['success_rate'] <=> $a['success_rate'];
            }

            return $b['pod_count'] <=> $a['pod_count'];
        });

        $totalResiAll = (int) $imports->sum('total_resi');
        $totalPodAll = (int) $imports->sum('pod_count');
        $totalDexAll = (int) $imports->sum('dex_count');

        $stations = TikiDrsImport::query()
            ->whereNotNull('sta_code')
            ->distinct()
            ->orderBy('sta_code')
            ->pluck('sta_code')
            ->all();

        return [
            'from' => $fromDate,
            'to' => $toDate,
            'period_label' => $from->translatedFormat('d F Y').' s/d '.$to->translatedFormat('d F Y'),
            'summary' => [
                'total_drs' => $imports->count(),
                'total_couriers' => count($leaderboard),
                'total_resi' => $totalResiAll,
                'total_pod' => $totalPodAll,
                'total_dex' => $totalDexAll,
                'total_other' => (int) $imports->sum('other_status_count'),
                'success_rate' => $totalResiAll > 0 ? round(($totalPodAll / $totalResiAll) * 100, 1) : 0.0,
                'total_actual_weight' => round((float) $imports->sum('total_actual_weight'), 2),
                'total_cod_value' => round((float) $imports->sum('total_cod_value'), 0),
                'total_dfod_value' => round((float) $imports->sum('total_dfod_value'), 0),
                'unmatched_drs_count' => $imports->whereNull('user_id')->count(),
            ],
            'leaderboard' => $leaderboard,
            'imports' => $imports,
            'stations' => $stations,
        ];
    }

    /**
     * Parse 1 worksheet format export DRS aplikasi TIKI.
     */
    protected function parseWorksheet(Worksheet $sheet, string $filename): ?array
    {
        $highestRow = $sheet->getHighestRow();
        $highestColIdx = min(20, Coordinate::columnIndexFromString($sheet->getHighestColumn()));

        if ($highestRow < 4) {
            return null;
        }

        $meta = [
            'drs' => null,
            'sta_code' => null,
            'drs_date' => null,
            'courier_code' => null,
            'courier_name' => null,
        ];

        $headerRow = null;
        $colMap = [];

        // Scan baris atas untuk membaca blok metadata (DRS, STA Code, DRS Date, Courier Code, Courier Name) & baris header tabel resi.
        for ($row = 1; $row <= min($highestRow, 25); $row++) {
            $colA = $this->cleanLabel((string) $sheet->getCell('A'.$row)->getFormattedValue());
            $colB = $sheet->getCell('B'.$row);

            if ($colA === 'drs') {
                $meta['drs'] = trim((string) $colB->getFormattedValue());
            } elseif ($colA === 'sta code') {
                $meta['sta_code'] = strtoupper(trim((string) $colB->getFormattedValue()));
            } elseif ($colA === 'drs date') {
                $meta['drs_date'] = $this->parseExcelDate($colB->getValue(), $colB->getFormattedValue());
            } elseif ($colA === 'courier code') {
                $meta['courier_code'] = strtoupper(trim((string) $colB->getFormattedValue()));
            } elseif ($colA === 'courier name') {
                $meta['courier_name'] = $this->normalizeCourierName((string) $colB->getFormattedValue());
            }

            // Deteksi baris header tabel data (mengandung kolom Track No & Status).
            $rowHeaders = [];
            for ($c = 1; $c <= $highestColIdx; $c++) {
                $letter = Coordinate::stringFromColumnIndex($c);
                $label = $this->cleanLabel((string) $sheet->getCell($letter.$row)->getFormattedValue());
                if ($label !== '') {
                    $rowHeaders[$label] = $letter;
                }
            }

            if (isset($rowHeaders['track no']) && isset($rowHeaders['status'])) {
                $headerRow = $row;
                $colMap = [
                    'no' => $rowHeaders['no'] ?? 'A',
                    'sign_rec_no' => $rowHeaders['sign rec no'] ?? 'B',
                    'track_no' => $rowHeaders['track no'],
                    'product' => $rowHeaders['product'] ?? null,
                    'origin' => $rowHeaders['origin'] ?? null,
                    'destination' => $rowHeaders['destination'] ?? null,
                    'actual_weight' => $rowHeaders['actual weight'] ?? null,
                    'chargeable_weight' => $rowHeaders['chargeable weight'] ?? ($rowHeaders['chargeble weight'] ?? null),
                    'cod_value' => $rowHeaders['cod value'] ?? null,
                    'dfod_value' => $rowHeaders['dfod value'] ?? null,
                    'status' => $rowHeaders['status'],
                    'updated_on' => $rowHeaders['update on'] ?? ($rowHeaders['updated on'] ?? null),
                    'last_update_from' => $rowHeaders['last update from'] ?? null,
                    'receive_by' => $rowHeaders['receive by'] ?? null,
                ];
                break;
            }
        }

        if ($headerRow === null) {
            return null;
        }

        $items = [];
        $seenTrackNos = [];

        for ($row = $headerRow + 1; $row <= $highestRow; $row++) {
            $rawTrack = $sheet->getCell($colMap['track_no'].$row)->getValue();
            $fmtTrack = trim((string) $sheet->getCell($colMap['track_no'].$row)->getFormattedValue());
            $trackNo = $this->normalizeTrackNo($rawTrack, $fmtTrack);

            if ($trackNo === '' || $trackNo === '0') {
                continue;
            }

            $signRec = $colMap['sign_rec_no']
                ? trim((string) $sheet->getCell($colMap['sign_rec_no'].$row)->getFormattedValue())
                : '';

            if (! $meta['drs'] && $signRec !== '') {
                $meta['drs'] = $signRec;
            }

            if (isset($seenTrackNos[$trackNo])) {
                continue;
            }
            $seenTrackNos[$trackNo] = true;

            $statusCode = strtoupper(trim((string) $sheet->getCell($colMap['status'].$row)->getFormattedValue()));
            $updatedOn = null;
            if ($colMap['updated_on']) {
                $uCell = $sheet->getCell($colMap['updated_on'].$row);
                $updatedOn = $this->parseExcelDateTime($uCell->getValue(), $uCell->getFormattedValue());
            }

            $items[] = [
                'row_number' => (int) ($this->parseNumber($sheet->getCell($colMap['no'].$row)->getValue()) ?: (count($items) + 1)),
                'sign_rec_no' => $signRec !== '' ? $signRec : $meta['drs'],
                'track_no' => $trackNo,
                'product' => $colMap['product'] ? strtoupper(trim((string) $sheet->getCell($colMap['product'].$row)->getFormattedValue())) : null,
                'origin' => $colMap['origin'] ? strtoupper(trim((string) $sheet->getCell($colMap['origin'].$row)->getFormattedValue())) : null,
                'destination' => $colMap['destination'] ? strtoupper(trim((string) $sheet->getCell($colMap['destination'].$row)->getFormattedValue())) : null,
                'actual_weight' => $colMap['actual_weight'] ? $this->parseNumber($sheet->getCell($colMap['actual_weight'].$row)->getValue()) : 0.0,
                'chargeable_weight' => $colMap['chargeable_weight'] ? $this->parseNumber($sheet->getCell($colMap['chargeable_weight'].$row)->getValue()) : 0.0,
                'cod_value' => $colMap['cod_value'] ? $this->parseNumber($sheet->getCell($colMap['cod_value'].$row)->getValue()) : 0.0,
                'dfod_value' => $colMap['dfod_value'] ? $this->parseNumber($sheet->getCell($colMap['dfod_value'].$row)->getValue()) : 0.0,
                'status_code' => $statusCode !== '' ? $statusCode : 'UNKNOWN',
                'status_category' => TikiDrsItem::categorizeStatus($statusCode),
                'updated_on' => $updatedOn,
                'last_update_from' => $colMap['last_update_from'] ? strtoupper(trim((string) $sheet->getCell($colMap['last_update_from'].$row)->getFormattedValue())) : null,
                'receive_by' => $colMap['receive_by'] ? trim((string) $sheet->getCell($colMap['receive_by'].$row)->getFormattedValue()) ?: null : null,
            ];
        }

        if (empty($items)) {
            return null;
        }

        $drsDate = $meta['drs_date']
            ?? ($items[0]['updated_on']?->copy()->startOfDay())
            ?? today();

        $drsNumber = $meta['drs'] ?: ('DRS-'.$drsDate->format('Ymd').'-'.substr(md5($filename), 0, 8));
        $courierName = $meta['courier_name'] ?: ($meta['courier_code'] ?: 'Kurir TIKI');

        return [
            'drs_number' => $drsNumber,
            'sta_code' => $meta['sta_code'],
            'drs_date' => $drsDate,
            'tiki_courier_code' => $meta['courier_code'],
            'tiki_courier_name' => $courierName,
            'items' => $items,
        ];
    }

    protected function persistParsedDrs(array $parsed, ?User $courier, int $importerId, string $filename): TikiDrsImport
    {
        return DB::transaction(function () use ($parsed, $courier, $importerId, $filename) {
            $items = $parsed['items'];
            $totalResi = count($items);
            $podCount = 0;
            $dexCount = 0;
            $otherCount = 0;
            $actualW = 0.0;
            $chargeW = 0.0;
            $codVal = 0.0;
            $dfodVal = 0.0;
            $timestamps = [];

            foreach ($items as $item) {
                if ($item['status_category'] === TikiDrsItem::CAT_POD) {
                    $podCount++;
                } elseif ($item['status_category'] === TikiDrsItem::CAT_DEX) {
                    $dexCount++;
                } else {
                    $otherCount++;
                }
                $actualW += $item['actual_weight'];
                $chargeW += $item['chargeable_weight'];
                $codVal += $item['cod_value'];
                $dfodVal += $item['dfod_value'];
                if ($item['updated_on'] instanceof Carbon) {
                    $timestamps[] = $item['updated_on'];
                }
            }

            usort($timestamps, fn (Carbon $a, Carbon $b) => $a->getTimestamp() <=> $b->getTimestamp());

            $import = TikiDrsImport::updateOrCreate(
                ['drs_number' => $parsed['drs_number']],
                [
                    'sta_code' => $parsed['sta_code'],
                    'drs_date' => $parsed['drs_date']->toDateString(),
                    'tiki_courier_code' => $parsed['tiki_courier_code'],
                    'tiki_courier_name' => $parsed['tiki_courier_name'],
                    'user_id' => $courier?->id,
                    'total_resi' => $totalResi,
                    'pod_count' => $podCount,
                    'dex_count' => $dexCount,
                    'other_status_count' => $otherCount,
                    'success_rate' => $totalResi > 0 ? round(($podCount / $totalResi) * 100, 2) : 0,
                    'total_actual_weight' => round($actualW, 2),
                    'total_chargeable_weight' => round($chargeW, 2),
                    'total_cod_value' => round($codVal, 2),
                    'total_dfod_value' => round($dfodVal, 2),
                    'first_update_at' => $timestamps[0] ?? null,
                    'last_update_at' => ! empty($timestamps) ? $timestamps[count($timestamps) - 1] : null,
                    'imported_by' => $importerId,
                    'original_filename' => mb_substr($filename, 0, 255),
                ]
            );

            $import->items()->delete();
            $now = now();
            $rowsToInsert = array_map(fn (array $item) => [
                'tiki_drs_import_id' => $import->id,
                'row_number' => $item['row_number'],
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
                'updated_on' => $item['updated_on']?->format('Y-m-d H:i:s'),
                'last_update_from' => $item['last_update_from'],
                'receive_by' => $item['receive_by'],
                'created_at' => $now,
                'updated_at' => $now,
            ], $items);

            foreach (array_chunk($rowsToInsert, 200) as $chunk) {
                TikiDrsItem::insert($chunk);
            }

            ActivityLogger::log(
                'tiki_drs.imported',
                "Impor DRS TIKI {$import->drs_number} ({$import->tiki_courier_name}): {$podCount}/{$totalResi} POD ({$import->success_rate}%)",
                $import,
                $importerId
            );

            return $import;
        });
    }

    /**
     * @param  \Illuminate\Support\Collection<int, User>  $freelancers
     */
    protected function resolveCourierUser($freelancers, ?string $tikiCode, string $tikiName, ?User $manualUser): ?User
    {
        if ($manualUser) {
            return $manualUser;
        }

        if ($tikiCode) {
            $byCode = $freelancers->first(fn (User $u) => strtoupper(trim((string) $u->tiki_courier_code)) === $tikiCode);
            if ($byCode) {
                return $byCode;
            }
        }

        $cleanNeedle = mb_strtolower(trim($tikiName));
        if ($cleanNeedle === '') {
            return null;
        }

        // Prioritaskan kecocokan nama persis pada kurir aktif (khususnya divisi Delivery dulu).
        $sorted = $freelancers->sortBy(fn (User $u) => $u->isDeliveryCourier() ? 0 : 1);
        $exact = $sorted->first(fn (User $u) => mb_strtolower(trim($u->name)) === $cleanNeedle);
        if ($exact) {
            return $exact;
        }

        // Fallback kata tunggal yang unik (mis. "WAHYUDI" bila hanya ada 1 kurir bernama Wahyudi, bukan Hendra Wahyudi).
        $wordMatches = $sorted->filter(function (User $u) use ($cleanNeedle) {
            $parts = preg_split('/\s+/', mb_strtolower(trim($u->name))) ?: [];

            return $parts[0] === $cleanNeedle || in_array($cleanNeedle, $parts, true);
        });

        if ($wordMatches->count() === 1) {
            return $wordMatches->first();
        }

        return null;
    }

    protected function normalizeCourierName(string $raw): string
    {
        $cleaned = preg_replace('/[\s\-]+$/u', '', trim($raw));

        return trim((string) $cleaned);
    }

    protected function cleanLabel(string $raw): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $raw)));
    }

    protected function normalizeTrackNo(mixed $raw, string $formatted): string
    {
        if ($formatted !== '' && ! str_contains(strtoupper($formatted), 'E+')) {
            return preg_replace('/\.0+$/', '', trim($formatted));
        }

        if (is_numeric($raw)) {
            return number_format((float) $raw, 0, '.', '');
        }

        return trim((string) $raw);
    }

    protected function parseNumber(mixed $val): float
    {
        if ($val === null || $val === '') {
            return 0.0;
        }
        if (is_numeric($val)) {
            return (float) $val;
        }
        $normalized = str_replace([',', 'Rp', ' '], ['.', '', ''], trim((string) $val));

        return is_numeric($normalized) ? (float) $normalized : 0.0;
    }

    protected function parseExcelDate(mixed $raw, string $formatted): ?Carbon
    {
        if (is_numeric($raw) && (float) $raw > 20000) {
            try {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $raw))
                    ->setTimezone(config('app.timezone'))
                    ->startOfDay();
            } catch (\Throwable) {
            }
        }

        $str = trim($formatted !== '' ? $formatted : (string) $raw);
        if ($str === '') {
            return null;
        }

        foreach (['n/j/Y', 'm/d/Y', 'Y-m-d', 'd/m/Y'] as $fmt) {
            try {
                return Carbon::createFromFormat($fmt, $str, config('app.timezone'))->startOfDay();
            } catch (\Throwable) {
            }
        }

        try {
            return Carbon::parse($str, config('app.timezone'))->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function parseExcelDateTime(mixed $raw, string $formatted): ?Carbon
    {
        if (is_numeric($raw) && (float) $raw > 20000) {
            try {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $raw))
                    ->setTimezone(config('app.timezone'));
            } catch (\Throwable) {
            }
        }

        $str = trim($formatted !== '' ? $formatted : (string) $raw);
        if ($str === '') {
            return null;
        }

        foreach (['n/j/Y G:i', 'n/j/Y H:i:s', 'm/d/Y H:i', 'm/d/Y H:i:s', 'Y-m-d H:i:s', 'd/m/Y H:i'] as $fmt) {
            try {
                return Carbon::createFromFormat($fmt, $str, config('app.timezone'));
            } catch (\Throwable) {
            }
        }

        try {
            return Carbon::parse($str, config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    protected function formatDuration(int $minutes): string
    {
        if ($minutes <= 0) {
            return '-';
        }
        if ($minutes < 60) {
            return $minutes.' mnt';
        }

        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return $m > 0 ? "{$h} jam {$m} mnt" : "{$h} jam";
    }
}
