<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\PerformanceLog;
use App\Models\Setting;
use App\Models\TaskAssignment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class ReportService
{
    public function __construct(protected HsmAttendanceBridgeService $attendanceBridge) {}
    public const TYPES = [
        'performa' => 'Laporan Evaluasi Performa Karyawan',
        'delivery_tiki' => 'Laporan Performa Kurir Delivery (DRS TIKI)',
        'tugas' => 'Laporan Rincian Penugasan & Pengerjaan Tugas',
        'presensi' => 'Laporan Rekapitulasi Presensi Karyawan',
    ];

    /**
     * Susun laporan generik: dipakai oleh pratinjau HTML, PDF, dan Excel agar data selalu identik.
     *
     * @param  array{from?:string,to?:string,outlet_id?:int|string|null,user_id?:int|string|null,grade?:string|null}  $filters
     */
    public function build(string $type, array $filters): array
    {
        $type = array_key_exists($type, self::TYPES) ? $type : 'performa';
        $from = Carbon::parse($filters['from'] ?? now()->startOfMonth())->startOfDay();
        $to = Carbon::parse($filters['to'] ?? now())->endOfDay();
        if ($to->lt($from)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }

        $filters = [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'outlet_id' => $filters['outlet_id'] ?? null,
            'user_id' => $filters['user_id'] ?? null,
            'grade' => $filters['grade'] ?? null,
        ];

        $data = match ($type) {
            'delivery_tiki' => $this->deliveryTikiReport($filters),
            'tugas' => $this->tasksReport($filters),
            'presensi' => $this->attendanceReport($filters),
            default => $this->performanceReport($filters),
        };

        return array_merge([
            'type' => $type,
            'title' => self::TYPES[$type],
            'period_label' => $from->translatedFormat('d F Y').' s/d '.$to->translatedFormat('d F Y'),
            'filters' => $filters,
            'filters_label' => $this->filtersLabel($filters),
            'company' => [
                'name' => Setting::get('company_name'),
                'address' => Setting::get('company_address'),
                'contact' => Setting::get('company_contact'),
            ],
            'document_number' => $this->documentNumber(),
            'printed_at' => now()->translatedFormat('d F Y H:i').' WITA',
        ], $data);
    }

    public function documentNumber(): string
    {
        $count = ActivityLog::where('action', 'report.export')
            ->whereYear('created_at', now()->year)->whereMonth('created_at', now()->month)->count();

        return sprintf('DOC/HSM-FL/REP/%s/%04d', now()->format('Ym'), $count + 1);
    }

    // ------------------------------------------------------------------ performa

    protected function performanceReport(array $f): array
    {
        $tasks = TaskAssignment::query()->notCancelled()
            ->whereBetween('assigned_date', [$f['from'], $f['to']])
            ->when($f['outlet_id'], fn ($q) => $q->where('outlet_id', $f['outlet_id']))
            ->when($f['user_id'], fn ($q) => $q->where('user_id', $f['user_id']))
            ->get()->groupBy('user_id');

        $logs = PerformanceLog::query()
            ->whereBetween('evaluation_date', [$f['from'], $f['to']])
            ->when($f['user_id'], fn ($q) => $q->where('user_id', $f['user_id']))
            ->get()->groupBy('user_id');

        $attendances = $this->attendanceBridge
            ->forDateRange($f['from'], $f['to'], $f['user_id'] ? (int) $f['user_id'] : null)
            ->groupBy('user_id');

        $users = User::freelancers()
            ->when($f['user_id'], fn ($q) => $q->where('id', $f['user_id']))
            ->orderBy('name')->get()
            ->filter(fn (User $u) => $tasks->has($u->id) || (! $f['outlet_id'] && $logs->has($u->id)));

        $rows = $users->map(function (User $u) use ($tasks, $logs, $attendances) {
            $t = $tasks->get($u->id, collect());
            $done = $t->where('status', TaskAssignment::STATUS_COMPLETED);
            $onTime = $done->filter(fn ($x) => (int) $x->deviationMinutes() <= 0)->count();
            $locOk = $t->where('is_location_valid', true)->count();
            $avgKpi = round((float) $logs->get($u->id, collect())->avg('final_kpi_score'), 2);
            $att = $attendances->get($u->id, collect());

            return [
                'name' => $u->name,
                'nik' => $u->nik ?: '-',
                'days' => $logs->get($u->id, collect())->count(),
                'tasks' => $done->count().' / '.$t->count(),
                'avg_duration' => $done->count() ? round($done->avg('actual_duration_minutes')).' mnt' : '-',
                'on_time' => $done->count() ? round($onTime / $done->count() * 100, 1).'%' : '-',
                'location' => $t->count() ? round($locOk / $t->count() * 100, 1).'%' : '-',
                'present' => $att->count().' hari',
                'kpi' => number_format($avgKpi, 2),
                'grade' => PerformanceScoringService::gradeFor($avgKpi),
                '_raw' => [
                    'total' => $t->count(), 'done' => $done->count(), 'on_time' => $onTime,
                    'loc_bad' => $done->where('is_location_valid', false)->count(), 'kpi' => $avgKpi,
                ],
            ];
        })->values();

        if ($f['grade']) {
            $rows = $rows->where('grade', $f['grade'])->values();
        }

        $rows = $rows->sortByDesc(fn ($r) => (float) $r['kpi'])->values()
            ->map(function ($r, $i) {
                $r['no'] = $i + 1;

                return $r;
            });

        $totalTasks = $rows->sum(fn ($r) => $r['_raw']['total']);
        $doneTasks = $rows->sum(fn ($r) => $r['_raw']['done']);
        $onTime = $rows->sum(fn ($r) => $r['_raw']['on_time']);
        $locBad = $rows->sum(fn ($r) => $r['_raw']['loc_bad']);
        $avgKpi = $rows->count() ? round($rows->avg(fn ($r) => $r['_raw']['kpi']), 2) : 0;

        $notes = [];
        if ($rows->isNotEmpty()) {
            $best = $rows->first();
            $notes[] = "Performa tertinggi diraih {$best['name']} dengan skor KPI {$best['kpi']} (Grade {$best['grade']}).";
            $low = $rows->where('grade', 'D');
            $notes[] = $low->isEmpty()
                ? 'Tidak terdapat karyawan pada kategori Grade D (perlu evaluasi) pada periode ini.'
                : $low->count().' karyawan berada pada Grade D dan direkomendasikan untuk pembinaan: '.$low->pluck('name')->implode(', ').'.';
            $notes[] = $locBad > 0
                ? "Terdeteksi {$locBad} penyelesaian tugas di luar radius gerai; mohon dilakukan verifikasi lapangan."
                : 'Seluruh tugas selesai terverifikasi berada dalam radius gerai yang ditetapkan.';
            if ($doneTasks) {
                $notes[] = 'Tingkat ketepatan SLA tim sebesar '.round($onTime / $doneTasks * 100, 1).'% dari '.$doneTasks.' tugas yang diselesaikan.';
            }
        } else {
            $notes[] = 'Tidak ada data performa pada periode dan filter yang dipilih.';
        }

        return [
            'columns' => [
                ['key' => 'no', 'label' => 'No', 'align' => 'center', 'width' => '4%'],
                ['key' => 'name', 'label' => 'Nama Karyawan', 'align' => 'left'],
                ['key' => 'nik', 'label' => 'NIK', 'align' => 'left'],
                ['key' => 'days', 'label' => 'Hari Dinilai', 'align' => 'center'],
                ['key' => 'tasks', 'label' => 'Tugas (Selesai/Total)', 'align' => 'center'],
                ['key' => 'avg_duration', 'label' => 'Rata-rata Durasi', 'align' => 'center'],
                ['key' => 'on_time', 'label' => 'Tepat SLA', 'align' => 'center'],
                ['key' => 'location', 'label' => 'Akurasi Lokasi', 'align' => 'center'],
                ['key' => 'present', 'label' => 'Presensi', 'align' => 'center'],
                ['key' => 'kpi', 'label' => 'Skor KPI', 'align' => 'center'],
                ['key' => 'grade', 'label' => 'Grade', 'align' => 'center', 'badge' => 'grade'],
            ],
            'rows' => $rows->map(fn ($r) => collect($r)->except('_raw')->all())->all(),
            'summary' => [
                ['label' => 'Karyawan Dievaluasi', 'value' => $rows->count().' orang'],
                ['label' => 'Total Tugas', 'value' => (string) $totalTasks],
                ['label' => 'Tugas Selesai', 'value' => (string) $doneTasks],
                ['label' => 'Tingkat Tepat SLA', 'value' => $doneTasks ? round($onTime / $doneTasks * 100, 1).'%' : '-'],
                ['label' => 'Rata-rata Skor KPI', 'value' => number_format($avgKpi, 2).' ('.PerformanceScoringService::gradeFor($avgKpi).')'],
                ['label' => 'Pelanggaran Lokasi', 'value' => $locBad.' kasus'],
            ],
            'notes' => $notes,
        ];
    }

    // --------------------------------------------------------- delivery tiki

    protected function deliveryTikiReport(array $f): array
    {
        $tikiData = app(TikiDrsService::class)->buildPerformanceSummary([
            'from' => $f['from'],
            'to' => $f['to'],
            'user_id' => $f['user_id'] ?? null,
        ]);

        $leaderboard = collect($tikiData['leaderboard'] ?? []);
        if (! empty($f['grade'])) {
            $leaderboard = $leaderboard->where('grade', $f['grade'])->values();
        }

        $rows = $leaderboard->values()->map(fn (array $r, $i) => [
            'no' => $i + 1,
            'courier' => $r['display_name'],
            'tiki_code' => $r['tiki_courier_code'],
            'drs_count' => $r['drs_count'].' DRS ('.$r['active_days'].' hr)',
            'total_resi' => $r['total_resi'],
            'pod' => $r['pod_count'],
            'dex' => $r['dex_count'],
            'success_rate' => number_format($r['success_rate'], 1).'%',
            'weight' => number_format($r['total_actual_weight'], 1).' / '.number_format($r['total_chargeable_weight'], 1).' kg',
            'cod_dfod' => 'Rp '.number_format($r['total_cod_value'] + $r['total_dfod_value'], 0, ',', '.'),
            'speed' => $r['pod_per_hour'] > 0 ? $r['pod_per_hour'].' resi/jam' : '-',
            'grade' => $r['grade'],
        ]);

        $s = $tikiData['summary'];

        return [
            'columns' => [
                ['key' => 'no', 'label' => 'No', 'align' => 'center', 'width' => '4%'],
                ['key' => 'courier', 'label' => 'Nama Kurir', 'align' => 'left'],
                ['key' => 'tiki_code', 'label' => 'Kode TIKI', 'align' => 'center'],
                ['key' => 'drs_count', 'label' => 'Jumlah DRS', 'align' => 'center'],
                ['key' => 'total_resi', 'label' => 'Total Resi', 'align' => 'center'],
                ['key' => 'pod', 'label' => 'POD', 'align' => 'center'],
                ['key' => 'dex', 'label' => 'DEX', 'align' => 'center'],
                ['key' => 'success_rate', 'label' => 'Rasio POD', 'align' => 'center'],
                ['key' => 'weight', 'label' => 'Berat (Act/Chg)', 'align' => 'right'],
                ['key' => 'cod_dfod', 'label' => 'COD / DFOD', 'align' => 'right'],
                ['key' => 'speed', 'label' => 'Kecepatan Antar', 'align' => 'center'],
                ['key' => 'grade', 'label' => 'Grade', 'align' => 'center'],
            ],
            'rows' => $rows->all(),
            'summary' => [
                ['label' => 'Total DRS Diimpor', 'value' => (string) $s['total_drs']],
                ['label' => 'Kurir Terukur', 'value' => $s['total_couriers'].' orang'],
                ['label' => 'Total Resi / AWB', 'value' => number_format($s['total_resi'], 0, ',', '.')],
                ['label' => 'Berhasil (POD)', 'value' => number_format($s['total_pod'], 0, ',', '.')],
                ['label' => 'Exception (DEX)', 'value' => number_format($s['total_dex'], 0, ',', '.')],
                ['label' => 'Rata-rata Keberhasilan', 'value' => number_format($s['success_rate'], 1).'%'],
            ],
            'notes' => [
                $rows->isEmpty()
                    ? 'Belum ada data export aplikasi TIKI (DRS) pada rentang tanggal ini.'
                    : "Data bersumber langsung dari hasil export DRS aplikasi TIKI. Total {$s['total_pod']} resi berhasil terkirim (POD) dari {$s['total_resi']} resi ({$s['success_rate']}%).",
            ],
        ];
    }

    // --------------------------------------------------------------------- tugas

    protected function tasksReport(array $f): array
    {
        $tasks = TaskAssignment::query()->with(['user:id,name', 'outlet:id,name,code,type,is_main_office', 'transferredTo:id,name'])
            ->whereBetween('assigned_date', [$f['from'], $f['to']])
            ->when($f['outlet_id'], fn ($q) => $q->where('outlet_id', $f['outlet_id']))
            ->when($f['user_id'], fn ($q) => $q->where('user_id', $f['user_id']))
            ->orderBy('assigned_date')->orderBy('scheduled_start_time')->get();

        $rows = $tasks->values()->map(function (TaskAssignment $t, $i) {
            $geofenceStr = $t->auto_checkin_at
                ? ('Check-In '.$t->auto_checkin_at->format('H:i').($t->auto_dwell_seconds ? ' ('.max(1, (int) ceil($t->auto_dwell_seconds / 60)).'m)' : ''))
                : ($t->is_location_valid ? 'Valid Manual' : 'Tanpa Check-In');

            $statusDetail = $t->statusLabel();
            if ($t->resolution_status === TaskAssignment::RESOLUTION_GAGAL && $t->failure_reason) {
                $statusDetail .= ' ('.$t->failure_reason.')';
            } elseif ($t->resolution_status === TaskAssignment::RESOLUTION_TRANSFER && $t->transferredTo) {
                $statusDetail .= ' -> '.$t->transferredTo->name;
            }

            $auditLabel = $t->has_discrepancy
                ? 'Anomali (Tanpa Auto Check-In)'
                : ($t->assigned_date->lt(today()) && ! $t->isReported() && ! $t->isFinal() ? 'Belum Lapor Akhir Hari' : 'Sesuai');

            return [
                'no' => $i + 1,
                'number' => $t->task_number,
                'date' => $t->assigned_date->format('d/m/Y'),
                'user' => $t->user?->name,
                'outlet' => $t->outlet?->name,
                'title' => $t->title,
                'geofence' => $geofenceStr,
                'duration' => $t->actual_duration_minutes !== null ? $t->actual_duration_minutes.' / '.$t->estimated_duration_minutes.' mnt' : '- / '.$t->estimated_duration_minutes.' mnt',
                'status' => $statusDetail,
                'audit' => $auditLabel,
            ];
        });

        $completed = $tasks->where('status', TaskAssignment::STATUS_COMPLETED);
        $onTime = $completed->filter(fn ($t) => (int) $t->deviationMinutes() <= 0)->count();
        $discrepancies = $tasks->where('has_discrepancy', true)->count();
        $locBad = $completed->where('is_location_valid', false)->count() + $discrepancies;

        $notes = [];
        if ($tasks->isEmpty()) {
            $notes[] = 'Tidak ada data penugasan pada periode dan filter yang dipilih.';
        } else {
            $notes[] = 'Rasio penyelesaian '.round($completed->count() / max(1, $tasks->where('status', '!=', 'cancelled')->count()) * 100, 1).'% dari seluruh tugas aktif.';
            $notes[] = $discrepancies > 0
                ? "Terdeteksi {$discrepancies} anomali pelaporan (dilaporkan selesai/pickup kosong tanpa bukti Auto Check-In di radius lokasi)."
                : 'Seluruh laporan akhir hari sinkron dengan rekaman kunjungan geofence otomatis.';
        }

        return [
            'columns' => [
                ['key' => 'no', 'label' => 'No', 'align' => 'center', 'width' => '3%'],
                ['key' => 'number', 'label' => 'No. Tugas', 'align' => 'left'],
                ['key' => 'date', 'label' => 'Tanggal', 'align' => 'center'],
                ['key' => 'user', 'label' => 'Karyawan', 'align' => 'left'],
                ['key' => 'outlet', 'label' => 'Gerai / Corp', 'align' => 'left'],
                ['key' => 'title', 'label' => 'Tugas', 'align' => 'left'],
                ['key' => 'geofence', 'label' => 'Log Geofence', 'align' => 'center'],
                ['key' => 'duration', 'label' => 'Durasi / SLA', 'align' => 'center'],
                ['key' => 'status', 'label' => 'Hasil Akhir Hari', 'align' => 'left'],
                ['key' => 'audit', 'label' => 'Audit', 'align' => 'center'],
            ],
            'rows' => $rows->all(),
            'summary' => [
                ['label' => 'Total Penugasan', 'value' => (string) $tasks->count()],
                ['label' => 'Berhasil / Pickup Kosong', 'value' => (string) $completed->count()],
                ['label' => 'Dilaporkan Gagal', 'value' => (string) $tasks->where('resolution_status', 'gagal')->count()],
                ['label' => 'Transfer Tugas', 'value' => (string) $tasks->where('resolution_status', 'transfer')->count()],
                ['label' => 'Tepat SLA', 'value' => $completed->count() ? round($onTime / $completed->count() * 100, 1).'%' : '-'],
                ['label' => 'Anomali Audit', 'value' => $discrepancies.' kasus'],
            ],
            'notes' => $notes,
        ];
    }

    // ------------------------------------------------------------------ presensi

    protected function attendanceReport(array $f): array
    {
        $items = $this->attendanceBridge->forDateRange(
            $f['from'],
            $f['to'],
            $f['user_id'] ? (int) $f['user_id'] : null
        );

        $rows = $items->values()->map(fn (Attendance $a, $i) => [
            'no' => $i + 1,
            'date' => $a->date->format('d/m/Y'),
            'user' => $a->user?->name,
            'nik' => $a->user?->nik ?: ($a->hsm_nik ?: '-'),
            'office' => $a->officeDisplayName().' ('.$a->officeRadiusMeters().'m)',
            'in' => $a->check_in_at?->format('H:i') ?? '-',
            'out' => $a->check_out_at?->format('H:i') ?? '-',
            'work' => $a->workDurationFormatted() ?? '-',
            'distance' => $a->formattedDistance($a->check_in_distance_meters !== null ? (float) $a->check_in_distance_meters : null),
            'late' => $a->late_minutes > 0 ? $a->late_minutes.' mnt' : '-',
            'status' => $a->statusLabel(),
        ]);

        $late = $items->where('status', Attendance::STATUS_LATE);

        return [
            'columns' => [
                ['key' => 'no', 'label' => 'No', 'align' => 'center', 'width' => '4%'],
                ['key' => 'date', 'label' => 'Tanggal', 'align' => 'center'],
                ['key' => 'user', 'label' => 'Karyawan', 'align' => 'left'],
                ['key' => 'nik', 'label' => 'NIK', 'align' => 'left'],
                ['key' => 'office', 'label' => 'Lokasi & Radius', 'align' => 'left'],
                ['key' => 'in', 'label' => 'Masuk', 'align' => 'center'],
                ['key' => 'out', 'label' => 'Pulang', 'align' => 'center'],
                ['key' => 'work', 'label' => 'Durasi Kerja', 'align' => 'center'],
                ['key' => 'distance', 'label' => 'Jarak GPS', 'align' => 'center'],
                ['key' => 'late', 'label' => 'Terlambat', 'align' => 'center'],
                ['key' => 'status', 'label' => 'Status', 'align' => 'center'],
            ],
            'rows' => $rows->all(),
            'summary' => [
                ['label' => 'Total Presensi', 'value' => (string) $items->count()],
                ['label' => 'Hadir Tepat Waktu', 'value' => (string) $items->where('status', Attendance::STATUS_ON_TIME)->count()],
                ['label' => 'Terlambat', 'value' => (string) $late->count()],
                ['label' => 'Rata-rata Keterlambatan', 'value' => $late->count() ? round($late->avg('late_minutes')).' mnt' : '-'],
                ['label' => 'Karyawan Hadir', 'value' => $items->pluck('user_id')->unique()->count().' orang'],
                ['label' => 'Belum Presensi Pulang', 'value' => (string) $items->filter(fn (Attendance $a) => $a->check_out_at === null)->count()],
            ],
            'notes' => [
                $items->isEmpty()
                    ? 'Tidak ada data presensi pada periode dan filter yang dipilih.'
                    : 'Data presensi tersinkronisasi langsung dari Portal Absensi HSM ('.$this->attendanceBridge->portalUrl().'). '
                      .($late->count() ? $late->count().' presensi tercatat terlambat.' : 'Seluruh presensi tercatat tepat waktu.'),
            ],
        ];
    }

    protected function filtersLabel(array $f): string
    {
        $parts = [];
        if ($f['outlet_id']) {
            $parts[] = 'Gerai: '.(\App\Models\Outlet::find($f['outlet_id'])?->name ?? '-');
        }
        if ($f['user_id']) {
            $parts[] = 'Karyawan: '.(User::find($f['user_id'])?->name ?? '-');
        }
        if ($f['grade']) {
            $parts[] = 'Grade: '.$f['grade'];
        }

        return $parts ? implode(' | ', $parts) : 'Semua Gerai & Semua Karyawan';
    }
}
