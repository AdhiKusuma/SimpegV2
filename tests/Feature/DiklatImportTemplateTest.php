<?php

namespace Tests\Feature;

use App\Http\Controllers\DiklatController;
use App\Models\Legacy\TbDiklat;
use App\Services\DiklatImportTemplateService;
use App\Services\XlsxExportService;
use DOMDocument;
use DOMXPath;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Shuchkin\SimpleXLSX;
use Tests\TestCase;
use ZipArchive;

class DiklatImportTemplateTest extends TestCase
{
    private const HEADERS = ['ID Pegawai (ID/NIK)', 'Nama Diklat', 'Penyelenggara', 'Tempat', 'Biaya (Rp)', 'Angkatan (opsional)', 'Tahun (tahun)', 'Tgl Awal Diklat (dd-mm-yyyy)'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        Schema::create('tb_pegawai', function (Blueprint $table): void {
            $table->string('id_peg')->primary();
            $table->string('nik')->nullable();
        });
        Schema::create('tb_biaya_pendidikan', function (Blueprint $table): void {
            $table->increments('biaya_id');
            $table->string('pengembangan_sdm');
            $table->string('pihak_pelaksana')->nullable();
            $table->date('tgl_pengembangan_sdm')->nullable();
            $table->integer('jumlah_sdm');
            $table->integer('total_biaya');
        });
        Schema::create('tb_diklat', function (Blueprint $table): void {
            $table->increments('id_diklat');
            $table->string('id_peg');
            $table->integer('diklat_id')->nullable();
            foreach (['diklat', 'penyelenggara', 'tempat', 'angkatan', 'tahun', 'created_by', 'updated_by'] as $column) {
                $table->string($column)->nullable();
            }
            $table->integer('biaya')->nullable();
            $table->integer('biaya_per_peserta')->nullable();
            $table->date('date_reg')->nullable();
            $table->dateTime('updated_at')->nullable();
        });
        DB::table('tb_pegawai')->insert(['id_peg' => 'TEST-001', 'nik' => '0012345678901234']);
        DB::table('tb_biaya_pendidikan')->insert([
            ['biaya_id' => 1, 'pengembangan_sdm' => 'Pelatihan Sama', 'pihak_pelaksana' => 'Pihak A', 'tgl_pengembangan_sdm' => '2026-01-01', 'jumlah_sdm' => 2, 'total_biaya' => 2000],
            ['biaya_id' => 2, 'pengembangan_sdm' => 'Pelatihan Sama', 'pihak_pelaksana' => 'Pihak B', 'tgl_pengembangan_sdm' => '2026-02-01', 'jumlah_sdm' => 2, 'total_biaya' => 1000],
        ]);
    }

    private function xml(string $content, string $entry): DOMXPath
    {
        $path = tempnam(sys_get_temp_dir(), 'diklat-test-');
        file_put_contents($path, $content);
        $zip = new ZipArchive;
        try {
            $this->assertTrue($zip->open($path));
            $doc = new DOMDocument;
            $this->assertTrue($doc->loadXML($zip->getFromName($entry)));
            $xpath = new DOMXPath($doc);
            $xpath->registerNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

            return $xpath;
        } finally {
            $zip->close();
            unlink($path);
        }
    }

    public function test_template_has_unique_master_dropdown_and_formulas_through_row_1000(): void
    {
        $masters = [];
        foreach ([1, 2] as $id) {
            $masters[] = ['value' => (string) $id, 'label' => 'Pelatihan Sama', 'date_reg' => '2026-0'.$id.'-01', 'tahun' => '2026', 'target_peserta' => 2, 'penyelenggara' => $id === 1 ? '' : 'Pihak B', 'batas_per_peserta' => $id === 1 ? 0 : 500];
        }
        $content = app(DiklatImportTemplateService::class)->make(['TEST-001'], $masters);
        $xlsx = SimpleXLSX::parseData($content);
        $this->assertSame(self::HEADERS, $xlsx->rows()[0]);
        $this->assertCount(1000, $xlsx->rows());
        $this->assertSame(['Template Diklat', 'Contoh Pengisian', 'Daftar Pilihan', 'Master Diklat'], $xlsx->sheetNames());
        $this->assertStringContainsString('[DIKLAT:1]', $xlsx->rows(3)[1][0]);
        $this->assertStringContainsString('[DIKLAT:2]', $xlsx->rows(3)[2][0]);
        $this->assertSame('', $xlsx->rows(3)[1][1]);
        $this->assertEquals(0, $xlsx->rows(3)[1][2]);
        $this->assertSame('Pihak B', $xlsx->rows(3)[2][1]);
        $sheet = $this->xml($content, 'xl/worksheets/sheet1.xml');
        $this->assertSame('=List_nama_diklat', $sheet->evaluate('string(//m:dataValidation[@sqref="B2:B1000"]/m:formula1)'));
        foreach (['C2', 'E500', 'G500', 'H1000'] as $ref) {
            $formula = $sheet->evaluate('string(//m:c[@r="'.$ref.'"]/m:f)');
            $this->assertStringContainsString('VLOOKUP($B'.substr($ref, 1), $formula);
            $this->assertStringContainsString("'Master Diklat'!\$A\$2:\$E\$3", $formula);
        }
        $this->assertEquals(0, $sheet->evaluate('count(//m:c[@r="D2" or @r="F2"]/m:f)'));
        $book = $this->xml($content, 'xl/workbook.xml');
        $this->assertSame('auto', $book->evaluate('string(//m:calcPr/@calcMode)'));
    }

