<?php

namespace App\Services;

/** Normalizes the credit API contract without exposing another employee's facilities. */
class EmployeeCreditFacilities
{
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
