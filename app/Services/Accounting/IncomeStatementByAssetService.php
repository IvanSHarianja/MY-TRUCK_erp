<?php

namespace App\Services\Accounting;

use App\Models\Asset;
use Illuminate\Support\Facades\DB;

/**
 * Laporan Laba Rugi per Unit (per Aset).
 *
 * Basis data: kolom `journal_entry_lines.asset_id` (tagged oleh service
 * MaintenanceService, DepreciationService, RentalLog/RitLog Observer, dan
 * InvoiceService untuk revenue rental/armada).
 *
 * Aset tanpa transaksi apa pun tetap ditampilkan (dengan angka 0) — supaya
 * user aware ada aset yang belum menghasilkan revenue.
 *
 * Filter pembalik: dokumen 'pembalik' di-exclude (efek void = 0 di laporan).
 */
class IncomeStatementByAssetService
{
    /**
     * @return array{
     *     assets: array<int, array<string, mixed>>,
     *     totals: array<string, float>,
     * }
     */
    public function getReport(int $companyId, int $year, ?int $month = null, ?int $fromMonth = null, ?\App\Support\DateRange $range = null): array
    {
        // Ambil semua aset (aktif + maintenance + non_aktif) supaya user
        // bisa lihat aset yang di-retire tapi masih ada residu jurnal.
        $assets = Asset::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->orderBy('asset_code')
            ->get();

        // Agregat per aset dari journal_entry_lines yang tag asset_id.
        $agg = DB::table('journal_entry_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->where('je.company_id', $companyId)
            ->where('je.status', 'posted')
            ->whereNotIn('je.document_type', ['pembalik', 'penutup'])   // penutup: lihat TrialBalanceService
            // BUG-16: L/R per aset hanya periode berjalan, bukan kumulatif
            ->when($range !== null, fn ($q) => $range->whereBetween($q), fn ($q) => $q->where('je.period_year', $year)
                ->when($month !== null, fn ($q) => $q->where('je.period_month', '<=', $month))
                ->when($fromMonth !== null && $fromMonth > 1, fn ($q) => $q->where('je.period_month', '>=', $fromMonth)))
            ->whereNotNull('jl.asset_id')
            ->selectRaw("
                jl.asset_id,
                SUM(CASE WHEN a.category='pendapatan' THEN (jl.kredit - jl.debit) ELSE 0 END) as revenue,
                SUM(CASE WHEN a.category='beban' AND a.sub_category='beban_hpp' THEN (jl.debit - jl.kredit) ELSE 0 END) as hpp,
                SUM(CASE WHEN a.category='beban' AND (a.sub_category IS NULL OR a.sub_category <> 'beban_hpp') THEN (jl.debit - jl.kredit) ELSE 0 END) as beban_op
            ")
            ->groupBy('jl.asset_id')
            ->get()
            ->keyBy('asset_id');

        $rows = [];
        $totalRevenue = 0.0;
        $totalHpp = 0.0;
        $totalBebanOp = 0.0;

        foreach ($assets as $asset) {
            $data = $agg->get($asset->id);
            $revenue  = (float) ($data->revenue  ?? 0);
            $hpp      = (float) ($data->hpp      ?? 0);
            $bebanOp  = (float) ($data->beban_op ?? 0);
            $labaKotor  = $revenue - $hpp;
            $labaBersih = $labaKotor - $bebanOp;
            $margin     = $revenue > 0 ? round($labaBersih / $revenue * 100, 1) : null;

            $rows[] = [
                'asset_id'    => $asset->id,
                'asset_code'  => $asset->asset_code,
                'name'        => $asset->name,
                'type'        => $asset->type,
                'status'      => $asset->status,
                'revenue'     => $revenue,
                'hpp'         => $hpp,
                'beban_op'    => $bebanOp,
                'laba_kotor'  => $labaKotor,
                'laba_bersih' => $labaBersih,
                'margin'      => $margin,
                'has_activity'=> ($revenue + $hpp + $bebanOp) > 0,
            ];

            $totalRevenue  += $revenue;
            $totalHpp      += $hpp;
            $totalBebanOp  += $bebanOp;
        }

        $totalLabaKotor = $totalRevenue - $totalHpp;
        $totalLabaBersih = $totalLabaKotor - $totalBebanOp;
        $totalMargin = $totalRevenue > 0 ? round($totalLabaBersih / $totalRevenue * 100, 1) : null;

        // Rekonsiliasi ke Laba Rugi perusahaan: transaksi yang tidak ditandai unit
        // (beban kantor, gaji staf, pendapatan tanpa unit, dll).
        $is = app(IncomeStatementService::class)->getReport($companyId, $year, $month, null, $fromMonth, $range);
        $isRevenue = (float) $is['totalPendapatan'] + (float) $is['totalPendapatanLain'];
        $isHpp     = (float) $is['totalHpp'];
        $isBeban   = (float) $is['totalBebanOp'] + (float) $is['totalBebanLain'] + (float) $is['totalBebanPajak'];
        $untagged = [
            'revenue'     => round($isRevenue - $totalRevenue, 2),
            'hpp'         => round($isHpp - $totalHpp, 2),
            'beban_op'    => round($isBeban - $totalBebanOp, 2),
        ];
        $untagged['laba_kotor']  = round($untagged['revenue'] - $untagged['hpp'], 2);
        $untagged['laba_bersih'] = round($untagged['laba_kotor'] - $untagged['beban_op'], 2);

        return [
            'assets' => $rows,
            'totals' => [
                'revenue'     => $totalRevenue,
                'hpp'         => $totalHpp,
                'beban_op'    => $totalBebanOp,
                'laba_kotor'  => $totalLabaKotor,
                'laba_bersih' => $totalLabaBersih,
                'margin'      => $totalMargin,
            ],
            'untagged'      => $untagged,
            'labaPerusahaan' => (float) $is['labaBersih'],
            'filtered'      => false,
        ];
    }

    /**
     * Terapkan filter tampilan lalu hitung ulang TOTAL dari baris yang tampil
     * (audit 2026-11-24: dulu total tetap total semua aset walau difilter jenis).
     */
    public static function applyFilters(array $report, ?string $type = null, bool $onlyWithActivity = false): array
    {
        $rows = $report['assets'];
        if ($type) {
            $rows = array_values(array_filter($rows, fn ($r) => $r['type'] === $type));
            $report['filtered'] = true;
        }
        if ($onlyWithActivity) {
            $rows = array_values(array_filter($rows, fn ($r) => $r['has_activity']));
        }
        $report['assets'] = $rows;

        $sum = fn (string $k) => (float) array_sum(array_column($rows, $k));
        $rev = $sum('revenue');
        $lb  = $sum('laba_bersih');
        $report['totals'] = [
            'revenue'     => $rev,
            'hpp'         => $sum('hpp'),
            'beban_op'    => $sum('beban_op'),
            'laba_kotor'  => $sum('laba_kotor'),
            'laba_bersih' => $lb,
            'margin'      => $rev > 0 ? round($lb / $rev * 100, 1) : null,
        ];

        return $report;
    }

    /**
     * Human-readable label untuk asset type.
     */
    public static function typeLabel(?string $type): string
    {
        return match ($type) {
            'dump_truck'            => 'Dump Truck',
            'excavator'             => 'Excavator',
            'bulldozer'             => 'Bulldozer',
            'wheel_loader'          => 'Wheel Loader',
            'kendaraan_operasional' => 'Kendaraan Op.',
            'peralatan_kantor'      => 'Peralatan Kantor',
            'lainnya'               => 'Lainnya',
            default                 => ucwords(str_replace('_', ' ', (string) $type)),
        };
    }
}
