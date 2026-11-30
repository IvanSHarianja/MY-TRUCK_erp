<?php

namespace App\Filament\Pages\Reports;

use App\Enums\Permission;
use App\Filament\Pages\Reports\Concerns\RequiresReportPermission;
use App\Services\Accounting\AssetLedgerService;
use App\Services\Accounting\LedgerReconciliationService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * Rekonsiliasi Buku Besar: angka menu (aset, persediaan, piutang, hutang,
 * kasbon, DP proyek) vs saldo akunnya di Buku Besar. Lihat LedgerReconciliationService.
 */
class LedgerReconciliation extends Page
{
    use RequiresReportPermission;

    protected string $view = 'filament.pages.reports.ledger-reconciliation';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCheckBadge;

    protected static ?string $navigationLabel = 'Rekonsiliasi Buku Besar';

    protected static string|\UnitEnum|null $navigationGroup = 'Laporan Keuangan';

    protected static ?int $navigationSort = 11;

    protected static ?string $title = 'Rekonsiliasi Menu vs Buku Besar';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('catat_aset')
                ->label('Catat aset lama ke Neraca')
                ->icon(Heroicon::OutlinedBuildingOffice2)
                ->color('warning')
                ->authorize(fn () => auth()->user()?->canCurrent(Permission::MasterDataManage) ?? false)
                ->visible(fn () => app(AssetLedgerService::class)->unrecorded(Filament::getTenant()->getKey())->isNotEmpty())
                ->requiresConfirmation()
                ->modalHeading('Catat aset lama ke Neraca?')
                ->modalDescription('Setiap aset yang belum punya jurnal dicatat sebagai SALDO AWAL: Dr Aset Tetap (harga beli) / '
                    . 'Cr Akumulasi Penyusutan (akumulasi awal) / Cr Ekuitas Saldo Awal (sisanya). Aset yang dibeli tunai/kredit '
                    . 'setelah memakai MY-TRUCK sebaiknya diisi Cara Perolehan-nya satu per satu di form aset.')
                ->action(function () {
                    $r = app(AssetLedgerService::class)->recordOpening(Filament::getTenant()->getKey());
                    $n = Notification::make()->title(count($r['posted']) . ' aset tercatat di Buku Besar');
                    if ($r['errors']) {
                        $n->warning()->body('Gagal: ' . collect($r['errors'])->map(fn ($m, $c) => "{$c} — {$m}")->implode('; '))->persistent();
                    } else {
                        $n->success();
                    }
                    $n->send();
                }),
        ];
    }

    protected function getViewData(): array
    {
        $tenant = Filament::getTenant();

        return [
            'companyName' => $tenant->name,
            'report'      => app(LedgerReconciliationService::class)->build($tenant->getKey()),
        ];
    }
}
