<?php

namespace App\Filament\Resources\Materials;

use App\Filament\Resources\Materials\Pages\CreateMaterial;
use App\Filament\Resources\Materials\Pages\EditMaterial;
use App\Filament\Resources\Materials\Pages\ListMaterials;
use App\Filament\Resources\Materials\Schemas\MaterialForm;
use App\Filament\Resources\Materials\Tables\MaterialsTable;
use App\Models\Material;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class MaterialResource extends Resource
{
    protected static ?string $model = Material::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCubeTransparent;

    protected static ?string $navigationLabel = 'Material';

    protected static ?string $modelLabel = 'Material';

    protected static ?string $pluralModelLabel = 'Material';

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?int $navigationSort = 7;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return MaterialForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return MaterialsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [RelationManagers\StockMovementsRelationManager::class];
    }

    /** Sparepart / material aktif yang stoknya habis atau ≤ stok minimum. */
    public static function getNavigationBadge(): ?string
    {
        if (! \Filament\Facades\Filament::getTenant()) {
            return null;
        }
        $n = Material::query()->stokMenipis()->where(fn ($q) => $q->whereNotNull('stok_minimum')->orWhere('jenis', 'sparepart'))->count();

        return $n > 0 ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Stok habis / menipis';
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListMaterials::route('/'),
            'create' => CreateMaterial::route('/create'),
            'edit'   => EditMaterial::route('/{record}/edit'),
        ];
    }
}
