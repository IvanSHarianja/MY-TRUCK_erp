Menu **Biaya Operasional** adalah daftar tugas keuangan: biaya supir/operator dan solar dari log harian (ritase armada & jam kerja alat berat) yang **harus dibayar**. Angka di menu = jumlah biaya yang masih menunggu.

### Dari mana biayanya datang

Saat admin menginput **ritase** atau **jam kerja**, bagian **Biaya yang harus dibayar keuangan** di form log terisi otomatis dari standar kontrak (gaji & uang makan per hari, uang jalan & premi per rit / premi per jam). Admin mengubahnya sesuai uang yang benar-benar diberikan, atau mengosongkannya bila tidak ada biaya hari itu.

- **Solar**: isi hanya bila solar dibeli tunai oleh supir/operator. Solar dari depo / voucher tidak diisi di sini.
- Biaya ini **belum dijurnal** — baru masuk Laba Rugi setelah keuangan membayarnya.
- Log yang biayanya sudah dibayar tidak bisa diubah nominal / unitnya atau dihapus sampai keuangan membatalkan pembayarannya.
- **Log yang sudah ditagih atau log lama** (dibuat sebelum menu ini ada): form Edit-nya terkunci, jadi pakai tombol **Ajukan Biaya** / **Biaya Operasional** di baris log. Isiannya terisi dari standar kontrak; ubah lalu simpan — biaya langsung masuk menu ini. Log lama yang dulu biayanya sudah dijurnal otomatis (No. Bukti *BBK-RT / BBK-RL*) tidak memunculkan tombol ini supaya biaya tidak terhitung dua kali.
- Banyak log lama sekaligus: admin sistem bisa menjalankan perintah `php artisan biaya-operasional:isi-log-lama --dari=YYYY-MM-DD` (pratinjau), lalu tambah `--simpan`. Opsi `--ganti-jurnal-lama` mem-void jurnal BBK-RT/BBK-RL lama (periode harus masih terbuka) dan menggantinya dengan pengajuan.

### Membayar

- **Bayar** pada satu baris → tanggal bayar, rekening, dan **Bukti Transfer** (foto, opsional). Nominal per komponen di bagian *Biaya* hanya diubah bila **biayanya** memang berbeda dari pengajuan; itu yang dicatat sebagai beban.
- **Dibayar sebagian:** isi **Dibayar Sekarang** dengan uang yang benar-benar dibayarkan (kosongkan bila dibayar penuh). Jangan menurunkan nominal biaya. Beban tetap dicatat penuh; sisanya dicatat sebagai **hutang ke supir/operator** (Utang Gaji). Statusnya menjadi **Dibayar sebagian**, kolom **Sisa** menunjukkan kekurangannya, dan menu tetap menghitungnya di angka penanda.
- **Bayar Sisa** pada baris tersebut melunasi kekurangannya: boleh sekaligus atau bertahap (nominal kurang dari sisa → sisanya tetap menunggu). Setelah lunas statusnya menjadi **Dibayar**. Sisa ini juga terlihat di **Hutang & Cicilan → Hutang ke Karyawan** dan bisa dibayar dari sana; statusnya ikut sinkron.
- Banyak sekaligus (mis. semua uang jalan satu supir minggu ini): saring **Supir / Operator**, centang baris, lalu **Bayar yang dipilih** — satu bukti transfer berlaku untuk semua biaya yang dipilih.
- Bukti transfer dilihat lewat tombol **Lihat Bukti** di baris yang sudah dibayar. Form log ritase / jam kerja tidak lagi meminta bukti transfer, karena uangnya keluar saat keuangan membayar di sini.

Jurnal otomatis (No. Bukti *BOP-…*): Beban Gaji (gaji & uang makan), Beban Premi & Uang Jalan, Beban BBM (solar) — ditandai **unit** dan lini ARMD / RENT — dengan lawan rekening yang dipilih, di **tanggal bayar**.

### Data lama: terlanjur "Dibayar" padahal baru sebagian

Sebelum ada *Dibayar Sekarang*, pembayaran sebagian dicatat dengan menurunkan nominal biaya, sehingga biayanya dianggap lunas dan sisanya tidak tercatat. Untuk memperbaikinya:

1. Nyalakan filter **Kemungkinan kurang bayar**: biaya berstatus *Dibayar* yang totalnya di bawah standar biaya kontrak × pemakaian log. Biaya dari kontrak tanpa standar biaya tidak bisa terdeteksi otomatis, jadi cari manual (mis. saring per supir).
2. Klik **Catat Kekurangan** pada baris tersebut. Isian terisi standar kontrak bila lebih besar; sesuaikan dengan biaya yang seharusnya diterima supir/operator.
3. Selisihnya dicatat sebagai beban unit sekaligus hutang ke karyawan (jurnal *BOP-…-K*), status menjadi **Dibayar sebagian**, lalu lunasi dengan **Bayar Sisa**.

Jurnal pembayaran lama tidak diubah. **Batal Bayar** membatalkan keduanya dan mengembalikan biaya ke nominal sebelum koreksi.

### Belum dibayar sekarang

**Jadikan Hutang** (butuh supir/operator di log): beban dicatat di **tanggal kerja** dengan lawan Utang Gaji, dan hutangnya muncul di **Hutang & Cicilan** (jenis *Hutang ke Karyawan*) untuk dibayar nanti. Cocok untuk pekerjaan akhir bulan yang dibayar bulan berikutnya.

### Membatalkan

**Batal Bayar** mem-void jurnalnya (dan menghapus hutang karyawannya bila belum dibayar); biaya kembali **menunggu**. Pada biaya *Dibayar sebagian* yang sisanya sudah dibayar sebagian, batalkan dulu pembayaran sisanya di Hutang & Cicilan. Jurnal *BOP-…* tidak bisa di-void dari Jurnal Umum.

> Biaya yang tidak berasal dari log (beli solar drum, sparepart, gaji kantor) tetap dicatat di **Transaksi & Beban**. Biaya yang menunggu juga tampil di **Laporan Harian**.
