<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Pages\Reports\Concerns\RequiresReportPermission;
use App\Services\Accounting\CashFlowLakService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class CashFlowLak extends Page implements HasForms
{
    use InteractsWithForms;
    use RequiresReportPermission;
    use \App\Filament\Pages\Reports\Concerns\HasReportDateRange;
    use \App\Filament\Pages\Reports\Concerns\HasCashFlowDrilldown;

    protected string $view = 'filament.pages.reports.cash-flow-lak';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?string $navigationLabel = 'Arus Kas (Format LAK)';

    protected static string|\UnitEnum|null $navigationGroup = 'Laporan Keuangan';

    // Sort setelah CashFlow PSAK (5) — supaya kedua LAK berdampingan di sidebar.
    protected static ?int $navigationSort = 6;

    protected static ?string $title = 'Laporan Arus Kas — Format LAK';

    public ?array $data = [];

    public int $year;

    public ?int $month = null;

    protected function getHeaderActions(): array
    {
        $tenant = Filament::getTenant();
        return [
            Action::make('export_pdf')
                ->label('Export PDF')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->url(fn () => route('pdf.cash-flow-lak', [
                    ...$this->rangeQuery(),
                    'tenant' => $tenant->slug,
                    'year'   => $this->year,
                    'month'  => $this->month,
                ]))
                ->visible(fn (): bool => static::canExportPdf())
                ->openUrlInNewTab(),
        ];
    }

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
        $report = app(CashFlowLakService::class)->getReport($tenant->getKey(), $this->year, $this->month, $this->range());

        $periodLabel = $this->range()->label();

        return array_merge($report, [
            'periodLabel' => $periodLabel,
            'companyName' => $tenant->name,
        ]);
    }
}
