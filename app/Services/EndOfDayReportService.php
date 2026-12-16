<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\AppNotification;
use App\Models\DailyShiftReport;
use App\Models\GeofenceEvent;
use App\Models\Setting;
use App\Models\TaskAssignment;
use App\Models\User;
use App\Support\ActivityLogger;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EndOfDayReportService
{
    public function __construct(
        protected PerformanceScoringService $scoring,
    ) {}

    /**
     * Ambil seluruh tugas kurir pada tanggal laporan yang wajib direkonsiliasi
     * (termasuk tugas yang sudah sempat ditransfer hari itu agar tetap tampil utuh pada rekap kurir).
     *
     * @return Collection<int, TaskAssignment>
     */
    public function tasksForChecklist(User $user, Carbon|string|null $date = null): Collection
    {
        $dateStr = $date ? Carbon::parse($date)->toDateString() : today()->toDateString();

        return TaskAssignment::query()
            ->with([
                'outlet:id,name,code,type,radius_meters,is_main_office',
                'transferredTo:id,name,specialization',
                'transferredFrom.user:id,name',
            ])
            ->where('user_id', $user->id)
            ->whereDate('assigned_date', $dateStr)
            ->where(function ($q) {
                $q->where('status', '!=', TaskAssignment::STATUS_CANCELLED)
                    ->orWhere('resolution_status', TaskAssignment::RESOLUTION_TRANSFER);
            })
            ->orderBy('scheduled_start_time')
            ->orderBy('id')
            ->get();
    }

    /**
     * Validasi & simpan Laporan Wajib Akhir Hari (Checklist Rekonsiliasi).
     *
     * @param  array<int|string, array<string, mixed>>  $items  Keyed by task_id atau array berisi ['task_id' => ...]
     */
    public function submit(
        User $user,
        array $items,
        ?string $courierNotes = null,
        ?float $latitude = null,
        ?float $longitude = null,
        Carbon|string|null $date = null
    ): DailyShiftReport {
        $workDate = $date ? Carbon::parse($date)->startOfDay() : today();
        $dateStr = $workDate->toDateString();

        $tasks = $this->tasksForChecklist($user, $workDate);
        if ($tasks->isEmpty()) {
            throw new BusinessRuleException('Tidak ada daftar penugasan yang perlu dilaporkan untuk hari ini.');
        }

        // Normalisasi struktur input items ke map [task_id => payload].
        $itemMap = [];
        foreach ($items as $key => $val) {
            if (! is_array($val)) {
                continue;
            }
            $tid = isset($val['task_id']) ? (int) $val['task_id'] : (is_numeric($key) ? (int) $key : 0);
            if ($tid > 0) {
                $itemMap[$tid] = $val;
            }
        }

        $validationErrors = [];
        $validStatuses = array_keys(TaskAssignment::RESOLUTION_LABELS);
        $activeCouriers = User::freelancers()->active()->where('id', '!=', $user->id)->get()->keyBy('id');

        foreach ($tasks as $task) {
            $tid = $task->id;
            $submitted = $itemMap[$tid] ?? null;
            $status = is_array($submitted) ? trim((string) ($submitted['resolution_status'] ?? '')) : '';

            if ($status === '' || ! in_array($status, $validStatuses, true)) {
                $validationErrors["items.{$tid}.resolution_status"] = "Status akhir untuk tugas {$task->task_number} ({$task->outlet?->name}) wajib dipilih.";
                continue;
            }

            if ($status === TaskAssignment::RESOLUTION_GAGAL) {
                $reason = trim(strip_tags((string) ($submitted['failure_reason'] ?? '')));
                if (mb_strlen($reason) < 5) {
                    $validationErrors["items.{$tid}.failure_reason"] = "Alasan kegagalan wajib diisi (minimal 5 karakter) untuk tugas {$task->task_number}.";
                }
            }

            if ($status === TaskAssignment::RESOLUTION_TRANSFER) {
                $targetUserId = (int) ($submitted['transferred_to_user_id'] ?? 0);
                if ($targetUserId <= 0 || ! $activeCouriers->has($targetUserId)) {
                    $validationErrors["items.{$tid}.transferred_to_user_id"] = "Pilih kurir tujuan aktif untuk pengalihan tugas {$task->task_number}.";
                }
            }

            if ($status === TaskAssignment::RESOLUTION_PICKUP_KOSONG && ! $task->isPickupTask()) {
                $validationErrors["items.{$tid}.resolution_status"] = "Opsi Pickup Kosong hanya berlaku untuk tugas Pickup ({$task->task_number} adalah tugas pengantaran).";
            }
        }

        if (! empty($validationErrors)) {
            throw ValidationException::withMessages($validationErrors);
        }

        $now = now();
        $visitedOutletIds = $this->visitedOutletIdsForDate($user->id, $dateStr);

        $report = DB::transaction(function () use (
            $user,
            $tasks,
            $itemMap,
            $activeCouriers,
            $visitedOutletIds,
            $workDate,
            $dateStr,
            $now,
            $courierNotes,
            $latitude,
            $longitude
        ) {
            foreach ($tasks as $task) {
                $this->applyTaskResolution(
                    $task,
                    $user,
                    $itemMap[$task->id],
                    $activeCouriers,
                    $visitedOutletIds,
                    $workDate,
                    $now
                );
            }

            if ($latitude !== null && $longitude !== null) {
                $user->recordLiveLocation($latitude, $longitude);
            }

            return $this->syncShiftReportForDate($user, $workDate, $courierNotes, $latitude, $longitude, $now);
        });

        $this->scoring->calculateForUserDate($user, $workDate);

        return $report;
    }

    /**
     * Centang & laporkan status penyelesaian 1 tugas individu secara langsung dari halaman tugas kurir.
     * Jika seluruh tugas pada tanggal tersebut sudah dicentang, laporan akhir hari otomatis difinalisasi.
     *
     * @param  array<string, mixed>  $payload
     * @return array{task: TaskAssignment, reported_count: int, total_count: int, remaining_count: int, shift_report_finalized: bool}
     */
    public function reportSingleTask(User $user, TaskAssignment $task, array $payload): array
    {
        if ($task->user_id !== $user->id) {
            throw new BusinessRuleException('Anda tidak berhak melaporkan tugas milik kurir lain.');
        }

        if ($task->status === TaskAssignment::STATUS_CANCELLED && $task->resolution_status !== TaskAssignment::RESOLUTION_TRANSFER) {
            throw new BusinessRuleException('Tugas yang dibatalkan tidak dapat dilaporkan.');
        }

        $status = trim((string) ($payload['resolution_status'] ?? ''));
        $validStatuses = array_keys(TaskAssignment::RESOLUTION_LABELS);
        $activeCouriers = User::freelancers()->active()->where('id', '!=', $user->id)->get()->keyBy('id');

        $validationErrors = [];
        if ($status === '' || ! in_array($status, $validStatuses, true)) {
            $validationErrors['resolution_status'] = 'Pilih status penyelesaian tugas (Berhasil, Gagal, Transfer, atau Pickup Kosong).';
        } elseif ($status === TaskAssignment::RESOLUTION_GAGAL) {
            $reason = trim(strip_tags((string) ($payload['failure_reason'] ?? '')));
            if (mb_strlen($reason) < 5) {
                $validationErrors['failure_reason'] = 'Alasan kegagalan wajib diisi (minimal 5 karakter).';
            }
        } elseif ($status === TaskAssignment::RESOLUTION_TRANSFER) {
            $targetUserId = (int) ($payload['transferred_to_user_id'] ?? 0);
            if ($targetUserId <= 0 || ! $activeCouriers->has($targetUserId)) {
                $validationErrors['transferred_to_user_id'] = 'Pilih kurir tujuan aktif untuk pengalihan tugas.';
            }
        } elseif ($status === TaskAssignment::RESOLUTION_PICKUP_KOSONG && ! $task->isPickupTask()) {
            $validationErrors['resolution_status'] = 'Opsi Pickup Kosong hanya berlaku untuk tugas Pickup.';
        }

        if (! empty($validationErrors)) {
            throw ValidationException::withMessages($validationErrors);
        }

        $workDate = ($task->assigned_date instanceof Carbon ? $task->assigned_date->copy() : Carbon::parse($task->assigned_date))->startOfDay();
        $dateStr = $workDate->toDateString();
        $now = now();
        $visitedOutletIds = $this->visitedOutletIdsForDate($user->id, $dateStr);

        $lat = isset($payload['latitude']) && is_numeric($payload['latitude']) ? (float) $payload['latitude'] : null;
        $lng = isset($payload['longitude']) && is_numeric($payload['longitude']) ? (float) $payload['longitude'] : null;

        $summary = DB::transaction(function () use (
            $user,
            $task,
            $payload,
            $activeCouriers,
            $visitedOutletIds,
            $workDate,
            $now,
            $lat,
            $lng
        ) {
            $lockedTask = TaskAssignment::with('outlet')->lockForUpdate()->findOrFail($task->id);

            $this->applyTaskResolution(
                $lockedTask,
                $user,
                $payload,
                $activeCouriers,
                $visitedOutletIds,
                $workDate,
                $now
            );

            if ($lat !== null && $lng !== null) {
                $user->recordLiveLocation($lat, $lng);
            }

            $allTasks = $this->tasksForChecklist($user, $workDate);
            $reportedCount = $allTasks->filter(fn (TaskAssignment $t) => $t->isReported())->count();
            $totalCount = $allTasks->count();
            $remainingCount = max(0, $totalCount - $reportedCount);

            $finalized = false;
            if ($totalCount > 0 && $remainingCount === 0) {
                $existing = DailyShiftReport::where('user_id', $user->id)->whereDate('report_date', $workDate->toDateString())->first();
                $this->syncShiftReportForDate($user, $workDate, $existing?->courier_notes, $lat, $lng, $now);
                $finalized = true;
            }

            return [
                'task' => $lockedTask->fresh(['outlet', 'creator:id,name', 'transferredTo:id,name', 'transferredFrom.user:id,name']),
                'reported_count' => $reportedCount,
                'total_count' => $totalCount,
                'remaining_count' => $remainingCount,
                'shift_report_finalized' => $finalized,
            ];
        });

        if ($summary['shift_report_finalized']) {
            $this->scoring->calculateForUserDate($user, $workDate);
        }

        return $summary;
    }

    /**
     * @return Collection<int, int>
     */
    protected function visitedOutletIdsForDate(int $userId, string $dateStr): Collection
    {
        return GeofenceEvent::query()
            ->where('user_id', $userId)
            ->whereDate('work_date', $dateStr)
            ->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)
            ->pluck('outlet_id')
            ->filter()
            ->unique()
            ->flip();
    }

    /**
     * Terapkan perubahan status penyelesaian tugas (Berhasil, Gagal, Transfer, Pickup Kosong).
     */
    protected function applyTaskResolution(
        TaskAssignment $task,
        User $user,
        array $payload,
        Collection $activeCouriers,
        Collection $visitedOutletIds,
        Carbon $workDate,
        Carbon $now
    ): void {
        $resStatus = trim((string) $payload['resolution_status']);
        $itemNotes = trim(strip_tags((string) ($payload['notes'] ?? '')));
        $dateStr = $workDate->toDateString();

        $hasAutoVisit = $task->auto_checkin_at !== null
            || $visitedOutletIds->has($task->outlet_id)
            || ($task->is_location_valid === true);
        $isBranch = ! (bool) $task->outlet?->is_main_office;

        if (in_array($resStatus, [TaskAssignment::RESOLUTION_BERHASIL, TaskAssignment::RESOLUTION_PICKUP_KOSONG], true)) {
            $hasDiscrepancy = false;
            $discrepancyReason = null;

            if ($isBranch && ! $hasAutoVisit) {
                $hasDiscrepancy = true;
                $label = TaskAssignment::RESOLUTION_LABELS[$resStatus];
                $discrepancyReason = "Dilaporkan {$label} tanpa riwayat Auto Check-In di radius {$task->outlet?->name}";
            }

            $dwellMins = $task->auto_dwell_seconds !== null
                ? max(1, (int) ceil($task->auto_dwell_seconds / 60))
                : ($task->actual_duration_minutes ?? max(1, (int) min($task->estimated_duration_minutes, 15)));

            $defaultNote = $resStatus === TaskAssignment::RESOLUTION_PICKUP_KOSONG
                ? 'Pickup kosong (tidak ada barang di lokasi).'
                : 'Pekerjaan selesai dilaporkan pada rekonsiliasi tugas.';

            $task->update([
                'status' => TaskAssignment::STATUS_COMPLETED,
                'resolution_status' => $resStatus,
                'started_at' => $task->started_at ?? $task->auto_checkin_at ?? $now,
                'completed_at' => $task->auto_checkout_at ?? $task->completed_at ?? $now,
                'actual_duration_minutes' => $dwellMins,
                'notes' => $itemNotes !== '' ? $itemNotes : ($task->notes ?: $defaultNote),
                'failure_reason' => null,
                'is_location_valid' => $hasAutoVisit || ! $isBranch,
                'reported_at' => $now,
                'has_discrepancy' => $hasDiscrepancy,
                'discrepancy_reason' => $discrepancyReason,
            ]);
        } elseif ($resStatus === TaskAssignment::RESOLUTION_GAGAL) {
            $failureReason = trim(strip_tags((string) $payload['failure_reason']));

            $task->update([
                'status' => $task->auto_checkin_at ? TaskAssignment::STATUS_IN_PROGRESS : TaskAssignment::STATUS_PENDING,
                'resolution_status' => TaskAssignment::RESOLUTION_GAGAL,
                'failure_reason' => $failureReason,
                'notes' => $itemNotes !== '' ? $itemNotes : $task->notes,
                'is_location_valid' => $hasAutoVisit ? true : false,
                'reported_at' => $now,
                'has_discrepancy' => false,
                'discrepancy_reason' => null,
            ]);
        } elseif ($resStatus === TaskAssignment::RESOLUTION_TRANSFER) {
            $targetUserId = (int) $payload['transferred_to_user_id'];
            /** @var User $targetCourier */
            $targetCourier = $activeCouriers->get($targetUserId);
            $transferNote = trim(strip_tags((string) ($payload['transfer_notes'] ?? $itemNotes)));

            $alreadySpawned = TaskAssignment::where('transferred_from_task_id', $task->id)->exists();

            $task->update([
                'status' => TaskAssignment::STATUS_CANCELLED,
                'resolution_status' => TaskAssignment::RESOLUTION_TRANSFER,
                'transferred_to_user_id' => $targetCourier->id,
                'transfer_notes' => $transferNote !== '' ? $transferNote : null,
                'cancel_reason' => "Transfer tugas ke {$targetCourier->name}".($transferNote !== '' ? ": {$transferNote}" : ''),
                'failure_reason' => null,
                'reported_at' => $now,
                'has_discrepancy' => false,
                'discrepancy_reason' => null,
            ]);

            if (! $alreadySpawned) {
                $spawned = TaskAssignment::create([
                    'task_number' => TaskAssignment::generateNumber($workDate),
                    'user_id' => $targetCourier->id,
                    'outlet_id' => $task->outlet_id,
                    'title' => $task->title,
                    'description' => trim(($task->description ? $task->description."\n" : '')."Alihan dari {$user->name}".($transferNote !== '' ? " ({$transferNote})" : '')),
                    'task_type' => TaskAssignment::TYPE_ADHOC,
                    'activity_category' => $task->activity_category,
                    'assigned_date' => $dateStr,
                    'scheduled_start_time' => $task->scheduled_start_time,
                    'estimated_duration_minutes' => $task->estimated_duration_minutes,
                    'status' => TaskAssignment::STATUS_PENDING,
                    'transferred_from_task_id' => $task->id,
                    'created_by' => $user->id,
                ]);

                AppNotification::notifyTaskAssigned($spawned);
            }
        }
    }

    protected function syncShiftReportForDate(
        User $user,
        Carbon $workDate,
        ?string $courierNotes,
        ?float $latitude,
        ?float $longitude,
        Carbon $now
    ): DailyShiftReport {
        $dateStr = $workDate->toDateString();
        $tasks = $this->tasksForChecklist($user, $workDate);

        $deadlineStr = (string) Setting::get('eod_report_deadline_time', '18:00');
        $deadline = $workDate->copy()->setTimeFromTimeString(strlen($deadlineStr) === 5 ? $deadlineStr.':00' : $deadlineStr);
        $isLateSubmission = $now->greaterThan($deadline);

        $officeCheckoutAt = GeofenceEvent::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $dateStr)
            ->where('event_type', GeofenceEvent::TYPE_OFFICE_CHECKOUT)
            ->orderBy('recorded_at')
            ->value('recorded_at');

        $dayCheckins = GeofenceEvent::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $dateStr)
            ->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)
            ->get(['travel_distance_km', 'travel_duration_minutes']);

        $berhasil = $tasks->where('resolution_status', TaskAssignment::RESOLUTION_BERHASIL)->count();
        $gagal = $tasks->where('resolution_status', TaskAssignment::RESOLUTION_GAGAL)->count();
        $transfer = $tasks->where('resolution_status', TaskAssignment::RESOLUTION_TRANSFER)->count();
        $pickupKosong = $tasks->where('resolution_status', TaskAssignment::RESOLUTION_PICKUP_KOSONG)->count();
        $discrepancies = $tasks->where('has_discrepancy', true)->count();

        $shiftReport = DailyShiftReport::updateOrCreate(
            ['user_id' => $user->id, 'report_date' => $dateStr],
            [
                'auto_office_checkout_at' => $officeCheckoutAt,
                'total_tasks' => $tasks->count(),
                'berhasil_count' => $berhasil,
                'gagal_count' => $gagal,
                'transfer_count' => $transfer,
                'pickup_kosong_count' => $pickupKosong,
                'discrepancy_count' => $discrepancies,
                'total_travel_distance_km' => round((float) $dayCheckins->sum('travel_distance_km'), 3),
                'total_travel_duration_minutes' => (int) $dayCheckins->sum('travel_duration_minutes'),
                'total_visits_count' => $dayCheckins->count(),
                'is_late_submission' => $isLateSubmission,
                'courier_notes' => $courierNotes ? trim(strip_tags($courierNotes)) : null,
                'submitted_at' => $now,
                'submitted_latitude' => $latitude,
                'submitted_longitude' => $longitude,
            ]
        );

        ActivityLogger::log(
            'shift_report.submitted',
            "Laporan akhir hari {$user->name}: {$berhasil} berhasil, {$pickupKosong} pickup kosong, {$gagal} gagal, {$transfer} transfer",
            $shiftReport,
            $user->id
        );

        return $shiftReport;
    }
}
