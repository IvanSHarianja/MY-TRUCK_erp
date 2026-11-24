<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pemakaian Unit Harian proyek langsung membayar biaya dari kas → butuh bukti
 * transfer / kuitansi (audit bukti bayar 2026-11-23).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('project_unit_logs', function (Blueprint $t) {
            $t->string('bukti_tf_path')->nullable()->after('cash_account_id');
        });
    }

    public function down(): void
    {
        Schema::table('project_unit_logs', function (Blueprint $t) {
            $t->dropColumn('bukti_tf_path');
        });
    }
};
