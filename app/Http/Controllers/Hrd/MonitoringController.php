<?php

namespace App\Http\Controllers\Hrd;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\User;
use App\Services\CourierMonitoringService;
use App\Services\ReportService;
use App\Services\RouteMapImageService;
use App\Support\ActivityLogger;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MonitoringController extends Controller
{
    public function __construct(protected CourierMonitoringService $monitoring) {}

    public function pickup(Request $request)
    {
        return $this->renderMap($request, 'pickup');
    }

    public function delivery(Request $request)
    {
        return $this->renderMap($request, 'delivery');
    }

    protected function renderMap(Request $request, string $mode)
    {
        $date = $request->filled('date') ? Carbon::parse($request->date) : today();
        $userId = $request->filled('user_id') ? (int) $request->user_id : null;

        $data = $this->monitoring->buildMonitoringData($mode, $date, $userId);

        return view('hrd.monitoring.map', [
            'mode' => $mode,
            'title' => $mode === 'pickup' ? 'Monitoring Live Map Pickup' : 'Monitoring Live Map Delivery',
            'subtitle' => $mode === 'pickup'
                ? 'Pantau rute perjalanan langsung dan log kunjungan gerai/corporate kurir Pickup'
                : 'Pantau rute perjalanan langsung dan log aktivitas lapangan kurir Delivery',
            'data' => $data,
            'selectedDate' => $date->toDateString(),
            'selectedUserId' => $userId,
        ]);
    }

    public function liveData(Request $request, string $type): JsonResponse
    {
        $date = $request->filled('date') ? Carbon::parse($request->date) : today();
        $userId = $request->filled('user_id') ? (int) $request->user_id : null;

        return response()->json([
            'ok' => true,
            'data' => $this->monitoring->buildMonitoringData($type, $date, $userId),
        ]);
    }

    public function courierDetail(Request $request, User $user, RouteMapImageService $mapImage)
    {
        abort_unless($user->isFreelancer(), 404);

        [$from, $to] = $this->resolveRange($request);
        $report = $this->monitoring->buildCourierActivityReport($user, $from, $to);
        $routeMapDataUri = $mapImage->renderRoutePngDataUri(
            $report['map_data'],
            (float) $report['summary']['total_distance_km']
        );

        $backMode = $request->get('mode', $user->isPickupCourier() ? 'pickup' : 'delivery');
        $backRoute = $backMode === 'delivery' ? 'hrd.monitoring.delivery' : 'hrd.monitoring.pickup';
        $couriersList = User::freelancers()->active()->orderBy('name')->get(['id', 'name', 'specialization']);

        return view('hrd.monitoring.courier-detail', [
            'courier' => $user,
            'report' => $report,
            'routeMapDataUri' => $routeMapDataUri,
            'fromDate' => $from->toDateString(),
            'toDate' => $to->toDateString(),
            'backUrl' => route($backRoute, ['date' => $from->toDateString()]),
            'backMode' => $backMode,
            'couriersList' => $couriersList,
        ]);
    }

    public function courierPdf(Request $request, User $user, RouteMapImageService $mapImage, ReportService $reportService)
    {
        abort_unless($user->isFreelancer(), 404);

        [$from, $to] = $this->resolveRange($request);
        $report = $this->monitoring->buildCourierActivityReport($user, $from, $to);
        $routeMapDataUri = $mapImage->renderRoutePngDataUri(
            $report['map_data'],
            (float) $report['summary']['total_distance_km']
        );

        $docNumber = $reportService->documentNumber();
        ActivityLogger::log('report.export', "Ekspor PDF Laporan Aktivitas {$user->name} ({$from->toDateString()} s/d {$to->toDateString()})", $user);

        $pdf = Pdf::loadView('hrd.monitoring.courier-pdf', [
            'courier' => $user,
            'report' => $report,
            'routeMapDataUri' => $routeMapDataUri,
            'documentNumber' => $docNumber,
            'company' => [
                'name' => Setting::get('company_name'),
                'address' => Setting::get('company_address'),
                'contact' => Setting::get('company_contact'),
            ],
        ])->setPaper('a4', 'portrait');

        $slug = str($user->name)->slug();

        return $pdf->download("HSM-Aktivitas-{$slug}-{$from->format('Ymd')}-{$to->format('Ymd')}.pdf");
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function resolveRange(Request $request): array
    {
        if ($request->filled('from') || $request->filled('to')) {
            $from = Carbon::parse($request->input('from', $request->input('to')))->startOfDay();
            $to = Carbon::parse($request->input('to', $from->toDateString()))->endOfDay();
        } elseif ($request->filled('date')) {
            $from = Carbon::parse($request->input('date'))->startOfDay();
            $to = $from->copy()->endOfDay();
        } else {
            $from = today()->startOfDay();
            $to = today()->endOfDay();
        }

        if ($to->lt($from)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }

        return [$from, $to];
    }
}
