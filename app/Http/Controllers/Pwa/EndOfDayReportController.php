<?php

namespace App\Http\Controllers\Pwa;

use App\Http\Controllers\Controller;
use App\Models\DailyShiftReport;
use App\Models\GeofenceEvent;
use App\Models\Setting;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\AutoGeofenceService;
use App\Services\EndOfDayReportService;
use Illuminate\Http\Request;

class EndOfDayReportController extends Controller
{
    public function show(
        Request $request,
        EndOfDayReportService $eod,
        AutoGeofenceService $geofence,
        AttendanceService $attendance
    ) {
        $user = $request->user();
        $today = today();

        $tasks = $eod->tasksForChecklist($user, $today);
        $existingReport = DailyShiftReport::where('user_id', $user->id)
            ->whereDate('report_date', $today)
            ->first();

        $events = GeofenceEvent::query()
            ->with('outlet:id,name,code,type,is_main_office')
            ->where('user_id', $user->id)
            ->whereDate('work_date', $today)
            ->orderBy('recorded_at')
            ->get();

        $visitedOutletIds = $events
            ->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)
            ->pluck('outlet_id')
            ->filter()
            ->unique()
            ->all();

        $fellowCouriers = User::freelancers()
            ->active()
            ->where('id', '!=', $user->id)
            ->orderBy('name')
            ->get(['id', 'name', 'specialization']);

        return view('pwa.end-of-day', [
            'tasks' => $tasks,
            'existingReport' => $existingReport,
            'timeline' => $geofence->formatTimeline($events),
            'visitedOutletIds' => $visitedOutletIds,
            'fellowCouriers' => $fellowCouriers,
            'deadlineTime' => Setting::get('eod_report_deadline_time', '18:00'),
            'attendance' => $attendance->today($user),
        ]);
    }

    public function submit(Request $request, EndOfDayReportService $eod)
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'courier_notes' => ['nullable', 'string', 'max:1000'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ], [
            'items.required' => 'Daftar pekerjaan harian wajib diisi statusnya.',
        ]);

        $report = $eod->submit(
            $request->user(),
            $data['items'],
            $data['courier_notes'] ?? null,
            isset($data['latitude']) ? (float) $data['latitude'] : null,
            isset($data['longitude']) ? (float) $data['longitude'] : null
        );

        $summaryMsg = "Laporan Akhir Hari berhasil disimpan ({$report->berhasil_count} berhasil, {$report->pickup_kosong_count} pickup kosong, {$report->gagal_count} gagal, {$report->transfer_count} transfer).";

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'ok' => true,
                'message' => $summaryMsg,
                'report_id' => $report->id,
                'discrepancy_count' => $report->discrepancy_count,
                'redirect' => route('pwa.workspace'),
            ]);
        }

        return redirect()->route('pwa.workspace')->with('success', $summaryMsg);
    }
}
