<?php

namespace App\Filament\Resources\Materials\Schemas;

use App\Enums\MaterialJenis;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class MaterialForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('code')
                    ->label('Kode Material')
                    ->required()
                    ->maxLength(20)
                    ->placeholder('contoh: MAT-001')
                    ->unique(ignoreRecord: true, modifyRuleUsing: function ($rule) {
                        $tenant = Filament::getTenant();
                        return $rule->where('company_id', $tenant?->getKey());
                    })
                    ->validationMessages([
                        'unique' => 'Kode material ini sudah dipakai. Pilih kode lain.',
                    ]),

                TextInput::make('name')
                    ->label('Nama Material')
                    ->required()
                    ->maxLength(255)
                    ->placeholder('contoh: Sirtu, Pasir Urug, Filter Oli'),

                Select::make('jenis')
                    ->label('Jenis')
                    ->required()
                    ->live()
                    ->default(MaterialJenis::Jual->value)
                    ->options(MaterialJenis::options())
                    ->native(false)
                    ->helperText('Sparepart dipakai sendiri saat servis unit (tidak muncul di Penjualan Material) '
                        . 'dan nilainya masuk akun Persediaan Sparepart.'),

                TextInput::make('harga_per_satuan')
                    ->label('Harga Jual per Satuan')
                    ->required()
                    ->default(0)
                    ->rupiah()
                    // Sparepart tidak dijual — field ini tidak relevan, tapi tetap
                    // dikirim (kolom NOT NULL) supaya nilainya 0.
                    ->visible(fn (Get $get): bool => $get('jenis') !== MaterialJenis::Sparepart->value)
                    ->helperText('Harga jual default ke klien.'),

                TextInput::make('current_mac')
                    ->label('Harga Pokok per Satuan (MAC)')
                    // BIZ-01: HPP sekarang auto-computed dari Moving Average Cost
                    // hasil pembelian material. Field ini DISPLAY ONLY — bukan input.
                    // Untuk mengubah, user harus input pembelian material baru.
                    ->disabled()
                    ->dehydrated(false)  // jangan submit ke DB (readonly display)
                    ->prefix('Rp')
                    ->formatStateUsing(fn ($state) => $state !== null ? number_format((float) $state, 0, ',', '.') : '0')
                    ->helperText('Auto-hitung dari pembelian material (Moving Average Cost). Tidak bisa diedit manual — untuk mengubah, input Pembelian Material baru. Kalau masih 0, artinya belum pernah ada pembelian untuk material ini.'),

                Select::make('satuan')
                    ->label('Satuan')
                    ->required()
                    ->default('m3')
                    ->options([
                        'm3'  => 'm³ (kubik)',
                        'm2'  => 'm² (luas)',
                        'ton' => 'Ton',
                        'kg'  => 'Kilogram',
                        'rit' => 'Rit / Truk',
                        'pcs' => 'Pcs / Unit',
                        'liter' => 'Liter',
                        'set' => 'Set',
                    ])
                    ->native(false),

                TextInput::make('stok_minimum')
                    ->label('Stok Minimum (peringatan)')
                    ->numeric()
                    ->minValue(0)
                    ->step(0.01)
                    ->helperText('Bila stok ≤ angka ini, material ditandai "menipis" di daftar Material. Kosongkan bila tidak perlu (stok 0 tetap ditandai habis).'),

                Toggle::make('is_active')
                    ->label('Aktif')
                    ->default(true),

                Textarea::make('notes')
                    ->label('Catatan')
                    ->rows(2)
                    ->columnSpanFull(),
            ]);
    }
}
