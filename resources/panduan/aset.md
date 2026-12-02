Daftar unit dump truck, alat berat, kendaraan operasional, dan peralatan kantor — beserta harga beli dan cara penyusutannya.

### Import dari Excel

Klik **Import Excel** di halaman Armada & Alat Berat, unggah daftar aset perusahaan, lalu klik **Baca & Pratinjau**. Data **belum tersimpan** sampai Anda menekan **Import N aset** di layar pratinjau.

- Kolom dikenali dari **judulnya**: Kode / No Urut, Nama (atau Keterangan), Nopol, Tahun atau Tanggal Beli, Harga Beli, Jenis, Umur. Satu sheet boleh berisi beberapa tabel (mis. *Daftar Kendaraan* lalu *Daftar Alat Berat*).
- Data yang kurang **tetap diimpor** dan ditandai:

| Kondisi di Excel | Diisi sistem |
|---|---|
| Harga beli kosong | Rp 0 + tanda **Perlu dilengkapi** |
| Hanya tahun | Tanggal beli **1 Juli** tahun tersebut (perkiraan) |
| Tahun juga kosong | Tanggal hari ini + tanda **Perlu dilengkapi** |
| Tanpa kode | Kode otomatis: DT-001, EXC-001, DZR-001, ALT-001 … |
| Tanpa jenis | Ditebak dari nama (Dump → Dump Truck, Excavator/PC → Excavator, Dozer → Bulldozer) |
| Keterangan "dijual" | Status **Non-Aktif** |

- Semua aset hasil import memakai **garis lurus 8 tahun**. Ubah per aset bila perlu, sebelum ada jurnal penyusutan.
- Kode, nopol, atau (untuk unit tanpa keduanya) nama yang **sudah ada dilewati**, jadi import aman diulang.
- Setelah import, nyalakan filter **Perlu dilengkapi** di daftar aset. Tanda hilang sendiri begitu harga/tanggal beli diisi lewat **Edit**. Bila tanggal/harga hasil import ternyata sudah benar, klik **Data Benar** di baris aset.

> Aset hasil import otomatis bercara perolehan **Aset lama** dan langsung tercatat di Neraca (jurnal saldo awal, lihat *Cara perolehan* di bawah).

### Cara perolehan: aset masuk Neraca

Setiap aset ber-harga punya satu jurnal perolehan (No. Bukti **AST-{nomor}**) supaya **Aset Tetap tampil di Neraca**. Pilih **Cara Perolehan** di form aset:

| Cara perolehan | Jurnal otomatis |
|---|---|
| **Aset lama** (sudah dimiliki sebelum memakai MY-TRUCK) | Dr Aset Tetap (harga beli) / Cr Akumulasi Penyusutan (akumulasi awal) / Cr **Ekuitas Saldo Awal** (sisanya) |
| **Dibeli tunai dari rekening** | Dr Aset Tetap / Cr Kas/Bank yang dipilih (tanggal = tanggal beli) |
| **Dibeli kredit / leasing** | Dr Aset Tetap / Cr Kas (uang muka, bila ada) / Cr Akun Hutang (sisanya). Jadwal cicilannya dicatat di **Hutang & Cicilan** dengan asal *Sudah tercatat di jurnal lain* supaya hutangnya tidak tercatat dua kali |

- Akun Aset Tetap mengikuti isian **Akun Aset Tetap**; akumulasi mengikuti jenis aset (sama dengan penyusutan).
- Mengubah harga, jenis, akun, atau cara perolehan → jurnal lama di-void dan jurnal baru dibuat otomatis. Menghapus aset → jurnalnya di-void.
- Jurnal AST- tidak bisa di-void dari Jurnal Umum; ubah lewat form aset.
- **Aset yang terdaftar sebelum fitur ini** belum berjurnal. Buka **Laporan Keuangan → Rekonsiliasi Buku Besar** lalu klik **Catat aset lama ke Neraca** (semua dicatat sebagai Aset lama). Aset yang sebenarnya dibeli tunai/kredit setelah memakai MY-TRUCK: isi cara perolehannya satu per satu lewat **Edit**.
- **Ekuitas Saldo Awal** (331500) menampung lawan semua saldo awal. Setelah seluruh saldo awal masuk, akuntan dapat memindahkannya ke Modal / Laba Ditahan lewat Jurnal Umum.

### Jenis Aset

Daftar jenis di form aset diambil dari **Master Data → Jenis Aset**. Bila unit tidak cocok dengan jenis yang ada (mis. Vibro Roller, Self Loader, Motor Grader, Genset, Crane), **tambahkan jenis baru**, jangan pilih *Lainnya*. Bisa lewat menu Jenis Aset, atau tombol **+** di samping dropdown Jenis Aset pada form aset.

| Isian | Fungsi |
|---|---|
| **Kelompok** | Menentukan perlakuan akuntansi (lihat tabel di bawah) |
| Kode Singkat | Awalan kode aset otomatis saat import, mis. VBR → VBR-001 |
| Lini Bisnis Default | Kosong = ikut kelompok |
| Satuan Pemakaian | per jam / rit / hari untuk laporan Biaya per Unit; kosong = ikut kelompok |
| Umur Ekonomis Default | Dipakai import Excel bila file tidak punya kolom umur |
| Kata Kunci Import | Mis. *vibro, roller*: import Excel mengenali unit yang namanya mengandung kata ini |

