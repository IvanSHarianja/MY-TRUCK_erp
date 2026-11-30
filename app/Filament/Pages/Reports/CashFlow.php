<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Pages\Reports\Concerns\RequiresReportPermission;
use App\Services\Accounting\CashFlowService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class CashFlow extends Page implements HasForms
{
    use InteractsWithForms;
    use RequiresReportPermission;
    use \App\Filament\Pages\Reports\Concerns\HasReportDateRange;
    use \App\Filament\Pages\Reports\Concerns\HasCashFlowDrilldown;

    protected string $view = 'filament.pages.reports.cash-flow';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $navigationLabel = 'Arus Kas';

    protected static string|\UnitEnum|null $navigationGroup = 'Laporan Keuangan';

    protected static ?int $navigationSort = 5;

    protected static ?string $title = 'Laporan Arus Kas (Metode Langsung)';

    protected function getHeaderActions(): array
    {
        $tenant = Filament::getTenant();
        return [
            Action::make('export_pdf')
                ->label('Export PDF')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->url(fn () => route('pdf.cash-flow', [
                    ...$this->rangeQuery(),
                    'tenant' => $tenant->slug,
                    'year'   => $this->year,
                    'month'  => $this->month,
                ]))
                ->visible(fn (): bool => static::canExportPdf())
                ->openUrlInNewTab(),
        ];
    }

    public ?array $data = [];

    public int $year;

    public ?int $month = null;

    public function mount(): void
    {
        $this->initDateRange();
        $tenant      = Filament::getTenant();

        $this->form->fill([
            ...$this->dateRangeState(),
            'year'  => $this->year,
            'month' => $this->month,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->columns(2)
            ->components([
                ...$this->dateRangeFields(),
            ]);
    }

    protected function getViewData(): array
    {
        $tenant = Filament::getTenant();
        $report = app(CashFlowService::class)->getReport($tenant->getKey(), $this->year, $this->month, $this->range());

        $periodLabel = $this->range()->label();

        return array_merge($report, [
            'periodLabel' => $periodLabel,
            'companyName' => $tenant->name,
        ]);
    }
}
