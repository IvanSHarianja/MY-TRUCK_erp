<?php

use App\Http\Controllers\CoaExportController;
use App\Http\Controllers\CoaTemplateController;
use App\Http\Controllers\GeneralLedgerExportController;
use App\Http\Controllers\MaterialMarginExportController;
use App\Http\Controllers\PanduanController;
use App\Http\Controllers\PdfController;
use App\Http\Controllers\ReceivableExportController;
use App\Http\Controllers\SopExportController;
use Illuminate\Support\Facades\Route;

/**
 * Root URL → redirect ke /admin.
 *
 * Filament otomatis handle:
 *  - Belum login → tampil halaman login (/admin/login)
 *  - Sudah login → ke dashboard tenant (/admin/{tenant-slug})
 */
Route::get('/', fn () => redirect('/admin'));

/**
 * Download template Excel COA — public (dipakai saat first-time register PT,
 * user belum login). File template kosong tanpa data sensitif.
 * Throttle: max 20 request/menit per IP — endpoint membangun spreadsheet
 * in-memory tiap request, cegah abuse.
 */
Route::get('/coa-template.xlsx', CoaTemplateController::class)
    ->middleware('throttle:20,1')
    ->name('coa.template.download');

/**
 * Isi pop-up Panduan Pengguna (HTML fragment, di-fetch saat pop-up dibuka).
 * Cek login di controller — lihat PanduanController.
 */
Route::get('/panduan/konten', PanduanController::class)
    ->middleware('throttle:60,1')
    ->name('panduan.konten');

/**
 * PDF Export Routes (auth + tenant access required).
 *
 * BUG-01 & BUG-02 fix: middleware `pdf.tenant` (EnsurePdfTenantAccess) mencegah
 * user Company A akses invoice/laporan keuangan Company B via URL guessing.
 * Sebelumnya cuma middleware `auth` — cukup login jadi user manapun.
 *
 * Format: /pdf/invoice/{invoice} atau /pdf/{tenant_slug}/{module}
 */
Route::middleware(['web', 'auth', 'pdf.tenant'])->prefix('pdf')->name('pdf.')->group(function () {
    // Invoice (guard via invoice->company)
    Route::get('/invoice/{invoice}', [PdfController::class, 'invoice'])
        ->name('invoice');

    // Laporan Keuangan per tenant (guard via {tenant:slug})
    Route::prefix('{tenant:slug}')->group(function () {
        Route::get('/trial-balance', [PdfController::class, 'trialBalance'])->name('trial-balance');
        Route::get('/general-ledger', [PdfController::class, 'generalLedger'])->name('general-ledger');
        Route::get('/daily-report', [PdfController::class, 'dailyReport'])->name('daily-report');
        Route::get('/income-statement', [PdfController::class, 'incomeStatement'])->name('income-statement');
        Route::get('/income-statement-matrix', [PdfController::class, 'incomeStatementMatrix'])->name('income-statement-matrix');
        Route::get('/income-statement-by-asset', [PdfController::class, 'incomeStatementByAsset'])->name('income-statement-by-asset');
        Route::get('/balance-sheet', [PdfController::class, 'balanceSheet'])->name('balance-sheet');
        Route::get('/equity-statement', [PdfController::class, 'equityStatement'])->name('equity-statement');
        Route::get('/cash-flow', [PdfController::class, 'cashFlow'])->name('cash-flow');
        Route::get('/cash-flow-lak', [PdfController::class, 'cashFlowLak'])->name('cash-flow-lak');
        Route::get('/asset-depreciation', [PdfController::class, 'assetDepreciation'])->name('asset-depreciation');
        Route::get('/asset-cost-per-unit', [PdfController::class, 'assetCostPerUnit'])->name('asset-cost-per-unit');
    });
});

/**
 * Backup Excel format SOP Armada. Akses tenant + izin DataExport dicek di
 * controller (bukan pdf.tenant — middleware itu mewajibkan izin laporan PDF).
 * Throttle ketat: satu export memakan ±500 MB memori & ±1 menit.
 */
Route::middleware(['web', 'auth', 'throttle:5,1'])
    ->get('/export/{tenant:slug}/sop/{file}.xlsx', SopExportController::class)
    ->whereIn('file', array_column(\App\Services\Export\SopFile::cases(), 'value'))
    ->name('export.sop');

/** Excel Margin Penjualan Material (izin dicek di controller). */
Route::middleware(['web', 'auth', 'throttle:20,1'])
    ->get('/export/{tenant:slug}/margin-material.xlsx', MaterialMarginExportController::class)
    ->name('export.margin-material');

/** Excel Buku Besar (izin Lihat Laporan dicek di controller). */
Route::middleware(['web', 'auth', 'throttle:20,1'])
    ->get('/export/{tenant:slug}/buku-besar.xlsx', GeneralLedgerExportController::class)
    ->name('export.buku-besar');

/** Excel Laporan Tagihan & Piutang (izin dicek di controller). */
Route::middleware(['web', 'auth', 'throttle:20,1'])
    ->get('/export/{tenant:slug}/piutang.xlsx', ReceivableExportController::class)
    ->name('export.piutang');

/** Excel Daftar Akun (COA) — format sama dengan Import Update COA. Akses tenant dicek di controller. */
Route::middleware(['web', 'auth', 'throttle:20,1'])
    ->get('/export/{tenant:slug}/coa.xlsx', CoaExportController::class)
    ->name('export.coa');
