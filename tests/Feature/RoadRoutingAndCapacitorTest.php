<?php

namespace Tests\Feature;

use App\Models\CourierLocationLog;
use App\Models\GeofenceEvent;
use App\Models\Outlet;
use App\Models\User;
use App\Services\RoadRoutingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RoadRoutingAndCapacitorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_road_routing_snaps_waypoints_along_street_and_caches_segments(): void
    {
        config(['services.osrm.enabled' => true, 'services.osrm.base_url' => 'https://router.project-osrm.org']);
        Cache::flush();

        Http::fake([
            'router.project-osrm.org/route/v1/driving/*' => Http::sequence()
                ->push([
                    'code' => 'Ok',
                    'routes' => [[
                        'legs' => [
                            [
                                'steps' => [[
                                    'geometry' => [
                                        'coordinates' => [
                                            [117.153709, -0.502106],
                                            [117.152000, -0.500500],
                                            [117.150200, -0.499100],
                                            [117.148000, -0.496000],
                                        ],
                                    ],
                                ]],
                            ],
                            [
                                'steps' => [[
                                    'geometry' => [
                                        'coordinates' => [
                                            [117.148000, -0.496000],
                                            [117.146200, -0.493500],
                                            [117.143709, -0.492106],
                                        ],
                                    ],
                                ]],
                            ],
                        ],
                    ]],
                ], 200)
                ->push([
                    'code' => 'Ok',
                    'routes' => [[
                        'legs' => [[
                            'steps' => [[
                                'geometry' => [
                                    'coordinates' => [
                                        [117.143709, -0.492106],
                                        [117.142100, -0.490000],
                                        [117.140000, -0.488500],
                                    ],
                                ],
                            ]],
                        ]],
                    ]],
                ], 200),
        ]);

        $router = app(RoadRoutingService::class);
        $waypoints = [
            ['lat' => -0.502106, 'lng' => 117.153709, 'time' => '08:00:00', 'kind' => 'office'],
            ['lat' => -0.496000, 'lng' => 117.148000, 'time' => '08:10:00', 'kind' => 'stop'],
            ['lat' => -0.492106, 'lng' => 117.143709, 'time' => '08:25:00', 'kind' => 'stop'],
        ];

        $snapped = $router->snapWaypointsToRoads($waypoints);
        $this->assertGreaterThan(count($waypoints), count($snapped));
        $this->assertSame('office', $snapped[0]['kind']);
        $this->assertSame('stop', $snapped[count($snapped) - 1]['kind']);
        $this->assertTrue(collect($snapped)->contains(fn (array $pt) => $pt['kind'] === 'road'));

        // Panggilan kedua dengan penambahan 1 titik tujuan hanya meminta segmen terakhir ke OSRM (2 segmen awal diambil dari cache).
        $extendedWaypoints = array_merge($waypoints, [
            ['lat' => -0.488500, 'lng' => 117.140000, 'time' => '08:40:00', 'kind' => 'stop'],
        ]);

        $snappedExtended = $router->snapWaypointsToRoads($extendedWaypoints);
        $this->assertGreaterThan(count($snapped), count($snappedExtended));
        Http::assertSentCount(2);
    }

    public function test_road_routing_gracefully_falls_back_when_osrm_fails(): void
    {
        config(['services.osrm.enabled' => true, 'services.osrm.base_url' => 'https://router.project-osrm.org']);
        Cache::flush();

        Http::fake([
            'router.project-osrm.org/*' => Http::response(['code' => 'Error'], 503),
        ]);

        $router = app(RoadRoutingService::class);
        $waypoints = [
            ['lat' => -0.502106, 'lng' => 117.153709, 'time' => '08:00:00', 'kind' => 'office'],
            ['lat' => -0.496000, 'lng' => 117.148000, 'time' => '08:15:00', 'kind' => 'stop'],
        ];

        $result = $router->snapWaypointsToRoads($waypoints);
        $this->assertSame($waypoints, $result);
    }

    public function test_monitoring_endpoint_uses_road_routing_and_geofence_sync_accepts_ping_breadcrumbs(): void
    {
        config(['services.osrm.enabled' => true, 'services.osrm.base_url' => 'https://router.project-osrm.org']);
        Cache::flush();

        $hrd = User::where('role', User::ROLE_HRD)->firstOrFail();
        $pickupCourier = User::where('role', User::ROLE_FREELANCER)
            ->where('specialization', User::DIVISION_R2_PICKUP_CORP)
            ->firstOrFail();

        $office = Outlet::mainOffice();
        $gerai = Outlet::active()->branches()->firstOrFail();

        Http::fake([
            'router.project-osrm.org/route/v1/driving/*' => Http::response([
                'code' => 'Ok',
                'routes' => [[
                    'legs' => [
                        [
                            'steps' => [[
                                'geometry' => [
                                    'coordinates' => [
                                        [$office->longitude, $office->latitude],
                                        [($office->longitude + $gerai->longitude) / 2, ($office->latitude + $gerai->latitude) / 2 + 0.001],
                                        [$gerai->longitude, $gerai->latitude],
                                    ],
                                ],
                            ]],
                        ],
                    ],
                ]],
            ], 200),
        ]);

        $this->seedHsmCheckIn($pickupCourier, ['actual_check_in' => today()->toDateString().' 07:45:00']);

        $this->actingAs($pickupCourier)->postJson('/pwa/geofence/sync', [
            'events' => [
                [
                    'client_event_uuid' => 'road-off-out-1',
                    'event_type' => GeofenceEvent::TYPE_OFFICE_CHECKOUT,
                    'outlet_id' => $office->id,
                    'latitude' => $office->latitude + 0.004,
                    'longitude' => $office->longitude + 0.002,
                    'accuracy' => 10,
                    'recorded_at' => today()->setTime(8, 5, 0)->toIso8601String(),
                ],
                [
                    'client_event_uuid' => 'road-stop-in-1',
                    'event_type' => GeofenceEvent::TYPE_LOCATION_CHECKIN,
                    'outlet_id' => $gerai->id,
                    'latitude' => $gerai->latitude,
                    'longitude' => $gerai->longitude,
                    'accuracy' => 9,
                    'recorded_at' => today()->setTime(8, 22, 0)->toIso8601String(),
                    'dwell_seconds' => 60,
                ],
            ],
            'pings' => [
                [
                    'latitude' => ($office->latitude + $gerai->latitude) / 2,
                    'longitude' => ($office->longitude + $gerai->longitude) / 2,
                    'accuracy' => 11,
                    'recorded_at' => today()->setTime(8, 12, 0)->toIso8601String(),
                    'is_offline_queued' => true,
                ],
            ],
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertGreaterThan(0, CourierLocationLog::where('user_id', $pickupCourier->id)->count());

        $json = $this->actingAs($hrd)->getJson('/hrd/monitoring/pickup/data?date='.today()->toDateString());
        $json->assertOk();
        $row = collect($json->json('data.couriers'))->firstWhere('id', $pickupCourier->id);
        $this->assertNotNull($row);
        $this->assertTrue(collect($row['route_points'])->contains(fn (array $pt) => ($pt['kind'] ?? '') === 'road'));
    }

    public function test_native_apk_location_sync_tracks_unscheduled_courier_triggers_geofence_and_shows_on_monitoring(): void
    {
        $hrd = User::where('role', User::ROLE_HRD)->firstOrFail();
        $pickupCourier = User::where('role', User::ROLE_FREELANCER)
            ->where('specialization', User::DIVISION_R2_PICKUP_CORP)
            ->firstOrFail();

        $office = Outlet::mainOffice();
        $gerai = Outlet::active()->branches()->firstOrFail();

        // Kurir test belum punya tugas maupun presensi HSM, namun membuka APK untuk mendapatkan native_sync_token.
        $cfgRes = $this->actingAs($pickupCourier)->getJson('/pwa/geofence/config')->assertOk();
        $token = $cfgRes->json('config.native_sync_token');
        $this->assertNotEmpty($token);

        // Token salah wajib ditolak 401
        $this->postJson('/api/native/location-sync', [
            'pings' => [['latitude' => $office->latitude, 'longitude' => $office->longitude, 'accuracy' => 10]],
        ], ['Authorization' => 'Bearer invalid-token'])->assertUnauthorized();

        $t0 = today()->setTime(8, 10, 0);

        // Simulasi stream GPS latar belakang dari Android Foreground Service:
        // 1. Keluar radius kantor -> 2. Masuk & diam 60 detik di gerai (akurasi 65m dalam kanopi tetap diterima mode native) -> 3. Keluar gerai.
        $syncRes = $this->postJson('/api/native/location-sync', [
            'pings' => [
                [
                    'latitude' => $office->latitude + 0.0050,
                    'longitude' => $office->longitude + 0.0020,
                    'accuracy' => 15,
                    'recorded_at' => $t0->toIso8601String(),
                ],
                [
                    'latitude' => $gerai->latitude,
                    'longitude' => $gerai->longitude,
                    'accuracy' => 65,
                    'recorded_at' => $t0->copy()->addMinutes(10)->toIso8601String(),
                ],
                [
                    'latitude' => $gerai->latitude + 0.00004,
                    'longitude' => $gerai->longitude,
                    'accuracy' => 18,
                    'recorded_at' => $t0->copy()->addMinutes(11)->toIso8601String(),
                ],
                [
                    'latitude' => $gerai->latitude + 0.0040,
                    'longitude' => $gerai->longitude + 0.0030,
                    'accuracy' => 14,
                    'recorded_at' => $t0->copy()->addMinutes(15)->toIso8601String(),
                ],
                // Ping dengan akurasi buruk 180m wajib ditolak
                [
                    'latitude' => $gerai->latitude + 0.0100,
                    'longitude' => $gerai->longitude + 0.0100,
                    'accuracy' => 180,
                    'recorded_at' => $t0->copy()->addMinutes(16)->toIso8601String(),
                ],
            ],
        ], ['Authorization' => 'Bearer '.$token]);

        $syncRes->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('summary.generated_count', 3)
            ->assertJsonPath('summary.skipped_reasons.0', 'poor_accuracy');

        $this->assertSame(1, GeofenceEvent::where('user_id', $pickupCourier->id)->where('event_type', GeofenceEvent::TYPE_OFFICE_CHECKOUT)->count());
        $this->assertSame(1, GeofenceEvent::where('user_id', $pickupCourier->id)->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKIN)->count());
        $this->assertSame(1, GeofenceEvent::where('user_id', $pickupCourier->id)->where('event_type', GeofenceEvent::TYPE_LOCATION_CHECKOUT)->count());
        $this->assertGreaterThanOrEqual(2, CourierLocationLog::where('user_id', $pickupCourier->id)->where('source', 'native_bg')->count());

        // Halaman Monitoring Pickup wajib menampilkan kurir tersebut lengkap dengan koordinat, status, rute & kunjungan
        $monRes = $this->actingAs($hrd)->getJson('/hrd/monitoring/pickup/data?date='.today()->toDateString())->assertOk();
        $row = collect($monRes->json('data.couriers'))->firstWhere('id', $pickupCourier->id);
        $this->assertNotNull($row);
        $this->assertNotNull($row['lat']);
        $this->assertNotNull($row['lng']);
        $this->assertTrue($row['has_departed_office']);
        $this->assertSame(1, $row['visits_count']);
        $this->assertGreaterThanOrEqual(2, count($row['route_points']));
    }

    public function test_native_location_sync_skips_tracking_when_courier_is_on_hsm_leave(): void
    {
        $courier = User::where('role', User::ROLE_FREELANCER)->firstOrFail();
        $office = Outlet::mainOffice();
        $this->seedHsmLeave($courier, 'LEAVE', 'Cuti Tahunan');
        $token = $courier->ensureNativeSyncToken();

        $res = $this->postJson('/api/native/location-sync', [
            'pings' => [[
                'latitude' => $office->latitude + 0.005,
                'longitude' => $office->longitude + 0.002,
                'accuracy' => 10,
                'recorded_at' => today()->setTime(9, 0, 0)->toIso8601String(),
            ]],
        ], ['Authorization' => 'Bearer '.$token]);

        $res->assertOk()->assertJsonPath('summary.skipped_reasons.0', 'inactive_work_session');
        $this->assertSame(0, CourierLocationLog::where('user_id', $courier->id)->count());
    }
}
