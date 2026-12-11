<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Shuchkin\SimpleXLSX;
use Tests\TestCase;

class AdditionalListFiltersTest extends TestCase
{
    private array $admin = ['id_user' => 'admin-demo', 'hak_akses' => 'admin'];

    public static function filterPages(): array
    {
        return [
            ['/keluarga/anak', 'hubungan', 'items'],
            ['/keluarga/suami-istri', 'pendidikan_keluarga', 'items'],
            ['/keluarga/orang-tua', 'pekerjaan_keluarga', 'items'],
            ['/pengangkatan', 'jenis_pengangkatan', 'items'],
            ['/bahasa', 'kantor', 'items'],
            ['/latihan-jabatan', 'pelatih', 'items'],
            ['/dp3', 'filter_status_kepeg', 'items'],
            ['/pangkat', 'kantor', 'items'],
            ['/penghargaan', 'pemberi', 'items'],
            ['/penugasan', 'tujuan', 'items'],
            ['/seminar', 'penyelenggara', 'items'],
            ['/cuti', 'filter_jabatan', 'items'],
            ['/pendidikan', 'status_pendidikan', 'items'],
            ['/sertifikasi', 'penyelenggara', 'items'],
            ['/diklat', 'angkatan', 'items'],
            ['/jabatan', 'divisi', 'items'],
            ['/kantor', 'status_kantor', 'offices'],
            ['/users', 'status_akun', 'users'],
            ['/laporan/nominatif', 'jenjang', 'items'],
        ];
    }

    #[DataProvider('filterPages')]
    public function test_new_filter_changes_results_and_is_returned_to_ui(string $path, string $field, string $paginator): void
    {
        $this->withSession($this->admin)->get($path.'?'.http_build_query([$field => '__no_match__']))
            ->assertOk()->assertInertia(fn ($page) => $page
            ->where($paginator.'.total', 0)
            ->where('additionalFilters', fn ($fields) => collect($fields)->contains(fn ($item) => $item['name'] === $field && $item['value'] === '__no_match__')));
    }

    public static function exports(): array
    {
        return array_map(fn ($path) => [$path], ['/keluarga/anak/export', '/keluarga/suami-istri/export', '/keluarga/orang-tua/export', '/pendidikan/export', '/sertifikasi/export', '/diklat/export', '/jabatan/export']);
    }

    #[DataProvider('exports')]
    public function test_export_applies_employee_status_filter(string $path): void
    {
        $response = $this->withSession($this->admin)->get($path.'?filter_status_kepeg=__no_match__');
        $response->assertOk();
        $workbook = SimpleXLSX::parseData($response->streamedContent());
        $this->assertNotFalse($workbook);
        $this->assertCount(1, $workbook->rows(), 'Export should contain only its header when no employees match.');
    }

    public function test_nominative_detail_has_employee_detail_layout_and_respects_report_filters(): void
    {
        $employee = DB::table('tb_pegawai')->where('status_aktif', 1)->orderBy('id_peg')->first(['id_peg']);
        $this->assertNotNull($employee);
        $query = http_build_query(['search' => $employee->id_peg]);
        $detailResponse = $this->withSession($this->admin)->get('/laporan/nominatif/export/detail?'.$query)->assertOk();
        $detail = SimpleXLSX::parseData($detailResponse->streamedContent());
        $this->assertNotFalse($detail);
        $this->assertSame(['Detail Pegawai'], $detail->sheetNames());
        $detailRows = $detail->rows();
        $this->assertCount(28, $detailRows[0]);
        $this->assertGreaterThan(1, count($detailRows));
        $ordinaryResponse = $this->withSession($this->admin)->get('/pegawai/export/detail?'.$query)->assertOk();
        $ordinary = SimpleXLSX::parseData($ordinaryResponse->streamedContent());
        $this->assertNotFalse($ordinary);
        $this->assertSame($ordinary->rows()[0], $detailRows[0]);
        $reportResponse = $this->withSession($this->admin)->get('/laporan/nominatif/export?'.$query)->assertOk();
        $report = SimpleXLSX::parseData($reportResponse->streamedContent());
        $this->assertNotFalse($report);
        $reportIds = array_column(array_slice($report->rows(), 1), 2);
        $detailIds = array_column(array_slice($detailRows, 1), 1);
        sort($reportIds);
        sort($detailIds);
        $this->assertSame($reportIds, $detailIds);

        foreach (['jenjang', 'jenis_kelamin', 'kantor', 'jabatan', 'status_kepeg'] as $filter) {
            $response = $this->withSession($this->admin)->get('/laporan/nominatif/export/detail?'.$filter.'=__no_match__')->assertOk();
            $workbook = SimpleXLSX::parseData($response->streamedContent());
            $this->assertNotFalse($workbook);
            $this->assertCount(1, $workbook->rows());
        }
    }

    public function test_nominative_detail_requires_report_access(): void
    {
        $this->withSession(['id_user' => 'user-demo', 'hak_akses' => 'user'])
            ->get('/laporan/nominatif/export/detail')->assertForbidden();
    }

    public function test_invalid_date_range_is_rejected(): void
    {
        $this->withSession($this->admin)->get('/cuti?tanggal_dari=2026-12-31&tanggal_sampai=2026-01-01')
            ->assertSessionHasErrors('tanggal_sampai');
    }

    public function test_office_choices_remain_in_branch_scope(): void
    {
        $this->withSession(['id_user' => 'filter-kepala', 'hak_akses' => 'kepala', 'kode_kantor' => '001000'])
            ->get('/bahasa')->assertOk()->assertInertia(fn ($page) => $page
            ->where('additionalFilters', fn ($fields) => collect($fields)->firstWhere('name', 'kantor') !== null
                && collect(collect($fields)->firstWhere('name', 'kantor')['options'])->every(fn ($option) => $option['value'] === '001000')));
    }

    public function test_family_combined_filters_match_database(): void
    {
        $sample = DB::table('tb_anak')->whereNotNull('pendidikan')->whereNotNull('status_hub')->first();
        if (! $sample) {
            $this->markTestSkipped('No family sample available.');
        }
        $expected = DB::table('tb_anak')->where('status_hub', $sample->status_hub)->where('pendidikan', $sample->pendidikan)->count();
        $this->withSession($this->admin)->get('/keluarga/anak?'.http_build_query(['hubungan' => $sample->status_hub, 'pendidikan_keluarga' => $sample->pendidikan]))
            ->assertOk()->assertInertia(fn ($page) => $page->where('items.total', $expected));
    }

    public function test_master_reference_search_boxes_filter_the_lists(): void
    {
        foreach (['/golongan', '/eselon'] as $path) {
            $this->withSession($this->admin)->get($path.'?filter_search=__no_match__')->assertOk()
                ->assertInertia(fn ($page) => $page->has('additionalFilters', 1)->has('items', 0));
        }
    }

    public function test_notification_filter_only_reads_current_users_data(): void
    {
        DB::beginTransaction();
        try {
            $this->withSession($this->admin)->get('/notifikasi?filter_search=__no_match__')->assertOk()
                ->assertInertia(fn ($page) => $page->where('notifications.total', 0)->has('additionalFilters', 3));
        } finally {
            DB::rollBack();
        }
    }

    public function test_approval_page_exposes_filters_and_applies_request_type(): void
    {
        $this->withSession($this->admin)->get('/payroll/approvals?jenis_pengajuan=__no_match__')
            ->assertOk()->assertInertia(fn ($page) => $page
                ->where('approvals.total', 0)->has('additionalFilters', 6));
    }
}
