<?php

namespace App\Http\Controllers;

use App\Models\Legacy\TbBiayaPendidikan;
use App\Models\Legacy\TbRecycleBin;
use App\Services\ImportPreviewService;
use App\Services\XlsxExportService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BiayaPendidikanController extends Controller
{
    public function index(Request $request): Response
    {
        $this->ensureStaffAccess($request);

        $year = $request->string('tahun')->trim()->value();
        $quarter = $request->string('kuartal')->trim()->value();
        $category = $request->string('kode_pengembangan')->trim()->value();
        $party = $request->string('kode_pihak')->trim()->value();
        $search = $request->string('search')->trim()->value();

        $query = TbBiayaPendidikan::query()
            ->from('tb_biaya_pendidikan as b')
            ->leftJoin('tb_ref_pengembangan as rp', 'b.kode_pengembangan', '=', 'rp.kode_sandi')
            ->leftJoin('tb_ref_pelaksana as rpl', 'b.kode_pihak', '=', 'rpl.kode_pihak')
            ->when(preg_match('/^\d{4}$/', $year) === 1, fn (Builder $builder) => $builder->whereRaw('YEAR(b.tgl_pengembangan_sdm) = ?', [$year]))
            ->when(in_array($quarter, ['1', '2', '3', '4'], true), function (Builder $builder) use ($quarter): void {
                [$startMonth, $endMonth] = match ($quarter) {
                    '1' => [1, 3],
                    '2' => [4, 6],
                    '3' => [7, 9],
                    default => [10, 12],
                };

                $builder->whereBetween(DB::raw('MONTH(b.tgl_pengembangan_sdm)'), [$startMonth, $endMonth]);
            })
            ->when($category !== '', fn (Builder $builder) => $builder->where('b.kode_pengembangan', $category))
            ->when($party !== '', fn (Builder $builder) => $builder->where('b.kode_pihak', $party))
            ->when($search !== '', function (Builder $builder) use ($search): void {
                $like = "%{$search}%";
                $builder->where(function (Builder $scope) use ($like): void {
                    $scope->where('b.pengembangan_sdm', 'like', $like)
                        ->orWhere('b.pihak_pelaksana', 'like', $like)
                        ->orWhere('rp.kategori', 'like', $like)
                        ->orWhere('rpl.nama_pihak', 'like', $like);
                });
            });

        $allMasters = TbBiayaPendidikan::query()
            ->from('tb_biaya_pendidikan as b')
            ->leftJoin('tb_ref_pengembangan as rp', 'b.kode_pengembangan', '=', 'rp.kode_sandi')
            ->leftJoin('tb_ref_pelaksana as rpl', 'b.kode_pihak', '=', 'rpl.kode_pihak')
            ->select('b.*', 'rp.kategori as nama_kategori', 'rpl.nama_pihak as jenis_pihak')
            ->get();
        $participantGroups = $this->participantActivityGroups();
        $masterById = $allMasters->keyBy('biaya_id');
        $masterByActivity = $allMasters->filter(fn (TbBiayaPendidikan $master): bool => $this->activityKey(
            (string) $master->pengembangan_sdm,
            (string) $master->pihak_pelaksana,
            $master->tgl_pengembangan_sdm?->format('Y-m-d'),
        ) !== '')->keyBy(fn (TbBiayaPendidikan $master): string => $this->activityKey(
            (string) $master->pengembangan_sdm,
            (string) $master->pihak_pelaksana,
            $master->tgl_pengembangan_sdm?->format('Y-m-d'),
        ));

        $realizedRows = $this->realizedActivityRows($participantGroups, $masterById, $masterByActivity);
        $realizedMasterIds = $realizedRows
            ->pluck('master_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->flip();

        $plannedRows = $query
            ->select('b.*', 'rp.kategori as nama_kategori', 'rpl.nama_pihak as jenis_pihak')
            ->orderByDesc('b.tgl_pengembangan_sdm')
            ->orderByDesc('b.created_at')
            ->get()
            ->reject(fn (TbBiayaPendidikan $item): bool => $realizedMasterIds->has((int) $item->biaya_id))
            ->map(fn (TbBiayaPendidikan $item): array => $this->presentRecord($item))
            ->values();

        $realizedRows = $this->filterRealizedRows($realizedRows, $year, $quarter, $category, $party, $search)
            ->sortByDesc(fn (array $item): string => (string) ($item['tanggal_raw'] ?? ''))
            ->values()
            ->map(fn (array $item): array => $this->presentActivityRecord($item))
            ->values();
        $activityRows = $plannedRows->concat($realizedRows)
            ->sortByDesc(fn (array $item): string => (string) ($item['tanggal_raw'] ?? ''))->values();
        $plannedRows = $activityRows->where('status_key', 'rencana')->values();
        $progressRows = $activityRows->where('status_key', 'on_progress')->values();
        $realizedRows = $activityRows->where('status_key', 'terealisasi')->values();
        $perPage = min(max($request->integer('per_page', 10), 1), 50);
        $plannedItems = $this->paginateCollection($plannedRows, $perPage, $request, 'rencana_page');
        $progressItems = $this->paginateCollection($progressRows, $perPage, $request, 'progress_page');
        $realizedItems = $this->paginateCollection($realizedRows, $perPage, $request, 'realisasi_page');

        return Inertia::render('BiayaPendidikan/Index', [
            'summaryCards' => [
                ['label' => 'Kegiatan direncanakan', 'value' => $plannedRows->count(), 'unit' => 'kegiatan'],
                ['label' => 'Kegiatan on progress', 'value' => $progressRows->count(), 'unit' => 'kegiatan'],
                ['label' => 'Kegiatan terealisasi', 'value' => $realizedRows->count(), 'unit' => 'kegiatan'],
                ['label' => 'Realisasi biaya', 'value' => $realizedRows->sum('realisasi_biaya'), 'format' => 'currency'],
            ],
            'items' => $plannedItems,
            'plannedItems' => $plannedItems,
            'progressItems' => $progressItems,
            'realizedItems' => $realizedItems,
            'years' => $this->years(),
            ...$this->referenceData(),
            'filters' => [
                'tahun' => $year,
                'kuartal' => in_array($quarter, ['1', '2', '3', '4'], true) ? $quarter : '',
                'kode_pengembangan' => $category,
                'kode_pihak' => $party,
                'search' => $search,
            ],
            'canManage' => $this->canManage($request),
        ]);
    }

    public function create(Request $request): Response
    {
        $this->ensureCanManage($request);

        return Inertia::render('BiayaPendidikan/Form', [
            'mode' => 'create',
            'record' => null,
            ...$this->referenceData(),
        ]);
    }

    public function edit(Request $request, int $id): Response
    {
        $this->ensureCanManage($request);
        $record = TbBiayaPendidikan::query()->findOrFail($id);

        return Inertia::render('BiayaPendidikan/Form', [
            'mode' => 'edit',
            'record' => $this->formRecord($record),
            ...$this->referenceData(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->ensureCanManage($request);
        $data = $this->validatedData($request);
        $actor = $this->actor($request);

        TbBiayaPendidikan::query()->create([
            ...$data,
            'created' => now()->toDateString(),
            'created_by' => $actor,
        ]);

        return to_route('biaya-pendidikan.index')->with('success', 'Data kegiatan diklat berhasil disimpan.');
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $this->ensureCanManage($request);
        $record = TbBiayaPendidikan::query()->findOrFail($id);
        $record->update([
            ...$this->validatedData($request),
            'updated_at' => now(),
            'updated_by' => $this->actor($request),
        ]);

        return to_route('biaya-pendidikan.index')->with('success', 'Data kegiatan diklat berhasil diperbarui.');
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        $this->ensureCanManage($request);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        DB::transaction(function () use ($request, $id, $validated): void {
            $record = TbBiayaPendidikan::query()->lockForUpdate()->findOrFail($id);

            if (DB::table('tb_diklat')->where('diklat_id', $record->biaya_id)->exists()) {
                throw ValidationException::withMessages([
                    'delete' => 'Kegiatan tidak dapat dihapus karena sudah memiliki peserta terdaftar.',
                ]);
            }

            TbRecycleBin::query()->create([
                'tabel_by' => 'tb_biaya_pendidikan',
                'data_json' => json_encode($record->getAttributes(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'alasan' => $validated['reason'],
                'created_by' => $request->session()->get('nama_user', 'Admin'),
                'created' => now(),
            ]);

            $record->delete();
        });

        return to_route('biaya-pendidikan.index')->with('success', 'Data dipindahkan ke Recycle Bin.');
    }

    public function importForm(Request $request): Response
    {
        $this->ensureCanManage($request);

        return Inertia::render('BiayaPendidikan/Import', [
            'preview' => null,
            'previewToken' => null,
        ]);
    }

    public function previewImport(Request $request, ImportPreviewService $previewStore): Response|JsonResponse
    {
        $this->ensureCanManage($request);
        $file = $this->validatedImportFile($request);
        $rows = $this->readImportRows($file->getRealPath(), strtolower($file->getClientOriginalExtension()));

        if (count($rows) < 2) {
            throw ValidationException::withMessages(['file_excel' => 'File import harus memiliki header dan minimal satu baris data.']);
        }

        $this->validateImportHeader(array_shift($rows) ?: []);
        $previewRows = array_map(fn (array $row): array => $this->previewRow($row), $rows);
        $previewToken = null;
        if ($previewRows !== [] && ! collect($previewRows)->contains(fn (array $row): bool => $row['errors'] !== [])) {
            $previewToken = $previewStore->create(
                $request,
                'biaya_pendidikan_import_previews',
                'biaya-pendidikan-import-previews',
                $file,
            );
        }

        if ($request->expectsJson()) {
            $visibleRows = array_values(array_slice($previewRows, 0, 15));

            return response()->json([
                'columns' => [
                    'Kode Kategori',
                    'Kode Pihak',
                    'Judul Pengembangan SDM',
                    'Waktu Pelaksanaan',
                    'Nama Pihak',
                    'Jumlah SDM',
                    'Total Biaya',
                    'Tgl Mulai (YYYY-MM-DD)',
                ],
                'preview' => array_map(
                    static fn (array $row, int $index): array => [
                        'row_number' => $index + 2,
                        'status' => $row['status'],
                        'errors' => $row['errors'],
                        'values' => [
                            $row['kode_kategori'],
                            $row['kode_pihak'],
                            $row['judul'],
                            $row['waktu'],
                            $row['pihak'],
                            $row['jumlah_sdm'],
                            (string) $row['total_biaya'],
                            $row['tanggal'],
                        ],
                    ],
                    $visibleRows,
                    array_keys($visibleRows),
                ),
                'rows' => $previewRows,
                'total' => count($previewRows),
                'invalid_count' => count(array_filter($previewRows, static fn (array $row): bool => $row['errors'] !== [])),
                'token' => $previewToken,
            ]);
        }

        return Inertia::render('BiayaPendidikan/Import', [
            'preview' => array_slice($previewRows, 0, 15),
            'previewToken' => $previewToken,
        ]);
    }

    public function importRows(Request $request, ImportPreviewService $previewStore): RedirectResponse
    {
        $this->ensureCanManage($request);
        $validated = $request->validate(['preview_token' => ['required', 'uuid']]);
        $preview = $previewStore->resolve($request, 'biaya_pendidikan_import_previews', $validated['preview_token']);
        abort_unless($preview !== null, 422, 'Preview import tidak berlaku. Unggah kembali file kegiatan diklat untuk melanjutkan.');

        $rows = $this->readImportRows($preview['full_path'], 'xlsx');
        if (count($rows) < 2) {
            throw ValidationException::withMessages(['preview_token' => 'File preview tidak lagi memiliki data. Unggah ulang file.']);
        }
        $this->validateImportHeader(array_shift($rows) ?: []);

        $rowErrors = [];
        foreach ($rows as $index => $row) {
            $errors = $this->importRowErrors((array) $row);
            foreach ($errors as $error) {
                $rowErrors[] = 'Baris '.($index + 2).': '.$error;
            }
        }

        if ($rowErrors !== []) {
            throw ValidationException::withMessages(['preview_token' => implode(' ', $rowErrors)]);
        }

        $summary = ['inserted' => 0, 'updated' => 0, 'skipped' => 0];
        $actor = $this->actor($request);

        DB::transaction(function () use (&$summary, $rows, $actor): void {
            foreach ($rows as $row) {
                $this->saveImportRow($row, $actor, $summary);
            }
        });

        $previewStore->consume($request, 'biaya_pendidikan_import_previews', $validated['preview_token']);

        return to_route('biaya-pendidikan.index')->with(
            'success',
            "Import kegiatan diklat selesai. Data baru: {$summary['inserted']}, diperbarui: {$summary['updated']}, dilewati: {$summary['skipped']}."
        );
    }

    public function downloadTemplate(Request $request, XlsxExportService $xlsxExport): StreamedResponse
    {
        $this->ensureCanManage($request);

        $categories = DB::table('tb_ref_pengembangan')
            ->orderBy('kode_sandi')
            ->pluck('kode_sandi')
            ->map(fn ($value): string => (string) $value)
            ->all();
        $parties = DB::table('tb_ref_pelaksana')
            ->orderBy('kode_pihak')
            ->pluck('kode_pihak')
            ->map(fn ($value): string => (string) $value)
            ->all();
        $categoryExample = $categories[0] ?? 'KATEGORI-CONTOH';
        $partyExample = $parties[0] ?? '';

        $content = $xlsxExport->makeTemplate(
            [
                'Kode Kategori',
                'Kode Pihak',
                'Judul Pengembangan SDM',
                'Waktu Pelaksanaan',
                'Nama Pihak',
                'Jumlah SDM',
                'Total Biaya',
                'Tgl Mulai (YYYY-MM-DD)',
            ],
            'Template Biaya Pendidikan',
            [[$categoryExample, $partyExample, 'Contoh kegiatan pengembangan SDM', '2 hari', 'Pihak penyelenggara contoh', 3, 15000000, '2026-02-10']],
            [
                'kode_kategori' => ['title' => 'Kode kategori', 'values' => $categories],
                'kode_pihak' => ['title' => 'Kode pihak (opsional)', 'values' => $parties],
            ],
            [
                ['column' => 'A', 'list' => 'kode_kategori'],
                ['column' => 'B', 'list' => 'kode_pihak'],
            ],
        );

        return response()->streamDownload(static function () use ($content): void {
            echo $content;
        }, 'Template_Import_Biaya_Pendidikan.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function participants(Request $request, int $id): JsonResponse
    {
        $this->ensureStaffAccess($request);
        $record = TbBiayaPendidikan::query()->findOrFail($id);
        $page = max($request->integer('page', 1), 1);
        $requestedPerPage = $request->integer('per_page', 10);
        $perPage = in_array($requestedPerPage, [10, 20, 30, 40, 50], true) ? $requestedPerPage : 10;

        $hasLinkedParticipants = DB::table('tb_diklat')->where('diklat_id', $record->biaya_id)->exists();

        $query = DB::table('tb_diklat as d')
            ->leftJoin('tb_pegawai as p', 'p.id_peg', '=', 'd.id_peg')
            ->leftJoin('tb_jabatan as j', function ($join): void {
                $join->on('j.id_peg', '=', 'd.id_peg')->where('j.status_jab', 'Aktif');
            })
            ->leftJoin('tb_kantor as k', 'j.unit_kerja', '=', 'k.kode_kantor_detail')
            ->when($hasLinkedParticipants, fn ($builder) => $builder->where('d.diklat_id', $record->biaya_id))
            ->when(! $hasLinkedParticipants, fn ($builder) => $builder
                ->where('d.diklat', $record->pengembangan_sdm)
                ->where('d.penyelenggara', $record->pihak_pelaksana)
                ->where('d.date_reg', $record->tgl_pengembangan_sdm));

        $total = (clone $query)->count();
        $participants = $query
            ->select('p.nama', 'p.id_peg', 'j.jabatan', 'k.nama_kantor')
            ->orderBy('p.nama')
            ->orderBy('p.id_peg')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get()
            ->map(fn ($item, $index): array => [
                'no' => (($page - 1) * $perPage) + $index + 1,
                'nama' => $item->nama ?: '-',
                'id_peg' => $item->id_peg ?: '-',
                'jabatan' => $item->jabatan ?: '-',
                'unit_kerja' => $item->nama_kantor ?: '-',
            ])
            ->all();

        return response()->json([
            'data' => $participants,
            'summary' => [
                'total_orang' => $total,
                'total_biaya' => (int) ((clone $query)->sum(DB::raw('COALESCE(d.biaya_per_peserta, d.biaya, 0)'))),
            ],
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total_pages' => max((int) ceil($total / $perPage), 1),
                'total_data' => $total,
            ],
        ]);
    }

    public function participantsLegacy(Request $request): JsonResponse
    {
        $this->ensureStaffAccess($request);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'party' => ['nullable', 'string', 'max:255'],
            'date' => ['required', 'date'],
        ]);
        $page = max($request->integer('page', 1), 1);
        $requestedPerPage = $request->integer('per_page', 10);
        $perPage = in_array($requestedPerPage, [10, 20, 30, 40, 50], true) ? $requestedPerPage : 10;

        $query = DB::table('tb_diklat as d')
            ->leftJoin('tb_pegawai as p', 'p.id_peg', '=', 'd.id_peg')
            ->leftJoin('tb_jabatan as j', function ($join): void {
                $join->on('j.id_peg', '=', 'd.id_peg')->where('j.status_jab', 'Aktif');
            })
            ->leftJoin('tb_kantor as k', 'j.unit_kerja', '=', 'k.kode_kantor_detail')
            ->where('d.diklat', $validated['title'])
            ->where(function ($builder) use ($validated): void {
                $party = (string) ($validated['party'] ?? '');
                $builder->where('d.penyelenggara', $party);
                if ($party === '') {
                    $builder->orWhereNull('d.penyelenggara');
                }
            })
            ->whereDate('d.date_reg', $validated['date']);

        $total = (clone $query)->count();
        $participants = $query
            ->select('p.nama', 'p.id_peg', 'j.jabatan', 'k.nama_kantor')
            ->orderBy('p.nama')
            ->orderBy('p.id_peg')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get()
            ->map(fn ($item, $index): array => [
                'no' => (($page - 1) * $perPage) + $index + 1,
                'nama' => $item->nama ?: '-',
                'id_peg' => $item->id_peg ?: '-',
                'jabatan' => $item->jabatan ?: '-',
                'unit_kerja' => $item->nama_kantor ?: '-',
            ])
            ->all();

        return response()->json([
            'data' => $participants,
            'summary' => [
                'total_orang' => $total,
                'total_biaya' => (int) ((clone $query)->sum(DB::raw('COALESCE(d.biaya_per_peserta, d.biaya, 0)'))),
            ],
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total_pages' => max((int) ceil($total / $perPage), 1),
                'total_data' => $total,
            ],
        ]);
    }

    private function validatedData(Request $request): array
    {
        $validated = $request->validate([
            'kode_pengembangan' => ['required', 'string', 'max:10', Rule::exists('tb_ref_pengembangan', 'kode_sandi')],
            'kode_pihak' => ['nullable', 'string', 'max:5', Rule::exists('tb_ref_pelaksana', 'kode_pihak')],
            'pengembangan_sdm' => ['required', 'string', 'max:255'],
            'pihak_pelaksana' => ['nullable', 'string', 'max:255'],
            'waktu_pelaksanaan' => ['nullable', 'string', 'max:100'],
            'jumlah_sdm' => ['required', 'integer', 'min:1'],
            'total_biaya' => ['nullable', 'string', 'max:32', 'regex:/^\d+$/'],
            'tgl_pengembangan_sdm' => ['required', 'date'],
        ]);

        $validated['total_biaya'] = ($validated['total_biaya'] ?? '') === ''
            ? 0
            : (int) preg_replace('/[^0-9]/', '', $validated['total_biaya']);

        return $validated;
    }

    private function validatedImportFile(Request $request): mixed
    {
        $request->validate(['file_excel' => ['required', 'file', 'max:5120']]);
        $file = $request->file('file_excel');
        $extension = strtolower((string) $file?->getClientOriginalExtension());

        if ($extension !== 'xlsx') {
            throw ValidationException::withMessages(['file_excel' => 'Gunakan file XLSX dari template resmi.']);
        }

        return $file;
    }

    private function readImportRows(string $path, string $extension): array
    {
        if (! class_exists(\ZipArchive::class)) {
            throw ValidationException::withMessages(['file_excel' => 'Server belum mengaktifkan pembaca XLSX.']);
        }

        $zip = new \ZipArchive;

        if ($zip->open($path) !== true) {
            throw ValidationException::withMessages(['file_excel' => 'File XLSX tidak dapat dibuka.']);
        }

        $sharedStrings = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');

        if ($sharedXml !== false) {
            $shared = simplexml_load_string($sharedXml);
            if ($shared instanceof \SimpleXMLElement) {
                $shared->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            }

            foreach ($shared instanceof \SimpleXMLElement ? ($shared->xpath('//x:si') ?: []) : [] as $item) {
                $item->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $value = '';
                foreach ($item->xpath('.//x:t') ?: [] as $text) {
                    $value .= (string) $text;
                }
                $sharedStrings[] = $value;
            }
        }

        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        if ($sheetXml === false) {
            throw ValidationException::withMessages(['file_excel' => 'Sheet pertama XLSX tidak ditemukan.']);
        }

        $sheet = simplexml_load_string($sheetXml);
        if (! $sheet instanceof \SimpleXMLElement) {
            throw ValidationException::withMessages(['file_excel' => 'Isi XLSX tidak dapat dibaca.']);
        }

        $sheet->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $rows = [];

        foreach ($sheet->xpath('//x:sheetData/x:row') ?: [] as $rowNode) {
            $rowNode->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $row = [];

            foreach ($rowNode->xpath('./x:c') ?: [] as $cell) {
                $cell->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $reference = (string) $cell['r'];
                preg_match('/^([A-Z]+)/', $reference, $matches);
                $column = $this->columnIndex($matches[1] ?? 'A');
                $type = (string) $cell['t'];
                $value = '';

                if ($type === 'inlineStr') {
                    foreach ($cell->xpath('.//x:t') ?: [] as $text) {
                        $value .= (string) $text;
                    }
                } else {
                    $value = (string) ($cell->v ?? '');
                    if ($type === 's' && $value !== '') {
                        $value = $sharedStrings[(int) $value] ?? '';
                    }
                }

                $row[$column] = trim($value);
            }

            if ($row !== []) {
                ksort($row);
                $lastColumn = max(array_keys($row));
                $rows[] = array_map(fn (int $index): string => (string) ($row[$index] ?? ''), range(0, $lastColumn));
            }
        }

        return $rows;
    }

    private function columnIndex(string $letters): int
    {
        $index = 0;

        foreach (str_split($letters) as $letter) {
            $index = ($index * 26) + ord($letter) - 64;
        }

        return max($index - 1, 0);
    }

    private function previewRow(array $row): array
    {
        $date = $this->parseImportDate(trim((string) ($row[7] ?? '')));
        $title = trim((string) ($row[2] ?? ''));
        $party = trim((string) ($row[4] ?? ''));
        $errors = $this->importRowErrors($row);
        $duplicate = $title !== '' && $date !== '' && TbBiayaPendidikan::query()
            ->where('pengembangan_sdm', $title)
            ->where('pihak_pelaksana', $party)
            ->where('tgl_pengembangan_sdm', $date)
            ->exists();

        return [
            'status' => $errors !== [] ? 'Perlu diperiksa' : ($duplicate ? 'Update data' : 'Data baru'),
            'kode_kategori' => trim((string) ($row[0] ?? '')),
            'kode_pihak' => trim((string) ($row[1] ?? '')),
            'judul' => $title,
            'waktu' => trim((string) ($row[3] ?? '')),
            'pihak' => $party,
            'jumlah_sdm' => trim((string) ($row[5] ?? '')),
            'total_biaya' => (int) preg_replace('/[^0-9]/', '', (string) ($row[6] ?? '0')),
            'tanggal' => $date,
            'errors' => $errors,
        ];
    }

    private function validateImportHeader(array $header): void
    {
        $normalized = array_map(fn ($value): string => strtoupper((string) preg_replace('/[^A-Z0-9]+/i', '_', trim((string) $value))), $header);
        $expected = [
            ['KODE_KATEGORI', 'KODE_KATEGORI_LIHAT_SHEET_2'],
            ['KODE_PIHAK', 'KODE_PIHAK_LIHAT_SHEET_3'],
            ['JUDUL_PENGEMBANGAN_SDM', 'JUDUL'],
            ['WAKTU_PELAKSANAAN', 'WAKTU'],
            ['NAMA_PIHAK', 'NAMA_PIHAK_TEKS_MANUAL', 'PIHAK'],
            ['JUMLAH_SDM', 'JUMLAH_SDM_ANGKA', 'JUMLAH'],
            ['TOTAL_BIAYA', 'TOTAL_BIAYA_ANGKA', 'BIAYA'],
            ['TGL_MULAI_YYYY_MM_DD', 'TANGGAL'],
        ];

        foreach ($expected as $index => $allowed) {
            if (! isset($normalized[$index]) || ! in_array($normalized[$index], $allowed, true)) {
                throw ValidationException::withMessages([
                    'file_excel' => 'Header XLSX tidak sesuai pada kolom '.($index + 1).'. Unduh dan gunakan template resmi.',
                ]);
            }
        }
    }

    private function importRowErrors(array $row): array
    {
        $errors = [];
        $category = trim((string) ($row[0] ?? ''));
        $partyCode = trim((string) ($row[1] ?? ''));
        $title = trim((string) ($row[2] ?? ''));
        $duration = trim((string) ($row[3] ?? ''));
        $partyName = trim((string) ($row[4] ?? ''));
        $participants = trim((string) ($row[5] ?? ''));
        $cost = trim((string) ($row[6] ?? ''));
        $date = trim((string) ($row[7] ?? ''));

        if ($category === '' || $this->lookupCode('tb_ref_pengembangan', 'kode_sandi', 'kategori', $category) === null) {
            $errors[] = 'kode kategori tidak ditemukan.';
        }
        if ($partyCode !== '' && $this->lookupCode('tb_ref_pelaksana', 'kode_pihak', 'nama_pihak', $partyCode) === null) {
            $errors[] = 'kode pihak tidak ditemukan.';
        }
        if ($title === '') {
            $errors[] = 'judul kegiatan wajib diisi.';
        } elseif (mb_strlen($title) > 255) {
            $errors[] = 'judul kegiatan maksimal 255 karakter.';
        }
        if (mb_strlen($duration) > 100) {
            $errors[] = 'waktu pelaksanaan maksimal 100 karakter.';
        }
        if (mb_strlen($partyName) > 255) {
            $errors[] = 'nama pihak maksimal 255 karakter.';
        }
        if ($participants === '' || ! preg_match('/^\d+$/', $participants) || (int) $participants < 1) {
            $errors[] = 'jumlah SDM harus berupa bilangan minimal 1.';
        }
        if ($cost !== '' && ! preg_match('/^(?:rp\s*)?[0-9][0-9.,\s]*$/i', $cost)) {
            $errors[] = 'total biaya harus berupa angka.';
        }
        if ($date === '' || $this->parseImportDate($date) === '') {
            $errors[] = 'tanggal mulai tidak valid.';
        }

        return $errors;
    }

    private function saveImportRow(array $row, string $actor, array &$summary): void
    {
        $title = trim((string) ($row[2] ?? ''));
        $date = $this->parseImportDate(trim((string) ($row[7] ?? '')));

        if ($title === '' || $date === '') {
            $summary['skipped']++;

            return;
        }

        $party = trim((string) ($row[4] ?? ''));
        $payload = [
            'kode_pengembangan' => $this->lookupCode('tb_ref_pengembangan', 'kode_sandi', 'kategori', $row[0] ?? null),
            'kode_pihak' => $this->lookupCode('tb_ref_pelaksana', 'kode_pihak', 'nama_pihak', $row[1] ?? null),
            'waktu_pelaksanaan' => $this->limitImportValue($row[3] ?? null, 100),
            'pengembangan_sdm' => mb_substr($title, 0, 255),
            'pihak_pelaksana' => $party === '' ? null : mb_substr($party, 0, 255),
            'jumlah_sdm' => max((int) preg_replace('/[^0-9]/', '', (string) ($row[5] ?? '0')), 0),
            'total_biaya' => (int) preg_replace('/[^0-9]/', '', (string) ($row[6] ?? '0')),
            'tgl_pengembangan_sdm' => $date,
        ];

        if ($payload['jumlah_sdm'] < 1) {
            $summary['skipped']++;

            return;
        }

        $record = TbBiayaPendidikan::query()
            ->where('pengembangan_sdm', $title)
            ->where('pihak_pelaksana', $party)
            ->where('tgl_pengembangan_sdm', $date)
            ->first();

        if ($record) {
            $record->update([...$payload, 'updated_at' => now(), 'updated_by' => $actor]);
            $summary['updated']++;

            return;
        }

        TbBiayaPendidikan::query()->create([...$payload, 'created' => now()->toDateString(), 'created_by' => $actor]);
        $summary['inserted']++;
    }

    private function lookupCode(string $table, string $codeColumn, string $nameColumn, mixed $input): ?string
    {
        $value = trim((string) $input);

        if ($value === '') {
            return null;
        }

        $code = DB::table($table)->where($codeColumn, $value)->value($codeColumn);

        if ($code !== null) {
            return (string) $code;
        }

        $code = DB::table($table)->where($nameColumn, 'like', "%{$value}%")->value($codeColumn);

        return $code === null ? null : (string) $code;
    }

    private function limitImportValue(mixed $value, int $length): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $length);
    }

    private function parseImportDate(string $value): string
    {
        if ($value === '' || $value === '-') {
            return '';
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
            return '';
        }
    }

    private function participantActivityGroups(): Collection
    {
        return DB::table('tb_diklat as d')
            ->select('d.diklat_id', 'd.diklat', 'd.penyelenggara', 'd.date_reg')
            ->selectRaw('COUNT(*) as peserta_terdaftar')
            ->selectRaw('COALESCE(SUM(COALESCE(d.biaya_per_peserta, d.biaya, 0)), 0) as realisasi_biaya')
            ->groupBy('d.diklat_id', 'd.diklat', 'd.penyelenggara', 'd.date_reg')
            ->get();
    }

    private function realizedActivityRows(Collection $participantGroups, Collection $masterById, Collection $masterByActivity): Collection
    {
        $rows = [];

        foreach ($participantGroups as $group) {
            $title = trim((string) ($group->diklat ?? ''));
            $party = trim((string) ($group->penyelenggara ?? ''));
            $date = $group->date_reg ? Carbon::parse($group->date_reg)->format('Y-m-d') : null;
            $usesLegacyActivity = ! $group->diklat_id;
            $master = $group->diklat_id
                ? $masterById->get((int) $group->diklat_id)
                : $masterByActivity->get($this->activityKey($title, $party, $date));
            $key = $master
                ? 'master:'.(int) $master->biaya_id
                : 'legacy:'.$this->activityKey($title, $party, $date);

            if (! isset($rows[$key])) {
                $rows[$key] = [
                    'master_id' => $master?->biaya_id,
                    'biaya_id' => $master?->biaya_id,
                    'kode_pengembangan' => $master?->kode_pengembangan,
                    'kode_pihak' => $master?->kode_pihak,
                    'kategori' => $master?->nama_kategori ?: 'Riwayat pelatihan',
                    'jenis_pihak' => $master?->jenis_pihak ?: 'Data historis',
                    'pengembangan_sdm' => $master?->pengembangan_sdm ?: ($title ?: '-'),
                    'pihak_pelaksana' => $master?->pihak_pelaksana ?: ($party ?: '-'),
                    'waktu_pelaksanaan' => $master?->waktu_pelaksanaan ?: '-',
                    'tanggal_raw' => $master?->tgl_pengembangan_sdm?->format('Y-m-d') ?: $date,
                    'jumlah_sdm' => (int) ($master?->jumlah_sdm ?? 0),
                    'total_biaya' => (int) ($master?->total_biaya ?? 0),
                    'peserta_terdaftar' => 0,
                    'realisasi_biaya' => 0,
                    'is_legacy' => ! $master || $usesLegacyActivity,
                    'legacy_title' => (! $master || $usesLegacyActivity) ? $title : null,
                    'legacy_party' => (! $master || $usesLegacyActivity) ? $party : null,
                    'legacy_date' => (! $master || $usesLegacyActivity) ? $date : null,
                ];
            }

            if ($usesLegacyActivity) {
                $rows[$key]['is_legacy'] = true;
                $rows[$key]['legacy_title'] = $title;
                $rows[$key]['legacy_party'] = $party;
                $rows[$key]['legacy_date'] = $date;
            }

            $rows[$key]['peserta_terdaftar'] += (int) ($group->peserta_terdaftar ?? 0);
            $rows[$key]['realisasi_biaya'] += (int) ($group->realisasi_biaya ?? 0);
        }

        return collect(array_values($rows));
    }

    private function filterRealizedRows(Collection $rows, string $year, string $quarter, string $category, string $party, string $search): Collection
    {
        return $rows->filter(function (array $item) use ($year, $quarter, $category, $party, $search): bool {
            $date = (string) ($item['tanggal_raw'] ?? '');
            if (preg_match('/^\d{4}$/', $year) === 1 && ! str_starts_with($date, $year)) {
                return false;
            }

            if (in_array($quarter, ['1', '2', '3', '4'], true)) {
                $month = (int) substr($date, 5, 2);
                [$startMonth, $endMonth] = match ($quarter) {
                    '1' => [1, 3],
                    '2' => [4, 6],
                    '3' => [7, 9],
                    default => [10, 12],
                };
                if ($month < $startMonth || $month > $endMonth) {
                    return false;
                }
            }

            if ($category !== '' && (string) ($item['kode_pengembangan'] ?? '') !== $category) {
                return false;
            }
            if ($party !== '' && (string) ($item['kode_pihak'] ?? '') !== $party) {
                return false;
            }
            if ($search !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    $item['pengembangan_sdm'] ?? '',
                    $item['pihak_pelaksana'] ?? '',
                    $item['kategori'] ?? '',
                    $item['jenis_pihak'] ?? '',
                ]));
                if (! str_contains($haystack, mb_strtolower($search))) {
                    return false;
                }
            }

            return true;
        });
    }

    private function activityKey(string $title, string $party, ?string $date): string
    {
        $title = trim($title);
        $date = trim((string) $date);

        return $title === '' || $date === '' ? '' : implode("\0", [$title, trim($party), $date]);
    }

    private function paginateCollection(Collection $items, int $perPage, Request $request, string $pageName): LengthAwarePaginator
    {
        $page = max((int) $request->integer($pageName, 1), 1);
        $paginator = new LengthAwarePaginator(
            $items->forPage($page, $perPage)->values(),
            $items->count(),
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'pageName' => $pageName,
            ],
        );

        return $paginator->appends($request->except(['page', 'rencana_page', 'realisasi_page']));
    }

    private function activityStatus(?string $date, int $participants): array
    {
        // Training dates are calendar dates; complete them only after that day in WIB.
        if ($participants > 0 && $date && $date < Carbon::now('Asia/Jakarta')->toDateString()) {
            return ['status' => 'Sudah Terealisasi', 'status_key' => 'terealisasi'];
        }

        return $participants > 0
            ? ['status' => 'On Progress', 'status_key' => 'on_progress']
            : ['status' => 'Rencana', 'status_key' => 'rencana'];
    }

    private function presentActivityRecord(array $item): array
    {
        $date = $item['tanggal_raw'] ?? null;

        return [
            'biaya_id' => $item['biaya_id'] ?? null,
            'kategori' => $item['kategori'] ?: '-',
            'jenis_pihak' => $item['jenis_pihak'] ?: '-',
            'pengembangan_sdm' => $item['pengembangan_sdm'] ?: '-',
            'pihak_pelaksana' => $item['pihak_pelaksana'] ?: '-',
            'waktu_pelaksanaan' => $item['waktu_pelaksanaan'] ?: '-',
            'tanggal' => $date ? Carbon::parse($date)->format('d-m-Y') : '-',
            'tanggal_raw' => $date,
            'jumlah_sdm' => (int) ($item['jumlah_sdm'] ?? 0),
            'total_biaya' => (int) ($item['total_biaya'] ?? 0),
            'peserta_terdaftar' => (int) ($item['peserta_terdaftar'] ?? 0),
            'realisasi_biaya' => (int) ($item['realisasi_biaya'] ?? 0),
            ...$this->activityStatus($date, (int) ($item['peserta_terdaftar'] ?? 0)),
            'is_legacy' => (bool) ($item['is_legacy'] ?? false),
            'legacy_title' => $item['legacy_title'] ?? null,
            'legacy_party' => $item['legacy_party'] ?? null,
            'legacy_date' => $item['legacy_date'] ?? null,
        ];
    }

    private function presentRecord(TbBiayaPendidikan $item): array
    {
        $date = $item->tgl_pengembangan_sdm;

        return [
            'biaya_id' => $item->biaya_id,
            'kategori' => $item->nama_kategori ?: ($item->kode_pengembangan ?: '-'),
            'jenis_pihak' => $item->jenis_pihak ?: '-',
            'pengembangan_sdm' => $item->pengembangan_sdm ?: '-',
            'pihak_pelaksana' => $item->pihak_pelaksana ?: '-',
            'waktu_pelaksanaan' => $item->waktu_pelaksanaan ?: '-',
            'tanggal' => $date ? $date->format('d-m-Y') : '-',
            'tanggal_raw' => $date?->format('Y-m-d'),
            'jumlah_sdm' => (int) ($item->jumlah_sdm ?? 0),
            'total_biaya' => (int) ($item->total_biaya ?? 0),
            'peserta_terdaftar' => (int) ($item->peserta_terdaftar ?? 0),
            'realisasi_biaya' => (int) ($item->realisasi_biaya ?? 0),
            ...$this->activityStatus($date?->format('Y-m-d'), (int) ($item->peserta_terdaftar ?? 0)),
            'is_legacy' => false,
            'legacy_title' => null,
            'legacy_party' => null,
            'legacy_date' => null,
        ];
    }

    private function formRecord(TbBiayaPendidikan $record): array
    {
        return [
            'biaya_id' => $record->biaya_id,
            'kode_pengembangan' => $record->kode_pengembangan,
            'kode_pihak' => $record->kode_pihak,
            'pengembangan_sdm' => $record->pengembangan_sdm,
            'pihak_pelaksana' => $record->pihak_pelaksana,
            'waktu_pelaksanaan' => $record->waktu_pelaksanaan,
            'jumlah_sdm' => $record->jumlah_sdm,
            'total_biaya' => $record->total_biaya,
            'tgl_pengembangan_sdm' => $record->tgl_pengembangan_sdm?->format('Y-m-d'),
        ];
    }

    private function referenceData(): array
    {
        return [
            'categories' => DB::table('tb_ref_pengembangan')
                ->orderBy('kode_sandi')
                ->get(['kode_sandi', 'kategori'])
                ->map(fn ($row): array => ['code' => $row->kode_sandi, 'name' => $row->kategori])
                ->all(),
            'parties' => DB::table('tb_ref_pelaksana')
                ->orderBy('kode_pihak')
                ->get(['kode_pihak', 'nama_pihak'])
                ->map(fn ($row): array => ['code' => $row->kode_pihak, 'name' => $row->nama_pihak])
                ->all(),
        ];
    }

    private function years(): array
    {
        return TbBiayaPendidikan::query()
            ->whereNotNull('tgl_pengembangan_sdm')
            ->selectRaw('DISTINCT YEAR(tgl_pengembangan_sdm) as tahun')
            ->orderByDesc('tahun')
            ->pluck('tahun')
            ->map(fn ($value): string => (string) $value)
            ->values()
            ->all();
    }

    private function actor(Request $request): string
    {
        return (string) $request->session()->get('id_user', $request->session()->get('nama_user', 'Admin'));
    }

    private function canManage(Request $request): bool
    {
        return in_array(strtolower((string) $request->session()->get('hak_akses')), ['admin', 'it_admin'], true);
    }

    private function ensureCanManage(Request $request): void
    {
        abort_unless($this->canManage($request), 403);
    }

    private function ensureStaffAccess(Request $request): void
    {
        abort_unless(in_array(strtolower((string) $request->session()->get('hak_akses')), ['admin', 'superadmin', 'kepala', 'it_admin'], true), 403);
    }
}
