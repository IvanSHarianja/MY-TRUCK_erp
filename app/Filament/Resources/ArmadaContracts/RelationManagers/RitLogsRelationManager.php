<?php

namespace App\Filament\Resources\ArmadaContracts\RelationManagers;

use App\Models\Asset;
use App\Models\Employee;
use App\Services\Accounting\OperationalCostService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

class RitLogsRelationManager extends RelationManager
{
    protected static string $relationship = 'ritLogs';

    protected static ?string $title = 'Log Harian';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                DatePicker::make('log_date')
                    ->label('Tanggal')
                    ->required()
                    ->default(now())
                    ->native(false),

                Select::make('asset_id')
                    ->label('Dump Truck')
                    ->required()
                    ->options(function () {
                        $tenant = Filament::getTenant();
                        $query = Asset::query()
                            ->whereIn('type', \App\Support\AssetTypeCatalog::codesIn((int) \Filament\Facades\Filament::getTenant()?->getKey(), ['armada', 'kendaraan']));
                        if ($tenant) {
                            $query->where('company_id', $tenant->getKey());
                        }
                        return $query->orderBy('asset_code')->get()
                            ->mapWithKeys(fn ($a) => [$a->id => "[{$a->asset_code}] {$a->name}"])
                            ->toArray();
                    })
                    ->searchable(),

                Select::make('driver_id')
                    ->label('Driver')
                    ->options(function () {
                        $tenant = Filament::getTenant();
                        $query = Employee::query()
                            ->where('is_active', true)
                            ->where('position', 'driver');
                        if ($tenant) {
                            $query->where('company_id', $tenant->getKey());
                        }
                        return $query->orderBy('name')->get()
                            ->mapWithKeys(fn ($e) => [$e->id => "[{$e->employee_id}] {$e->name}"])
                            ->toArray();
                    })
                    ->searchable(),

                // Rental harian: unit bisa standby (0 rit) tapi tetap dibayar per hari.
                TextInput::make('rit_count')
                    ->label('Jumlah Rit')
                    ->required()
                    ->numeric()
                    ->minValue(fn ($livewire): int => $livewire->getOwnerRecord()->satuan() === 'per_hari' ? 0 : 1)
                    ->default(fn ($livewire): int => $livewire->getOwnerRecord()->satuan() === 'per_hari' ? 0 : 1)
                    ->step(1)
                    ->live(onBlur: true)
                    ->afterStateUpdated(fn (Get $get, Set $set, $livewire, string $operation) => $operation === 'create'
                        ? \App\Filament\Support\OperationalCostFields::fillDefaults($get, $set, $livewire->getOwnerRecord()) : null)
                    ->helperText(fn ($livewire): ?string => $livewire->getOwnerRecord()->satuan() === 'per_hari'
                        ? 'Boleh 0 bila unit standby. Rit tetap dipakai untuk biaya BBM, uang jalan & premi.'
                        : null),

                TextInput::make('volume_m3')
                    ->label('Volume (M³)')
                    ->numeric()
                    ->minValue(0.01)
                    ->step(0.01)
                    ->suffix('M³')
                    ->helperText('Total volume hari ini dari surat jalan / tiket timbang — dasar tagihan.')
                    ->visible(fn ($livewire): bool => $livewire->getOwnerRecord()->satuan() === 'per_m3')
                    ->required(fn ($livewire): bool => $livewire->getOwnerRecord()->satuan() === 'per_m3'),

                TextInput::make('tonase')
                    ->label('Tonase (ton)')
                    ->numeric()
                    ->minValue(0.01)
                    ->step(0.01)
                    ->suffix('ton')
                    ->helperText('Total berat hari ini dari tiket timbang — dasar tagihan.')
                    ->visible(fn ($livewire): bool => $livewire->getOwnerRecord()->satuan() === 'per_ton')
                    ->required(fn ($livewire): bool => $livewire->getOwnerRecord()->satuan() === 'per_ton'),

