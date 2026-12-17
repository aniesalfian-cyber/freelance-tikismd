<?php

namespace Tests\Feature;

use App\Models\TikiDrsImport;
use App\Models\TikiDrsItem;
use App\Models\User;
use App\Support\Menu;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class TikiDrsImportAndPerformanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_imports_tiki_drs_excel_auto_matches_courier_and_builds_performance_report(): void
    {
        $hrd = User::where('role', User::ROLE_HRD)->firstOrFail();
        $owner = User::where('role', User::ROLE_OWNER)->firstOrFail();
        $freelancer = User::where('role', User::ROLE_FREELANCER)->firstOrFail();

        $wahyudi = User::where('name', 'Wahyudi')->first() ?? User::create([
            'nik' => 'KUR-TIKI-99',
            'name' => 'Wahyudi',
            'email' => 'wahyudi.test@tikismd.id',
            'phone' => '081255500012',
            'password' => '12345678',
            'pin' => '1234',
            'role' => User::ROLE_FREELANCER,
            'specialization' => User::DIVISION_R2_DELIVERY,
            'is_active' => true,
        ]);

        // Menu harus menampilkan Performa Delivery TIKI untuk HRD dan Owner
        $this->assertContains('Performa Delivery TIKI', collect(Menu::for($hrd))->pluck('label')->all());
        $this->assertContains('Performa Delivery TIKI', collect(Menu::for($owner))->pluck('label')->all());
        $this->assertNotContains('Performa Delivery TIKI', collect(Menu::for($freelancer))->pluck('label')->all());

        // Susun file .xlsx persis format aplikasi TIKI (baris 1-5 metadata, baris 6 header, baris 7+ resi)
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('report');

        $rows = [
            ['DRS', 'SMD01C/85015/2026/LR013'],
            ['STA Code', 'SMD01C'],
            ['DRS Date', '12/15/2026'],
            ['Courier Code', 'SMD0185015'],
            ['Courier Name', 'WAHYUDI -'],
            ['No', 'Sign Rec No', 'Track No', 'Product', 'Origin', 'Destination', 'Actual weight', 'Chargeble weight', 'Cod Value', 'Dfod Value', 'Status', 'Update On', 'Last Update From', 'Receive By'],
            [1, 'SMD01C/85015/2026/LR013', '600028044789', 'REG', 'CGK01.00', 'SMD01.73', 1, 1, null, 0, 'POD 01', '12/15/2026 9:45', 'MOBILE', 'JAJAN'],
            [2, 'SMD01C/85015/2026/LR013', '660113718433', 'ECO', 'SMD01.00', 'SMD01.00', 1, 1, null, 0, 'DEX 04', '12/15/2026 10:50', 'MOBILE', null],
            [3, 'SMD01C/85015/2026/LR013', '660113741419', 'ECO', 'SMD01.00', 'SMD01.00', 1, 1, 50000, 0, 'DEX 03', '12/15/2026 11:21', 'MOBILE', null],
            [4, 'SMD01C/85015/2026/LR013', '660113728813', 'REG', 'BPN01.00', 'SMD01.00', 1, 2, null, 0, 'POD 01', '12/15/2026 11:35', 'MOBILE', 'EKA'],
            [5, 'SMD01C/85015/2026/LR013', '660113762930', 'ECO', 'SMD01.00', 'SMD01.00', 2, 2, null, 15000, 'POD 01', '12/15/2026 12:42', 'MOBILE', 'NONIE'],
        ];
        $sheet->fromArray($rows, null, 'A1');

        $tmpPath = sys_get_temp_dir().'/tiki_drs_test_'.uniqid().'.xlsx';
        (new Xlsx($spreadsheet))->save($tmpPath);
        $upload = new UploadedFile($tmpPath, 'drs_wahyudi.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        // Owner & Freelancer dilarang mengimpor
        $this->actingAs($owner)->post(route('hrd.tiki-drs.import'), ['files' => [$upload]])->assertForbidden();
        $this->actingAs($freelancer)->get(route('hrd.tiki-drs.index'))->assertForbidden();

        // HRD mengimpor DRS TIKI
        $resp = $this->actingAs($hrd)->post(route('hrd.tiki-drs.import'), ['files' => [$upload]]);
        $resp->assertRedirect();
        $resp->assertSessionHas('success');

        $import = TikiDrsImport::where('drs_number', 'SMD01C/85015/2026/LR013')->firstOrFail();
        $this->assertSame($wahyudi->id, $import->user_id);
        $this->assertSame('SMD0185015', $wahyudi->fresh()->tiki_courier_code);
        $this->assertSame('2026-12-15', $import->drs_date->toDateString());
        $this->assertSame(5, $import->total_resi);
        $this->assertSame(3, $import->pod_count);
        $this->assertSame(2, $import->dex_count);
        $this->assertEquals(60.0, (float) $import->success_rate);
        $this->assertEquals(6.0, (float) $import->total_actual_weight);
        $this->assertEquals(7.0, (float) $import->total_chargeable_weight);
        $this->assertSame(5, TikiDrsItem::where('tiki_drs_import_id', $import->id)->count());

        // Impor ulang DRS yang sama harus idempoten (tidak menggandakan data)
        $upload2 = new UploadedFile($tmpPath, 'drs_wahyudi.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
        $this->actingAs($hrd)->post(route('hrd.tiki-drs.import'), ['files' => [$upload2]])->assertRedirect();
        $this->assertSame(1, TikiDrsImport::where('drs_number', 'SMD01C/85015/2026/LR013')->count());

        @unlink($tmpPath);

        // Cek UI leaderboard, detail DRS, PDF, dan laporan generik (termasuk akses Owner read-only)
        $this->actingAs($owner)
            ->get(route('hrd.tiki-drs.index', ['from' => '2026-12-15', 'to' => '2026-12-15']))
            ->assertOk()
            ->assertSee('Wahyudi')
            ->assertSee('SMD0185015')
            ->assertSee('60.0%');

        $this->actingAs($hrd)
            ->get(route('hrd.tiki-drs.show', $import))
            ->assertOk()
            ->assertSee('600028044789')
            ->assertSee('JAJAN')
            ->assertSee('DEX 04');

        $this->actingAs($owner)
            ->get(route('hrd.tiki-drs.pdf', ['from' => '2026-12-15', 'to' => '2026-12-15']))
            ->assertOk();

        $this->actingAs($hrd)
            ->get(route('reports.index', ['type' => 'delivery_tiki', 'from' => '2026-12-15', 'to' => '2026-12-15']))
            ->assertOk()
            ->assertSee('Wahyudi')
            ->assertSee('SMD0185015');
    }
}
