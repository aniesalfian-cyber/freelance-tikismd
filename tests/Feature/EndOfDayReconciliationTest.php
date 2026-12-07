<?php

namespace Tests\Feature;

use App\Models\DailyShiftReport;
use App\Models\GeofenceEvent;
use App\Models\Outlet;
use App\Models\TaskAssignment;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EndOfDayReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_eod_report_enforces_completeness_failure_reason_transfer_relation_pickup_kosong_and_discrepancy_audit(): void
    {
        $hrd = User::where('role', User::ROLE_HRD)->firstOrFail();
        $couriers = User::freelancers()->active()->orderBy('id')->take(2)->get();
        $courierA = $couriers[0];
        $courierB = $couriers[1];
        $this->seedHsmCheckIn($courierA);

        $outlets = Outlet::active()->branches()->orderBy('id')->take(4)->get();
        while ($outlets->count() < 4) {
            $idx = $outlets->count() + 1;
            $outlets->push(Outlet::create([
                'code' => 'GR-EOD-0'.$idx,
                'name' => 'Gerai Uji EOD '.$idx,
                'type' => Outlet::TYPE_GERAI,
                'address' => 'Samarinda',
                'latitude' => -0.5020 - ($idx * 0.002),
                'longitude' => 117.1530 + ($idx * 0.002),
                'radius_meters' => 50,
                'is_main_office' => false,
                'is_active' => true,
            ]));
        }

        $todayStr = today()->toDateString();

        // Buat 4 pekerjaan untuk Courier A pada hari ini:
        // T1: Berhasil (tanpa auto check-in -> wajib kena bendera discrepancy!)
        $t1 = TaskAssignment::create([
            'task_number' => 'TSK-EOD-0001',
            'user_id' => $courierA->id,
            'outlet_id' => $outlets[0]->id,
            'title' => 'Pengantaran Paket Rute 1',
            'activity_category' => TaskAssignment::CATEGORY_DELIVERY,
            'task_type' => TaskAssignment::TYPE_FIXED,
            'assigned_date' => $todayStr,
            'scheduled_start_time' => '08:30:00',
            'estimated_duration_minutes' => 120,
            'status' => TaskAssignment::STATUS_PENDING,
            'created_by' => $hrd->id,
        ]);

        // T2: Gagal (wajib alasan)
        $t2 = TaskAssignment::create([
            'task_number' => 'TSK-EOD-0002',
            'user_id' => $courierA->id,
            'outlet_id' => $outlets[1]->id,
            'title' => 'Pengantaran Dokumen Rute 2',
            'activity_category' => TaskAssignment::CATEGORY_DELIVERY,
            'task_type' => TaskAssignment::TYPE_FIXED,
            'assigned_date' => $todayStr,
            'scheduled_start_time' => '10:00:00',
            'estimated_duration_minutes' => 120,
            'status' => TaskAssignment::STATUS_PENDING,
            'created_by' => $hrd->id,
        ]);

        // T3: Transfer Tugas ke Courier B
        $t3 = TaskAssignment::create([
            'task_number' => 'TSK-EOD-0003',
            'user_id' => $courierA->id,
            'outlet_id' => $outlets[2]->id,
            'title' => 'Pick Up Gerai Cabang 3',
            'activity_category' => TaskAssignment::CATEGORY_PICKUP,
            'task_type' => TaskAssignment::TYPE_FIXED,
            'assigned_date' => $todayStr,
            'scheduled_start_time' => '13:00:00',
            'estimated_duration_minutes' => 120,
            'status' => TaskAssignment::STATUS_PENDING,
            'created_by' => $hrd->id,
        ]);

        // T4: Pickup Kosong (memiliki riwayat Auto Check-In -> TIDAK kena discrepancy!)
        $t4 = TaskAssignment::create([
            'task_number' => 'TSK-EOD-0004',
            'user_id' => $courierA->id,
            'outlet_id' => $outlets[3]->id,
            'title' => 'Pick Up Gerai Cabang 4',
            'activity_category' => TaskAssignment::CATEGORY_PICKUP,
            'task_type' => TaskAssignment::TYPE_FIXED,
            'assigned_date' => $todayStr,
            'scheduled_start_time' => '14:00:00',
            'estimated_duration_minutes' => 120,
            'status' => TaskAssignment::STATUS_IN_PROGRESS,
            'auto_checkin_at' => today()->setTime(14, 10, 0),
            'auto_checkout_at' => today()->setTime(14, 18, 0),
            'auto_dwell_seconds' => 480,
            'created_by' => $hrd->id,
        ]);

        GeofenceEvent::create([
            'client_event_uuid' => 'eod-t4-checkin',
            'user_id' => $courierA->id,
            'outlet_id' => $outlets[3]->id,
            'task_assignment_id' => $t4->id,
            'work_date' => $todayStr,
            'event_type' => GeofenceEvent::TYPE_LOCATION_CHECKIN,
            'recorded_at' => today()->setTime(14, 10, 0),
            'synced_at' => now(),
            'latitude' => $outlets[3]->latitude,
            'longitude' => $outlets[3]->longitude,
            'accuracy_meters' => 10,
            'distance_meters' => 8,
            'radius_meters_snapshot' => 50,
            'dwell_seconds' => 480,
        ]);

        // 1. Gagal submit bila masih ada tugas yang belum dipilih statusnya (T4 sengaja dikosongkan).
        $this->actingAs($courierA)->postJson('/pwa/end-of-day', [
            'items' => [
                $t1->id => ['task_id' => $t1->id, 'resolution_status' => 'berhasil'],
                $t2->id => ['task_id' => $t2->id, 'resolution_status' => 'berhasil'],
                $t3->id => ['task_id' => $t3->id, 'resolution_status' => 'berhasil'],
            ],
        ])->assertStatus(422)
          ->assertJsonValidationErrors(["items.{$t4->id}.resolution_status"]);

        // 2. Gagal submit bila memilih Gagal tanpa alasan kegagalan.
        $this->actingAs($courierA)->postJson('/pwa/end-of-day', [
            'items' => [
                $t1->id => ['task_id' => $t1->id, 'resolution_status' => 'berhasil'],
                $t2->id => ['task_id' => $t2->id, 'resolution_status' => 'gagal', 'failure_reason' => ''],
                $t3->id => ['task_id' => $t3->id, 'resolution_status' => 'berhasil'],
                $t4->id => ['task_id' => $t4->id, 'resolution_status' => 'pickup_kosong'],
            ],
        ])->assertStatus(422)
          ->assertJsonValidationErrors(["items.{$t2->id}.failure_reason"]);

        // 3. Submit lengkap valid dengan ke-4 pilihan status sekaligus.
        $okRes = $this->actingAs($courierA)->postJson('/pwa/end-of-day', [
            'items' => [
                $t1->id => [
                    'task_id' => $t1->id,
                    'resolution_status' => 'berhasil',
                    'notes' => 'Paket diterima satpam.',
                ],
                $t2->id => [
                    'task_id' => $t2->id,
                    'resolution_status' => 'gagal',
                    'failure_reason' => 'Alamat ruko tutup permanen dan nomor penerima tidak aktif.',
                ],
                $t3->id => [
                    'task_id' => $t3->id,
                    'resolution_status' => 'transfer',
                    'transferred_to_user_id' => $courierB->id,
                    'transfer_notes' => 'Kapasitas motor penuh, dialihkan ke rekan rute sore.',
                ],
                $t4->id => [
                    'task_id' => $t4->id,
                    'resolution_status' => 'pickup_kosong',
                    'notes' => 'Kasir konfirmasi nihil kiriman hari ini.',
                ],
            ],
            'courier_notes' => 'Seluruh rute hari ini telah direkonsiliasi.',
        ]);

        $okRes->assertOk()->assertJson([
            'ok' => true,
            'discrepancy_count' => 1,
        ]);

        $t1->refresh();
        $t2->refresh();
        $t3->refresh();
        $t4->refresh();

        // Verifikasi T1: Berhasil tetapi terkena bendera Discrepancy karena tidak ada Auto Check-In di gerai T1!
        $this->assertSame('berhasil', $t1->resolution_status);
        $this->assertSame(TaskAssignment::STATUS_COMPLETED, $t1->status);
        $this->assertTrue($t1->has_discrepancy);

        // Verifikasi T2: Gagal beserta alasan wajibnya
        $this->assertSame('gagal', $t2->resolution_status);
        $this->assertStringContainsString('tutup permanen', (string) $t2->failure_reason);

        // Verifikasi T3: Transfer Tugas ke Courier B + menerbitkan tugas baru yang saling berelasi
        $this->assertSame('transfer', $t3->resolution_status);
        $this->assertSame($courierB->id, $t3->transferred_to_user_id);

        $spawnedForB = TaskAssignment::where('transferred_from_task_id', $t3->id)->first();
        $this->assertNotNull($spawnedForB);
        $this->assertSame($courierB->id, $spawnedForB->user_id);
        $this->assertSame($t3->outlet_id, $spawnedForB->outlet_id);
        $this->assertSame(TaskAssignment::STATUS_PENDING, $spawnedForB->status);

        // Verifikasi T4: Pickup Kosong dengan Auto Check-In -> selesai bersih tanpa discrepancy
        $this->assertSame('pickup_kosong', $t4->resolution_status);
        $this->assertSame(TaskAssignment::STATUS_COMPLETED, $t4->status);
        $this->assertFalse($t4->has_discrepancy);

        // Verifikasi rekap DailyShiftReport tersimpan utuh
        $report = DailyShiftReport::where('user_id', $courierA->id)->whereDate('report_date', $todayStr)->first();
        $this->assertNotNull($report);
        $this->assertSame(4, $report->total_tasks);
        $this->assertSame(1, $report->berhasil_count);
        $this->assertSame(1, $report->gagal_count);
        $this->assertSame(1, $report->transfer_count);
        $this->assertSame(1, $report->pickup_kosong_count);
        $this->assertSame(1, $report->discrepancy_count);

        // Verifikasi Panel Admin HRD menampilkan bendera Anomali Audit pada filter discrepancy=1
        $this->actingAs($hrd)
            ->get(route('hrd.tasks.index', ['date' => $todayStr, 'discrepancy' => 1]))
            ->assertOk()
            ->assertSee('TSK-EOD-0001')
            ->assertSee('Anomali: Tanpa Auto Check-In')
            ->assertDontSee('TSK-EOD-0004');
    }
}