                Select::make('hari_kerja')
                    ->label('Hari Kerja')
                    ->native(false)
                    ->options(['1.0' => '1 hari penuh', '0.5' => '½ hari'])
                    ->default('1.0')
                    ->live()
                    ->afterStateUpdated(fn (Get $get, Set $set, $livewire, string $operation) => $operation === 'create'
                        ? \App\Filament\Support\OperationalCostFields::fillDefaults($get, $set, $livewire->getOwnerRecord()) : null)
                    ->helperText('Dasar tagihan sewa harian.')
                    ->visible(fn ($livewire): bool => $livewire->getOwnerRecord()->satuan() === 'per_hari')
                    ->required(fn ($livewire): bool => $livewire->getOwnerRecord()->satuan() === 'per_hari'),

                TextInput::make('solar_liter')
                    ->label('Solar Actual (Liter)')
                    ->numeric()
                    ->step(0.1)
                    ->suffix('L')
                    ->live(onBlur: true)
                    ->helperText('Liter yang benar-benar dipakai (catatan operasional).'),

                \App\Filament\Support\OperationalCostFields::section(['gaji', 'makan', 'uang_jalan', 'premi', 'solar']),

                Textarea::make('notes')
                    ->label('Catatan')
                    ->rows(2)
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->defaultSort('log_date', 'desc')
            ->columns([
                TextColumn::make('log_date')
                    ->label('Tanggal')
                    ->date('d M Y')
                    ->sortable(),

                TextColumn::make('asset.asset_code')
                    ->label('DT')
                    ->badge(),

                TextColumn::make('driver.name')
                    ->label('Driver')
                    ->placeholder('—')
                    ->limit(25),

                TextColumn::make('rit_count')
                    ->label('Rit')
                    ->alignEnd()
                    ->weight(fn ($livewire) => $livewire->getOwnerRecord()->satuan() === 'per_rit' ? 'bold' : null),

                TextColumn::make('volume_m3')
                    ->label('Volume')
                    ->suffix(' M³')
                    ->numeric(decimalPlaces: 2, decimalSeparator: ',', thousandsSeparator: '.')
                    ->alignEnd()
                    ->weight('bold')
                    ->placeholder('—')
                    ->visible(fn ($livewire): bool => $livewire->getOwnerRecord()->satuan() === 'per_m3'),

                TextColumn::make('tonase')
                    ->label('Tonase')
                    ->suffix(' ton')
                    ->numeric(decimalPlaces: 2, decimalSeparator: ',', thousandsSeparator: '.')
                    ->alignEnd()
                    ->weight('bold')
                    ->placeholder('—')
                    ->visible(fn ($livewire): bool => $livewire->getOwnerRecord()->satuan() === 'per_ton'),

                TextColumn::make('hari_kerja')
                    ->label('Hari')
                    ->formatStateUsing(fn ($state) => (float) $state == 0.5 ? '½' : rtrim(rtrim((string) $state, '0'), '.'))
                    ->alignEnd()
                    ->weight('bold')
                    ->visible(fn ($livewire): bool => $livewire->getOwnerRecord()->satuan() === 'per_hari'),

                TextColumn::make('invoice.invoice_number')
                    ->label('Invoice')
                    ->placeholder('Belum ditagih')
                    ->badge()
                    ->color(fn ($state) => $state ? 'success' : 'warning'),

                TextColumn::make('notes')
                    ->label('Catatan')
                    ->limit(30)
                    ->toggleable(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Input Ritase')
                    ->mutateDataUsing(fn (array $data): array => array_merge($data, [
                        'created_by' => auth()->id(),
                    ]))
                    ->using(fn (array $data, $livewire) => \App\Filament\Support\OperationalCostFields::createWith($data, $livewire->getRelationship())),
            ])
            ->recordActions([
                Action::make('lihat_bukti')->liatBukti(),
                // Ajukan / lihat biaya — juga untuk log yang sudah ditagih (Edit terkunci).
                \App\Filament\Support\OperationalCostFields::action(['gaji', 'makan', 'uang_jalan', 'premi', 'solar']),

                EditAction::make()
                    ->visible(fn ($record): bool => $record->invoice_id === null)
                    ->mutateRecordDataUsing(fn (array $data, $record): array => \App\Filament\Support\OperationalCostFields::fillFromRecord($data, $record))
                    ->using(fn ($record, array $data) => \App\Filament\Support\OperationalCostFields::updateWith($record, $data)),
                DeleteAction::make()
                    ->visible(fn ($record): bool => $record->invoice_id === null),
            ]);
    }
}
