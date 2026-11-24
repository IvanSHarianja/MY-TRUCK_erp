<?php

namespace App\Filament\Resources\OperationalCosts\Pages;

use App\Filament\Resources\OperationalCosts\OperationalCostResource;
use App\Models\OperationalCostRequest;
use Filament\Resources\Pages\ListRecords;

class ListOperationalCosts extends ListRecords
{
    protected static string $resource = OperationalCostResource::class;

    public function getSubheading(): ?string
    {
        $total = (float) OperationalCostRequest::query()->where('status', 'menunggu')->sum('total');

        return $total > 0
            ? 'Menunggu dibayar: Rp ' . number_format($total, 0, ',', '.') . ' — pilih beberapa baris lalu "Bayar yang dipilih" untuk membayar sekaligus.'
            : null;
    }
}
