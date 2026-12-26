<?php

namespace App\Http\Controllers;

use App\Services\EmployeeCreditFacilities;
use App\Services\EmployeeMultiSearchService;
use App\Services\RbacService;
use App\Services\XlsxExportService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class EmployeeMultiSearchController extends Controller
{
    public function __construct(private EmployeeMultiSearchService $search) {}

    private function authorizeSearch(Request $request): void
    {
        abort_unless(in_array(strtolower((string) $request->session()->get('hak_akses')), ['admin', 'superadmin', 'it_admin', 'kepala'], true)
            && app(RbacService::class)->can($request, 'employees.view'), 403);
    }

    private function filters(Request $request): array
    {
        $values = $request->validate([
            'name' => ['nullable', 'string', 'max:150'], 'identity' => ['nullable', 'string', 'max:100'],
            'unit_category' => ['nullable', Rule::in(['Kantor Pusat', 'Kantor Wilayah', 'Kantor Cabang & Kas', 'Belum terpetakan'])],
            'office_code' => ['nullable', 'string', 'max:20'], 'position' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', 'max:100'], 'education' => ['nullable', Rule::in(EmployeeMultiSearchService::EDUCATION)],
            'age' => ['nullable', Rule::in(['under30', '30_39', '40_49', '50_59', '60plus'])],
            'tenure' => ['nullable', Rule::in(['1', '3', '5', '10', '20'])],
            'certification' => ['nullable', Rule::in(['has', 'none', 'ojk_lsp'])], 'discipline' => ['nullable', Rule::in(['has', 'none'])],
            'training_year' => ['nullable', 'integer', 'between:2000,2100'], 'per_page' => ['nullable', 'integer', Rule::in([10, 20, 30, 50])],
        ]);
        $result = array_map(fn ($value) => is_string($value) ? trim($value) : $value, $values);
        $result['training_year'] = (int) ($result['training_year'] ?? now('Asia/Jakarta')->year);
        $result['per_page'] = (int) ($result['per_page'] ?? 10);

        return $result;
    }

    public function index(Request $request)
    {
        $this->authorizeSearch($request);
        $filters = $this->filters($request);
        $source = $this->search->source($request);
        $query = $this->search->filtered($source, $filters);
        $stats = (clone $query)->selectRaw('COUNT(*) AS total, COALESCE(SUM(CASE WHEN certification_count > 0 THEN 1 ELSE 0 END),0) AS certified, COALESCE(SUM(CASE WHEN discipline_count = 0 THEN 1 ELSE 0 END),0) AS clear')->first();
        $employees = $query->orderBy('nama')->orderBy('id_peg')->paginate($filters['per_page'])->withQueryString();
        $employees->setCollection(collect($this->search->rows($employees->items())));

        return Inertia::render('Employees/MultiSearch', [
            'employees' => $employees, 'filters' => $filters, 'options' => $this->search->options($source),
            'summary' => ['total' => (clone $source)->count(), 'matched' => (int) $stats->total, 'certified' => (int) $stats->certified, 'clear' => (int) $stats->clear],
            'trainingHoursAvailable' => false, 'creditAvailable' => app(EmployeeCreditFacilities::class)->configured(),
            'criteriaStorageKey' => 'simpeg:employee-search:'.(string) $request->session()->get('id_user'),
        ])->toResponse($request)->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request, string $id)
    {
        $this->authorizeSearch($request);
        $employee = $this->search->source($request)->where('id_peg', $id)->first();
        abort_unless($employee, 404);

        return response()->json(['employee' => ['id' => $employee->id_peg, 'name' => $employee->nama], ...$this->search->family($id)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function credit(Request $request, string $id)
    {
        $this->authorizeSearch($request);
        abort_unless($this->search->source($request)->where('id_peg', $id)->exists(), 404);

        return response()->json(app(EmployeeCreditFacilities::class)->fetch($id, $request->session()->get('sso_token')))
            ->header('Cache-Control', 'private, no-store');
    }

    public function export(Request $request)
    {
        $this->authorizeSearch($request);
        $filters = $this->filters($request);
        $query = $this->search->filtered($this->search->source($request), $filters);
        abort_if((clone $query)->count() > 5000, 422, 'Persempit filter hingga maksimal 5.000 pegawai untuk ekspor.');
        $rows = [['ID Pegawai', 'Nama', 'Kategori unit', 'Kantor', 'Unit kerja', 'Jabatan', 'Status', 'Pendidikan terakhir', 'JP '.$filters['training_year'], 'Sertifikasi (catatan)', 'Sanksi aktif (catatan)']];
        foreach ($query->orderBy('id_peg')->lazy(200) as $row) {
            $rows[] = [$row->id_peg, $row->nama, $row->unit_category, $row->nama_kantor, $row->division, $row->position, $row->status_kepeg, $row->education, '—', (int) $row->certification_count, (int) $row->discipline_count];
        }
        $bytes = app(XlsxExportService::class)->make($rows, 'Pencarian Pegawai');

        return response()->streamDownload(static function () use ($bytes): void {
            echo $bytes;
        }, 'Pencarian_Pegawai_'.now('Asia/Jakarta')->format('Ymd_His').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store',
        ]);
    }
}
