<?php

namespace Tests\Feature;

use App\Models\GeofenceEvent;
use App\Models\Outlet;
use App\Models\TaskAssignment;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AutoGeofencingSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_leaving_main_office_triggers_auto_checkout_exactly_once(): void
    {
        $courier = User::where('role', User::ROLE_FREELANCER)->firstOrFail();
        $office = Outlet::mainOffice();
        $this->seedHsmCheckIn($courier);

        $baseTime = today()->setTime(8, 15, 0);

        // Titik ~550 meter dari kantor utama (jauh di luar radius 50m + buffer 20m).
        $outsideLat = $office->latitude + 0.0050;
        $outsideLng = $office->longitude + 0.0010;

        $res = $this->actingAs($courier)->postJson('/pwa/geofence/sync', [
            'pings' => [
                // Masih di kantor -> belum keluar
                ['latitude' => $office->latitude, 'longitude' => $office->longitude, 'accuracy' => 10, 'recorded_at' => $baseTime->toIso8601String()],
                // Keluar kantor pertama -> wajib tercatat 1x
                ['latitude' => $outsideLat, 'longitude' => $outsideLng, 'accuracy' => 12, 'recorded_at' => $baseTime->copy()->addMinutes(5)->toIso8601String()],
                // Pembacaan berikutnya tetap di luar kantor -> tidak boleh tercatat ganda
                ['latitude' => $outsideLat + 0.0020, 'longitude' => $outsideLng, 'accuracy' => 11, 'recorded_at' => $baseTime->copy()->addMinutes(12)->toIso8601String()],
            ],
        ]);

        $res->assertOk()->assertJson(['ok' => true]);

        $this->assertSame(
            1,
            GeofenceEvent::where('user_id', $courier->id)
                ->where('event_type', GeofenceEvent::TYPE_OFFICE_CHECKOUT)
                ->count()
        );
    }

    public function test_fast_pass_by_near_outlet_does_not_trigger_auto_checkin(): void
    {
        $hrd = User::where('role', User::ROLE_HRD)->firstOrFail();
        $courier = User::where('role', User::ROLE_FREELANCER)->firstOrFail();
        $gerai = Outlet::active()->branches()->firstOrFail();
        $this->seedHsmCheckIn($courier);

        $task = TaskAssignment::create([
            'task_number' => TaskAssignment::generateNumber(today()),
            'user_id' => $courier->id,
            'outlet_id' => $gerai->id,
            'title' => 'Pick Up Gerai Sesi Pagi',
            'task_type' => TaskAssignment::TYPE_FIXED,
            'assigned_date' => today()->toDateString(),
            'scheduled_start_time' => '09:00:00',
            'estimated_duration_minutes' => 120,
            'status' => TaskAssignment::STATUS_PENDING,
            'created_by' => $hrd->id,
        ]);

        $t0 = today()->setTime(9, 10, 0);

        // Masuk radius hanya selama 15 detik (< 45 detik dwell threshold), lalu langsung menjauh 400m.
        $this->actingAs($courier)->postJson('/pwa/geofence/sync', [
            'pings' => [
                ['latitude' => $gerai->latitude, 'longitude' => $gerai->longitude, 'accuracy' => 9, 'recorded_at' => $t0->toIso8601String()],
                ['latitude' => $gerai->latitude + 0.00005, 'longitude' => $gerai->longitude, 'accuracy' => 9, 'recorded_at' => $t0->copy()->addSeconds(15)->toIso8601String()],
                ['latitude' => $gerai->latitude + 0.0040, 'longitude' => $gerai->longitude + 0.0030, 'accuracy' => 10, 'recorded_at' => $t0->copy()->addSeconds(30)->toIso8601String()],
            ],
        ])->assertOk();

        $this->assertSame(
            0,
            GeofenceEvent::where('user_id', $courier->id)
                ->where('outlet_id', $gerai->id)
                ->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)
                ->count()
        );

        $task->refresh();
        $this->assertSame(TaskAssignment::STATUS_PENDING, $task->status);
        $this->assertNull($task->auto_checkin_at);
    }

    public function test_entering_and_dwelling_at_outlet_triggers_auto_checkin_and_records_dwell_duration_on_exit(): void
    {
        $hrd = User::where('role', User::ROLE_HRD)->firstOrFail();
        $courier = User::where('role', User::ROLE_FREELANCER)->firstOrFail();
        $gerai = Outlet::active()->branches()->firstOrFail();
        $this->seedHsmCheckIn($courier);

        $task = TaskAssignment::create([
            'task_number' => TaskAssignment::generateNumber(today()),
            'user_id' => $courier->id,
            'outlet_id' => $gerai->id,
            'title' => 'Pick Up Gerai R4',
            'task_type' => TaskAssignment::TYPE_FIXED,
            'assigned_date' => today()->toDateString(),
            'scheduled_start_time' => '09:00:00',
            'estimated_duration_minutes' => 120,
            'status' => TaskAssignment::STATUS_PENDING,
            'created_by' => $hrd->id,
        ]);

        $t0 = today()->setTime(9, 30, 0);

        // Diam di radius selama 60 detik (>= 45 detik), kemudian keluar radius setelah 8 menit (480 detik).
        $this->actingAs($courier)->postJson('/pwa/geofence/sync', [
            'pings' => [
                ['latitude' => $gerai->latitude, 'longitude' => $gerai->longitude, 'accuracy' => 8, 'recorded_at' => $t0->toIso8601String()],
                ['latitude' => $gerai->latitude + 0.00004, 'longitude' => $gerai->longitude, 'accuracy' => 8, 'recorded_at' => $t0->copy()->addSeconds(60)->toIso8601String()],
                ['latitude' => $gerai->latitude + 0.0045, 'longitude' => $gerai->longitude + 0.0045, 'accuracy' => 10, 'recorded_at' => $t0->copy()->addSeconds(480)->toIso8601String()],
            ],
        ])->assertOk();

        $checkin = GeofenceEvent::where('user_id', $courier->id)
            ->where('outlet_id', $gerai->id)
            ->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)
            ->first();
        $checkout = GeofenceEvent::where('user_id', $courier->id)
            ->where('outlet_id', $gerai->id)
            ->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKOUT)
            ->first();

        $this->assertNotNull($checkin);
        $this->assertNotNull($checkout);
        $this->assertSame($checkin->id, $checkout->related_checkin_event_id);
        $this->assertSame(480, $checkout->dwell_seconds);

        $task->refresh();
        $this->assertSame(TaskAssignment::STATUS_IN_PROGRESS, $task->status);
        $this->assertNotNull($task->auto_checkin_at);
        $this->assertNotNull($task->auto_checkout_at);
        $this->assertSame(480, $task->auto_dwell_seconds);
        $this->assertSame(8, $task->actual_duration_minutes);
        $this->assertTrue($task->is_location_valid);
    }

    public function test_offline_queued_events_sync_idempotently_and_reject_poor_gps_accuracy(): void
    {
        $courier = User::where('role', User::ROLE_FREELANCER)->firstOrFail();
        $gerai = Outlet::active()->branches()->firstOrFail();
        $this->seedHsmCheckIn($courier);

        $recordedOfflineTime = today()->setTime(10, 5, 12)->toIso8601String();
        $payload = [
            'events' => [
                [
                    'client_event_uuid' => 'offline-evt-001',
                    'event_type' => GeofenceEvent::TYPE_LOCATION_CHECKIN,
                    'outlet_id' => $gerai->id,
                    'latitude' => $gerai->latitude,
                    'longitude' => $gerai->longitude,
                    'accuracy' => 12,
                    'recorded_at' => $recordedOfflineTime,
                    'dwell_seconds' => 65,
                    'is_offline_queued' => true,
                ],
                [
                    // Sinyal GPS buruk (akurasi 180m > batas 50m) wajib ditolak
                    'client_event_uuid' => 'jitter-evt-002',
                    'event_type' => GeofenceEvent::TYPE_LOCATION_CHECKIN,
                    'outlet_id' => $gerai->id,
                    'latitude' => $gerai->latitude,
                    'longitude' => $gerai->longitude,
                    'accuracy' => 180,
                    'recorded_at' => $recordedOfflineTime,
                    'dwell_seconds' => 60,
                    'is_offline_queued' => true,
                ],
            ],
        ];

        $first = $this->actingAs($courier)->postJson('/pwa/geofence/sync', $payload);
        $first->assertOk()
            ->assertJsonPath('sync.accepted', 1)
            ->assertJsonCount(1, 'sync.rejected');

        // Pengiriman ulang antrean offline yang sama tidak boleh menggandakan baris di DB.
        $second = $this->actingAs($courier)->postJson('/pwa/geofence/sync', $payload);
        $second->assertOk()
            ->assertJsonPath('sync.accepted', 0)
            ->assertJsonPath('sync.duplicates', 1);

        $saved = GeofenceEvent::where('client_event_uuid', 'offline-evt-001')->firstOrFail();
        $this->assertTrue($saved->is_offline_queued);
        $this->assertSame('10:05:12', $saved->recorded_at->format('H:i:s'));

        // Halaman detail tugas kurir tidak lagi menampilkan tombol manual "Mulai Kerjakan Tugas Sekarang".
        $task = TaskAssignment::create([
            'task_number' => 'TSK-UI-0001',
            'user_id' => $courier->id,
            'outlet_id' => $gerai->id,
            'title' => 'Pickup Paket Cabang',
            'task_type' => TaskAssignment::TYPE_FIXED,
            'assigned_date' => today()->toDateString(),
            'scheduled_start_time' => '10:00:00',
            'estimated_duration_minutes' => 60,
            'status' => TaskAssignment::STATUS_PENDING,
            'created_by' => $courier->id,
        ]);

        $this->actingAs($courier)
            ->get(route('pwa.tasks.show', $task))
            ->assertOk()
            ->assertDontSee('Mulai Kerjakan Tugas Sekarang')
            ->assertSee('Pencatatan Kunjungan Otomatis');
    }
}
