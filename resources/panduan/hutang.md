Menu **Hutang & Cicilan** mencatat pinjaman bank, leasing unit, hutang vendor, dan hutang ke karyawan beserta **jadwal jatuh temponya**, lalu mencatat pembayarannya sekaligus jurnalnya.

### Mencatat hutang

**Catat Hutang** → isi:

| Isian | Keterangan |
|---|---|
| Jenis & Kreditur | Pinjaman Bank / Leasing / Hutang Vendor / Hutang ke Karyawan / Lainnya, dan nama kreditur |
| Akun Hutang | Akun kewajiban, mis. Utang Bank, Utang Leasing |
| Pokok, Bunga, Tenor | **Cara Hitung Bunga** — pilih sesuai surat bank/leasing: *Persen flat / tahun*, *Anuitas* (bunga efektif), atau *Nominal Rp / bulan*. Tenor dalam bulan (hutang sekali bayar: 1) |
| Tanggal Mulai & Jatuh Tempo Pertama | Cicilan berikutnya jatuh tempo di tanggal yang sama tiap bulan |
| Asal Hutang | **Dana pinjaman masuk ke rekening** → jurnal Dr Kas / Cr Hutang; pilih **Dana Diterima di** dan lampirkan **Bukti Dana Masuk** (opsional; dibuka lewat tombol **Bukti Pencairan**). **Hutang lama (sebelum memakai MY-TRUCK)** → jurnal saldo awal Dr Ekuitas Saldo Awal / Cr Hutang sebesar pokok (isi pokok = sisa pokok saat mulai memakai MY-TRUCK). **Sudah tercatat di jurnal lain** → tanpa jurnal baru, mis. aset dibeli kredit di menu Armada & Alat Berat |

Begitu **Pokok Hutang** dan **Tenor** diisi, daftar **Jadwal Cicilan** langsung muncul di form — sebelum disimpan. Mengubah pokok, bunga, tenor, atau jatuh tempo pertama menyusun ulang daftarnya.

| Cara hitung | Jadwal yang terbentuk | Biasanya dipakai |
|---|---|---|
| **Persen flat / tahun** | Pokok dibagi rata, bunga = % × pokok awal ÷ 12, sama tiap bulan | Leasing kendaraan / alat berat |
| **Anuitas** | **Angsuran sama tiap bulan**; bunga = sisa pokok × %/12 (makin kecil), pokok = angsuran − bunga (makin besar); cicilan terakhir melunasi sisa | Kredit bank (jadwal bertuliskan *Kredit Anuitas*) |
| **Nominal Rp / bulan** | Pokok dibagi rata, bunga Rp sama tiap bulan | Bila bank menyebut bunga dalam Rupiah |

Untuk **Anuitas**, isi **Bunga Efektif** (% per tahun dari surat bank) dan samakan **Pembulatan Angsuran** / **Pembulatan Bunga** dengan jadwal bank — bawaan: angsuran ke atas Rp 1.000, bunga ke atas Rp 100. Contoh: pinjaman BPR Rp 1 M, 10%/tahun, 48 bulan → angsuran Rp 25.363.000; cicilan ke-1 pokok Rp 17.029.600 + bunga Rp 8.333.400, persis seperti lembar jadwal bank. Cocokkan beberapa baris pertama dengan lembar bank sebelum menyimpan.

### Cicilan yang tidak sama tiap bulan

Ubah langsung angka di daftar **Jadwal Cicilan** sesuai surat perjanjian:

- **Pokok** satu cicilan diubah → selisihnya otomatis dipindah ke **cicilan terakhir** (atau cicilan sebelumnya bila yang diubah cicilan terakhir), jadi total pokok tetap sama dengan **Pokok Hutang**.
- **Bunga** dan **Jatuh Tempo** bisa diubah per cicilan. Kolom **Jumlah Bayar** = pokok + bunga cicilan itu.
- **Ringkasan** di bawah daftar menampilkan total pokok (✓ bila sama dengan Pokok Hutang), total bunga, dan total yang dibayar.
- **Hitung ulang** mengembalikan daftar ke pembagian rata.

Hutang yang sudah tercatat: buka **Jadwal & Bayar** → **Ubah** pada cicilan yang belum dibayar untuk mengganti jatuh tempo, pokok, atau bunganya. Selisih pokok otomatis dipindah ke cicilan terakhir yang belum dibayar, jadi total pokok tetap.

