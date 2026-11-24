<?php

namespace App\Filament\Resources\Materials\Tables;

use App\Enums\MaterialJenis;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class MaterialsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('code', 'asc')
            ->columns([
                TextColumn::make('code')
                    ->label('Kode')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->label('Nama Material')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('jenis')
                    ->label('Jenis')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state instanceof MaterialJenis
                        ? $state->label()
                        : (MaterialJenis::tryFrom((string) $state)?->label() ?? (string) $state))
                    ->color(fn ($state): string => ($state instanceof MaterialJenis ? $state : MaterialJenis::tryFrom((string) $state))
                        === MaterialJenis::Sparepart ? 'warning' : 'info'),
                TextColumn::make('harga_per_satuan')
                    ->label('Harga')
                    ->money('IDR')
                    ->sortable(),
                TextColumn::make('satuan')
                    ->label('Satuan')
                    ->badge(),
                TextColumn::make('current_stock')
                    ->label('Stok')
                    ->numeric(decimalPlaces: 2)
                    ->alignEnd()
                    ->sortable()
                    ->color(fn (\App\Models\Material $record): string => match ($record->stockStatus()) {
                        'habis' => 'danger', 'menipis' => 'warning', default => 'success',
                    })
                    ->description(fn (\App\Models\Material $record): ?string => match ($record->stockStatus()) {
                        'habis'   => 'Habis',
                        'menipis' => 'Menipis (min. ' . rtrim(rtrim(number_format((float) $record->stok_minimum, 2, ',', '.'), '0'), ',') . ')',
                        default   => null,
                    })
                    ->weight('semibold'),
                TextColumn::make('current_mac')
                    ->label('MAC (Harga Pokok)')
                    ->money('IDR', 0)
                    ->alignEnd()
                    ->tooltip('Moving Average Cost — auto-recalc dari pembelian material')
                    ->toggleable(),
                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),
            ])
            ->filters([
                SelectFilter::make('jenis')
                    ->label('Jenis')
                    ->options(MaterialJenis::options()),
                SelectFilter::make('satuan')
                    ->options([
                        'm3'  => 'm³',
                        'm2'  => 'm²',
                        'ton' => 'Ton',
                        'kg'  => 'Kilogram',
                        'rit' => 'Rit',
                        'pcs' => 'Pcs',
                        'liter' => 'Liter',
                        'set' => 'Set',
                    ]),
                TernaryFilter::make('is_active')->label('Status Aktif'),
                \Filament\Tables\Filters\Filter::make('stok_menipis')
                    ->label('Stok habis / menipis')
                    ->toggle()
                    ->query(fn ($query) => $query->stokMenipis()),
            ])
            ->recordActions([
                EditAction::make()->label('Buka / Kartu Stok'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
