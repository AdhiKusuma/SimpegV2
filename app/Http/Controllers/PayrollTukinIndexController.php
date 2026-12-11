<?php

namespace App\Http\Controllers;

use App\Services\PayrollTukinIndexService;
use App\Services\RbacService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PayrollTukinIndexController extends Controller
{
    private function authorizeManager(Request $request, RbacService $rbac): void
    {
        // An index affects every office in a branch. Office-scoped accounts
        // cannot change the calculation for offices beyond their access.
        abort_unless(in_array(strtolower((string) $request->session()->get('hak_akses')), ['admin', 'superadmin', 'it_admin'], true)
            && $rbac->can($request, 'payroll.view') && $rbac->can($request, 'payroll.import'), 403);
    }

    private function branches(): array
    {
        $branches = [];
        foreach (DB::table('tb_kantor')->orderBy('kode_kantor_detail')->get(['kode_kantor_detail', 'nama_kantor']) as $office) {
            $code = trim((string) $office->kode_kantor_detail);
            if (! preg_match('/^\d{3}(?:\d{3})?$/', $code)) {
                continue;
            }
            $branch = substr($code, 0, 3);
            $branches[$branch] ??= ['code' => $branch, 'name' => (string) $office->nama_kantor];
        }

        return array_values($branches);
    }

    public function index(Request $request, RbacService $rbac, PayrollTukinIndexService $indices): Response
    {
        $this->authorizeManager($request, $rbac);
        $validated = $request->validate([
            'tahun' => ['required', 'integer', 'between:2000,2100'],
            'bulan' => ['required', 'integer', 'between:1,12'],
        ]);
        $values = $indices->forPeriod((int) $validated['tahun'], (int) $validated['bulan']);

        return Inertia::render('Payroll/TukinIndices', [
            'period' => ['tahun' => (int) $validated['tahun'], 'bulan' => (int) $validated['bulan']],
            'branches' => array_map(fn ($branch) => [...$branch, 'percentage' => isset($values[$branch['code']]) ? round($values[$branch['code']] * 100, 2) : null], $this->branches()),
        ]);
    }

    public function update(Request $request, RbacService $rbac): RedirectResponse
    {
        $this->authorizeManager($request, $rbac);
        $validated = $request->validate([
            'tahun' => ['required', 'integer', 'between:2000,2100'],
            'bulan' => ['required', 'integer', 'between:1,12'],
            'indices' => ['required', 'array', 'min:1', 'max:1000'],
            'indices.*' => ['required', 'array:branch_code,percentage'],
            'indices.*.branch_code' => ['required', 'string', 'distinct', Rule::in(array_column($this->branches(), 'code'))],
            'indices.*.percentage' => ['required', 'numeric', 'between:0,105', 'decimal:0,2'],
        ]);
        $now = now();
        $rows = array_map(fn ($row) => [
            'tahun' => (int) $validated['tahun'], 'bulan' => (int) $validated['bulan'],
            'branch_code' => $row['branch_code'], 'percentage' => $row['percentage'],
            'updated_by' => $request->session()->get('id_user'), 'created_at' => $now, 'updated_at' => $now,
        ], $validated['indices']);
        DB::transaction(fn () => DB::table('payroll_tukin_indices')->upsert(
            $rows, ['tahun', 'bulan', 'branch_code'], ['percentage', 'updated_by', 'updated_at'],
        ));

        return to_route('payroll.tukin-indices.index', ['tahun' => $validated['tahun'], 'bulan' => $validated['bulan']])
            ->with('success', 'Indeks Tukin periode ini berhasil disimpan.');
    }
}
