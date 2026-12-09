<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Migrasi histori pembukuan Excel (format "LK EXPEDISI & ALBER", PT Teravia —
 * keputusan 2026-12-08: strategi full history).
 *
 *  - ledger_imports: satu baris per batch impor jurnal. Jurnal hasil impor
 *    ber-source batch ini → seluruh batch bisa dibatalkan sekaligus.
 *  - assets.akumulasi_account_id / depreciation_expense_account_id: COA Teravia
 *    punya akun aset & akumulasi PER UNIT dan beban penyusutan per jenis. Bila
 *    diisi, penyusutan MY-TRUCK memakai akun ini (bukan akun menurut peran).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('ledger_imports', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('file_name', 255);
            $t->string('file_hash', 64);
            $t->date('period_from')->nullable();
            $t->date('period_to')->nullable();
            $t->unsignedInteger('entries')->default(0);
            $t->unsignedInteger('lines')->default(0);
            $t->decimal('total', 20, 2)->default(0);
            $t->json('summary')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['company_id', 'file_hash']);
        });

        Schema::table('assets', function (Blueprint $t) {
            $t->foreignId('akumulasi_account_id')->nullable()->after('account_id')->constrained('accounts')->nullOnDelete();
            $t->foreignId('depreciation_expense_account_id')->nullable()->after('akumulasi_account_id')->constrained('accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('assets', function (Blueprint $t) {
            $t->dropConstrainedForeignId('depreciation_expense_account_id');
            $t->dropConstrainedForeignId('akumulasi_account_id');
        });
        Schema::dropIfExists('ledger_imports');
    }
};