    private function importRow(array $row): void
    {
        $request = Request::create('/diklat/import', 'POST');
        $request->setLaravelSession(app('session')->driver());
        $request->session()->put(['hak_akses' => 'admin', 'id_user' => 'test-admin']);
        $content = app(XlsxExportService::class)->make([self::HEADERS, $row]);
        $request->files->set('file_xlsx', UploadedFile::fake()->createWithContent('training.xlsx', $content));
        $response = app(DiklatController::class)->importXlsx($request);
        $this->assertStringEndsWith('/diklat', $response->getTargetUrl());
    }

    public function test_dropdown_selection_imports_correct_master_even_without_excel_formula_cache(): void
    {
        $row = ['TEST-001', '[DIKLAT:2] Pelatihan Sama | 01-02-2026 | Pihak B', '', 'Semarang', '', 'II', '', ''];
        $this->importRow($row);
        $this->assertDatabaseHas('tb_diklat', ['id_peg' => 'TEST-001', 'diklat_id' => 2, 'diklat' => 'Pelatihan Sama', 'penyelenggara' => 'Pihak B', 'biaya' => 500, 'biaya_per_peserta' => 500, 'tahun' => '2026', 'tempat' => 'Semarang']);
        $this->assertSame('2026-02-01', TbDiklat::query()->first()->date_reg->toDateString());
        $this->importRow($row);
        $this->assertSame(1, DB::table('tb_diklat')->count());
        $this->assertEquals(500, DB::table('tb_diklat')->value('biaya_per_peserta'));
    }

    public function test_selected_master_still_enforces_budget_and_quota(): void
    {
        $this->importRow(['TEST-001', '[DIKLAT:2] Pelatihan Sama', '', '', '501', '', '', '']);
        $this->assertSame(0, DB::table('tb_diklat')->count());
        DB::table('tb_biaya_pendidikan')->where('biaya_id', 2)->update(['jumlah_sdm' => 0]);
        $this->importRow(['TEST-001', '[DIKLAT:2] Pelatihan Sama', '', '', '', '', '', '']);
        $this->assertSame(0, DB::table('tb_diklat')->count());
    }

    public function test_legacy_manual_template_and_zero_cost_remain_supported(): void
    {
        $this->importRow(['TEST-001', 'Pelatihan Lama', 'Pihak Lama', 'Solo', '0', '', '2025', '01-01-2025']);
        $this->assertDatabaseHas('tb_diklat', ['diklat' => 'Pelatihan Lama', 'diklat_id' => null, 'biaya' => 0, 'tahun' => '2025']);
        $this->importRow(['TEST-001', '[DIKLAT:999] Tidak ada', '', '', '', '', '', '']);
        $this->assertSame(1, DB::table('tb_diklat')->count());
    }

    public function test_other_templates_keep_their_existing_structure_and_literal_text(): void
    {
        $content = app(XlsxExportService::class)->makeTemplate(['Nama', 'Status'], 'Template', [['=1+1', 'Aktif']], ['status' => ['values' => ['Aktif', 'Non']]], [['column' => 'B', 'list' => 'status']]);
        $xlsx = SimpleXLSX::parseData($content);
        $this->assertSame(['Template', 'Contoh Pengisian', 'Daftar Pilihan'], $xlsx->sheetNames());
        $this->assertCount(1, $xlsx->rows());
        $this->assertSame('=1+1', $xlsx->rows(1)[1][0]);
    }
}
