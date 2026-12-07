<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Catat Kekurangan" untuk biaya lama yang terlanjur Dibayar padahal baru sebagian
 * (masukan 2026-12-07): simpan nominal biaya sebelum koreksi supaya Batal Bayar
 * bisa mengembalikannya.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('operational_cost_requests', function (Blueprint $t) {
            $t->json('biaya_sebelum_koreksi')->nullable()->after('paid_amount');
        });
    }

    public function down(): void
    {
        Schema::table('operational_cost_requests', fn (Blueprint $t) => $t->dropColumn('biaya_sebelum_koreksi'));
    }
};
