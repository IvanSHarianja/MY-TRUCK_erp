<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Masukan 2026-11-23:
 *  - bunga bisa diisi NOMINAL per bulan, bukan hanya persen;
 *  - nominal cicilan boleh berbeda tiap bulan (jadwal diisi manual);
 *  - hutang perusahaan ke karyawan (jenis 'karyawan', terhubung ke Karyawan).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('debts', function (Blueprint $t) {
            $t->string('bunga_mode', 10)->default('persen')->after('bunga_pct');   // persen | nominal | manual
            $t->decimal('bunga_nominal', 20, 2)->nullable()->after('bunga_mode');   // Rp per bulan (mode nominal)
            $t->foreignId('employee_id')->nullable()->after('vendor_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('debts', function (Blueprint $t) {
            $t->dropConstrainedForeignId('employee_id');
            $t->dropColumn(['bunga_mode', 'bunga_nominal']);
        });
    }
};
