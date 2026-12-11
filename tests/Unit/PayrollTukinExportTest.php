<?php

namespace Tests\Unit;

use App\Services\PayrollTukinExportService;
use App\Services\PayrollWorkbookService;
use DOMDocument;
use DOMXPath;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Tests\TestCase;
use ZipArchive;

class PayrollTukinExportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);
        \Illuminate\Support\Facades\DB::purge('sqlite');
        \Illuminate\Support\Facades\DB::setDefaultConnection('sqlite');
        (require database_path('migrations/2026_12_11_090000_create_payroll_tukin_indices_table.php'))->up();
    }

    public function test_pdf_calculation_keeps_previous_kpi_rounding_and_period_behavior(): void
    {
        $service = app(PayrollTukinExportService::class);
        $entry = (object) [
            'office_code' => '003000', 'tahun' => 2026, 'bulan' => 12,
            'tgl_gajian' => '2026-12-25', 'tunj_kinerja' => '1687500',
        ];
        $method = new ReflectionMethod($service, 'project');
        $real = $method->invoke($service, $entry, 'real', 0.95, false);
        $reduced = $method->invoke($service, $entry, '75', 0.95, false);
        $this->assertSame('1666406.25', $real['tunj_kinerja']);
        $this->assertSame('1265625.00', $reduced['tunj_kinerja']);
        $this->assertSame(0.95, $real['kpi']);
        $this->assertSame('1687500.00', $method->invoke($service, $entry, 'real', 1.05, false)['tunj_kinerja']);
    }

    private function project(string $office, string $full = '1687500', string $mode = 'real', int $month = 11, ?float $override = null): array
    {
        return (new ReflectionMethod(PayrollTukinExportService::class, 'project'))->invoke(
            app(PayrollTukinExportService::class),
            (object) [
                'employee_id' => 'TEST-001', 'office_code' => $office,
                'tahun' => 2026, 'bulan' => $month, 'tgl_gajian' => '2026-11-25',
                'gaji_pokok' => '1000000', 'tunj_kinerja' => $full,
            ],
            $mode,
            $override,
        );
    }

    public function test_branch_indices_and_whole_rupiah_rounding_match_the_reference(): void
    {
        foreach ([
            ['000000', 0.95, '1666406.00'],
            ['002100', 0.80, '1603125.00'],
            ['003000', 1.05, '1708594.00'],
            ['011000', 0.65, '1539844.00'],
            ['028', 0.80, '1603125.00'],
        ] as [$office, $index, $expected]) {
            $real = $this->project($office);
            $seventyFive = $this->project($office, mode: '75');
            $this->assertSame($index, $real['kpi']);
            $this->assertSame($expected, $real['tunj_kinerja']);
            $this->assertSame('1687500.00', $real['tunj_kinerja_100']);
            $this->assertSame('1265625.00', $seventyFive['tunj_kinerja']);
            $this->assertSame($real['gaji_pokok'], $seventyFive['gaji_pokok']);
            $this->assertEqualsWithDelta(1000000 + (float) $expected, (float) $real['gaji_diterima'], 0.001);
        }
    }

    public function test_unknown_period_or_branch_does_not_silently_use_head_office_index(): void
    {
        foreach ([['003000', 12], ['999000', 11]] as [$office, $month]) {
            try {
                $this->project($office, month: $month);
                $this->fail('Missing indices must be reported.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('kpi', $exception->errors());
            }
        }
    }

    public function test_zero_entitlement_and_explicit_indices_remain_valid(): void
    {
        $this->assertSame('0.00', $this->project('999000', '0', month: 12)['tunj_kinerja']);
        $this->assertSame('1265625.00', $this->project('003000', override: 0)['tunj_kinerja']);
        $this->assertSame('1708594.00', $this->project('003000', override: 1.05)['tunj_kinerja']);
        $this->assertSame('1.00', $this->project('000000', '1.50', override: 0)['tunj_kinerja']);
    }

    public function test_both_sheets_keep_branch_specific_formulas_and_cached_amounts(): void
    {
        $real = [$this->project('000000'), $this->project('003000')];
        $reduced = [$this->project('000000', mode: '75'), $this->project('003000', mode: '75')];
        $path = app(PayrollWorkbookService::class)->exportTukin($real, $reduced);
        $zip = new ZipArchive;
        try {
            $this->assertTrue($zip->open($path));
            foreach ([1, 2] as $sheet) {
                $doc = new DOMDocument;
                $this->assertTrue($doc->loadXML($zip->getFromName('xl/worksheets/sheet'.$sheet.'.xml')));
                $xpath = new DOMXPath($doc);
                $xpath->registerNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $value = fn (string $ref, string $tag = 'v') => $xpath->evaluate('string(//m:c[@r="'.$ref.'"]/m:'.$tag.')');
                $this->assertSame('0.95', $value('AE7'));
                $this->assertSame('1.05', $value('AE8'));
                $this->assertSame('ROUND(P8*(75%+25%*$AE8),0)', $value('R8', 'f'));
                $this->assertSame('1708594', $value('R8'));
                $this->assertSame('ROUND(75%*P8,2)', $value('Q8', 'f'));
                $this->assertSame('1265625', $value('Q8'));
                $this->assertSame($sheet === 1 ? '2708594' : '2265625', $value('AD8'));
                $this->assertSame($sheet === 1 ? 'SUM(M8:O8)+SUM(R8:U8)' : 'SUM(M8:O8)+Q8+SUM(S8:U8)', $value('V8', 'f'));
                $this->assertSame(1.0, $xpath->evaluate('count(/m:worksheet/m:sheetData/m:row[@r="3"])'));
                $this->assertSame(1.0, $xpath->evaluate('count(/m:worksheet/m:sheetData/m:row[@r="6"])'));
            }
        } finally {
            $zip->close();
            @unlink($path);
        }
    }
}
