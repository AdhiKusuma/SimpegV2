import XlsxImport from '../Imports/XlsxImport';

export default function DiklatImport() {
    return <XlsxImport
        title="Import Pelatihan Pegawai"
        description="Pilih ID Pegawai dan Nama Diklat dari dropdown template. Penyelenggara, biaya per peserta, tahun, dan tanggal awal terisi otomatis dari master kegiatan. Isi Tempat dan Angkatan bila diperlukan, lalu simpan file sebelum diimpor."
        backLabel="Kembali ke daftar pelatihan"
        backUrl="/diklat"
        storeUrl="/diklat/import"
        templateUrl="/diklat/import/template"
        columns={[
            'ID Pegawai (ID/NIK)',
            'Nama Diklat',
            'Penyelenggara',
            'Tempat',
            'Biaya (Rp)',
            'Angkatan (opsional)',
            'Tahun (tahun)',
            'Tgl Awal Diklat (dd-mm-yyyy)',
        ]}
        fileField="file_xlsx"
        directUpload
    />;
}
