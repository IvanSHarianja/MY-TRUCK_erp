<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Pages\Reports\Concerns\RequiresReportPermission;
use App\Models\BusinessUnit;
use App\Services\Accounting\IncomeStatementByAssetService;
use App\Services\Accounting\IncomeStatementMatrixService;
use App\Services\Accounting\IncomeStatementService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Halaman terkonsolidasi Laba Rugi — 3 dimensi tampilan dalam 1 page:
 *
 *   - "ringkasan" → IncomeStatementService (total company, filter by BU opsional)
 *   - "per_lini"  → IncomeStatementMatrixService (kolom per BU)
 *   - "per_unit"  → IncomeStatementByAssetService (row per aset)
 *
 * Filter periode (tahun+bulan) diterapkan ke semua tab supaya user bisa
 * bandingkan dimensi tanpa reset filter. State tab ter-persist di URL
 * via Livewire query string.
 */
class IncomeStatementUnified extends Page implements HasForms
{
    use InteractsWithForms;
    use RequiresReportPermission;
    use \App\Filament\Pages\Reports\Concerns\HasReportDateRange;

    protected string $view = 'filament.pages.reports.income-statement-unified';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Laba Rugi';

    protected static string|\UnitEnum|null $navigationGroup = 'Laporan Keuangan';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Laporan Laba Rugi';

    public ?array $data = [];

    public int $year;
    public ?int $month = null;
    public ?int $businessUnitId = null;
    public ?string $assetTypeFilter = null;

    /**
     * Tab aktif — di-persist di URL biar user bisa bookmark tampilan tertentu.
     * @var string
     */
    public string $activeTab = 'ringkasan';

    protected function queryString(): array
    {
        return [
            'activeTab' => ['except' => 'ringkasan'],
        ];
    }

    public function mount(): void
    {
        $this->initDateRange();

        $this->form->fill([
            ...$this->dateRangeState(),
            'business_unit_id'  => null,
            'asset_type_filter' => null,
        ]);
    }

    public function setActiveTab(string $tab): void
    {
        if (in_array($tab, ['ringkasan', 'per_lini', 'per_unit'], true)) {
            $this->activeTab = $tab;
        }
    }

    protected function getHeaderActions(): array
    {
        $tenant = Filament::getTenant();

        return [
            Action::make('export_pdf')
                ->label('Export PDF')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->url(function () use ($tenant) {
                    // PDF route berbeda per dimensi — arahkan sesuai tab aktif.
                    return match ($this->activeTab) {
                        'per_lini' => route('pdf.income-statement-matrix', [
                            'tenant' => $tenant->slug,
                            ...$this->rangeQuery(),
                        ]),
                        'per_unit' => route('pdf.income-statement-by-asset', [
                            'tenant' => $tenant->slug,
                            ...$this->rangeQuery(),
                            'type'   => $this->assetTypeFilter,
                        ]),
                        default => route('pdf.income-statement', [
                            'tenant'           => $tenant->slug,
                            ...$this->rangeQuery(),
                            'business_unit_id' => $this->businessUnitId,
                        ]),
                    };
                })
                ->visible(fn (): bool => static::canExportPdf())
                ->openUrlInNewTab(),
        ];
    }

    public function form(Schema $schema): Schema
    {
        $tenant = Filament::getTenant();
        $businessUnits = $tenant
            ? BusinessUnit::where('company_id', $tenant->getKey())
                ->orderBy('code')
                ->pluck('name', 'id')
                ->toArray()
            : [];

        return $schema
            ->statePath('data')
            ->columns(4)
            ->components([
                ...$this->dateRangeFields(),

                // Filter khusus tab Ringkasan: pilih lini bisnis.
                Select::make('business_unit_id')
                    ->label('Lini Bisnis (Ringkasan)')
                    ->options([null => 'Semua Lini'] + $businessUnits)
                    ->default(null)
                    ->visible(fn (): bool => $this->activeTab === 'ringkasan')
                    ->live()
                    ->afterStateUpdated(fn ($state) => $this->businessUnitId = $state ? (int) $state : null),

                // Filter khusus tab Per Unit: pilih jenis aset.
                Select::make('asset_type_filter')
                    ->label('Jenis Aset (Per Unit)')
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
                    ->visible(fn (): bool => $this->activeTab === 'per_unit')
                    ->live()
                    ->afterStateUpdated(fn ($state) => $this->assetTypeFilter = $state ?: null),
            ]);
    }

    protected function getViewData(): array
    {
        $tenant = Filament::getTenant();
        $tenantId = $tenant->getKey();

        $periodLabel = $this->range()->label();

        $base = [
            'activeTab'   => $this->activeTab,
            'periodLabel' => $periodLabel,
            'companyName' => $tenant->name,
        ];

        // Load data sesuai tab aktif (lazy — tab lain tidak query DB).
        if ($this->activeTab === 'ringkasan') {
            $report = app(IncomeStatementService::class)->getReport(
                $tenantId, $this->year, null, $this->businessUnitId, null, $this->range(),
            );
            $unitLabel = $this->businessUnitId
                ? BusinessUnit::find($this->businessUnitId)?->name
                : 'Semua Lini Bisnis';
            return array_merge($base, $report, ['unitLabel' => $unitLabel]);
        }

        if ($this->activeTab === 'per_lini') {
            $report = app(IncomeStatementMatrixService::class)->getReport(
                $tenantId, $this->year, null, null, $this->range(),
            );
            return array_merge($base, $report);
        }

        // per_unit
        $report = app(IncomeStatementByAssetService::class)->getReport(
            $tenantId, $this->year, null, null, $this->range(),
        );

        // Filter jenis aset + hanya aset dengan aktivitas; total dihitung ulang dari baris yang tampil.
        $report = IncomeStatementByAssetService::applyFilters($report, $this->assetTypeFilter, onlyWithActivity: true);

        return array_merge($base, $report, ['typeFilter' => $this->assetTypeFilter]);
    }
}
