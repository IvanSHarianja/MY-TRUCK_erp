<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Akun Beban Perjalanan Dinas (peran opex_perjalanan_dinas) untuk PT lama —
 * dipakai jenis "Beban Perjalanan Dinas" di Transaksi & Beban (masukan 2026-12-02).
 *
 *  - PT yang sudah punya akun beban bernama "Perjalanan Dinas" (COA hasil import,
 *    mis. 610006 Biaya Perjalanan dinas) → akun itu diberi peran, tidak dibuat akun baru.
 *  - PT dengan COA standar MY-TRUCK → akun baru 552900.
 * PT baru mendapatkannya dari CompanyTemplateService.
 */
return new class extends Migration {
    public function up(): void
    {
        foreach (DB::table('companies')->pluck('id') as $companyId) {
            if (DB::table('accounts')->where('company_id', $companyId)->where('role', 'opex_perjalanan_dinas')->exists()) {
                continue;
            }

            $existing = DB::table('accounts as a')->where('a.company_id', $companyId)->where('a.category', 'beban')
                ->whereNull('a.role')->whereRaw('LOWER(a.name) LIKE ?', ['%perjalanan dinas%'])
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('accounts as c')
                    ->whereColumn('c.company_id', 'a.company_id')->whereColumn('c.parent_code', 'a.code'))
                ->orderBy('a.code')->first();
            if ($existing) {
                DB::table('accounts')->where('id', $existing->id)->update(['role' => 'opex_perjalanan_dinas', 'updated_at' => now()]);
                continue;
            }

            $standard = DB::table('accounts')->where('company_id', $companyId)->where('code', '552500')->exists();
            $taken = DB::table('accounts')->where('company_id', $companyId)->where('code', '552900')->exists();
            if (! $standard || $taken) {
                continue;
            }
            DB::table('accounts')->insert([
                'company_id' => $companyId, 'code' => '552900', 'name' => 'Beban Perjalanan Dinas',
                'category' => 'beban', 'sub_category' => 'beban_operasional', 'normal_balance' => 'debit',
                'cash_flow_category' => 'operasi', 'role' => 'opex_perjalanan_dinas', 'tax_type' => 'non_pajak',
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        $used = DB::table('journal_entry_lines')->pluck('account_id')->unique();
        DB::table('accounts')->where('code', '552900')->where('role', 'opex_perjalanan_dinas')->whereNotIn('id', $used)->delete();
        DB::table('accounts')->where('code', '!=', '552900')->where('role', 'opex_perjalanan_dinas')->update(['role' => null]);
    }
};
