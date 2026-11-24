<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Audit laporan keuangan 2026-11-24: template COA mengisi Modal (331100),
 * Laba Ditahan (331300) dan Laba Tahun Berjalan (331400) dengan kategori arus kas
 * "non_kas" → setoran modal / pembagian laba tampil sebagai Arus Kas OPERASI.
 * Transaksi kas dengan akun ekuitas = aktivitas PENDANAAN (SAK EMKM/ETAP).
 */
return new class extends Migration {
    public function up(): void
    {
        DB::table('accounts')
            ->where('category', 'ekuitas')
            ->where(fn ($q) => $q->whereNull('cash_flow_category')->orWhere('cash_flow_category', 'non_kas'))
            ->update(['cash_flow_category' => 'pendanaan', 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Tidak dikembalikan: "non_kas" pada akun ekuitas adalah kesalahan klasifikasi.
    }
};
