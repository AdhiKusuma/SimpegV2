import XlsxImport from '../Imports/XlsxImport';

export default function BiayaPendidikanImport() {
    return <XlsxImport
        title="Import Kegiatan Diklat"
        description="Import master kegiatan diklat, termasuk kategori, pelaksana, target peserta, dan anggaran kegiatan. Gunakan template kegiatan diklat, lalu periksa preview sebelum menyimpan data."
        backLabel="Kembali ke daftar kegiatan diklat"
        backUrl="/biaya-pendidikan"
        previewUrl="/biaya-pendidikan/import/preview"
        storeUrl="/biaya-pendidikan/import"
        templateUrl="/biaya-pendidikan/template"
        columns={[
            'Kode Kategori',
            'Kode Pihak',
            'Judul Pengembangan SDM',
            'Waktu Pelaksanaan',
            'Nama Pihak',
            'Jumlah SDM',
            'Total Biaya',
            'Tgl Mulai (YYYY-MM-DD)',
        ]}
        fileField="file_excel"
    />;
}
