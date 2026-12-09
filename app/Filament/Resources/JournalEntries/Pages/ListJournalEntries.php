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
    private function coaCount(): int
    {
        return app(\App\Services\Accounting\CoaReviewService::class)->pendingCount(Filament::getTenant()?->getKey() ?? 0);
    }

    public function getTabs(): array
    {
        $n = $this->pendingCount();
        $coa = $this->coaCount();

        return [
            'semua' => Tab::make('Semua Jurnal'),
            'menunggu' => Tab::make(JournalEntriesTable::canApproveTransfer() ? 'Perlu Persetujuan Anda' : 'Menunggu Persetujuan Owner')
                ->icon('heroicon-o-bell-alert')
                ->badge($n > 0 ? $n : null)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->pendingOwnerApproval(Filament::getTenant()?->getKey() ?? 0)),
            // Hanya tampil bila ada baris impor yang akunnya ditebak / di Akun Penampung.
            ...($coa > 0 ? ['cek_coa' => Tab::make('Perlu Dicek COA')
                ->icon('heroicon-o-exclamation-triangle')
                ->badge($coa)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => app(\App\Services\Accounting\CoaReviewService::class)
                    ->pendingEntries($query, Filament::getTenant()?->getKey() ?? 0))] : []),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        if (JournalEntriesTable::canApproveTransfer() && $this->pendingCount() > 0) {
            return 'menunggu';
        }

        return JournalEntriesTable::canReviewCoa() && $this->coaCount() > 0 ? 'cek_coa' : 'semua';
    }

    public function getSubheading(): string|Htmlable|null
    {
        $n = $this->pendingCount();
        $coa = $this->coaCount();
        $parts = [];
        if ($n > 0) {
            $parts[] = JournalEntriesTable::canApproveTransfer()
                ? "⚠ <strong>{$n} jurnal</strong> (pindah dana / saldo awal) menunggu persetujuan Anda — periksa bukti transfernya lalu klik <strong>Setujui &amp; Post</strong>."
                : "{$n} jurnal pindah dana / saldo awal sedang menunggu persetujuan Owner.";
        }
        if ($coa > 0) {
            $parts[] = "⚠ <strong>{$coa} jurnal impor</strong> perlu dicek COA-nya (akun ditebak otomatis / di Akun Penampung) — buka tab <strong>Perlu Dicek COA</strong> lalu klik <strong>Cek COA</strong>.";
        }

        return $parts ? new HtmlString(implode('<br>', $parts)) : null;
    }
}
