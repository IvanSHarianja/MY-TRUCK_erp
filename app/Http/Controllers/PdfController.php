<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Company;
use App\Models\Invoice;
use App\Services\Accounting\GeneralLedgerService;
use Illuminate\Support\Carbon;
use App\Services\Accounting\AssetCostPerUnitService;
use App\Services\Accounting\AssetDepreciationReportService;
use App\Services\Accounting\BalanceSheetService;
use App\Services\Accounting\CashFlowLakService;
use App\Services\Accounting\CashFlowService;
use App\Services\Accounting\EquityStatementService;
use App\Services\Accounting\IncomeStatementByAssetService;
use App\Services\Accounting\IncomeStatementMatrixService;
use App\Services\Accounting\IncomeStatementService;
use App\Services\Accounting\TrialBalanceService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

class PdfController extends Controller
{
    /**
     * Cetak PDF Invoice.
     */
    public function invoice(Invoice $invoice)
    {
        $invoice->load(['client', 'businessUnit', 'payments.cashAccount']);
        $company = Company::findOrFail($invoice->company_id);

        $pdf = Pdf::loadView('pdf.invoice', [
            'invoice' => $invoice,
            'company' => $company,
        ])->setPaper('a4');

        $filename = "Invoice-{$invoice->invoice_number}.pdf";

        return $pdf->stream($filename);
    }

    /**
     * Trial Balance PDF.
     */
    public function trialBalance(Request $request, Company $tenant)
    {
        $year  = (int) $request->query('year', now()->year);
        $month = $request->query('month') ? (int) $request->query('month') : null;

        $range = $this->rangeFrom($request);
        if ($range) {
            $year = (int) $range->to->year;
            $month = (int) $range->to->month;
        }
        $service = app(TrialBalanceService::class);
        $balances = $service->getBalancesByCategory($tenant->id, $year, $range ? null : $month, $range);
        $totals = $service->getGrandTotal($tenant->id, $year, $range ? null : $month, $range);

        $pdf = Pdf::loadView('pdf.reports.trial-balance', [
            'company'    => $tenant,
            'year'       => $year,
            'month'      => $month,
            'balances'   => $balances,
            'totals'     => $totals,
            'periodLabel' => $range ? $range->asOfLabel() : \App\Support\ReportPeriod::asOf($year, $month),
        ])->setPaper('a4');

        return $pdf->stream("Neraca-Saldo-{$tenant->slug}-{$year}-" . ($month ?? 'YTD') . ".pdf");
    }

    /**
     * Buku Besar PDF. Terlalu banyak baris → hanya ringkasan per akun (DomPDF
     * lambat & boros memori untuk ribuan baris); rincian lengkap lewat Excel.
     */
    public function generalLedger(Request $request, Company $tenant)
    {
        [$dari, $sampai, $accountId] = $this->ledgerFilters($request, $tenant);

        $ledger = app(GeneralLedgerService::class)
            ->build($tenant->id, $dari, $sampai, $accountId, lineLimit: 3000);

        $pdf = Pdf::loadView('pdf.reports.general-ledger', [
            'company'     => $tenant,
            'ledger'      => $ledger,
            'dari'        => $dari,
            'sampai'      => $sampai,
            'periodLabel' => $dari->translatedFormat('d F Y') . ' s/d ' . $sampai->translatedFormat('d F Y'),
        ])->setPaper('a4', 'landscape');

        return $pdf->stream("Buku-Besar-{$tenant->slug}-{$dari->format('Ymd')}-{$sampai->format('Ymd')}.pdf");
    }

    /** Laporan Harian Keuangan untuk satu tanggal. */
    public function dailyReport(Request $request, Company $tenant)
    {
        $data = $request->validate(['tanggal' => ['required', 'date']]);
        $date = Carbon::parse($data['tanggal'])->startOfDay();

        $pdf = Pdf::loadView('pdf.reports.daily-report', [
            'company'     => $tenant,
            'report'      => app(\App\Services\Accounting\DailyCashReportService::class)->build($tenant->id, $date),
            'periodLabel' => $date->translatedFormat('l, d F Y'),
        ])->setPaper('a4', 'portrait');

        return $pdf->stream("Laporan-Harian-{$tenant->slug}-{$date->format('Ymd')}.pdf");
    }

