<?php

namespace App\Http\Controllers\Pwa;

use App\Http\Controllers\Controller;
use App\Models\DailyShiftReport;
use App\Models\GeofenceEvent;
use App\Models\Outlet;
use App\Models\PerformanceLog;
use App\Models\Setting;
use App\Models\TaskAssignment;
use App\Services\AttendanceService;
use App\Services\AutoGeofenceService;
use Illuminate\Http\Request;

class WorkspaceController extends Controller
{
    public function index(Request $request, AttendanceService $attendance, AutoGeofenceService $geofence)
    {
        $user = $request->user();
        $tasks = TaskAssignment::with(['outlet:id,name,code,type,is_main_office', 'transferredTo:id,name'])
            ->where('user_id', $user->id)
            ->whereDate('assigned_date', today())
            ->where(function ($q) {
                $q->where('status', '!=', TaskAssignment::STATUS_CANCELLED)
                    ->orWhere('resolution_status', TaskAssignment::RESOLUTION_TRANSFER);
            })
            ->orderBy('scheduled_start_time')
            ->get();

        $reportedCount = $tasks->filter(fn (TaskAssignment $t) => $t->isReported() || $t->status === TaskAssignment::STATUS_COMPLETED)->count();
        $unreportedCount = max(0, $tasks->count() - $reportedCount);
        $active = $tasks->firstWhere('status', TaskAssignment::STATUS_IN_PROGRESS);
        $next = $tasks->firstWhere('status', TaskAssignment::STATUS_PENDING);

        $todayAtt = $attendance->today($user);
        $todayStatus = $todayAtt ?? $attendance->todayStatus($user);

        $events = GeofenceEvent::query()
            ->with('outlet:id,name,code,type,is_main_office')
            ->where('user_id', $user->id)
            ->whereDate('work_date', today())
            ->orderBy('recorded_at')
            ->get();

        $shiftReport = DailyShiftReport::where('user_id', $user->id)
            ->whereDate('report_date', today())
            ->first();

        return view('pwa.workspace', [
            'attendance' => $todayAtt,
            'todayStatus' => $todayStatus,
            'portalUrl' => $attendance->portalUrl(),
            'office' => Outlet::mainOffice(),
            'tasks' => $tasks,
            'done' => $reportedCount,
            'unreportedCount' => $unreportedCount,
            'total' => $tasks->count(),
            'active' => $active,
            'next' => $next,
            'timeline' => $geofence->formatTimeline($events),
            'shiftReport' => $shiftReport,
            'eodDeadline' => Setting::get('eod_report_deadline_time', '18:00'),
            'todayLog' => PerformanceLog::where('user_id', $user->id)->whereDate('evaluation_date', today())->first(),
            'monthAvg' => round((float) PerformanceLog::where('user_id', $user->id)->where('evaluation_date', '>=', today()->subDays(29))->avg('final_kpi_score'), 2),
        ]);
    }
}
