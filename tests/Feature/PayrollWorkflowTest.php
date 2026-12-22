<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Shuchkin\SimpleXLSX;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;
use ZipArchive;

class PayrollWorkflowTest extends TestCase
{
    private string $lastPayrollFixtureContents = '';

    private const ENTRY_FIELDS = [
        'gaji_pokok', 'tunj_suami_istri', 'tunj_anak', 'tunj_jabatan', 'tunj_ops', 'tunj_pajak',
        'tunj_kinerja', 'tunj_fungsional', 'tunj_masa_kerja', 'honor_kontrak', 'thl', 'uang_makan_kontrak',
        'golongan_pegawai', 'bpjs_kesehatan', 'bpjs_tenaga_kerja', 'absensi', 'angsuran_kredit', 'keris',
        'jumlah_gaji', 'jumlah_potongan', 'gaji_bersih', 'total',
    ];

    private const SUMMARY_FIELDS = [
        'gaji_pokok', 'tunj_suami_istri', 'tunj_anak', 'tunj_jabatan', 'tunj_ops', 'tunj_pajak',
        'tunj_kinerja', 'tunj_fungsional', 'tunj_masa_kerja', 'honor_kontrak', 'thl', 'uang_makan_kontrak',
        'golongan_pegawai', 'bpjs_kesehatan', 'bpjs_tenaga_kerja', 'absensi', 'angsuran_kredit', 'keris',
        'jumlah_gaji', 'jumlah_potongan', 'gaji_bersih', 'total',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.asset_url' => 'https://simpeg.test/assets',
            'database.default' => 'sqlite',
            'database.connections.sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        $this->createSchema();
    }