    /**
     * Filter Buku Besar dari query string. Akun wajib milik PT ini (IDOR).
     *
     * @return array{0: Carbon, 1: Carbon, 2: ?int}
     */
    public static function ledgerFilters(Request $request, Company $tenant): array
    {
        $data = $request->validate([
            'dari'       => ['required', 'date'],
            'sampai'     => ['required', 'date', 'after_or_equal:dari'],
            'account_id' => ['nullable', 'integer'],
        ]);

        $accountId = null;
        if (! empty($data['account_id'])) {
            $accountId = Account::withoutGlobalScopes()->where('company_id', $tenant->id)->whereKey($data['account_id'])->value('id');
            abort_unless($accountId, 404);
        }

        return [Carbon::parse($data['dari'])->startOfDay(), Carbon::parse($data['sampai'])->startOfDay(), $accountId];
    }

    /**
     * Income Statement PDF.
     */
    public function incomeStatement(Request $request, Company $tenant)
    {
        $year  = (int) $request->query('year', now()->year);
        $month = $request->query('month') ? (int) $request->query('month') : null;
        [$fromMonth, $month] = \App\Support\ReportPeriod::normalizeRange($request->query('from_month') ? (int) $request->query('from_month') : null, $month);
        $businessUnitId = $request->query('business_unit_id') ? (int) $request->query('business_unit_id') : null;

        $range = $this->rangeFrom($request);
        if ($range) {
            $year = (int) $range->to->year;
            $month = (int) $range->to->month;
        }
        $report = app(IncomeStatementService::class)->getReport($tenant->id, $year, $month, $businessUnitId, $fromMonth, $range);

        $pdf = Pdf::loadView('pdf.reports.income-statement', array_merge($report, [
            'company'     => $tenant,
            'year'        => $year,
            'month'       => $month,
            'periodLabel' => $range ? $range->label() : \App\Support\ReportPeriod::range($year, $month, $fromMonth),
        ]))->setPaper('a4');

        return $pdf->stream("Laba-Rugi-{$tenant->slug}-{$year}-" . ($month ?? 'YTD') . ".pdf");
    }

    /**
     * Income Statement Matrix per Lini PDF.
     */
    public function incomeStatementMatrix(Request $request, Company $tenant)
    {
        $year  = (int) $request->query('year', now()->year);
        $month = $request->query('month') ? (int) $request->query('month') : null;
        [$fromMonth, $month] = \App\Support\ReportPeriod::normalizeRange($request->query('from_month') ? (int) $request->query('from_month') : null, $month);

        $range = $this->rangeFrom($request);
        if ($range) {
            $year = (int) $range->to->year;
            $month = (int) $range->to->month;
        }
        $report = app(IncomeStatementMatrixService::class)->getReport($tenant->id, $year, $month, $fromMonth, $range);

        $pdf = Pdf::loadView('pdf.reports.income-statement-matrix', array_merge($report, [
            'company'     => $tenant,
            'year'        => $year,
            'month'       => $month,
            'periodLabel' => $range ? $range->label() : \App\Support\ReportPeriod::range($year, $month, $fromMonth),
        ]))->setPaper('a4', 'landscape');  // landscape karena matrix lebar

        return $pdf->stream("Laba-Rugi-per-Lini-{$tenant->slug}-{$year}-" . ($month ?? 'YTD') . ".pdf");
    }

