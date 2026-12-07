<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Pengajuan biaya operasional dari log harian ke keuangan.
 * Lihat App\Services\Accounting\OperationalCostRequestService.
 */
class OperationalCostRequest extends Model
{
    use BelongsToCompany;

    public const STATUS = [
        'menunggu' => 'Menunggu dibayar',
        'sebagian' => 'Dibayar sebagian',
        'dibayar'  => 'Dibayar',
        'hutang'   => 'Jadi hutang karyawan',
    ];

    /** Komponen biaya → label. Akun beban: lihat service. */
    public const COMPONENTS = [
        'gaji'       => 'Gaji',
        'makan'      => 'Uang Makan',
        'uang_jalan' => 'Uang Jalan',
        'premi'      => 'Premi',
        'solar'      => 'Solar',
    ];

    protected $fillable = [
        'company_id', 'source_type', 'source_id', 'asset_id', 'employee_id', 'business_unit_id',
        'log_date', 'contract_number', 'keterangan',
        'solar', 'gaji', 'makan', 'uang_jalan', 'premi', 'total', 'paid_amount', 'biaya_sebelum_koreksi',
        'status', 'paid_date', 'cash_account_id', 'journal_entry_id', 'debt_id', 'paid_by', 'created_by',
    ];

    protected $casts = [
        'log_date'   => 'date',
        'paid_date'  => 'date',
        'solar'      => 'integer',
        'gaji'       => 'integer',
        'makan'      => 'integer',
        'uang_jalan' => 'integer',
        'premi'      => 'integer',
        'total'      => 'integer',
        'paid_amount' => 'integer',
        'biaya_sebelum_koreksi' => 'array',
    ];

    public function source(): MorphTo { return $this->morphTo(); }
    public function asset(): BelongsTo { return $this->belongsTo(Asset::class); }
    public function employee(): BelongsTo { return $this->belongsTo(Employee::class); }
    public function businessUnit(): BelongsTo { return $this->belongsTo(BusinessUnit::class); }
    public function cashAccount(): BelongsTo { return $this->belongsTo(Account::class, 'cash_account_id'); }
    public function journalEntry(): BelongsTo { return $this->belongsTo(JournalEntry::class); }
    public function debt(): BelongsTo { return $this->belongsTo(Debt::class); }

    public function isPending(): bool { return $this->status === 'menunggu'; }

    /** Sisa yang belum dibayar (pembayaran sebagian → hutang ke karyawan). */
    public function sisa(): float
    {
        if ($this->status !== 'sebagian' || ! $this->debt_id) {
            return 0.0;
        }

        return (float) DebtInstallment::withoutGlobalScopes()->where('debt_id', $this->debt_id)->where('status', 'belum')->sum('pokok');
    }

    /** Bukti transfer pembayaran — tersimpan di jurnal BOP (diunggah saat Bayar). */
    public function getBuktiTfPathAttribute(): ?string
    {
        return $this->journalEntry?->bukti_tf_path;
    }

    public function getBuktiTfUrlAttribute(): ?string
    {
        return $this->journalEntry?->bukti_tf_url;
    }

    /** "Uang Jalan Rp 150.000 · Premi Rp 20.000" */
    public function rincian(): string
    {
        return collect(self::COMPONENTS)
            ->filter(fn ($label, $key) => (float) $this->{$key} > 0)
            ->map(fn ($label, $key) => $label . ' Rp ' . number_format((float) $this->{$key}, 0, ',', '.'))
            ->implode(' · ');
    }
}
