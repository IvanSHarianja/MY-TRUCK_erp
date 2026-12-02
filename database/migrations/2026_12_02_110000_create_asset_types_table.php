<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Master data Jenis Aset per PT (masukan 2026-12-02): dulu 7 jenis tertulis di
 * kode; unit di luar itu (Vibro Roller, Self Loader, Genset…) terpaksa "Lainnya"
 * → masuk akun Peralatan Kantor & lini UMUM. Sekarang jenis bisa ditambah, dan
 * perilaku akuntansinya ditentukan KELOMPOK (alat_berat/armada/kendaraan/peralatan/lainnya).
 *
 * assets.type tetap menyimpan kode jenis (dump_truck, excavator, …, atau kode baru).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('asset_types', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('code', 40);
            $t->string('name', 100);
            $t->string('kelompok', 20);
            $t->string('prefix', 10)->nullable();
            $t->foreignId('default_business_unit_id')->nullable()->constrained('business_units')->nullOnDelete();
            $t->string('usage_unit', 10)->nullable();          // jam | rit | hari
            $t->unsignedSmallInteger('default_life_months')->nullable();
            $t->string('keywords', 255)->nullable();           // kata kunci pengenal saat import Excel
            $t->boolean('is_active')->default(true);
            $t->unsignedSmallInteger('sort')->default(100);
            $t->timestamps();
            $t->unique(['company_id', 'code']);
        });

        $builtin = \App\Support\AssetTypeCatalog::BUILTIN;
        foreach (DB::table('companies')->pluck('id') as $companyId) {
            $sort = 0;
            foreach ($builtin as $code => $b) {
                DB::table('asset_types')->insert([
                    'company_id' => $companyId, 'code' => $code, 'name' => $b['name'], 'kelompok' => $b['kelompok'],
                    'prefix' => $b['prefix'], 'usage_unit' => $b['usage_unit'], 'default_life_months' => 96,
                    'is_active' => true, 'sort' => $sort += 10, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_types');
    }
};
