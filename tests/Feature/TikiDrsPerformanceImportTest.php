<?php

namespace Tests\Feature;

use App\Models\TikiDrsBatch;
use App\Models\TikiDrsItem;
use App\Models\User;
use App\Support\Menu;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class TikiDrsPerformanceImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_admin_hrd_can_import_tiki_drs_excel_auto_match_courier_and_view_report_and_pdf(): void
    {
        $hrd = User::where('role', User::ROLE_HRD)->firstOrFail();
        $owner = User::where('role', User::ROLE_OWNER)->firstOrFail();
        $freelancer = User::where('role', User::ROLE_FREELANCER)->firstOrFail();

        $wahyudi = User::where('name', 'Wahyudi')->first() ?? User::create([
            'nik' => 'KUR-TIKI-85015',
            'name' => 'Wahyudi',
            'email' => 'wahyudi.tiki@tikismd.test',
            'phone' => '081234567899',
            'password' => '12345678',
            'pin' => '1234',
            'role' => User::ROLE_FREELANCER,
            'specialization' => User::DIVISION_R2_DELIVERY,
            'is_active' => true,
        ]);

        // Menu Performa TIKI tersedia untuk Admin HRD & Owner, tidak untuk kurir.
        $this->assertContains('Performa TIKI', collect(Menu::for($hrd))->pluck('label')->all());
        $this->assertContains('Performa TIKI', collect(Menu::for($owner))->pluck('label')->all());
        $this->assertNotContains('Performa TIKI', collect(Menu::for($freelancer))->pluck('label')->all());

        $xlsxPath = $this->createSampleTikiDrsWorkbook();
        $upload1 = new UploadedFile($xlsxPath, 'DRS_WAHYUDI.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $this->actingAs($hrd)
            ->post(route('hrd.tiki-performance.import'), [
                'drs_files' => [$upload1],
                'bind_courier_code' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $wahyudi->refresh();
        $this->assertSame('SMD0185015', $wahyudi->tiki_courier_code);

        $batch = TikiDrsBatch::where('drs_number', 'SMD01C/85015/2026/LR013')->firstOrFail();
        $this->assertSame($wahyudi->id, $batch->user_id);
        $this->assertSame('2026-12-15', $batch->drs_date->toDateString());
        $this->assertSame('SMD01C', $batch->sta_code);
        $this->assertSame(43, $batch->total_awb);
        $this->assertSame(41, $batch->pod_count);
        $this->assertSame(2, $batch->dex_count);
        $this->assertEquals(95.35, $batch->pod_rate);
        $this->assertSame('A', $batch->performance_grade);
        $this->assertSame(44.0, $batch->total_chargeable_weight);
        $this->assertSame(43, TikiDrsItem::where('tiki_drs_batch_id', $batch->id)->count());

        // Re-import nomor DRS sama tidak boleh menduplikasi batch maupun item resi.
        $xlsxPath2 = $this->createSampleTikiDrsWorkbook();
        $upload2 = new UploadedFile($xlsxPath2, 'DRS_WAHYUDI.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
        $this->actingAs($hrd)
            ->post(route('hrd.tiki-performance.import'), [
                'drs_files' => [$upload2],
            ])
            ->assertRedirect();

        $this->assertSame(1, TikiDrsBatch::where('drs_number', 'SMD01C/85015/2026/LR013')->count());
        $this->assertSame(43, TikiDrsItem::count());

        // Halaman rekap performa, detail DRS, & PDF berjalan normal.
        $this->actingAs($hrd)
            ->get(route('hrd.tiki-performance.index', ['from' => '2026-12-15', 'to' => '2026-12-15']))
            ->assertOk()
            ->assertSee('Wahyudi')
            ->assertSee('SMD0185015')
            ->assertSee('SMD01C/85015/2026/LR013')
            ->assertSee('DEX 03:1');

        $this->actingAs($owner)
            ->get(route('hrd.tiki-performance.show', $batch))
            ->assertOk()
            ->assertSee('600028044789')
            ->assertSee('POD 01')
            ->assertSee('DEX 04')
            ->assertSee('JAJAN');

        $pdfRes = $this->actingAs($hrd)
            ->get(route('hrd.tiki-performance.pdf', ['from' => '2026-12-15', 'to' => '2026-12-15']));
        $pdfRes->assertOk();
        $this->assertStringContainsString('pdf', strtolower((string) $pdfRes->headers->get('content-type')));

        // Kurir tidak bisa mengakses laporan & Owner tidak bisa mengimpor/menghapus.
        $this->actingAs($freelancer)->get(route('hrd.tiki-performance.index'))->assertForbidden();
        $this->actingAs($owner)->post(route('hrd.tiki-performance.import'))->assertForbidden();

        @unlink($xlsxPath);
        @unlink($xlsxPath2);
    }

    public function test_freelancer_detail_and_kpi_page_renders_without_error(): void
    {
        $hrd = User::where('role', User::ROLE_HRD)->firstOrFail();
        $freelancer = User::where('role', User::ROLE_FREELANCER)->firstOrFail();

        $this->actingAs($hrd)
            ->get(route('hrd.freelancers.index'))
            ->assertOk()
            ->assertSee('Detail & KPI', false);

        $this->actingAs($hrd)
            ->get(route('hrd.freelancers.show', $freelancer))
            ->assertOk()
            ->assertSee($freelancer->name)
            ->assertSee('Total Tugas Selesai');
    }

    protected function createSampleTikiDrsWorkbook(): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('report');

        $sheet->setCellValue('A1', ' DRS ');
        $sheet->setCellValue('B1', 'SMD01C/85015/2026/LR013');
        $sheet->setCellValue('A2', ' STA Code ');
        $sheet->setCellValue('B2', 'SMD01C');
        $sheet->setCellValue('A3', ' DRS Date ');
        $sheet->setCellValue('B3', '12/15/2026');
        $sheet->setCellValue('A4', ' Courier Code ');
        $sheet->setCellValue('B4', 'SMD0185015');
        $sheet->setCellValue('A5', ' Courier Name');
        $sheet->setCellValue('B5', 'WAHYUDI -');

        $headers = ['No', 'Sign Rec No', 'Track No', 'Product', 'Origin', 'Destination', 'Actual weight', 'Chargeble weight', 'Cod Value', 'Dfod Value', 'Status', 'Update On', 'Last Update From', 'Receive By'];
        foreach ($headers as $idx => $h) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($idx + 1);
            $sheet->setCellValue($col.'6', $h);
        }

        // Bangun 43 baris: baris ke-30 DEX 04, baris ke-37 DEX 03, sisanya 41 baris POD 01 (baris ke-26 berat 2kg -> total actual 44kg, baris ke-32 chargeable 2kg -> total chargeable 44kg when combined or adjust).
        for ($i = 1; $i <= 43; $i++) {
            $r = $i + 6;
            $track = (string) (600028044788 + $i);
            if ($i === 1) {
                $track = '600028044789';
            }
            $product = in_array($i, [12, 18, 24, 25, 26, 27, 29, 30, 33, 34, 37, 38, 41], true) ? 'ECO' : 'REG';
            $actualW = $i === 26 ? 2 : 1;
            $chargeW = $i === 32 ? 2 : 1;
            $status = match ($i) {
                30 => 'DEX 04',
                37 => 'DEX 03',
                default => 'POD 01',
            };
            $recv = match ($i) {
                1 => 'JAJAN',
                2 => 'MEJA RESP',
                30, 37 => '',
                default => 'PENERIMA '.$i,
            };
            $updateTime = $i === 1 ? '12/15/2026 9:45' : ($i === 41 ? '12/15/2026 12:42' : '12/15/2026 10:30');

            $sheet->setCellValue("A{$r}", $i);
            $sheet->setCellValue("B{$r}", 'SMD01C/85015/2026/LR013');
            $sheet->setCellValueExplicit("C{$r}", $track, DataType::TYPE_STRING);
            $sheet->setCellValue("D{$r}", $product);
            $sheet->setCellValue("E{$r}", 'SMD01.00');
            $sheet->setCellValue("F{$r}", 'SMD01.73');
            $sheet->setCellValue("G{$r}", $actualW);
            $sheet->setCellValue("H{$r}", $chargeW);
            $sheet->setCellValue("I{$r}", '');
            $sheet->setCellValue("J{$r}", 0);
            $sheet->setCellValue("K{$r}", $status);
            $sheet->setCellValue("L{$r}", $updateTime);
            $sheet->setCellValue("M{$r}", 'MOBILE');
            $sheet->setCellValue("N{$r}", $recv);
        }

        $path = tempnam(sys_get_temp_dir(), 'tiki_drs_').'.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($path);

        return $path;
    }
}
