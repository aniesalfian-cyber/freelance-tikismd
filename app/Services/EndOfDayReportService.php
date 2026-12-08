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
        $deadlineStr = (string) Setting::get('eod_report_deadline_time', '18:00');
        $deadline = $workDate->copy()->setTimeFromTimeString(strlen($deadlineStr) === 5 ? $deadlineStr.':00' : $deadlineStr);
        $isLateSubmission = $now->greaterThan($deadline);

        $visitedOutletIds = GeofenceEvent::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $dateStr)
            ->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)
            ->pluck('outlet_id')
            ->filter()
            ->unique()
            ->flip();

        $officeCheckoutAt = GeofenceEvent::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $dateStr)
            ->where('event_type', GeofenceEvent::TYPE_OFFICE_CHECKOUT)
            ->orderBy('recorded_at')
            ->value('recorded_at');

        $report = DB::transaction(function () use (
            $user,
            $tasks,
            $itemMap,
            $activeCouriers,
            $visitedOutletIds,
            $officeCheckoutAt,
            $workDate,
            $dateStr,
            $now,
            $isLateSubmission,
            $courierNotes,
            $latitude,
            $longitude
        ) {
            $counts = [
                TaskAssignment::RESOLUTION_BERHASIL => 0,
                TaskAssignment::RESOLUTION_GAGAL => 0,
                TaskAssignment::RESOLUTION_TRANSFER => 0,
                TaskAssignment::RESOLUTION_PICKUP_KOSONG => 0,
            ];
            $discrepancies = 0;

            foreach ($tasks as $task) {
                $payload = $itemMap[$task->id];
                $resStatus = trim((string) $payload['resolution_status']);
                $itemNotes = trim(strip_tags((string) ($payload['notes'] ?? '')));
                $counts[$resStatus]++;

                $hasAutoVisit = $task->auto_checkin_at !== null
                    || $visitedOutletIds->has($task->outlet_id)
                    || ($task->is_location_valid === true);
                $isBranch = ! (bool) $task->outlet?->is_main_office;

                $hasDiscrepancy = false;
                $discrepancyReason = null;

                if (in_array($resStatus, [TaskAssignment::RESOLUTION_BERHASIL, TaskAssignment::RESOLUTION_PICKUP_KOSONG], true)) {
                    if ($isBranch && ! $hasAutoVisit) {
                        $hasDiscrepancy = true;
                        $label = TaskAssignment::RESOLUTION_LABELS[$resStatus];
                        $discrepancyReason = "Dilaporkan {$label} tanpa riwayat Auto Check-In di radius {$task->outlet?->name}";
                        $discrepancies++;
                    }

                    $dwellMins = $task->auto_dwell_seconds !== null
                        ? max(1, (int) ceil($task->auto_dwell_seconds / 60))
                        : ($task->actual_duration_minutes ?? max(1, (int) min($task->estimated_duration_minutes, 15)));

                    $defaultNote = $resStatus === TaskAssignment::RESOLUTION_PICKUP_KOSONG
                        ? 'Pickup kosong (tidak ada barang di lokasi).'
                        : 'Pekerjaan selesai dilaporkan pada rekonsiliasi akhir hari.';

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

                    // Cegah duplikasi tugas turunan bila kurir menyimpan ulang laporan akhir hari.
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

            if ($latitude !== null && $longitude !== null) {
                $user->recordLiveLocation($latitude, $longitude);
            }

            $dayCheckins = GeofenceEvent::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $dateStr)
                ->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)
                ->get(['travel_distance_km', 'travel_duration_minutes']);

            $shiftReport = DailyShiftReport::updateOrCreate(
                ['user_id' => $user->id, 'report_date' => $dateStr],
                [
                    'auto_office_checkout_at' => $officeCheckoutAt,
                    'total_tasks' => $tasks->count(),
                    'berhasil_count' => $counts[TaskAssignment::RESOLUTION_BERHASIL],
                    'gagal_count' => $counts[TaskAssignment::RESOLUTION_GAGAL],
                    'transfer_count' => $counts[TaskAssignment::RESOLUTION_TRANSFER],
                    'pickup_kosong_count' => $counts[TaskAssignment::RESOLUTION_PICKUP_KOSONG],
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
                "Laporan akhir hari {$user->name}: {$counts['berhasil']} berhasil, {$counts['pickup_kosong']} pickup kosong, {$counts['gagal']} gagal, {$counts['transfer']} transfer",
                $shiftReport,
                $user->id
            );

            return $shiftReport;
        });

        $this->scoring->calculateForUserDate($user, $workDate);

        return $report;
    }
}
