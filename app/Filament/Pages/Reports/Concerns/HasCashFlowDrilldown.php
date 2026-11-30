<?php

namespace App\Filament\Pages\Reports\Concerns;

use App\Filament\Resources\JournalEntries\JournalEntryResource;
use App\Services\Accounting\CashFlowLakService;
use App\Services\Accounting\CashFlowService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Support\Enums\Width;

/**
 * Klik nominal Arus Kas → daftar transaksi pembentuknya (masukan 2026-11-28).
 *
 * View memanggil: wire:click="mountAction('rincian', { sumber: 'psak', kategori: 'operasi', arah: 'in', judul: '…' })"
 * atau untuk LAK: { sumber: 'lak', key: 'pengeluaran_alber.0', judul: '…' }.
 * Rincian memakai alokasi yang sama dengan laporan, jadi totalnya = angka yang diklik.
 */
trait HasCashFlowDrilldown
{
    public function rincianAction(): Action
    {
        return Action::make('rincian')
            ->modalHeading(fn (array $arguments): string => 'Rincian: ' . ($arguments['judul'] ?? 'Arus Kas'))
            ->modalDescription(fn (): string => $this->range()->label())
            ->modalWidth(Width::FiveExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Tutup')
            ->modalContent(fn (array $arguments) => view('filament.pages.reports.partials.cash-flow-rincian', [
                'items'      => $this->rincianItems($arguments),
                'journalUrl' => JournalEntryResource::canViewAny()
                    ? fn (int $id): string => JournalEntryResource::getUrl('edit', ['record' => $id])
                    : null,
            ]));
    }

    /** @return list<array<string, mixed>> */
    public function rincianItems(array $arguments): array
    {
        $companyId = Filament::getTenant()->getKey();
        if (($arguments['sumber'] ?? 'psak') === 'lak') {
            return app(CashFlowLakService::class)->details($companyId, $this->year, $this->month, (string) ($arguments['key'] ?? ''), $this->range());
        }
        $kategori = in_array($arguments['kategori'] ?? '', ['operasi', 'investasi', 'pendanaan', 'semua'], true) ? $arguments['kategori'] : 'semua';
        $arah = ($arguments['arah'] ?? 'in') === 'out' ? 'out' : 'in';

        return app(CashFlowService::class)->details($companyId, $this->year, $this->month, $kategori, $arah, $this->range());
    }
}
