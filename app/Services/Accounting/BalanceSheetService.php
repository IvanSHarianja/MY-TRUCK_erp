<?php

namespace App\Services\Accounting;

use Illuminate\Support\Collection;

class BalanceSheetService
{
    public function __construct(
        private TrialBalanceService $trialBalance,
        private IncomeStatementService $incomeStatement,
    ) {}

    /**
     * Laporan Neraca / Balance Sheet:
     *  ASET = 11xx (Lancar) + 12xx (Tetap, net setelah akumulasi penyusutan)
     *  KEWAJIBAN = 21xx (Lancar) + 22xx (Panjang)
     *  EKUITAS = 31xx + Laba Berjalan (dari L/R)
     *
     * Setiap baris di collection punya `nilai` bertanda (negatif = mengurangi
     * seksinya) — view WAJIB menampilkan `nilai`, bukan saldo_debit/saldo_kredit.
     *
     * @return array{
     *   asetLancar: Collection, totalAsetLancar: float,
     *   asetTetap: Collection, totalAsetTetap: float,
     *   totalAset: float,
     *   kwjbLancar: Collection, totalKwjbLancar: float,
     *   kwjbPanjang: Collection, totalKwjbPanjang: float,
     *   totalKewajiban: float,
     *   ekuitas: Collection, totalEkuitasBase: float,
     *   labaBerjalan: float,
     *   totalEkuitas: float,
     *   totalPasiva: float,
     *   isBalanced: bool,
     *   selisih: float
     * }
     */
    /** $asOf: Neraca per tanggal (filter "Per tanggal"); menggantikan $year/$month. */
    public function getReport(int $companyId, int $year, ?int $month = null, ?\Carbon\CarbonInterface $asOf = null): array
    {
        $range = $asOf ? new \App\Support\DateRange($asOf, $asOf) : null;
        if ($asOf) {
            $year = (int) $asOf->year;
            $month = null;
        }
        $balances = $this->trialBalance->getBalances($companyId, $year, $month, range: $range);

        // Setiap baris dapat `nilai` BERTANDA sesuai sisi neraca:
        //   Aset             : debit − kredit  (akumulasi penyusutan otomatis negatif)
        //   Kewajiban/Ekuitas: kredit − debit  (prive otomatis negatif)
        //
        // Dulu tampilan & total memakai saldo_debit (aset) / saldo_kredit (pasiva)
        // saja, jadi saldo di sisi berlawanan dibuang: rekening bank yang saldonya
        // kredit karena transfer keluar tampil "–" dan tidak mengurangi total →
        // total aset overstate dan neraca tidak balance. Saldo abnormal harus
        // TERLIHAT (minus), bukan disembunyikan.
        $balances->each(function ($row) {
            $net = round((float) $row->total_debit - (float) $row->total_kredit, 2);
            $row->nilai = $row->category === 'aset' ? $net : -$net;
        });

        // === ASET — pakai sub_category ===
        // Audit 2026-11-24 (gelombang 3):
        //  - Rekening kas/bank bersaldo MINUS (cerukan) disajikan di kewajiban lancar,
        //    bukan aset negatif.
        //  - Uang Muka Pembelian Aset Tetap dipisah dari Aset Tetap (nilai buku) sebagai
        //    "Aset Tidak Lancar Lainnya".
        $cashIds = array_flip(\App\Models\Account::cashAccountIds($companyId));
        $uangMukaIds = array_flip(array_filter(array_merge(
            \App\Models\Account::idsByRole(\App\Enums\AccountRole::PrepaidFixedAsset, $companyId),
            [\App\Models\Account::findPostableByCode('113100', $companyId)?->id],
        )));

        $asetLancarAll = $balances->filter(fn ($r) => $r->category === 'aset' && $r->sub_category === 'aset_lancar');
        $cerukan = $asetLancarAll->filter(fn ($r) => isset($cashIds[$r->account_id]) && (float) $r->nilai < 0)
            ->map(function ($r) {
                $c = clone $r;
                $c->name = 'Cerukan bank — ' . $r->name;
                $c->nilai = -(float) $r->nilai;
                $c->cerukan = true;

                return $c;
            })->values();
        $asetLancar = $asetLancarAll->reject(fn ($r) => isset($cashIds[$r->account_id]) && (float) $r->nilai < 0)->values();

        $asetTetapAll = $balances->filter(fn ($r) => $r->category === 'aset' && $r->sub_category === 'aset_tetap');
        $asetTidakLancarLain = $asetTetapAll->filter(fn ($r) => isset($uangMukaIds[$r->account_id]))->values();
        $asetTetap = $asetTetapAll->reject(fn ($r) => isset($uangMukaIds[$r->account_id]))->values();

        $totalAsetLancar = (float) $asetLancar->sum('nilai');
        $totalAsetTetap  = (float) $asetTetap->sum('nilai');
        $totalAsetTidakLancarLain = (float) $asetTidakLancarLain->sum('nilai');
        $totalAset       = $totalAsetLancar + $totalAsetTetap + $totalAsetTidakLancarLain;

        // === KEWAJIBAN ===
        $kwjbLancar  = $balances->filter(fn ($r) => $r->category === 'kewajiban' && $r->sub_category === 'kewajiban_lancar')
            ->concat($cerukan)->values();
        $kwjbPanjang = $balances->filter(fn ($r) => $r->category === 'kewajiban' && $r->sub_category === 'kewajiban_panjang')->values();

        $totalKwjbLancar  = (float) $kwjbLancar->sum('nilai');
        $totalKwjbPanjang = (float) $kwjbPanjang->sum('nilai');
        $totalKewajiban   = $totalKwjbLancar + $totalKwjbPanjang;

        // === EKUITAS ===
        // Ekuitas dasar: SEMUA akun kategori ekuitas. Dulu 331400 dikecualikan
        // berdasar kode → posting manual ke akun itu (mis. tutup buku manual)
        // hilang dari Neraca dan Neraca selisih. Laba yang belum dipindah
        // dihitung terpisah dari akun L/R di bawah, jadi tidak terhitung dua kali.
        // Akun kategori PENUTUP (959000 Ikhtisar Laba Rugi) yang masih bersaldo — mis.
        // tutup buku manual yang belum selesai — ikut ekuitas supaya Neraca tetap balance.
        $ekuitas = $balances->filter(fn ($r) => $r->category === 'ekuitas'
            || ($r->category === 'penutup' && abs((float) $r->nilai) >= 0.005))->values();

        $totalEkuitasBase = (float) $ekuitas->sum('nilai');

        // Laba yang belum masuk Laba Ditahan:
        //  - laba tahun-tahun lalu yang BELUM ditutup buku — dulu hilang, Neraca
        //    selisih sebesar laba tahun lalu mulai tahun kedua;
        //  - laba tahun berjalan, termasuk efek jurnal penutup (setelah tutup buku
        //    = 0 karena sudah di Laba Ditahan; tidak terhitung dua kali).
        $closing = app(YearEndClosingService::class);
        $labaTahunLalu = $closing->unclosedProfitBefore($companyId, $year);
        $labaBerjalan  = $closing->profitStillInIncomeAccounts($companyId, $year, $month, $asOf);
        $tahunBelumDitutup = $labaTahunLalu != 0.0 ? $closing->openYearsBefore($companyId, $year) : [];
        $totalEkuitas  = $totalEkuitasBase + $labaTahunLalu + $labaBerjalan;

        $totalPasiva = $totalKewajiban + $totalEkuitas;
        $selisih     = round($totalAset - $totalPasiva, 2);
        // BUG-18: epsilon tolerance
        $isBalanced  = abs($selisih) < 0.005;

        return compact(
            'asetLancar', 'totalAsetLancar',
            'asetTetap',  'totalAsetTetap',
            'asetTidakLancarLain', 'totalAsetTidakLancarLain',
            'cerukan',
            'totalAset',
            'kwjbLancar', 'totalKwjbLancar',
            'kwjbPanjang','totalKwjbPanjang',
            'totalKewajiban',
            'ekuitas',    'totalEkuitasBase',
            'labaTahunLalu', 'tahunBelumDitutup',
            'labaBerjalan',
            'totalEkuitas',
            'totalPasiva',
            'isBalanced', 'selisih',
        );
    }

    public function getTotalAset(int $companyId, int $year, ?int $month = null): float
    {
        return $this->getReport($companyId, $year, $month)['totalAset'];
    }

    public function getTotalKewajiban(int $companyId, int $year, ?int $month = null): float
    {
        return $this->getReport($companyId, $year, $month)['totalKewajiban'];
    }

    public function getTotalEkuitas(int $companyId, int $year, ?int $month = null): float
    {
        return $this->getReport($companyId, $year, $month)['totalEkuitas'];
    }
}
