<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tanda "Perlu Dicek COA" per baris jurnal (impor histori LK):
 *   tebakan   — akun ditebak otomatis dari baris lain yang mirip, perlu dikonfirmasi
 *   penampung — akun tidak diketahui / selisih transaksi tak seimbang → Akun Penampung
 * Koreksi tidak mengubah jurnal posted: dibuat jurnal reklasifikasi (coa_correction_entry_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_entry_lines', function (Blueprint $table) {
            $table->string('coa_review', 20)->nullable()->after('sort_order');
            $table->string('coa_review_note', 255)->nullable()->after('coa_review');
            $table->timestamp('coa_reviewed_at')->nullable()->after('coa_review_note');
            $table->foreignId('coa_reviewed_by')->nullable()->after('coa_reviewed_at')->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('coa_correction_entry_id')->nullable()->after('coa_reviewed_by');
            $table->index(['coa_review', 'coa_reviewed_at']);
        });
    }

    public function down(): void
    {
        Schema::table('journal_entry_lines', function (Blueprint $table) {
            $table->dropIndex(['coa_review', 'coa_reviewed_at']);
            $table->dropConstrainedForeignId('coa_reviewed_by');
            $table->dropColumn(['coa_review', 'coa_review_note', 'coa_reviewed_at', 'coa_correction_entry_id']);
        });
    }
};
