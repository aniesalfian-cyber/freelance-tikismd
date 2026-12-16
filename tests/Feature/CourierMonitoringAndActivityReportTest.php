<?php

namespace Tests\Feature;

use App\Models\CourierLocationLog;
use App\Models\GeofenceEvent;
use App\Models\Outlet;
use App\Models\TaskAssignment;
use App\Models\User;
use App\Support\Menu;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CourierMonitoringAndActivityReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_navigation_menu_places_monitoring_pickup_and_delivery_above_penugasan_and_enforces_rbac(): void
    {
        $hrd = User::where('role', User::ROLE_HRD)->firstOrFail();
        $superadmin = User::where('role', User::ROLE_SUPERADMIN)->firstOrFail();
        $owner = User::where('role', User::ROLE_OWNER)->firstOrFail();
        $freelancer = User::where('role', User::ROLE_FREELANCER)->firstOrFail();

        $hrdLabels = collect(Menu::for($hrd))->pluck('label')->values()->all();
        $idxPickup = array_search('Monitoring Pickup', $hrdLabels, true);
        $idxDelivery = array_search('Monitoring Delivery', $hrdLabels, true);
        $idxPenugasan = array_search('Penugasan', $hrdLabels, true);

        $this->assertNotFalse($idxPickup);
        $this->assertNotFalse($idxDelivery);
        $this->assertNotFalse($idxPenugasan);
        $this->assertSame($idxPenugasan - 2, $idxPickup);
        $this->assertSame($idxPenugasan - 1, $idxDelivery);

        $superLabels = collect(Menu::for($superadmin))->pluck('label')->values()->all();
        $this->assertSame(
            array_search('Penugasan', $superLabels, true) - 2,
            array_search('Monitoring Pickup', $superLabels, true)
        );
        $this->assertSame(
            array_search('Penugasan', $superLabels, true) - 1,
            array_search('Monitoring Delivery', $superLabels, true)
        );

        // Role Admin HRD & SuperAdmin diizinkan
        $this->actingAs($hrd)->get('/hrd/monitoring/pickup')
            ->assertOk()
            ->assertSee('Monitoring Live Map Pickup')
            ->assertSee('Layar Penuh')
            ->assertSee('Fullscreen');
        $this->actingAs($hrd)->get('/hrd/monitoring/delivery')
            ->assertOk()
            ->assertSee('Monitoring Live Map Delivery')
            ->assertSee('Layar Penuh')
            ->assertSee('Fullscreen');
        $this->actingAs($superadmin)->get('/hrd/monitoring/pickup')->assertOk();

        // Owner dan Kurir tidak diizinkan mengakses halaman monitoring & tidak punya menu tersebut
        $this->assertNotContains('Monitoring Pickup', collect(Menu::for($owner))->pluck('label')->all());
        $this->assertNotContains('Monitoring Delivery', collect(Menu::for($freelancer))->pluck('label')->all());
        $this->actingAs($owner)->get('/hrd/monitoring/pickup')->assertForbidden();
        $this->actingAs($freelancer)->get('/hrd/monitoring/delivery')->assertForbidden();
    }

    public function test_monitoring_separates_pickup_and_delivery_routes_starting_after_office_checkout(): void
    {
        $hrd = User::where('role', User::ROLE_HRD)->firstOrFail();
        $pickupCourier = User::where('role', User::ROLE_FREELANCER)
            ->where('specialization', User::DIVISION_R2_PICKUP_CORP)
            ->firstOrFail();
        $deliveryCourier = User::where('role', User::ROLE_FREELANCER)
            ->where('specialization', User::DIVISION_R2_DELIVERY)
            ->firstOrFail();

        $office = Outlet::mainOffice();
        $gerai = Outlet::active()->branches()->firstOrFail();

        // Keduanya absen masuk di Portal HSM; pickup keluar kantor sedangkan delivery masih di dalam radius kantor.
        $this->seedHsmCheckIn($pickupCourier, ['actual_check_in' => today()->toDateString().' 07:50:00']);
        $this->seedHsmCheckIn($deliveryCourier, ['actual_check_in' => today()->toDateString().' 07:55:00']);

        $this->actingAs($pickupCourier)->postJson('/pwa/geofence/sync', [
            'events' => [
                [
                    'client_event_uuid' => 'mon-off-p-1',
                    'event_type' => GeofenceEvent::TYPE_OFFICE_CHECKOUT,
                    'outlet_id' => $office->id,
                    'latitude' => $office->latitude + 0.005,
                    'longitude' => $office->longitude + 0.002,
                    'accuracy' => 10,
                    'recorded_at' => today()->setTime(8, 10, 0)->toIso8601String(),
                ],
                [
                    'client_event_uuid' => 'mon-in-p-1',
                    'event_type' => GeofenceEvent::TYPE_LOCATION_CHECKIN,
                    'outlet_id' => $gerai->id,
                    'latitude' => $gerai->latitude,
                    'longitude' => $gerai->longitude,
                    'accuracy' => 9,
                    'recorded_at' => today()->setTime(8, 25, 0)->toIso8601String(),
                    'dwell_seconds' => 60,
                ],
            ],
        ])->assertOk();

        // Pickup map: menampilkan kurir Pickup beserta rute polyline sejak keluar kantor; kurir Delivery murni tidak tampil di Pickup.
        $pickupJson = $this->actingAs($hrd)->getJson('/hrd/monitoring/pickup/data?date='.today()->toDateString());
        $pickupJson->assertOk();
        $pickupCouriers = collect($pickupJson->json('data.couriers'));
        $pRow = $pickupCouriers->firstWhere('id', $pickupCourier->id);
        $this->assertNotNull($pRow);
        $this->assertTrue($pRow['has_departed_office']);
        $this->assertGreaterThanOrEqual(2, count($pRow['route_points']));
        $this->assertNull($pickupCouriers->firstWhere('id', $deliveryCourier->id));

        // Delivery map: kurir Delivery tampil di kantor dengan route_points kosong karena belum meninggalkan radius kantor.
        $deliveryJson = $this->actingAs($hrd)->getJson('/hrd/monitoring/delivery/data?date='.today()->toDateString());
        $deliveryJson->assertOk();
        $deliveryCouriers = collect($deliveryJson->json('data.couriers'));
        $dRow = $deliveryCouriers->firstWhere('id', $deliveryCourier->id);
        $this->assertNotNull($dRow);
        $this->assertFalse($dRow['has_departed_office']);
        $this->assertCount(0, $dRow['route_points']);
        $this->assertNull($deliveryCouriers->firstWhere('id', $pickupCourier->id));
    }

    public function test_auto_geofencing_computes_travel_distance_and_duration_and_renders_activity_report_and_pdf(): void
    {
        $hrd = User::where('role', User::ROLE_HRD)->firstOrFail();
        $pickupCourier = User::where('role', User::ROLE_FREELANCER)
            ->where('specialization', User::DIVISION_R2_PICKUP_CORP)
            ->firstOrFail();

        $office = Outlet::mainOffice();
        $branches = Outlet::active()->branches()->orderBy('id')->take(2)->get();
        if ($branches->count() < 2) {
            $branches->push(Outlet::create([
                'code' => 'GR-MON-2',
                'name' => 'Gerai Monitor Dua',
                'type' => Outlet::TYPE_GERAI,
                'address' => 'Jl. Antasari Samarinda',
                'latitude' => $office->latitude + 0.012,
                'longitude' => $office->longitude + 0.009,
                'radius_meters' => 50,
                'is_main_office' => false,
                'is_active' => true,
            ]));
        }
        [$stop1, $stop2] = [$branches[0], $branches[1]];

        $this->seedHsmCheckIn($pickupCourier, ['actual_check_in' => today()->toDateString().' 07:45:00']);

        TaskAssignment::create([
            'task_number' => TaskAssignment::generateNumber(today()),
            'user_id' => $pickupCourier->id,
            'outlet_id' => $stop1->id,
            'title' => 'Pickup Corporate 1',
            'task_type' => TaskAssignment::TYPE_FIXED,
            'assigned_date' => today()->toDateString(),
            'scheduled_start_time' => '08:00:00',
            'estimated_duration_minutes' => 120,
            'status' => TaskAssignment::STATUS_PENDING,
            'created_by' => $hrd->id,
        ]);

        TaskAssignment::create([
            'task_number' => TaskAssignment::generateNumber(today()),
            'user_id' => $pickupCourier->id,
            'outlet_id' => $stop2->id,
            'title' => 'Pickup Corporate 2',
            'task_type' => TaskAssignment::TYPE_FIXED,
            'assigned_date' => today()->toDateString(),
            'scheduled_start_time' => '09:00:00',
            'estimated_duration_minutes' => 120,
            'status' => TaskAssignment::STATUS_PENDING,
            'created_by' => $hrd->id,
        ]);

        // Keluar kantor 08:00 -> tiba stop 1 pukul 08:15 -> selesai stop 1 pukul 08:25 -> tiba stop 2 pukul 08:43.
        $this->actingAs($pickupCourier)->postJson('/pwa/geofence/sync', [
            'events' => [
                [
                    'client_event_uuid' => 'leg-office-out',
                    'event_type' => GeofenceEvent::TYPE_OFFICE_CHECKOUT,
                    'outlet_id' => $office->id,
                    'latitude' => $office->latitude + 0.004,
                    'longitude' => $office->longitude + 0.002,
                    'accuracy' => 10,
                    'recorded_at' => today()->setTime(8, 0, 0)->toIso8601String(),
                ],
                [
                    'client_event_uuid' => 'leg-stop1-in',
                    'event_type' => GeofenceEvent::TYPE_LOCATION_CHECKIN,
                    'outlet_id' => $stop1->id,
                    'latitude' => $stop1->latitude,
                    'longitude' => $stop1->longitude,
                    'accuracy' => 9,
                    'recorded_at' => today()->setTime(8, 15, 0)->toIso8601String(),
                    'dwell_seconds' => 60,
                ],
                [
                    'client_event_uuid' => 'leg-stop1-out',
                    'event_type' => GeofenceEvent::TYPE_LOCATION_CHECKOUT,
                    'outlet_id' => $stop1->id,
                    'latitude' => $stop1->latitude + 0.003,
                    'longitude' => $stop1->longitude + 0.002,
                    'accuracy' => 10,
                    'recorded_at' => today()->setTime(8, 25, 0)->toIso8601String(),
                ],
                [
                    'client_event_uuid' => 'leg-stop2-in',
                    'event_type' => GeofenceEvent::TYPE_LOCATION_CHECKIN,
                    'outlet_id' => $stop2->id,
                    'latitude' => $stop2->latitude,
                    'longitude' => $stop2->longitude,
                    'accuracy' => 8,
                    'recorded_at' => today()->setTime(8, 43, 0)->toIso8601String(),
                    'dwell_seconds' => 75,
                ],
            ],
        ])->assertOk();

        $ev1 = GeofenceEvent::where('client_event_uuid', 'leg-stop1-in')->firstOrFail();
        $ev2 = GeofenceEvent::where('client_event_uuid', 'leg-stop2-in')->firstOrFail();

        $this->assertSame($office->id, $ev1->origin_outlet_id);
        $this->assertSame(15, $ev1->travel_duration_minutes);
        $this->assertGreaterThan(0.0, (float) $ev1->travel_distance_km);

        $this->assertSame($stop1->id, $ev2->origin_outlet_id);
        $this->assertSame(18, $ev2->travel_duration_minutes);
        $this->assertGreaterThan(0.0, (float) $ev2->travel_distance_km);

        // Heartbeat breadcrumb ikut tercatat
        $this->actingAs($pickupCourier)->postJson('/pwa/heartbeat', [
            'latitude' => $stop2->latitude + 0.001,
            'longitude' => $stop2->longitude + 0.001,
            'accuracy' => 9,
        ])->assertOk()->assertJson(['ok' => true, 'location_saved' => true]);

        $this->assertGreaterThan(0, CourierLocationLog::where('user_id', $pickupCourier->id)->count());

        // Halaman Detail Laporan Aktivitas Kurir (total waktu tempuh 15 + 18 = 33 mnt)
        $detailRes = $this->actingAs($hrd)->get(route('hrd.monitoring.courier.show', [
            'user' => $pickupCourier->id,
            'from' => today()->toDateString(),
            'to' => today()->toDateString(),
        ]));
        $detailRes->assertOk()
            ->assertSee($pickupCourier->name)
            ->assertSee($stop1->name)
            ->assertSee($stop2->name)
            ->assertSee('33 mnt')
            ->assertSee('Print Halaman')
            ->assertSee('Unduh PDF');

        // Unduh PDF memuat dokumen PDF valid
        $pdfRes = $this->actingAs($hrd)->get(route('hrd.monitoring.courier.pdf', [
            'user' => $pickupCourier->id,
            'from' => today()->toDateString(),
            'to' => today()->toDateString(),
        ]));
        $pdfRes->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfRes->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF-', $pdfRes->getContent());
    }

    public function test_monitoring_pickup_includes_gerai_and_corporate_coordinates_and_layer_controls(): void
    {
        $hrd = User::where('role', User::ROLE_HRD)->firstOrFail();
        $pickupCourier = User::where('role', User::ROLE_FREELANCER)
            ->where('specialization', User::DIVISION_R2_PICKUP_CORP)
            ->firstOrFail();

        $office = Outlet::mainOffice();
        $gerai = Outlet::active()->branches()->gerai()->first() ?? Outlet::create([
            'code' => 'GR-COORD-1',
            'name' => 'Gerai Koordinat Test',
            'type' => Outlet::TYPE_GERAI,
            'address' => 'Jl. Pahlawan Samarinda',
            'latitude' => $office->latitude + 0.011,
            'longitude' => $office->longitude + 0.008,
            'radius_meters' => 55,
            'is_main_office' => false,
            'is_active' => true,
        ]);

        $corporate = Outlet::active()->branches()->corporate()->first() ?? Outlet::create([
            'code' => 'CRP-COORD-1',
            'name' => 'Corporate Rekan Test',
            'type' => Outlet::TYPE_CORPORATE,
            'address' => 'Jl. Jenderal Sudirman Samarinda',
            'latitude' => $office->latitude - 0.014,
            'longitude' => $office->longitude + 0.012,
            'radius_meters' => 75,
            'is_main_office' => false,
            'is_active' => true,
        ]);

        $this->seedHsmCheckIn($pickupCourier, ['actual_check_in' => today()->toDateString().' 07:45:00']);

        $this->actingAs($pickupCourier)->postJson('/pwa/geofence/sync', [
            'events' => [
                [
                    'client_event_uuid' => 'coord-gerai-in-1',
                    'event_type' => GeofenceEvent::TYPE_LOCATION_CHECKIN,
                    'outlet_id' => $gerai->id,
                    'latitude' => $gerai->latitude,
                    'longitude' => $gerai->longitude,
                    'accuracy' => 9,
                    'recorded_at' => today()->setTime(8, 20, 0)->toIso8601String(),
                    'dwell_seconds' => 60,
                ],
            ],
        ])->assertOk();

        $pickupJson = $this->actingAs($hrd)->getJson('/hrd/monitoring/pickup/data?date='.today()->toDateString());
        $pickupJson->assertOk();

        $outlets = collect($pickupJson->json('data.outlets'));
        $geraiItem = $outlets->firstWhere('id', $gerai->id);
        $corpItem = $outlets->firstWhere('id', $corporate->id);

        $this->assertNotNull($geraiItem);
        $this->assertSame(Outlet::TYPE_GERAI, $geraiItem['type']);
        $this->assertEqualsWithDelta((float) $gerai->latitude, (float) $geraiItem['lat'], 0.000001);
        $this->assertEqualsWithDelta((float) $gerai->longitude, (float) $geraiItem['lng'], 0.000001);
        $this->assertSame((int) $gerai->radius_meters, $geraiItem['radius']);
        $this->assertTrue($geraiItem['visited_today']);

        $this->assertNotNull($corpItem);
        $this->assertSame(Outlet::TYPE_CORPORATE, $corpItem['type']);
        $this->assertEqualsWithDelta((float) $corporate->latitude, (float) $corpItem['lat'], 0.000001);
        $this->assertEqualsWithDelta((float) $corporate->longitude, (float) $corpItem['lng'], 0.000001);
        $this->assertSame((int) $corporate->radius_meters, $corpItem['radius']);
        $this->assertFalse($corpItem['visited_today']);

        // Kantor utama tidak masuk ke daftar outlet gerai/corp
        $this->assertNull($outlets->firstWhere('id', $office->id));

        $this->assertGreaterThanOrEqual(1, $pickupJson->json('data.summary.gerai_count'));
        $this->assertGreaterThanOrEqual(1, $pickupJson->json('data.summary.corporate_count'));

        // Empty-courier branch tetap menyertakan daftar koordinat outlet pada mode pickup
        $emptyCourierJson = $this->actingAs($hrd)->getJson('/hrd/monitoring/pickup/data?date='.today()->toDateString().'&user_id=999999');
        $emptyCourierJson->assertOk();
        $this->assertNotEmpty($emptyCourierJson->json('data.outlets'));

        // Halaman Monitoring Pickup menampilkan kontrol layer & daftar titik koordinat
        $this->actingAs($hrd)->get('/hrd/monitoring/pickup')
            ->assertOk()
            ->assertSee('Gerai Cabang')
            ->assertSee('Corporate (Rekan)')
            ->assertSee('Daftar Titik Koordinat Gerai & Corporate', false);

        // Mode Delivery tetap tidak mencampur marker outlet gerai/corporate pickup
        $deliveryJson = $this->actingAs($hrd)->getJson('/hrd/monitoring/delivery/data?date='.today()->toDateString());
        $deliveryJson->assertOk();
        $this->assertSame([], $deliveryJson->json('data.outlets'));
    }
}
