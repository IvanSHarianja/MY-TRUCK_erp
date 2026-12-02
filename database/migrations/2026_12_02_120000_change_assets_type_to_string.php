<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * assets.type dulu ENUM 7 jenis tetap → jenis tambahan dari Master Data → Jenis
 * Aset (mis. "vibro") ditolak MySQL: "Data truncated for column 'type'" (laporan
 * produksi 2026-12-02). Sekarang VARCHAR(40), sama dengan asset_types.code.
 * Nilai lama tidak berubah.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $t) {
            $t->string('type', 40)->default('lainnya')->change();
        });
    }

    public function down(): void
    {
        // Jenis tambahan dikembalikan ke "lainnya" supaya muat di ENUM lama.
        $builtin = ['dump_truck', 'excavator', 'bulldozer', 'wheel_loader', 'kendaraan_operasional', 'peralatan_kantor', 'lainnya'];
        DB::table('assets')->whereNotIn('type', $builtin)->update(['type' => 'lainnya']);
        Schema::table('assets', function (Blueprint $t) use ($builtin) {
            $t->enum('type', $builtin)->default('lainnya')->change();
        });
    }
};
