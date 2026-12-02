Cara cepat mencatat transaksi rutin **tanpa menyusun jurnal debit/kredit sendiri**. Menu **Transaksi & Beban** di grup Operasional.

### Jenis transaksi

- **Beban**: Solar/BBM, Gaji & Tunjangan, Uang Jalan & Premi Supir/Operator, Maintenance & Sparepart, Mobilisasi/Demobilisasi, Subkontraktor, Pajak & Perizinan, Administrasi & Umum, Perjalanan Dinas, Penyusutan (penyesuaian).
- **Penerimaan**: Pendapatan Lain-lain, Setoran Modal Pemilik.
- **Lainnya**: Pembayaran Utang Usaha, Pengambilan Pribadi (Prive).

**Jenis dari COA PT.** Selain jenis bawaan di atas, dropdown **Jenis Transaksi** otomatis memuat semua akun beban dan pendapatan di Daftar Akun PT ini, dikelompokkan: *Beban Pokok / HPP*, *Beban Operasional & Administrasi*, *Beban Lain-lain*, *Pendapatan Usaha diterima tunai*, *Pendapatan Lain-lain*. Contoh: *[610007] Biaya Sumbangan*, *[500004] BPP Sewa truck*.

- Akun baru yang ditambahkan di **Daftar Akun** (atau lewat import / update COA) langsung muncul. Akun yang dinonaktifkan atau dijadikan akun induk otomatis hilang.
- Ketik di kotak pencarian dropdown untuk menemukan akun dengan cepat.
- Akun beban dijurnal Dr akun itu / Cr kas, bank, utang, atau karyawan. Akun pendapatan dijurnal Dr kas/bank / Cr akun itu.
- Akun **HPP** (sub-kategori Beban Pokok) wajib dialokasikan ke lini operasional (bukan UMUM) dan boleh ditandai ke **Unit**, termasuk *Satu nota untuk beberapa unit*.
- Akun yang sudah dipakai jenis bawaan tidak diulang. Penyusutan tetap lewat jenis *Beban Penyusutan*.
- Jenis bawaan hanya tampil bila akunnya ada di COA PT. Pada COA hasil import tanpa **Peran** akun, beri peran pada akunnya di Daftar Akun supaya fitur khususnya aktif (mis. riwayat pemeliharaan unit di *Beban Maintenance & Sparepart*, potong kasbon di *Gaji / Uang Jalan*).

**Perjalanan dinas** (transport, tiket, hotel, uang harian, makan selama dinas) dicatat dengan jenis **Beban Perjalanan Dinas**. Biayanya masuk akun sendiri (552900, atau akun "Perjalanan Dinas" milik PT bila COA hasil import), jadi terlihat terpisah di Laba Rugi, Buku Besar, dan Arus Kas LAK (baris *Biaya Perjalanan Dinas*).
- **Lini Bisnis**: lini yang diurus, atau UMUM untuk urusan kantor.
- Karyawan memakai uang pribadi dulu → metode **Belum dibayar ke karyawan**. Penggantiannya dibayar dari menu Hutang & Cicilan.
- Tulis tujuan & rinciannya di Keterangan (mis. "Dinas ke Semarang — tiket, hotel 2 malam") dan lampirkan nota.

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

### Pemeliharaan & sparepart → riwayat unit

Jenis **Beban Maintenance & Sparepart** dengan **Unit** (atau *Satu nota untuk beberapa unit*) otomatis tercatat di **riwayat pemeliharaan** unit tersebut (Armada & Alat Berat → tab pemeliharaan): tanggal, **Jenis Pemeliharaan**, **Bengkel / Vendor**, keterangan, dan biaya per unit. Tidak ada jurnal dobel — riwayat menunjuk jurnal transaksi ini.

Riwayat seperti ini tidak bisa diedit / dihapus dari tab pemeliharaan; **Void** transaksinya di sini (riwayatnya ikut terhapus) lalu catat ulang.

### Biaya admin transfer

Isi **Biaya Admin Transfer** (muncul untuk metode Tunai / Transfer Bank), mis. Rp 2.500 biaya transfer antar bank. Biaya itu dijurnal ke **Beban Administrasi (552500)** dalam transaksi yang sama: kas keluar = Nominal + biaya admin. Untuk dana masuk (Pendapatan Lain, Setoran Modal), biaya admin mengurangi kas yang diterima.

### Satu nota untuk beberapa unit

Mis. satu invoice sparepart untuk beberapa armada dan alat berat: aktifkan **Satu nota untuk beberapa unit**, lalu isi **Unit**, rincian (opsional), dan **Nominal** per unit. **Nominal** transaksi otomatis = total rinciannya. Satu jurnal terbentuk: beban per unit (masing-masing masuk Laba Rugi per Unit) dan satu baris kas/bank/utang sebesar total nota.

Jurnal dibuat dan langsung **posted** dengan nomor dokumen otomatis (mis. BBK2609-0001 untuk kas keluar, BKM2609-0001 untuk kas masuk).

### Membatalkan

Di tabel riwayat di bawah form, klik **Void** dan isi alasan. Sistem membuat jurnal pembalik; transaksi tidak lagi dihitung di laporan.

> Untuk transaksi yang tidak ada di daftar ini (mis. pindah dana antar rekening), gunakan **Jurnal Umum**.
