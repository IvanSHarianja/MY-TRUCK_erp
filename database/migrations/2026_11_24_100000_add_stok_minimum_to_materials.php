<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batas peringatan stok (masukan 2026-11-24: "dimana kita tahu stok sparepart
 * yang telah dibeli?"). Kosong = tidak ada peringatan menipis (stok 0 tetap ditandai).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('materials', function (Blueprint $t) {
            $t->decimal('stok_minimum', 15, 2)->nullable()->after('current_stock');
        });
    }

    public function down(): void
    {
        Schema::table('materials', function (Blueprint $t) {
            $t->dropColumn('stok_minimum');
        });
    }
};
