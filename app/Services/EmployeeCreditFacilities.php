<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

/** Normalizes the credit API contract without exposing another employee's facilities. */
class EmployeeCreditFacilities
{
    public function configured(): bool
    {
        return (bool) config('services.credit.enabled') && filled(config('services.credit.base_url')) && filled(config('services.credit.app_token'));
    }

    /** Called only after the employee controller's local access check. */
    public function fetch(string $employeeId, ?string $sessionToken = null): array
    {
        if (! $this->configured()) {
            return ['status' => 'not_connected', 'facilities' => []];
        }
        $baseUrl = rtrim((string) config('services.credit.base_url'), '/');
        if (parse_url($baseUrl, PHP_URL_SCHEME) !== 'https' || ! preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $employeeId)) {
            return ['status' => 'error', 'facilities' => []];
        }
        try {
            $request = Http::acceptJson()->withHeaders([
                'App' => (string) config('services.credit.app', 'simpeg'),
                'X-App-Token' => (string) config('services.credit.app_token'),
            ])->connectTimeout(3)->timeout(8)->withOptions(['verify' => true, 'allow_redirects' => false]);
            if (config('services.credit.use_sso_session') && filled($sessionToken)) {
                $request->withToken($sessionToken);
            }
            $response = $request->get($baseUrl.'/api/simpeg/pegawai/'.rawurlencode($employeeId).'/kredit');
            if (! $response->ok()) {
                return ['status' => 'error', 'facilities' => [], 'error_code' => in_array($response->status(), [401, 403], true) ? 'access_denied' : 'upstream_unavailable'];
            }
            $payload = $response->json();

            return is_array($payload) ? $this->fromResponse($payload, $employeeId) : ['status' => 'error', 'facilities' => []];
        } catch (Throwable) {
            // Never log tokens, financial payloads, or remote error messages.
            return ['status' => 'error', 'facilities' => []];
        }
    }

    public function fromResponse(array $response, string $employeeId): array
    {
        if (($response['status'] ?? null) !== 200 || ! isset($response['data']) || ! is_array($response['data']) || ! array_is_list($response['data'])) {
            return ['status' => 'error', 'facilities' => []];
        }
        $facilities = [];
        foreach ($response['data'] as $row) {
            if (! is_array($row) || ! isset($row['id_peg']) || (string) $row['id_peg'] !== $employeeId) {
                continue;
            }
            $facilities[] = [
                'product' => $this->text($row['nama_fasilitas'] ?? null),
                'plafond' => $this->amount($row['plafon'] ?? null),
                'outstanding' => $this->amount($row['baki_debet'] ?? null),
                'tenor_months' => filter_var($row['tenor_bulan'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) !== false ? (int) $row['tenor_bulan'] : null,
                'realised_at' => $this->date($row['tgl_realisasi'] ?? null),
                'collectibility' => $this->text($row['status_kolektibilitas'] ?? null),
                'collectibility_code' => $this->text($row['kode_kolektibilitas'] ?? null),
            ];
        }
        // An unexpected employee in a nonempty result is not evidence of no credit.
        if ($response['data'] !== [] && $facilities === []) {
            return ['status' => 'error', 'facilities' => []];
        }

        return [
            'status' => 'ready', 'facilities' => $facilities,
            'snapshot_date' => $this->date($response['meta']['snapshot_date'] ?? null),
            'fallback_used' => ($response['meta']['fallback_used'] ?? false) === true,
        ];
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 255) : null;
    }

    private function amount(mixed $value): ?string
    {
        // API monetary strings remain exact; missing/invalid values are never converted to zero.
        return (is_string($value) || is_int($value)) && preg_match('/^\d+(?:\.\d{1,2})?$/D', (string) $value) ? (string) $value : null;
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $match)) {
            return null;
        }

        return checkdate((int) $match[2], (int) $match[3], (int) $match[1]) ? $value : null;
    }
}
