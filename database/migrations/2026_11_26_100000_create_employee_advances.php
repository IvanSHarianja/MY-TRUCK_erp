<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kasbon karyawan (masukan 2026-11-26): keuangan mencairkan kasbon langsung,
 * dikembalikan lewat potong gaji / uang jalan saat keuangan membayar.
 *
 * employee_advance_entries = buku kasbon per karyawan:
 *   jenis 'kasbon'   → uang dicairkan (Dr Piutang Karyawan / Cr Kas)
 *   jenis 'potongan' → dipotong dari pembayaran (Cr Piutang Karyawan di jurnal bayar)
 *   sisa kasbon = Σ kasbon − Σ potongan.
 * Plus akun 111280 Piutang Karyawan (Kasbon) untuk PT lama.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('employee_advance_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->string('jenis', 10);                                  // kasbon | potongan
            $t->date('tanggal');
            $t->decimal('amount', 20, 2);
            $t->string('keterangan', 255)->nullable();
            $t->foreignId('cash_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $t->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->string('source_type', 60)->nullable();                // sumber potongan (pembayaran biaya operasional, transaksi gaji)
            $t->unsignedBigInteger('source_id')->nullable();
            $t->string('bukti_tf_path')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();

            $t->index(['company_id', 'employee_id', 'jenis']);
            $t->index('journal_entry_id');
        });

        $companies = DB::table('accounts')->where('code', '111200')->distinct()->pluck('company_id');
        foreach ($companies as $companyId) {
            $exists = DB::table('accounts')->where('company_id', $companyId)
                ->where(fn ($q) => $q->where('code', '111280')->orWhere('role', 'receivable_karyawan'))->exists();
            if ($exists) {
                continue;
            }
            DB::table('accounts')->insert([
                'company_id' => $companyId, 'code' => '111280', 'name' => 'Piutang Karyawan (Kasbon)',
                'category' => 'aset', 'sub_category' => 'aset_lancar', 'normal_balance' => 'debit',
                'cash_flow_category' => 'operasi', 'role' => 'receivable_karyawan', 'tax_type' => 'non_pajak',
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_advance_entries');
    }
};
