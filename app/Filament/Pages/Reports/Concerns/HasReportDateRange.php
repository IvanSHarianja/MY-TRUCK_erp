<?php

namespace App\Filament\Pages\Reports\Concerns;

use App\Support\DateRange;
use Filament\Forms\Components\DatePicker;

/**
 * Filter "Dari tanggal – Sampai tanggal" untuk laporan keuangan (masukan
 * 2026-11-28: sama dengan Buku Besar). Laporan posisi (Neraca, Neraca Saldo,
 * Penyusutan) hanya memakai satu tanggal "Per tanggal".
 *
 * $year / $month tetap diisi dari tanggal akhir supaya kode lama yang masih
 * membacanya (judul, tautan) tetap jalan.
 */
trait HasReportDateRange
{
    public ?string $dari = null;

    public ?string $sampai = null;

    /** $asOf: laporan posisi (satu tanggal) — "dari" dikosongkan supaya tidak pernah ikut terpakai. */
    protected function initDateRange(bool $asOf = false): void
    {
        $this->dari = $asOf ? null : now()->startOfMonth()->toDateString();
        $this->sampai = now()->toDateString();
        $this->syncYearMonth();
    }

    /** @return array<string, string> untuk $this->form->fill() */
    protected function dateRangeState(): array
    {
        return ['dari' => $this->dari, 'sampai' => $this->sampai];
    }

    public function range(): DateRange
    {
        return DateRange::fromInput($this->dari, $this->sampai);
    }

    private function syncYearMonth(): void
    {
        $to = $this->range()->to;
        if (property_exists($this, 'year')) {
            $this->year = (int) $to->year;
        }
        if (property_exists($this, 'month')) {
            $this->month = (int) $to->month;
        }
    }

    /** @return list<DatePicker> */
    protected function dateRangeFields(bool $asOf = false): array
    {
        $sampai = DatePicker::make('sampai')
            ->label($asOf ? 'Per tanggal' : 'Sampai tanggal')
            ->native(false)->displayFormat('d/m/Y')
            ->required()
            ->live()
            ->afterStateUpdated(function ($state) {
                $this->sampai = $state ?: null;
                $this->syncYearMonth();
            });

        if ($asOf) {
            return [$sampai];
        }

        return [
            DatePicker::make('dari')
                ->label('Dari tanggal')
                ->native(false)->displayFormat('d/m/Y')
                ->required()
                ->live()
                ->afterStateUpdated(function ($state) {
                    $this->dari = $state ?: null;
                    $this->syncYearMonth();
                }),
            $sampai,
        ];
    }

    /** Parameter tanggal untuk tautan PDF / ekspor. */
    protected function rangeQuery(): array
    {
        return $this->range()->query();
    }
}
