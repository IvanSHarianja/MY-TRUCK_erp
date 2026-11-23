<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasBuktiTf;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RentalLog extends Model
{
    use BelongsToCompany;
    use HasBuktiTf;

    protected $fillable = [
        'company_id',
        'rental_contract_id',
        'asset_id',
        'operator_id',
        'log_date',
        'hm_awal',
        'hm_akhir',
        'jam_kerja',
        'tarif',
        'solar_liter',
        'voucher_solar',
        'uang_makan_operator',
        'premi_operator',
        'override_biaya',
        'journal_entry_id',
        'invoice_id',
        'notes',
        'created_by',
        'bukti_tf_path',
    ];

    protected $casts = [
        'log_date'            => 'date',
        'hm_awal'             => 'decimal:2',
        'hm_akhir'            => 'decimal:2',
        'jam_kerja'           => 'decimal:2',
        'solar_liter'         => 'decimal:2',
        'uang_makan_operator' => 'decimal:2',
        'premi_operator'      => 'decimal:2',
        'override_biaya'      => 'boolean',
        'tarif'               => 'integer',
    ];

    protected static function booted(): void
    {
        // Tarif per jam dikunci saat log dibuat (lihat RitLog::booted).
        static::creating(function (RentalLog $log) {
            if ($log->tarif === null && $log->rental_contract_id) {
                $log->tarif = RentalContract::withoutGlobalScopes()->whereKey($log->rental_contract_id)->value('tarif_per_jam');
            }
        });
    }

    public function effectiveTarif(?RentalContract $contract = null): float
    {
        return (float) ($this->tarif ?? ($contract ?? $this->rentalContract)?->tarif_per_jam ?? 0);
    }

    public function rentalContract(): BelongsTo
    {
        return $this->belongsTo(RentalContract::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'operator_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isBilled(): bool
    {
        return $this->invoice_id !== null;
    }

    /**
     * HM Akhir terakhir unit ini s/d tanggal $date (lintas kontrak — meter jam
     * melekat di mesin). Dipakai sebagai HM Awal otomatis log berikutnya.
     * Null bila unit belum pernah punya log.
     */
    public static function lastHmAkhir(?int $assetId, \DateTimeInterface|string|null $date = null, ?int $exceptId = null): ?float
    {
        if (! $assetId) {
            return null;
        }

        $max = static::withoutGlobalScopes()
            ->where('asset_id', $assetId)
            ->when($date, fn ($q) => $q->whereDate('log_date', '<=', \Illuminate\Support\Carbon::parse($date)->toDateString()))
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->max('hm_akhir');

        return $max === null ? null : (float) $max;
    }
}
