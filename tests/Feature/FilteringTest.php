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
