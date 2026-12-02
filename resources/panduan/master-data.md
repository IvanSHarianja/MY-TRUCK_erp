Data referensi yang dipakai berulang di transaksi. Semua ada di grup menu **Master Data**.

### Klien

Pelanggan yang ditagih (penyewa alat, pengguna jasa angkutan, pembeli material, pemberi proyek). Isi email klien bila ingin invoice dikirim otomatis lewat email. **Termin Bayar** (hari, default 30) menentukan jatuh tempo setiap invoice klien itu: tanggal invoice + termin. Kolom **Piutang Berjalan** menunjukkan tagihan yang belum dibayar.

### Vendor

Pemasok (material, sparepart, bengkel, subkontraktor). Wajib diisi untuk pembelian **kredit** agar utang tercatat atas nama vendor.

### Import Klien & Vendor dari Excel

Tombol **Import Excel** di halaman Klien dan Vendor memasukkan banyak data sekaligus dari file milik perusahaan (.xlsx / .xls / .csv). Setelah unggah, klik **Baca & Pratinjau**: tabel menunjukkan baris yang **Baru**, yang **Dilewati** (beserta alasannya), dan yang **Mirip** dengan data lain. Data baru tersimpan setelah Anda menekan **Import N klien/vendor**.

- Kolom dikenali dari **judulnya**, jadi urutan kolom bebas: Kode, Nama (atau Keterangan), Alamat, No Telp, Email, Kontak, NPWP.
- Bila ada kolom **JENIS** (seperti sheet *Kode Bantu*), import Klien hanya mengambil baris **PIUTANG**, dan import Vendor hanya **HUTANG**. Baris lain (karyawan, biaya dibayar dimuka) dilewati.
- Bila satu sheet berisi beberapa tabel (mis. *Daftar Suplier* lalu *Daftar Konsumen*), tiap tabel dibaca terpisah sesuai judulnya.
- Tanpa kolom Kode, kode dibuat otomatis (KL-001 / VD-001). Jenis vendor ditebak dari keterangannya (sparepart, bengkel, BBM, kuari).
- Kode atau nama yang **sudah ada dilewati, tidak ditimpa**, jadi import aman diulang. Nama yang hanya beda huruf besar, spasi, atau tanda baca dianggap sama ("PT. Maju Jaya" = "PT Maju Jaya").
- Nama yang **mirip** (beda badan usaha, mis. "PT Maju Jaya" dan "CV Maju Jaya") tetap diimpor tetapi diberi peringatan di pratinjau — pastikan memang pihak yang berbeda.

### Karyawan

Operator alat berat dan supir dump truck. Dipilih saat input jam kerja (rental) atau ritase (armada).

**Import dari Excel:** tombol **Import Excel** di daftar Karyawan → unggah → periksa pratinjau → **Import**.

| Kolom di Excel | Dibaca sebagai |
|---|---|
| **NAMA** (wajib) | Nama karyawan |
| **JABATAN** / POSISI | Posisi: *Opt/Operator* → Operator, *Driver/Supir/Sopir* → Driver, *Admin/Keuangan/Staf* → Admin, *Mekanik*, *Mandor*; kosong atau lainnya → Lainnya |
| **TUGAS** / UNIT | Dicocokkan ke **Armada & Alat Berat** lewat kode unit (DT 002), nopol (R 1855 BS), atau nama unit → *Aset yang Ditugaskan* |
| NIK | Bila kosong dibuat otomatis per posisi: DRV-001, OPR-001, ADM-001, MKN-001, MDR-001, KRY-001 (melanjutkan nomor yang sudah ada) |
| TELEPON / HP, TANGGAL MASUK | Opsional |

- Kolom NO dan judul di atas tabel boleh ada.
- Nama atau NIK yang sudah ada **dilewati**, tidak ditimpa, jadi import aman diulang.
- Unit yang tidak ditemukan ditandai *Unit belum terhubung*. Karyawannya tetap diimpor; pilih unitnya lewat **Edit** setelah unit itu didaftarkan.
- Import unit di **Armada & Alat Berat** lebih dulu supaya kolom TUGAS bisa langsung terhubung.

### Lini Bisnis

RENT, ARMD, MATL, BONG, dan UMUM. Setiap jurnal ditandai lini bisnisnya sehingga laporan **Laba Rugi per Lini** bisa memisahkan kinerja tiap lini. Biasanya tidak perlu diubah setelah setup awal.

> Nonaktifkan data yang sudah tidak dipakai (toggle **Aktif**) daripada menghapus — transaksi lama tetap merujuk ke data tersebut.
