<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Laporan keuangan tersambung ke modul (audit 2026-11-28).
 *
 * Neraca tidak menampilkan Aset Tetap: menu Armada & Alat Berat hanya menyimpan
 * data, tanpa jurnal. Begitu juga hutang lama (tanpa "Dana diterima di").
 *
 *  - assets.perolehan (saldo_awal | kas | hutang) + akun lawan + DP + link jurnal
 *    perolehan (AST-{id}) → AssetLedgerService.
 *  - debts.asal (rekening | saldo_awal | tercatat) — hutang lama dicatat ke Neraca
 *    dengan lawan Ekuitas Saldo Awal.
 *  - accounts.business_unit_id — akun Piutang Usaha per lini bisnis.
 *  - Akun 331500 Ekuitas Saldo Awal untuk PT lama.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $t) {
            $t->string('perolehan', 20)->nullable()->after('akumulasi_awal_per');
            $t->foreignId('perolehan_account_id')->nullable()->after('perolehan')->constrained('accounts')->nullOnDelete();
            $t->decimal('perolehan_dp', 20, 2)->nullable()->after('perolehan_account_id');
            $t->foreignId('perolehan_dp_account_id')->nullable()->after('perolehan_dp')->constrained('accounts')->nullOnDelete();
            $t->foreignId('perolehan_journal_id')->nullable()->after('perolehan_dp_account_id')->constrained('journal_entries')->nullOnDelete();
        });

        Schema::table('debts', function (Blueprint $t) {
            $t->string('asal', 20)->nullable()->after('disbursement_journal_id');
        });

        Schema::table('accounts', function (Blueprint $t) {
            $t->foreignId('business_unit_id')->nullable()->after('role')->constrained('business_units')->nullOnDelete();
        });

        // Hutang lama: yang punya jurnal pencairan = 'rekening'; sisanya dibiarkan
        // null (belum jelas) — dicatat lewat tombol "Catat ke Neraca" di menu Hutang.
        DB::table('debts')->whereNotNull('disbursement_journal_id')->update(['asal' => 'rekening']);
        DB::table('debts')->whereNotNull('source_type')->whereNull('asal')->update(['asal' => 'tercatat']);

        $companies = DB::table('accounts')->where('code', '331100')->distinct()->pluck('company_id');
        foreach ($companies as $companyId) {
            $exists = DB::table('accounts')->where('company_id', $companyId)
                ->where(fn ($q) => $q->where('code', '331500')->orWhere('role', 'equity_saldo_awal'))->exists();
            if ($exists) {
                continue;
            }
            DB::table('accounts')->insert([
                'company_id' => $companyId, 'code' => '331500', 'name' => 'Ekuitas Saldo Awal',
                'category' => 'ekuitas', 'sub_category' => 'ekuitas', 'normal_balance' => 'kredit',
                'cash_flow_category' => 'pendanaan', 'role' => 'equity_saldo_awal', 'tax_type' => 'non_pajak',
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('accounts', fn (Blueprint $t) => $t->dropConstrainedForeignId('business_unit_id'));
        Schema::table('debts', fn (Blueprint $t) => $t->dropColumn('asal'));
        Schema::table('assets', function (Blueprint $t) {
            $t->dropConstrainedForeignId('perolehan_journal_id');
            $t->dropConstrainedForeignId('perolehan_dp_account_id');
            $t->dropColumn('perolehan_dp');
            $t->dropConstrainedForeignId('perolehan_account_id');
            $t->dropColumn('perolehan');
        });
    }
};
