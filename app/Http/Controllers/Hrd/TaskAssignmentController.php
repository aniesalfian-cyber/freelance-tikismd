<?php

namespace App\Http\Controllers\Hrd;

use App\Http\Controllers\Controller;
use App\Models\DailyShiftReport;
use App\Models\Outlet;
use App\Models\Setting;
use App\Models\TaskAssignment;
use App\Models\User;
use App\Services\DailyTaskGenerator;
use App\Services\TaskService;
use App\Support\ActivityLogger;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TaskAssignmentController extends Controller
{
    public function index(Request $request)
    {
        $date = $request->filled('date') ? Carbon::parse($request->date) : today();
        $range = $request->get('range') === 'all';

        $base = TaskAssignment::query()
            ->when(! $range, fn ($q) => $q->whereDate('assigned_date', $date))
            ->when($request->filled('division'), fn ($q) => $q->whereHas('user', fn ($u) => $u->where('specialization', $request->division)))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->user_id))
            ->when($request->filled('outlet_id'), fn ($q) => $q->where('outlet_id', $request->outlet_id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('resolution'), function ($q) use ($request) {
                if ($request->resolution === 'unreported') {
                    $q->whereNull('resolution_status')->where('status', '!=', TaskAssignment::STATUS_CANCELLED);
                } else {
                    $q->where('resolution_status', $request->resolution);
                }
            })
            ->when($request->boolean('discrepancy'), fn ($q) => $q->where('has_discrepancy', true))
            ->when($request->filled('type'), fn ($q) => $q->where('task_type', $request->type))
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w->where('title', 'like', "%{$request->q}%")->orWhere('task_number', 'like', "%{$request->q}%")));

        $counts = (clone $base)->select('status', DB::raw('COUNT(*) as c'))->groupBy('status')->pluck('c', 'status');
        $discrepancyCount = (clone $base)->where('has_discrepancy', true)->count();

        $deadlineStr = substr((string) Setting::get('eod_report_deadline_time', '18:00'), 0, 5);
        $isDateOverdueForEod = $date->lt(today()) || ($date->isToday() && now()->format('H:i') > $deadlineStr);
        $overdueCouriers = collect();
        if (! $range && $isDateOverdueForEod) {
            $submittedIds = DailyShiftReport::whereDate('report_date', $date)->pluck('user_id');
            $unreportedCourierIds = TaskAssignment::whereDate('assigned_date', $date)
                ->notCancelled()
                ->whereNull('reported_at')
                ->where('status', '!=', TaskAssignment::STATUS_COMPLETED)
                ->whereNotIn('user_id', $submittedIds)
                ->distinct()
                ->pluck('user_id');
            if ($unreportedCourierIds->isNotEmpty()) {
                $overdueCouriers = User::whereIn('id', $unreportedCourierIds)->orderBy('name')->get(['id', 'name']);
            }
        }

        $tasks = (clone $base)->with([
            'user:id,name,specialization',
            'outlet:id,name,code,type,is_main_office',
            'transferredTo:id,name',
            'transferredFrom.user:id,name',
        ])->orderByDesc('assigned_date')->orderBy('scheduled_start_time')->paginate(18)->withQueryString();

        $request->session()->put('hrd_tasks_return_url', $request->fullUrl());

        return view('hrd.tasks.index', [
            'tasks' => $tasks,
            'counts' => $counts,
            'discrepancyCount' => $discrepancyCount,
            'overdueCouriers' => $overdueCouriers,
            'eodDeadline' => $deadlineStr,
            'date' => $date,
            'range' => $range,
            'freelancers' => User::freelancers()->orderBy('name')->get(['id', 'name', 'specialization']),
            'outlets' => Outlet::orderBy('name')->get(['id', 'name', 'code', 'type', 'is_main_office']),
            'divisions' => User::DIVISIONS,
        ]);
    }

    public function create()
    {
        return view('hrd.tasks.form', [
            'task' => new TaskAssignment(['task_type' => TaskAssignment::TYPE_ADHOC, 'assigned_date' => today(), 'scheduled_start_time' => now()->addMinutes(30)->format('H:i'), 'estimated_duration_minutes' => 30]),
            'freelancers' => User::freelancers()->active()->orderBy('name')->get(),
            'outlets' => Outlet::active()->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'user_ids' => ['required', 'array', 'min:1'],
            'user_ids.*' => ['exists:users,id'],
            'outlet_id' => ['required', 'exists:outlets,id'],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'task_type' => ['required', 'in:'.TaskAssignment::TYPE_FIXED.','.TaskAssignment::TYPE_ADHOC],
            'assigned_date' => ['required', 'date', 'after_or_equal:today'],
            'scheduled_start_time' => ['required', 'date_format:H:i'],
            'estimated_duration_minutes' => ['required', 'integer', 'min:5', 'max:720'],
        ], ['user_ids.required' => 'Pilih minimal satu karyawan.', 'assigned_date.after_or_equal' => 'Tanggal penugasan tidak boleh di masa lalu.']);

        $date = Carbon::parse($data['assigned_date']);
        $users = User::freelancers()->active()->whereIn('id', $data['user_ids'])->get();
        if ($users->isEmpty()) {
            return back()->withInput()->with('error', 'Karyawan yang dipilih tidak aktif / tidak valid.');
        }

        $created = DB::transaction(function () use ($data, $users, $request, $date) {
            return $users->map(function (User $u) use ($data, $request, $date) {
                $task = TaskAssignment::create([
                    'task_number' => TaskAssignment::generateNumber($date),
                    'user_id' => $u->id,
                    'outlet_id' => $data['outlet_id'],
                    'title' => $data['title'],
                    'description' => $data['description'] ?? null,
                    'task_type' => $data['task_type'],
                    'assigned_date' => $date->toDateString(),
                    'scheduled_start_time' => $data['scheduled_start_time'].':00',
                    'estimated_duration_minutes' => $data['estimated_duration_minutes'],
                    'status' => TaskAssignment::STATUS_PENDING,
                    'created_by' => $request->user()->id,
                ]);
                \App\Models\AppNotification::notifyTaskAssigned($task);

                return $task;
            });
        });

        ActivityLogger::log('task.created', "Menugaskan '{$data['title']}' kepada {$created->count()} karyawan", $created->first());

        return redirect()->route('hrd.tasks.index', ['date' => $date->toDateString()])
            ->with('success', "{$created->count()} penugasan berhasil dibuat dan notifikasi dikirim ke kurir.");
    }

    /**
     * Penugasan dadakan langsung dari Peta Sebaran Posisi Karyawan (Dashboard HRD).
     */
    public function quickAssign(Request $request)
    {
        $data = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'outlet_id' => ['required', 'exists:outlets,id'],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'estimated_duration_minutes' => ['required', 'integer', 'min:5', 'max:720'],
        ]);

        $courier = User::freelancers()->active()->findOrFail($data['user_id']);
        $today = today();

        $task = DB::transaction(function () use ($data, $courier, $request, $today) {
            $t = TaskAssignment::create([
                'task_number' => TaskAssignment::generateNumber($today),
                'user_id' => $courier->id,
                'outlet_id' => $data['outlet_id'],
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'task_type' => TaskAssignment::TYPE_ADHOC,
                'assigned_date' => $today->toDateString(),
                'scheduled_start_time' => now()->addMinutes(5)->format('H:i:00'),
                'estimated_duration_minutes' => (int) $data['estimated_duration_minutes'],
                'status' => TaskAssignment::STATUS_PENDING,
                'created_by' => $request->user()->id,
            ]);

            \App\Models\AppNotification::notifyTaskAssigned($t);

            return $t;
        });

        ActivityLogger::log('task.quick_assigned', "Tugas dadakan '{$task->title}' dikirim ke {$courier->name} dari Peta Live", $task);

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'ok' => true,
                'message' => "Tugas dadakan '{$task->title}' berhasil dikirim ke {$courier->name} beserta Push Notifikasi!",
                'task' => [
                    'id' => $task->id,
                    'task_number' => $task->task_number,
                    'title' => $task->title,
                ],
            ]);
        }

        return back()->with('success', "Tugas dadakan '{$task->title}' berhasil dikirim ke {$courier->name}!");
    }

    public function downloadTemplate(\App\Services\TaskExcelService $excelService)
    {
        return $excelService->generateTemplate();
    }

    public function showImport()
    {
        return view('hrd.tasks.import');
    }

    public function import(Request $request, \App\Services\TaskExcelService $excelService): RedirectResponse
    {
        $request->validate([
            'excel_file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240'],
        ], [
            'excel_file.required' => 'Pilih file Excel format (.xlsx / .csv) yang akan diimpor.',
            'excel_file.mimes' => 'Format file harus berupa Excel (.xlsx / .xls) atau .csv.',
            'excel_file.max' => 'Ukuran file maksimal adalah 10 MB.',
        ]);

        $result = $excelService->importTasks($request->file('excel_file'), $request->user()->id);
        $skippedDuplicates = (int) ($result['skipped_duplicates'] ?? 0);
        $duplicates = $result['duplicates'] ?? [];
        $dates = $result['dates'] ?? [];

        if (! $result['success']) {
            return back()->with('error', 'Gagal mengimpor tugas: '.implode(' | ', array_slice($result['errors'], 0, 3)))
                ->with('import_errors', $result['errors'])
                ->with('import_duplicates', $duplicates);
        }

        $redirectParams = [];
        if (count($dates) === 1) {
            $redirectParams['date'] = $dates[0];
        } elseif (count($dates) > 1) {
            $redirectParams['range'] = 'all';
        }

        if ($result['imported'] === 0 && $skippedDuplicates > 0) {
            ActivityLogger::log('task.import_skipped', "Import Excel dilewati: {$skippedDuplicates} baris tugas sudah terdaftar (duplikat)");

            return redirect()->route('hrd.tasks.index', $redirectParams)
                ->with('warning', "Tidak ada tugas baru yang ditambahkan. Seluruh {$skippedDuplicates} baris pada file Excel sudah terdaftar dan dilewati otomatis.")
                ->with('import_duplicates', $duplicates);
        }

        $logDesc = "Mengimpor {$result['imported']} tugas kurir dari Excel";
        if ($skippedDuplicates > 0) {
            $logDesc .= " ({$skippedDuplicates} duplikat dilewati)";
        }
        ActivityLogger::log('task.imported', $logDesc);

        $msg = "{$result['imported']} penugasan kurir berhasil diimpor ke sistem.";
        if ($skippedDuplicates > 0) {
            $msg .= " {$skippedDuplicates} baris duplikat dilewati otomatis.";
        }
        if (! empty($result['errors'])) {
            $msg .= ' '.count($result['errors']).' baris tidak valid dilewati.';
        }

        return redirect()->route('hrd.tasks.index', $redirectParams)
            ->with('success', $msg)
            ->with('import_errors', $result['errors'])
            ->with('import_duplicates', $duplicates);
    }

    public function show(Request $request, TaskAssignment $task, \App\Services\CourierMonitoringService $monitoring)
    {
        $task->load([
            'user',
            'outlet',
            'creator:id,name',
            'template:id,title',
            'transferredTo:id,name,specialization',
            'transferredFrom.user:id,name',
            'geofenceEvents' => fn ($q) => $q->with(['outlet:id,name', 'originOutlet:id,name'])->orderBy('recorded_at'),
        ]);

        $dayReport = ($task->user && $task->assigned_date)
            ? $monitoring->buildCourierActivityReport($task->user, $task->assigned_date, $task->assigned_date)
            : null;

        $prev = url()->previous();
        $hostPrefix = $request->getSchemeAndHttpHost();
        $savedReturn = $request->session()->get('hrd_tasks_return_url', route('hrd.tasks.index'));

        if (
            $prev
            && str_starts_with($prev, $hostPrefix)
            && $prev !== $request->fullUrl()
            && ! str_contains($prev, '/tasks/'.$task->id.'/edit')
            && ! str_contains($prev, '/login')
        ) {
            $backUrl = $prev;
        } else {
            $backUrl = $savedReturn;
        }

        return view('hrd.tasks.show', [
            'task' => $task,
            'dayReport' => $dayReport,
            'backUrl' => $backUrl,
        ]);
    }

    public function edit(TaskAssignment $task)
    {
        if ($task->status !== TaskAssignment::STATUS_PENDING) {
            return redirect()->route('hrd.tasks.show', $task)->with('error', 'Hanya tugas berstatus Belum Diproses yang dapat diubah.');
        }

        return view('hrd.tasks.form', [
            'task' => $task,
            'freelancers' => User::freelancers()->active()->orderBy('name')->get(),
            'outlets' => Outlet::active()->orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, TaskAssignment $task): RedirectResponse
    {
        if ($task->status !== TaskAssignment::STATUS_PENDING) {
            return redirect()->route('hrd.tasks.show', $task)->with('error', 'Hanya tugas berstatus Belum Diproses yang dapat diubah.');
        }

        $data = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'outlet_id' => ['required', 'exists:outlets,id'],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'task_type' => ['required', 'in:'.TaskAssignment::TYPE_FIXED.','.TaskAssignment::TYPE_ADHOC],
            'assigned_date' => ['required', 'date'],
            'scheduled_start_time' => ['required', 'date_format:H:i'],
            'estimated_duration_minutes' => ['required', 'integer', 'min:5', 'max:720'],
        ]);
        $data['scheduled_start_time'] .= ':00';

        $task->update($data);
        ActivityLogger::log('task.updated', "Memperbarui tugas {$task->task_number}", $task);

        return redirect()->route('hrd.tasks.show', $task)->with('success', 'Penugasan berhasil diperbarui.');
    }

    public function cancel(Request $request, TaskAssignment $task, TaskService $tasks): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']], ['reason.required' => 'Alasan pembatalan wajib diisi.']);
        $tasks->cancel($task, $request->user(), $data['reason']);

        return back()->with('success', 'Tugas dibatalkan.');
    }

    public function destroy(TaskAssignment $task): RedirectResponse
    {
        if ($task->status !== TaskAssignment::STATUS_PENDING) {
            return back()->with('error', 'Hanya tugas berstatus Belum Diproses yang dapat dihapus. Gunakan pembatalan untuk tugas lain.');
        }
        $number = $task->task_number;
        $task->delete();
        ActivityLogger::log('task.deleted', "Menghapus tugas {$number}");

        return redirect()->route('hrd.tasks.index')->with('success', 'Penugasan dihapus.');
    }

    public function generate(Request $request, DailyTaskGenerator $generator): RedirectResponse
    {
        $data = $request->validate(['date' => ['required', 'date', 'after_or_equal:today']], ['date.after_or_equal' => 'Tanggal generate tidak boleh di masa lalu.']);
        $count = $generator->generate($data['date'], $request->user());
        ActivityLogger::log('task.generated', "Generate tugas harian {$data['date']}: {$count} tugas");

        return back()->with('success', $count ? "{$count} tugas harian baru berhasil digenerate." : 'Tidak ada tugas baru (semua template sudah tergenerate atau tidak ada template aktif).');
    }
}
