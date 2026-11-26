<?php

namespace App\Models;

use App\Enums\MaintenanceType;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasBuktiTf;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Activitylog\Models\Concerns\LogsActivity;

/**
 * Log satu record maintenance/service per aset.
 *
 * Alur (nanti di MaintenanceService Tahap 4):
 *   1. User input service via UI (aset, tanggal, tipe, biaya, HM, next service).
 *   2. Service auto-post jurnal Dr 551400 Beban Maintenance / Cr Kas atau Utang,
 *      tag ke business_unit_id sesuai Asset::defaultBusinessUnitCode().
 *   3. Widget dashboard tampilkan aset yang overdue service (hm sekarang >
 *      next_service_hm, atau today > next_service_date).
 *
 * Immutable-friendly: log yang sudah tersimpan dianggap historis; edit hanya
 * untuk notes/photo. Kalau ada kesalahan cost, buat log koreksi baru dengan
 * cost negatif (akan direfleksikan di jurnal balik).
 */
class AssetMaintenanceLog extends Model
{
    use BelongsToCompany;
    use HasBuktiTf;
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['asset_id', 'maintenance_date', 'type', 'cost', 'vendor_id', 'next_service_hm', 'next_service_date'])
            ->logOnlyDirty()
            ->useLogName('asset_maintenance');
    }

    protected $fillable = [
        'company_id',
        'asset_id',
        'maintenance_date',
        'type',
        'description',
        'vendor_id',
        'cost',
        'hm_saat_service',
        'next_service_hm',
        'next_service_date',
        'journal_entry_id',
        'photo_url',
        'notes',
        'created_by',
        'bukti_tf_path',
    ];

    // Integer cast untuk cost (Rupiah). HM (hour meter) tetap decimal.
    protected $casts = [
        'maintenance_date'  => 'date',
        'type'              => MaintenanceType::class,
        'cost'              => 'integer',
        'hm_saat_service'   => 'decimal:2',
        'next_service_hm'   => 'decimal:2',
        'next_service_date' => 'date',
    ];

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /** Dicatat dari Transaksi & Beban — jurnalnya milik transaksi itu (bisa untuk beberapa unit). */
    public function isFromTransaction(): bool
    {
        return $this->journal_entry_id !== null && $this->journalEntry?->document_type === 'quick_tx';
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Sparepart yang dipakai pada servis ini (diambil dari stok). */
    public function items(): HasMany
    {
        return $this->hasMany(AssetMaintenanceLogItem::class);
    }

    /**
     * Nilai sparepart dari stok — harga pokok beku per baris, bukan MAC terkini.
     * Pakai relasi yang sudah di-eager-load bila ada, supaya tabel tidak N+1.
     */
    public function sparepartCost(): float
    {
        return (float) ($this->relationLoaded('items')
            ? $this->items->sum('total')
            : $this->items()->sum('total'));
    }

    /**
     * Total biaya servis = biaya jasa/tunai (kolom cost) + nilai sparepart dari stok.
     * Kolom `cost` sengaja tetap berarti "yang dibayar tunai" supaya data lama
     * (tanpa baris sparepart) nilainya tidak berubah.
     */
    public function totalCost(): float
    {
        return (float) $this->cost + $this->sparepartCost();
    }

    /**
     * Apakah service ini sudah lewat interval preventive berikutnya —
     * dipakai widget alert "overdue maintenance".
     * Return null bila tidak ada target berikutnya.
     */
    public function isOverdue(?float $currentHm = null): ?bool
    {
        $byDate = $this->next_service_date && $this->next_service_date->isPast();
        $byHm   = $this->next_service_hm && $currentHm !== null && $currentHm > (float) $this->next_service_hm;

        if ($this->next_service_date === null && $this->next_service_hm === null) {
            return null;
        }

        return $byDate || $byHm;
    }
}
