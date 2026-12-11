<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FilteringTest extends TestCase
{
    public static function searchablePages(): array
    {
        return array_map(fn ($path) => [$path], [
            '/pegawai', '/mutasi', '/jabatan', '/pendidikan', '/diklat',
            '/sertifikasi', '/pelanggaran', '/penugasan', '/seminar',
            '/cuti', '/bahasa', '/pangkat', '/penghargaan', '/dp3',
            '/latihan-jabatan', '/pengangkatan', '/users', '/kantor',
            '/laporan/nominatif',
        ]);
    }

    #[DataProvider('searchablePages')]
    public function test_search_does_not_crash_and_keeps_search_value(string $path): void
    {
        $this->withSession(['id_user' => 'admin-demo', 'hak_akses' => 'admin'])
            ->get($path.'?search=__filter_regression_no_match__')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('filters.search', '__filter_regression_no_match__'));
    }

    public function test_certification_year_excludes_missing_dates(): void
    {
        $year = '2026';
        $this->withSession(['id_user' => 'admin-demo', 'hak_akses' => 'admin'])
            ->get('/sertifikasi?tahun='.$year.'&per_page=50')
            ->assertOk()
            ->assertInertia(function ($page) use ($year): void {
                $page->where('filters.tahun', $year)
                    ->where('items.total', DB::table('tb_sertifikasi as s')
                        ->join('tb_pegawai as p', 'p.id_peg', '=', 's.id_peg')
                        ->leftJoin('tb_jabatan as j', function ($join): void {
                            $join->on('p.id_peg', '=', 'j.id_peg')->where('j.status_jab', 'Aktif');
                        })
                        ->leftJoin('tb_kantor as k', 'j.unit_kerja', '=', 'k.kode_kantor_detail')
                        ->whereYear('s.tgl_sertifikat', $year)->count());
            });
    }

    public function test_nonactive_rank_filter_does_not_crash(): void
    {
        $this->withSession(['id_user' => 'admin-demo', 'hak_akses' => 'admin'])
            ->get('/pangkat?status=nonaktif')->assertOk();
    }

    public static function summaryPages(): array
    {
        return array_map(fn ($path) => [$path], [
            '/laporan/nominatif', '/pendidikan', '/sertifikasi', '/biaya-pendidikan',
            '/keluarga/anak', '/keluarga/suami-istri', '/keluarga/orang-tua',
        ]);
    }

    #[DataProvider('summaryPages')]
    public function test_list_summaries_respect_an_empty_filtered_result(string $path): void
    {
        $this->withSession(['id_user' => 'admin-demo', 'hak_akses' => 'admin'])
            ->get($path.'?search=__summary_no_matching_record_7d341__')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('summaryCards', 3)
                ->where('summaryCards.0.value', 0)
                ->where('summaryCards.1.value', 0)
                ->where('summaryCards.2.value', 0));
    }

    public function test_employee_divisions_and_positions_can_be_selected_without_an_office(): void
    {
        $session = ['id_user' => 'admin-demo', 'hak_akses' => 'admin'];
        $options = $this->withSession($session)->getJson('/pegawai/filter-options?kantor=&tab=active');
        $options->assertOk()->assertJsonStructure(['divisions', 'positions']);
        $this->assertNotEmpty($options->json('divisions'));
        $division = collect($options->json('divisions'))->first(fn ($option) => str_starts_with($option['value'], 'division:'));
        $this->assertNotNull($division);
        $query = http_build_query(['kantor' => '', 'divisi' => $division['value'], 'tab' => 'active']);
        $positions = $this->withSession($session)->getJson('/pegawai/filter-options?'.$query);
        $positions->assertOk();
        $expected = DB::table('tb_master_jabatan')->whereRaw('TRIM(nama_unit_kerja) = ?', [substr($division['value'], 9)])
            ->whereNotNull('nama_jabatan')->whereRaw("TRIM(nama_jabatan) <> ''")
            ->pluck('nama_jabatan')->map(fn ($name) => trim($name))->unique()->sort()->values()->all();
        $this->assertSame($expected, collect($positions->json('positions'))->pluck('value')->sort()->values()->all());
        $this->withSession($session)->get('/pegawai?'.$query)->assertOk()
            ->assertInertia(fn ($page) => $page->where('filters.kantor', '')->where('filters.divisi', $division['value'])
                ->where('divisions', fn ($values) => count($values) > 0));
    }

    public function test_mutation_divisions_load_across_all_offices(): void
    {
        $response = $this->withSession(['id_user' => 'admin-demo', 'hak_akses' => 'admin'])
            ->getJson('/mutasi/filter-options?kantor=');
        $response->assertOk()->assertJsonStructure(['divisions', 'positions']);
        $expected = DB::table('tb_master_jabatan as mj')->join('tb_jabatan as j', 'j.kode_jabatan', '=', 'mj.kode_jabatan')
            ->join('tb_mutasi as m', 'm.id_peg', '=', 'j.id_peg')
            ->whereNotNull('mj.nama_unit_kerja')->whereRaw("TRIM(mj.nama_unit_kerja) <> ''")
            ->pluck('mj.nama_unit_kerja')->map(fn ($name) => 'division:'.trim($name))->unique()->sort()->values()->all();
        $this->assertSame($expected, collect($response->json('divisions'))->pluck('value')->sort()->values()->all());
    }

    public function test_language_filters_are_combined(): void
    {
        $this->withSession(['id_user' => 'admin-demo', 'hak_akses' => 'admin'])
            ->get('/bahasa?jenis=__unknown__&bahasa=Inggris&kemampuan=Aktif')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.jenis', '__unknown__')
                ->where('filters.bahasa', 'Inggris')
                ->where('filters.kemampuan', 'Aktif')
                ->where('items.total', 0));
    }

    public function test_training_year_can_be_applied_and_cleared(): void
    {
        $session = ['id_user' => 'admin-demo', 'hak_akses' => 'admin'];
        $this->withSession($session)->get('/latihan-jabatan?tahun=0000')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('filters.tahun', '0000')->where('items.total', 0));
        $this->withSession($session)->get('/latihan-jabatan?tahun=')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('filters.tahun', '')
                ->where('items.total', DB::table('tb_lat_jabatan')->count()));
    }
}
