<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class Client extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'code',
        'name',
        'contact_person',
        'phone',
        'email',
        'address',
        'npwp',
        'termin_bayar_hari',
        'is_active',
    ];

    public const DEFAULT_TERMIN = 30;

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'termin_bayar_hari' => 'integer',
        ];
    }

    /**
     * Jatuh tempo invoice klien ini: tanggal invoice + termin bayar klien
     * (default 30 hari bila klien tidak ditemukan / termin kosong).
     */
    public static function dueDateFor(?int $clientId, \DateTimeInterface|string $invoiceDate): \Illuminate\Support\Carbon
    {
        $termin = $clientId
            ? static::withoutGlobalScopes()->whereKey($clientId)->value('termin_bayar_hari')
            : null;

        return \Illuminate\Support\Carbon::parse($invoiceDate)->startOfDay()
            ->addDays($termin === null ? self::DEFAULT_TERMIN : (int) $termin);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /** Semua pembayaran klien ini (lewat invoice-nya) — untuk riwayat pembayaran. */
    public function payments(): HasManyThrough
    {
        return $this->hasManyThrough(Payment::class, Invoice::class);
    }

    /** Total piutang berjalan (status terbit + sebagian) */
    public function getPiutangBerjalanAttribute(): float
    {
        return (float) $this->invoices()
            ->whereIn('status', ['terbit', 'sebagian'])
            ->selectRaw('SUM(amount - paid_amount) as total')
            ->value('total') ?? 0.0;
    }
}
