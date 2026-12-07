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
        $sisa = (float) OperationalCostRequest::query()->where('status', 'sebagian')->get()->sum(fn ($r) => $r->sisa());

        $parts = array_filter([
            $total > 0 ? 'Menunggu dibayar: Rp ' . number_format($total, 0, ',', '.') . ' — pilih beberapa baris lalu "Bayar yang dipilih" untuk membayar sekaligus.' : null,
            $sisa > 0 ? 'Sisa dari pembayaran sebagian: Rp ' . number_format($sisa, 0, ',', '.') . ' (tombol "Bayar Sisa").' : null,
        ]);

        return $parts ? implode(' ', $parts) : null;
    }
}
