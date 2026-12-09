<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** Satu batch impor histori jurnal dari Excel — lihat LkMigrationService. */
class LedgerImport extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'file_name', 'file_hash', 'period_from', 'period_to',
        'entries', 'lines', 'total', 'summary', 'created_by',
    ];

    protected function casts(): array
    {
        return ['period_from' => 'date', 'period_to' => 'date', 'summary' => 'array', 'total' => 'float'];
    }
}
