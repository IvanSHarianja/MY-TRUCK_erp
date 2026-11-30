<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Pages\Reports\Concerns\RequiresReportPermission;
use App\Services\Accounting\IncomeStatementByAssetService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class IncomeStatementByAsset extends Page implements HasForms
{
    use InteractsWithForms;
    use RequiresReportPermission;
    use \App\Filament\Pages\Reports\Concerns\HasReportDateRange;

    protected string $view = 'filament.pages.reports.income-statement-by-asset';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?string $navigationLabel = 'Laba Rugi per Unit';

    protected static string|\UnitEnum|null $navigationGroup = 'Laporan Keuangan';

    protected static ?int $navigationSort = 7;

    protected static ?string $title = 'Laporan Laba Rugi per Unit (Aset)';

    /**
     * Hidden dari navigation — sudah dikonsolidasi ke IncomeStatementUnified
     * (tab "Per Unit"). URL lama tetap accessible untuk bookmark.
     */
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public ?array $data = [];

    public int $year;
    public ?int $month = null;
    public ?string $typeFilter = null;
    public bool $onlyWithActivity = true;

    public function mount(): void
    {
        $this->initDateRange();
        $tenant      = Filament::getTenant();

        $this->form->fill([
            ...$this->dateRangeState(),
            'year'  => $this->year,
            'month' => $this->month,
            'type_filter'        => null,
            'only_with_activity' => true,
        ]);
    }

    protected function getHeaderActions(): array
    {
        $tenant = Filament::getTenant();
        return [
            Action::make('export_pdf')
                ->label('Export PDF')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->url(fn () => route('pdf.income-statement-by-asset', [
                    ...$this->rangeQuery(),
                    'tenant' => $tenant->slug,
                    'year'   => $this->year,
                    'month'  => $this->month,
                    'type'   => $this->typeFilter,
                ]))
                ->visible(fn (): bool => static::canExportPdf())
                ->openUrlInNewTab(),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->columns(3)
            ->components([
                ...$this->dateRangeFields(),

                Select::make('type_filter')
                    ->label('Filter Jenis Aset')
                    ->options([
                        null                    => 'Semua jenis',
                        'dump_truck'            => 'Dump Truck',
                        'excavator'             => 'Excavator',
                        'bulldozer'             => 'Bulldozer',
                        'wheel_loader'          => 'Wheel Loader',
                        'kendaraan_operasional' => 'Kendaraan Operasional',
                        'peralatan_kantor'      => 'Peralatan Kantor',
                        'lainnya'               => 'Lainnya',
                    ])
                    ->default(null)
                    ->live()
                    ->afterStateUpdated(fn ($state) => $this->typeFilter = $state ?: null),

                Select::make('only_with_activity')
                    ->label('Tampilkan')
                    ->options([
                        '1' => 'Hanya aset yang punya aktivitas jurnal',
                        '0' => 'Semua aset (termasuk yang belum ada transaksi)',
                    ])
                    ->default('1')
                    ->live()
                    ->afterStateUpdated(fn ($state) => $this->onlyWithActivity = (string) $state === '1'),
            ]);
    }

    protected function getViewData(): array
    {
        $tenant = Filament::getTenant();
        $report = app(IncomeStatementByAssetService::class)->getReport(
            $tenant->getKey(),
            $this->year,
            null,
            null,
            $this->range(),
        );

        // Filter tampilan; total dihitung ulang dari baris yang tampil.
        $report = IncomeStatementByAssetService::applyFilters($report, $this->typeFilter ?: null, (bool) $this->onlyWithActivity);

        $periodLabel = $this->range()->label();

        return array_merge($report, [
            'periodLabel' => $periodLabel,
            'companyName' => $tenant->name,
            'typeFilter'  => $this->typeFilter,
        ]);
    }
}
