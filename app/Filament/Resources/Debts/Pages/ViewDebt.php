<?php

namespace App\Filament\Resources\Debts\Pages;

use App\Filament\Resources\Debts\DebtResource;
use App\Models\Debt;
use App\Services\Accounting\DebtService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

class ViewDebt extends ViewRecord
{
    protected static string $resource = DebtResource::class;

    public function getSubheading(): ?string
    {
        /** @var Debt $d */
        $d = $this->getRecord();
        $sisa = app(DebtService::class)->outstanding($d);

        return Debt::JENIS[$d->jenis] . ' · Sisa pokok Rp ' . number_format($sisa, 0, ',', '.')
            . ' dari Rp ' . number_format($d->pokok, 0, ',', '.');
    }

    protected function getHeaderActions(): array
    {
        return [
            // Hutang lama tanpa jurnal (sebelum audit 2026-11-28) belum tampil di Neraca.
            Action::make('catat_neraca')
                ->label('Catat ke Neraca (saldo awal)')->icon(Heroicon::OutlinedScale)->color('warning')
                ->authorize(fn () => ($t = \Filament\Facades\Filament::getTenant()) && auth()->user()?->canIn($t, \App\Enums\Permission::DebtManage))
                ->visible(fn () => app(DebtService::class)->canRecordOpening($this->getRecord()))
                ->requiresConfirmation()
                ->modalHeading('Catat hutang lama ke Neraca?')
                ->modalDescription(fn () => 'Hutang ini belum punya jurnal, jadi tidak tampil di Neraca. Sistem membuat jurnal saldo awal: '
                    . 'Dr Ekuitas Saldo Awal / Cr ' . ($this->getRecord()->payableAccount?->name ?? 'akun hutang')
                    . ' sebesar pokok Rp ' . number_format((float) $this->getRecord()->pokok, 0, ',', '.')
                    . '. Jangan dipakai bila hutang ini sudah dijurnal manual (mis. pembelian aset kredit).')
                ->action(function () {
                    try {
                        $j = app(DebtService::class)->recordOpening($this->getRecord(), auth()->user());
                    } catch (ValidationException $e) {
                        Notification::make()->danger()->title('Gagal')->body(collect($e->errors())->flatten()->implode(' '))->send();

                        return;
                    }
                    Notification::make()->success()->title("Tercatat di Buku Besar ({$j->entry_number})")->send();
                }),
            Action::make('delete')
                ->label('Hapus')->icon(Heroicon::OutlinedTrash)->color('danger')
                ->authorize(fn () => auth()->user()->can('delete', $this->getRecord()))
                ->visible(fn () => ! $this->getRecord()->source_type)
                ->requiresConfirmation()
                ->modalDescription('Hanya bisa bila belum ada cicilan dibayar. Jurnal pencairan (bila ada) di-void.')
                ->action(function () {
                    try {
                        app(DebtService::class)->delete($this->getRecord());
                    } catch (ValidationException $e) {
                        Notification::make()->danger()->title('Gagal menghapus')
                            ->body(collect($e->errors())->flatten()->implode(' '))->send();

                        return;
                    }
                    Notification::make()->success()->title('Hutang dihapus')->send();
                    $this->redirect(DebtResource::getUrl('index'));
                }),
        ];
    }
}
