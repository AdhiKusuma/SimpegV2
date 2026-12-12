<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Http\UploadedFile;
use Shuchkin\SimpleXLSX;
use Tests\TestCase;

class EmployeeImportExportTest extends TestCase
{
    private array $admin = ['id_user' => 'admin-demo', 'hak_akses' => 'admin'];

    public function test_employee_import_export_uses_the_exact_import_template_contract(): void
    {
        $employeeId = DB::table('tb_pegawai')->where('status_aktif', 1)->value('id_peg');
        if ($employeeId === null) {
            $this->markTestSkipped('Tidak ada pegawai aktif untuk menguji export format import.');
        }

        $response = $this->withSession($this->admin)->get('/pegawai/export/import?'.http_build_query([
            'search' => $employeeId,
        ]));

        $response->assertOk();
        $content = $response->streamedContent();
        $workbook = SimpleXLSX::parseData($content);
        $this->assertNotFalse($workbook);
        $this->assertSame(['Template Import Pegawai', 'Contoh Pengisian', 'Daftar Pilihan'], $workbook->sheetNames());

        $rows = $workbook->rows();
        $this->assertSame([
            'ID Pegawai (Wajib)', 'NIK', 'Nama Lengkap', 'Tempat Lahir', 'Tgl Lahir (DD-MM-YY)',
            'Agama', 'Jenis Kelamin', 'Gol Darah', 'Status Nikah', 'Status Kepegawaian', 'Alamat',
            'No Telp', 'Email', 'TMT Kerja (DD-MM-YY)', 'Tgl Pensiun (DD-MM-YY - Opsional)',
            'No BPJS TK', 'No BPJS Kes',
        ], $rows[0]);
        $this->assertCount(17, $rows[1]);
        $this->assertSame((string) $employeeId, (string) $rows[1][0]);

        $preview = $this->withSession($this->admin)->post('/pegawai/import/preview', [
            'file_xlsx' => UploadedFile::fake()->createWithContent('Export_Import_Pegawai.xlsx', $content),
        ]);

        $preview->assertOk()
            ->assertJsonPath('columns.0', 'ID Pegawai (Wajib)')
            ->assertJsonPath('total', 1);
    }
}
