<?php

namespace App\Services\Accounting;

use App\Models\BusinessUnit;
use Illuminate\Support\Facades\DB;

class IncomeStatementMatrixService
{
    /**
     * Build laporan Laba Rugi multi-kolom per Lini Bisnis.
     *
     * Output structure:
     * - businessUnits: koleksi BusinessUnit (kolom)
     * - includesNoLini: bool, apakah ada transaksi tanpa lini (kolom UMUM/Tanpa Lini)
     * - revenuePerLini: [business_unit_id => total_revenue]
     * - hppRows: [['code', 'name', perLini[], total]]
     * - bebanOpRows: same
     * - totalHppPerLini: [business_unit_id => total_hpp]
     * - totalBebanOpPerLini: ...
     * - labaKotorPerLini: ...
     * - labaBersihPerLini: ...
     * - marginPerLini: ...
     */
    public function getReport(int $companyId, int $year, ?int $month = null, ?int $fromMonth = null, ?\App\Support\DateRange $range = null): array
    {
        $businessUnits = BusinessUnit::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->orderBy('code')
            ->get();

        // ID untuk kolom "Tanpa Lini" — pakai 0 sebagai sentinel
        $tanpaLiniId = 0;
        $columns = $businessUnits->pluck('id')->push($tanpaLiniId)->all();

        // Aggregate dari journal_entry_lines × accounts × journal_entries (status posted, periode)
        $query = DB::table('journal_entry_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->where('je.company_id', $companyId)
            ->where('je.status', 'posted')
            // Exclude pembalik: jurnal asli sudah void (tidak counted). Include
            // pembalik akan menyebabkan angka terbalik. Pembalik tetap tersimpan
            // sebagai audit trail di buku besar.
            ->whereNotIn('je.document_type', ['pembalik', 'penutup'])   // penutup: lihat TrialBalanceService
            // BUG-16: L/R hanya periode berjalan, bukan kumulatif sejak inception
            ->when($range !== null, fn ($q) => $range->whereBetween($q), fn ($q) => $q->where('je.period_year', $year)
                ->when($month !== null, fn ($q) => $q->where('je.period_month', '<=', $month))
                ->when($fromMonth !== null && $fromMonth > 1, fn ($q) => $q->where('je.period_month', '>=', $fromMonth)))
            ->whereIn('a.category', ['pendapatan', 'beban'])
            ->select(
                'a.id as account_id',
                'a.code',
                'a.name',
                'a.category',
                'a.sub_category',
                'a.normal_balance',
                DB::raw('COALESCE(je.business_unit_id, 0) as bu_id'),
                DB::raw('SUM(jl.debit) as total_debit'),
                DB::raw('SUM(jl.kredit) as total_kredit'),
            )
            ->groupBy('a.id', 'a.code', 'a.name', 'a.category', 'a.sub_category', 'a.normal_balance', 'bu_id')
            ->get();

        // Lini yang sudah dinonaktifkan tetapi punya transaksi di periode ini tetap
        // dapat kolom — dulu "Undefined array key" (halaman error) atau total ≠ jumlah kolom.
        $usedBuIds = $query->pluck('bu_id')->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
        $businessUnits = BusinessUnit::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $usedBuIds ?: [0]))
            ->orderBy('code')
            ->get();
        $columns = $businessUnits->pluck('id')->push($tanpaLiniId)->all();

        // Init struktur
        $revenuePerLini = array_fill_keys($columns, 0.0);
        $totalHppPerLini = array_fill_keys($columns, 0.0);
        $totalBebanOpPerLini = array_fill_keys($columns, 0.0);
        $totalLainPerLini = array_fill_keys($columns, 0.0);   // pendapatan lain − beban lain − pajak

        // Group per akun pendapatan
        $revenueRows = [];     // ['code', 'name', perLini[id => amt], total]
        $hppRows = [];
        $bebanOpRows = [];
        $lainRows = [];        // nilai bertanda: pendapatan lain (+), beban lain & pajak (−)

        $byAccount = $query->groupBy('account_id');

