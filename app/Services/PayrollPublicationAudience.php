<?php

namespace App\Services;

use App\Http\Controllers\FilesController;
use App\Models\PayrollImport;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class PayrollPublicationAudience
{
    public function available(): bool
    {
        return Schema::hasTable('payroll_publication_recipients');
    }

    public function activePositions()
    {
        $latest = DB::table('tb_jabatan')->where('status_jab', 'Aktif')->selectRaw('id_peg, MAX(id_jab) as latest_id')->groupBy('id_peg');

        return DB::table('tb_jabatan as position')->joinSub($latest, 'latest', fn ($join) => $join->on('position.id_jab', '=', 'latest.latest_id'));
    }

    public function options(PayrollImport $import): array
    {
        $entries = DB::table('payroll_entries')->where('payroll_import_id', $import->id);

        return [
            'offices' => DB::table('tb_kantor')->whereIn('kode_kantor_detail', (clone $entries)->select('office_code'))->orderBy('nama_kantor')->get(['kode_kantor_detail as id', 'nama_kantor as name']),
            'employees' => (clone $entries)->leftJoin('tb_pegawai as p', 'p.id_peg', '=', 'payroll_entries.employee_id')->select('employee_id as id', 'p.nama as name')->distinct()->orderBy('p.nama')->get(),
            'positions' => $this->activePositions()->whereIn('position.id_peg', (clone $entries)->select('employee_id'))
                ->whereNotNull('position.jabatan')->whereRaw("TRIM(position.jabatan) != ''")
                ->selectRaw('LOWER(TRIM(position.jabatan)) as id, MIN(TRIM(position.jabatan)) as name, COUNT(DISTINCT position.id_peg) as total')
                ->groupByRaw('LOWER(TRIM(position.jabatan))')->orderBy('name')->get(),
        ];
    }

    public function resolve(PayrollImport $import, string $target, array $values): array
    {
        abort_unless($import->is_current, 409, 'Batch payroll sudah digantikan revisi lain.');
        $values = array_values(array_unique(array_map(fn ($value) => $target === 'positions' ? mb_strtolower(trim((string) $value)) : trim((string) $value), $values)));
        $entries = DB::table('payroll_entries')->where('payroll_import_id', $import->id);
        if ($target !== 'all') {
            $valid = collect($this->options($import)[$target])->pluck('id')->map(fn ($value) => (string) $value)->all();
            if ($values === [] || array_diff($values, $valid) !== []) {
                throw ValidationException::withMessages(['values' => 'Pilih penerima yang tersedia pada batch dan cakupan akses Anda.']);
            }
            match ($target) {
                'offices' => $entries->whereIn('office_code', $values),
                'employees' => $entries->whereIn('employee_id', $values),
                'positions' => $entries->whereIn('employee_id', $this->activePositions()->whereIn(DB::raw('LOWER(TRIM(position.jabatan))'), $values)->select('position.id_peg')),
            };
        }
        $ids = $entries->orderBy('employee_id')->distinct()->pluck('employee_id')->map(fn ($id) => (string) $id)->all();
        if ($ids === []) {
            throw ValidationException::withMessages(['values' => 'Tidak ada pegawai payroll yang cocok dengan pilihan penerima.']);
        }

        return ['target_mode' => $target, 'target_values' => $target === 'all' ? [] : $values, 'target_employee_ids' => $ids];
    }

    public function token(array $audience, int $publicationId, string $actor): string
    {
        return hash_hmac('sha256', json_encode([$publicationId, $actor, $audience]), (string) config('app.key'));
    }

    /** Cumulative visibility survives later scheduling/cancellation of additional recipients. */
    public function visible($query, string $publicationAlias = 'publication'): void
    {
        if (! $this->available()) {
            $query->where(fn ($q) => $q->whereNull($publicationAlias.'.id')->orWhere($publicationAlias.'.status', 'sent'));

            return;
        }
        $query->where(function ($q) use ($publicationAlias): void {
            $q->whereNull($publicationAlias.'.id')->orWhere(function ($q) use ($publicationAlias): void {
                $q->where($publicationAlias.'.status', '<>', 'deleted')->where(function ($q) use ($publicationAlias): void {
                    $q->where(fn ($legacy) => $legacy->where($publicationAlias.'.status', 'sent')->whereNull($publicationAlias.'.target_employee_ids'))
                        ->orWhereExists(fn ($published) => $published->selectRaw('1')->from('payroll_publication_recipients as visible_recipient')
                            ->whereColumn('visible_recipient.publication_id', $publicationAlias.'.id')->whereColumn('visible_recipient.employee_id', 'e.employee_id'));
                });
            });
        });
    }

    /** Recheck the scheduling actor's current role and whole-import office boundary. */
    public function actorAllowed(string $actorId, PayrollImport $import): bool
    {
        $actor = DB::table('tb_user')->where('id_user', $actorId)->first();
        if (! $actor || ($actor->status_aktif ?? null) === 'N') {
            return false;
        }
        $request = Request::create('/payroll/publications');
        $session = new Store('publication-worker', new ArraySessionHandler(120));
        $session->put(['id_user' => $actorId, 'id_pegawai' => $actor->id_pegawai, 'hak_akses' => strtolower($actor->hak_akses)]);
        $session->put('kode_kantor', DB::table('tb_jabatan')->where('id_peg', $actor->id_pegawai)->where('status_jab', 'Aktif')->orderByDesc('id_jab')->value('unit_kerja'));
        $request->setLaravelSession($session);
        if (! app(RbacService::class)->can($request, 'payroll.import') || ! app(RbacService::class)->can($request, 'payroll.view')) {
            return false;
        }
        $scope = app(FilesController::class)->officeScope($request);

        return ! $scope['restricted'] || ! DB::table('payroll_entries')->where('payroll_import_id', $import->id)->whereNotIn('office_code', $scope['codes'])->exists();
    }
}