    /**
     * Income Statement per Aset PDF — cost tracking per unit.
     */
    public function incomeStatementByAsset(Request $request, Company $tenant)
    {
        $year  = (int) $request->query('year', now()->year);
        $month = $request->query('month') ? (int) $request->query('month') : null;
        [$fromMonth, $month] = \App\Support\ReportPeriod::normalizeRange($request->query('from_month') ? (int) $request->query('from_month') : null, $month);
        $type  = $request->query('type');

        $range = $this->rangeFrom($request);
        if ($range) {
            $year = (int) $range->to->year;
            $month = (int) $range->to->month;
        }
        $report = app(IncomeStatementByAssetService::class)->getReport($tenant->id, $year, $month, $fromMonth, $range);

        // Filter jenis; total dihitung ulang dari baris yang dicetak.
        $report = IncomeStatementByAssetService::applyFilters($report, $type ?: null);

        $pdf = Pdf::loadView('pdf.reports.income-statement-by-asset', array_merge($report, [
            'company'     => $tenant,
            'year'        => $year,
            'month'       => $month,
            'typeFilter'  => $type,
            'periodLabel' => $range ? $range->label() : \App\Support\ReportPeriod::range($year, $month, $fromMonth),
        ]))->setPaper('a4', 'landscape');  // landscape supaya 8 kolom muat

        return $pdf->stream("Laba-Rugi-per-Unit-{$tenant->slug}-{$year}-" . ($month ?? 'YTD') . ".pdf");
    }

    /**
     * Balance Sheet PDF.
     */
    public function balanceSheet(Request $request, Company $tenant)
    {
        $year  = (int) $request->query('year', now()->year);
        $month = $request->query('month') ? (int) $request->query('month') : null;

        $range = $this->rangeFrom($request);
        if ($range) {
            $year = (int) $range->to->year;
            $month = (int) $range->to->month;
        }
        $report = app(BalanceSheetService::class)->getReport($tenant->id, $year, $month, $range?->to);

        $pdf = Pdf::loadView('pdf.reports.balance-sheet', array_merge($report, [
            'company'     => $tenant,
            'year'        => $year,
            'month'       => $month,
            'periodLabel' => $range ? $range->asOfLabel() : \App\Support\ReportPeriod::asOf($year, $month),
        ]))->setPaper('a4');

        return $pdf->stream("Neraca-{$tenant->slug}-{$year}-" . ($month ?? 'YTD') . ".pdf");
    }

    /**
     * Equity Statement PDF.
     */
    public function equityStatement(Request $request, Company $tenant)
    {
        $year  = (int) $request->query('year', now()->year);
        $month = $request->query('month') ? (int) $request->query('month') : null;

        $range = $this->rangeFrom($request);
        if ($range) {
            $year = (int) $range->to->year;
            $month = (int) $range->to->month;
        }
        $report = app(EquityStatementService::class)->getReport($tenant->id, $year, $month, $range);

        $pdf = Pdf::loadView('pdf.reports.equity-statement', array_merge($report, [
            'company'     => $tenant,
            'year'        => $year,
            'month'       => $month,
            'periodLabel' => $range ? $range->label() : \App\Support\ReportPeriod::range($year, $month),
        ]))->setPaper('a4');

        return $pdf->stream("Perubahan-Ekuitas-{$tenant->slug}-{$year}-" . ($month ?? 'YTD') . ".pdf");
    }

    /**
     * Cash Flow PDF.
     */
    public function cashFlow(Request $request, Company $tenant)
    {
        $year  = (int) $request->query('year', now()->year);
        $month = $request->query('month') ? (int) $request->query('month') : null;

        $range = $this->rangeFrom($request);
        if ($range) {
            $year = (int) $range->to->year;
            $month = (int) $range->to->month;
        }
        $report = app(CashFlowService::class)->getReport($tenant->id, $year, $month, $range);

        $pdf = Pdf::loadView('pdf.reports.cash-flow', array_merge($report, [
            'company'     => $tenant,
            'year'        => $year,
            'month'       => $month,
            'periodLabel' => $range ? $range->label() : \App\Support\ReportPeriod::month($year, $month),
        ]))->setPaper('a4');

        return $pdf->stream("Arus-Kas-{$tenant->slug}-{$year}-" . ($month ?? 'YTD') . ".pdf");
    }

