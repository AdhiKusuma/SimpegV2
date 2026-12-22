@php
    // Reuse the payroll PDF layout; only the projected amounts differ.
    $earnings = [
        ['label' => 'Gaji Pokok', 'amount' => $slip['gaji_pokok']],
        ['label' => 'Tunjangan Suami/Istri', 'amount' => $slip['tunj_suami_istri']],
        ['label' => 'Tunjangan Anak', 'amount' => $slip['tunj_anak']],
        ['label' => 'Tunjangan Jabatan', 'amount' => $slip['tunj_jabatan']],
        ['label' => 'Tunjangan Operasional', 'amount' => $slip['tunj_ops']],
        ['label' => $mode === '75' ? 'Tunj. Kinerja 75%' : 'Tunj. Kinerja 100%', 'amount' => $slip['tunj_kinerja']],
        ['label' => 'Tunjangan Masa Kerja', 'amount' => $slip['tunj_masa_kerja']],
        ['label' => 'Tunjangan Fungsional', 'amount' => $slip['tunj_fungsional']],
        ['label' => 'Honor Kontrak / THL', 'amount' => $slip['honor_kontrak']],
        ['label' => 'Uang Makan Kontrak', 'amount' => $slip['uang_makan_kontrak']],
    ];
    $deductions = [
        ['label' => 'Pinjaman Pegawai', 'amount' => $slip['potongan_angsuran']],
        ['label' => 'Keterlambatan/Absen', 'amount' => $slip['potongan_absen']],
        ['label' => 'Iuran Bpjs Kesehatan', 'amount' => $slip['potongan_bpjs_kesehatan']],
        ['label' => 'Iuran Bpjs Tenaga Kerja', 'amount' => $slip['potongan_bpjs_tenaga_kerja']],
        ['label' => 'Pengembalian Tunj.', 'amount' => $slip['pengembalian_tunjangan']],
        ['label' => 'K-ERIS', 'amount' => $slip['pengalihan_keris']],
    ];
    $pdfSlip = array_merge($slip, [
        'document_title' => $mode === '75' ? 'SLIP TUKIN 75%' : 'SLIP TUKIN REAL',
        'earnings' => $earnings,
        'deductions' => $deductions,
        'gross_salary' => $slip['pdf_gross_salary'],
        'total_deductions' => $slip['potongan_total'],
        'net_salary' => $slip['gaji_diterima'],
    ]);
    if ($mode !== '75') {
        $pdfSlip['performance_note'] = number_format($slip['kpi'] * 100, 2, ',', '.').'%';
    }
@endphp
@include('files.payslip', ['slip' => $pdfSlip])
