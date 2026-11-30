<?php

namespace App\Filament\Resources\JournalEntries\Pages;

use App\Filament\Resources\JournalEntries\JournalEntryResource;
use App\Filament\Resources\JournalEntries\Tables\JournalEntriesTable;
use App\Models\JournalEntry;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

class ListJournalEntries extends ListRecords
{
    protected static string $resource = JournalEntryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    /** Jumlah draft pindah dana / saldo awal yang menunggu persetujuan Owner. */
    private function pendingCount(): int
    {
        return JournalEntry::query()->pendingOwnerApproval(Filament::getTenant()?->getKey() ?? 0)->count();
    }

    /**
     * Penanda permintaan persetujuan (masukan 2026-11-28): tab tersendiri dengan
     * jumlahnya. Pemberi persetujuan (Owner) langsung dibukakan tab ini bila ada.
     */
    public function getTabs(): array
    {
        $n = $this->pendingCount();

        return [
            'semua' => Tab::make('Semua Jurnal'),
            'menunggu' => Tab::make(JournalEntriesTable::canApproveTransfer() ? 'Perlu Persetujuan Anda' : 'Menunggu Persetujuan Owner')
                ->icon('heroicon-o-bell-alert')
                ->badge($n > 0 ? $n : null)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->pendingOwnerApproval(Filament::getTenant()?->getKey() ?? 0)),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return JournalEntriesTable::canApproveTransfer() && $this->pendingCount() > 0 ? 'menunggu' : 'semua';
    }

    public function getSubheading(): string|Htmlable|null
    {
        $n = $this->pendingCount();
        if ($n === 0) {
            return null;
        }

        return new HtmlString(JournalEntriesTable::canApproveTransfer()
            ? "⚠ <strong>{$n} jurnal</strong> (pindah dana / saldo awal) menunggu persetujuan Anda — periksa bukti transfernya lalu klik <strong>Setujui &amp; Post</strong>."
            : "{$n} jurnal pindah dana / saldo awal sedang menunggu persetujuan Owner.");
    }
}