    /**
     * Cash Flow LAK (Format Operasional) PDF — mirror layout Excel legacy.
     */
    public function cashFlowLak(Request $request, Company $tenant)
    {
        $year  = (int) $request->query('year', now()->year);
        $month = $request->query('month') ? (int) $request->query('month') : null;

        $range = $this->rangeFrom($request);
        if ($range) {
            $year = (int) $range->to->year;
            $month = (int) $range->to->month;
        }
        $report = app(CashFlowLakService::class)->getReport($tenant->id, $year, $month, $range);

        $pdf = Pdf::loadView('pdf.reports.cash-flow-lak', array_merge($report, [
            'company'     => $tenant,
            'year'        => $year,
            'month'       => $month,
            'periodLabel' => $range ? $range->label() : \App\Support\ReportPeriod::month($year, $month),
        ]))->setPaper('a4');

        return $pdf->stream("Arus-Kas-LAK-{$tenant->slug}-{$year}-" . ($month ?? 'YTD') . ".pdf");
    }

    /**
     * BIZ-04: Laporan Penyusutan per Aset PDF.
     */
    public function assetDepreciation(Request $request, Company $tenant)
    {
        $year  = (int) $request->query('year', now()->year);
        $month = (int) $request->query('month', now()->month);

        $range = $this->rangeFrom($request);
        if ($range) {
            $year = (int) $range->to->year;
            $month = (int) $range->to->month;
        }
        $filters = [
            'type'             => $request->query('type') ?: null,
            'business_unit_id' => $request->query('business_unit_id') ? (int) $request->query('business_unit_id') : null,
            'method'           => $request->query('method') ?: null,
        ];

        $report = app(AssetDepreciationReportService::class)->getReport(
            $tenant->id, $year, $month, $filters, $range?->to,
        );

        $pdf = Pdf::loadView('pdf.reports.asset-depreciation', array_merge($report, [
            'company'     => $tenant,
            'year'        => $year,
            'month'       => $month,
            'filters'     => $filters,
            // Layout _layout.blade.php butuh $periodLabel (camelCase); service
            // return 'period_label' (snake_case). Alias eksplisit di sini.
            'periodLabel' => $report['period_label'],
        ]))->setPaper('a4', 'landscape');

        return $pdf->stream("Penyusutan-Aset-{$tenant->slug}-{$year}-{$month}.pdf");
    }

    /**
     * BIZ-05: Laporan Biaya Operasional per Unit PDF.
     */
    public function assetCostPerUnit(Request $request, Company $tenant)
    {
        $year  = (int) $request->query('year', now()->year);
        $month = (int) $request->query('month', now()->month);

        $range = $this->rangeFrom($request);
        if ($range) {
            $year = (int) $range->to->year;
            $month = (int) $range->to->month;
        }
        $filters = [
            'type'             => $request->query('type') ?: null,
            'business_unit_id' => $request->query('business_unit_id') ? (int) $request->query('business_unit_id') : null,
            'only_losing'      => (bool) $request->query('only_losing', false),
        ];

        $report = app(AssetCostPerUnitService::class)->getReport(
            $tenant->id, $year, $month, $filters, $range,
        );

        $pdf = Pdf::loadView('pdf.reports.asset-cost-per-unit', array_merge($report, [
            'company'     => $tenant,
            'year'        => $year,
            'month'       => $month,
            'filters'     => $filters,
            'periodLabel' => $report['period_label'],
        ]))->setPaper('a4', 'landscape');

        return $pdf->stream("Biaya-per-Unit-{$tenant->slug}-{$year}-{$month}.pdf");
    }

    /**
     * Rentang tanggal dari query (?dari=&sampai=) — dikirim halaman laporan sejak
     * filter "Dari/Sampai tanggal" (2026-11-28). Tanpa itu: filter tahun/bulan lama.
     */
    private function rangeFrom(Request $request): ?\App\Support\DateRange
    {
        $sampai = $request->query('sampai');
        if (! $sampai) {
            return null;
        }

        return new \App\Support\DateRange($request->query('dari') ?: $sampai, $sampai);
    }

    private function periodLabel(int $year, ?int $month): string
    {
        $months = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
        return $month
            ? $months[$month - 1] . ' ' . $year
            : "Tahun {$year} (s.d. akhir tahun)";
    }
}