    public function test_tukin_indices_are_saved_per_branch_month_and_only_change_the_real_export(): void
    {
        (require database_path('migrations/2026_12_11_090000_create_payroll_tukin_indices_table.php'))->up();
        $this->seedPayrollDirectory();
        DB::table('tb_kantor')->insert(['kode_kantor_detail' => '003000', 'kode_cabang' => '003', 'nama_kantor' => 'Cabang Uji', 'level' => 'KC']);
        $payload = ['tahun' => 2026, 'bulan' => 11, 'indices' => [
            ['branch_code' => '000', 'percentage' => '80.25'],
            ['branch_code' => '003', 'percentage' => '105'],
        ]];
        $this->withSession($this->adminSession())->put('/payroll/tukin-indices', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $indices = app(\App\Services\PayrollTukinIndexService::class);
        $this->assertSame(0.8025, $indices->forPeriod(2026, 11)['000']);
        $this->assertSame(1.05, $indices->forPeriod(2026, 11)['003']);
        $this->assertSame([], $indices->forPeriod(2026, 12));
        $payload['bulan'] = 12;
        $payload['indices'] = [['branch_code' => '000', 'percentage' => 0]];
        $this->withSession($this->adminSession())->put('/payroll/tukin-indices', $payload)->assertSessionHasNoErrors();
        $this->assertSame(0.0, $indices->forPeriod(2026, 12)['000']);
        $this->assertSame(0.8025, $indices->forPeriod(2026, 11)['000']);

        $project = new \ReflectionMethod(\App\Services\PayrollTukinExportService::class, 'project');
        $entry = (object) ['office_code' => '000100', 'tahun' => 2026, 'bulan' => 11, 'tunj_kinerja' => '1000000', 'tgl_gajian' => null];
        $service = app(\App\Services\PayrollTukinExportService::class);
        $real = $project->invoke($service, $entry, 'real', null);
        $credit = $project->invoke($service, $entry, '75', null);
        $this->assertSame('950625.00', $real['tunj_kinerja']);
        $this->assertSame('750000.00', $credit['tunj_kinerja']);
        $this->assertSame('1000000', $entry->tunj_kinerja);
        // The PDF projection explicitly keeps its existing index contract.
        $this->assertSame('987500.00', $project->invoke($service, $entry, 'real', 0.95, false)['tunj_kinerja']);
        $this->assertDatabaseHas('payroll_tukin_indices', ['tahun' => 2026, 'bulan' => 11, 'branch_code' => '000', 'updated_by' => 'test-admin']);
        $this->withSession($this->adminSession())->get('/payroll/tukin-indices?tahun=2026&bulan=11')
            ->assertOk()->assertInertia(fn ($page) => $page->component('Payroll/TukinIndices')->where('branches.0.percentage', 80.25));
    }

    public function test_tukin_pdfs_share_payroll_layout_show_one_performance_amount_and_follow_saved_index(): void
    {
        (require database_path('migrations/2026_12_11_090000_create_payroll_tukin_indices_table.php'))->up();
        $this->seedPayrollDirectory();
        $this->withSession($this->adminSession())->put('/payroll/tukin-indices', [
            'tahun' => 2026, 'bulan' => 11, 'indices' => [['branch_code' => '000', 'percentage' => '105']],
        ])->assertSessionHasNoErrors();
        $entry = (object) [
            'employee_id' => 'TEST-0001', 'employee_name' => 'SIMPEG TEST', 'office_code' => '000000',
            'tahun' => 2026, 'bulan' => 11, 'tgl_gajian' => null, 'tunj_kinerja' => '1000000',
            'gaji_pokok' => '2000000', 'uang_makan_kontrak' => '200000', 'angsuran_kredit' => '100000',
        ];
        $service = app(\App\Services\PayrollTukinExportService::class);
        foreach (['real' => '1012500.00', '75' => '750000.00'] as $mode => $expected) {
            $slip = $service->projectExistingSlip(clone $entry, $mode);
            $this->assertSame($expected, $slip['tunj_kinerja']);
            $this->assertEquals((float) $slip['gaji_diterima'], (float) $slip['pdf_gross_salary'] - (float) $slip['potongan_total']);
            $html = view('files.tukin-payslip', compact('slip', 'mode'))->render();
            $this->assertStringContainsString('A4 portrait', $html);
            $this->assertStringContainsString('CONFIDENTIAL', $html);
            $this->assertStringContainsString('Take Home Pay', $html);
            $this->assertSame(1, substr_count($html, 'Tunj. Kinerja'));
            $this->assertStringContainsString($mode === '75' ? 'Tunj. Kinerja 75%' : 'Tunj. Kinerja 100%', $html);
            $this->assertStringNotContainsString($mode === '75' ? 'Tunj. Kinerja 100%' : 'Tunj. Kinerja 75%', $html);
            $this->assertStringNotContainsString('Kinerja dipakai', $html);
            if ($mode === 'real') {
                $this->assertStringContainsString('105,00%', $html);
                $this->assertStringContainsString('1.012.500', $html);
            } else {
                $this->assertStringContainsString('750.000', $html);
            }
            $pdf = app(\App\Services\TukinPayslipPdfService::class)->download($slip, $mode);
            ob_start();
            $pdf->sendContent();
            $content = ob_get_clean();
            $this->assertStringStartsWith('%PDF-', $content);
            $this->assertStringContainsString('/MediaBox [0.000 0.000 595.280 841.890]', $content);
        }
        // Fixed 75% remains available before an index has been entered.
        $entry->bulan = 12;
        $this->assertSame('750000.00', $service->projectExistingSlip(clone $entry, '75')['tunj_kinerja']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->projectExistingSlip(clone $entry, 'real');
    }

    public function test_saved_indices_reach_both_xlsx_sheets_without_changing_regular_export(): void
    {
        (require database_path('migrations/2026_12_11_090000_create_payroll_tukin_indices_table.php'))->up();
        $this->seedPayrollDirectory();
        Schema::create('tb_pangkat', function (Blueprint $table): void {
            $table->increments('id_pangkat'); $table->string('id_peg'); $table->string('gol')->nullable();
        });
        Schema::table('payroll_entries', fn (Blueprint $table) => $table->decimal('pengembalian_tunj_keluarga', 18, 2)->default(0));
        $importId = DB::table('payroll_imports')->insertGetId([
            'tahun' => 2026, 'bulan' => 11, 'source_filename' => 'test.xlsx', 'source_sha256' => str_repeat('a', 64), 'is_current' => true,
        ]);
        DB::table('payroll_entries')->insert([
            'payroll_import_id' => $importId, 'employee_id' => 'TEST-0001', 'office_code' => '000000',
            'source_row_number' => 1, 'gaji_pokok' => 1000000, 'tunj_kinerja' => 1000000,
        ]);
        $regularRows = function (): array {
            $response = $this->withSession($this->adminSession())->get('/payroll/export?tahun=2026&bulan=11')->assertOk();
            $path = $response->baseResponse->getFile()->getPathname();
            try { return SimpleXLSX::parse($path)->rows(); } finally { @unlink($path); }
        };
        $before = $regularRows();
        $this->withSession($this->adminSession())->put('/payroll/tukin-indices', [
            'tahun' => 2026, 'bulan' => 11, 'indices' => [['branch_code' => '000', 'percentage' => 80]],
        ])->assertSessionHasNoErrors();
        // A stale global KPI query must not replace saved branch indices.
        $response = $this->withSession($this->adminSession())->get('/payroll/export/tukin?tahun=2026&bulan=11&kpi=1.05')->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        try {
            $this->assertTrue($zip->open($path));
            foreach ([1, 2] as $sheet) {
                $document = new DOMDocument;
                $document->loadXML($zip->getFromName('xl/worksheets/sheet'.$sheet.'.xml'));
                $xpath = new DOMXPath($document);
                $xpath->registerNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $value = fn ($cell) => $xpath->evaluate('string(//m:c[@r="'.$cell.'"]/m:v)');
                $this->assertSame('0.8', $value('AE7'));
                $this->assertSame('950000', $value('R7'));
                $this->assertSame('750000', $value('Q7'));
                $this->assertSame($sheet === 1 ? '1950000' : '1750000', $value('V7'));
            }
        } finally { $zip->close(); @unlink($path); }
        $this->assertSame($before, $regularRows());
        $this->assertDatabaseHas('payroll_entries', ['payroll_import_id' => $importId, 'tunj_kinerja' => 1000000]);
    }

    public function test_tukin_indices_reject_invalid_percentages_unknown_branches_and_duplicate_branches(): void
    {
        (require database_path('migrations/2026_12_11_090000_create_payroll_tukin_indices_table.php'))->up();
        $this->seedPayrollDirectory();
        foreach ([-1, 105.01, 'abc', '95.123', null] as $percentage) {
            $this->withSession($this->adminSession())->put('/payroll/tukin-indices', [
                'tahun' => 2026, 'bulan' => 12, 'indices' => [['branch_code' => '000', 'percentage' => $percentage]],
            ])->assertSessionHasErrors('indices.0.percentage');
        }
        $this->withSession($this->adminSession())->put('/payroll/tukin-indices', [
            'tahun' => 2026, 'bulan' => 12, 'indices' => [['branch_code' => '999', 'percentage' => 95]],
        ])->assertSessionHasErrors('indices.0.branch_code');
        $this->withSession($this->adminSession())->put('/payroll/tukin-indices', [
            'tahun' => 2026, 'bulan' => 12, 'indices' => [
                ['branch_code' => '000', 'percentage' => 95], ['branch_code' => '000', 'percentage' => 90],
            ],
        ])->assertSessionHasErrors('indices.0.branch_code');
        $this->assertDatabaseCount('payroll_tukin_indices', 0);
    }

    public function test_office_scoped_accounts_cannot_change_tukin_indices(): void
    {
        $this->seedPayrollDirectory();
        DB::table('tb_user')->where('id_user', 'test-admin')->update(['hak_akses' => 'kepala']);
        $session = ['id_user' => 'test-admin', 'hak_akses' => 'kepala', 'kode_kantor' => '000000'];
        $this->withSession($session)->get('/payroll/tukin-indices?tahun=2026&bulan=11')->assertForbidden();
        $this->withSession($session)->put('/payroll/tukin-indices', ['tahun' => 2026, 'bulan' => 11])->assertForbidden();
    }

    public function test_import_template_has_database_dropdown_and_preserves_accounts_and_missing_master_values(): void
    {
        $this->seedPayrollDirectory();
        $this->seedSalaryMaster();
        DB::table('tb_pegawai')->insert([
            ['id_peg' => 'TEST-0002', 'nama' => 'TANPA MASTER', 'status_kepeg' => 'Kontrak', 'status_aktif' => '1'],
            ['id_peg' => 'TEST-0003', 'nama' => 'NONAKTIF', 'status_kepeg' => 'Tetap', 'status_aktif' => '0'],
        ]);
        foreach (['TEST-0002', 'TEST-0003'] as $id) {
            DB::table('tb_jabatan')->insert(['id_peg' => $id, 'jabatan' => 'Staf Uji', 'unit_kerja' => '000000', 'status_jab' => 'Aktif']);
        }
        $response = $this->withSession($this->adminSession())->get('/payroll/template?tahun=2026&bulan=11');
        $response->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        try {
            $book = SimpleXLSX::parse($path);
            $this->assertNotFalse($book);
            $rows = $book->rows(2);
            $this->assertSame('TEST-0001', $rows[2][0]);
            $this->assertSame('000000', $rows[2][1]);
            $this->assertSame('', $rows[2][3]);
            $this->assertSame('', $rows[2][4]);
            $this->assertSame('000000', $rows[2][7]);
            $this->assertSame('Tetap', $rows[2][8]);
            $this->assertEquals(1200000, $rows[2][13]);
            $this->assertEquals(0, $rows[2][14]);
            $this->assertSame('TEST-0002', $rows[3][0]);
            $this->assertSame('', $rows[3][4]);
            $this->assertSame('', $rows[3][13]);
            $this->assertSame('25-11-2026', $rows[1][37]);
            $this->assertNotContains('TEST-0003', array_column($rows, 0));
            $exampleRows = $book->rows(1);
            $this->assertSame('TEST-0001', $exampleRows[2][2]);
            $this->assertSame('00123456789', $exampleRows[2][4]);
            $this->assertEquals(1200000, $exampleRows[2][13]);
            $this->assertEquals(1200000, $exampleRows[2][25]);
            $this->assertEquals(1200000, $exampleRows[2][32]);
            $this->assertSame('25-11-2026', $exampleRows[2][35]);
            $this->assertSame('PANDUAN PENGISIAN TEMPLATE PAYROLL', $exampleRows[4][0]);
            $this->assertStringContainsString('Referensi Pegawai!AL2', $exampleRows[11][0]);
            $this->assertTrue($zip->open($path) === true);
            $workbook = new DOMDocument;
            $workbook->loadXML($zip->getFromName('xl/workbook.xml'));
            $xp = new DOMXPath($workbook);
            $xp->registerNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $this->assertSame("'Referensi Pegawai'!\$A\$3:\$A\$4", $xp->evaluate('string(//m:definedName[@name="PayrollEmployeeIds"])'));
            $rels = new DOMDocument;
            $rels->loadXML($zip->getFromName('xl/_rels/workbook.xml.rels'));
            $rid = $xp->query('//m:sheet[@name="Template Import"]')->item(0)->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            foreach ($rels->documentElement->childNodes as $rel) {
                if ($rel instanceof \DOMElement && $rel->getAttribute('Id') === $rid) {
                    $target = $rel->getAttribute('Target');
                    $sheetPath = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
                }
            }
            $sheet = new DOMDocument;
            $sheet->loadXML($zip->getFromName($sheetPath));
            $sx = new DOMXPath($sheet);
            $sx->registerNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $this->assertSame('C3:C502', $sx->evaluate('string(//m:dataValidation/@sqref)'));
            $this->assertSame('PayrollEmployeeIds', $sx->evaluate('string(//m:dataValidation/m:formula1)'));
            $formula = fn ($cell) => $sx->evaluate('string(//m:c[@r="'.$cell.'"]/m:f)');
            $this->assertSame('IF($C3="","",SUM(J3,N3:Y3))', $formula('Z3'));
            $this->assertSame('IF($C3="","",SUM(AA3:AE3))', $formula('AF3'));
            $this->assertSame('IF($C502="","",Z502-AF502)', $formula('AG502'));
            $this->assertStringContainsString(',14,FALSE)', $formula('N3'));
            $this->assertSame('', $formula('E3'));
            $this->assertSame('', $formula('AH3'));
            $this->assertSame('IF(LEN("R"&E3)<4,"",MID("R"&E3,2,3))', $formula('D3'));
            $this->assertSame('IF(LEN("R"&E502)<4,"",MID("R"&E502,2,3))', $formula('D502'));
            $this->assertStringContainsString("INDEX('Referensi Pegawai'!\$B\$3:\$B\$4", $formula('B3'));
            $this->assertSame('D3', $sx->evaluate('string(//m:pane/@topLeftCell)'));
            $this->assertSame('', $formula('C3'));
            $this->assertSame('1', $xp->evaluate('string(//m:calcPr/@fullCalcOnLoad)'));
            $exampleXml = new DOMDocument;
            $exampleXml->loadXML($zip->getFromName('xl/worksheets/sheet2.xml'));
            $ex = new DOMXPath($exampleXml);
            $ex->registerNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $this->assertSame('C3', $ex->evaluate('string(//m:dataValidation/@sqref)'));
            $this->assertSame($formula('N3'), $ex->evaluate('string(//m:c[@r="N3"]/m:f)'));
            $this->assertDatabaseCount('payroll_imports', 0);
        } finally {
            $zip->close();
            @unlink($path);
        }
    }

    public function test_import_reference_respects_office_scope_and_latest_active_assignment(): void
    {
        $this->seedPayrollDirectory();
        $this->seedSalaryMaster();
        DB::table('tb_kantor')->insert(['kode_kantor_detail' => '001000', 'kode_cabang' => '001', 'nama_kantor' => 'Cabang Uji']);
        DB::table('tb_jabatan')->insert(['id_peg' => 'TEST-0001', 'jabatan' => 'Jabatan Terbaru', 'unit_kerja' => '001000', 'status_jab' => 'Aktif', 'tmt_jabatan' => '2026-02-01']);
        DB::table('tb_jabatan')->insert(['id_peg' => 'TEST-0001', 'jabatan' => 'Histori Terlambat Input', 'unit_kerja' => '000000', 'status_jab' => 'Aktif', 'tmt_jabatan' => '2025-01-01']);
        $service = app(\App\Services\PayrollImportReferenceService::class);
        $this->assertSame([], $service->rows(['restricted' => true, 'codes' => ['000000']]));
        $scoped = $service->rows(['restricted' => true, 'codes' => ['001000']]);
        $this->assertCount(1, $scoped);
        $this->assertSame('Jabatan Terbaru', $scoped[0][6]);
        $this->assertSame('001000', $scoped[0][1]);
        $this->assertSame('001000', $scoped[0][7]);
        $this->assertSame('Tetap', $scoped[0][8]);
        $this->assertNull($scoped[0][4], 'Master kantor lain tidak boleh bocor dalam template terbatas.');
        $this->assertSame([], $service->rows(['restricted' => true, 'codes' => []]));
        $this->assertCount(1, $service->rows(['restricted' => false]));
    }

    public function test_admin_can_download_preview_import_filter_and_export_payroll(): void
    {
        Storage::fake('local');
        $this->seedPayrollDirectory();
        $session = $this->adminSession();

        $template = $this->withSession($session)->get('/payroll/template');
        $template->assertOk();
        $this->assertStringContainsString('Template_Import_Payroll.xlsx', (string) $template->headers->get('content-disposition'));
        $this->assertInstanceOf(BinaryFileResponse::class, $template->baseResponse);
        $templatePath = $template->baseResponse->getFile()->getPathname();
        try {
            $this->assertSame(['Template Import', 'Contoh Pengisian', 'Referensi Pegawai'], $this->workbookSheetNames($templatePath, 3));
            $templateWorkbook = SimpleXLSX::parse($templatePath);
            $this->assertNotFalse($templateWorkbook, 'Template import payroll harus dapat dibaca.');
            $exampleSheetIndex = array_search('Contoh Pengisian', $templateWorkbook->sheetNames(), true);
            $this->assertNotFalse($exampleSheetIndex);
            $exampleRows = $templateWorkbook->rows($exampleSheetIndex);
            $this->assertSame('TEST-0001', (string) ($exampleRows[2][2] ?? ''));
        } finally {
            @unlink($templatePath);
        }

        $preview = $this->previewPayroll($session);
        $this->assertSame(1, $preview['row_count']);
        $this->assertSame(1, $preview['office_count']);
        $this->assertSame(0, $preview['error_count']);
        $this->assertArrayHasKey('token', $preview);

        $import = $this->withSession($session)->post('/payroll/import', [
            'preview_token' => $preview['token'],
            'file_xlsx' => $this->payrollConfirmationFile(),
        ]);
        $import->assertRedirect();
        $import->assertSessionHasNoErrors();
        $this->assertDatabaseHas('payroll_imports', [
            'tahun' => 2026,
            'bulan' => 10,
            'is_current' => 1,
            'imported_by' => 'test-admin',
            'source_row_count' => 1,
        ]);
        $this->assertDatabaseHas('payroll_entries', [
            'employee_id' => 'TEST-0001',
            'office_code' => '000000',
            'bank_office_code' => '001',
            'gaji_pokok' => '1200000.00',
            'total' => '1200000.00',
        ]);
        $this->assertDatabaseHas('payroll_office_summaries', [
            'office_code' => '000000',
            'employee_count' => 1,
            'gaji_pokok' => '1200000.00',
            'total' => '1200000.00',
        ]);

        $secondPreview = $this->previewPayroll($session, 1300000);
        $this->assertTrue($secondPreview['replaces_current']);
        $this->withSession($session)->post('/payroll/import', [
            'preview_token' => $secondPreview['token'],
            'file_xlsx' => $this->payrollConfirmationFile(),
        ])->assertRedirect();

        $this->assertSame(2, DB::table('payroll_imports')->where('tahun', 2026)->where('bulan', 10)->count());
        $this->assertSame(1, DB::table('payroll_imports')->where('tahun', 2026)->where('bulan', 10)->where('is_current', true)->count());
        $this->assertSame(1, DB::table('payroll_imports')->where('tahun', 2026)->where('bulan', 10)->where('is_current', false)->count());

        $this->flushHeaders();
        $export = $this->withSession($session)
            ->get('/payroll/export?tahun=2026&bulan=10&office=000000');
        $export->assertOk();
        $this->assertStringContainsString('Payroll_2026_10_000000.xlsx', (string) $export->headers->get('content-disposition'));
        $this->assertInstanceOf(BinaryFileResponse::class, $export->baseResponse);
        $exportPath = $export->baseResponse->getFile()->getPathname();
        try {
            $this->assertSame(['hasil ketika export'], $this->workbookSheetNames($exportPath));
            $workbook = SimpleXLSX::parse($exportPath);
        } finally {
            @unlink($exportPath);
        }
        $this->assertNotFalse($workbook, 'Ekspor harus menghasilkan workbook XLSX yang dapat dibaca.');
        $sheetIndex = array_search('hasil ketika export', $workbook->sheetNames(), true);
        $this->assertNotFalse($sheetIndex);
        $outputRows = $workbook->rows($sheetIndex);
        $this->assertSame('001', (string) ($outputRows[17][0] ?? ''));
        $this->assertSame('00123456789', (string) ($outputRows[17][1] ?? ''));
        $this->assertSame('SIMPEG TEST', (string) ($outputRows[17][2] ?? ''));

        $page = $this->withSession($session)
            ->withHeaders([
                'X-Inertia' => 'true',
                'X-Inertia-Version' => hash('xxh128', config('app.asset_url')),
            ])
            ->get('/payroll?tahun=2026&bulan=10&office=000000&view=rincian');
        $page->assertOk();
        $this->assertSame('000000', $page->json('props.filters.office'));
        $this->assertSame(1, $page->json('props.summaryRows.0.employee_count'));
        $this->assertSame('SIMPEG TEST', $page->json('props.entries.data.0.employee_name'));
        $this->assertSame('SIMPEG ADMIN', $page->json('props.payrollImport.imported_by_name'));
    }

    public function test_summary_export_adds_credit_deductions_per_branch_with_the_same_filters(): void
    {
        $this->seedPayrollDirectory();
        DB::table('tb_kantor')->insert([
            ['kode_kantor_detail' => '001000', 'kode_cabang' => '001', 'nama_kantor' => 'Cabang Satu', 'level' => 'KC'],
            ['kode_kantor_detail' => '001100', 'kode_cabang' => '001', 'nama_kantor' => 'Kas Satu', 'level' => 'KK'],
            ['kode_kantor_detail' => '002000', 'kode_cabang' => '002', 'nama_kantor' => 'Cabang Dua', 'level' => 'KC'],
        ]);
        $importId = DB::table('payroll_imports')->insertGetId([
            'tahun' => 2026, 'bulan' => 10, 'source_filename' => 'synthetic.xlsx',
            'source_sha256' => hash('sha256', 'credit-branch-test'), 'is_current' => true,
        ]);
        foreach (['000000' => '0.00', '001000' => '100000.25', '001100' => '50000.50', '002000' => '20000.00'] as $office => $credit) {
            DB::table('payroll_office_summaries')->insert([
                'payroll_import_id' => $importId, 'office_code' => $office,
                'employee_count' => 1, 'angsuran_kredit' => $credit,
            ]);
        }

        $response = $this->withSession($this->adminSession())->get('/payroll/export/rekap?tahun=2026&bulan=10');
        $response->assertOk();
        $workbook = SimpleXLSX::parseData($response->streamedContent());
        $this->assertNotFalse($workbook);
        $this->assertSame(['Rekap Kantor', 'Potongan Kredit Cabang'], $workbook->sheetNames());
        $rows = $workbook->rows(0);
        $this->assertSame('Kode Kantor', $rows[0][1]);
        $this->assertCount(6, $rows);
        $creditColumn = array_search('Angsuran Kredit', $rows[0], true);
        $this->assertNotFalse($creditColumn);
        $this->assertEquals(170000.75, $rows[5][$creditColumn]);
        $credit = $workbook->rows(1);
        $this->assertSame('000', $credit[1][1]);
        $this->assertEquals(0, $credit[1][3]);
        $this->assertSame('001', $credit[2][1]);
        $this->assertSame('Cabang Satu', $credit[2][2]);
        $this->assertEquals(150000.75, $credit[2][3]);
        $this->assertEquals(20000, $credit[3][3]);
        $this->assertSame('TOTAL', $credit[4][0]);
        $this->assertEquals(170000.75, $credit[4][3]);

        $filtered = $this->withSession($this->adminSession())->get('/payroll/export/rekap?tahun=2026&bulan=10&office=001100');
        $filtered->assertOk();
        $filteredWorkbook = SimpleXLSX::parseData($filtered->streamedContent());
        $this->assertNotFalse($filteredWorkbook);
        $filteredCredit = $filteredWorkbook->rows(1);
        $this->assertCount(3, $filteredCredit);
        $this->assertSame('001', $filteredCredit[1][1]);
        $this->assertEquals(50000.50, $filteredCredit[1][3]);
        $this->assertEquals(50000.50, $filteredCredit[2][3]);
    }

    public function test_employee_files_are_limited_to_own_current_payroll_entry(): void
    {
        $this->seedPayrollDirectory();
        DB::table('tb_user')->insert([
            'id_user' => 'test-user',
            'nama_user' => 'SIMPEG TEST',
            'id_pegawai' => 'TEST-0001',
            'hak_akses' => 'user',
            'status_aktif' => '1',
        ]);
        $importId = DB::table('payroll_imports')->insertGetId([
            'tahun' => 2026,
            'bulan' => 10,
            'source_filename' => 'payroll.xlsx',
            'source_sha256' => hash('sha256', 'files-test'),
            'source_row_count' => 1,
            'source_summary_count' => 1,
            'is_current' => true,
            'imported_by' => 'test-admin',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('payroll_entries')->insert([
            'payroll_import_id' => $importId,
            'office_code' => '000000',
            'employee_id' => 'TEST-0001',
            'source_row_number' => 1,
            'tgl_gajian' => '2026-10-15',
            'nama_nasabah' => 'SIMPEG TEST',
            'gaji_bersih' => 1500000,
            'jumlah_gaji' => 1500000,
            'total' => 1500000,
        ]);

        $headers = [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => hash('xxh128', config('app.asset_url')),
        ];
        $page = $this->withSession([
            'id_user' => 'test-user',
            'id_pegawai' => 'TEST-0001',
            'hak_akses' => 'user',
        ])->withHeaders($headers)->get('/files');
        $page->assertOk();
        $this->assertSame(1, $page->json('props.slips.total'));
        $this->assertSame('TEST-0001', $page->json('props.slips.data.0.employee_id'));

        $page = $this->withSession([
            'id_user' => 'test-user',
            'id_pegawai' => 'TEST-0001',
            'hak_akses' => 'user',
        ])->withHeaders($headers)->get("/files/{$importId}/slip/OTHER-0001");
        $page->assertForbidden();

        $this->flushHeaders();
        $download = $this->withSession([
            'id_user' => 'test-user',
            'id_pegawai' => 'TEST-0001',
            'hak_akses' => 'user',
        ])->get("/files/{$importId}/slip/TEST-0001/download");
        $download->assertOk();
        $this->assertSame('application/pdf', $download->headers->get('content-type'));
        $this->assertInstanceOf(StreamedResponse::class, $download->baseResponse);
    }

    public function test_batch_download_matches_office_period_and_employee_filters_beyond_table_pagination(): void
    {
        $this->seedBatchSlips(23);
        $expected = DB::table('payroll_entries')->where('office_code', '000000')->pluck('employee_id')->all();
        $this->mock(\App\Services\PayslipPdfService::class, function ($mock) use ($expected): void {
            $mock->shouldReceive('content')->times(23)->andReturnUsing(function (array $slip) use ($expected): string {
                $this->assertContains($slip['employee_id'], $expected);
                $this->assertSame('000000', $slip['office_code']);
                $this->assertSame('10-2026', $slip['period']);

                return '%PDF-synthetic-'.$slip['employee_id'];
            });
        });
        $this->withSession($this->adminSession())->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => hash('xxh128', config('app.asset_url'))])
            ->get('/files?tahun=2026&bulan=10&kantor=000000')
            ->assertOk()->assertJsonPath('props.slips.total', 23)->assertJsonCount(20, 'props.slips.data');
        $this->flushHeaders();
        $response = $this->withSession($this->adminSession())->get('/files/batch-download?tahun=2026&bulan=10&kantor=000000');
        $response->assertOk()->assertHeader('content-type', 'application/zip')->assertHeader('X-Accel-Buffering', 'no');
        $archive = $this->captureBatchZip($response->baseResponse);
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($archive));
            $this->assertSame(23, $zip->numFiles);
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $this->assertStringStartsWith('10-2026/Slip-Gaji-', $zip->getNameIndex($i));
                $this->assertStringStartsWith('%PDF-synthetic-', $zip->getFromIndex($i));
            }
            $zip->close();
        } finally {
            unlink($archive);
        }
        // A second stream can acquire the lock after the first finishes.
        $this->mock(\App\Services\PayslipPdfService::class, fn ($mock) => $mock->shouldReceive('content')->once()->andReturn('%PDF-single'));
        $single = $this->withSession($this->adminSession())->get('/files/batch-download?tahun=2026&bulan=10&kantor=000000&employee_id=BATCH-0001');
        $single->assertOk();
        $archive = $this->captureBatchZip($single->baseResponse);
        unlink($archive);
    }

    public function test_batch_download_rejects_personal_roles_and_requires_a_bounded_filter(): void
    {
        $this->seedBatchSlips(201);
        $this->withSession($this->adminSession())->get('/files/batch-download')->assertSessionHasErrors(['tahun', 'bulan']);
        $this->withSession($this->adminSession())->get('/files/batch-download?tahun=2026&bulan=10&kantor=000000')->assertSessionHasErrors('batch');
        $this->withSession($this->adminSession())->get('/files/batch-download?tahun=2026&bulan=10&kantor=missing')->assertSessionHasErrors('batch');
        DB::table('tb_user')->insert(['id_user' => 'test-user', 'nama_user' => 'USER', 'id_pegawai' => 'TEST-0001', 'hak_akses' => 'user', 'status_aktif' => 'Y']);
        $this->withSession(['id_user' => 'test-user', 'id_pegawai' => 'TEST-0001', 'hak_akses' => 'user'])
            ->get('/files/batch-download?tahun=2026&bulan=10&kantor=000000')->assertForbidden();
    }

    public function test_batch_download_preserves_office_scope_and_reports_failed_pdfs_inside_a_valid_zip(): void
    {
        $this->seedBatchSlips(1);
        DB::table('tb_user')->insert(['id_user' => 'test-head', 'nama_user' => 'KEPALA', 'id_pegawai' => 'TEST-0001', 'hak_akses' => 'kepala', 'status_aktif' => 'Y']);
        $session = ['id_user' => 'test-head', 'id_pegawai' => 'TEST-0001', 'hak_akses' => 'kepala', 'kode_kantor' => '000000'];
        $this->withSession($session)->get('/files/batch-download?tahun=2026&bulan=10&kantor=001000')->assertSessionHasErrors('batch');
        $this->mock(\App\Services\PayslipPdfService::class, fn ($mock) => $mock->shouldReceive('content')->once()->andThrow(new \RuntimeException('Synthetic PDF failure')));
        $response = $this->withSession($session)->get('/files/batch-download?tahun=2026&bulan=10&kantor=000000');
        $response->assertOk();
        $archive = $this->captureBatchZip($response->baseResponse);
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($archive));
            $this->assertSame(1, $zip->numFiles);
            $this->assertStringContainsString('BATCH-0001', $zip->getFromName('PERIKSA-SLIP-BELUM-LENGKAP.txt'));
            $this->assertStringNotContainsString('Synthetic PDF failure', $zip->getFromName('PERIKSA-SLIP-BELUM-LENGKAP.txt'));
            $zip->close();
        } finally {
            unlink($archive);
        }
    }

    private function captureBatchZip(StreamedResponse $response): string
    {
        $path = tempnam(sys_get_temp_dir(), 'simpeg-zip-test-');
        $stream = fopen($path, 'wb');
        ob_start(static function (string $chunk) use ($stream): string { fwrite($stream, $chunk); return ''; });
        try {
            $response->sendContent();
        } finally {
            ob_end_flush();
            fclose($stream);
        }

        return $path;
    }

    public function test_batch_download_renders_real_pdfs_and_rejects_a_concurrent_batch(): void
    {
        $this->seedBatchSlips(2);
        $lock = \Illuminate\Support\Facades\Cache::store('file')->lock('payslip-batch-render', 180);
        $this->assertTrue($lock->get());
        try {
            $this->withSession($this->adminSession())->get('/files/batch-download?tahun=2026&bulan=10&kantor=000000')->assertSessionHasErrors('batch');
        } finally {
            $lock->release();
        }
        $response = $this->withSession($this->adminSession())->get('/files/batch-download?tahun=2026&bulan=10&kantor=000000');
        $response->assertOk();
        $archive = $this->captureBatchZip($response->baseResponse);
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($archive));
            $this->assertSame(2, $zip->numFiles);
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $this->assertStringEndsWith('.pdf', $zip->getNameIndex($i));
                $this->assertStringStartsWith('%PDF-', $zip->getFromIndex($i));
            }
            $zip->close();
        } finally {
            unlink($archive);
        }
    }

    private function seedBatchSlips(int $count): void
    {
        $this->seedPayrollDirectory();
        DB::table('tb_kantor')->insert(['kode_kantor_detail' => '001000', 'kode_cabang' => '001', 'nama_kantor' => 'Kantor Lain', 'level' => 'KC']);
        $base = ['tahun' => 2026, 'bulan' => 10, 'source_filename' => 'batch.xlsx', 'source_sha256' => str_repeat('a', 64), 'is_current' => true];
        $import = DB::table('payroll_imports')->insertGetId($base);
        $previous = DB::table('payroll_imports')->insertGetId([...$base, 'is_current' => false]);
        $nextMonth = DB::table('payroll_imports')->insertGetId([...$base, 'bulan' => 11]);
        for ($i = 1; $i <= $count; $i++) {
            DB::table('payroll_entries')->insert(['payroll_import_id' => $import, 'office_code' => '000000', 'employee_id' => sprintf('BATCH-%04d', $i), 'source_row_number' => $i]);
        }
        foreach ([[$import, '001000'], [$previous, '000000'], [$nextMonth, '000000']] as [$id, $office]) {
            DB::table('payroll_entries')->insert(['payroll_import_id' => $id, 'office_code' => $office, 'employee_id' => 'OTHER-0001', 'source_row_number' => 1]);
        }
    }

    public function test_admin_can_filter_files_by_employee_name_or_id(): void
    {
        $this->seedPayrollDirectory();
        $importId = DB::table('payroll_imports')->insertGetId([
            'tahun' => 2026,
            'bulan' => 10,
            'source_filename' => 'payroll.xlsx',
            'source_sha256' => hash('sha256', 'files-search-test'),
            'source_row_count' => 1,
            'source_summary_count' => 1,
            'is_current' => true,
            'imported_by' => 'test-admin',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('payroll_entries')->insert([
            'payroll_import_id' => $importId,
            'office_code' => '000000',
            'employee_id' => 'TEST-0001',
            'source_row_number' => 1,
            'tgl_gajian' => '2026-10-15',
            'nama_nasabah' => 'SIMPEG TEST',
            'gaji_bersih' => 1500000,
            'jumlah_gaji' => 1500000,
            'total' => 1500000,
        ]);

        $headers = [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => hash('xxh128', config('app.asset_url')),
        ];

        $byName = $this->withSession($this->adminSession())
            ->withHeaders($headers)
            ->get('/files?employee_id=SIMPEG%20TEST');
        $byName->assertOk();
        $this->assertSame(1, $byName->json('props.slips.total'));
        $this->assertSame('TEST-0001', $byName->json('props.slips.data.0.employee_id'));

        $byId = $this->withSession($this->adminSession())
            ->withHeaders($headers)
            ->get('/files?employee_id=TEST-0001');
        $byId->assertOk();
        $this->assertSame(1, $byId->json('props.slips.total'));

        DB::table('tb_user')->where('id_user', 'test-admin')->update(['id_pegawai' => 'TEST-0001']);
        $ownProfile = $this->withSession([
            'id_user' => 'test-admin',
            'id_pegawai' => 'TEST-0001',
            'hak_akses' => 'admin',
        ])->withHeaders($headers)->get('/profile/slip-gaji?tahun=2026');
        $ownProfile->assertOk();
        $this->assertSame('Slip Gaji Saya', $ownProfile->json('props.pageTitle'));
        $this->assertFalse($ownProfile->json('props.isAdministrative'));
        $this->assertSame(1, $ownProfile->json('props.slips.total'));

        $ownDetail = $this->withSession([
            'id_user' => 'test-admin',
            'id_pegawai' => 'TEST-0001',
            'hak_akses' => 'admin',
        ])->withHeaders($headers)->get("/profile/slip-gaji/{$importId}/slip/TEST-0001");
        $ownDetail->assertOk();

        $this->withSession([
            'id_user' => 'test-admin',
            'id_pegawai' => 'TEST-0001',
            'hak_akses' => 'admin',
        ])->get("/profile/slip-gaji/{$importId}/slip/OTHER-0001")->assertForbidden();
    }

    public function test_identical_current_payroll_import_does_not_create_a_duplicate_batch(): void
    {
        Storage::fake('local');
        $this->seedPayrollDirectory();
        $session = $this->adminSession();
        $fixture = $this->payrollFixture();

        $previewResponse = $this->withSession($session)
            ->withHeader('X-Inertia', 'true')
            ->post('/payroll/import/preview', [
                'tahun' => 2026,
                'bulan' => 10,
                'file_xlsx' => $fixture,
            ]);
        $previewResponse->assertOk();
        $preview = $previewResponse->json('props.preview');
        $this->withSession($session)->post('/payroll/import', [
            'preview_token' => $preview['token'],
            'file_xlsx' => $this->payrollConfirmationFile(),
        ])->assertRedirect();

        $duplicatePreviewResponse = $this->withSession($session)
            ->withHeader('X-Inertia', 'true')
            ->post('/payroll/import/preview', [
                'tahun' => 2026,
                'bulan' => 10,
                'file_xlsx' => $this->payrollConfirmationFile(),
            ]);
        $duplicatePreviewResponse->assertOk();
        $duplicatePreview = $duplicatePreviewResponse->json('props.preview');
        $this->assertTrue($duplicatePreview['duplicate_current']);
        $this->assertFalse($duplicatePreview['duplicate_pending']);
        $this->assertArrayNotHasKey('token', $duplicatePreview);
        $this->assertSame(1, DB::table('payroll_imports')->where('tahun', 2026)->where('bulan', 10)->count());
        $this->assertSame([], Storage::disk('local')->allFiles('payroll-previews'));
    }

    public function test_prune_revisions_keeps_current_and_latest_non_current_batch(): void
    {
        $this->seedPayrollDirectory();
        $ids = [];
        foreach ([false, false, true] as $isCurrent) {
            $ids[] = DB::table('payroll_imports')->insertGetId([
                'tahun' => 2026,
                'bulan' => 10,
                'source_filename' => 'payroll-'.$isCurrent.'-'.count($ids).'.xlsx',
                'source_sha256' => hash('sha256', (string) count($ids)),
                'source_row_count' => 1,
                'source_summary_count' => 1,
                'is_current' => $isCurrent,
                'imported_by' => 'test-admin',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->artisan('payroll:prune-revisions')
            ->assertExitCode(0)
            ->expectsOutputToContain('Dry-run');
        $this->assertSame(3, DB::table('payroll_imports')->count());

        $this->artisan('payroll:prune-revisions', ['--execute' => true])->assertExitCode(0);
        $this->assertDatabaseMissing('payroll_imports', ['id' => $ids[0]]);
        $this->assertDatabaseHas('payroll_imports', ['id' => $ids[1], 'is_current' => 0]);
        $this->assertDatabaseHas('payroll_imports', ['id' => $ids[2], 'is_current' => 1]);
    }

    public function test_admin_can_delete_old_and_current_payroll_batches(): void
    {
        $this->seedPayrollDirectory();
        $oldImportId = DB::table('payroll_imports')->insertGetId([
            'tahun' => 2026,
            'bulan' => 10,
            'source_filename' => 'payroll-oktober.xlsx',
            'source_sha256' => str_repeat('a', 64),
            'source_row_count' => 1,
            'source_summary_count' => 1,
            'is_current' => true,
            'imported_by' => 'test-admin',
            'created_at' => now()->subMonth(),
            'updated_at' => now()->subMonth(),
        ]);
        $latestImportId = DB::table('payroll_imports')->insertGetId([
            'tahun' => 2026,
            'bulan' => 11,
            'source_filename' => 'payroll-november.xlsx',
            'source_sha256' => str_repeat('b', 64),
            'source_row_count' => 1,
            'source_summary_count' => 1,
            'is_current' => true,
            'imported_by' => 'test-admin',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->withSession($this->adminSession())
            ->delete('/payroll/history', ['confirmation' => 'HAPUS SEMUA PAYROLL']);

        $response->assertRedirect('/payroll');
        $response->assertSessionHas('success');
        $this->assertDatabaseMissing('payroll_imports', ['id' => $oldImportId]);
        $this->assertDatabaseMissing('payroll_imports', ['id' => $latestImportId]);
        $this->assertDatabaseHas('payroll_history_cleanup_logs', [
            'payroll_import_id' => $oldImportId,
            'tahun' => 2026,
            'bulan' => 10,
        ]);
        $this->assertDatabaseHas('payroll_history_cleanup_logs', [
            'payroll_import_id' => $latestImportId,
            'tahun' => 2026,
            'bulan' => 11,
        ]);
    }

    public function test_admin_can_create_master_payroll_manually_and_export_it(): void
    {
        $this->seedPayrollDirectory();
        $session = $this->adminSession();

        $create = $this->withSession($session)
            ->withHeaders([
                'X-Inertia' => 'true',
                'X-Inertia-Version' => hash('xxh128', config('app.asset_url')),
            ])
            ->get('/payroll/edit/create');
        $create->assertOk();
        $this->assertSame('TEST-0001', $create->json('props.employees.0.id_peg'));

        $response = $this->withSession($session)->post('/payroll/edit', [
            'employee_id' => 'TEST-0001',
            'office_code' => '000000',
            'bank_office_code' => '001',
            'no_rekening' => '00123456789',
            'nama_nasabah' => 'SIMPEG TEST',
            'tahun' => 2026,
            'bulan' => 10,
            'tgl_gajian' => '2026-10-15',
            'gaji_pokok' => '1200000',
            'golongan_pegawai' => '500000',
            'tunj_ops' => '100000',
            'tunj_kinerja' => '50000',
            'bpjs_kesehatan' => '10000',
            'bpjs_tenaga_kerja' => '15000',
            'keris' => '5000',
        ]);
        $response->assertRedirect('/payroll?tahun=2026&bulan=10');
        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('payroll_salary_masters', [
            'employee_id' => 'TEST-0001',
            'office_code' => '000000',
            'bank_office_code' => '001',
            'no_rekening' => '00123456789',
            'nama_nasabah' => 'SIMPEG TEST',
            'gaji_pokok' => '1200000.00',
            'golongan_pegawai' => '500000.00',
            'jumlah_gaji' => '1850000.00',
            'jumlah_potongan' => '30000.00',
            'gaji_bersih' => '1820000.00',
            'total' => '1820000.00',
            'created_by' => 'test-admin',
        ]);
        $this->assertDatabaseHas('payroll_change_requests', [
            'change_type' => 'manual_create',
            'status' => 'approved',
            'requested_by' => 'test-admin',
            'decided_by' => 'test-admin',
        ]);

        $this->flushHeaders();
        $export = $this->withSession($session)->get('/payroll/master/export?employee_id=TEST-0001');
        $export->assertOk();
        $this->assertInstanceOf(BinaryFileResponse::class, $export->baseResponse);
        $exportPath = $export->baseResponse->getFile()->getPathname();
        try {
            $this->assertSame(['hasil ketika export'], $this->workbookSheetNames($exportPath));
            $workbook = SimpleXLSX::parse($exportPath);
        } finally {
            @unlink($exportPath);
        }
        $this->assertNotFalse($workbook, 'Ekspor Master Gaji harus berupa XLSX yang valid.');
        $sheetIndex = array_search('hasil ketika export', $workbook->sheetNames(), true);
        $this->assertNotFalse($sheetIndex);
        $rows = $workbook->rows($sheetIndex);
        $this->assertSame('001', (string) ($rows[17][0] ?? ''));
        $this->assertSame('00123456789', (string) ($rows[17][1] ?? ''));
        $this->assertSame('SIMPEG TEST', (string) ($rows[17][2] ?? ''));
        $this->assertSame('1700000', (string) ($rows[17][3] ?? ''));
        $this->assertSame('1820000', (string) ($rows[17][18] ?? ''));
    }

    public function test_manual_master_payroll_uses_import_validation_and_rejects_mismatched_holder(): void
    {
        $this->seedPayrollDirectory();

        $response = $this->withSession($this->adminSession())->post('/payroll/edit', [
            'employee_id' => 'TEST-0001',
            'office_code' => '000000',
            'bank_office_code' => '001',
            'no_rekening' => '00123456789',
            'nama_nasabah' => 'NAMA YANG BERBEDA',
            'tahun' => 2026,
            'bulan' => 10,
            'tgl_gajian' => '2026-10-15',
            'gaji_pokok' => '1200000',
            'total' => '1200000',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('payroll');
        $this->assertSame(0, DB::table('payroll_salary_masters')->count());
        $this->assertSame(0, DB::table('payroll_change_requests')->count());
    }

    public function test_admin_can_transfer_master_payroll_to_a_scheduled_batch(): void
    {
        $this->seedPayrollDirectory();
        DB::table('payroll_salary_masters')->insert([
            'employee_id' => 'TEST-0001',
            'office_code' => '000000',
            'bank_office_code' => '001',
            'no_rekening' => '00123456789',
            'nama_nasabah' => 'SIMPEG TEST',
            'tgl_gajian' => '2026-09-15',
            'gaji_pokok' => '1200000.00',
            'tunj_ops' => '100000.00',
            'tunj_kinerja' => '50000.00',
            'bpjs_kesehatan' => '10000.00',
            'bpjs_tenaga_kerja' => '15000.00',
            'jumlah_gaji' => '1350000.00',
            'jumlah_potongan' => '25000.00',
            'gaji_bersih' => '1325000.00',
            'total' => '1325000.00',
            'created_by' => 'test-admin',
            'updated_by' => 'test-admin',
        ]);

        $response = $this->withSession($this->adminSession())->post('/payroll/edit/transfer', [
            'tahun' => 2026,
            'bulan' => 10,
            'tgl_gajian' => '2026-10-15',
        ]);

        $response->assertRedirect('/payroll/edit');
        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('payroll_imports', [
            'tahun' => 2026,
            'bulan' => 10,
            'source_filename' => 'Transfer Master Gaji 10-2026',
            'source_row_count' => 1,
            'is_current' => 1,
            'imported_by' => 'test-admin',
        ]);
        $this->assertDatabaseHas('payroll_entries', [
            'employee_id' => 'TEST-0001',
            'tgl_gajian' => '2026-10-15',
            'gaji_pokok' => '1200000.00',
            'total' => '1325000.00',
        ]);
        $this->assertDatabaseHas('payroll_salary_masters', [
            'employee_id' => 'TEST-0001',
            'source_import_id' => DB::table('payroll_imports')->where('source_filename', 'Transfer Master Gaji 10-2026')->value('id'),
        ]);
    }

    public function test_admin_can_delete_master_with_confirmation_and_preserves_payroll_history(): void
    {
        $this->seedPayrollDirectory();
        $this->seedSalaryMaster();
        $importId = DB::table('payroll_imports')->insertGetId([
            'tahun' => 2026,
            'bulan' => 10,
            'source_filename' => 'riwayat.xlsx',
            'source_sha256' => str_repeat('a', 64),
            'source_row_count' => 1,
            'imported_by' => 'test-admin',
        ]);
        DB::table('payroll_entries')->insert([
            'payroll_import_id' => $importId,
            'office_code' => '000000',
            'employee_id' => 'TEST-0001',
            'source_row_number' => 2,
        ]);

        $response = $this->withSession($this->adminSession())
            ->delete('/payroll/edit/TEST-0001', ['confirmation' => 'HAPUS']);

        $response->assertRedirect('/payroll/edit');
        $response->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('payroll_salary_masters', ['employee_id' => 'TEST-0001']);
        $this->assertDatabaseHas('payroll_entries', [
            'employee_id' => 'TEST-0001',
            'payroll_import_id' => $importId,
        ]);
        $this->assertDatabaseHas('payroll_change_requests', [
            'change_type' => 'manual_delete',
            'status' => 'approved',
            'requested_by' => 'test-admin',
            'decided_by' => 'test-admin',
        ]);
    }

    public function test_admin_can_delete_all_master_rows_with_confirmation(): void
    {
        $this->seedPayrollDirectory();
        $this->seedSalaryMaster();
        DB::table('payroll_salary_masters')->insert([
            'employee_id' => 'TEST-0002',
            'office_code' => '000000',
            'bank_office_code' => '001',
            'no_rekening' => '00987654321',
            'nama_nasabah' => 'SIMPEG TEST 2',
            'tgl_gajian' => '2026-10-15',
            'gaji_pokok' => '1300000.00',
            'total' => '1300000.00',
            'created_by' => 'test-admin',
            'updated_by' => 'test-admin',
        ]);

        $response = $this->withSession($this->adminSession())
            ->delete('/payroll/edit', ['confirmation' => 'HAPUS SEMUA']);

        $response->assertRedirect('/payroll/edit');
        $response->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('payroll_salary_masters')->count());
        $changeId = DB::table('payroll_change_requests')->where('change_type', 'manual_delete')->value('id');
        $this->assertNotNull($changeId);
        $this->assertDatabaseHas('payroll_change_requests', [
            'id' => $changeId,
            'status' => 'approved',
            'requested_by' => 'test-admin',
        ]);
        $this->assertSame(2, DB::table('payroll_change_request_entries')->where('payroll_change_request_id', $changeId)->count());
    }

    public function test_master_delete_requires_exact_confirmation_and_permission(): void
    {
        $this->seedPayrollDirectory();
        $this->seedSalaryMaster();

        $invalidConfirmation = $this->withSession($this->adminSession())
            ->delete('/payroll/edit/TEST-0001', ['confirmation' => 'hapus']);
        $invalidConfirmation->assertSessionHasErrors('confirmation');
        $this->assertDatabaseHas('payroll_salary_masters', ['employee_id' => 'TEST-0001']);
        $this->assertSame(0, DB::table('payroll_change_requests')->count());

        $this->flushHeaders();
        $forbidden = $this->withSession(['id_user' => 'test-user', 'hak_akses' => 'user'])
            ->delete('/payroll/edit/TEST-0001', ['confirmation' => 'HAPUS']);
        $forbidden->assertForbidden();
        $this->assertDatabaseHas('payroll_salary_masters', ['employee_id' => 'TEST-0001']);
    }

    public function test_master_delete_is_blocked_while_payroll_request_is_pending(): void
    {
        $this->seedPayrollDirectory();
        $this->seedSalaryMaster();
        $changeId = DB::table('payroll_change_requests')->insertGetId([
            'change_type' => 'edit',
            'requested_by' => 'test-supervisor',
            'office_codes' => json_encode(['000000']),
            'status' => 'pending',
            'submitted_at' => now(),
        ]);
        DB::table('payroll_change_request_entries')->insert([
            'payroll_change_request_id' => $changeId,
            'employee_id' => 'TEST-0001',
            'office_code' => '000000',
            'old_data' => json_encode(['total' => '1200000.00']),
            'new_data' => json_encode(['total' => '1300000.00']),
        ]);

        $response = $this->withSession($this->adminSession())
            ->delete('/payroll/edit/TEST-0001', ['confirmation' => 'HAPUS']);

        $response->assertSessionHasErrors('confirmation');
        $this->assertDatabaseHas('payroll_salary_masters', ['employee_id' => 'TEST-0001']);
        $this->assertDatabaseHas('payroll_change_requests', ['id' => $changeId, 'status' => 'pending']);
    }

    public function test_non_admin_master_delete_waits_for_office_approval(): void
    {
        $this->seedPayrollDirectory();
        $this->seedSalaryMaster();
        Schema::create('rbac_permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 100)->unique();
            $table->string('label', 160);
            $table->string('group_name', 80);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        Schema::create('rbac_access_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('permission_id')->constrained('rbac_permissions')->cascadeOnDelete();
            $table->string('subject_type', 24);
            $table->string('subject_value', 160);
            $table->boolean('allowed')->default(true);
            $table->timestamps();
            $table->unique(['permission_id', 'subject_type', 'subject_value']);
        });
        $deletePermissionId = DB::table('rbac_permissions')->insertGetId([
            'code' => 'payroll.master.delete',
            'label' => 'Hapus master gaji',
            'group_name' => 'Master gaji',
            'sort_order' => 355,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('rbac_access_rules')->insert([
            'permission_id' => $deletePermissionId,
            'subject_type' => 'role',
            'subject_value' => 'kepala',
            'allowed' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $request = $this->withSession([
            'id_user' => 'test-kepala',
            'hak_akses' => 'kepala',
            'kode_kantor' => '000000',
        ])->delete('/payroll/edit/TEST-0001', ['confirmation' => 'HAPUS']);

        $request->assertRedirect('/payroll/edit');
        $request->assertSessionHasNoErrors();
        $this->assertDatabaseHas('payroll_salary_masters', ['employee_id' => 'TEST-0001']);
        $changeId = DB::table('payroll_change_requests')->where('change_type', 'manual_delete')->value('id');
        $this->assertNotNull($changeId);
        $this->assertDatabaseHas('payroll_change_requests', ['id' => $changeId, 'status' => 'pending']);

        $decision = $this->withSession([
            'id_user' => 'test-supervisor',
            'hak_akses' => 'kepala',
            'kode_kantor' => '000000',
        ])->post("/payroll/approvals/{$changeId}/decision", ['decision' => 'approve']);

        $decision->assertRedirect('/payroll/approvals');
        $decision->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('payroll_salary_masters', ['employee_id' => 'TEST-0001']);
        $this->assertDatabaseHas('payroll_change_requests', ['id' => $changeId, 'status' => 'approved']);
    }

    public function test_preview_rejects_unknown_employee_without_creating_an_import(): void
    {
        Storage::fake('local');
        $this->seedPayrollDirectory(includeEmployee: false);

        $response = $this->withSession($this->adminSession())
            ->withHeader('X-Inertia', 'true')
            ->post('/payroll/import/preview', [
                'tahun' => 2026,
                'bulan' => 10,
                'file_xlsx' => $this->payrollFixture(),
            ]);

        $response->assertOk();
        $this->assertSame(0, $response->json('props.preview.row_count'));
        $this->assertSame(1, $response->json('props.preview.error_count'));
        $this->assertStringContainsString('ID Pegawai tidak ditemukan', json_encode($response->json('props.preview.errors')));
        $this->assertNull($response->json('props.preview.token'));
        $this->assertSame(0, DB::table('payroll_imports')->count());
        $this->assertSame(0, DB::table('payroll_entries')->count());
    }

    public function test_preview_rejects_employee_id_that_only_matches_database_collation(): void
    {
        Storage::fake('local');
        $this->seedPayrollDirectory(includeEmployee: false);
        DB::table('tb_pegawai')->insert([
            'id_peg' => 'test-0001',
            'nama' => 'SIMPEG TEST',
            'status_aktif' => '1',
        ]);
        DB::table('tb_jabatan')->insert([
            'id_peg' => 'test-0001',
            'jabatan' => 'Jabatan Uji',
            'unit_kerja' => '000000',
            'tmt_jabatan' => '2026-01-01',
            'status_jab' => 'Aktif',
        ]);

        $response = $this->withSession($this->adminSession())
            ->withHeader('X-Inertia', 'true')
            ->post('/payroll/import/preview', [
                'tahun' => 2026,
                'bulan' => 10,
                'file_xlsx' => $this->payrollFixture(),
            ]);

        $response->assertOk();
        $this->assertSame(0, $response->json('props.preview.row_count'));
        $this->assertSame(1, $response->json('props.preview.error_count'));
        $this->assertStringContainsString('ID Pegawai tidak ditemukan', json_encode($response->json('props.preview.errors')));
        $this->assertNull($response->json('props.preview.token'));
        $this->assertSame(0, DB::table('payroll_imports')->count());
        $this->assertSame(0, DB::table('payroll_entries')->count());
    }

    public function test_preview_rejects_valid_employee_id_with_different_account_holder_name(): void
    {
        Storage::fake('local');
        $this->seedPayrollDirectory();
        DB::table('tb_pegawai')->where('id_peg', 'TEST-0001')->update(['nama' => 'PEGAWAI YANG BERBEDA']);

        $preview = $this->previewPayroll($this->adminSession());

        $this->assertSame(0, $preview['row_count']);
        $this->assertSame(1, $preview['error_count']);
        $this->assertStringContainsString('Nama Nasabah tidak sesuai', json_encode($preview['errors']));
        $this->assertArrayNotHasKey('token', $preview);
        $this->assertSame(0, DB::table('payroll_imports')->count());
        $this->assertSame(0, DB::table('payroll_entries')->count());
    }

    public function test_preview_matches_account_holder_name_ignoring_case_punctuation_and_degree_suffix(): void
    {
        Storage::fake('local');
        $this->seedPayrollDirectory();
        DB::table('tb_pegawai')->where('id_peg', 'TEST-0001')->update(['nama' => 'simpeg test, S.Kom.']);

        $preview = $this->previewPayroll($this->adminSession());

        $this->assertSame(1, $preview['row_count']);
        $this->assertSame(0, $preview['error_count']);
        $this->assertNotEmpty($preview['token']);
    }

    public function test_preview_rejects_payroll_office_different_from_employee_active_office(): void
    {
        Storage::fake('local');
        $this->seedPayrollDirectory();
        DB::table('tb_kantor')->insert([
            'kode_kantor_detail' => '001000',
            'kode_cabang' => '001',
            'nama_kantor' => 'Kantor Cabang Uji',
            'level' => 'KC',
        ]);
        DB::table('tb_jabatan')->where('id_peg', 'TEST-0001')->update(['unit_kerja' => '001000']);

        $response = $this->withSession($this->adminSession())
            ->withHeader('X-Inertia', 'true')
            ->post('/payroll/import/preview', [
                'tahun' => 2026,
                'bulan' => 10,
                'file_xlsx' => $this->payrollFixture(),
            ]);

        $response->assertOk();
        $this->assertSame(0, $response->json('props.preview.row_count'));
        $this->assertSame(1, $response->json('props.preview.error_count'));
        $this->assertStringContainsString('Kode Kantor tidak sesuai', json_encode($response->json('props.preview.errors')));
        $this->assertNull($response->json('props.preview.token'));
        $this->assertSame(0, DB::table('payroll_imports')->count());
        $this->assertSame(0, DB::table('payroll_entries')->count());
    }

    public function test_preview_rejects_non_numeric_bank_office_code(): void
    {
        Storage::fake('local');
        $this->seedPayrollDirectory();

        $response = $this->withSession($this->adminSession())
            ->withHeader('X-Inertia', 'true')
            ->post('/payroll/import/preview', [
                'tahun' => 2026,
                'bulan' => 10,
                'file_xlsx' => $this->payrollFixtureWithBankOfficeCode('12A'),
            ]);

        $response->assertOk();
        $this->assertSame(0, $response->json('props.preview.row_count'));
        $this->assertSame(1, $response->json('props.preview.error_count'));
        $this->assertStringContainsString('Kode Kantor rekening harus berisi satu sampai tiga digit angka', json_encode($response->json('props.preview.errors')));
        $this->assertNull($response->json('props.preview.token'));
        $this->assertSame(0, DB::table('payroll_imports')->count());
        $this->assertSame(0, DB::table('payroll_entries')->count());
    }

    public function test_preview_rejects_bank_office_code_that_differs_from_account_prefix(): void
    {
        Storage::fake('local');
        $this->seedPayrollDirectory();

        $response = $this->withSession($this->adminSession())
            ->withHeader('X-Inertia', 'true')
            ->post('/payroll/import/preview', [
                'tahun' => 2026,
                'bulan' => 10,
                'file_xlsx' => $this->payrollFixtureWithBankOfficeCode('123'),
            ]);

        $response->assertOk();
        $this->assertSame(0, $response->json('props.preview.row_count'));
        $this->assertSame(1, $response->json('props.preview.error_count'));
        $this->assertStringContainsString('Kode Kantor rekening harus sama dengan tiga digit awal No Rekening', json_encode($response->json('props.preview.errors')));
        $this->assertNull($response->json('props.preview.token'));
        $this->assertSame(0, DB::table('payroll_imports')->count());
        $this->assertSame(0, DB::table('payroll_entries')->count());
    }

    public function test_non_admin_cannot_open_payroll_import(): void
    {
        $response = $this->withSession([
            'id_user' => 'test-user',
            'hak_akses' => 'user',
        ])->get('/payroll/import');

        $response->assertForbidden();
    }

    public function test_get_preview_url_redirects_to_import_form_with_guidance(): void
    {
        $response = $this->withSession($this->adminSession())->get('/payroll/import/preview');

        $response->assertRedirect('/payroll/import');
        $response->assertSessionHas('error', 'Preview dibuat setelah file XLSX diunggah. Pilih file, lalu tekan Periksa dan tampilkan preview.');
    }

    public function test_get_preview_url_redirects_view_only_users_to_payroll_page(): void
    {
        $response = $this->withSession([
            'id_user' => 'test-viewer',
            'hak_akses' => 'superadmin',
        ])->get('/payroll/import/preview');

        $response->assertRedirect('/payroll');
        $response->assertSessionHas('error', 'Halaman preview hanya tersedia setelah file XLSX dipilih. Hak akses Anda hanya mencakup melihat data payroll.');
    }

    public function test_reference_corrections_are_optional_when_importing_payroll(): void
    {
        Storage::fake('local');
        $this->seedPayrollDirectory();
        $this->partialMock(\App\Services\PayrollMasterValidationService::class, function ($mock): void {
            $mock->shouldReceive('warningDetails')->andReturn([[
                'field' => 'tunj_ops',
                'editable' => true,
                'label' => 'Tunjangan operasional',
                'message' => 'Nominal berbeda dari referensi master.',
                'current_value' => '0',
                'suggested_value' => '1530000',
            ]]);
        });
        $session = $this->adminSession();
        $preview = $this->previewPayroll($session);

        $this->assertSame(0, $preview['error_count']);
        $this->assertGreaterThan(0, $preview['warning_count']);
        $this->assertNotEmpty($preview['warning_fixes']);

        $this->withSession($session)->post('/payroll/import', [
            'preview_token' => $preview['token'],
            'file_xlsx' => $this->payrollConfirmationFile(),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('payroll_entries', [
            'employee_id' => 'TEST-0001',
            'gaji_pokok' => '1200000.00',
            'tunj_ops' => '0.00',
            'tunj_kinerja' => '0.00',
        ]);
    }

    private function previewPayroll(array $session, int $baseSalary = 1200000): array
    {
        $response = $this->withSession($session)
            ->withHeader('X-Inertia', 'true')
            ->post('/payroll/import/preview', [
                'tahun' => 2026,
                'bulan' => 10,
                'file_xlsx' => $this->payrollFixtureWithBankOfficeCode('001', $baseSalary),
            ]);

        $response->assertOk();

        return $response->json('props.preview');
    }

    private function payrollFixture(): UploadedFile
    {
        return $this->payrollFixtureWithBankOfficeCode('001');
    }

    private function payrollFixtureWithBankOfficeCode(string $bankOfficeCode, int $baseSalary = 1200000): UploadedFile
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'payroll-test-');
        $this->assertIsString($temporaryPath);
        $this->assertTrue(copy(resource_path('templates/payroll/Template_Import_Payroll.xlsx'), $temporaryPath));

        $archive = new ZipArchive;
        $this->assertSame(true, $archive->open($temporaryPath) === true);
        $worksheetXml = $archive->getFromName('xl/worksheets/sheet1.xml');
        $this->assertIsString($worksheetXml);

        $document = new DOMDocument;
        $this->assertTrue($document->loadXML($worksheetXml, LIBXML_NONET));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        $earnings = [
            'gaji_pokok' => $baseSalary,
            'tunj_suami_istri' => 0,
            'tunj_anak' => 0,
            'tunj_jabatan' => 0,
            'tunj_ops' => 0,
            'tunj_kinerja' => 0,
            'tunj_fungsional' => 0,
            'tunj_masa_kerja' => 0,
            'honor_kontrak' => 0,
            'thl' => 0,
            'tunj_pajak' => 0,
            'uang_makan_kontrak' => 0,
            'golongan_pegawai' => 0,
        ];
        $deductions = [
            'bpjs_kesehatan' => 0,
            'bpjs_tenaga_kerja' => 0,
            'absensi' => 0,
            'angsuran_kredit' => 0,
            'keris' => 0,
        ];
        $gross = array_sum($earnings);
        $totalDeductions = array_sum($deductions);
        $net = $gross - $totalDeductions;
        $values = [
            'A' => '1', 'B' => '000000', 'C' => 'TEST-0001', 'D' => $bankOfficeCode,
            'E' => '00123456789', 'F' => 'SIMPEG TEST', 'G' => 'Jabatan Uji', 'H' => '000000',
            'I' => 'Tetap', 'J' => '0', 'K' => '0', 'L' => '0', 'M' => '0',
            'N' => (string) $earnings['gaji_pokok'], 'O' => (string) $earnings['tunj_suami_istri'],
            'P' => (string) $earnings['tunj_anak'], 'Q' => (string) $earnings['tunj_jabatan'],
            'R' => (string) $earnings['tunj_ops'], 'S' => (string) $earnings['tunj_kinerja'],
            'T' => (string) $earnings['tunj_masa_kerja'], 'U' => (string) $earnings['tunj_fungsional'],
            'V' => (string) $earnings['honor_kontrak'], 'W' => (string) $earnings['thl'],
            'X' => (string) $earnings['tunj_pajak'], 'Y' => (string) $earnings['uang_makan_kontrak'],
            'Z' => (string) $gross, 'AA' => (string) $deductions['bpjs_kesehatan'],
            'AB' => (string) $deductions['bpjs_tenaga_kerja'], 'AC' => (string) $deductions['absensi'],
            'AD' => (string) $deductions['angsuran_kredit'], 'AE' => (string) $deductions['keris'],
            'AF' => (string) $totalDeductions, 'AG' => (string) $net, 'AH' => '', 'AI' => '',
            'AJ' => '15-10-2026',
        ];
        foreach ($values as $column => $value) {
            $reference = $column.'3';
            $cell = $xpath->query('//x:c[@r="'.$reference.'"]')->item(0);
            $this->assertInstanceOf(\DOMElement::class, $cell, "Template harus memiliki sel {$reference}.");
            while ($cell->firstChild !== null) {
                $cell->removeChild($cell->firstChild);
            }

            if (in_array($column, ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'AH', 'AI', 'AJ'], true)) {
                $cell->setAttribute('t', 'inlineStr');
                $inlineString = $document->createElementNS('http://schemas.openxmlformats.org/spreadsheetml/2006/main', 'x:is');
                $text = $document->createElementNS('http://schemas.openxmlformats.org/spreadsheetml/2006/main', 'x:t');
                $text->appendChild($document->createTextNode($value));
                $inlineString->appendChild($text);
                $cell->appendChild($inlineString);
            } else {
                $cell->removeAttribute('t');
                $cell->appendChild($document->createElementNS('http://schemas.openxmlformats.org/spreadsheetml/2006/main', 'x:v', $value));
            }
        }

        $updatedXml = $document->saveXML();
        $this->assertIsString($updatedXml);
        $this->assertTrue($archive->addFromString('xl/worksheets/sheet1.xml', $updatedXml, ZipArchive::FL_OVERWRITE));
        $this->assertTrue($archive->close());
        $contents = file_get_contents($temporaryPath);
        @unlink($temporaryPath);
        $this->assertIsString($contents);
        $this->lastPayrollFixtureContents = $contents;

        return UploadedFile::fake()->createWithContent('payroll_synthetic.xlsx', $contents);
    }

    private function payrollConfirmationFile(): UploadedFile
    {
        $this->assertNotSame('', $this->lastPayrollFixtureContents);

        return UploadedFile::fake()->createWithContent('payroll_synthetic.xlsx', $this->lastPayrollFixtureContents);
    }

    private function workbookSheetNames(string $path, int $expectedWorksheetRelationshipCount = 1): array
    {
        $archive = new ZipArchive;
        $this->assertSame(true, $archive->open($path) === true, 'File harus berupa arsip XLSX yang valid.');
        try {
            $xml = $archive->getFromName('xl/workbook.xml');
            $this->assertIsString($xml, 'Workbook harus memiliki metadata tab.');

            $document = new DOMDocument;
            $this->assertTrue($document->loadXML($xml, LIBXML_NONET));
            $names = [];
            foreach ($document->getElementsByTagNameNS('http://schemas.openxmlformats.org/spreadsheetml/2006/main', 'sheet') as $sheet) {
                $names[] = $sheet->getAttribute('name');
            }

            $relationshipsXml = $archive->getFromName('xl/_rels/workbook.xml.rels');
            $this->assertIsString($relationshipsXml, 'Workbook harus memiliki relasi tab.');
            $relationships = new DOMDocument;
            $this->assertTrue($relationships->loadXML($relationshipsXml, LIBXML_NONET));
            $worksheetRelationshipCount = 0;
            foreach ($relationships->getElementsByTagNameNS('http://schemas.openxmlformats.org/package/2006/relationships', 'Relationship') as $relationship) {
                if (str_ends_with($relationship->getAttribute('Type'), '/worksheet')) {
                    $worksheetRelationshipCount++;
                }
            }
            $this->assertSame($expectedWorksheetRelationshipCount, $worksheetRelationshipCount, 'Workbook memiliki jumlah relasi tab yang tidak sesuai.');

            return $names;
        } finally {
            $archive->close();
        }
    }

    private function adminSession(): array
    {
        return [
            'id_user' => 'test-admin',
            'hak_akses' => 'admin',
        ];
    }

    private function seedPayrollDirectory(bool $includeEmployee = true): void
    {
        DB::table('tb_kantor')->insert([
            'kode_kantor_detail' => '000000',
            'kode_cabang' => '000',
            'nama_kantor' => 'Kantor Uji Sintetis',
            'level' => 'KP',
        ]);
        DB::table('tb_user')->insert([
            'id_user' => 'test-admin',
            'nama_user' => 'SIMPEG ADMIN',
            'id_pegawai' => null,
            'hak_akses' => 'admin',
            'status_aktif' => 'Y',
        ]);

        if ($includeEmployee) {
            DB::table('tb_pegawai')->insert([
                'id_peg' => 'TEST-0001',
                'nama' => 'SIMPEG TEST',
                'nik' => '1234567890123456',
                'status_kepeg' => 'Tetap',
                'status_aktif' => '1',
                'tmt_kerja' => '2020-01-01',
            ]);
            DB::table('tb_jabatan')->insert([
                'id_peg' => 'TEST-0001',
                'jabatan' => 'Jabatan Uji',
                'unit_kerja' => '000000',
                'tmt_jabatan' => '2026-01-01',
                'status_jab' => 'Aktif',
            ]);
        }
    }

    private function seedSalaryMaster(): void
    {
        DB::table('payroll_salary_masters')->insert([
            'employee_id' => 'TEST-0001',
            'office_code' => '000000',
            'bank_office_code' => '001',
            'no_rekening' => '00123456789',
            'nama_nasabah' => 'SIMPEG TEST',
            'tgl_gajian' => '2026-10-15',
            'gaji_pokok' => '1200000.00',
            'total' => '1200000.00',
            'created_by' => 'test-admin',
            'updated_by' => 'test-admin',
        ]);
    }

    private function createSchema(): void
    {
        Schema::create('tb_config', function (Blueprint $table): void {
            $table->string('id_app')->primary();
            $table->string('nama_app')->nullable();
            $table->string('alias_app')->nullable();
            $table->string('desc_app')->nullable();
            $table->string('logo')->nullable();
        });

        Schema::create('tb_kantor', function (Blueprint $table): void {
            $table->string('kode_kantor_detail')->primary();
            $table->string('kode_cabang')->nullable();
            $table->string('nama_kantor')->nullable();
            $table->string('level')->nullable();
        });

        Schema::create('tb_pegawai', function (Blueprint $table): void {
            $table->string('id_peg')->collation('NOCASE')->primary();
            $table->string('nama')->nullable();
            $table->string('nik')->nullable();
            $table->string('status_kepeg')->nullable();
            $table->string('status_aktif')->nullable();
            $table->date('tmt_kerja')->nullable();
        });

        Schema::create('tb_jabatan', function (Blueprint $table): void {
            $table->id('id_jab');
            $table->string('id_peg');
            $table->string('jabatan')->nullable();
            $table->string('unit_kerja')->nullable();
            $table->date('tmt_jabatan')->nullable();
            $table->string('status_jab')->nullable();
        });

        Schema::create('tb_master_jabatan', function (Blueprint $table): void {
            $table->id();
            $table->string('nama_jabatan')->nullable();
            $table->string('nama_unit_kerja')->nullable();
        });

        foreach (['tb_suamiistri', 'tb_anak'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table): void {
                $table->id();
                $table->string('id_peg');
            });
        }

        Schema::create('tb_user', function (Blueprint $table): void {
            $table->string('id_user')->primary();
            $table->string('nama_user')->nullable();
            $table->string('id_pegawai')->nullable();
            $table->string('hak_akses')->nullable();
            $table->string('status_aktif')->nullable();
        });

        Schema::create('payroll_imports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedSmallInteger('tahun');
            $table->unsignedTinyInteger('bulan');
            $table->string('source_filename');
            $table->string('source_sha256', 64);
            $table->unsignedInteger('source_row_count')->default(0);
            $table->unsignedInteger('source_summary_count')->default(0);
            $table->boolean('is_current')->default(false);
            $table->string('imported_by')->nullable();
            $table->timestamps();
        });

        Schema::create('payroll_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('payroll_import_id');
            $table->string('office_code', 20);
            $table->string('employee_id', 12);
            $table->unsignedInteger('source_row_number');
            $table->string('bank_office_code', 20)->nullable();
            $table->string('no_rekening', 64)->nullable();
            $table->string('nama_nasabah', 150)->nullable();
            $table->string('rekening_tabungan', 64)->nullable();
            $table->string('no_hp_keris', 32)->nullable();
            $table->date('tgl_gajian')->nullable();
            foreach (self::ENTRY_FIELDS as $field) {
                $table->decimal($field, 18, 2)->default(0);
            }
            $table->timestamps();
        });

        Schema::create('payroll_office_summaries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('payroll_import_id');
            $table->string('office_code', 20);
            $table->string('source_label', 100)->nullable();
            $table->unsignedInteger('employee_count')->default(0);
            foreach (self::SUMMARY_FIELDS as $field) {
                $table->decimal($field, 18, 2)->default(0);
            }
            $table->timestamps();
        });

        Schema::create('payroll_salary_masters', function (Blueprint $table): void {
            $table->id();
            $table->string('employee_id', 12)->unique();
            $table->string('office_code', 20);
            $table->string('bank_office_code', 20)->nullable();
            $table->string('no_rekening', 64)->nullable();
            $table->string('nama_nasabah', 150)->nullable();
            $table->string('rekening_tabungan', 64)->nullable();
            $table->string('no_hp_keris', 32)->nullable();
            $table->date('tgl_gajian')->nullable();
            foreach (self::ENTRY_FIELDS as $field) {
                $table->decimal($field, 18, 2)->default(0);
            }
            $table->unsignedBigInteger('source_import_id')->nullable();
            $table->string('created_by', 64)->nullable();
            $table->string('updated_by', 64)->nullable();
            $table->timestamps();
        });

        Schema::create('payroll_change_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('change_type', 20);
            $table->unsignedSmallInteger('tahun')->nullable();
            $table->unsignedTinyInteger('bulan')->nullable();
            $table->string('source_filename', 255)->nullable();
            $table->char('source_sha256', 64)->nullable();
            $table->string('requested_by', 64);
            $table->json('office_codes');
            $table->json('summary_data')->nullable();
            $table->string('status', 20)->default('pending');
            $table->text('decision_reason')->nullable();
            $table->string('decided_by', 64)->nullable();
            $table->timestamp('submitted_at');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });

        Schema::create('payroll_change_request_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payroll_change_request_id')->constrained('payroll_change_requests')->cascadeOnDelete();
            $table->string('employee_id', 12);
            $table->string('office_code', 20);
            $table->unsignedInteger('source_row_number')->nullable();
            $table->json('old_data')->nullable();
            $table->json('new_data');
            $table->timestamps();
            $table->unique(['payroll_change_request_id', 'employee_id']);
        });

        Schema::create('payroll_history_cleanup_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('payroll_import_id')->nullable();
            $table->unsignedSmallInteger('tahun');
            $table->unsignedTinyInteger('bulan');
            $table->string('source_filename')->nullable();
            $table->string('source_sha256', 64)->nullable();
            $table->string('deleted_by')->nullable();
            $table->string('reason');
            $table->timestamp('deleted_at');
            $table->timestamps();
        });
    }
}
