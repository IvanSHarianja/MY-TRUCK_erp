<?php

namespace App\Filament\Resources\AssetTypes;

use App\Models\AssetType;
use App\Models\BusinessUnit;
use App\Support\AssetTypeCatalog;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;

/**
 * Master Data → Jenis Aset (masukan 2026-12-02). Jenis baru (Vibro Roller, Self
 * Loader, Genset…) tidak perlu lagi "Lainnya"; perilaku akuntansinya mengikuti
 * Kelompok — lihat AssetTypeCatalog.
 */
class AssetTypeResource extends Resource
{
    protected static ?string $model = AssetType::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?string $navigationLabel = 'Jenis Aset';

    protected static ?string $modelLabel = 'Jenis Aset';

    protected static ?string $pluralModelLabel = 'Jenis Aset';

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?int $navigationSort = 6;

    protected static ?string $recordTitleAttribute = 'name';

    /** Isian form — dipakai juga oleh tombol "+" di dropdown Jenis Aset form aset. */
    public static function fields(): array
    {
        $tenantId = fn () => Filament::getTenant()?->getKey() ?? 0;

        return [
            TextInput::make('name')->label('Nama Jenis')->required()->maxLength(100)
                ->placeholder('mis. Vibro Roller, Self Loader, Genset')
                ->live(onBlur: true)
                // $record bisa Asset (tombol + di form aset) — hanya AssetType yang dianggap "sedang diedit".
                ->afterStateUpdated(function ($state, Get $get, Set $set, $record) {
                    if (! $record instanceof AssetType && blank($get('prefix')) && filled($state)) {
                        $words = preg_split('/\s+/', trim(preg_replace('/[^A-Za-z ]/', ' ', $state)));
                        $set('prefix', strtoupper(count($words) > 1 ? implode('', array_map(fn ($w) => $w[0] ?? '', array_slice($words, 0, 3))) : substr($words[0], 0, 3)));
                    }
                }),
            Select::make('kelompok')->label('Kelompok')->required()->native(false)
                ->options(AssetTypeCatalog::KELOMPOK)->default('alat_berat')
                // Mengganti kelompok jenis yang sudah dipakai memindah akun aset/akumulasi aset berjurnal.
                ->disabled(fn ($record): bool => $record instanceof AssetType && $record->assetsCount() > 0)
                ->dehydrated(fn ($record): bool => ! $record instanceof AssetType || $record->assetsCount() === 0)
                ->helperText('Menentukan akun & lini default: Alat Berat / Armada → akun Aset Tetap Armada & Alat Berat (lini RENT / ARMD); '
                    . 'Kendaraan Operasional → akun Kendaraan; Peralatan Kantor / Lainnya → akun Peralatan (lini UMUM).'),
            TextInput::make('prefix')->label('Kode Singkat')->maxLength(10)
                ->helperText('Awalan kode aset otomatis saat import, mis. VBR → VBR-001.'),
            Select::make('default_business_unit_id')->label('Lini Bisnis Default (opsional)')->native(false)
                ->options(fn () => BusinessUnit::query()->where('company_id', $tenantId())->orderBy('code')
                    ->get()->mapWithKeys(fn ($b) => [$b->id => "[{$b->code}] {$b->name}"])->all())
                ->placeholder('Ikuti kelompok'),
            Select::make('usage_unit')->label('Satuan Pemakaian (opsional)')->native(false)
                ->options(['jam' => 'per jam', 'rit' => 'per rit', 'hari' => 'per hari'])
                ->placeholder('Ikuti kelompok')
                ->helperText('Dipakai laporan Biaya per Unit (biaya per jam / per rit).'),
            TextInput::make('default_life_months')->label('Umur Ekonomis Default')->numeric()->minValue(1)->maxValue(600)
                ->suffix('bulan')->default(96),
            TextInput::make('keywords')->label('Kata Kunci Import (opsional)')->maxLength(255)
                ->placeholder('mis. vibro, roller, compactor')
                ->helperText('Dipisah koma. Import Excel mengenali unit yang namanya mengandung nama jenis atau kata kunci ini.'),
            Toggle::make('is_active')->label('Aktif')->default(true),
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components(self::fields());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->columns([
                TextColumn::make('name')->label('Jenis')->searchable()->weight('bold')
                    ->description(fn (AssetType $r) => $r->code),
                TextColumn::make('kelompok')->label('Kelompok')->badge()
                    ->formatStateUsing(fn ($state) => AssetTypeCatalog::KELOMPOK[$state] ?? $state),
                TextColumn::make('prefix')->label('Kode Singkat')->placeholder('–'),
                TextColumn::make('defaultBusinessUnit.code')->label('Lini Default')->placeholder('ikut kelompok'),
                TextColumn::make('usage_unit')->label('Satuan')->placeholder('ikut kelompok'),
                TextColumn::make('assets')->label('Dipakai')
                    ->state(fn (AssetType $r) => $r->assetsCount() . ' aset'),
                ToggleColumn::make('is_active')->label('Aktif'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->visible(fn (AssetType $r) => $r->assetsCount() === 0 && ! isset(AssetTypeCatalog::BUILTIN[$r->code]))
                    ->action(function (AssetType $r, DeleteAction $action) {
                        try {
                            $r->delete();
                        } catch (ValidationException $e) {
                            \Filament\Notifications\Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
                            $action->halt();
                        }
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListAssetTypes::route('/'),
            'create' => Pages\CreateAssetType::route('/create'),
            'edit'   => Pages\EditAssetType::route('/{record}/edit'),
        ];
    }
}