| Kelompok | Akun aset tetap | Akumulasi penyusutan | Lini default | Satuan |
|---|---|---|---|---|
| Alat Berat | Aset Tetap — Armada & Alat Berat | Akumulasi Armada | RENT | jam |
| Armada / Angkutan | Aset Tetap — Armada & Alat Berat | Akumulasi Armada | ARMD | rit |
| Kendaraan Operasional | Aset Tetap — Kendaraan | Akumulasi Kendaraan | UMUM | – |
| Peralatan Kantor / Lainnya | Aset Tetap — Peralatan | Akumulasi Peralatan | UMUM | – |

- Jenis baru langsung muncul di form aset, filter laporan (Penyusutan, Biaya per Unit, Laba Rugi per Unit), dan pilihan unit di kontrak: kelompok Alat Berat → Kontrak Rental; Armada/Kendaraan → ritase & mobilisasi.
- **Kelompok terkunci** setelah jenis dipakai aset, karena mengubahnya akan memindahkan akun aset & akumulasi yang sudah dijurnal. Nama, lini default, satuan, dan kata kunci tetap bisa diubah.
- Jenis yang sudah dipakai tidak bisa dihapus, hanya dinonaktifkan (hilang dari dropdown, aset lamanya tetap). Tujuh jenis bawaan tidak bisa dihapus.

### Metode penyusutan

| Metode | Kapan dipakai | Kapan dijurnal |
|---|---|---|
| **Garis Lurus (Bulanan)** | Aset yang nilainya turun seiring waktu (kantor, kendaraan) | Otomatis tiap tanggal 1 untuk bulan sebelumnya |
| **Per Jam Kerja** | Alat berat yang disewakan per jam | Setiap input jam kerja di Rental Alat Berat |
| **Per Rit** | Dump truck yang ditagih per rit | Setiap input ritase di Kontrak Armada |
| **Per Hari Kerja** | Unit yang dihitung per hari kerja | Otomatis tiap bulan |

Isi **umur ekonomis** sesuai metode (bulan / jam / rit / hari), **harga beli**, dan **nilai sisa**. Penyusutan berhenti otomatis saat nilai buku mencapai nilai sisa.

> **Data penentu penyusutan terkunci** setelah aset punya jurnal penyusutan: metode, jenis aset, harga beli, nilai sisa, tanggal beli, umur ekonomis, dan akumulasi awal. Untuk mengubahnya, jurnal penyusutan terkait harus di-void terlebih dahulu.

### Aset lama: Akumulasi Penyusutan Awal

Untuk aset yang dibeli **sebelum** memakai MY-TRUCK, isi **Akumulasi Penyusutan Awal** — total penyusutan sampai akhir bulan lalu. Klik ikon kalkulator untuk perkiraan garis lurus otomatis dari tanggal beli & umur ekonomis.

- Tanpa ini, aset lama tampil dengan nilai buku penuh: truk 2015 berumur 8 tahun tidak pernah disusutkan (umurnya sudah habis) tetapi nilainya tetap 100%.
- Dengan akumulasi awal, MY-TRUCK hanya menyusutkan **sisa** nilainya, dan aset yang umurnya habis bernilai buku 0.
- Akumulasi awal berlaku **s/d akhir bulan sebelum diisi** (tertulis di bawah isian). Menjalankan penyusutan untuk bulan-bulan itu dilewati otomatis, supaya tidak tersusutkan dua kali.
- Perkiraan kalkulator tidak menghitung bulan pembelian (penyusutan mulai bulan berikutnya), sama seperti penyusutan bulanan.
- Import Excel mengisi perkiraan ini otomatis.
- Akumulasi awal ikut tercatat otomatis di Buku Besar lewat jurnal perolehan (cara perolehan **Aset lama**), jadi tidak perlu jurnal Saldo Awal manual. Akumulasi awal hanya boleh diisi untuk aset lama.

### Target jam bulanan

Dipakai widget utilisasi di Dashboard Operasional. Kosongkan bila belum ada target — sistem memakai perkiraan otomatis.

### Pemeliharaan (maintenance)

Buka aset → tab pemeliharaan → **Catat Pemeliharaan**. Isi **Biaya Jasa / Dibayar Tunai**, bengkel, HM saat service, dan jadwal service berikutnya.

Sparepart yang diambil dari gudang diisi di bagian **Sparepart dari Stok** — stok otomatis
berkurang dan nilainya dihitung dari harga pokok rata-rata (MAC). Lihat
[Material: Stok, Pembelian & Penjualan](#material).

Seluruh biaya (jasa + sparepart) otomatis dijurnal sebagai beban dan tercatat di laporan **Biaya per Unit**.

Pemeliharaan yang dicatat lewat **Transaksi & Beban** (jenis Beban Maintenance & Sparepart, dengan Unit) juga muncul di riwayat ini, dengan catatan *Dari Transaksi & Beban*. Ubah atau hapus lewat Void di menu Transaksi & Beban.

Kolom **Bengkel / Vendor** di tabel riwayat menampilkan nama vendor yang dipilih (beserta teleponnya); servis tanpa vendor ditulis *Tanpa vendor*. Gunakan filter **Bengkel / Vendor** untuk melihat semua servis di satu bengkel. Nama vendor juga ikut di keterangan jurnal pembayaran, sehingga terbaca di **Buku Besar** akun kas.
