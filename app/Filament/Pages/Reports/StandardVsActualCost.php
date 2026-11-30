<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Pages\Reports\Concerns\RequiresReportPermission;
use App\Services\Accounting\StandardVsActualCostService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Biaya operasional per unit: standar kontrak (dari log ritase / jam kerja)
 * dibanding biaya aktual yang dibayar keuangan. Lihat StandardVsActualCostService.
 */
class StandardVsActualCost extends Page implements HasForms
{
    use InteractsWithForms;
    use RequiresReportPermission;
    use \App\Filament\Pages\Reports\Concerns\HasReportDateRange;

    protected string $view = 'filament.pages.reports.standard-vs-actual-cost';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static ?string $navigationLabel = 'Biaya Standar vs Aktual';

    protected static string|\UnitEnum|null $navigationGroup = 'Laporan Keuangan';

    protected static ?int $navigationSort = 10;

    protected static ?string $title = 'Biaya Standar vs Aktual per Unit';

    public ?array $data = [];

    public function mount(): void
    {
        $this->initDateRange();
        $this->form->fill($this->dateRangeState());
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->columns(4)
            ->components([
                ...$this->dateRangeFields(),
            ]);
    }

    protected function getViewData(): array
    {
        $tenant = Filament::getTenant();
        $range  = $this->range();

        return [
            'companyName' => $tenant->name,
            'periode'     => $range->label(),
            'report'      => app(StandardVsActualCostService::class)->build($tenant->getKey(), $range->to->year, $range->to->month, $range),
            'components'  => StandardVsActualCostService::COMPONENTS,
        ];
    }
}
