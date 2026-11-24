<?php

namespace App\Filament\Resources\Materials\RelationManagers;

use App\Models\AssetMaintenanceLog;
use App\Models\Material;
use App\Models\MaterialPurchase;
use App\Models\MaterialSale;
use App\Models\MaterialStockMovement;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Kartu Stok: setiap barang masuk (pembelian), keluar (dipakai servis unit /
 * dijual), dan koreksi (batal pembelian / servis / penjualan) beserta sisa stok.
 * Read-only — stok hanya berubah lewat transaksinya.
 */
class StockMovementsRelationManager extends RelationManager
{
    protected static string $relationship = 'stockMovements';

    protected static ?string $title = 'Kartu Stok';

    public function isReadOnly(): bool
    {
        return true;
    }

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        return match ($ownerRecord instanceof Material ? $ownerRecord->stockStatus() : null) {
            'habis' => 'Habis',
            'menipis' => 'Menipis',
            default => null,
        };
    }

    public static function getBadgeColor(Model $ownerRecord, string $pageClass): ?string
    {
        return $ownerRecord instanceof Material && $ownerRecord->stockStatus() === 'habis' ? 'danger' : 'warning';
    }

    private function qty(float $n): string
    {
        $satuan = $this->getOwnerRecord()->satuan;

        return rtrim(rtrim(number_format($n, 2, ',', '.'), '0'), ',') . ($satuan ? " {$satuan}" : '');
    }

    /** "Pembelian PB2611-0003 — Toko Jaya" / "Servis [DT-01] Hino — ganti filter" / "Penjualan PJ… — PT X". */
    public static function sourceLabel(MaterialStockMovement $m): string
    {
        $src = $m->source;
        $batal = $m->movement_type === 'adjustment' ? 'Batal ' : '';

        return match (true) {
            $src instanceof MaterialPurchase => $batal . 'Pembelian ' . $src->purchase_number . ($src->vendor ? ' — ' . $src->vendor->name : ''),
            $src instanceof AssetMaintenanceLog => ($batal ? 'Batal/ubah servis' : 'Dipakai servis')
                . ($src->asset ? ' [' . $src->asset->asset_code . '] ' . $src->asset->name : '')
                . ($src->description ? ' — ' . \Illuminate\Support\Str::limit($src->description, 60) : ''),
            $src instanceof MaterialSale => $batal . 'Penjualan ' . $src->sale_number . ($src->client ? ' — ' . $src->client->name : ''),
            default => (string) ($m->notes ?: 'Koreksi stok'),
        };
    }

    public function table(Table $table): Table
    {
        $owner = $this->getOwnerRecord();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with([
                'source' => fn (MorphTo $morph) => $morph->morphWith([
                    MaterialPurchase::class    => ['vendor'],
                    AssetMaintenanceLog::class => ['asset'],
                    MaterialSale::class        => ['client'],
                ]),
            ]))
            // Urutan kejadian = urutan sisa stok tercatat (stock_after).
            ->defaultSort('id', 'desc')
            ->description(fn () => sprintf(
                'Stok sekarang: %s · Harga pokok rata-rata (MAC): Rp %s · Nilai persediaan: Rp %s%s',
                $this->qty((float) $owner->fresh()->current_stock),
                number_format((float) $owner->fresh()->current_mac, 0, ',', '.'),
                number_format((float) $owner->fresh()->current_stock * (float) $owner->fresh()->current_mac, 0, ',', '.'),
                $owner->stok_minimum !== null ? ' · Stok minimum: ' . $this->qty((float) $owner->stok_minimum) : '',
            ))
            ->emptyStateHeading('Belum ada pergerakan stok')
            ->emptyStateDescription('Stok bertambah lewat Pembelian Material dan berkurang saat dipakai di Catat Pemeliharaan (Sparepart dari Stok) atau dijual.')
            ->columns([
                TextColumn::make('movement_date')->label('Tanggal')->date('d M Y'),
                TextColumn::make('movement_type')->label('Jenis')->badge()
                    ->state(fn (MaterialStockMovement $m) => match (true) {
                        $m->movement_type === 'in' => 'Masuk',
                        $m->movement_type === 'out' => 'Keluar',
                        (float) $m->qty_change >= 0 => 'Koreksi +',
                        default => 'Koreksi −',
                    })
                    ->color(fn (MaterialStockMovement $m) => match ($m->movement_type) {
                        'in' => 'success', 'out' => 'warning', default => 'gray',
                    }),
                TextColumn::make('keterangan')->label('Keterangan')->wrap()
                    ->state(fn (MaterialStockMovement $m) => self::sourceLabel($m)),
                TextColumn::make('masuk')->label('Masuk')->alignEnd()
                    ->state(fn (MaterialStockMovement $m) => (float) $m->qty_change > 0 ? $this->qty((float) $m->qty_change) : null)
                    ->placeholder('–')->color('success'),
                TextColumn::make('keluar')->label('Keluar')->alignEnd()
                    ->state(fn (MaterialStockMovement $m) => (float) $m->qty_change < 0 ? $this->qty(abs((float) $m->qty_change)) : null)
                    ->placeholder('–')->color('warning'),
                TextColumn::make('unit_cost')->label('Harga / Satuan')->money('IDR', 0)->alignEnd()->toggleable(),
                TextColumn::make('stock_after')->label('Sisa')->alignEnd()->weight('bold')
                    ->state(fn (MaterialStockMovement $m) => $this->qty((float) $m->stock_after)),
            ])
            ->filters([
                SelectFilter::make('movement_type')->label('Jenis')
                    ->options(['in' => 'Masuk', 'out' => 'Keluar', 'adjustment' => 'Koreksi']),
                Filter::make('tanggal')
                    ->schema([
                        DatePicker::make('dari')->label('Dari')->native(false),
                        DatePicker::make('sampai')->label('Sampai')->native(false),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['dari'] ?? null, fn ($q, $d) => $q->whereDate('movement_date', '>=', $d))
                        ->when($data['sampai'] ?? null, fn ($q, $d) => $q->whereDate('movement_date', '<=', $d))),
            ]);
    }
}
