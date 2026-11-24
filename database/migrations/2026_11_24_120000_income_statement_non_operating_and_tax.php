<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Audit laporan keuangan 2026-11-24 (gelombang 2): Laba Rugi bertingkat SAK EMKM/ETAP.
 *  - Beban Bunga (552700, opex_bunga) & Beban Lain-lain (553000, opex_lain) →
 *    sub-kategori 'beban_lain' (di bawah Laba Usaha), bukan beban operasional.
 *  - Akun baru 554100 Beban Pajak Penghasilan (sub 'beban_pajak') untuk PT lama
 *    yang memakai template standar (PT baru dapat dari template).
 */
return new class extends Migration {
    public function up(): void
    {
        DB::table('accounts')
            ->where('category', 'beban')
            ->where('sub_category', 'beban_operasional')
            ->where(fn ($q) => $q->whereIn('role', ['opex_bunga', 'opex_lain'])
                ->orWhere(fn ($q2) => $q2->whereNull('role')->whereIn('code', ['552700', '553000'])))
            ->update(['sub_category' => 'beban_lain', 'updated_at' => now()]);

        $companies = DB::table('accounts')->where('code', '552100')->distinct()->pluck('company_id');
        foreach ($companies as $companyId) {
            $exists = DB::table('accounts')->where('company_id', $companyId)
                ->where(fn ($q) => $q->where('code', '554100')->orWhere('role', 'beban_pajak_penghasilan'))
                ->exists();
            if ($exists) {
                continue;
            }
            DB::table('accounts')->insert([
                'company_id'         => $companyId,
                'code'               => '554100',
                'name'               => 'Beban Pajak Penghasilan (PPh)',
                'category'           => 'beban',
                'sub_category'       => 'beban_pajak',
                'normal_balance'     => 'debit',
                'cash_flow_category' => 'operasi',
                'role'               => 'beban_pajak_penghasilan',
                'tax_type'           => 'non_pajak',
                'is_active'          => true,
                'created_at'         => now(),
                'updated_at'         => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('accounts')->where('sub_category', 'beban_lain')
            ->update(['sub_category' => 'beban_operasional']);
    }
};
