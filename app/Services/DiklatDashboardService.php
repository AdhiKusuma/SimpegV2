<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DiklatDashboardService
{
    public function data(int $year, string $office = ''): array
    {
        $masters = DB::table('tb_biaya_pendidikan')->get();
        $categories = DB::table('tb_ref_pengembangan')->pluck('kategori', 'kode_sandi');
        $participants = DB::table('tb_diklat as d')
            ->where('d.tahun', (string) $year)
            ->when($office !== '', fn ($query) => $query->whereExists(function ($active) use ($office): void {
                $active->selectRaw('1')->from('tb_jabatan as j')
                    ->whereColumn('j.id_peg', 'd.id_peg')->where('j.status_jab', 'Aktif')
                    ->whereIn('j.unit_kerja', \App\Support\EmployeePositionMapping::officeCodes($office));
            }))->get();

        return $this->summarize($participants, $masters, $categories, $year, $office === '');
    }

    public function summarize(Collection $participants, Collection $masters, Collection $categories, int $year, bool $showBudget): array
    {
        $byId = $masters->keyBy('biaya_id');
        $byIdentity = $masters->groupBy(fn ($master) => $this->identity($master->pengembangan_sdm, $master->pihak_pelaksana, $master->tgl_pengembangan_sdm));
        $rows = [];
        $quarters = collect(range(1, 4))->mapWithKeys(fn ($q) => [$q => ['label' => 'Triwulan '.$q, 'participations' => 0, 'cost' => null]])->all();
        $events = [];
        $missingDates = 0;
        $unknownCosts = 0;
        $unlinked = 0;
        $unidentified = 0;
        $totalCost = null;

        $rowFor = function (string $key, string $label) use (&$rows): void {
            $rows[$key] ??= ['label' => $label, 'budget' => null, 'cost' => null, 'participations' => 0, 'activities' => []];
        };
        if ($showBudget) {
            foreach ($masters as $master) {
                $date = $this->date($master->tgl_pengembangan_sdm);
                if (! $date || (int) substr($date, 0, 4) !== $year) {
                    continue;
                }
                $key = 'category:'.($master->kode_pengembangan ?: 'unknown');
                $rowFor($key, $categories->get($master->kode_pengembangan, 'Kategori belum tercatat'));
                if ($master->total_biaya !== null) {
                    $rows[$key]['budget'] = ($rows[$key]['budget'] ?? 0) + (int) $master->total_biaya;
                }
            }
        }

        foreach ($participants as $record) {
            $identity = $this->identity($record->diklat, $record->penyelenggara, $record->date_reg);
            // Historical rows are matched only when title, organizer and date
            // identify exactly one master. Never guess categories from names.
            $matches = $byIdentity->get($identity, collect());
            $master = $record->diklat_id ? $byId->get($record->diklat_id) : ($identity !== '' && $matches->count() === 1 ? $matches->first() : null);
            $date = $this->date($record->date_reg) ?? ($master ? $this->date($master->tgl_pengembangan_sdm) : null);
            $event = $master ? 'master:'.$master->biaya_id : ($identity !== '' ? 'legacy:'.$identity : null);
            if ($event !== null) {
                $events[$event] = true;
            } else {
                $unidentified++;
            }
            $key = $master ? 'category:'.($master->kode_pengembangan ?: 'unknown') : 'unlinked';
            $rowFor($key, $master ? $categories->get($master->kode_pengembangan, 'Kategori belum tercatat') : 'Riwayat belum tertaut ke master');
            $rows[$key]['participations']++;
            if ($event !== null) {
                $rows[$key]['activities'][$event] = true;
            }
            $cost = $record->biaya_per_peserta ?? $record->biaya;
            if ($cost !== null) {
                $totalCost = ($totalCost ?? 0) + (int) $cost;
                $rows[$key]['cost'] = ($rows[$key]['cost'] ?? 0) + (int) $cost;
            } else {
                $unknownCosts++;
            }
            if (! $master) {
                $unlinked++;
            }
            if ($date && (int) substr($date, 0, 4) === $year) {
                $quarter = (int) ceil((int) substr($date, 5, 2) / 3);
                $quarters[$quarter]['participations']++;
                if ($cost !== null) {
                    $quarters[$quarter]['cost'] = ($quarters[$quarter]['cost'] ?? 0) + (int) $cost;
                }
            } else {
                $missingDates++;
            }
        }

        $uniqueEmployees = $participants->pluck('id_peg')->filter(fn ($id) => trim((string) $id) !== '')->unique()->count();
        $categoryRows = collect($rows)->map(fn ($row, $key) => [...$row, 'key' => $key, 'activities' => count($row['activities'])])->sortBy('label')->values();

        return [
            'totals' => [
                'activities' => count($events), 'participations' => $participants->count(),
                'employees' => $uniqueEmployees, 'cost' => $totalCost,
                'average' => $uniqueEmployees > 0 ? round($participants->count() / $uniqueEmployees, 1) : null,
                'budget' => $categoryRows->whereNotNull('budget')->isNotEmpty() ? $categoryRows->sum('budget') : null,
            ],
            'quarters' => array_values($quarters), 'categories' => $categoryRows->all(),
            'coverage' => ['unlinked' => $unlinked, 'missing_dates' => $missingDates, 'unknown_costs' => $unknownCosts, 'unidentified' => $unidentified, 'budget_visible' => $showBudget],
        ];
    }

    private function identity(?string $title, ?string $organizer, ?string $date): string
    {
        $date = $this->date($date);
        if (trim((string) $title) === '' || trim((string) $organizer) === '' || ! $date) {
            return '';
        }

        return json_encode([mb_strtolower(trim($title)), mb_strtolower(trim($organizer)), $date]);
    }

    private function date(?string $value): ?string
    {
        $date = substr((string) $value, 0, 10);
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts) || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return $date;
    }
}
