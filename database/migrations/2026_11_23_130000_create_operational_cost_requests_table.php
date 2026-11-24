<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengajuan biaya operasional dari log harian (ritase armada / jam kerja rental)
 * ke keuangan — masukan 2026-11-23: "bagaimana keuangan tahu ada biaya yang
 * harus dibayar dari operasional yang diinput admin?".
 *
 * Admin mengisi nominal di log → baris di sini berstatus 'menunggu'. Keuangan
 * membayar (jurnal beban aktual, status 'dibayar') atau menjadikannya hutang
 * ke karyawan (status 'hutang'). Satu log = satu pengajuan.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('operational_cost_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('source_type', 50);                 // rit_log | rental_log (morph alias / kelas)
            $t->unsignedBigInteger('source_id');
            $t->foreignId('asset_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('business_unit_id')->nullable()->constrained()->nullOnDelete();
            $t->date('log_date');
            $t->string('contract_number', 50)->nullable();
            $t->string('keterangan', 255)->nullable();
            $t->decimal('solar', 20, 2)->default(0);
            $t->decimal('gaji', 20, 2)->default(0);
            $t->decimal('makan', 20, 2)->default(0);
            $t->decimal('uang_jalan', 20, 2)->default(0);
            $t->decimal('premi', 20, 2)->default(0);
            $t->decimal('total', 20, 2)->default(0);
            $t->string('status', 10)->default('menunggu');  // menunggu | dibayar | hutang
            $t->date('paid_date')->nullable();
            $t->foreignId('cash_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $t->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->foreignId('debt_id')->nullable()->constrained('debts')->nullOnDelete();
            $t->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();

            $t->unique(['source_type', 'source_id']);
            $t->index(['company_id', 'status', 'log_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operational_cost_requests');
    }
};
