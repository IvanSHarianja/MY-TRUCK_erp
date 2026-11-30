<?php

namespace App\Services\Accounting;

use App\Enums\AccountRole;
use Illuminate\Support\Facades\DB;

/**
 * Laporan Perubahan Ekuitas (format SAK EMKM / ETAP):
 *
 *   Ekuitas awal tahun (= Total Ekuitas Neraca 31 Des tahun lalu)
 *   + saldo awal yang dicatat tahun ini (jurnal Saldo Awal)
 *   + setoran modal
 *   − prive / pengambilan pemilik
 *   ± mutasi ekuitas lain (mis. pembagian laba dari Laba Ditahan)
 *   + laba (rugi) bersih periode (= Laba Rugi)
 *   = Ekuitas akhir (= Total Ekuitas Neraca)
 *
 * Mutasi diambil dari SEMUA akun berkategori ekuitas (bukan hanya 3 akun
 * per peran), jurnal posted, bukan pembalik / penutup. Jurnal penutup hanya
 * memindahkan laba ke Laba Ditahan — total ekuitas tidak berubah.
 *
 * Komposisi akhir = saldo per akun ekuitas + laba yang belum dipindah ke
 * Laba Ditahan (tahun lalu yang belum ditutup & tahun berjalan), sama dengan Neraca.
 *
 * Audit laporan keuangan 2026-11-24: versi lama hanya membaca 3 akun, "saldo
 * awal"-nya sebenarnya saldo akhir, dan laba tahun yang sudah ditutup tampil 0.
 */
class EquityStatementService
{
    public function __construct(
        private BalanceSheetService $balanceSheet,
        private IncomeStatementService $incomeStatement,
    ) {}

    /**
     * @return array{
     *   saldoAwal: float, saldoAwalJurnal: float, setoranModal: float, prive: float,
     *   mutasiLain: float, labaPeriode: float, totalEkuitas: float, selisih: float,
     *   komposisi: array<int, array{label: string, nilai: float}>,
     *   modalPemilik: float, labaDitahan: float, labaBerjalan: float
     * }
     */
    public function getReport(int $companyId, int $year, ?int $month = null, ?\App\Support\DateRange $range = null): array
    {
        // Rentang tanggal: ekuitas awal = Neraca sehari sebelum "Dari", akhir = Neraca per "Sampai".
        $saldoAwal = $range
            ? (float) $this->balanceSheet->getReport($companyId, $year, null, $range->from->copy()->subDay())['totalEkuitas']
            : (float) $this->balanceSheet->getReport($companyId, $year - 1, 12)['totalEkuitas'];
        $akhir = $range
            ? $this->balanceSheet->getReport($companyId, $year, null, $range->to)
            : $this->balanceSheet->getReport($companyId, $year, $month);

        $modalIds = \App\Models\Account::idsByRole(AccountRole::EquityModal, $companyId);
        $priveIds = \App\Models\Account::idsByRole(AccountRole::EquityPrive, $companyId);
        $fallback = fn (string $code) => \App\Models\Account::findPostableByCode($code, $companyId)?->id;
        $modalIds = $modalIds ?: array_filter([$fallback('331100')]);
        $priveIds = $priveIds ?: array_filter([$fallback('331200')]);

        // Mutasi akun ekuitas dalam periode (kredit − debit = menambah ekuitas).
        $rows = DB::table('journal_entry_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->where('je.company_id', $companyId)
            ->where('je.status', 'posted')
            ->whereNotIn('je.document_type', ['pembalik', 'penutup'])
            ->whereIn('a.category', ['ekuitas', 'penutup'])
            ->when($range !== null, fn ($q) => $range->whereBetween($q), fn ($q) => $q->where('je.period_year', $year)
                ->when($month !== null, fn ($q) => $q->where('je.period_month', '<=', $month)))
            ->groupBy('jl.account_id', 'je.document_type')
            ->selectRaw('jl.account_id, je.document_type, SUM(jl.kredit) - SUM(jl.debit) as net')
            ->get();

        $saldoAwalJurnal = 0.0;
        $setoranModal = 0.0;
        $prive = 0.0;
        $mutasiLain = 0.0;
        foreach ($rows as $r) {
            $net = (float) $r->net;
            if ($r->document_type === 'saldo_awal') {
                $saldoAwalJurnal += $net;
            } elseif (in_array((int) $r->account_id, $priveIds, true)) {
                $prive += -$net;                       // debit prive = pengambilan
            } elseif (in_array((int) $r->account_id, $modalIds, true)) {
                $setoranModal += $net;
            } else {
                $mutasiLain += $net;
            }
        }

        $labaPeriode = $range
            ? (float) $this->incomeStatement->getReport($companyId, $year, null, null, null, $range)['labaBersih']
            : (float) $this->incomeStatement->getNetProfit($companyId, $year, $month);
        $totalEkuitas = (float) $akhir['totalEkuitas'];
        $hitung = $saldoAwal + $saldoAwalJurnal + $setoranModal - $prive + $mutasiLain + $labaPeriode;
        $selisih = round($totalEkuitas - $hitung, 2);

        // Komposisi ekuitas akhir — sama dengan bagian Ekuitas di Neraca.
        $komposisi = collect($akhir['ekuitas'])
            ->filter(fn ($r) => abs((float) $r->nilai) >= 0.005)
            ->map(fn ($r) => ['label' => "[{$r->code}] {$r->name}", 'nilai' => (float) $r->nilai])
            ->values()->all();
        if (abs((float) $akhir['labaTahunLalu']) >= 0.005) {
            $komposisi[] = ['label' => 'Laba tahun lalu yang belum ditutup buku', 'nilai' => (float) $akhir['labaTahunLalu']];
        }
        if (abs((float) $akhir['labaBerjalan']) >= 0.005) {
            $komposisi[] = ['label' => 'Laba tahun berjalan (belum dipindah ke Laba Ditahan)', 'nilai' => (float) $akhir['labaBerjalan']];
        }

        $sumBy = fn (array $ids) => (float) collect($akhir['ekuitas'])->whereIn('account_id', $ids)->sum('nilai');

        return [
            'saldoAwal'       => round($saldoAwal, 2),
            'saldoAwalJurnal' => round($saldoAwalJurnal, 2),
            'setoranModal'    => round($setoranModal, 2),
            'prive'           => round($prive, 2),
            'mutasiLain'      => round($mutasiLain, 2),
            'labaPeriode'     => round($labaPeriode, 2),
            'totalEkuitas'    => round($totalEkuitas, 2),
            'selisih'         => $selisih,
            'komposisi'       => $komposisi,
            // Ringkasan per jenis akun (kompatibel dengan pemanggil lama).
            'modalPemilik'    => round($sumBy($modalIds), 2),
            'labaDitahan'     => round($totalEkuitas - $sumBy($modalIds) - $sumBy($priveIds) - (float) $akhir['labaBerjalan'], 2),
            'labaBerjalan'    => round($labaPeriode, 2),
        ];
    }
}
