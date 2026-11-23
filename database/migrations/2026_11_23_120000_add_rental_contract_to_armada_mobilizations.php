<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Masukan 2026-11-23: mobilisasi alat berat juga dicatat di Kontrak Rental,
 * ikut ditagih di invoice rental, tetapi pendapatannya masuk Armada (ARMD)
 * karena diangkut truk self loader. Tabel yang sama dipakai: satu baris milik
 * kontrak armada ATAU kontrak rental.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('armada_mobilizations', function (Blueprint $t) {
            $t->foreignId('armada_contract_id')->nullable()->change();
            $t->foreignId('rental_contract_id')->nullable()->after('armada_contract_id')
                ->constrained('rental_contracts')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('armada_mobilizations', function (Blueprint $t) {
            $t->dropConstrainedForeignId('rental_contract_id');
        });
    }
};
