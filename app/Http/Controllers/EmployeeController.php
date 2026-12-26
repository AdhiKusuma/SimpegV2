<?php

namespace App\Http\Controllers;

use App\Models\Legacy\TbAnak;
use App\Models\Legacy\TbAngkat;
use App\Models\Legacy\TbDiklat;
use App\Models\Legacy\TbHukuman;
use App\Models\Legacy\TbJabatan;
use App\Models\Legacy\TbKantor;
use App\Models\Legacy\TbMasterJabatan;
use App\Models\Legacy\TbMutasi;
use App\Models\Legacy\TbOrtu;
use App\Models\Legacy\TbPegawai;
use App\Models\Legacy\TbPendidikan;
use App\Models\Legacy\TbSertifikasi;
use App\Models\Legacy\TbSuamiIstri;
use App\Models\Legacy\TbUser;
use App\Services\EmployeeAccessService;
use App\Services\EmployeeCreditFacilities;
use App\Services\EmployeeImportTemplateService;
use App\Services\ImportPreviewService;
use App\Services\ProfileImageService;
use App\Services\XlsxExportService;
use App\Support\SimpegFieldRules;
use App\Support\EmployeePositionMapping;
use App\Support\EmployeePositionTag;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Shuchkin\SimpleXLSX;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmployeeController extends Controller
{
    private const ALL_DIVISIONS = '__all__';

    private const EMPLOYMENT_STATUS_OPTIONS = ['Tetap', 'Calon Pegawai', 'Kontrak', 'Outsourcing'];

    public function __construct(
        private readonly ProfileImageService $profileImages,
        private readonly EmployeeAccessService $employeeAccess,
        private readonly EmployeeImportTemplateService $employeeImportTemplate,
    ) {}

    public function index(Request $request): Response|RedirectResponse|\Symfony\Component\HttpFoundation\Response
    {
        $this->ensureStaffAccess($request);
        if ($request->string('view')->value() === 'advanced') {
            return app(EmployeeMultiSearchController::class)->index($request);
        }

        $role = strtolower((string) $request->session()->get('hak_akses'));
        $tab = $request->string('tab')->trim()->value() ?: 'active';

        if ($tab === 'purna') {
            $legacyQuery = $request->except('tab');
            $legacyQuery['kategori'] = 'purna';

            return to_route('mutasi.index', $legacyQuery);
        }

        $search = $request->string('search')->trim()->value();
        $office = $request->string('kantor')->trim()->value();
        $requestedYear = $request->string('year')->trim()->value();
        $year = preg_match('/^\d{4}$/', $requestedYear) === 1 ? $requestedYear : '';
        $statusKepeg = $request->string('status_kepeg')->trim()->value();
        $division = $request->string('divisi')->trim()->value();
        $position = $request->string('jabatan')->trim()->value();
        $unit = $role === 'kepala' ? $request->session()->get('kode_kantor') : null;
        $selectedOffice = $this->resolveOfficeForFilter($office);

        $query = $this->baseQuery($tab);
        $this->employeeAccess->applyToEmployeeQuery($query, $request, 'p.id_peg');

        if ($office) {
            $officeCodes = $this->officeCodesForFilter($selectedOffice, $division);

            if ($officeCodes === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('j.unit_kerja', $officeCodes);
            }
        }

        $filterOptionsQuery = clone $query;

        if ($division !== '' && $division !== self::ALL_DIVISIONS) {
            $this->applyDivisionFilter($query, $division, $this->masterScopesForOffice($selectedOffice));
        }

        $employmentStatuses = collect(self::EMPLOYMENT_STATUS_OPTIONS);

        if ($statusKepeg !== '') {
            $this->applyEmploymentStatusFilter($query, $statusKepeg);
        }

        $yearsQuery = clone $query;
        $years = $yearsQuery
            ->whereNotNull('p.tmt_kerja')
            ->selectRaw('YEAR(p.tmt_kerja) as year')
            ->distinct()
            ->orderByDesc('year')
            ->pluck('year')
            ->map(fn ($value): string => (string) $value)
            ->values();

        if ($year !== '') {
            $query->whereYear('p.tmt_kerja', $year);
        }

        if ($search) {
            $query->where(function (Builder $builder) use ($search): void {
                $like = "%{$search}%";
                $builder->where('p.id_peg', 'like', $like)
                    ->orWhere('p.nama', 'like', $like)
                    ->orWhere('j.jabatan', 'like', $like)
                    ->orWhere('mj.nama_jabatan', 'like', $like);
            });
        }

        // Aggregate before selecting a position, but after access and page filters.
        $positionExpression = "COALESCE(NULLIF(TRIM(j.jabatan), ''), NULLIF(TRIM(mj.nama_jabatan), ''), 'Belum ada jabatan')";
        $positionSource = (clone $query)->reorder()
            ->select('p.id_peg')
            ->selectRaw($positionExpression.' as position_label')
            ->addSelect('mj.level as position_level', 'mj.group_jabatan as position_group')
            ->addSelect('p.status_kepeg', 'k.level as office_level', 'k.nama_kantor as office_name', 'k.kode_cabang as branch_code', 'k.kode_kantor_detail as office_code')
            ->toBase();
        $positionDetails = DB::query()->fromSub(clone $positionSource, 'position_details')
            ->select('position_label', 'status_kepeg', 'office_level', 'office_name', 'branch_code', 'office_code')
            ->distinct()->get()->groupBy('position_label');
        $positionCards = DB::query()->fromSub($positionSource, 'position_source')
            ->selectRaw('position_label as label, COUNT(DISTINCT id_peg) as total, MAX(position_level) as position_level, MAX(position_group) as position_group')
            ->groupBy('position_label')
            ->orderBy('label')
            ->get()
            ->map(fn ($row): array => [
                'label' => $row->label,
                'total' => (int) $row->total,
                'tag' => EmployeePositionTag::label($row->label, (string) $row->position_level, (string) $row->position_group),
                ...EmployeePositionTag::details($positionDetails->get($row->label, collect())),
            ])
            ->values();
        $overviewEmployees = (clone $query)->select('p.id_peg', 'p.status_kepeg')->distinct()->get();
        $statusCount = fn (array $statuses): int => $overviewEmployees->filter(
            fn ($row): bool => in_array(strtolower(trim((string) $row->status_kepeg)), $statuses, true),
        )->count();
        $overviewCards = [
            ['label' => 'Total pegawai', 'value' => $overviewEmployees->count(), 'unit' => 'pegawai'],
            ['label' => 'Pegawai tetap', 'value' => $statusCount(['tetap']), 'unit' => 'pegawai'],
            ['label' => 'Kontrak & calon pegawai', 'value' => $statusCount(['kontrak', 'capeg', 'calon pegawai']), 'unit' => 'pegawai'],
            ['label' => 'THL & outsourcing', 'value' => $statusCount(['thl', 'tenaga harian lepas', 'outsource', 'outsourcing']), 'unit' => 'pegawai'],
        ];

        if ($position !== '') {
            $query->whereRaw($positionExpression.' = ?', [$position]);
        }

        $summaryCards = app(\App\Services\ListSummaryService::class)->cards($query, [
            ['column' => 'p.id_peg', 'label' => 'Total pegawai', 'unit' => 'pegawai'],
            ['column' => 'j.unit_kerja', 'label' => 'Kantor terwakili', 'unit' => 'kantor'],
            ['column' => 'p.status_kepeg', 'label' => 'Status kepegawaian', 'unit' => 'jenis status'],
        ]);
        $summaryDetails = (clone $query)->reorder()
            ->select('p.id_peg', 'p.status_kepeg', 'k.nama_kantor')->distinct()->get();
        $summaryCards[0]['description'] = $position !== '' ? $position : 'Seluruh jabatan sesuai filter';
        $officeNames = $summaryDetails->pluck('nama_kantor')->filter()->unique()->values();
        $summaryCards[1]['description'] = $officeNames->take(3)->implode(' · ')
            .($officeNames->count() > 3 ? ' · +'.($officeNames->count() - 3).' kantor lainnya' : '');
        $summaryCards[2]['description'] = $summaryDetails->unique('id_peg')
            ->groupBy(fn ($row): string => trim((string) $row->status_kepeg) ?: 'Belum tercatat')
            ->map(fn ($rows, $status): string => $status.': '.$rows->count())
            ->implode(' · ');

        $employees = $query
            ->select([
                'p.id_peg',
                'p.nama',
                'p.tempat_lhr',
                'p.tgl_lhr',
                'p.tmt_kerja',
                'p.telp',
                'p.foto',
                'p.jk',
                'p.status_kepeg',
                'j.jabatan',
                'j.tmt_jabatan as active_position_start',
                'j.unit_kerja',
                'k.nama_kantor',
                'mj.nama_jabatan as master_jabatan',
                'mj.nama_unit_kerja as divisi',
                'mut.jns_mutasi',
                'mut.tgl_mutasi',
            ])
            ->distinct()
            ->orderBy('p.nama')
            ->paginate(min(max($request->integer('per_page', 10), 1), 50))
            ->withQueryString()
            ->through(fn (TbPegawai $employee): array => $this->presentEmployee($employee));

        $offices = TbKantor::query()
            ->whereNotNull('nama_kantor')
            ->whereRaw("TRIM(nama_kantor) <> ''")
            ->where(function (Builder $builder): void {
                $builder->whereIn('level', ['KP', 'KANWIL', 'KC'])
                    ->orWhere(function (Builder $regional): void {
                        $regional->whereNull('level')
                            ->whereRaw("UPPER(TRIM(nama_kantor)) LIKE 'KANTOR WILAYAH%'");
                    });
            })
            ->when($unit, fn (Builder $builder) => $builder->where('kode_kantor_detail', $unit))
            ->orderBy('kode_kantor_detail')
            ->get(['kode_kantor_detail', 'nama_kantor', 'level', 'kode_cabang']);

        $filterOptions = $this->employeeFilterOptions($filterOptionsQuery, $division, $selectedOffice);

        return Inertia::render('Employees/Index', [
            'employees' => $employees,
            'summaryCards' => $summaryCards,
            'positionCards' => $positionCards,
            'overviewCards' => $overviewCards,
            'offices' => $offices,
            'divisions' => $filterOptions['divisions'],
            'positions' => $filterOptions['positions'],
            'employmentStatuses' => $employmentStatuses,
            'years' => $years,
            'filters' => [
                'tab' => $tab,
                'search' => $search,
                'kantor' => $office,
                'year' => $year,
                'status_kepeg' => $statusKepeg,
                'divisi' => $division,
                'jabatan' => $position,
                'view' => $request->string('view')->value() === 'list' ? 'list' : '',
            ],
            'canManage' => in_array($role, ['admin', 'it_admin'], true),
            'role' => $role,
        ]);
    }

    public function filterOptions(Request $request): JsonResponse
    {
        $this->ensureStaffAccess($request);

        $tab = $request->string('tab')->trim()->value() ?: 'active';
        $office = $request->string('kantor')->trim()->value();
        $division = $request->string('divisi')->trim()->value();

        $query = $this->baseQuery($tab);
        $role = strtolower((string) $request->session()->get('hak_akses'));
        $unit = $role === 'kepala' ? $request->session()->get('kode_kantor') : null;
        $this->employeeAccess->applyToEmployeeQuery($query, $request, 'p.id_peg');

        $selectedOffice = $this->resolveOfficeForFilter($office);

        if ($office !== '' && ! $selectedOffice) {
            return response()->json(['divisions' => [], 'positions' => []]);
        }

        if ($office !== '') {
            $officeCodes = $this->officeCodesForFilter($selectedOffice, $division);
            if ($officeCodes === []) {
                return response()->json(['divisions' => [], 'positions' => []]);
            }
            $query->whereIn('j.unit_kerja', $officeCodes);
        }

        return response()->json($this->employeeFilterOptions($query, $division, $selectedOffice));
    }

    public function show(Request $request, string $id): Response
    {
        $this->ensureStaffAccess($request);

        $query = TbPegawai::query()->where('id_peg', $id);
        $this->employeeAccess->applyToEmployeeQuery($query, $request, 'id_peg');

        $employee = $query->firstOrFail();

        $activePosition = $this->baseQuery('active')->where('p.id_peg', $employee->id_peg)
            ->select('j.jabatan', 'mj.nama_jabatan as master_jabatan', 'k.nama_kantor', 'mj.nama_unit_kerja as divisi', 'j.tmt_jabatan')
            ->orderByDesc('j.tmt_jabatan')->first();

        return Inertia::render('Employees/Show', [
            'creditFacilities' => app(EmployeeCreditFacilities::class)->configured()
                ? Inertia::defer(fn () => app(EmployeeCreditFacilities::class)->fetch((string) $employee->id_peg, $request->session()->get('sso_token')), 'employee-credit')
                : ['status' => 'not_connected', 'facilities' => []],
            'employee' => [
                'id_peg' => $employee->id_peg,
                'nik' => $employee->nik,
                'nama' => $employee->nama,
                'tempat_lhr' => $employee->tempat_lhr,
                'tgl_lhr' => $employee->tgl_lhr?->format('d-m-Y'),
                'jk' => $employee->jk,
                'agama' => $employee->agama,
                'gol_darah' => $employee->gol_darah,
                'status_nikah' => $employee->status_nikah,
                'alamat' => $employee->alamat,
                'telp' => $employee->telp,
                'email' => $employee->email,
                'foto_url' => $employee->foto ? route('employees.photo', ['filename' => basename((string) $employee->foto)]) : null,
                'status_kepeg' => $employee->status_kepeg,
                'status_aktif' => (int) $employee->status_aktif,
                'jabatan_aktif' => $activePosition ? (trim((string) $activePosition->jabatan) ?: $activePosition->master_jabatan) : null,
                'kantor_aktif' => $activePosition?->nama_kantor,
                'divisi_aktif' => $activePosition?->divisi,
                'masa_kerja' => $this->elapsedEmploymentTime($employee->tmt_kerja),
                'tmt_kerja' => $employee->tmt_kerja?->format('d-m-Y'),
                'tgl_pensiun' => $employee->tgl_pensiun?->format('d-m-Y'),
            ],
            'family' => [
                'spouses' => $this->profileRecords(TbSuamiIstri::class, 'id_peg', $employee->id_peg, ['id_si', 'nama', 'nik', 'jk', 'tmp_lhr', 'tgl_lhr', 'pendidikan', 'pekerjaan', 'status_hub', 'hp']),
                'children' => $this->profileRecords(TbAnak::class, 'id_peg', $employee->id_peg, ['id_anak', 'nama', 'nik', 'jk', 'tmp_lhr', 'tgl_lhr', 'pendidikan', 'pekerjaan', 'status_hub', 'anak_ke']),
                'parents' => $this->profileRecords(TbOrtu::class, 'id_peg', $employee->id_peg, ['id_ortu', 'nama', 'nik', 'jk', 'tmp_lhr', 'tgl_lhr', 'pendidikan', 'pekerjaan', 'status_hub']),
            ],
            'history' => [
                'appointment' => $this->profileRecords(TbAngkat::class, 'id_peg_baru', $employee->id_peg, ['id_angkat', 'jns_mutasi', 'tgl_mutasi', 'no_mutasi', 'tmt', 'tmt_selesai'], 'tgl_mutasi'),
                'training' => $this->profileRecords(TbDiklat::class, 'id_peg', $employee->id_peg, ['id_diklat', 'diklat', 'penyelenggara', 'tempat', 'tahun', 'biaya'], 'tahun'),
                'certification' => $this->profileRecords(TbSertifikasi::class, 'id_peg', $employee->id_peg, ['id_sertif', 'sertifikasi', 'penyelenggara', 'tgl_sertifikat', 'tgl_expired', 'sertifikat'], 'tgl_sertifikat'),
                'discipline' => $this->profileRecords(TbHukuman::class, 'id_peg', $employee->id_peg, ['id_hukum', 'hukuman', 'tgl_sk', 'no_sk', 'keterangan'], 'tgl_sk'),
                'position' => $this->profileRecords(TbJabatan::class, 'id_peg', $employee->id_peg, ['id_jab', 'jabatan', 'unit_kerja', 'tmt_jabatan', 'sampai_tgl', 'status_jab', 'no_sk'], 'tmt_jabatan'),
                'education' => $this->profileRecords(TbPendidikan::class, 'id_peg', $employee->id_peg, ['id_pendidikan', 'jenjang', 'nama_sekolah', 'jurusan', 'tgl_ijazah', 'th_lulus'], 'tgl_ijazah'),
            ],
            'canManage' => in_array(strtolower((string) $request->session()->get('hak_akses')), ['admin', 'it_admin'], true),
        ]);
    }

    private function profileRecords(string $model, string $column, string $id, array $fields, ?string $orderBy = null): array
    {
        $query = $model::query()->where($column, $id);

        if ($orderBy !== null) {
            $query->orderByDesc($orderBy);
        }

        return $query->get()->map(function ($record) use ($fields): array {
            $data = [];
            foreach ($fields as $field) {
                $value = $record->{$field};
                $data[$field] = $value instanceof \DateTimeInterface ? $value->format('d-m-Y') : $value;
            }

            return $data;
        })->values()->all();
    }

    public function create(Request $request): Response
    {
        $this->ensureAdmin($request);

        return Inertia::render('Employees/Form', [
            'mode' => 'create',
            'record' => $this->emptyFormRecord(),
        ]);
    }

    public function edit(Request $request, string $id): Response
    {
        $this->ensureAdmin($request);
        $employee = TbPegawai::query()->findOrFail($id);

        return Inertia::render('Employees/Form', [
            'mode' => 'edit',
            'record' => $this->formRecord($employee),
        ]);
    }

    public function importForm(Request $request): Response
    {
        $this->ensureAdmin($request);

        return Inertia::render('Employees/Import');
    }

    public function downloadTemplate(Request $request, XlsxExportService $xlsxExport): StreamedResponse
    {
        $this->ensureAdmin($request);

        $content = $xlsxExport->makeTemplate(
            $this->employeeImportTemplate->headers(),
            $this->employeeImportTemplate->title(),
            $this->employeeImportTemplate->examples(),
            $this->employeeImportTemplate->lists(),
            $this->employeeImportTemplate->validations(),
        );

        return response()->streamDownload(static function () use ($content): void {
            echo $content;
        }, 'Template_Import_Pegawai_V2.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function previewImport(Request $request, ImportPreviewService $previewStore): JsonResponse
    {
        $this->ensureAdmin($request);
        $request->validate([
            'file_xlsx' => ['required', 'file', 'mimes:xlsx', 'max:5120'],
        ]);

        $file = $request->file('file_xlsx');
        $parsed = $this->parseEmployeeImport($file->getRealPath());
        $rows = $this->prepareEmployeeImportRows($parsed['rows']);

        $invalidRows = array_values(array_map(
            fn (array $row): array => ['row_number' => $row['row_number'], 'errors' => $row['errors']],
            array_filter($rows, fn (array $row): bool => $row['status'] === 'invalid'),
        ));

        $result = [
            'columns' => $parsed['header'],
            'rows' => $rows,
            'preview' => array_slice($rows, 0, 15),
            'invalid_preview' => array_slice(array_values(array_filter(
                $rows,
                fn (array $row): bool => $row['status'] === 'invalid',
            )), 0, 100),
            'total' => count($rows),
            'invalid_count' => count($invalidRows),
            'invalid_rows' => $invalidRows,
        ];

        if ($result['total'] > 0 && $result['invalid_count'] === 0) {
            $result['token'] = $previewStore->create(
                $request,
                'employee_import_previews',
                'employee-import-previews',
                $file,
            );
        }

        return response()->json($result);
    }

    public function importXlsx(Request $request, ImportPreviewService $previewStore): RedirectResponse
    {
        $this->ensureAdmin($request);
        $validated = $request->validate(['preview_token' => ['required', 'uuid']]);
        $preview = $previewStore->resolve($request, 'employee_import_previews', $validated['preview_token']);
        abort_unless($preview !== null, 422, 'Preview import tidak berlaku. Unggah kembali file pegawai untuk melanjutkan.');

        $parsed = $this->parseEmployeeImport($preview['full_path']);
        $rows = $this->prepareEmployeeImportRows($parsed['rows']);
        $invalidRows = array_filter($rows, fn (array $row): bool => $row['status'] === 'invalid');
        if ($rows === [] || $invalidRows !== []) {
            throw ValidationException::withMessages([
                'preview_token' => 'Data pegawai berubah atau tidak lagi valid sejak preview. Unggah ulang dan periksa file.',
            ]);
        }

        $summary = ['inserted' => 0, 'updated' => 0, 'renamed' => 0, 'skipped' => 0];
        $actor = $request->session()->get('id_user', $request->session()->get('nama_user', 'Admin'));

        DB::transaction(function () use (&$summary, $rows, $actor): void {
            foreach ($rows as $item) {
                $values = $item['values'];
                $id = $values[0] ?? '';

                $payload = $this->importPayload($values);
                $record = TbPegawai::query()->where('id_peg', $id)->first();
                if ($record) {
                    $record->update([...$payload, 'updated_at' => now(), 'updated_by' => $actor]);
                    $summary['updated']++;

                    continue;
                }

                $matched = TbPegawai::query()
                    ->where('nama', $payload['nama'])
                    ->where('nik', $payload['nik'])
                    ->first();
                if ($matched) {
                    $oldId = $matched->id_peg;
                    $matched->id_peg = $id;
                    $matched->fill($payload);
                    $matched->updated_at = now();
                    $matched->updated_by = $actor;
                    $matched->save();
                    TbUser::query()->where('id_pegawai', $oldId)->update(['id_user' => $id, 'id_pegawai' => $id]);
                    $summary['renamed']++;

                    continue;
                }

                TbPegawai::query()->create(['id_peg' => $id, ...$payload, 'pegawai_uid' => (string) Str::uuid(), 'status_aktif' => '1', 'date_reg' => now()->toDateString(), 'created_by' => $actor]);
                $summary['inserted']++;
            }
        });

        $previewStore->consume($request, 'employee_import_previews', $validated['preview_token']);

        return to_route('employees.index')->with('success', "Import pegawai selesai. Baru: {$summary['inserted']}, diperbarui: {$summary['updated']}, ganti ID: {$summary['renamed']}, dilewati: {$summary['skipped']}.");
    }

    public function store(Request $request): RedirectResponse
    {
        $this->ensureAdmin($request);
        $data = $this->validatedData($request, false);
        $data['pegawai_uid'] = (string) Str::uuid();
        $data['status_aktif'] = '1';
        $data['date_reg'] = now()->toDateString();
        $data['created_by'] = $request->session()->get('id_user', 'System');
        $this->attachPhoto($request, $data);
        TbPegawai::query()->create($data);

        return to_route('employees.index')->with('success', 'Data pegawai berhasil ditambahkan.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->ensureAdmin($request);
        $employee = TbPegawai::query()->findOrFail($id);
        $data = $this->validatedData($request, true);
        $this->attachPhoto($request, $data, $employee->foto);
        $data['updated_at'] = now();
        $data['updated_by'] = $request->session()->get('id_user', 'System');
        $employee->update($data);

        return to_route('employees.show', $employee->id_peg)->with('success', 'Data pegawai berhasil diperbarui.');
    }

    public function photo(string $filename): BinaryFileResponse
    {
        abort_unless($filename === basename($filename), 404);

        foreach ($this->profilePhotoPaths($filename) as $path) {
            if (File::isFile($path)) {
                return response()->file($path);
            }
        }

        abort(404);
    }

    private function baseQuery(string $tab): Builder
    {
        $query = TbPegawai::query()
            ->from('tb_pegawai as p')
            ->leftJoin('tb_jabatan as j', function ($join): void {
                $join->on('p.id_peg', '=', 'j.id_peg')
                    ->where('j.status_jab', 'Aktif');
            });
        EmployeePositionMapping::joinMaster($query, 'j', 'mj', 'k');

        if ($tab === 'purna') {
            $latestMutation = TbMutasi::query()
                ->selectRaw('id_peg, MAX(tgl_mutasi) as tgl_mutasi')
                ->whereIn('jns_mutasi', ['Pensiun', 'Pensiun Dini', 'Meninggal Dunia', 'Pengunduran Diri', 'PTDH'])
                ->groupBy('id_peg');

            $query->joinSub($latestMutation, 'latest_mut', 'p.id_peg', '=', 'latest_mut.id_peg')
                ->join('tb_mutasi as mut', function ($join): void {
                    $join->on('mut.id_peg', '=', 'latest_mut.id_peg')
                        ->on('mut.tgl_mutasi', '=', 'latest_mut.tgl_mutasi');
                });
        } else {
            $query->leftJoin('tb_mutasi as mut', function ($join): void {
                $join->on('mut.id_peg', '=', 'p.id_peg')
                    ->whereRaw('1 = 0');
            });
        }

        if ($tab === 'nonjob') {
            return $query->where('p.status_aktif', 1)->whereNull('j.id_jab');
        }

        if ($tab === 'purna') {
            return $query;
        }

        return $query->where('p.status_aktif', 1)->whereNotNull('j.id_jab');
    }

    private function applyEmploymentStatusFilter(Builder $query, string $status): void
    {
        $normalizedStatus = mb_strtoupper(trim($status));
        $acceptedStatuses = match ($normalizedStatus) {
            'CALON PEGAWAI', 'CAPEG' => ['CALON PEGAWAI', 'CAPEG'],
            'OUTSOURCE', 'OUTSOURCING' => ['OUTSOURCE', 'OUTSOURCING'],
            default => [$normalizedStatus],
        };

        $query->whereRaw(
            count($acceptedStatuses) === 1
                ? 'UPPER(TRIM(p.status_kepeg)) = ?'
                : 'UPPER(TRIM(p.status_kepeg)) IN (?, ?)',
            $acceptedStatuses,
        );
    }

    private function employeeFilterOptions(Builder $query, string $division = '', ?TbKantor $selectedOffice = null): array
    {
        $masterScopes = $this->masterScopesForOffice($selectedOffice);
        $masterQuery = TbMasterJabatan::query()
            ->whereNotNull('nama_unit_kerja')
            ->whereRaw("TRIM(nama_unit_kerja) <> ''")
            ->when($masterScopes !== [], fn (Builder $builder) => $builder->whereIn('lingkup', $masterScopes));
        $scopeDescription = $masterScopes === [] ? 'Dari master jabatan' : 'Lingkup: '.implode(', ', $masterScopes);

        $physicalUnits = collect();
        if ($this->isBranchOffice($selectedOffice)) {
            $physicalUnitCodes = $this->physicalUnitCodesForOffice($selectedOffice);
            $physicalUnits = TbKantor::query()
                ->whereIn('kode_kantor_detail', $physicalUnitCodes)
                ->orderBy('kode_kantor_detail')
                ->get(['kode_kantor_detail', 'nama_kantor', 'level'])
                ->map(function (TbKantor $office): array {
                    $code = trim((string) $office->kode_kantor_detail);
                    $label = trim((string) $office->nama_kantor);
                    $level = mb_strtoupper(trim((string) $office->level));

                    if ($level === 'KC' && ! str_contains(mb_strtolower($label), 'induk')) {
                        $label .= ' (Induk)';
                    }

                    return [
                        'value' => 'unit:'.$code,
                        'label' => $label !== '' ? $label : 'Unit kerja '.$code,
                        'description' => $level === 'KC'
                            ? 'Unit fisik (Kantor Cabang)'
                            : 'Unit fisik (Kantor Kas)',
                        'kind' => 'physical',
                    ];
                })
                ->filter(fn (array $option): bool => $option['value'] !== 'unit:')
                ->values();
        }

        $masterDivisions = (clone $masterQuery)
            ->select(['nama_unit_kerja', 'lingkup'])
            ->orderBy('nama_unit_kerja')
            ->get()
            ->map(function (TbMasterJabatan $master) use ($scopeDescription): array {
                $label = trim((string) $master->nama_unit_kerja);

                return [
                    'value' => 'division:'.$label,
                    'label' => $label,
                    'description' => 'Bagian / Divisi · '.$scopeDescription,
                    'kind' => 'division',
                ];
            })
            ->filter(fn (array $option): bool => $option['label'] !== '')
            ->unique('value')
            ->values();

        $divisions = $physicalUnits
            ->concat($masterDivisions)
            ->unique('value')
            ->values();

        $selectedDivision = match (true) {
            str_starts_with($division, 'division:') => substr($division, strlen('division:')),
            str_starts_with($division, 'unit:') => '',
            $division === self::ALL_DIVISIONS => '',
            default => $division,
        };

        $positions = (clone $masterQuery)
            ->when($selectedDivision !== '', fn (Builder $builder) => $builder->whereRaw('TRIM(nama_unit_kerja) = ?', [$selectedDivision]))
            ->whereNotNull('nama_jabatan')
            ->whereRaw("TRIM(nama_jabatan) <> ''")
            ->select(['nama_jabatan', 'lingkup'])
            ->orderBy('nama_jabatan')
            ->get()
            ->map(function (TbMasterJabatan $master) use ($scopeDescription): array {
                $label = trim((string) $master->nama_jabatan);

                return [
                    'value' => $label,
                    'label' => $label,
                    'description' => $scopeDescription,
                ];
            })
            ->filter(fn (array $option): bool => $option['label'] !== '')
            ->unique('value')
            ->values();

        return ['divisions' => $divisions, 'positions' => $positions];
    }

    private function masterScopesForOffice(?TbKantor $office): array
    {
        if (! $office) {
            return [];
        }

        $level = mb_strtoupper(trim((string) $office->level));
        $name = mb_strtoupper(trim((string) $office->nama_kantor));

        if ($level === 'KP' || str_contains($name, 'PUSAT')) {
            return ['KP'];
        }

        if (in_array($level, ['KC', 'KK'], true) || str_contains($level, 'CABANG') || str_contains($level, 'KAS')) {
            return ['KC'];
        }

        if (in_array($level, ['KANWIL', 'KW', 'WILAYAH'], true) || str_contains($level, 'WILAYAH') || str_contains($name, 'WILAYAH') || str_contains($name, 'KANWIL')) {
            return ['KANWIL'];
        }

        return $level !== '' ? [$level] : ['__unmapped__'];
    }

    private function officeCodesForFilter(?TbKantor $selectedOffice, string $division = ''): array
    {
        if (! $selectedOffice) {
            return [];
        }

        if (str_starts_with($division, 'unit:')) {
            $unit = trim(substr($division, strlen('unit:')));
            $allowedUnits = $this->physicalUnitCodesForOffice($selectedOffice);

            return in_array($unit, $allowedUnits, true) ? EmployeePositionMapping::officeCodes($unit) : [];
        }

        // A selected office must match exactly. A branch's physical units
        // are widened only after the user explicitly selects a unit option.
        return EmployeePositionMapping::officeCodes((string) $selectedOffice->kode_kantor_detail);
    }

    private function isBranchOffice(?TbKantor $office): bool
    {
        if (! $office) {
            return false;
        }

        $level = mb_strtoupper(trim((string) $office->level));
        $name = mb_strtoupper(trim((string) $office->nama_kantor));
        $branchCode = trim((string) $office->kode_cabang);

        return in_array($level, ['KC', 'KK', 'KANTOR CABANG', 'KANTOR KAS'], true)
            || str_contains($level, 'CABANG')
            || str_contains($level, 'KAS')
            || str_contains($name, 'KANTOR CABANG')
            || preg_match('/(^|\s)KC(?:\.|\s|$)/', $name) === 1
            || str_contains($name, 'KANKAS')
            || str_contains($name, 'KAN KAS')
            || ($branchCode !== '' && $branchCode !== '000');
    }

    private function physicalUnitCodesForOffice(?TbKantor $selectedOffice): array
    {
        if (! $selectedOffice) {
            return [];
        }

        $selectedCode = trim((string) $selectedOffice->kode_kantor_detail);
        if (! $this->isBranchOffice($selectedOffice)) {
            return $selectedCode === '' ? [] : [$selectedCode];
        }

        $branchCode = trim((string) $selectedOffice->kode_cabang);
        $branchPrefix = substr($selectedCode, 0, 3);
        if ($branchCode === '' && $branchPrefix === '') {
            return $selectedCode === '' ? [] : [$selectedCode];
        }

        $codes = TbKantor::query()
            ->where(function (Builder $builder) use ($branchCode, $branchPrefix): void {
                if ($branchCode !== '') {
                    $builder->whereRaw('TRIM(kode_cabang) = ?', [$branchCode]);
                }

                if ($branchPrefix !== '') {
                    $method = $branchCode !== '' ? 'orWhereRaw' : 'whereRaw';
                    $builder->{$method}('TRIM(kode_kantor_detail) LIKE ?', [$branchPrefix.'%']);
                }
            })
            ->whereNotNull('kode_kantor_detail')
            ->whereRaw("TRIM(kode_kantor_detail) <> ''")
            ->orderBy('kode_kantor_detail')
            ->pluck('kode_kantor_detail')
            ->map(fn ($code): string => trim((string) $code))
            ->filter()
            ->unique()
            ->values();

        if ($selectedCode !== '') {
            $codes->push($selectedCode);
        }

        return $codes->unique()->values()->all();
    }

    private function applyDivisionFilter(Builder $query, string $division, array $masterScopes = []): Builder
    {
        if (str_starts_with($division, 'unit:')) {
            return $query->whereIn('j.unit_kerja', EmployeePositionMapping::officeCodes(substr($division, strlen('unit:'))));
        }

        if (str_starts_with($division, 'division:')) {
            $query->whereRaw('TRIM(mj.nama_unit_kerja) = ?', [substr($division, strlen('division:'))]);

            if ($masterScopes !== []) {
                $query->whereIn('mj.lingkup', $masterScopes);
            }

            return $query;
        }

        if (TbKantor::query()->where('kode_kantor_detail', $division)->exists()) {
            return $query->whereIn('j.unit_kerja', $this->expandLegacyOfficeCodes([$division]));
        }

        $query->whereRaw('TRIM(mj.nama_unit_kerja) = ?', [$division]);

        if ($masterScopes !== []) {
            $query->whereIn('mj.lingkup', $masterScopes);
        }

        return $query;
    }

    private function expandLegacyOfficeCodes(array $codes): array
    {
        $expanded = [];

        foreach ($codes as $code) {
            $code = trim((string) $code);
            if ($code === '') {
                continue;
            }

            $expanded[] = $code;

            // Some legacy rows store the branch code as 3 digits while
            // tb_kantor stores the corresponding detail code as 6 digits.
            // Do not collapse a specific regional code such as 000001 into
            // the central prefix 000. The central office itself is the only
            // case where the three-digit 000 fallback is intentional.
            $prefix = strlen($code) >= 3 ? substr($code, 0, 3) : null;
            if ($prefix !== null && ($prefix !== '000' || $code === '000000')) {
                $expanded[] = $prefix;
            }
        }

        return array_values(array_unique($expanded));
    }

    private function resolveOfficeForFilter(string $office): ?TbKantor
    {
        $office = trim($office);

        if ($office === '') {
            return null;
        }

        $selected = TbKantor::query()
            ->whereRaw('TRIM(kode_kantor_detail) = ?', [$office])
            ->first();

        if ($selected) {
            return $selected;
        }

        // Some deployments send the three-digit branch code instead of the
        // six-digit office-detail code. Resolve it to the branch head office
        // so the dependent unit/division list still works consistently.
        $selected = TbKantor::query()
            ->whereRaw('TRIM(kode_cabang) = ?', [$office])
            ->whereRaw("UPPER(TRIM(level)) = 'KC'")
            ->first();

        if ($selected) {
            return $selected;
        }

        // A few older frontend builds sent the visible office name instead
        // of its code. Accept that representation as well; the response and
        // filtering still use the canonical database codes.
        return TbKantor::query()
            ->whereRaw('LOWER(TRIM(nama_kantor)) = LOWER(?)', [$office])
            ->first();
    }

    private function presentEmployee(TbPegawai $employee): array
    {
        return [
            'id_peg' => $employee->id_peg,
            'nama' => $employee->nama,
            'ttl' => trim(implode(', ', array_filter([$employee->tempat_lhr, $this->formatDate($employee->tgl_lhr)]))),
            'jabatan' => trim((string) $employee->jabatan) ?: $employee->master_jabatan,
            'kantor' => $employee->nama_kantor,
            'divisi' => $employee->divisi,
            'tmt_kerja' => $this->formatDate($employee->tmt_kerja),
            'telp' => $employee->telp,
            'status_kepeg' => $employee->status_kepeg,
            'masa_kerja' => $this->elapsedEmploymentTime($employee->tmt_kerja),
            'masa_jabatan' => $this->elapsedEmploymentTime($employee->active_position_start),
            'tmt_jabatan' => $this->formatDate($employee->active_position_start),
            'status_mutasi' => $employee->jns_mutasi,
            'tgl_mutasi' => $this->formatDate($employee->tgl_mutasi),
        ];
    }

    private function elapsedEmploymentTime(mixed $value): string
    {
        if ($value === null || trim((string) $value) === '' || str_starts_with((string) $value, '0000-')) {
            return '-';
        }
        try {
            $start = Carbon::parse($value)->startOfDay();
            $today = Carbon::today();
            if ($start->year < 1900) {
                return '-';
            }
            if ($start->greaterThan($today)) {
                return 'Belum dimulai';
            }
            $interval = $start->diff($today);

            return $interval->y.' tahun '.$interval->m.' bulan';
        } catch (\Throwable) {
            return '-';
        }
    }

    private function formatDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('d-m-Y');
        }

        try {
            return Carbon::parse((string) $value)->format('d-m-Y');
        } catch (\Throwable) {
            return null;
        }
    }

    private function profilePhotoPaths(string $storedValue): array
    {
        $filename = basename(trim($storedValue));
        if ($filename === '' || $filename === '.') {
            return [];
        }

        $paths = [public_path('uploads/pegawai/'.$filename)];
        if (pathinfo($filename, PATHINFO_EXTENSION) === '') {
            foreach (['jpg', 'jpeg', 'png', 'gif', 'webp'] as $extension) {
                $paths[] = public_path('uploads/pegawai/'.$filename.'.'.$extension);
            }
        }

        return array_values(array_unique($paths));
    }

    private function emptyFormRecord(): array
    {
        return [
            'id_peg' => '',
            'nik' => '',
            'nama' => '',
            'tempat_lhr' => '',
            'tgl_lhr' => '',
            'agama' => '',
            'jk' => '',
            'gol_darah' => '-',
            'status_nikah' => '',
            'status_kepeg' => '',
            'alamat' => '',
            'telp' => '',
            'email' => '',
            'bpjstk' => '',
            'bpjskes' => '',
            'foto' => null,
            'foto_url' => null,
        ];
    }

    private function formRecord(TbPegawai $employee): array
    {
        return [
            'id_peg' => $employee->id_peg,
            'nik' => $employee->nik,
            'nama' => $employee->nama,
            'tempat_lhr' => $employee->tempat_lhr,
            'tgl_lhr' => $employee->tgl_lhr?->format('Y-m-d'),
            'agama' => $employee->agama,
            'jk' => $employee->jk,
            'gol_darah' => $employee->gol_darah,
            'status_nikah' => $employee->status_nikah,
            'status_kepeg' => $employee->status_kepeg,
            'alamat' => $employee->alamat,
            'telp' => $employee->telp,
            'email' => $employee->email,
            'bpjstk' => $employee->bpjstk,
            'bpjskes' => $employee->bpjskes,
            'foto' => $employee->foto,
            'foto_url' => $employee->foto ? route('employees.photo', ['filename' => basename((string) $employee->foto)]) : null,
        ];
    }

    private function parseEmployeeImport(string $path): array
    {
        $xlsx = SimpleXLSX::parse($path);
        if ($xlsx === false) {
            throw ValidationException::withMessages(['file_xlsx' => 'File XLSX tidak dapat dibaca. '.SimpleXLSX::parseError()]);
        }

        $rawRows = $xlsx->rows();
        $header = array_map(fn ($value): string => trim((string) $value), array_shift($rawRows) ?: []);
        if (isset($header[0])) {
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
        }

        while ($header !== [] && end($header) === '') {
            array_pop($header);
        }

        $normalisedHeader = array_map(fn (string $value): string => $this->normaliseImportHeader($value), $header);
        $expectedHeader = array_map(fn (string $value): string => $this->normaliseImportHeader($value), $this->employeeImportTemplate->headers());
        if ($normalisedHeader !== $expectedHeader) {
            throw ValidationException::withMessages(['file_xlsx' => 'Header XLSX tidak sesuai Template_Import_Pegawai_V2.xlsx. Unduh template resmi lalu isi tanpa mengubah nama kolom.']);
        }

        return ['header' => $header, 'rows' => $rawRows];
    }

    private function prepareEmployeeImportRows(array $rawRows): array
    {
        $records = TbPegawai::query()->toBase()->get(['id_peg', 'nama', 'nik']);
        $byId = $records->keyBy('id_peg');
        $byNameNik = $records->keyBy(fn ($employee): string => $this->importMatchKey($employee->nama, $employee->nik));
        $rows = [];
        $seenIds = [];
        $seenMatchKeys = [];

        foreach ($rawRows as $rowIndex => $row) {
            $values = array_map(fn ($value): string => trim((string) $value), array_slice(array_pad($row, 17, ''), 0, 17));
            if (count(array_filter($values, fn (string $value): bool => $value !== '')) === 0) {
                continue;
            }

            $id = $values[0];
            $matchKey = $this->importMatchKey($values[2], $values[1]);
            $match = $byId->get($id);
            $status = $match ? 'update' : ($byNameNik->has($matchKey) ? 'rename' : 'new');
            $errors = $this->importFieldErrors($values);

            if ($id !== '' && isset($seenIds[$id])) {
                $errors[] = 'ID Pegawai duplikat dengan baris '.$seenIds[$id].'.';
            } elseif ($id !== '') {
                $seenIds[$id] = $rowIndex + 2;
            }
            if ($matchKey !== '|' && isset($seenMatchKeys[$matchKey]) && ! $match) {
                $errors[] = 'Kombinasi nama dan NIK duplikat dengan baris '.$seenMatchKeys[$matchKey].'.';
            } elseif ($matchKey !== '|') {
                $seenMatchKeys[$matchKey] = $rowIndex + 2;
            }

            $rows[] = [
                'values' => $values,
                'status' => $errors === [] ? $status : 'invalid',
                'errors' => array_values(array_unique($errors)),
                'row_number' => $rowIndex + 2,
                'existing_id' => $match?->id_peg ?: ($status === 'rename' ? $byNameNik->get($matchKey)?->id_peg : null),
            ];
        }

        return $rows;
    }

    private function importPayload(array $values): array
    {
        $birthDate = $this->parseImportDate($values[4] ?? '');
        $retirementDate = $this->parseImportDate($values[14] ?? '') ?: ($birthDate ? Carbon::parse($birthDate)->addYears(56)->toDateString() : null);

        return [
            'nik' => $this->importedDigits($values[1] ?? '', 16),
            'nama' => mb_substr($values[2] ?? '', 0, 64),
            'tempat_lhr' => mb_substr($values[3] ?? '', 0, 64),
            'tgl_lhr' => $birthDate,
            'agama' => mb_substr($values[5] ?? '', 0, 16),
            'jk' => mb_substr($values[6] ?? '', 0, 12),
            'gol_darah' => mb_substr($values[7] ?? '', 0, 2),
            'status_nikah' => mb_substr($values[8] ?? '', 0, 18),
            'status_kepeg' => mb_substr($values[9] ?? '', 0, 24),
            'alamat' => mb_substr($values[10] ?? '', 0, 255),
            'telp' => $this->importedPhone($values[11] ?? ''),
            'email' => mb_substr($values[12] ?? '', 0, 64),
            'tmt_kerja' => $this->parseImportDate($values[13] ?? ''),
            'tgl_pensiun' => $retirementDate,
            'bpjstk' => $this->importedDigits($values[15] ?? '', 12),
            'bpjskes' => $this->importedDigits($values[16] ?? '', 12),
        ];
    }

    private function importedDigits(string $value, int $maxLength): string
    {
        $value = trim($value);

        return $value === '-' ? '' : mb_substr($value, 0, $maxLength);
    }

    private function importedPhone(string $value, int $maxLength = 13): string
    {
        $value = trim($value);
        if ($value === '' || $value === '-') {
            return '';
        }

        $value = (string) preg_replace('/[\s().-]+/', '', $value);
        if (str_starts_with($value, '+62')) {
            $value = '0'.substr($value, 3);
        } elseif (str_starts_with($value, '62')) {
            $value = '0'.substr($value, 2);
        }

        return mb_substr($value, 0, $maxLength);
    }

    private function importMatchKey(?string $name, ?string $nik): string
    {
        return mb_strtolower(trim((string) $name)).'|'.preg_replace('/[^0-9]/', '', (string) $nik);
    }

    private function importFieldErrors(array $values): array
    {
        $errors = [];
        foreach ([
            0 => ['ID Pegawai', 12, true],
            1 => ['NIK', 16, true],
            2 => ['Nama lengkap', 64, true],
            3 => ['Tempat lahir', 64, true],
            5 => ['Agama', 16, true],
            6 => ['Jenis kelamin', 12, true],
            8 => ['Status nikah', 18, false],
            9 => ['Status kepegawaian', 24, true],
            10 => ['Alamat', 255, true],
            11 => ['No. telepon / WA', 13, false],
            12 => ['Email', 64, true],
            15 => ['No. BPJS Ketenagakerjaan', 12, false],
            16 => ['No. BPJS Kesehatan', 12, false],
        ] as $index => [$label, $maxLength, $required]) {
            $value = $index === 11
                ? $this->importedPhone((string) ($values[$index] ?? ''))
                : trim((string) ($values[$index] ?? ''));
            if ($value === '' || $value === '-') {
                if ($required) {
                    $errors[] = "{$label} wajib diisi";
                }

                continue;
            }

            if (mb_strlen($value) > $maxLength) {
                $errors[] = "{$label} maksimal {$maxLength} karakter";
            }

            if (in_array($index, [1, 11, 15, 16], true) && preg_match('/\A[0-9]+\z/', $value) !== 1) {
                $errors[] = "{$label} hanya boleh berisi angka";
            }
            if (in_array($index, [1, 11, 15, 16], true) && mb_strlen($value) > $maxLength) {
                $errors[] = "{$label} maksimal {$maxLength} digit";
            }
        }

        foreach ([
            4 => ['Tgl lahir', true],
            13 => ['TMT kerja', false],
            14 => ['Tgl pensiun', false],
        ] as $index => [$label, $required]) {
            $value = trim((string) ($values[$index] ?? ''));
            if ($value === '' || $value === '-') {
                if ($required) {
                    $errors[] = "{$label} wajib diisi";
                }
            } elseif ($this->parseImportDate($value) === null) {
                $errors[] = "{$label} tidak valid";
            }
        }

        $email = trim((string) ($values[12] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Email tidak valid';
        }

        return $errors;
    }

    private function normaliseImportHeader(string $value): string
    {
        return mb_strtolower((string) preg_replace('/\s+/', ' ', trim($value)));
    }

    private function parseImportDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || $value === '-') {
            return null;
        }

        if (is_numeric($value) && (int) $value > 1000) {
            return Carbon::create(1899, 12, 30)->addDays((int) $value)->toDateString();
        }

        foreach (['Y-m-d', 'd-m-Y', 'd/m/Y', 'd.m.Y'] as $format) {
            try {
                return Carbon::createFromFormat($format, $value)->toDateString();
            } catch (\Throwable) {
                continue;
            }
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function validatedData(Request $request, bool $isEdit): array
    {
        $rules = [
            'id_peg' => [$isEdit ? 'nullable' : 'required', 'string', 'max:12', $isEdit ? '' : 'unique:tb_pegawai,id_peg'],
            'nik' => ['required', 'string', 'max:16', SimpegFieldRules::DIGITS_ONLY],
            'nama' => ['required', 'string', 'max:64'],
            'tempat_lhr' => ['required', 'string', 'max:64'],
            'tgl_lhr' => ['required', 'date'],
            'agama' => ['required', 'string', 'max:16'],
            'jk' => ['required', 'string', 'max:12'],
            'gol_darah' => ['nullable', 'string', 'max:2'],
            'status_nikah' => ['nullable', 'string', 'max:18'],
            'status_kepeg' => ['required', 'string', 'max:24'],
            'alamat' => ['required', 'string', 'max:255'],
            'telp' => ['required', 'string', 'max:13', SimpegFieldRules::DIGITS_ONLY],
            'email' => ['required', 'email', 'max:64'],
            'bpjstk' => ['nullable', 'string', 'max:12', SimpegFieldRules::DIGITS_ONLY],
            'bpjskes' => ['nullable', 'string', 'max:12', SimpegFieldRules::DIGITS_ONLY],
            'foto' => ['nullable', 'file', 'mimes:jpg,jpeg,png,gif,webp', 'max:'.(int) config('uploads.profile_photo.max_upload_kb', 1024)],
        ];
        $rules['id_peg'] = array_values(array_filter($rules['id_peg']));

        $data = $request->validate($rules, [
            'nik.regex' => 'NIK hanya boleh berisi angka.',
            'telp.regex' => 'Nomor telepon hanya boleh berisi angka.',
            'bpjstk.regex' => 'Nomor BPJS Ketenagakerjaan hanya boleh berisi angka.',
            'bpjskes.regex' => 'Nomor BPJS Kesehatan hanya boleh berisi angka.',
        ]);
        unset($data['foto']);
        if ($isEdit) {
            unset($data['id_peg']);
        }

        return $data;
    }

    private function attachPhoto(Request $request, array &$data, ?string $oldPhoto = null): void
    {
        if (! $request->hasFile('foto')) {
            return;
        }

        $directory = public_path('uploads/pegawai');
        File::ensureDirectoryExists($directory, 0755);
        $file = $request->file('foto');
        $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($data['id_peg'] ?? $request->route('id')));
        $baseName = 'foto_'.$id.'_'.now()->format('YmdHisv').'_'.Str::lower(Str::random(6));
        $name = $this->profileImages->store($file, $directory, $baseName);
        $data['foto'] = $name;

        if ($oldPhoto && basename($oldPhoto) === $oldPhoto) {
            $oldPath = $directory.'/'.$oldPhoto;
            if ($oldPhoto !== $name && File::isFile($oldPath)) {
                File::delete($oldPath);
            }
        }
    }

    private function ensureAdmin(Request $request): void
    {
        abort_unless(in_array(strtolower((string) $request->session()->get('hak_akses')), ['admin', 'it_admin'], true), 403);
    }

    private function ensureStaffAccess(Request $request): void
    {
        abort_unless(in_array(strtolower((string) $request->session()->get('hak_akses')), ['admin', 'superadmin', 'kepala', 'it_admin'], true), 403);
    }
}
