<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Support\AssetTypeCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Jenis Aset per PT — lihat AssetTypeCatalog untuk perilaku per kelompok. */
class AssetType extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'code', 'name', 'kelompok', 'prefix', 'default_business_unit_id',
        'usage_unit', 'default_life_months', 'keywords', 'is_active', 'sort',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'default_life_months' => 'integer', 'sort' => 'integer'];
    }

    protected static function booted(): void
    {
        static::saved(fn () => AssetTypeCatalog::flush());
        static::deleted(fn () => AssetTypeCatalog::flush());
        static::deleting(function (AssetType $type) {
            if (Asset::withoutGlobalScopes()->where('company_id', $type->company_id)->where('type', $type->code)->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'code' => "Jenis \"{$type->name}\" masih dipakai aset — nonaktifkan saja.",
                ]);
            }
        });
    }

    public function defaultBusinessUnit(): BelongsTo
    {
        return $this->belongsTo(BusinessUnit::class, 'default_business_unit_id');
    }

    /** Jumlah aset yang memakai jenis ini. */
    public function assetsCount(): int
    {
        return Asset::withoutGlobalScopes()->where('company_id', $this->company_id)->where('type', $this->code)->count();
    }
}
