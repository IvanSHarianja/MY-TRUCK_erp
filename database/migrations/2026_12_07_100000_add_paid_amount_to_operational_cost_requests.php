<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pembayaran sebagian Biaya Operasional (masukan 2026-12-07): dulu nominal di
 * jendela Bayar diperlakukan sebagai koreksi biaya → dibayar kurang dianggap lunas.
 * Sekarang "Dibayar Sekarang" < total → status 'sebagian', sisanya hutang ke
 * karyawan (debt_id). paid_amount = kas + potongan kasbon yang sudah dibayarkan.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('operational_cost_requests', function (Blueprint $t) {
            $t->decimal('paid_amount', 20, 2)->nullable()->after('total');
        });
        DB::table('operational_cost_requests')->where('status', 'dibayar')->update(['paid_amount' => DB::raw('total')]);
    }

    public function down(): void
    {
        DB::table('operational_cost_requests')->where('status', 'sebagian')->update(['status' => 'dibayar']);
        Schema::table('operational_cost_requests', fn (Blueprint $t) => $t->dropColumn('paid_amount'));
    }
};
