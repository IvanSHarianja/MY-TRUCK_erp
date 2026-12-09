<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JournalEntryLine extends Model
{
    protected $fillable = [
        'journal_entry_id',
        'account_id',
        'asset_id',
        'description',
        'debit',
        'kredit',
        'sort_order',
        'coa_review',
        'coa_review_note',
        'coa_reviewed_at',
        'coa_reviewed_by',
        'coa_correction_entry_id',
    ];

    /** Jenis tanda "Perlu Dicek COA" (impor histori). */
    public const COA_REVIEW = [
        'tebakan'   => 'Akun ditebak otomatis',
        'penampung' => 'Di Akun Penampung',
    ];

    protected function casts(): array
    {
        return [
            'debit'      => 'decimal:2',
            'kredit'     => 'decimal:2',
            'sort_order' => 'integer',
            'coa_reviewed_at' => 'datetime',
        ];
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /** Baris bertanda "Perlu Dicek COA" yang belum diselesaikan. */
    public function scopeNeedsCoaReview(\Illuminate\Database\Eloquent\Builder $q): void
    {
        $q->whereNotNull('coa_review')->whereNull('coa_reviewed_at');
    }

    public function correctionEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'coa_correction_entry_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * Aset yang ter-tag pada line ini — untuk cost tracking per unit.
     * Nullable: hanya line beban/pendapatan operasional yang related aset
     * spesifik yang di-tag. Kas, piutang, utang, admin, dll → NULL.
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }
}
