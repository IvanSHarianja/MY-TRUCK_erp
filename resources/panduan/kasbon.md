Menu **Kasbon Karyawan** mencatat uang yang dipinjam karyawan (kasbon) dan pengembaliannya lewat **potong gaji / uang jalan**.

### Mencairkan kasbon

Klik **Catat Kasbon** → karyawan, tanggal, nominal, rekening pencairan, keperluan, dan bukti transfer (opsional). Sisa kasbon karyawan itu terlihat saat memilih namanya.

Jurnal otomatis (No. Bukti *KSB-…*): **Piutang Karyawan (Kasbon)** (111280) / **Kas**. Kasbon adalah piutang — tidak masuk Laba Rugi.

**Ada biaya admin transfer?** Isi **Biaya Admin Transfer (opsional)**, mis. Rp 2.500. Biaya ini ditanggung perusahaan: dicatat sebagai **Beban Administrasi**, kasbon karyawan tetap sebesar nominal, dan kas keluar = nominal + biaya admin (sama dengan mutasi bank). Contoh: kasbon Rp 500.000 + admin Rp 2.500 → Piutang Karyawan Rp 500.000, Beban Administrasi Rp 2.500, Bank berkurang Rp 502.500. Bila biaya admin dibebankan ke karyawan, masukkan saja ke **Nominal** (Rp 502.500) dan kosongkan biaya admin.

### Memotong kasbon

Kasbon dipotong saat keuangan **membayar** karyawan itu:

- **Biaya Operasional → Bayar**: isian **Potong Kasbon** terisi otomatis sebesar sisa kasbon supir/operator (maksimal sebesar biaya yang dibayar). Ubah atau kosongkan bila tidak dipotong. Untuk **Bayar yang dipilih**, **Potong kasbon karyawan otomatis** sudah menyala — matikan bila kali ini tidak dipotong.
- **Transaksi & Beban → Beban Gaji / Beban Uang Jalan** (tunai / transfer): pilih **Karyawan** yang dibayar — **Potong Kasbon** langsung terisi sisa kasbonnya (maksimal sebesar Nominal). Ubah atau kosongkan bila tidak dipotong.
- Gaji yang **dibayar nanti** (metode *Belum dibayar ke karyawan*) belum bisa dipotong kasbon saat cicilannya dibayar di Hutang & Cicilan — potong kasbon lewat pembayaran tunai / transfer di atas.

Beban tetap tercatat penuh; kas yang dibayarkan = total − potongan, dan potongannya mengurangi Piutang Karyawan. Contoh: uang jalan Rp 500.000, sisa kasbon Rp 200.000 → kas keluar Rp 300.000.

### Sisa kasbon

Bagian atas menu menampilkan **sisa kasbon per karyawan**. Tabel berisi setiap kasbon dan potongan — saring per karyawan bila perlu.

### Membatalkan

- **Kasbon**: tombol **Batalkan** (jurnal di-void, termasuk biaya admin transfernya) — hanya bila kasbon itu belum dipotong.
- **Potongan**: batalkan pembayarannya (**Batal Bayar** di Biaya Operasional, atau **Void** di Transaksi & Beban); potongannya ikut hilang dan sisa kasbon kembali.
