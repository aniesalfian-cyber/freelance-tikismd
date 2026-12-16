<?php

namespace Tests\Feature;

use App\Models\DailyShiftReport;
use App\Models\GeofenceEvent;
use App\Models\Outlet;
use App\Models\TaskAssignment;
use App\Models\User;
use App\Services\AutoGeofenceService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TravelAccuracyStravaAndTaskCheckoffTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_pickup_uses_osrm_road_distance_and_repairs_simultaneous_exit_zero_minutes(): void
    {
        $hrd = User::where('role', User::ROLE_HRD)->firstOrFail();
        $pickupCourier = User::where('role', User::ROLE_FREELANCER)
            ->where('specialization', User::DIVISION_R2_PICKUP_CORP)
            ->firstOrFail();

        $office = Outlet::mainOffice();
        $branches = Outlet::active()->branches()->orderBy('id')->take(2)->get();
        if ($branches->count() < 2) {
            $branches->push(Outlet::create([
                'code' => 'GR-ROAD-2',
                'name' => 'Gerai Jalan Raya',
                'type' => Outlet::TYPE_GERAI,
                'address' => 'Jl. Juanda Samarinda',
                'latitude' => $office->latitude + 0.015,
                'longitude' => $office->longitude + 0.012,
                'radius_meters' => 50,
                'is_main_office' => false,
                'is_active' => true,
            ]));
        }
        [$stop1, $stop2] = [$branches[0], $branches[1]];

        $this->seedHsmCheckIn($pickupCourier, ['actual_check_in' => today()->toDateString().' 07:50:00']);

        TaskAssignment::create([
            'task_number' => TaskAssignment::generateNumber(today()),
            'user_id' => $pickupCourier->id,
            'outlet_id' => $stop1->id,
            'title' => 'Pickup Gerai 1',
            'task_type' => TaskAssignment::TYPE_FIXED,
            'activity_category' => TaskAssignment::CATEGORY_PICKUP,
            'assigned_date' => today()->toDateString(),
            'scheduled_start_time' => '08:00:00',
            'estimated_duration_minutes' => 120,
            'status' => TaskAssignment::STATUS_PENDING,
            'created_by' => $hrd->id,
        ]);

        Config::set('services.osrm.enabled', true);
        Cache::flush();
        Http::fake([
            'https://router.project-osrm.org/*' => Http::response([
                'code' => 'Ok',
                'routes' => [[
                    'distance' => 3420.0,
                    'duration' => 480.0,
                    'geometry' => [
                        'coordinates' => [
                            [$office->longitude, $office->latitude],
                            [$stop1->longitude, $stop1->latitude],
                        ],
                    ],
                ]],
            ], 200),
        ]);

        // Simulasikan keluar kantor 08:10 -> masuk stop1 08:18 -> telat checkout stop1 bersamaan dgn check-in stop2 pukul 08:30:00.
        $this->actingAs($pickupCourier)->postJson('/pwa/geofence/sync', [
            'events' => [
                [
                    'client_event_uuid' => 'acc-off-1',
                    'event_type' => GeofenceEvent::TYPE_OFFICE_CHECKOUT,
                    'outlet_id' => $office->id,
                    'latitude' => $office->latitude + 0.004,
                    'longitude' => $office->longitude + 0.002,
                    'accuracy' => 10,
                    'recorded_at' => today()->setTime(8, 10, 0)->toIso8601String(),
                ],
                [
                    'client_event_uuid' => 'acc-in-1',
                    'event_type' => GeofenceEvent::TYPE_LOCATION_CHECKIN,
                    'outlet_id' => $stop1->id,
                    'latitude' => $stop1->latitude,
                    'longitude' => $stop1->longitude,
                    'accuracy' => 8,
                    'recorded_at' => today()->setTime(8, 18, 0)->toIso8601String(),
                    'dwell_seconds' => 60,
                ],
                [
                    'client_event_uuid' => 'acc-in-1-dup',
                    'event_type' => GeofenceEvent::TYPE_LOCATION_CHECKIN,
                    'outlet_id' => $stop1->id,
                    'latitude' => $stop1->latitude,
                    'longitude' => $stop1->longitude,
                    'accuracy' => 8,
                    'recorded_at' => today()->setTime(8, 18, 15)->toIso8601String(),
                    'dwell_seconds' => 60,
                ],
                [
                    'client_event_uuid' => 'acc-out-1',
                    'event_type' => GeofenceEvent::TYPE_LOCATION_CHECKOUT,
                    'outlet_id' => $stop1->id,
                    'latitude' => $stop2->latitude,
                    'longitude' => $stop2->longitude,
                    'accuracy' => 10,
                    'recorded_at' => today()->setTime(8, 30, 0)->toIso8601String(),
                ],
                [
                    'client_event_uuid' => 'acc-in-2',
                    'event_type' => GeofenceEvent::TYPE_LOCATION_CHECKIN,
                    'outlet_id' => $stop2->id,
                    'latitude' => $stop2->latitude,
                    'longitude' => $stop2->longitude,
                    'accuracy' => 10,
                    'recorded_at' => today()->setTime(8, 30, 0)->toIso8601String(),
                    'dwell_seconds' => 60,
                ],
            ],
        ])->assertOk();

        // Tidak boleh ada duplikat check-in stop1 dalam 90 detik.
        $this->assertSame(
            1,
            GeofenceEvent::where('user_id', $pickupCourier->id)
                ->where('outlet_id', $stop1->id)
                ->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)
                ->count()
        );

        $ev1 = GeofenceEvent::where('user_id', $pickupCourier->id)->where('outlet_id', $stop1->id)->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)->firstOrFail();
        $ev2 = GeofenceEvent::where('user_id', $pickupCourier->id)->where('outlet_id', $stop2->id)->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)->firstOrFail();

        $this->assertEquals(3.42, (float) $ev1->travel_distance_km);
        $this->assertSame(8, (int) $ev1->travel_duration_minutes);
        // Stop1 checkout dan Stop2 checkin tercatat tepat pada detik sama 08:30:00, durasi tidak boleh 0 menit!
        $this->assertGreaterThan(0, (int) $ev2->travel_duration_minutes);

        // Cek endpoint Monitoring Pickup memaparkan fase Absen Hadir -> Persiapan Kantor -> Keluar Kantor.
        $mon = $this->actingAs($hrd)->getJson('/hrd/monitoring/pickup/data?date='.today()->toDateString());
        $mon->assertOk();
        $row = collect($mon->json('data.couriers'))->firstWhere('id', $pickupCourier->id);
        $this->assertNotNull($row);
        $this->assertSame('07:50:00', $row['check_in_time']);
        $this->assertSame('08:10:00', $row['departed_at']);
        $this->assertSame(20, $row['office_prep_minutes']);
    }

    public function test_delivery_strava_detects_customer_stops_moving_time_stopped_time_and_speed(): void
    {
        $hrd = User::where('role', User::ROLE_HRD)->firstOrFail();
        $deliveryCourier = User::where('role', User::ROLE_FREELANCER)
            ->where('specialization', User::DIVISION_R2_DELIVERY)
            ->firstOrFail();

        $office = Outlet::mainOffice();
        $deliveryTask = TaskAssignment::create([
            'task_number' => TaskAssignment::generateNumber(today()),
            'user_id' => $deliveryCourier->id,
            'outlet_id' => $office->id,
            'title' => 'Delivery R2 Zona Kota',
            'task_type' => TaskAssignment::TYPE_FIXED,
            'activity_category' => TaskAssignment::CATEGORY_DELIVERY,
            'assigned_date' => today()->toDateString(),
            'scheduled_start_time' => '08:00:00',
            'estimated_duration_minutes' => 480,
            'status' => TaskAssignment::STATUS_PENDING,
            'created_by' => $hrd->id,
        ]);

        $this->seedHsmCheckIn($deliveryCourier, ['actual_check_in' => today()->toDateString().' 07:55:00']);

        $oLat = (float) $office->latitude;
        $oLng = (float) $office->longitude;
        $stop1Lat = $oLat + 0.010;
        $stop1Lng = $oLng + 0.008;
        $stop2Lat = $oLat + 0.022;
        $stop2Lng = $oLng + 0.016;

        $geoSvc = app(AutoGeofenceService::class);
        $base = today();
        $geoSvc->evaluateNativePingStream($deliveryCourier, [
            // Berangkat keluar kantor 08:05
            ['latitude' => $oLat + 0.003, 'longitude' => $oLng + 0.002, 'accuracy' => 8, 'recorded_at' => $base->copy()->setTime(8, 5, 0)->toIso8601String()],
            ['latitude' => $oLat + 0.006, 'longitude' => $oLng + 0.005, 'accuracy' => 8, 'recorded_at' => $base->copy()->setTime(8, 8, 0)->toIso8601String()],
            // Penghentian #1 selama 3 menit (08:11 - 08:14)
            ['latitude' => $stop1Lat, 'longitude' => $stop1Lng, 'accuracy' => 9, 'recorded_at' => $base->copy()->setTime(8, 11, 0)->toIso8601String()],
            ['latitude' => $stop1Lat + 0.00005, 'longitude' => $stop1Lng + 0.00005, 'accuracy' => 9, 'recorded_at' => $base->copy()->setTime(8, 14, 0)->toIso8601String()],
            // Bergerak ke titik 2
            ['latitude' => $oLat + 0.016, 'longitude' => $oLng + 0.012, 'accuracy' => 8, 'recorded_at' => $base->copy()->setTime(8, 19, 0)->toIso8601String()],
            // Penghentian #2 selama 4 menit (08:23 - 08:27)
            ['latitude' => $stop2Lat, 'longitude' => $stop2Lng, 'accuracy' => 9, 'recorded_at' => $base->copy()->setTime(8, 23, 0)->toIso8601String()],
            ['latitude' => $stop2Lat + 0.00004, 'longitude' => $stop2Lng + 0.00004, 'accuracy' => 9, 'recorded_at' => $base->copy()->setTime(8, 27, 0)->toIso8601String()],
            // Lanjut jalan setelah penghentian #2
            ['latitude' => $stop2Lat + 0.004, 'longitude' => $stop2Lng + 0.003, 'accuracy' => 10, 'recorded_at' => $base->copy()->setTime(8, 30, 0)->toIso8601String()],
        ]);

        $deliveryJson = $this->actingAs($hrd)->getJson('/hrd/monitoring/delivery/data?date='.today()->toDateString());
        $deliveryJson->assertOk();
        $row = collect($deliveryJson->json('data.couriers'))->firstWhere('id', $deliveryCourier->id);
        $this->assertNotNull($row);
        $this->assertTrue($row['strava']['has_trip']);
        $this->assertSame(2, $row['visits_count']);
        $this->assertGreaterThan(1.5, $row['distance_km']);
        $this->assertGreaterThan(0, $row['strava']['moving_minutes']);
        $this->assertGreaterThanOrEqual(7, $row['strava']['stopped_minutes']);
        $this->assertGreaterThan(0, $row['avg_speed_kmh']);

        // Detail tugas delivery HRD harus menampilkan telemetri penghentian Strava
        $this->actingAs($hrd)
            ->get(route('hrd.tasks.show', $deliveryTask))
            ->assertOk()
            ->assertSee('Penghentian #1 (Titik Antar)')
            ->assertSee('Penghentian #2 (Titik Antar)');

        $this->actingAs($hrd)->get(route('hrd.monitoring.pickup'))->assertOk()->assertSee('Fullscreen');
        $this->actingAs($hrd)->get(route('hrd.monitoring.delivery'))->assertOk()->assertSee('Fullscreen');
    }

    public function test_courier_can_check_off_individual_tasks_or_sync_with_end_of_day_report(): void
    {
        $hrd = User::where('role', User::ROLE_HRD)->firstOrFail();
        $courier = User::where('role', User::ROLE_FREELANCER)
            ->where('specialization', User::DIVISION_R2_PICKUP_CORP)
            ->firstOrFail();
        $branches = Outlet::active()->branches()->orderBy('id')->take(2)->get();
        if ($branches->count() < 2) {
            $office = Outlet::mainOffice();
            $branches->push(Outlet::create([
                'code' => 'GR-CHK-2',
                'name' => 'Gerai Check Two',
                'type' => Outlet::TYPE_GERAI,
                'address' => 'Jl. Kesuma Bangsa',
                'latitude' => $office->latitude + 0.01,
                'longitude' => $office->longitude + 0.01,
                'radius_meters' => 50,
                'is_main_office' => false,
                'is_active' => true,
            ]));
        }

        $t1 = TaskAssignment::create([
            'task_number' => TaskAssignment::generateNumber(today()),
            'user_id' => $courier->id,
            'outlet_id' => $branches[0]->id,
            'title' => 'Pickup Gerai A',
            'task_type' => TaskAssignment::TYPE_FIXED,
            'activity_category' => TaskAssignment::CATEGORY_PICKUP,
            'assigned_date' => today()->toDateString(),
            'scheduled_start_time' => '08:00:00',
            'estimated_duration_minutes' => 120,
            'status' => TaskAssignment::STATUS_PENDING,
            'created_by' => $hrd->id,
        ]);

        $t2 = TaskAssignment::create([
            'task_number' => TaskAssignment::generateNumber(today()),
            'user_id' => $courier->id,
            'outlet_id' => $branches[1]->id,
            'title' => 'Pickup Gerai B',
            'task_type' => TaskAssignment::TYPE_FIXED,
            'activity_category' => TaskAssignment::CATEGORY_PICKUP,
            'assigned_date' => today()->toDateString(),
            'scheduled_start_time' => '09:00:00',
            'estimated_duration_minutes' => 120,
            'status' => TaskAssignment::STATUS_PENDING,
            'created_by' => $hrd->id,
        ]);

        // Gagal tanpa alasan harus ditolak
        $this->actingAs($courier)
            ->postJson(route('pwa.tasks.report-status', $t1), ['resolution_status' => 'gagal', 'failure_reason' => 'no'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['failure_reason']);

        // Centang tugas pertama (Berhasil) -> baru 1/2 sehingga shift report belum difinalisasi
        $this->actingAs($courier)
            ->postJson(route('pwa.tasks.report-status', $t1), ['resolution_status' => 'berhasil'])
            ->assertOk()
            ->assertJsonPath('reported_count', 1)
            ->assertJsonPath('total_count', 2)
            ->assertJsonPath('shift_report_finalized', false);

        $this->assertDatabaseMissing('daily_shift_reports', [
            'user_id' => $courier->id,
        ]);

        // Centang tugas kedua (Gagal dengan alasan lengkap) -> 2/2 selesai -> DailyShiftReport otomatis difinalisasi!
        $this->actingAs($courier)
            ->postJson(route('pwa.tasks.report-status', $t2), [
                'resolution_status' => 'gagal',
                'failure_reason' => 'Gerai tutup lebih awal saat kurir tiba',
            ])
            ->assertOk()
            ->assertJsonPath('reported_count', 2)
            ->assertJsonPath('total_count', 2)
            ->assertJsonPath('shift_report_finalized', true);

        $report = DailyShiftReport::where('user_id', $courier->id)->whereDate('report_date', today())->first();
        $this->assertNotNull($report);
        $this->assertSame(1, (int) $report->berhasil_count);
        $this->assertSame(1, (int) $report->gagal_count);

        $this->actingAs($courier)->get(route('pwa.tasks.index'))->assertOk()->assertSee('Seluruh Tugas Hari Ini Sudah Dicentang');
        $this->actingAs($courier)->get(route('pwa.tasks.show', $t1))->assertOk()->assertSee('Sudah Dicentang');
    }
}
