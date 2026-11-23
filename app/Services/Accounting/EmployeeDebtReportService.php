<?php

namespace App\Services\Accounting;

use App\Models\Debt;
use App\Models\DebtInstallment;
use Illuminate\Support\Collection;

/**
 * Hutang perusahaan ke karyawan yang belum dibayar (masukan 2026-11-23):
 * gaji / uang jalan / uang makan terutang, atau biaya yang ditalangi karyawan.
 * Sumber: Debt jenis 'karyawan' (dari Transaksi & Beban metode "Belum dibayar
 * ke karyawan", atau dicatat langsung di Hutang & Cicilan).
 */
class EmployeeDebtReportService
{
    /**
     * @return array{rows: Collection<int, array<string, mixed>>, total_sisa: float, total_telat: float}
     */
    public function build(int $companyId): array
    {
        $installments = DebtInstallment::withoutGlobalScopes()
            ->with(['debt.employee'])
            ->where('company_id', $companyId)
            ->where('status', 'belum')
            ->whereHas('debt', fn ($q) => $q->withoutGlobalScopes()->where('jenis', 'karyawan'))
            ->orderBy('due_date')
            ->get();

        $rows = $installments
            ->groupBy(fn (DebtInstallment $i) => $i->debt->employee_id ? 'e' . $i->debt->employee_id : 'n' . mb_strtolower($i->debt->kreditur))
            ->map(function (Collection $items) {
                /** @var DebtInstallment $first */
                $first = $items->first();
                $debt  = $first->debt;

                return [
                    'employee_id'  => $debt->employee_id,
                    'name'         => $debt->employee?->name ?? $debt->kreditur,
                    'position'     => $debt->employee?->position,
                    'sisa'         => (float) $items->sum(fn ($i) => $i->total()),
                    'telat'        => (float) $items->filter(fn ($i) => $i->urgency() === 'overdue')->sum(fn ($i) => $i->total()),
                    'next_due'     => $first->due_date,
                    'next_label'   => $first->dueLabel(),
                    'urgency'      => $first->urgency(),
                    'items'        => $items->map(fn (DebtInstallment $i) => [
                        'debt_id'     => $i->debt_id,
                        'debt_number' => $i->debt->debt_number,
                        'keterangan'  => $i->debt->notes ?: (Debt::JENIS[$i->debt->jenis] ?? $i->debt->jenis),
                        'tanggal'     => $i->debt->tanggal_mulai,
                        'due_date'    => $i->due_date,
                        'due_label'   => $i->dueLabel(),
                        'urgency'     => $i->urgency(),
                        'amount'      => (float) $i->total(),
                    ])->values(),
                ];
            })
            ->sortByDesc('sisa')
            ->values();

        return [
            'rows'        => $rows,
            'total_sisa'  => (float) $rows->sum('sisa'),
            'total_telat' => (float) $rows->sum('telat'),
        ];
    }
}
