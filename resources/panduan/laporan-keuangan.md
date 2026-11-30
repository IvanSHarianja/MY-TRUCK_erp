Semua laporan dihitung langsung dari jurnal yang **posted**. Jurnal draft dan jurnal yang di-void tidak ikut dihitung.

### Filter periode

Semua laporan keuangan memakai filter tanggal yang sama dengan Buku Besar:

| Laporan | Filter | Artinya |
|---|---|---|
| Laba Rugi (Ringkasan / Per Lini / Per Unit), Perubahan Ekuitas, Arus Kas, Arus Kas LAK, Biaya per Unit, Biaya Standar vs Aktual | **Dari tanggal – Sampai tanggal** | Transaksi di antara dua tanggal itu saja. Contoh: 1/1/2026 – 30/11/2026 = sejak awal tahun; 1/11/2026 – 30/11/2026 = November saja; 10/11 – 20/11 = sepuluh hari |
| Neraca, Neraca Saldo, Penyusutan Aset | **Per tanggal** | Posisi saldo pada akhir tanggal itu (kumulatif sejak awal) |

Saat dibuka, filter terisi awal bulan ini s.d. hari ini. Bila tanggal "dari" lebih besar dari "sampai", keduanya ditukar otomatis. Export PDF memakai tanggal yang sama dengan layar.

### Neraca Saldo

Daftar saldo semua akun di kolom debit/kredit. Total debit harus sama dengan total kredit — cara cepat mengecek pembukuan sehat.

### Neraca

Aset = Kewajiban + Ekuitas, per akhir bulan yang dipilih.

- Angka **dalam kurung** berarti mengurangi kelompoknya, mis. akumulasi penyusutan atau prive.
- Rekening kas/bank yang saldonya **minus** disajikan sebagai **Cerukan bank** di Kewajiban Lancar (bukan aset negatif). Bila rekening itu sebenarnya tidak cerukan, biasanya saldo awalnya belum dicatat.
- **Uang Muka Pembelian Aset Tetap** (113100) tampil di kelompok **Aset Tidak Lancar Lainnya**, terpisah dari Aset Tetap (nilai buku).
- Akun **Ikhtisar Laba Rugi (959000)** hanya dipakai jurnal Tutup Buku; jurnal manual ke akun ini ditolak.
- Laba/rugi tahun berjalan diambil otomatis dari Laba Rugi.
- Badge di bawah laporan menunjukkan apakah Neraca **BALANCE**. Bila tidak, lihat bagian *Pertanyaan Umum & Kendala*.

### Judul periode

Setiap laporan menyebut cakupannya: laporan rentang **"1 November 2026 – 30 November 2026"**, Neraca & Neraca Saldo **"Per 30 November 2026"**. Perubahan Ekuitas memakai ekuitas sehari sebelum *Dari tanggal* sebagai saldo awal.

### Laba Rugi

Format bertingkat sesuai SAK EMKM / ETAP:

| Baris | Isi |
|---|---|
| I. Pendapatan Usaha | Akun pendapatan bersub-kategori *Pendapatan Usaha* |
| II. HPP | Beban HPP |
| III. Laba Kotor | I − II |
| IV. Beban Operasional | Gaji, penyusutan, administrasi, dll |
| V. Laba Usaha | III − IV |
| VI. Pendapatan & Beban Lain-lain | *Pendapatan Lain* (441900) dikurangi *Beban Lain-lain*: **Beban Bunga** (552700) dan Beban Lain-lain (553000) |
| VII. Laba Sebelum Pajak | V + VI |
| VIII. Beban Pajak Penghasilan | Akun **554100 Beban Pajak Penghasilan (PPh)** — catat PPh badan / PPh final UMKM ke akun ini |
| IX. Laba Bersih | VII − VIII |

Akun beban baru bisa diberi sub-kategori *Beban Lain-lain (non-operasi)* atau *Beban Pajak Penghasilan* di Daftar Akun.

Tiga tampilan dalam satu halaman:

