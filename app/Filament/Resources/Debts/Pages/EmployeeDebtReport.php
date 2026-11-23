<?php

namespace App\Filament\Resources\Debts\Pages;

use App\Filament\Resources\Debts\DebtResource;
use App\Services\Accounting\EmployeeDebtReportService;
use Filament\Facades\Filament;
use Filament\Resources\Pages\Page;

/** Laporan hutang perusahaan ke karyawan yang belum dibayar, per karyawan. */
class EmployeeDebtReport extends Page
{
    protected static string $resource = DebtResource::class;

    protected string $view = 'filament.resources.debts.employee-debt-report';

    protected static ?string $title = 'Hutang ke Karyawan';

    public static function canAccess(array $parameters = []): bool
    {
        return DebtResource::canViewAny();
    }

    protected function getViewData(): array
    {
        $tenant = Filament::getTenant();

        return [
            'companyName' => $tenant->name,
            'report'      => app(EmployeeDebtReportService::class)->build($tenant->getKey()),
            'debtUrl'     => fn (int $id): string => DebtResource::getUrl('view', ['record' => $id]),
        ];
    }
}
