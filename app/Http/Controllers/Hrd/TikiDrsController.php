<?php

namespace App\Http\Controllers\Hrd;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\TikiDrsImport;
use App\Models\User;
use App\Services\ReportService;
use App\Services\TikiDrsService;
use App\Support\ActivityLogger;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TikiDrsController extends Controller
{
    public function __construct(protected TikiDrsService $tikiDrs) {}

    public function index(Request $request)
    {
        $filters = [
            'from' => $request->input('from', today()->subDays(29)->toDateString()),
            'to' => $request->input('to', today()->toDateString()),
            'user_id' => $request->input('user_id'),
            'sta_code' => $request->input('sta_code'),
        ];

        $data = $this->tikiDrs->buildPerformanceSummary($filters);

        return view('hrd.tiki-drs.index', [
            'data' => $data,
            'filters' => $filters,
            'couriers' => User::freelancers()->orderBy('name')->get(['id', 'name', 'nik', 'specialization', 'tiki_courier_code']),
        ]);
    }

    public function import(Request $request): RedirectResponse
    {
        $request->validate([
            'files' => ['required', 'array', 'min:1'],
            'files.*' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:15360'],
            'user_id' => ['nullable', 'exists:users,id'],
        ], [
            'files.required' => 'Pilih minimal 1 file export DRS aplikasi TIKI (.xlsx, .xls, atau .csv).',
            'files.*.mimes' => 'Format file harus Excel (.xlsx / .xls) atau CSV.',
        ]);

        $manualUserId = $request->filled('user_id') ? (int) $request->user_id : null;
        $res = $this->tikiDrs->importFiles($request->file('files', []), $request->user()->id, $manualUserId);

        if ($res['imported_drs'] === 0) {
            $errMsg = ! empty($res['errors']) ? implode(' ', $res['errors']) : 'Tidak ada data DRS yang berhasil diimpor.';

            return back()->with('error', $errMsg);
        }

        $firstImport = TikiDrsImport::query()->orderByDesc('drs_date')->first();
        $msg = "Berhasil mengimpor {$res['imported_drs']} DRS ({$res['total_items']} resi: {$res['pod_total']} POD, {$res['dex_total']} DEX).";
        if (! empty($res['unmatched'])) {
            $msg .= ' Catatan: kurir '.implode(', ', $res['unmatched']).' belum tertaut akun (dapat ditautkan di tabel DRS).';
        }
        if (! empty($res['errors'])) {
            $msg .= ' Sebagian file gagal: '.implode(' ', $res['errors']);
        }

        // Arahkan filter periode agar mencakup tanggal DRS yang baru diimpor (mis. tanggal arsip bulan lalu).
        $redirectParams = [];
        if ($firstImport?->drs_date) {
            $importedMin = TikiDrsImport::query()->where('imported_by', $request->user()->id)->latest('updated_at')->take($res['imported_drs'])->min('drs_date');
            $importedMax = TikiDrsImport::query()->where('imported_by', $request->user()->id)->latest('updated_at')->take($res['imported_drs'])->max('drs_date');
            if ($importedMin && $importedMax) {
                $minDate = Carbon::parse($importedMin);
                $maxDate = Carbon::parse($importedMax);
                $redirectParams['from'] = min($minDate->toDateString(), today()->subDays(29)->toDateString());
                $redirectParams['to'] = max($maxDate->toDateString(), today()->toDateString());
            }
        }

        return redirect()->route('hrd.tiki-drs.index', $redirectParams)->with('success', $msg);
    }

    public function show(Request $request, TikiDrsImport $drsImport)
    {
        $drsImport->load(['courier:id,name,nik,specialization,tiki_courier_code', 'importer:id,name', 'items' => fn ($q) => $q->orderBy('row_number')->orderBy('id')]);

        $statusFilter = strtoupper(trim((string) $request->get('status', '')));
        $search = mb_strtolower(trim((string) $request->get('q', '')));

        $items = $drsImport->items->filter(function ($item) use ($statusFilter, $search) {
            if ($statusFilter === 'POD' && $item->status_category !== 'pod') {
                return false;
            }
            if ($statusFilter === 'DEX' && $item->status_category !== 'dex') {
                return false;
            }
            if ($statusFilter === 'OTHER' && $item->status_category !== 'other') {
                return false;
            }
            if ($search !== '') {
                $hay = mb_strtolower($item->track_no.' '.$item->receive_by.' '.$item->status_code.' '.$item->destination.' '.$item->product);

                return str_contains($hay, $search);
            }

            return true;
        })->values();

        return view('hrd.tiki-drs.show', [
            'import' => $drsImport,
            'items' => $items,
            'statusFilter' => $statusFilter,
            'search' => $search,
            'couriers' => User::freelancers()->orderBy('name')->get(['id', 'name', 'nik', 'specialization']),
        ]);
    }

    public function linkCourier(Request $request, TikiDrsImport $drsImport): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['nullable', 'exists:users,id'],
        ]);

        $courier = ! empty($data['user_id']) ? User::findOrFail((int) $data['user_id']) : null;
        $this->tikiDrs->linkCourier($drsImport, $courier);

        return back()->with('success', $courier
            ? "DRS {$drsImport->drs_number} berhasil ditautkan ke {$courier->name}."
            : "Tautan kurir pada DRS {$drsImport->drs_number} dilepaskan.");
    }

    public function destroy(TikiDrsImport $drsImport): RedirectResponse
    {
        $no = $drsImport->drs_number;
        ActivityLogger::log('tiki_drs.deleted', "Menghapus data DRS TIKI {$no}", $drsImport);
        $drsImport->delete();

        return redirect()->route('hrd.tiki-drs.index')->with('success', "Data DRS {$no} berhasil dihapus.");
    }

    public function pdf(Request $request, ReportService $reportService)
    {
        $filters = [
            'from' => $request->input('from', today()->subDays(29)->toDateString()),
            'to' => $request->input('to', today()->toDateString()),
            'user_id' => $request->input('user_id'),
            'sta_code' => $request->input('sta_code'),
        ];

        $data = $this->tikiDrs->buildPerformanceSummary($filters);
        $docNumber = $reportService->documentNumber();

        ActivityLogger::log('report.export', "Ekspor PDF Laporan Performa Delivery TIKI ({$data['from']} s/d {$data['to']})");

        $pdf = Pdf::loadView('hrd.tiki-drs.pdf', [
            'data' => $data,
            'docNumber' => $docNumber,
            'printedAt' => now()->translatedFormat('d F Y H:i').' WITA',
            'company' => [
                'name' => Setting::get('company_name'),
                'address' => Setting::get('company_address'),
                'contact' => Setting::get('company_contact'),
            ],
        ])->setPaper('a4', 'landscape');

        return $pdf->download('HSM-Performa-Delivery-TIKI-'.now()->format('Ymd_His').'.pdf');
    }
}