- **Ringkasan** — format bertingkat di atas. Bisa difilter per lini bisnis.
- **Per Lini** — kolom per lini bisnis (RENT, ARMD, MATL, BONG, UMUM), termasuk lini yang sudah dinonaktifkan bila masih punya transaksi di periode itu. Pendapatan/beban lain-lain & pajak tampil di seksi tersendiri.
- **Per Unit** — laba rugi per alat berat/dump truck. Baris **Tidak ditandai unit** (beban kantor, gaji staf, bunga, dll) menjembatani ke **Laba Bersih Perusahaan**. Bila difilter jenis aset, TOTAL hanya menjumlah unit yang tampil.

### Perubahan Ekuitas

Format standar (SAK EMKM/ETAP), dari 1 Januari s.d. akhir bulan yang dipilih:

- **Ekuitas awal tahun** = Total Ekuitas Neraca 31 Desember tahun lalu.
- (+) saldo awal yang dicatat tahun ini (jurnal *Saldo Awal*), (+) **setoran modal**, (+) **laba bersih periode** (sama dengan Laba Rugi), (−) **prive**, (±) mutasi ekuitas lain (mis. pembagian laba).
- **Ekuitas akhir** = Total Ekuitas Neraca. Bila ada jurnal ekuitas yang tidak lazim, baris *Selisih rekonsiliasi* muncul.
- Bagian **Komposisi Ekuitas Akhir** merinci saldo setiap akun ekuitas plus laba yang belum dipindah ke Laba Ditahan.

Semua akun berkategori ekuitas ikut dihitung, tidak hanya Modal, Laba Ditahan, dan Prive.

### Arus Kas

- Kas yang keluar/masuk dibagi ke setiap akun lawannya. Contoh: bayar cicilan 10 jt (pokok 9 jt + bunga 1 jt) → 9 jt **pendanaan**, 1 jt **operasi**.
- Transaksi kas dengan akun **ekuitas** (setoran modal, prive, pembagian laba) = **pendanaan**.
- Pindah dana antar rekening tidak dihitung; bila disertai biaya admin, yang dihitung hanya biaya admin itu (kas keluar operasi).
- Saldo akhir Arus Kas = saldo kas & bank di Neraca.

### Laporan yang sudah tutup buku

Jurnal di tahun yang sudah **tutup buku** tidak bisa di-void, supaya laporan tahun itu tidak berubah diam-diam. Catat koreksinya sebagai jurnal *Penyesuaian* di periode berjalan, atau minta Owner **Buka Kembali** buku tahun tersebut (menu Tutup Buku).

### Export PDF

Tombol **Export PDF** di kanan atas tiap laporan. Tombol hanya muncul bila role Anda punya izin *Export PDF Laporan*.

### Rekonsiliasi Buku Besar

**Laporan Keuangan → Rekonsiliasi Buku Besar** membandingkan angka di menu dengan saldo akunnya di Buku Besar:

| Pos | Menurut menu | Dibanding akun |
|---|---|---|
| Aset Tetap | Harga beli semua aset (Armada & Alat Berat) | Akun Aset Tetap |
| Akumulasi penyusutan | Akumulasi awal + jurnal penyusutan per aset | Akun Akumulasi Penyusutan |
| Persediaan | Stok × harga rata-rata (material & sparepart) | Persediaan Material / Sparepart |
| Piutang Usaha | Sisa invoice per akun piutang (per lini) | Akun Piutang Usaha per lini |
| Hutang | Sisa pokok di Hutang & Cicilan per akun hutang | Akun hutang tersebut |
| Kasbon & DP proyek | Sisa kasbon, sisa uang muka proyek | Piutang Karyawan, Uang Muka Proyek |

Selisih ≠ 0 berarti ada data menu yang belum tampil di Neraca; petunjuk perbaikannya ditulis di bawah baris yang berselisih. Di bawah tabel ada daftar **aset** dan **hutang** yang belum berjurnal, dengan tombol **Catat aset lama ke Neraca**. Periksa halaman ini setiap selesai mengisi data lama dan sebelum tutup buku.
