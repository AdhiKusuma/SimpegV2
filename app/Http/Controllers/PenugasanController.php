<?php

namespace App\Http\Controllers;

use App\Models\Legacy\TbKantor;
use App\Models\Legacy\TbPegawai;
use App\Models\Legacy\TbPenugasan;
use App\Models\Legacy\TbRecycleBin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PenugasanController extends Controller
{
    public function index(Request $request): Response
    {
        $this->ensureStaffAccess($request);
        $role = strtolower((string) $request->session()->get('hak_akses'));
        $unit = $role === 'kepala' ? (string) $request->session()->get('kode_kantor') : '';
        $search = $request->string('search')->trim()->value();
        $year = $request->string('tahun')->trim()->value();
        $office = $request->string('kantor')->trim()->value();

        $query = TbPenugasan::query()
            ->from('tb_penugasan as penugasan')
            ->leftJoin('tb_pegawai as pegawai', 'pegawai.id_peg', '=', 'penugasan.id_peg')
            ->when($unit !== '', fn (Builder $builder) => $builder->whereExists(function (QueryBuilder $scope) use ($unit): void {
                $scope->selectRaw('1')->from('tb_jabatan as jabatan_scope')->whereColumn('jabatan_scope.id_peg', 'penugasan.id_peg')->where('jabatan_scope.status_jab', 'Aktif')->where('jabatan_scope.unit_kerja', $unit);
            }))
            ->when($year !== '', fn (Builder $builder) => $builder->where('penugasan.tahun', $year))
            ->when($office !== '', fn (Builder $builder) => $builder->whereExists(function (QueryBuilder $scope) use ($office): void {
                $scope->selectRaw('1')->from('tb_jabatan as jabatan_filter')->whereColumn('jabatan_filter.id_peg', 'penugasan.id_peg')->where('jabatan_filter.status_jab', 'Aktif')->where('jabatan_filter.unit_kerja', $office);
            }))
            ->when($search !== '', function (Builder $builder) use ($search): void {
                $like = "%{$search}%";
                $builder->where(function (Builder $scope) use ($like): void {
                    $scope->where('pegawai.nama', 'like', $like)->orWhere('penugasan.id_peg', 'like', $like)->orWhere('penugasan.tujuan', 'like', $like)->orWhere('penugasan.alasan', 'like', $like);
                });
            });

        $additionalFilters = app(\App\Services\ListFilterService::class)->apply($request, $query, 'penugasan');

        $items = $query->select('penugasan.*', 'pegawai.nama as nama_pegawai')->orderByDesc('penugasan.tahun')->orderByDesc('penugasan.id_penugasan')->paginate(min(max($request->integer('per_page', 10), 1), 50))->withQueryString()->through(fn (TbPenugasan $item): array => [
            'id_penugasan' => $item->id_penugasan,
            'id_peg' => $item->id_peg,
            'nama_pegawai' => $item->nama_pegawai ?: 'Tanpa Nama',
            'tujuan' => $item->tujuan,
            'tahun' => $item->tahun,
            'lama' => $item->lama,
            'alasan' => $item->alasan,
        ]);

        return Inertia::render('Penugasan/Index', [
            'items' => $items,
            'years' => TbPenugasan::query()->whereNotNull('tahun')->where('tahun', '<>', '')->distinct()->orderByDesc('tahun')->pluck('tahun')->values(),
            'offices' => TbKantor::query()->whereIn('level', ['KC', 'KP'])->when($unit !== '', fn (Builder $builder) => $builder->where('kode_kantor_detail', $unit))->orderBy('nama_kantor')->get(['kode_kantor_detail', 'nama_kantor'])->map(fn (TbKantor $office): array => ['kode' => $office->kode_kantor_detail, 'nama' => $office->nama_kantor])->all(),
            'additionalFilters' => $additionalFilters,
            'filters' => ['search' => $search, 'tahun' => $year, 'kantor' => $office],
            'canManage' => $this->canManage($request),
        ]);
    }

    public function create(Request $request): Response
    {
        $this->ensureCanManage($request);

        return Inertia::render('Penugasan/Form', ['mode' => 'create', 'record' => ['id_peg' => $request->string('uid')->trim()->value()], 'employees' => $this->employees()]);
    }

    public function edit(Request $request, string $id): Response
    {
        $this->ensureCanManage($request);
        $record = TbPenugasan::query()->findOrFail($id);

        return Inertia::render('Penugasan/Form', ['mode' => 'edit', 'record' => collect($record->getAttributes())->only(['id_penugasan', 'id_peg', 'tujuan', 'tahun', 'lama', 'alasan'])->all(), 'employees' => $this->employees()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->ensureCanManage($request);
        $data = $this->validatedData($request, false);
        $data['id_penugasan'] = $this->nextId();
        TbPenugasan::query()->create($data);

        return to_route('penugasan.index')->with('success', 'Data penugasan berhasil disimpan.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->ensureCanManage($request);
        $record = TbPenugasan::query()->findOrFail($id);
        $data = $this->validatedData($request, true);
        unset($data['id_peg']);
        $record->update($data);

        return to_route('penugasan.index')->with('success', 'Data penugasan berhasil diperbarui.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $this->ensureCanManage($request);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        DB::transaction(function () use ($request, $id, $validated): void {
            $record = TbPenugasan::query()->lockForUpdate()->findOrFail($id);
            TbRecycleBin::query()->create(['tabel_by' => 'tb_penugasan', 'data_json' => json_encode($record->getAttributes(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'alasan' => $validated['reason'], 'created_by' => $request->session()->get('nama_user', 'Admin'), 'created' => now()]);
            $record->delete();
        });

        return to_route('penugasan.index')->with('success', 'Data penugasan dipindahkan ke Recycle Bin.');
    }

    private function validatedData(Request $request, bool $isEdit): array
    {
        $rules = ['tujuan' => ['required', 'string', 'max:32'], 'tahun' => ['required', 'string', 'max:4'], 'lama' => ['required', 'string', 'max:3'], 'alasan' => ['required', 'string', 'max:128']];
        if (! $isEdit) {
            $rules['id_peg'] = ['required', 'string', 'max:12', Rule::exists('tb_pegawai', 'id_peg')];
        }

        return $request->validate($rules);
    }

    private function employees(): array
    {
        return TbPegawai::query()->orderBy('nama')->toBase()->get(['id_peg', 'nama'])->map(fn ($employee): array => ['id_peg' => $employee->id_peg, 'nama' => $employee->nama])->all();
    }

    private function nextId(): string
    {
        $last = TbPenugasan::query()->lockForUpdate()->orderByDesc('id_penugasan')->value('id_penugasan');
        $next = max(1, ((int) $last) + 1);
        do {
            $id = str_pad((string) $next, 8, '0', STR_PAD_LEFT);
            $next++;
        } while (TbPenugasan::query()->where('id_penugasan', $id)->exists());

        return $id;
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
