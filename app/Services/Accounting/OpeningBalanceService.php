<?php

namespace App\Services\Accounting;

use App\Enums\AccountRole;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saldo awal data lama (aset & hutang sebelum memakai MY-TRUCK) — audit 2026-11-28.
 *
 * Lawannya akun EKUITAS SALDO AWAL (331500), bukan Modal / Laba Ditahan:
 * pemilik/akuntan nanti memindahkannya (jurnal umum) setelah semua saldo awal
 * masuk — sama dengan "Opening Balance Equity" di software akuntansi umumnya.
 */
class OpeningBalanceService
{
    public function equityAccount(int $companyId): Account
    {
        $acc = Account::findByRoleOrCode(AccountRole::EquitySaldoAwal, '331500', $companyId);
        if ($acc) {
            return $acc;
        }
        if (Account::withoutGlobalScopes()->where('company_id', $companyId)->where('code', '331500')->exists()) {
            throw ValidationException::withMessages(['perolehan' => 'Akun 331500 sudah dipakai untuk akun lain. Tandai satu akun ekuitas dengan peran "Ekuitas Saldo Awal" di Daftar Akun.']);
        }

        return Account::create([
            'company_id' => $companyId, 'code' => '331500', 'name' => 'Ekuitas Saldo Awal',
            'category' => 'ekuitas', 'sub_category' => 'ekuitas', 'normal_balance' => 'kredit',
            'cash_flow_category' => 'pendanaan', 'role' => AccountRole::EquitySaldoAwal->value,
            'tax_type' => 'non_pajak', 'is_active' => true,
        ]);
    }

    /**
     * Tanggal jurnal saldo awal: awal bulan jurnal PERTAMA PT (atau bulan data
     * dibuat bila lebih awal), tidak sebelum $notBefore (mis. tanggal beli aset).
     * Bulan yang sudah ditutup dilewati ke bulan terbuka berikutnya.
     */
    public function date(Company $company, ?CarbonInterface $notBefore = null, ?CarbonInterface $createdAt = null): Carbon
    {
        $first = DB::table('journal_entries')->where('company_id', $company->id)->where('status', 'posted')
            ->whereNotIn('document_type', ['pembalik', 'saldo_awal'])->min('entry_date');
        $base = Carbon::parse($createdAt ?? now())->startOfMonth();
        if ($first && Carbon::parse($first)->startOfMonth()->lt($base)) {
            $base = Carbon::parse($first)->startOfMonth();
        }
        if ($notBefore && Carbon::parse($notBefore)->startOfDay()->gt($base)) {
            $base = Carbon::parse($notBefore)->startOfDay();
        }

        return $this->firstOpen($company, $base);
    }

    public function firstOpen(Company $company, CarbonInterface $date): Carbon
    {
        $d = Carbon::parse($date)->startOfDay();
        $closed = AccountingPeriod::withoutGlobalScopes()->where('company_id', $company->id)->get()
            ->filter(fn ($p) => $p->isClosed())
            ->map(fn ($p) => sprintf('%04d-%02d', $p->period_year, $p->period_month))->flip();
        for ($i = 0; $i < 600 && isset($closed[$d->format('Y-m')]); $i++) {
            $d = $d->copy()->addMonthNoOverflow()->startOfMonth();
        }

        return $d;
    }
}
