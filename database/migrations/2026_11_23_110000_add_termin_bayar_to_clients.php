<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Masukan 2026-11-23: jatuh tempo masing-masing customer. Termin bayar (hari)
 * per klien dipakai otomatis saat invoice dibuat (dulu selalu 30 hari).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $t) {
            $t->unsignedSmallInteger('termin_bayar_hari')->default(30)->after('npwp');
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $t) {
            $t->dropColumn('termin_bayar_hari');
        });
    }
};