### Memantau jatuh tempo

- Angka di menu = jumlah cicilan **telat** (merah) atau jatuh tempo **≤ 7 hari** (kuning).
- Bagian atas daftar menampilkan **Jatuh Tempo 30 Hari ke Depan** untuk semua hutang.
- Kolom **Jatuh Tempo Berikutnya** menunjukkan tanggal, sisa hari / hari telat, dan nominalnya. Filter **Telat / jatuh tempo ≤ 7 hari** memilah yang perlu segera dibayar.

### Membayar cicilan

Buka hutang (**Jadwal & Bayar**) → pada cicilan klik **Bayar** → tanggal bayar, rekening, bunga (bisa disesuaikan dengan tagihan bank), denda bila ada, dan **Bukti Transfer** (opsional). Bukti dibuka lewat tombol **Lihat Bukti** pada cicilan yang sudah dibayar — termasuk pembayaran hutang ke karyawan.

Jurnal otomatis: **Utang** (pokok) + **Beban Bunga** (bunga + denda) / **Kas**. Setelah semua cicilan dibayar, status hutang menjadi **Lunas**.

- **Batal Bayar** membatalkan jurnal pembayaran dan mengembalikan cicilan ke *belum dibayar*.
- Jurnal pencairan & pembayaran cicilan (No. Bukti *HT…*) **tidak bisa di-void dari Jurnal Umum** — gunakan Batal Bayar / Hapus di menu ini supaya status cicilan ikut berubah.
- Hutang hanya bisa **dihapus** selama belum ada cicilan dibayar.

### Hutang ke karyawan

Gaji, uang jalan, atau uang makan yang **belum dibayar**, atau biaya perusahaan yang **ditalangi karyawan**:

1. Catat bebannya di **Transaksi & Beban**, metode **Belum dibayar ke karyawan / ditalangi karyawan**, pilih **Karyawan** dan **Rencana Dibayar**. Beban masuk ke tanggal transaksi (bulan pekerjaannya), lawannya akun **Utang Gaji** (221120).
2. Hutangnya otomatis muncul di menu ini dengan jenis **Hutang ke Karyawan**.
3. Tombol **Hutang ke Karyawan** di atas daftar membuka laporan per karyawan: total yang belum dibayar, yang sudah lewat rencana bayar, dan rinciannya.
4. Bayar dengan klik No. Hutang → **Bayar** (pilih rekening). Dibayar bertahap: **Ubah** cicilan dulu.

Void transaksi bebannya akan menghapus hutang karyawannya juga, selama belum ada pembayaran.

### Hutang vendor dari pembelian kredit

Pembelian material dengan metode **Kredit** otomatis masuk ke menu ini sebagai hutang vendor sekali bayar, dengan jatuh tempo dari form pembelian. Utangnya sudah dijurnal saat pembelian, jadi tidak tercatat dua kali. Bila pembeliannya dibatalkan (void jurnal *PB…*), hutangnya ikut terhapus.

### Satu pintu pembayaran

Selama masih ada hutang **berjalan** di menu ini untuk sebuah akun utang (mis. Utang Vendor), transaksi **Bayar Utang** di menu Transaksi untuk akun itu **ditolak** — bayar dari sini supaya cicilannya tercatat lunas dan tidak terbayar dua kali. Hutang vendor lama yang belum ada di menu ini: catat dulu lewat **Catat Hutang** dengan asal **Hutang lama** (bila belum ada di Neraca) atau **Sudah tercatat di jurnal lain** (bila saldonya sudah dijurnal).

### Hutang yang belum tampil di Neraca

Hutang yang dicatat sebelum ada pilihan *Asal Hutang* tanpa "Dana Diterima di" tidak punya jurnal, jadi **tidak tampil di Neraca**. Kolom **Di Neraca** di daftar hutang menandainya **Belum**. Buka hutangnya lalu klik **Catat ke Neraca (saldo awal)**. Jangan dipakai bila hutang itu sudah dijurnal manual (mis. pembelian aset kredit lewat Jurnal Umum). Daftar lengkapnya juga ada di **Rekonsiliasi Buku Besar**.

> Membutuhkan akun **Beban Bunga** (peran *opex_bunga* / kode 552700) bila ada bunga atau denda.
