<?php

namespace App\Services\Accounting;

use Illuminate\Support\Collection;

class IncomeStatementService
{
    public function __construct(private TrialBalanceService $trialBalance) {}

    /**
     * Laporan Laba Rugi:
     *  I.  PENDAPATAN USAHA (4xxx)
     *  II. BEBAN POKOK PENDAPATAN / HPP (51xx)
     *  III. LABA KOTOR = Pendapatan - HPP
     *  IV. BEBAN OPERASIONAL (52xx, 53xx)
     *  V.  LABA BERSIH SEBELUM PAJAK = Laba Kotor - Beban Operasional
     *
     * @return array{
     *   pendapatan: Collection, totalPendapatan: float,
     *   hpp: Collection, totalHpp: float,
     *   labaKotor: float,
     *   bebanOp: Collection, totalBebanOp: float,
     *   labaBersih: float,
     *   marginLabaBersih: float
     * }
     */
    public function getReport(
        int $companyId,
        int $year,
        ?int $month = null,
        ?int $businessUnitId = null,
        ?int $fromMonth = null,
        ?\App\Support\DateRange $range = null,
    ): array {
        // BUG-16: laporan L/R HARUS pakai scope 'period' (hanya tahun $year),
        // bukan 'cumulative' (yang mencakup tahun-tahun sebelumnya).
        // Kalau pakai cumulative: pendapatan 2025 + 2026 + 2027 akan dijumlah
        // saat buka laporan 2027 → laba bersih overstate.
        // $fromMonth: awal rentang (null/1 = sejak Januari). Mis. 3..3 = Maret saja.
        $balances = $this->trialBalance->getBalances(
            $companyId, $year, $month, $businessUnitId,
            includeZero: false,
            scopeMode: 'period',
            fromMonth: $fromMonth,
            range: $range,
        );

        // `nilai` bertanda sesuai sifat seksi: pendapatan = kredit − debit,
        // beban = debit − kredit. Dulu total memakai saldo_kredit/saldo_debit saja,
        // jadi pendapatan bersaldo debit (retur, koreksi) atau beban bersaldo kredit
        // dibuang dari total — laba berjalan di Neraca ikut salah.
        $balances->each(function ($row) {
            $net = round((float) $row->total_debit - (float) $row->total_kredit, 2);
            $row->nilai = $row->category === 'pendapatan' ? -$net : $net;
        });

        // Laba Rugi bertingkat (SAK EMKM/ETAP — audit 2026-11-24):
        //   Pendapatan Usaha − HPP = Laba Kotor − Beban Operasional = Laba Usaha
        //   + Pendapatan Lain − Beban Lain (bunga dll) = Laba Sebelum Pajak
        //   − Beban Pajak Penghasilan = Laba Bersih.
        // Setiap akun pendapatan/beban PASTI masuk satu seksi (sub-kategori tak dikenal
        // → usaha / operasional), jadi Laba Bersih = semua pendapatan − semua beban.
        $isLainPend = fn ($r) => $r->sub_category === 'pendapatan_lain';
        $pendapatan     = $balances->filter(fn ($r) => $r->category === 'pendapatan' && ! $isLainPend($r))->values();
        $pendapatanLain = $balances->filter(fn ($r) => $r->category === 'pendapatan' && $isLainPend($r))->values();
        $hpp        = $balances->filter(fn ($r) => $r->category === 'beban' && $r->sub_category === 'beban_hpp')->values();
        $bebanLain  = $balances->filter(fn ($r) => $r->category === 'beban' && $r->sub_category === 'beban_lain')->values();
        $bebanPajak = $balances->filter(fn ($r) => $r->category === 'beban' && $r->sub_category === 'beban_pajak')->values();
        $bebanOp    = $balances->filter(fn ($r) => $r->category === 'beban'
            && ! in_array($r->sub_category, ['beban_hpp', 'beban_lain', 'beban_pajak'], true))->values();

        $totalPendapatan     = (float) $pendapatan->sum('nilai');
        $totalHpp            = (float) $hpp->sum('nilai');
        $labaKotor           = $totalPendapatan - $totalHpp;
        $totalBebanOp        = (float) $bebanOp->sum('nilai');
        $labaUsaha           = $labaKotor - $totalBebanOp;
        $totalPendapatanLain = (float) $pendapatanLain->sum('nilai');
        $totalBebanLain      = (float) $bebanLain->sum('nilai');
        $labaSebelumPajak    = $labaUsaha + $totalPendapatanLain - $totalBebanLain;
        $totalBebanPajak     = (float) $bebanPajak->sum('nilai');
        $labaBersih          = $labaSebelumPajak - $totalBebanPajak;
        $marginLaba          = $totalPendapatan > 0 ? round($labaBersih / $totalPendapatan * 100, 2) : 0.0;

        return compact(
            'pendapatan', 'totalPendapatan',
            'hpp', 'totalHpp',
            'labaKotor',
            'bebanOp', 'totalBebanOp',
            'labaUsaha',
            'pendapatanLain', 'totalPendapatanLain',
            'bebanLain', 'totalBebanLain',
            'labaSebelumPajak',
            'bebanPajak', 'totalBebanPajak',
            'labaBersih', 'marginLaba',
        );
    }

    /** Shortcut untuk dashboard / Neraca. */
    public function getNetProfit(int $companyId, int $year, ?int $month = null, ?int $businessUnitId = null): float
    {
        return $this->getReport($companyId, $year, $month, $businessUnitId)['labaBersih'];
    }

    /** Shortcut total pendapatan. */
    public function getTotalRevenue(int $companyId, int $year, ?int $month = null, ?int $businessUnitId = null): float
    {
        return $this->getReport($companyId, $year, $month, $businessUnitId)['totalPendapatan'];
    }
}
