<?php

namespace App\Http\Controllers\Hrd;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\TikiDrsBatch;
use App\Models\User;
use App\Services\ReportService;
use App\Services\TikiDrsImportService;
use App\Support\ActivityLogger;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TikiDeliveryPerformanceController extends Controller
{
    public function index(Request $request, TikiDrsImportService $service)
    {
        [$from, $to] = $this->resolveRange($request);
        $userId = $request->filled('user_id') ? (int) $request->user_id : null;
        $search = $request->filled('q') ? trim((string) $request->q) : null;

        $report = $service->buildPerformanceSummary($from, $to, $userId, $search);

        return view('hrd.tiki-performance.index', [
            'from' => $from,
            'to' => $to,
            'selectedUserId' => $userId,
            'search' => $search,
            'summary' => $report['summary'],
            'rankings' => $report['rankings'],
            'batches' => $report['batches'],
            'couriers' => User::freelancers()->orderBy('name')->get(['id', 'name', 'nik', 'specialization', 'tiki_courier_code']),
        ]);
    }

    public function import(Request $request, TikiDrsImportService $service): RedirectResponse
    {
        if (! $request->hasFile('drs_files') && $request->hasFile('drs_file')) {
            $request->merge(['drs_files' => [$request->file('drs_file')]]);
        }

        $validated = $request->validate([
            'drs_files' => ['required', 'array', 'min:1', 'max:30'],
            'drs_files.*' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240'],
            'override_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'bind_courier_code' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'drs_files.required' => 'Pilih minimal satu file export DRS aplikasi TIKI (.xlsx / .xls / .csv).',
            'drs_files.*.mimes' => 'Format file harus berupa Excel (.xlsx / .xls) atau .csv.',
        ]);

        $files = $request->file('drs_files', []);
        $overrideUserId = isset($validated['override_user_id']) ? (int) $validated['override_user_id'] : null;
        if (count($files) > 1) {
            // Pada multi-upload, pencocokan berjalan otomatis per masing-masing file agar tidak menimpa kurir berbeda.
            $overrideUserId = null;
        }
        $bindCode = (bool) ($validated['bind_courier_code'] ?? true);
        $notes = $validated['notes'] ?? null;

        $createdCount = 0;
        $updatedCount = 0;
        $totalAwb = 0;
        $unlinked = 0;
        $errors = [];

        foreach ($files as $file) {
            try {
                $res = $service->importFile($file, $request->user(), $overrideUserId, $bindCode, $notes);
                $batch = $res['batch'];
                $totalAwb += $res['imported_items'];
                if ($res['action'] === 'created') {
                    $createdCount++;
                } else {
                    $updatedCount++;
                }
                if (! $batch->user_id) {
                    $unlinked++;
                }

                ActivityLogger::log(
                    'tiki_drs.imported',
                    "Import DRS TIKI {$batch->drs_number} ({$batch->tiki_courier_name} / {$batch->total_awb} resi, POD {$batch->pod_count})",
                    $batch
                );
            } catch (BusinessRuleException $e) {
                $errors[] = $file->getClientOriginalName().': '.$e->getMessage();
            } catch (\Throwable $e) {
                $errors[] = $file->getClientOriginalName().': Gagal memproses berkas.';
            }
        }

        if ($createdCount === 0 && $updatedCount === 0 && ! empty($errors)) {
            return back()->with('error', implode(' | ', $errors));
        }

        $parts = [];
        if ($createdCount > 0) {
            $parts[] = "{$createdCount} DRS baru";
        }
        if ($updatedCount > 0) {
            $parts[] = "{$updatedCount} DRS diperbarui";
        }
        $msg = 'Berhasil mengimpor '.implode(' & ', $parts)." ({$totalAwb} resi paket).";
        if ($unlinked > 0) {
            $msg .= " {$unlinked} DRS belum tertaut ke akun kurir internal (silakan tautkan pada daftar di bawah).";
        }
        if (! empty($errors)) {
            $msg .= ' Peringatan: '.implode(' | ', $errors);
        }

        return back()->with('success', $msg);
    }

    public function show(Request $request, TikiDrsBatch $batch)
    {
        $batch->load(['courier:id,name,nik,specialization,tiki_courier_code', 'importer:id,name', 'items']);

        $hourlyStats = $batch->items
            ->filter(fn ($i) => $i->updated_on !== null)
            ->groupBy(fn ($i) => $i->updated_on->format('H:00'))
            ->map(fn ($grp, $hour) => [
                'hour' => $hour,
                'pod' => $grp->where('status_category', 'pod')->count(),
                'dex' => $grp->where('status_category', 'dex')->count(),
                'total' => $grp->count(),
            ])
            ->sortKeys()
            ->values();

        return view('hrd.tiki-performance.show', [
            'batch' => $batch,
            'hourlyStats' => $hourlyStats,
            'couriers' => User::freelancers()->orderBy('name')->get(['id', 'name', 'nik', 'specialization', 'tiki_courier_code']),
        ]);
    }

    public function bindCourier(Request $request, TikiDrsBatch $batch, TikiDrsImportService $service): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'bind_courier_code' => ['nullable', 'boolean'],
        ]);

        $courier = User::freelancers()->findOrFail((int) $data['user_id']);
        $service->assignBatchToCourier($batch, $courier, (bool) ($data['bind_courier_code'] ?? true));

        ActivityLogger::log(
            'tiki_drs.courier_bound',
            "Menautkan DRS {$batch->drs_number} ({$batch->tiki_courier_code}) ke {$courier->name}",
            $batch
        );

        return back()->with('success', "DRS {$batch->drs_number} berhasil ditautkan ke {$courier->name}.");
    }

    public function destroy(TikiDrsBatch $batch): RedirectResponse
    {
        $num = $batch->drs_number;
        $batch->delete();
        ActivityLogger::log('tiki_drs.deleted', "Menghapus arsip DRS TIKI {$num}");

        return redirect()->route('hrd.tiki-performance.index')->with('success', "Data DRS {$num} berhasil dihapus.");
    }

    public function pdf(Request $request, TikiDrsImportService $service, ReportService $reportService)
    {
        [$from, $to] = $this->resolveRange($request);
        $userId = $request->filled('user_id') ? (int) $request->user_id : null;
        $search = $request->filled('q') ? trim((string) $request->q) : null;

        $report = $service->buildPerformanceSummary($from, $to, $userId, $search);
        $docNumber = $reportService->documentNumber();
        ActivityLogger::log('report.export', "Ekspor PDF Performa Delivery TIKI ({$from->toDateString()} s/d {$to->toDateString()})");

        $pdf = Pdf::loadView('hrd.tiki-performance.pdf', [
            'from' => $from,
            'to' => $to,
            'summary' => $report['summary'],
            'rankings' => $report['rankings'],
            'documentNumber' => $docNumber,
            'company' => [
                'name' => Setting::get('company_name'),
                'address' => Setting::get('company_address'),
                'contact' => Setting::get('company_contact'),
            ],
        ])->setPaper('a4', 'landscape');

        return $pdf->download("HSM-Performa-Delivery-TIKI-{$from->format('Ymd')}-{$to->format('Ymd')}.pdf");
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function resolveRange(Request $request): array
    {
        $from = $request->filled('from') ? Carbon::parse($request->from)->startOfDay() : today()->subDays(29)->startOfDay();
        $to = $request->filled('to') ? Carbon::parse($request->to)->endOfDay() : today()->endOfDay();
        if ($to->lt($from)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }

        return [$from, $to];
    }
}
