Cara cepat mencatat transaksi rutin **tanpa menyusun jurnal debit/kredit sendiri**. Menu **Transaksi & Beban** di grup Operasional.

### Jenis transaksi

- **Beban**: Solar/BBM, Gaji & Tunjangan, Uang Jalan & Premi Supir/Operator, Maintenance & Sparepart, Mobilisasi/Demobilisasi, Subkontraktor, Pajak & Perizinan, Administrasi & Umum, Penyusutan (penyesuaian).
- **Penerimaan**: Pendapatan Lain-lain, Setoran Modal Pemilik.
- **Lainnya**: Pembayaran Utang Usaha, Pengambilan Pribadi (Prive).

### Cara input

1. Pilih **Tanggal** dan **Jenis Transaksi**.
2. Pilih **Metode / Sumber Dana**:
   - **Tunai (Kas)** atau **Transfer (Bank)** → pilih rekening yang dipakai.
   - **Utang vendor (belum dibayar)** → tercatat sebagai utang vendor.
   - **Belum dibayar ke karyawan / ditalangi karyawan** → pilih karyawannya; perusahaan berhutang ke karyawan itu dan membayarnya dari menu **Hutang & Cicilan** (lihat [Hutang & Cicilan](#hutang)).
3. Pilih **Lini Bisnis** agar beban teralokasi ke lini yang benar di laporan Laba Rugi per Lini.
4. Untuk solar, gaji, uang jalan & premi, sparepart, mobilisasi, dan subkon: pilih **Unit** bila biaya itu untuk satu dump truck / alat berat. Biaya masuk ke **Laba Rugi per Unit**, **Biaya per Unit**, dan **Biaya Standar vs Aktual**.
5. Isi **Nominal** dan **Keterangan**, lalu simpan.

### Biaya operasional armada & rental

Biaya supir/operator dan BBM **tidak lagi dijurnal dari log ritase / jam kerja**. Catat di sini sebesar yang benar-benar dibayar, dengan Lini Bisnis ARMD/RENT dan Unitnya. Tarif biaya di kontrak hanya standar pembanding.

- Pakai **tanggal biaya terjadi**. Pekerjaan akhir bulan yang dibayar bulan berikutnya: untuk solar dan uang jalan & premi, catat di bulan pekerjaan dengan metode **Utang (belum dibayar)**, lalu lunasi lewat **Pembayaran Utang Usaha** saat dibayar.
- Gaji / uang jalan yang baru dibayar bulan berikutnya: catat di bulan pekerjaan dengan metode **Belum dibayar ke karyawan**.

### Satu nota untuk beberapa unit

Mis. satu invoice sparepart untuk beberapa armada dan alat berat: aktifkan **Satu nota untuk beberapa unit**, lalu isi **Unit**, rincian (opsional), dan **Nominal** per unit. **Nominal** transaksi otomatis = total rinciannya. Satu jurnal terbentuk: beban per unit (masing-masing masuk Laba Rugi per Unit) dan satu baris kas/bank/utang sebesar total nota.

Jurnal dibuat dan langsung **posted** dengan nomor dokumen otomatis (mis. BBK2609-0001 untuk kas keluar, BKM2609-0001 untuk kas masuk).

### Membatalkan

Di tabel riwayat di bawah form, klik **Void** dan isi alasan. Sistem membuat jurnal pembalik; transaksi tidak lagi dihitung di laporan.

> Untuk transaksi yang tidak ada di daftar ini (mis. pindah dana antar rekening), gunakan **Jurnal Umum**.
