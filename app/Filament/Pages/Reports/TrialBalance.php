<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Pages\Reports\Concerns\RequiresReportPermission;
use App\Services\Accounting\TrialBalanceService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class TrialBalance extends Page implements HasForms
{
    use InteractsWithForms;
    use RequiresReportPermission;
    use \App\Filament\Pages\Reports\Concerns\HasReportDateRange;

    protected string $view = 'filament.pages.reports.trial-balance';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static ?string $navigationLabel = 'Neraca Saldo';

    protected static string|\UnitEnum|null $navigationGroup = 'Laporan Keuangan';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'Neraca Saldo (Trial Balance)';

    protected function getHeaderActions(): array
    {
        $tenant = Filament::getTenant();
        return [
            Action::make('export_pdf')
                ->label('Export PDF')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->url(fn () => route('pdf.trial-balance', [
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

    public ?int $month;

    public function mount(): void
    {
        $this->initDateRange(asOf: true);
        $tenant     = Filament::getTenant();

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
            ->columns(3)
            ->components([
                ...$this->dateRangeFields(asOf: true),
            ]);
    }

    protected function getViewData(): array
    {
        $tenant  = Filament::getTenant();
        $service = app(TrialBalanceService::class);

        $byCategory = $service->getBalancesByCategory($tenant->getKey(), $this->year, null, $this->range());
        $grandTotal = $service->getGrandTotal($tenant->getKey(), $this->year, null, $this->range());

        $monthLabel = $this->range()->asOfLabel();

        return [
            'byCategory'  => $byCategory,
            'grandTotal'  => $grandTotal,
            'periodLabel' => $monthLabel,
            'companyName' => $tenant->name,
        ];
    }
}
