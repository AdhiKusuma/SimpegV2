<?php

namespace Tests\Unit;

use App\Services\EmployeeCreditFacilities;
use PHPUnit\Framework\TestCase;

class EmployeeCreditFacilitiesTest extends TestCase
{
    public function test_maps_api_contract_and_excludes_other_employees(): void
    {
        $result = (new EmployeeCreditFacilities)->fromResponse(['status' => 200, 'data' => [
            ['id_peg' => '102-119', 'nama_fasilitas' => 'Kredit Pegawai Makaryo', 'plafon' => '30000000', 'tenor_bulan' => 24, 'baki_debet' => '25000000', 'tgl_realisasi' => '2026-07-27', 'status_kolektibilitas' => 'Lancar', 'kode_kolektibilitas' => 'L'],
            ['id_peg' => 'other', 'nama_fasilitas' => 'Private facility'],
        ], 'meta' => ['snapshot_date' => '2026-12-22', 'count' => 2, 'fallback_used' => true]], '102-119');
        $this->assertSame('ready', $result['status']);
        $this->assertCount(1, $result['facilities']);
        $this->assertSame('30000000', $result['facilities'][0]['plafond']);
        $this->assertSame('25000000', $result['facilities'][0]['outstanding']);
        $this->assertSame(24, $result['facilities'][0]['tenor_months']);
        $this->assertSame('Lancar', $result['facilities'][0]['collectibility']);
        $this->assertSame('2026-12-22', $result['snapshot_date']);
        $this->assertTrue($result['fallback_used']);
    }

    public function test_missing_invalid_and_empty_values_are_not_dummy_amounts_or_status(): void
    {
        $service = new EmployeeCreditFacilities;
        $result = $service->fromResponse(['status' => 200, 'data' => [['id_peg' => 'E1', 'plafon' => 'invalid', 'baki_debet' => '0', 'tgl_realisasi' => '2026-02-31']]], 'E1');
        $this->assertNull($result['facilities'][0]['plafond']);
        $this->assertSame('0', $result['facilities'][0]['outstanding']);
        $this->assertNull($result['facilities'][0]['tenor_months']);
        $this->assertNull($result['facilities'][0]['realised_at']);
        $this->assertNull($result['facilities'][0]['collectibility']);
        $this->assertSame('ready', $service->fromResponse(['status' => 200, 'data' => []], 'E1')['status']);
        $this->assertSame('error', $service->fromResponse(['status' => 500, 'data' => []], 'E1')['status']);
        $this->assertSame('error', $service->fromResponse(['status' => 200, 'data' => [['id_peg' => 'other']]], 'E1')['status']);
    }
}