        foreach ($byAccount as $accountId => $rows) {
            $first = $rows->first();
            // Sama dengan Laba Rugi ringkasan (bertingkat): setiap akun masuk satu seksi.
            $isLain = ($first->category === 'pendapatan' && $first->sub_category === 'pendapatan_lain')
                || ($first->category === 'beban' && in_array($first->sub_category, ['beban_lain', 'beban_pajak'], true));
            $isPendapatan = $first->category === 'pendapatan' && ! $isLain;
            $isHpp = $first->category === 'beban' && $first->sub_category === 'beban_hpp';
            $isOp  = $first->category === 'beban' && ! $isHpp && ! $isLain;

            $perLini = array_fill_keys($columns, 0.0);
            foreach ($rows as $row) {
                $netCredit = (float) $row->total_kredit - (float) $row->total_debit;
                $netDebit  = (float) $row->total_debit - (float) $row->total_kredit;
                $value = $isPendapatan ? $netCredit : ($isLain ? $netCredit : $netDebit);
                $buId  = (int) $row->bu_id;
                $perLini[$buId] = ($perLini[$buId] ?? 0) + $value;
            }

            $totalRow = array_sum($perLini);

            // Skip jika total 0 (tidak relevan)
            // BUG-18: epsilon (0 dengan toleransi float drift)
            if (abs($totalRow) < 0.005) continue;

            $rowData = [
                'code'    => $first->code,
                'name'    => $first->name,
                'perLini' => $perLini,
                'total'   => $totalRow,
            ];

            if ($isPendapatan) {
                $revenueRows[] = $rowData;
                foreach ($perLini as $buId => $amt) {
                    $revenuePerLini[$buId] += $amt;
                }
            } elseif ($isHpp) {
                $hppRows[] = $rowData;
                foreach ($perLini as $buId => $amt) {
                    $totalHppPerLini[$buId] += $amt;
                }
            } elseif ($isOp) {
                $bebanOpRows[] = $rowData;
                foreach ($perLini as $buId => $amt) {
                    $totalBebanOpPerLini[$buId] += $amt;
                }
            } elseif ($isLain) {
                $lainRows[] = $rowData;
                foreach ($perLini as $buId => $amt) {
                    $totalLainPerLini[$buId] += $amt;
                }
            }
        }

        // Hitung Laba Kotor, Laba Bersih, Margin per lini
        $labaKotorPerLini = [];
        $labaBersihPerLini = [];
        $marginPerLini = [];

        foreach ($columns as $buId) {
            $rev = (float) ($revenuePerLini[$buId] ?? 0);
            $hpp = (float) ($totalHppPerLini[$buId] ?? 0);
            $op  = (float) ($totalBebanOpPerLini[$buId] ?? 0);
            $lk  = $rev - $hpp;
            $lb  = $lk - $op + (float) ($totalLainPerLini[$buId] ?? 0);
            $mrg = $rev > 0 ? round($lb / $rev * 100, 1) : null;
            $labaKotorPerLini[$buId] = $lk;
            $labaBersihPerLini[$buId] = $lb;
            $marginPerLini[$buId] = $mrg;
        }

        // Total semua kolom
        $totalRevenue   = array_sum($revenuePerLini);
        $totalHpp       = array_sum($totalHppPerLini);
        $totalBebanOp   = array_sum($totalBebanOpPerLini);
        $totalLabaKotor = $totalRevenue - $totalHpp;
        $totalLain      = array_sum($totalLainPerLini);
        $totalLabaBersih = $totalLabaKotor - $totalBebanOp + $totalLain;
        $totalMargin = $totalRevenue > 0 ? round($totalLabaBersih / $totalRevenue * 100, 1) : null;

        // Check apakah ada transaksi "Tanpa Lini" (BU id = 0)
        // Nilai negatif (koreksi) juga harus tampil — kalau kolom disembunyikan, total ≠ jumlah kolom.
        $hasTanpaLini = abs($revenuePerLini[$tanpaLiniId] ?? 0) >= 0.005
            || abs($totalHppPerLini[$tanpaLiniId] ?? 0) >= 0.005
            || abs($totalBebanOpPerLini[$tanpaLiniId] ?? 0) >= 0.005
            || abs($totalLainPerLini[$tanpaLiniId] ?? 0) >= 0.005;

        return [
            'businessUnits' => $businessUnits,
            'tanpaLiniId'   => $tanpaLiniId,
            'hasTanpaLini'  => $hasTanpaLini,
            'columns'       => $columns,

            'revenueRows'         => $revenueRows,
            'hppRows'             => $hppRows,
            'bebanOpRows'         => $bebanOpRows,
            'lainRows'            => $lainRows,
            'totalLainPerLini'    => $totalLainPerLini,
            'totalLain'           => $totalLain,

            'revenuePerLini'      => $revenuePerLini,
            'totalHppPerLini'     => $totalHppPerLini,
            'totalBebanOpPerLini' => $totalBebanOpPerLini,
            'labaKotorPerLini'    => $labaKotorPerLini,
            'labaBersihPerLini'   => $labaBersihPerLini,
            'marginPerLini'       => $marginPerLini,

            'totalRevenue'    => $totalRevenue,
            'totalHpp'        => $totalHpp,
            'totalBebanOp'    => $totalBebanOp,
            'totalLabaKotor'  => $totalLabaKotor,
            'totalLabaBersih' => $totalLabaBersih,
            'totalMargin'     => $totalMargin,
        ];
    }
}
